<?php

/**
 * Missivus — send Matomo email through the Microsoft Graph API.
 *
 * @link    https://github.com/Missivus/missivus-matomo
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Missivus\tests\Integration;

use Piwik\Config;
use Piwik\Mail;
use Piwik\Plugins\Missivus\Adapter\MatomoHttpClient;
use Piwik\Plugins\Missivus\Mail\GraphTransport;
use Piwik\Plugins\Missivus\tests\Framework\ArrayTokenCache;
use Piwik\Plugins\Missivus\tests\Framework\FakeConfiguration;
use Piwik\Plugins\Missivus\tests\Framework\RecordingLogger;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;
use Solvetus\Missivus\Auth\Credentials;
use Solvetus\Missivus\Exception\GraphException;

require_once __DIR__ . '/../Framework/Doubles.php';

/**
 * The redirect gate: no redirect is ever followed, on any transport Matomo can use.
 *
 * Two real TLS hosts on the loopback interface. Host A plays Microsoft and, step by step, answers
 * one request of a send with a redirect to host B. Host B is a working Microsoft, so anything that
 * reached it would have gone through: a repeated token request would have carried the client
 * secret, a repeated Graph request the bearer token. The assertion that matters is that B's
 * journal stays empty.
 *
 * The mail goes through GraphTransport, the real MatomoHttpClient and Matomo's own Piwik\Http,
 * Config and CA settings, once per transport: curl, fopen and socket.
 *
 * @group Missivus
 */
class RedirectGateTest extends IntegrationTestCase
{
    const TRANSPORTS = array('curl', 'fopen', 'socket');

    const REDIRECTS = array(301, 302, 303, 307, 308);

    /** Steps of a plain send and of a send with an attachment large enough for an upload session. */
    const SMALL_STEPS = array('token', 'send');
    const LARGE_STEPS = array('draft', 'session', 'upload', 'draft-send');

    /** Above the 3 MB threshold and above one 3,276,800-byte chunk, so the upload takes two PUTs. */
    const LARGE_ATTACHMENT_BYTES = 3500000;

    /** @var string */
    private static $dir;

    /** @var resource[] */
    private static $hosts = array();

    /** @var array */
    private static $canaries;

    /** @var string|false */
    private static $sslCertFile = false;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::$dir = sys_get_temp_dir() . '/missivus-redirect-gate-' . bin2hex(random_bytes(6));
        mkdir(self::$dir, 0700);

        // New canaries every run. Letters and digits only, so no encoding can hide one.
        self::$canaries = array(
            'secret' => 'MSVSEC' . bin2hex(random_bytes(8)),
            'tenant' => 'msvtenant' . bin2hex(random_bytes(6)),
            'client' => 'msvclient' . bin2hex(random_bytes(6)),
            'sender' => 'msvbox' . bin2hex(random_bytes(4)) . '@sender.test',
            'token' => 'MSVTOK' . bin2hex(random_bytes(10)),
            'upload' => 'MSVUPL' . bin2hex(random_bytes(8)),
        );
        file_put_contents(self::$dir . '/canaries.json', json_encode(self::$canaries));

        self::writeCertificate(self::$dir);

        foreach (array('a' => '127.0.0.1', 'b' => '127.0.0.2') as $role => $ip) {
            self::$hosts[$role] = proc_open(
                array(PHP_BINARY, __DIR__ . '/mock-host.php', self::$dir, $role, $ip),
                array(0 => array('pipe', 'r'), 1 => array('file', '/dev/null', 'w'), 2 => array('file', self::$dir . '/' . $role . '.stderr', 'w')),
                $pipes
            );
        }

        $deadline = microtime(true) + 10;
        while (!(is_file(self::$dir . '/a.base') && is_file(self::$dir . '/b.base'))) {
            if (microtime(true) > $deadline) {
                throw new \RuntimeException('The mock hosts did not start: ' . @file_get_contents(self::$dir . '/a.stderr') . @file_get_contents(self::$dir . '/b.stderr'));
            }
            usleep(50000);
        }

        // Core's socket transport connects with fsockopen(), which passes no stream context, so
        // only OpenSSL's default CA file reaches it. OpenSSL reads that from SSL_CERT_FILE.
        self::$sslCertFile = getenv('SSL_CERT_FILE');
        putenv('SSL_CERT_FILE=' . self::$dir . '/ca.pem');
    }

    public static function tearDownAfterClass(): void
    {
        foreach (self::$hosts as $host) {
            proc_terminate($host);
            proc_close($host);
        }
        self::$hosts = array();

        putenv(self::$sslCertFile === false ? 'SSL_CERT_FILE' : 'SSL_CERT_FILE=' . self::$sslCertFile);

        foreach (glob(self::$dir . '/*') as $file) {
            unlink($file);
        }
        rmdir(self::$dir);

        parent::tearDownAfterClass();
    }

    public function setUp(): void
    {
        parent::setUp();

        // curl and Missivus's own fopen requests take Matomo's CA setting, as on a real install.
        $general = Config::getInstance()->General;
        $general['custom_cacert_pem'] = self::$dir . '/ca.pem';
        Config::getInstance()->General = $general;

        $this->scenario(null);
        file_put_contents(self::$dir . '/a.journal', '');
        file_put_contents(self::$dir . '/b.journal', '');
    }

    public function testTheRedirectTargetIsReachable()
    {
        $curl = curl_init(file_get_contents(self::$dir . '/b.base') . '/control');
        curl_setopt_array($curl, array(CURLOPT_CAINFO => self::$dir . '/ca.pem', CURLOPT_RETURNTRANSFER => true));
        curl_exec($curl);

        $this->assertCount(1, $this->journal('b'), 'host B answers, so an empty journal later means nothing was sent to it');
    }

    public function testEveryTransportSendsWhenNothingRedirects()
    {
        foreach (self::TRANSPORTS as $transport) {
            foreach ($transport === 'socket' ? array(false) : array(false, true) as $large) {
                $label = $transport . ($large ? ', large attachment' : '');
                file_put_contents(self::$dir . '/a.journal', '');
                $logger = new RecordingLogger();

                $this->assertTrue($this->graphTransport($transport, $logger)->send($this->mail($large)), $label . ': ' . $logger->everything());

                $requests = $this->journal('a');
                $steps = array_map(function ($request) {
                    return $request['step'];
                }, $requests);
                $expected = $large ? array('token', 'draft', 'session', 'upload', 'upload', 'draft-send') : array('token', 'send');
                $this->assertSame($expected, $steps, $label);

                // The request bodies arrived whole: the secret in the token request, the upload in full.
                $this->assertStringContainsString('client_secret=' . self::$canaries['secret'], $requests[0]['body'], $label);
                if ($large) {
                    $this->assertSame(self::LARGE_ATTACHMENT_BYTES, $requests[3]['length'] + $requests[4]['length'], $label);
                    $this->assertStringNotContainsString('Authorization', $requests[3]['head'], $label . ': the upload host never gets the Graph token');
                } else {
                    $this->assertStringContainsString('Bearer ' . self::$canaries['token'], $requests[1]['head'], $label);
                    $this->assertStringContainsString('Redirect gate', $requests[1]['body'], $label);
                }
            }
        }

        $this->assertSame(array(), $this->journal('b'));
    }

    public function testARedirectIsNeverFollowed()
    {
        $problems = array();
        $sends = 0;

        foreach (self::TRANSPORTS as $transport) {
            // Core's socket transport cannot PUT, so the upload steps are out of its reach.
            $steps = $transport === 'socket'
                ? array_merge(self::SMALL_STEPS, array('draft', 'session'))
                : array_merge(self::SMALL_STEPS, self::LARGE_STEPS);

            foreach ($steps as $step) {
                $cases = array();
                foreach (self::REDIRECTS as $status) {
                    $cases[] = array($status, true);
                }
                $cases[] = array(307, false);   // a redirect status with no Location at all

                foreach ($cases as $case) {
                    list($status, $location) = $case;
                    $label = "$transport, $step, HTTP $status" . ($location ? '' : ' without Location');
                    $this->scenario(array('step' => $step, 'status' => $status, 'location' => $location));
                    file_put_contents(self::$dir . '/a.journal', '');
                    $logger = new RecordingLogger();
                    $sends++;

                    $public = null;
                    try {
                        $this->graphTransport($transport, $logger)->send($this->mail(!in_array($step, self::SMALL_STEPS, true)));
                    } catch (GraphException $e) {
                        $public = $e->getMessage();
                    }

                    // Checked and cleared after every send, so a leak is charged to the case that caused it.
                    if ($this->journal('b') !== array()) {
                        $problems[] = "$label: host B was contacted: " . json_encode($this->journal('b'));
                        file_put_contents(self::$dir . '/b.journal', '');
                    }

                    if ($public === null) {
                        $problems[] = "$label: the send succeeded";
                        continue;
                    }

                    $asked = array_map(function ($request) {
                        return $request['step'];
                    }, $this->journal('a'));
                    if (end($asked) !== $step) {
                        $problems[] = "$label: host A's last request was not the redirected step: " . implode(',', $asked);
                    }

                    if (strpos($public, 'The email could not be sent') !== 0) {
                        $problems[] = "$label: the public message is not the generic one: $public";
                    }

                    $log = $logger->everything();
                    if (stripos($log, 'redirect') === false) {
                        $problems[] = "$label: the log does not say it was a redirect: $log";
                    }
                    // Core's socket transport, which Missivus cannot replace, follows a Location by
                    // calling itself; Missivus stops that call before it connects, without the status.
                    if (($transport !== 'socket' || !$location) && strpos($log, 'HTTP ' . $status) === false) {
                        $problems[] = "$label: the log does not name the status: $log";
                    }

                    foreach (self::$canaries as $name => $canary) {
                        if (stripos($public, $canary) !== false) {
                            $problems[] = "$label: the $name is in the public message";
                        }
                        if (in_array($name, array('secret', 'token', 'upload'), true) && stripos($log, $canary) !== false) {
                            $problems[] = "$label: the $name is in the log";
                        }
                    }
                }
            }
        }

        $this->assertSame(array(), $problems, count($problems) . ' problems in ' . $sends . " sends:\n" . implode("\n", $problems));
        $this->assertSame(96, $sends);
    }

    public function testTheSocketTransportRefusesAnUploadBeforeConnecting()
    {
        $logger = new RecordingLogger();

        try {
            $this->graphTransport('socket', $logger)->send($this->mail(true));
            $this->fail('A PUT over the socket transport would send an empty body');
        } catch (GraphException $e) {
            $this->assertStringStartsWith('The email could not be sent', $e->getMessage());
        }

        $this->assertStringContainsString('curl', $logger->everything());
        $steps = array_map(function ($request) {
            return $request['step'];
        }, $this->journal('a'));
        $this->assertSame(array('token', 'draft', 'session'), $steps);
        $this->assertSame(array(), $this->journal('b'));
    }

    /**
     * @param string          $transport
     * @param RecordingLogger $logger
     * @return GraphTransport
     */
    private function graphTransport($transport, RecordingLogger $logger)
    {
        $config = new FakeConfiguration();
        $config->loginBaseUrl = file_get_contents(self::$dir . '/a.base');
        $config->graphBaseUrl = file_get_contents(self::$dir . '/a.base');
        $config->sender = self::$canaries['sender'];
        $credentials = new Credentials(self::$canaries['tenant'], self::$canaries['client'], Credentials::METHOD_SECRET);
        $config->credentials = $credentials->withClientSecret(self::$canaries['secret']);

        return new GraphTransport($config, new MatomoHttpClient($transport), new ArrayTokenCache(), $logger);
    }

    /**
     * @param bool $large
     * @return Mail
     */
    private function mail($large)
    {
        $mail = new Mail();
        $mail->setFrom(self::$canaries['sender']);
        $mail->addTo('inbox@gate.test');
        $mail->setSubject('Redirect gate');
        $mail->setBodyText('Redirect gate');

        if ($large) {
            $mail->addAttachment(str_repeat('M', self::LARGE_ATTACHMENT_BYTES), 'application/pdf', 'report.pdf');
        }

        return $mail;
    }

    /**
     * @param array|null $scenario
     */
    private function scenario($scenario)
    {
        file_put_contents(self::$dir . '/scenario', $scenario === null ? '' : json_encode($scenario));
    }

    /**
     * @param string $role
     * @return array[]
     */
    private function journal($role)
    {
        $requests = array();

        foreach (file(self::$dir . '/' . $role . '.journal', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $request = json_decode($line, true);
            $path = (string) strtok($request['path'], '?');
            $request['step'] = preg_match('~/oauth2/v2\.0/token$~', $path) ? 'token'
                : (preg_match('~/sendMail$~', $path) ? 'send'
                : (preg_match('~/createUploadSession$~', $path) ? 'session'
                : (preg_match('~/messages/[^/]+/send$~', $path) ? 'draft-send'
                : (preg_match('~/messages$~', $path) ? 'draft'
                : ($path === '/upload' ? 'upload' : 'other')))));
            $requests[] = $request;
        }

        return $requests;
    }

    /**
     * A throwaway self-signed certificate for 127.0.0.1 and 127.0.0.2, which is also its own CA.
     *
     * @param string $dir
     */
    private static function writeCertificate($dir)
    {
        file_put_contents($dir . '/openssl.cnf', "[req]\ndistinguished_name=dn\n[dn]\n[san]\nsubjectAltName=IP:127.0.0.1,IP:127.0.0.2\nbasicConstraints=CA:TRUE\n");
        $options = array('config' => $dir . '/openssl.cnf', 'x509_extensions' => 'san', 'digest_alg' => 'sha256', 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA);
        $key = openssl_pkey_new($options);
        $csr = openssl_csr_new(array('commonName' => 'missivus redirect gate'), $key, $options);
        $certificate = openssl_csr_sign($csr, null, $key, 2, $options, random_int(1, PHP_INT_MAX));
        openssl_x509_export($certificate, $public);
        openssl_pkey_export($key, $private, null, $options);
        file_put_contents($dir . '/ca.pem', $public);
        file_put_contents($dir . '/mock.pem', $public . $private);
    }
}
