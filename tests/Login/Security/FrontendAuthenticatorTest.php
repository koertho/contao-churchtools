<?php

declare(strict_types=1);

namespace Koertho\ContaoChurchTools\Tests\Login\Security;

use Contao\CoreBundle\Framework\Adapter;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\CoreBundle\Monolog\ContaoContext;
use Contao\CoreBundle\Routing\ContentUrlGenerator;
use Contao\FrontendUser;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Koertho\ContaoChurchTools\Controller\OAuthController;
use Koertho\ContaoChurchTools\Login\Config\ClientConfigResolverInterface;
use Koertho\ContaoChurchTools\Login\Config\OAuthClientConfig;
use Koertho\ContaoChurchTools\Login\Config\StaticClientConfigResolver;
use Koertho\ContaoChurchTools\Login\OAuth\OAuthClient;
use Koertho\ContaoChurchTools\Login\OAuth\StateStorage;
use Koertho\ContaoChurchTools\Login\Provisioning\MemberProvisioner;
use Koertho\ContaoChurchTools\Login\Security\ChurchToolsToken;
use Koertho\ContaoChurchTools\Login\Security\FrontendAuthenticator;
use Koertho\ContaoChurchTools\Login\Security\TargetUrlResolver;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Exception\DisabledException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;
use Symfony\Component\Security\Http\Authenticator\InteractiveAuthenticatorInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\RememberMeBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;
use Symfony\Component\Security\Http\Util\TargetPathTrait;

final class FrontendAuthenticatorTest extends TestCase
{
    use TargetPathTrait;

    public function testInterfacesAndSupportsConditions(): void
    {
        $authenticator = $this->createAuthenticator(
            new MockHttpClient(),
            $this->createDatabase(),
            self::config(enabled: true),
        );

        self::assertInstanceOf(InteractiveAuthenticatorInterface::class, $authenticator);
        self::assertNotInstanceOf(AuthenticationEntryPointInterface::class, $authenticator);
        self::assertTrue($authenticator->isInteractive());

        $callbackGet = Request::create('https://site.example.org/_churchtools/oauth/callback?code=c&state=s', 'GET');
        $callbackGet->attributes->set('_route', OAuthController::ROUTE_CALLBACK);
        self::assertTrue($authenticator->supports($callbackGet));

        $errorCallbackGet = Request::create('https://site.example.org/_churchtools/oauth/callback?error=access_denied&state=s', 'GET');
        $errorCallbackGet->attributes->set('_route', OAuthController::ROUTE_CALLBACK);
        self::assertTrue($authenticator->supports($errorCallbackGet));

        $callbackPost = Request::create('https://site.example.org/_churchtools/oauth/callback', 'POST');
        $callbackPost->attributes->set('_route', OAuthController::ROUTE_CALLBACK);
        self::assertFalse($authenticator->supports($callbackPost));

        $otherRoute = Request::create('https://site.example.org/_churchtools/oauth/start', 'GET');
        $otherRoute->attributes->set('_route', OAuthController::ROUTE_START);
        self::assertFalse($authenticator->supports($otherRoute));

        $disabled = $this->createAuthenticator(
            new MockHttpClient(),
            $this->createDatabase(),
            self::config(enabled: false),
        );
        self::assertFalse($disabled->supports($callbackGet));
    }

    public function testAuthenticateHappyPathProvisionsMemberEnablesRememberMeAndCreatesChurchToolsToken(): void
    {
        $db = $this->createDatabase();
        $http = new MockHttpClient([
            new MockResponse('{"token_type":"Bearer","access_token":"secret-access-token"}'),
            new MockResponse('{"id":42,"firstName":"Max","lastName":"Test","email":"max@example.invalid","groups":["Technik"]}'),
        ]);
        $stateStorage = new StateStorage(600, static fn (): int => 1700000000);
        $user = self::frontendUser(['id' => 1, 'username' => 'ct_42', 'groups' => null, 'currentLogin' => 1690000000]);

        $authenticator = $this->createAuthenticator(
            $http,
            $db,
            self::config(rememberMe: true),
            $stateStorage,
            static fn (string $identifier): FrontendUser => $user,
        );

        $session = new Session(new MockArraySessionStorage());
        $oauthState = $stateStorage->create($session, null, '/members', '/login');

        $request = Request::create('https://site.example.org/_churchtools/oauth/callback?code=auth-code&state='.$oauthState->state);
        $request->setSession($session);

        $passport = $authenticator->authenticate($request);

        self::assertInstanceOf(SelfValidatingPassport::class, $passport);
        self::assertTrue($passport->hasBadge(RememberMeBadge::class));
        /** @var RememberMeBadge $rememberBadge */
        $rememberBadge = $passport->getBadge(RememberMeBadge::class);
        self::assertTrue($rememberBadge->isEnabled());
        self::assertSame($user, $passport->getUser());
        self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM tl_member WHERE ct_person_id = 42'));

        $token = $authenticator->createToken($passport, 'contao_frontend');
        self::assertInstanceOf(ChurchToolsToken::class, $token);
        self::assertNotSame(PostAuthenticationToken::class, $token::class);
    }

    public function testAuthenticateOmitsRememberMeBadgeWhenDisabled(): void
    {
        $db = $this->createDatabase();
        $http = new MockHttpClient([
            new MockResponse('{"token_type":"Bearer","access_token":"tok"}'),
            new MockResponse('{"id":7,"firstName":"Eva","lastName":"Muster","email":"eva@example.invalid","groups":[]}'),
        ]);
        $stateStorage = new StateStorage(600, static fn (): int => 1700000000);
        $user = self::frontendUser(['id' => 1, 'username' => 'ct_7']);

        $authenticator = $this->createAuthenticator(
            $http,
            $db,
            self::config(rememberMe: false),
            $stateStorage,
            static fn (): FrontendUser => $user,
        );

        $session = new Session(new MockArraySessionStorage());
        $oauthState = $stateStorage->create($session);
        $request = Request::create('https://site.example.org/_churchtools/oauth/callback?code=c&state='.$oauthState->state);
        $request->setSession($session);

        $passport = $authenticator->authenticate($request);
        self::assertFalse($passport->hasBadge(RememberMeBadge::class));
    }

    public function testRateLimitConsumesFailuresOnlyAndRejectsBeforeConsumingStateOrCallingChurchTools(): void
    {
        $db = $this->createDatabase();
        $http = new MockHttpClient();
        $stateStorage = new StateStorage(600, static fn (): int => 1700000000);
        $rateLimiter = new RateLimiterFactory(
            ['id' => 'test', 'policy' => 'sliding_window', 'limit' => 1, 'interval' => '5 minutes'],
            new InMemoryStorage(),
        );

        $authenticator = $this->createAuthenticator($http, $db, self::config(), $stateStorage, rateLimiter: $rateLimiter);

        $session = new Session(new MockArraySessionStorage());

        // 1st failed attempt consumes the single allowed failure token.
        $firstBadRequest = Request::create('https://site.example.org/_churchtools/oauth/callback?code=c&state=wrong', server: ['REMOTE_ADDR' => '127.0.0.1']);
        $firstBadRequest->setSession($session);
        try {
            $authenticator->authenticate($firstBadRequest);
            self::fail('Expected invalid state failure.');
        } catch (\Throwable $e) {
            $authenticator->onAuthenticationFailure($firstBadRequest, $e);
        }
        $session->getFlashBag()->clear();

        // 2nd attempt is rejected immediately without consuming the valid pending state or calling ChurchTools.
        $oauthState = $stateStorage->create($session, failurePath: 'https://site.example.org/login');
        $request = Request::create('https://site.example.org/_churchtools/oauth/callback?code=c&state='.$oauthState->state, server: ['REMOTE_ADDR' => '127.0.0.1']);
        $request->setSession($session);

        $response = null;
        try {
            $authenticator->authenticate($request);
            self::fail('Expected rate limit failure.');
        } catch (\Throwable $e) {
            self::assertSame(0, $http->getRequestsCount());
            self::assertTrue($session->has('_churchtools_oauth_state'));
            $response = $authenticator->onAuthenticationFailure($request, $e);
        }

        self::assertSame([FrontendAuthenticator::ERROR_RATE_LIMITED], $session->getFlashBag()->get(FrontendAuthenticator::FLASH_ERROR_KEY));
        self::assertSame('https://site.example.org/', $response->headers->get('Location'));
        self::assertSame(0, $rateLimiter->create('127.0.0.1')->consume(0)->getRemainingTokens());
    }

    public function testSuccessfulLoginsFromSharedNatIpDoNotConsumeRateLimitTokens(): void
    {
        $db = $this->createDatabase();
        $responses = [];
        for ($i = 0; $i < 4; ++$i) {
            $responses[] = new MockResponse('{"token_type":"Bearer","access_token":"tok"}');
            $responses[] = new MockResponse('{"id":42,"firstName":"Max","lastName":"Test","email":"max@example.invalid","groups":[]}');
        }
        $http = new MockHttpClient($responses);
        $stateStorage = new StateStorage(600, static fn (): int => 1700000000);
        $rateLimiter = new RateLimiterFactory(
            ['id' => 'test', 'policy' => 'sliding_window', 'limit' => 2, 'interval' => '5 minutes'],
            new InMemoryStorage(),
        );

        $user = new class(['id' => 1, 'username' => 'ct_42', 'groups' => null, 'currentLogin' => 0]) extends FrontendUser {
            /** @param array<string, mixed> $data */
            public function __construct(array $data)
            {
                $this->arrData = $data;
            }

            public function save(): void
            {
            }
        };

        $authenticator = $this->createAuthenticator(
            $http,
            $db,
            self::config(),
            $stateStorage,
            static fn (): FrontendUser => $user,
            rateLimiter: $rateLimiter,
        );
        $session = new Session(new MockArraySessionStorage());

        for ($i = 0; $i < 4; ++$i) {
            $oauthState = $stateStorage->create($session);
            $request = Request::create(
                'https://site.example.org/_churchtools/oauth/callback?code=c&state='.$oauthState->state,
                server: ['REMOTE_ADDR' => '198.51.100.10'],
            );
            $request->setSession($session);

            $passport = $authenticator->authenticate($request);
            self::assertInstanceOf(SelfValidatingPassport::class, $passport);
            $token = $authenticator->createToken($passport, 'contao_frontend');
            $response = $authenticator->onAuthenticationSuccess($request, $token, 'contao_frontend');
            self::assertSame(Response::HTTP_FOUND, $response->getStatusCode());
        }

        self::assertSame(2, $rateLimiter->create('198.51.100.10')->consume(0)->getRemainingTokens());
    }

    public function testExpiredMatchingStateRedirectsToSavedFailurePath(): void
    {
        $now = 1700000000;
        $stateStorage = new StateStorage(600, static function () use (&$now): int {
            return $now;
        });
        $http = new MockHttpClient();
        $authenticator = $this->createAuthenticator($http, $this->createDatabase(), self::config(), $stateStorage);

        $session = new Session(new MockArraySessionStorage());
        $expiredState = $stateStorage->create($session, null, '/members', 'https://site.example.org/login');

        $now = 1700000601;
        $request = Request::create('https://site.example.org/_churchtools/oauth/callback?code=c&state='.$expiredState->state);
        $request->setSession($session);

        try {
            $authenticator->authenticate($request);
            self::fail('Expected expired state failure.');
        } catch (\Throwable $e) {
            self::assertSame(0, $http->getRequestsCount());
            self::assertFalse($session->has('_churchtools_oauth_state'));
            $response = $authenticator->onAuthenticationFailure($request, $e);
        }

        self::assertSame('https://site.example.org/login', $response->headers->get('Location'));
        self::assertSame([FrontendAuthenticator::ERROR_STATE], $session->getFlashBag()->get(FrontendAuthenticator::FLASH_ERROR_KEY));
    }

    public function testAccessDeniedConsumesStateFirstAndRedirectsToSavedFailurePath(): void
    {
        $db = $this->createDatabase();
        $http = new MockHttpClient();
        $stateStorage = new StateStorage(600, static fn (): int => 1700000000);
        $authenticator = $this->createAuthenticator($http, $db, self::config(), $stateStorage);

        $session = new Session(new MockArraySessionStorage());
        $oauthState = $stateStorage->create($session, null, '/members', 'https://site.example.org/login');

        $request = Request::create('https://site.example.org/_churchtools/oauth/callback?error=access_denied&state='.$oauthState->state);
        $request->setSession($session);

        try {
            $authenticator->authenticate($request);
            self::fail('Expected access denied exception.');
        } catch (\Throwable $e) {
            self::assertFalse($session->has('_churchtools_oauth_state'));
            self::assertSame(0, $http->getRequestsCount());
            $response = $authenticator->onAuthenticationFailure($request, $e);
        }

        self::assertSame(Response::HTTP_FOUND, $response->getStatusCode());
        self::assertSame('https://site.example.org/login', $response->headers->get('Location'));
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        self::assertSame([FrontendAuthenticator::ERROR_ACCESS_DENIED], $session->getFlashBag()->get(FrontendAuthenticator::FLASH_ERROR_KEY));
    }

    public function testFailureModesMapToSafeFlashMessages(): void
    {
        $stateStorage = new StateStorage(600, static fn (): int => 1700000000);

        // 1. Missing session
        $authNoSession = $this->createAuthenticator(new MockHttpClient(), $this->createDatabase(), self::config(), $stateStorage);
        $reqNoSession = Request::create('https://site.example.org/_churchtools/oauth/callback?code=c&state=s');
        try {
            $authNoSession->authenticate($reqNoSession);
            self::fail('Expected missing session failure.');
        } catch (\Throwable $e) {
            $resp = $authNoSession->onAuthenticationFailure($reqNoSession, $e);
            self::assertSame('https://site.example.org/', $resp->headers->get('Location'));
        }

        // 2. Invalid state
        $session = new Session(new MockArraySessionStorage());
        $reqBadState = Request::create('https://site.example.org/_churchtools/oauth/callback?code=c&state=wrong');
        $reqBadState->setSession($session);
        try {
            $authNoSession->authenticate($reqBadState);
            self::fail('Expected invalid state failure.');
        } catch (\Throwable $e) {
            $authNoSession->onAuthenticationFailure($reqBadState, $e);
            self::assertSame([FrontendAuthenticator::ERROR_STATE], $session->getFlashBag()->get(FrontendAuthenticator::FLASH_ERROR_KEY));
        }

        // 3. Token exchange error
        $httpFail = new MockHttpClient(new MockResponse('secret-body', ['http_code' => 500]));
        $authTokenFail = $this->createAuthenticator($httpFail, $this->createDatabase(), self::config(), $stateStorage);
        $state3 = $stateStorage->create($session, null, null, '/login-page');
        $reqTokenFail = Request::create('https://site.example.org/_churchtools/oauth/callback?code=c&state='.$state3->state);
        $reqTokenFail->setSession($session);
        try {
            $authTokenFail->authenticate($reqTokenFail);
            self::fail('Expected token failure.');
        } catch (\Throwable $e) {
            $resp = $authTokenFail->onAuthenticationFailure($reqTokenFail, $e);
            self::assertSame('https://site.example.org/login-page', $resp->headers->get('Location'));
            self::assertSame([FrontendAuthenticator::ERROR_GENERIC], $session->getFlashBag()->get(FrontendAuthenticator::FLASH_ERROR_KEY));
        }

        // 4. Provisioning collision
        $dbCollision = $this->createDatabase();
        $dbCollision->insert('tl_member', ['firstname' => 'Existing', 'lastname' => 'User', 'email' => 'taken@example.invalid', 'username' => 'local', 'login' => 1, 'disable' => 0]);
        $httpCollision = new MockHttpClient([
            new MockResponse('{"token_type":"Bearer","access_token":"tok"}'),
            new MockResponse('{"id":88,"firstName":"A","lastName":"B","email":"taken@example.invalid"}'),
        ]);
        $authCollision = $this->createAuthenticator($httpCollision, $dbCollision, self::config(), $stateStorage);
        $state4 = $stateStorage->create($session, null, null, '/login-page');
        $reqCollision = Request::create('https://site.example.org/_churchtools/oauth/callback?code=c&state='.$state4->state);
        $reqCollision->setSession($session);
        try {
            $authCollision->authenticate($reqCollision);
            self::fail('Expected provisioning failure.');
        } catch (\Throwable $e) {
            $resp = $authCollision->onAuthenticationFailure($reqCollision, $e);
            self::assertSame('https://site.example.org/login-page', $resp->headers->get('Location'));
            self::assertSame([FrontendAuthenticator::ERROR_ACCOUNT_UNAVAILABLE], $session->getFlashBag()->get(FrontendAuthenticator::FLASH_ERROR_KEY));
        }

        // 5. AccountStatusException from UserChecker
        $reqStatus = Request::create('https://site.example.org/_churchtools/oauth/callback');
        $reqStatus->setSession($session);
        $respStatus = $authNoSession->onAuthenticationFailure($reqStatus, new DisabledException());
        self::assertSame('https://site.example.org/', $respStatus->headers->get('Location'));
        self::assertSame([FrontendAuthenticator::ERROR_ACCOUNT_UNAVAILABLE], $session->getFlashBag()->get(FrontendAuthenticator::FLASH_ERROR_KEY));
    }

    public function testOnAuthenticationSuccessUpdatesTimestampsLogsAccessClearsTargetPathAndRedirects(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<array{level: mixed, message: string, context: array<mixed>}> */
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
            }
        };

        $stateStorage = new StateStorage(600, static fn (): int => 1700000000);
        $authenticator = $this->createAuthenticator(
            new MockHttpClient(),
            $this->createDatabase(),
            self::config(),
            $stateStorage,
            logger: $logger,
        );

        $user = new class(['id' => 1, 'username' => 'ct_42', 'currentLogin' => 1690000000, 'lastLogin' => 0, 'groups' => null]) extends FrontendUser {
            public bool $saved = false;

            /** @param array<string, mixed> $data */
            public function __construct(array $data)
            {
                $this->arrData = $data;
            }

            public function save(): void
            {
                $this->saved = true;
            }
        };

        $session = new Session(new MockArraySessionStorage());
        $this->saveTargetPath($session, 'contao_frontend', 'https://site.example.org/stale');
        $oauthState = $stateStorage->create($session, null, '/members');

        $request = Request::create('https://site.example.org/_churchtools/oauth/callback');
        $request->setSession($session);
        $request->attributes->set('_churchtools_oauth_consumed_state', $oauthState);

        $token = new ChurchToolsToken($user, 'contao_frontend', $user->getRoles());
        $response = $authenticator->onAuthenticationSuccess($request, $token, 'contao_frontend');

        self::assertTrue($user->saved);
        self::assertSame(1690000000, $user->lastLogin);
        self::assertGreaterThan(1690000000, $user->currentLogin);
        self::assertNull($this->getTargetPath($session, 'contao_frontend'));
        self::assertSame(Response::HTTP_FOUND, $response->getStatusCode());
        self::assertSame('https://site.example.org/members', $response->headers->get('Location'));
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        self::assertCount(1, $logger->records);
        self::assertSame('info', $logger->records[0]['level']);
        self::assertArrayHasKey('contao', $logger->records[0]['context']);
        self::assertInstanceOf(ContaoContext::class, $logger->records[0]['context']['contao']);
        self::assertSame(ContaoContext::ACCESS, $logger->records[0]['context']['contao']->getAction());
    }

    private function createAuthenticator(
        MockHttpClient $http,
        Connection $db,
        OAuthClientConfig $config,
        ?StateStorage $stateStorage = null,
        ?\Closure $userLoader = null,
        ?RateLimiterFactory $rateLimiter = null,
        ?AbstractLogger $logger = null,
    ): FrontendAuthenticator {
        $resolver = new StaticClientConfigResolver(
            $config->enabled,
            $config->instanceUrl,
            $config->clientId,
            $config->clientSecret,
            $config->syncProfile,
            $config->syncGroups,
            $config->rememberMe,
        );

        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturn('https://site.example.org/_churchtools/oauth/callback');

        $userProvider = new class($userLoader) implements UserProviderInterface {
            public function __construct(private readonly ?\Closure $loader)
            {
            }

            public function refreshUser(UserInterface $user): UserInterface
            {
                return $user;
            }

            public function supportsClass(string $class): bool
            {
                return true;
            }

            public function loadUserByIdentifier(string $identifier): UserInterface
            {
                if (null !== $this->loader) {
                    return ($this->loader)($identifier);
                }

                return new class($identifier) extends FrontendUser {
                    public function __construct(string $username)
                    {
                        $this->arrData = ['username' => $username];
                    }
                };
            }
        };

        $adapter = $this->createStub(Adapter::class);
        $adapter->method('__call')->willReturn(null);
        $framework = $this->createStub(ContaoFramework::class);
        $framework->method('getAdapter')->willReturn($adapter);

        $targetUrlResolver = new TargetUrlResolver(
            $framework,
            $this->createStub(ContentUrlGenerator::class),
            new UriSigner('test-secret-key'),
        );

        return new FrontendAuthenticator(
            $resolver,
            new OAuthClient($http),
            $stateStorage ?? new StateStorage(),
            new MemberProvisioner($db),
            $targetUrlResolver,
            $urlGenerator,
            $userProvider,
            $rateLimiter ?? new RateLimiterFactory(
                ['id' => 'test', 'policy' => 'fixed_window', 'limit' => 20, 'interval' => '5 minutes'],
                new InMemoryStorage(),
            ),
            $logger,
        );
    }

    private function createDatabase(): Connection
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $db->executeStatement(<<<'SQL'
            CREATE TABLE tl_member (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                tstamp INTEGER NOT NULL DEFAULT 0,
                dateAdded INTEGER NOT NULL DEFAULT 0,
                firstname TEXT NOT NULL DEFAULT '',
                lastname TEXT NOT NULL DEFAULT '',
                email TEXT NOT NULL DEFAULT '',
                username TEXT UNIQUE,
                password TEXT NOT NULL DEFAULT '',
                login INTEGER NOT NULL DEFAULT 0,
                disable INTEGER NOT NULL DEFAULT 0,
                start TEXT NOT NULL DEFAULT '',
                stop TEXT NOT NULL DEFAULT '',
                groups BLOB NULL,
                ct_person_id INTEGER UNIQUE,
                ct_last_sync INTEGER NULL
            )
            SQL);
        $db->executeStatement(<<<'SQL'
            CREATE TABLE tl_member_group (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL DEFAULT '',
                ct_default_group INTEGER NOT NULL DEFAULT 0,
                ct_group_identifier TEXT NULL
            )
            SQL);

        return $db;
    }

    private static function config(bool $enabled = true, bool $rememberMe = false): OAuthClientConfig
    {
        return new OAuthClientConfig(
            enabled: $enabled,
            instanceUrl: 'https://churchtools.example.org',
            clientId: 'client-123',
            clientSecret: 'secret-xyz',
            syncProfile: true,
            syncGroups: true,
            rememberMe: $rememberMe,
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function frontendUser(array $data): FrontendUser
    {
        return new class($data) extends FrontendUser {
            /** @param array<string, mixed> $data */
            public function __construct(array $data)
            {
                $this->arrData = $data;
            }
        };
    }
}
