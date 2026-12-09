<?php

/**
 * Missivus — send Matomo email through the Microsoft Graph API.
 *
 * @link    https://github.com/Missivus/missivus-matomo
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Missivus\Adapter;

use Composer\CaBundle\CaBundle;
use Piwik\Config;
use Piwik\Http;
use Piwik\Url;
use Solvetus\Missivus\Contract\HttpClientInterface;
use Solvetus\Missivus\Contract\HttpResponse;

/**
 * HttpClientInterface for Matomo. It never follows a redirect.
 *
 * Piwik\Http follows redirects on all three of its transports in every released Matomo: curl with
 * CURLOPT_FOLLOWLOCATION, fopen with PHP's default follow_location, the socket transport by calling
 * itself. Each repeats the method, the body and our headers to whatever host the Location names, so
 * a redirected token request would carry the client secret there, and a Graph request the bearer
 * token. Matomo's own switch for this (`$followRedirects`, matomo-org/matomo#25723) is not in any
 * release yet.
 *
 * So the curl and fopen requests are made here, with redirects off, and with Matomo's own proxy and
 * CA settings read the way core reads them. The socket transport stays Matomo's: it is called with
 * its redirect budget already spent, so a redirect it would follow throws before it connects. On
 * every transport a 3xx answer is a failure that names the host and the status, never the Location.
 *
 * What this costs: Missivus's curl and fopen requests no longer fire Matomo's Http.sendHttpRequest
 * events or pass its outgoing-host blocklist. Endpoint already restricts them to https base URLs a
 * superuser configured, which default to Microsoft's own hosts.
 */
class MatomoHttpClient implements HttpClientInterface
{
    const USER_AGENT = 'Matomo/Missivus';

    /** Core's sendHttpRequestBy() throws as soon as $followDepth exceeds 5, before connecting. */
    const CORE_FOLLOW_DEPTH_LIMIT = 5;

    /** @var string|null curl, fopen or socket; null to take Matomo's choice per request. */
    private $transport;

    /**
     * @param string|null $transport Forces one transport, for tests. Matomo's choice by default.
     */
    public function __construct($transport = null)
    {
        $this->transport = $transport;
    }

    /**
     * {@inheritdoc}
     */
    public function post($url, $body, array $headers = array(), $timeout = 30)
    {
        return $this->request('POST', $url, $body, $headers, $timeout);
    }

    /**
     * {@inheritdoc}
     */
    public function put($url, $body, array $headers = array(), $timeout = 60)
    {
        return $this->request('PUT', $url, $body, $headers, $timeout);
    }

    /**
     * @param string $method
     * @param string $url
     * @param string $body
     * @param array  $headers
     * @param int    $timeout
     * @return HttpResponse
     * @throws \RuntimeException
     */
    private function request($method, $url, $body, array $headers, $timeout)
    {
        $transport = $this->transport !== null ? $this->transport : Http::getTransportMethod();

        if ($transport === 'curl') {
            $response = $this->viaCurl($method, $url, (string) $body, $headers, $timeout);
        } elseif ($transport === 'fopen') {
            $response = $this->viaFopen($method, $url, (string) $body, $headers, $timeout);
        } elseif ($transport === 'socket') {
            $response = $this->viaSocket($method, $url, (string) $body, $headers, $timeout);
        } else {
            throw new \RuntimeException(
                'PHP can make no HTTP requests here: Missivus needs the curl extension, allow_url_fopen or fsockopen()'
            );
        }

        if ($response->getStatus() >= 300 && $response->getStatus() < 400) {
            throw new \RuntimeException(self::redirectRefused($url, $response->getStatus()));
        }

        return $response;
    }

    /**
     * @param string $method
     * @param string $url
     * @param string $body
     * @param array  $headers
     * @param int    $timeout
     * @return HttpResponse
     */
    private function viaCurl($method, $url, $body, array $headers, $timeout)
    {
        $responseHeaders = array();

        $ch = curl_init();
        curl_setopt_array($ch, self::curlOptions(
            $method,
            $url,
            $body,
            $headers,
            $timeout,
            self::proxyFor($url),
            self::caBundlePath()
        ));
        curl_setopt($ch, CURLOPT_HEADERFUNCTION, function ($ch, $line) use (&$responseHeaders) {
            self::collectHeader($responseHeaders, $line);

            return strlen($line);
        });

        $data = curl_exec($ch);

        if ($data === false) {
            throw new \RuntimeException('curl_exec: ' . curl_error($ch) . '. Hostname requested was: ' . self::hostOf($url));
        }

        return new HttpResponse((int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), (string) $data, $responseHeaders);
    }

    /**
     * @param string $method
     * @param string $url
     * @param string $body
     * @param array  $headers
     * @param int    $timeout
     * @return HttpResponse
     */
    private function viaFopen($method, $url, $body, array $headers, $timeout)
    {
        $context = stream_context_create(self::streamContextOptions(
            $method,
            $body,
            $headers,
            $timeout,
            self::proxyFor($url),
            self::caBundlePath()
        ));

        $stream = @fopen($url, 'rb', false, $context);

        if ($stream === false) {
            $error = error_get_last();
            $reason = isset($error['message']) ? $error['message'] : 'no reason given';
            // PHP's message quotes the whole URL, which may hold a mailbox or a pre-authenticated
            // upload link. Only the host is ever named.
            throw new \RuntimeException(
                'fopen: could not reach ' . self::hostOf($url) . ': ' . str_replace($url, self::hostOf($url), $reason)
            );
        }

        $data = (string) stream_get_contents($stream);
        $meta = stream_get_meta_data($stream);
        fclose($stream);

        if (!empty($meta['timed_out'])) {
            throw new \RuntimeException('fopen: timed out waiting for ' . self::hostOf($url));
        }

        $status = 0;
        $responseHeaders = array();
        foreach (isset($meta['wrapper_data']) && is_array($meta['wrapper_data']) ? $meta['wrapper_data'] : array() as $line) {
            if (preg_match('~^HTTP/\S+\s+(\d{3})~', $line, $m)) {
                $status = (int) $m[1];
            }
            self::collectHeader($responseHeaders, $line);
        }

        return new HttpResponse($status, $data, $responseHeaders);
    }

    /**
     * Matomo's own socket transport, with its redirect budget spent: a redirect it would follow
     * makes it call itself one level deeper, and that call throws before it opens a connection.
     *
     * @param string $method
     * @param string $url
     * @param string $body
     * @param array  $headers
     * @param int    $timeout
     * @return HttpResponse
     */
    private function viaSocket($method, $url, $body, array $headers, $timeout)
    {
        // Core's socket transport writes a body for POST only. A PUT would arrive empty.
        if ($method !== 'POST') {
            throw new \RuntimeException(
                'Matomo can send a ' . $method . ' request only with the curl extension or allow_url_fopen, and this PHP has neither'
            );
        }

        try {
            $result = Http::sendHttpRequestBy(
                'socket',
                $url,
                $timeout,
                self::USER_AGENT,
                null,               // destinationPath: we want the body back, not a file
                null,               // file
                self::CORE_FOLLOW_DEPTH_LIMIT,
                false,              // acceptLanguage
                false,              // acceptInvalidSslCertificate
                false,              // byteRange
                true,               // getExtendedInfo: status + headers + data
                $method,
                null,               // httpUsername
                null,               // httpPassword
                $body,
                self::formatHeaders($headers)
            );
        } catch (\Exception $e) {
            if (strpos($e->getMessage(), 'Too many redirects') === 0) {
                throw new \RuntimeException(self::redirectRefused($url, null), 0, $e);
            }

            // The contract says transport failures throw and HTTP error statuses do not.
            throw new \RuntimeException($e->getMessage(), 0, $e);
        }

        if (!is_array($result)) {
            throw new \RuntimeException('Unexpected response from Piwik\Http for ' . $method . ' request');
        }

        return new HttpResponse(
            isset($result['status']) ? (int) $result['status'] : 0,
            isset($result['data']) ? (string) $result['data'] : '',
            isset($result['headers']) && is_array($result['headers']) ? $result['headers'] : array()
        );
    }

    /**
     * The curl options of one request. Redirects off, https only, peer verified.
     *
     * @internal Public for the unit tests.
     * @param string $method
     * @param string $url
     * @param string $body
     * @param array  $headers Header name => value.
     * @param int    $timeout
     * @param array  $proxy   From proxyFor(): host, port, username, password; empty for none.
     * @param string $cafile
     * @return array
     */
    public static function curlOptions($method, $url, $body, array $headers, $timeout, array $proxy, $cafile)
    {
        $options = array(
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => self::formatHeaders($headers),
            CURLOPT_USERAGENT => self::USER_AGENT,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CAINFO => $cafile,
            CURLOPT_CONNECTTIMEOUT => $timeout,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_ENCODING => '',
        );

        if (!empty($proxy)) {
            $options[CURLOPT_PROXY] = $proxy['host'] . ':' . $proxy['port'];
            if (!empty($proxy['username']) && !empty($proxy['password'])) {
                $options[CURLOPT_PROXYUSERPWD] = $proxy['username'] . ':' . $proxy['password'];
            }
        }

        return $options;
    }

    /**
     * The stream context of one fopen request. Redirects off, peer verified.
     *
     * @internal Public for the unit tests.
     * @param string $method
     * @param string $body
     * @param array  $headers Header name => value.
     * @param int    $timeout
     * @param array  $proxy   From proxyFor(): host, port, username, password; empty for none.
     * @param string $cafile
     * @return array
     */
    public static function streamContextOptions($method, $body, array $headers, $timeout, array $proxy, $cafile)
    {
        $names = array_map('strtolower', array_keys($headers));

        $lines = array_merge(array('User-Agent: ' . self::USER_AGENT), self::formatHeaders($headers));
        // Without these PHP guesses a form content type, with a notice, or sends no length at all.
        if (!in_array('content-type', $names, true)) {
            $lines[] = 'Content-Type: application/octet-stream';
        }
        if (!in_array('content-length', $names, true)) {
            $lines[] = 'Content-Length: ' . strlen($body);
        }

        $http = array(
            'method' => $method,
            'header' => $lines,
            'content' => $body,
            'follow_location' => 0,
            'ignore_errors' => true,
            'timeout' => $timeout,
        );

        if (!empty($proxy)) {
            $http['proxy'] = 'tcp://' . $proxy['host'] . ':' . $proxy['port'];
            $http['request_fulluri'] = true;
            if (!empty($proxy['username']) && !empty($proxy['password'])) {
                $http['header'][] = 'Proxy-Authorization: Basic ' . base64_encode($proxy['username'] . ':' . $proxy['password']);
            }
        }

        return array(
            'http' => $http,
            'ssl' => array(
                'verify_peer' => true,
                'verify_peer_name' => true,
                'cafile' => $cafile,
            ),
        );
    }

    /**
     * The message for a redirect that was not followed. It names the host the request went to and
     * the status, and nothing of the Location: a redirect target is somebody else's URL.
     *
     * @internal Public for the unit tests.
     * @param string   $url
     * @param int|null $status Null when Matomo's socket transport saw it and did not say.
     * @return string
     */
    public static function redirectRefused($url, $status)
    {
        return self::hostOf($url) . ' answered with a redirect'
            . ($status !== null ? ' (HTTP ' . (int) $status . ')' : '')
            . '. Missivus never follows redirects, so nothing was sent to the address it named.';
    }

    /**
     * Matomo's [proxy] settings for a URL, by core's rules: none for a local host or an excluded one.
     *
     * @param string $url
     * @return array host, port, username, password; empty for no proxy.
     */
    private static function proxyFor($url)
    {
        $host = self::hostOf($url);
        $proxy = Config::getInstance()->proxy;

        if (Url::isLocalHost($host) || empty($proxy['host']) || empty($proxy['port'])) {
            return array();
        }

        $excludes = array_filter(array_map('trim', explode(',', isset($proxy['exclude']) ? (string) $proxy['exclude'] : '')));
        if (in_array($host, $excludes, true)) {
            return array();
        }

        return array(
            'host' => $proxy['host'],
            'port' => $proxy['port'],
            'username' => isset($proxy['username']) ? $proxy['username'] : '',
            'password' => isset($proxy['password']) ? $proxy['password'] : '',
        );
    }

    /**
     * Matomo's CA bundle: [General] custom_cacert_pem, or the bundle Matomo ships, as in
     * Http::configCurlCertificate().
     *
     * @return string
     */
    private static function caBundlePath()
    {
        $general = Config::getInstance()->General;

        return !empty($general['custom_cacert_pem']) ? $general['custom_cacert_pem'] : CaBundle::getBundledCaBundlePath();
    }

    /**
     * @param array  $headers The response headers so far, by lowercased name.
     * @param string $line
     * @return void
     */
    private static function collectHeader(array &$headers, $line)
    {
        $line = trim($line);

        // A new status line starts a new response (100 Continue, a proxy's CONNECT answer): only
        // the last response's headers belong to it.
        if (preg_match('~^HTTP/\S+\s+\d{3}~', $line)) {
            $headers = array();
        } elseif (strpos($line, ':') !== false) {
            list($name, $value) = explode(':', $line, 2);
            $headers[strtolower(trim($name))] = trim($value);
        }
    }

    /**
     * @param string $url
     * @return string
     */
    private static function hostOf($url)
    {
        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) ? $host : 'the endpoint';
    }

    /**
     * Raw header lines, as both curl and Matomo want them.
     *
     * @param array $headers
     * @return string[]
     */
    private static function formatHeaders(array $headers)
    {
        $lines = array();

        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }

        return $lines;
    }
}
