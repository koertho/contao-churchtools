<?php

declare(strict_types=1);

namespace Koertho\ContaoChurchTools\Tests\Login\OAuth;

use Koertho\ContaoChurchTools\ChurchToolsBundle;
use Koertho\ContaoChurchTools\Login\Config\OAuthClientConfig;
use Koertho\ContaoChurchTools\Login\OAuth\OAuthClient;
use Koertho\ContaoChurchTools\Login\OAuth\OAuthException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class OAuthClientTest extends TestCase
{
    public function testBuildCodeChallengeMatchesRfc7636Vector(): void
    {
        $client = new OAuthClient(new MockHttpClient());

        self::assertSame(
            'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM',
            $client->buildCodeChallenge('dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk'),
        );
    }

    public function testBuildAuthorizationUrl(): void
    {
        $client = new OAuthClient(new MockHttpClient());
        $config = self::config(instanceUrl: 'https://churchtools.example.org/');

        $url = $client->buildAuthorizationUrl(
            $config,
            'https://site.example.org/_churchtools/oauth/callback',
            'state value',
            'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk',
        );

        self::assertStringStartsWith('https://churchtools.example.org/oauth/authorize?', $url);
        self::assertStringContainsString('state=state%20value', $url);

        parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);
        self::assertSame('code', $query['response_type'] ?? null);
        self::assertSame('client-123', $query['client_id'] ?? null);
        self::assertSame('https://site.example.org/_churchtools/oauth/callback', $query['redirect_uri'] ?? null);
        self::assertSame('state value', $query['state'] ?? null);
        self::assertSame('E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM', $query['code_challenge'] ?? null);
        self::assertSame('S256', $query['code_challenge_method'] ?? null);
        self::assertArrayNotHasKey('scope', $query);
    }

    public static function invalidAuthUrlInputs(): iterable
    {
        yield 'disabled config' => [self::config(enabled: false), 'https://site.example.org/cb', 'st', 'ver'];
        yield 'http origin' => [self::config(instanceUrl: 'http://example.org'), 'https://site.example.org/cb', 'st', 'ver'];
        yield 'origin with user' => [self::config(instanceUrl: 'https://secret@example.org'), 'https://site.example.org/cb', 'st', 'ver'];
        yield 'origin with pass' => [self::config(instanceUrl: 'https://user:secret@example.org'), 'https://site.example.org/cb', 'st', 'ver'];
        yield 'origin with path' => [self::config(instanceUrl: 'https://example.org/sub'), 'https://site.example.org/cb', 'st', 'ver'];
        yield 'origin with query' => [self::config(instanceUrl: 'https://example.org?a=1'), 'https://site.example.org/cb', 'st', 'ver'];
        yield 'origin with fragment' => [self::config(instanceUrl: 'https://example.org#frag'), 'https://site.example.org/cb', 'st', 'ver'];
        yield 'empty origin' => [self::config(instanceUrl: ''), 'https://site.example.org/cb', 'st', 'ver'];
        yield 'empty client id' => [self::config(clientId: '   '), 'https://site.example.org/cb', 'st', 'ver'];
        yield 'client id control char' => [self::config(clientId: "id\n"), 'https://site.example.org/cb', 'st', 'ver'];
        yield 'empty redirect uri' => [self::config(), '', 'st', 'ver'];
        yield 'relative redirect uri' => [self::config(), '/_churchtools/oauth/callback', 'st', 'ver'];
        yield 'ftp redirect uri' => [self::config(), 'ftp://site.example.org/cb', 'st', 'ver'];
        yield 'fragment in redirect uri' => [self::config(), 'https://site.example.org/cb#frag', 'st', 'ver'];
        yield 'empty state' => [self::config(), 'https://site.example.org/cb', '   ', 'ver'];
        yield 'empty verifier' => [self::config(), 'https://site.example.org/cb', 'st', '   '];
    }

    #[DataProvider('invalidAuthUrlInputs')]
    public function testBuildAuthorizationUrlRejectsInvalidInputs(
        OAuthClientConfig $config,
        string $redirectUri,
        string $state,
        string $verifier,
    ): void {
        $http = new MockHttpClient();
        $client = new OAuthClient($http);

        try {
            $client->buildAuthorizationUrl($config, $redirectUri, $state, $verifier);
            self::fail('Expected configuration exception.');
        } catch (OAuthException $e) {
            self::assertSame(OAuthException::CATEGORY_CONFIGURATION, $e->category);
            self::assertSame(0, $http->getRequestsCount());
        }
    }

    public function testParseCallbackCode(): void
    {
        $client = new OAuthClient(new MockHttpClient());

        self::assertSame('code-abc', $client->parseCallbackCode('  code-abc  ', null));

        try {
            $client->parseCallbackCode(null, 'access_denied');
            self::fail('Expected access_denied exception.');
        } catch (OAuthException $e) {
            self::assertSame(OAuthException::CATEGORY_ACCESS_DENIED, $e->category);
        }

        try {
            $client->parseCallbackCode(null, 'server_error_internal_detail');
            self::fail('Expected provider error exception.');
        } catch (OAuthException $e) {
            self::assertSame(OAuthException::CATEGORY_PROVIDER_ERROR, $e->category);
            self::assertStringNotContainsString('server_error_internal_detail', (string) $e);
        }

        foreach ([null, '', '   '] as $missingCode) {
            try {
                $client->parseCallbackCode($missingCode, null);
                self::fail('Expected missing code exception.');
            } catch (OAuthException $e) {
                self::assertSame(OAuthException::CATEGORY_PROVIDER_ERROR, $e->category);
            }
        }
    }

    public function testFetchUserInfoForCodeConfidentialClientAndPhase0Fixture(): void
    {
        $step = 0;
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$step): MockResponse {
            ++$step;
            self::assertSame(0, $options['max_redirects']);
            self::assertArrayNotHasKey('cookie', $options['normalized_headers']);

            if (1 === $step) {
                self::assertSame('POST', $method);
                self::assertSame('https://churchtools.example.org/oauth/access_token', $url);
                self::assertContains('Accept: application/json', $options['headers']);
                self::assertContains('User-Agent: '.ChurchToolsBundle::USER_AGENT, $options['headers']);

                parse_str((string) ($options['body'] ?? ''), $form);
                self::assertSame([
                    'grant_type' => 'authorization_code',
                    'client_id' => 'client-123',
                    'redirect_uri' => 'https://site.example.org/_churchtools/oauth/callback',
                    'code' => 'auth-code-secret',
                    'code_verifier' => 'verifier-secret',
                    'client_secret' => 'client-secret-xyz',
                ], $form);

                return new MockResponse(json_encode([
                    'token_type' => 'Bearer',
                    'expires_in' => 3600,
                    'access_token' => 'access-token-secret',
                    'refresh_token' => 'refresh-token-secret',
                ], \JSON_THROW_ON_ERROR));
            }

            self::assertSame('GET', $method);
            self::assertSame('https://churchtools.example.org/oauth/userinfo', $url);
            self::assertContains('Authorization: Bearer access-token-secret', $options['headers']);
            self::assertContains('Accept: application/json', $options['headers']);
            self::assertContains('User-Agent: '.ChurchToolsBundle::USER_AGENT, $options['headers']);

            $record = [
                'id' => 12345,
                'sub' => 12345,
                'firstName' => 'Max',
                'lastName' => 'Mustermann',
                'email' => 'max@example.invalid',
                'imageUrl' => null,
                'photoURL' => null,
                'displayName' => 'Max Mustermann',
                'userName' => 'mmustermann',
                'groups' => [' Technik ', 'Hauskreis Nord'],
                'roles' => ['Technik_Leiter', 'Technik', ''],
            ];

            return new MockResponse(json_encode(['data' => $record] + $record, \JSON_THROW_ON_ERROR));
        });

        $userInfo = (new OAuthClient($http))->fetchUserInfoForCode(
            self::config(),
            'auth-code-secret',
            'https://site.example.org/_churchtools/oauth/callback',
            'verifier-secret',
        );

        self::assertSame(2, $http->getRequestsCount());
        self::assertSame(12345, $userInfo->id);
        self::assertSame('Max', $userInfo->firstName);
        self::assertSame('Mustermann', $userInfo->lastName);
        self::assertSame('max@example.invalid', $userInfo->email);
        self::assertSame('mmustermann', $userInfo->userName);
        self::assertSame(['Technik', 'Hauskreis Nord', 'Technik_Leiter'], $userInfo->groups);
        self::assertFalse($userInfo->isArchived);
    }

    public function testFetchUserInfoForCodePublicClientOmitsClientSecret(): void
    {
        $step = 0;
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$step): MockResponse {
            ++$step;
            if (1 === $step) {
                parse_str((string) ($options['body'] ?? ''), $form);
                self::assertArrayNotHasKey('client_secret', $form);

                return new MockResponse('{"token_type":"Bearer","access_token":"tok"}');
            }

            return new MockResponse('{"id":7,"email":"public@example.invalid"}');
        });

        $userInfo = (new OAuthClient($http))->fetchUserInfoForCode(
            self::config(clientSecret: ''),
            'code-1',
            'https://site.example.org/_churchtools/oauth/callback',
            'verifier-1',
        );

        self::assertSame(7, $userInfo->id);
        self::assertSame('public@example.invalid', $userInfo->email);
        self::assertNull($userInfo->groups);
    }

    public function testUserInfoEdgeCases(): void
    {
        $longUtf8 = str_repeat('ä', 270);

        // Top-level only, sub fallback, empty groups/roles -> [], archived true, >255 name truncation
        $http = new MockHttpClient([
            new MockResponse('{"access_token":"tok"}'),
            new MockResponse(json_encode([
                'sub' => '42',
                'firstName' => '  '.$longUtf8.'  ',
                'lastName' => null,
                'email' => '  user@example.invalid  ',
                'userName' => '   ',
                'groups' => [],
                'roles' => [],
                'isArchived' => true,
            ], \JSON_THROW_ON_ERROR)),
        ]);

        $userInfo = (new OAuthClient($http))->fetchUserInfoForCode(
            self::config(),
            'code-1',
            'https://site.example.org/_churchtools/oauth/callback',
            'verifier-1',
        );

        self::assertSame(42, $userInfo->id);
        self::assertSame(255, mb_strlen($userInfo->firstName, 'UTF-8'));
        self::assertSame('', $userInfo->lastName);
        self::assertSame('user@example.invalid', $userInfo->email);
        self::assertNull($userInfo->userName);
        self::assertSame([], $userInfo->groups);
        self::assertTrue($userInfo->isArchived);

        // Groups null & roles null -> groups null (skip group sync)
        $httpNullGroups = new MockHttpClient([
            new MockResponse('{"access_token":"tok"}'),
            new MockResponse('{"id":9,"email":"user@example.invalid","groups":null,"roles":null}'),
        ]);

        $userInfoNull = (new OAuthClient($httpNullGroups))->fetchUserInfoForCode(
            self::config(),
            'code-1',
            'https://site.example.org/_churchtools/oauth/callback',
            'verifier-1',
        );

        self::assertNull($userInfoNull->groups);
    }

    public static function tokenExchangeFailureCases(): iterable
    {
        foreach ([302, 400, 401, 403, 429, 500] as $status) {
            yield 'HTTP '.$status => [new MockResponse('private-body client-secret-xyz', ['http_code' => $status])];
        }
        yield 'malformed JSON' => [new MockResponse('not-json client-secret-xyz')];
        yield 'scalar JSON' => [new MockResponse('"client-secret-xyz"')];
        yield 'missing access_token' => [new MockResponse('{"token_type":"Bearer","expires_in":3600}')];
        yield 'empty access_token' => [new MockResponse('{"token_type":"Bearer","access_token":""}')];
        yield 'control char access_token' => [new MockResponse('{"token_type":"Bearer","access_token":"tok\r\nX-Inject: 1"}')];
        yield 'wrong token_type' => [new MockResponse('{"token_type":"Basic","access_token":"tok"}')];
        yield 'transport exception' => [new MockResponse([new TransportException('client-secret-xyz private-body')])];
        yield 'timeout' => [new MockResponse((static function () { yield ''; })())];
        yield 'oversized body' => [new MockResponse(str_repeat('a', 1048577))];
    }

    #[DataProvider('tokenExchangeFailureCases')]
    public function testTokenExchangeFailuresDoNotLeak(MockResponse $response): void
    {
        $http = new MockHttpClient($response);

        try {
            (new OAuthClient($http))->fetchUserInfoForCode(
                self::config(),
                'auth-code-secret',
                'https://site.example.org/_churchtools/oauth/callback',
                'verifier-secret',
            );
            self::fail('Expected token exchange failure.');
        } catch (OAuthException $e) {
            self::assertSame(OAuthException::CATEGORY_TOKEN_EXCHANGE, $e->category);
            self::assertNull($e->getPrevious());
            self::assertStringNotContainsString('client-secret-xyz', (string) $e);
            self::assertStringNotContainsString('auth-code-secret', (string) $e);
            self::assertStringNotContainsString('verifier-secret', (string) $e);
            self::assertStringNotContainsString('private-body', (string) $e);
            self::assertSame(1, $http->getRequestsCount());
        }
    }

    public static function userInfoFailureCases(): iterable
    {
        foreach ([302, 401, 403, 429, 500] as $status) {
            yield 'HTTP '.$status => [new MockResponse('pii-secret-body access-token-secret', ['http_code' => $status])];
        }
        yield 'malformed JSON' => [new MockResponse('pii-secret-body')];
        yield 'scalar JSON' => [new MockResponse('"pii-secret-body"')];
        yield 'missing id' => [new MockResponse('{"email":"a@example.invalid"}')];
        yield 'zero id' => [new MockResponse('{"id":0,"email":"a@example.invalid"}')];
        yield 'negative id' => [new MockResponse('{"id":-5,"email":"a@example.invalid"}')];
        yield 'bool id' => [new MockResponse('{"id":true,"email":"a@example.invalid"}')];
        yield 'float id' => [new MockResponse('{"id":1.5,"email":"a@example.invalid"}')];
        yield 'non-digit string id' => [new MockResponse('{"id":"12abc","email":"a@example.invalid"}')];
        yield 'missing email' => [new MockResponse('{"id":1}')];
        yield 'invalid email' => [new MockResponse('{"id":1,"email":"not-an-email"}')];
        yield 'too long email' => [new MockResponse('{"id":1,"email":"'.str_repeat('a', 250).'@b.de"}')];
        yield 'non-string firstName' => [new MockResponse('{"id":1,"email":"a@example.invalid","firstName":123}')];
        yield 'non-string lastName' => [new MockResponse('{"id":1,"email":"a@example.invalid","lastName":[]}')];
        yield 'non-string userName' => [new MockResponse('{"id":1,"email":"a@example.invalid","userName":false}')];
        yield 'non-bool isArchived' => [new MockResponse('{"id":1,"email":"a@example.invalid","isArchived":"yes"}')];
        yield 'non-array groups' => [new MockResponse('{"id":1,"email":"a@example.invalid","groups":"Technik"}')];
        yield 'non-array roles' => [new MockResponse('{"id":1,"email":"a@example.invalid","roles":"Technik_Leiter"}')];
        yield 'non-string group item' => [new MockResponse('{"id":1,"email":"a@example.invalid","groups":[123]}')];
        yield 'non-string role item' => [new MockResponse('{"id":1,"email":"a@example.invalid","roles":[false]}')];
        yield 'transport exception' => [new MockResponse([new TransportException('pii-secret-body access-token-secret')])];
        yield 'timeout' => [new MockResponse((static function () { yield ''; })())];
        yield 'oversized body' => [new MockResponse(str_repeat('a', 1048577))];
    }

    #[DataProvider('userInfoFailureCases')]
    public function testUserInfoFailuresDoNotLeak(MockResponse $userInfoResponse): void
    {
        $step = 0;
        $http = new MockHttpClient(static function () use (&$step, $userInfoResponse): MockResponse {
            ++$step;
            if (1 === $step) {
                return new MockResponse('{"token_type":"Bearer","access_token":"access-token-secret"}');
            }

            return $userInfoResponse;
        });

        try {
            (new OAuthClient($http))->fetchUserInfoForCode(
                self::config(),
                'auth-code-secret',
                'https://site.example.org/_churchtools/oauth/callback',
                'verifier-secret',
            );
            self::fail('Expected userinfo failure.');
        } catch (OAuthException $e) {
            self::assertSame(OAuthException::CATEGORY_USERINFO, $e->category);
            self::assertNull($e->getPrevious());
            self::assertStringNotContainsString('client-secret-xyz', (string) $e);
            self::assertStringNotContainsString('auth-code-secret', (string) $e);
            self::assertStringNotContainsString('verifier-secret', (string) $e);
            self::assertStringNotContainsString('access-token-secret', (string) $e);
            self::assertStringNotContainsString('pii-secret-body', (string) $e);
            self::assertSame(2, $http->getRequestsCount());
        }
    }

    public static function invalidFetchInputs(): iterable
    {
        yield 'disabled config' => [self::config(enabled: false), 'code', 'https://site.example.org/cb', 'ver'];
        yield 'unsafe origin' => [self::config(instanceUrl: 'http://example.org'), 'code', 'https://site.example.org/cb', 'ver'];
        yield 'invalid redirect uri' => [self::config(), 'code', '/cb', 'ver'];
        yield 'empty code' => [self::config(), '   ', 'https://site.example.org/cb', 'ver'];
        yield 'empty verifier' => [self::config(), 'code', 'https://site.example.org/cb', '   '];
    }

    #[DataProvider('invalidFetchInputs')]
    public function testInvalidFetchInputsMakeZeroRequests(
        OAuthClientConfig $config,
        string $code,
        string $redirectUri,
        string $verifier,
    ): void {
        $http = new MockHttpClient();

        try {
            (new OAuthClient($http))->fetchUserInfoForCode($config, $code, $redirectUri, $verifier);
            self::fail('Expected configuration exception.');
        } catch (OAuthException $e) {
            self::assertSame(OAuthException::CATEGORY_CONFIGURATION, $e->category);
            self::assertSame(0, $http->getRequestsCount());
        }
    }

    private static function config(
        bool $enabled = true,
        string $instanceUrl = 'https://churchtools.example.org',
        string $clientId = 'client-123',
        string $clientSecret = 'client-secret-xyz',
    ): OAuthClientConfig {
        return new OAuthClientConfig(
            enabled: $enabled,
            instanceUrl: $instanceUrl,
            clientId: $clientId,
            clientSecret: $clientSecret,
        );
    }
}
