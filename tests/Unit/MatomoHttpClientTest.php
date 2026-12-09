<?php

/**
 * Missivus — send Matomo email through the Microsoft Graph API.
 *
 * @link    https://github.com/Missivus/missivus-matomo
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Missivus\tests\Unit;

use PHPUnit\Framework\TestCase;
use Piwik\Plugins\Missivus\Adapter\MatomoHttpClient;

require_once __DIR__ . '/../Framework/Doubles.php';
require_once __DIR__ . '/../../Adapter/MatomoHttpClient.php';

/**
 * The parts of the Matomo HTTP adapter that need no network: the options each request is made
 * with, and what a refused redirect says. tests/Integration/RedirectGateTest sends real requests.
 *
 * @group Missivus
 */
class MatomoHttpClientTest extends TestCase
{
    const PROXY = array('host' => 'proxy.example.test', 'port' => '3128', 'username' => 'proxy-user', 'password' => 'proxy-pass');

    public function testCurlNeverFollowsARedirectAndSpeaksHttpsOnly()
    {
        $options = MatomoHttpClient::curlOptions('POST', 'https://login.example.test/t/oauth2/v2.0/token', 'a=b', array('Content-Type' => 'application/x-www-form-urlencoded'), 30, array(), '/ca.pem');

        $this->assertFalse($options[CURLOPT_FOLLOWLOCATION]);
        $this->assertSame(0, $options[CURLOPT_MAXREDIRS]);
        $this->assertSame(CURLPROTO_HTTPS, $options[CURLOPT_PROTOCOLS]);
        $this->assertSame(CURLPROTO_HTTPS, $options[CURLOPT_REDIR_PROTOCOLS]);
        $this->assertTrue($options[CURLOPT_SSL_VERIFYPEER]);
        $this->assertSame(2, $options[CURLOPT_SSL_VERIFYHOST]);
        $this->assertSame('/ca.pem', $options[CURLOPT_CAINFO]);
        $this->assertSame('POST', $options[CURLOPT_CUSTOMREQUEST]);
        $this->assertSame('a=b', $options[CURLOPT_POSTFIELDS]);
        $this->assertSame(array('Content-Type: application/x-www-form-urlencoded'), $options[CURLOPT_HTTPHEADER]);
        $this->assertArrayNotHasKey(CURLOPT_PROXY, $options);
    }

    public function testCurlTakesMatomosProxy()
    {
        $options = MatomoHttpClient::curlOptions('PUT', 'https://upload.example.test/x', 'bytes', array(), 60, self::PROXY, '/ca.pem');

        $this->assertSame('proxy.example.test:3128', $options[CURLOPT_PROXY]);
        $this->assertSame('proxy-user:proxy-pass', $options[CURLOPT_PROXYUSERPWD]);

        $proxy = self::PROXY;
        $proxy['password'] = '';
        $options = MatomoHttpClient::curlOptions('PUT', 'https://upload.example.test/x', 'bytes', array(), 60, $proxy, '/ca.pem');
        $this->assertArrayNotHasKey(CURLOPT_PROXYUSERPWD, $options, 'like core: credentials only when both are set');
    }

    public function testFopenNeverFollowsARedirect()
    {
        $options = MatomoHttpClient::streamContextOptions('POST', '{"x":1}', array('Content-Type' => 'application/json', 'Authorization' => 'Bearer t'), 30, array(), '/ca.pem');

        $this->assertSame(0, $options['http']['follow_location']);
        $this->assertTrue($options['http']['ignore_errors'], 'a 4xx body is still read, so Microsoft\'s error reaches the log');
        $this->assertSame('POST', $options['http']['method']);
        $this->assertSame('{"x":1}', $options['http']['content']);
        $this->assertTrue($options['ssl']['verify_peer']);
        $this->assertTrue($options['ssl']['verify_peer_name']);
        $this->assertSame('/ca.pem', $options['ssl']['cafile']);
        $this->assertArrayNotHasKey('proxy', $options['http']);
        $this->assertSame(
            array('User-Agent: Matomo/Missivus', 'Content-Type: application/json', 'Authorization: Bearer t', 'Content-Length: 7'),
            $options['http']['header']
        );
    }

    public function testFopenSendsAnEmptyPostWithAZeroLength()
    {
        $options = MatomoHttpClient::streamContextOptions('POST', '', array('Authorization' => 'Bearer t'), 30, array(), '/ca.pem');

        $this->assertSame('', $options['http']['content']);
        $this->assertTrue(in_array('Content-Length: 0', $options['http']['header'], true));
        $this->assertTrue(in_array('Content-Type: application/octet-stream', $options['http']['header'], true));
    }

    public function testFopenTakesMatomosProxy()
    {
        $options = MatomoHttpClient::streamContextOptions('PUT', 'bytes', array('Content-Length' => '5'), 60, self::PROXY, '/ca.pem');

        $this->assertSame('tcp://proxy.example.test:3128', $options['http']['proxy']);
        $this->assertTrue($options['http']['request_fulluri']);
        $this->assertTrue(in_array('Proxy-Authorization: Basic ' . base64_encode('proxy-user:proxy-pass'), $options['http']['header'], true));
        $this->assertCount(1, preg_grep('/^Content-Length:/', $options['http']['header']), 'the length is not sent twice');
    }

    public function testARefusedRedirectNamesTheHostAndTheStatusOnly()
    {
        $url = 'https://graph.example.test/v1.0/users/box-canary%40example.test/sendMail?token=URL-CANARY';

        $message = MatomoHttpClient::redirectRefused($url, 307);
        $this->assertStringContainsString('graph.example.test answered with a redirect (HTTP 307)', $message);
        $this->assertStringContainsString('never follows redirects', $message);
        foreach (array('box-canary', 'URL-CANARY', 'sendMail', 'v1.0') as $part) {
            $this->assertStringNotContainsString($part, $message);
        }

        $this->assertStringNotContainsString('HTTP', MatomoHttpClient::redirectRefused($url, null));
    }
}
