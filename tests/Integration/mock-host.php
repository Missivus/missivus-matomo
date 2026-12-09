<?php

/**
 * Missivus — send Matomo email through the Microsoft Graph API.
 *
 * @link    https://github.com/Missivus/missivus-matomo
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

/**
 * A stand-in for Microsoft's token, Graph and upload hosts, over TLS, for RedirectGateTest.
 *
 *     php mock-host.php <dir> <a|b> <ip>
 *
 * <dir>/mock.pem holds the certificate and its key. Once listening, the host writes its base URL
 * to <dir>/<role>.base and records every request in <dir>/<role>.journal, one JSON line each.
 *
 * Host A answers as <dir>/scenario says: one step of the send (token, send, draft, session, upload,
 * draft-send) gets the scenario's status, with a Location pointing at host B when asked to. Host B
 * always answers like a working Microsoft, so anything that reached it would have succeeded. The
 * gate's assertion is that B's journal stays empty.
 */

list(, $dir, $role, $ip) = $argv;

$context = stream_context_create(array('ssl' => array('local_cert' => $dir . '/mock.pem')));
$server = stream_socket_server('tls://' . $ip . ':0', $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);

if (!$server) {
    fwrite(STDERR, "mock host $role: $error\n");
    exit(1);
}

$name = stream_socket_get_name($server, false);
$base = 'https://' . $ip . ':' . substr($name, strrpos($name, ':') + 1);
$journal = $dir . '/' . $role . '.journal';
$canaries = json_decode((string) file_get_contents($dir . '/canaries.json'), true);

file_put_contents($journal, '');
file_put_contents($dir . '/' . $role . '.base.tmp', $base);
rename($dir . '/' . $role . '.base.tmp', $dir . '/' . $role . '.base');

/**
 * @param string $method
 * @param string $path
 * @return string
 */
function step($method, $path)
{
    $path = (string) strtok($path, '?');

    if (preg_match('~/oauth2/v2\.0/token$~', $path)) {
        return 'token';
    }
    if (preg_match('~/sendMail$~', $path)) {
        return 'send';
    }
    if (preg_match('~/createUploadSession$~', $path)) {
        return 'session';
    }
    if (preg_match('~/messages/[^/]+/send$~', $path)) {
        return 'draft-send';
    }
    if (preg_match('~/messages$~', $path)) {
        return 'draft';
    }
    if ($method === 'PUT' && $path === '/upload') {
        return 'upload';
    }

    return 'other';
}

/**
 * @return array{0: int, 1: string[], 2: string}
 */
function answer($role, $dir, $base, array $canaries, $method, $path, $head)
{
    $json = 'Content-Type: application/json';
    $step = step($method, $path);
    $scenario = $role === 'a' ? json_decode((string) @file_get_contents($dir . '/scenario'), true) : null;

    if (is_array($scenario) && $scenario['step'] === $step) {
        $headers = array();
        if (!empty($scenario['location'])) {
            $headers[] = 'Location: ' . file_get_contents($dir . '/b.base') . $path;
        }

        return array((int) $scenario['status'], $headers, '');
    }

    switch ($step) {
        case 'token':
            return array(200, array($json), json_encode(array('access_token' => $canaries['token'], 'expires_in' => 3600)));
        case 'send':
        case 'draft-send':
            return array(202, array(), '');
        case 'draft':
            return array(201, array($json), '{"id":"GATE-DRAFT"}');
        case 'session':
            return array(201, array($json), json_encode(array('uploadUrl' => $base . '/upload?x=' . $canaries['upload']), JSON_UNESCAPED_SLASHES));
        case 'upload':
            // Intermediate chunks answer 200, the last one 201 with a Location, as Microsoft does.
            if (preg_match('~^Content-Range: bytes \d+-(\d+)/(\d+)~mi', $head, $m) && (int) $m[1] + 1 >= (int) $m[2]) {
                return array(201, array('Location: ' . $base . '/attachment'), '');
            }

            return array(200, array($json), '{}');
    }

    return array(404, array(), '');
}

while (true) {
    $client = @stream_socket_accept($server, -1);

    if (!$client) {
        continue;   // a client that refused our certificate, for instance
    }

    $head = '';
    while (strpos($head, "\r\n\r\n") === false && false !== ($line = fgets($client))) {
        $head .= $line;
    }

    if (!preg_match('/^(\S+) (\S+) /', $head, $request)) {
        fclose($client);
        continue;
    }

    if (preg_match('/^Expect: 100-continue/mi', $head)) {
        fwrite($client, "HTTP/1.1 100 Continue\r\n\r\n");
    }

    $length = preg_match('/^Content-Length: (\d+)/mi', $head, $m) ? (int) $m[1] : 0;
    $body = '';
    while (strlen($body) < $length && !feof($client)) {
        $body .= (string) fread($client, $length - strlen($body));
    }

    file_put_contents($journal, json_encode(array(
        'method' => $request[1],
        'path' => $request[2],
        'length' => strlen($body),
        'head' => $head,
        'body' => substr($body, 0, 4096),
    ), JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND);

    list($status, $headers, $content) = answer($role, $dir, $base, $canaries, $request[1], $request[2], $head);

    fwrite($client, "HTTP/1.1 $status Mock\r\n" . implode('', array_map(function ($header) {
        return $header . "\r\n";
    }, $headers)) . 'Content-Length: ' . strlen($content) . "\r\nConnection: close\r\n\r\n" . $content);

    // Close a moment later, as a server across a network does. Core's socket transport reports
    // "Unexpected end of transmission" when the close has already arrived by the end of the
    // headers, which an instant close of an empty body would cause on every run.
    usleep(100000);
    fclose($client);
}
