<?php

/**
 * Missivus — send Matomo email through the Microsoft Graph API.
 *
 * @link    https://github.com/Missivus/missivus-matomo
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Missivus\tests\Unit;

use PHPUnit\Framework\TestCase;
use Piwik\Plugins\Missivus\tests\Framework\ArrayTokenCache;
use Piwik\Plugins\Missivus\tests\Framework\FakeHttpClient;
use Solvetus\Missivus\Auth\Credentials;
use Solvetus\Missivus\Auth\TokenProvider;
use Solvetus\Missivus\Exception\GraphException;
use Solvetus\Missivus\Redactor;

require_once __DIR__ . '/../Framework/Doubles.php';

/**
 * The house rule is that a secret never reaches a log file. These are the tests that hold it.
 *
 * @group Missivus
 */
class RedactorTest extends TestCase
{
    public function testAKnownSecretIsBlankedWhereverItAppears()
    {
        $redactor = new Redactor(array('super-secret-value'));

        $result = $redactor->redact('sending with super-secret-value now');

        $this->assertStringNotContainsString('super-secret-value', $result);
        $this->assertStringContainsString(Redactor::MASK, $result);
    }

    public function testAnAccessTokenInAJsonBodyIsBlankedEvenThoughWeNeverHeldIt()
    {
        $redactor = new Redactor();

        $result = $redactor->redact('{"access_token":"eyJ0eXAiOiJKV1QifQ.payload.signature","expires_in":3600}');

        $this->assertStringNotContainsString('eyJ0eXAiOiJKV1QifQ', $result);
        $this->assertStringContainsString('expires_in', $result, 'Harmless fields survive');
    }

    public function testFormEncodedCredentialsAreBlanked()
    {
        $redactor = new Redactor();

        $result = $redactor->redact('grant_type=client_credentials&client_secret=abcd1234efgh&scope=.default');

        $this->assertStringNotContainsString('abcd1234efgh', $result);
        $this->assertStringContainsString('grant_type=client_credentials', $result);
        $this->assertStringContainsString('scope=.default', $result);
    }

    public function testCredentialsInsideAUrlAreBlanked()
    {
        $redactor = new Redactor();

        $result = $redactor->redact('refusing https://admin:hunter2-correct-horse@login.evil.test as a base URL');

        $this->assertStringNotContainsString('hunter2-correct-horse', $result);
        $this->assertStringNotContainsString('admin', $result);
        $this->assertStringContainsString('login.evil.test', $result, 'The host survives, and is the useful part');
    }

    public function testAnEmailAddressIsNotMistakenForUrlCredentials()
    {
        $redactor = new Redactor();

        $text = 'Missivus: forcing From to noreply@example.com; see https://graph.example.test/v1.0/users/noreply@example.com/sendMail';
        $result = $redactor->redact($text);

        $this->assertSame($text, $result, 'A mailbox is not a credential and must not be mangled');
    }

    public function testSecretLookingQueryParametersAreBlankedWhereverTheyAppear()
    {
        $redactor = new Redactor();

        $result = $redactor->redact(
            'https://login.evil.test/?access_token=TOKEN-VALUE&client_secret=SECRET-VALUE&code=CODE-VALUE&tenant=contoso'
        );

        $this->assertStringNotContainsString('TOKEN-VALUE', $result);
        $this->assertStringNotContainsString('SECRET-VALUE', $result);
        $this->assertStringNotContainsString('CODE-VALUE', $result);
        $this->assertStringContainsString('tenant=contoso', $result, 'Harmless parameters survive');
    }

    public function testAUrlFragmentIsBlanked()
    {
        $redactor = new Redactor();

        $result = $redactor->redact('base URL was https://login.evil.test/#FRAGMENT-VALUE');

        $this->assertStringNotContainsString('FRAGMENT-VALUE', $result);
        $this->assertStringContainsString('login.evil.test', $result);
    }

    public function testABearerHeaderIsBlanked()
    {
        $redactor = new Redactor();

        $result = $redactor->redact('Authorization: Bearer abcdefghijklmnop1234567890');

        $this->assertStringNotContainsString('abcdefghijklmnop1234567890', $result);
    }

    public function testABareJwtIsBlanked()
    {
        $redactor = new Redactor();

        $result = $redactor->redact('assertion was eyJhbGciOiJQUzI1NiJ9.eyJpc3MiOiJ4In0.c2lnbmF0dXJl done');

        $this->assertStringNotContainsString('eyJhbGciOiJQUzI1NiJ9', $result);
        $this->assertStringContainsString('assertion was', $result);
    }

    public function testAVeryLongBodyIsTruncatedBeforeBeingLogged()
    {
        $redactor = new Redactor();

        $result = $redactor->redactBody(str_repeat('x', 5000));

        $this->assertStringContainsString('(truncated)', $result);
        $this->assertTrue(strlen($result) < 2100);
    }

    public function testASecretStraddlingTheCutLeavesNoFragmentBehind()
    {
        // Every offset that puts the 2,000-byte cut somewhere inside the secret. Cutting first left
        // a prefix that no longer equalled the literal, so nothing recognised it.
        $secret = 'STRADDLE-super-secret-value';
        $redactor = new Redactor(array($secret));

        for ($inside = 1; $inside < strlen($secret); $inside++) {
            $result = $redactor->redactBody(str_repeat('x', 2000 - $inside) . $secret . str_repeat('y', 500));

            $this->assertStringNotContainsString('S', $result, 'Cut ' . $inside . ' bytes into the secret');
        }
    }

    public function testATokenStraddlingTheCutLeavesNoFragmentBehind()
    {
        $redactor = new Redactor();
        $jwt = 'eyJhbGciOiJQUzI1NiJ9.' . str_repeat('QUJD', 100) . '.c2lnbmF0dXJl';

        $bare = $redactor->redactBody(str_repeat('x', 1900) . ' ' . $jwt . str_repeat(' y', 300));
        $json = $redactor->redactBody('{"pad":"' . str_repeat('x', 1900) . '","access_token":"opaque-' . str_repeat('QUJD', 100) . '"}');

        $this->assertStringNotContainsString('eyJ', $bare);
        $this->assertStringNotContainsString('QUJD', $bare);
        $this->assertStringNotContainsString('opaque', $json);
        $this->assertStringNotContainsString('QUJD', $json);
    }

    public function testTheAadstsCodeInAMicrosoftErrorUriSurvives()
    {
        $redactor = new Redactor();

        foreach (array(
            '{"error_codes":[90002],"error_uri":"https://login.microsoftonline.com/error?code=90002"}',
            '{"error_uri":"https:\\/\\/login.microsoftonline.com\\/error?code=7000215"}',
            'see https://login.microsoftonline.us/error?code=700027 for details',
        ) as $text) {
            $this->assertSame($text, $redactor->redact($text), 'An AADSTS code is public documentation, not a secret');
        }
    }

    public function testEveryOtherCodeParameterIsStillBlanked()
    {
        $redactor = new Redactor();

        foreach (array(
            'https://app.example.test/callback?code=0.AXkA-authorisation',
            'https://login.example.test/error?code=0.AXkA-authorisation',
            'https://login.example.test/error?code=90002-authorisation',
            'https://login.example.test/error?state=x&code=123456',
            'grant_type=authorization_code&code=123456',
            'one-time code=123456',
        ) as $text) {
            $result = $redactor->redact($text);

            $this->assertStringContainsString('code=' . Redactor::MASK, $result, $text);
            $this->assertStringNotContainsString('authorisation', str_replace('authorization_code', '', $result), $text);
        }

        $this->assertStringNotContainsString(
            'SECRET-VALUE',
            $redactor->redact('https://login.example.test/error?code=90002&client_secret=SECRET-VALUE'),
            'The exemption covers the code and nothing after it'
        );
    }

    public function testAnEntraErrorEchoingTheSecretDoesNotLeakItThroughTheException()
    {
        $http = new FakeHttpClient();
        $http->queueRaw(400, '{"error":"invalid_client","error_description":"secret super-secret-value rejected"}');

        $credentials = (new Credentials('tenant-id', 'client-id', Credentials::METHOD_SECRET))
            ->withClientSecret('super-secret-value');

        $provider = new TokenProvider(
            $credentials,
            $http,
            new ArrayTokenCache(),
            new Redactor($credentials->getSecretLiterals()),
            'https://login.example.test'
        );

        try {
            $provider->getToken();
            $this->fail('Expected a GraphException');
        } catch (GraphException $e) {
            $this->assertStringNotContainsString('super-secret-value', $e->getMessage());
            $this->assertStringContainsString('invalid_client', $e->getMessage(), 'The useful part survives');
        }
    }

    public function testCredentialsNeverRenderTheirSecret()
    {
        $credentials = (new Credentials('tenant-id', 'client-id', Credentials::METHOD_SECRET))
            ->withClientSecret('super-secret-value');

        $this->assertStringNotContainsString('super-secret-value', (string) $credentials);
        $this->assertStringNotContainsString('super-secret-value', print_r($credentials->__debugInfo(), true));
        $this->assertStringContainsString('tenant-id', (string) $credentials);
    }

    public function testAnUploadUrlIsBlankedBecauseItIsItselfACredential()
    {
        $redactor = new Redactor();

        $body = '{"uploadUrl":"https://outlook.example.test/upload/AQMkAGY-capability","expirationDateTime":"2026-08-17T12:00:00Z"}';

        $result = $redactor->redact($body);

        $this->assertStringNotContainsString('AQMkAGY-capability', $result);
        $this->assertStringContainsString('expirationDateTime', $result, 'Harmless fields survive');
    }
}
