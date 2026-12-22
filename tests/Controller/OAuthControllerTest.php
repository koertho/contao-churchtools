<?php

declare(strict_types=1);

namespace Koertho\ContaoChurchTools\Tests\Controller;

use Contao\ArticleModel;
use Contao\ContentModel;
use Contao\CoreBundle\Framework\Adapter;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\CoreBundle\Routing\ContentUrlGenerator;
use Contao\FrontendUser;
use Contao\Model;
use Contao\PageModel;
use Koertho\ContaoChurchTools\Controller\OAuthController;
use Koertho\ContaoChurchTools\Login\Config\StaticClientConfigResolver;
use Koertho\ContaoChurchTools\Login\OAuth\OAuthClient;
use Koertho\ContaoChurchTools\Login\OAuth\StateStorage;
use Koertho\ContaoChurchTools\Login\Security\FrontendAuthenticator;
use Koertho\ContaoChurchTools\Login\Security\TargetUrlResolver;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\RememberMeToken;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

final class OAuthControllerTest extends TestCase
{
    public function testStartReturns404WhenDisabled(): void
    {
        $controller = $this->createController(enabled: false);

        $this->expectException(NotFoundHttpException::class);
        $controller->start(Request::create('https://site.example.org/_churchtools/oauth/start'));
    }

    public function testStartRejectsInvalidOrUnpublishedContentElement(): void
    {
        $elements = [
            1 => self::contentElement(['id' => 1, 'type' => 'login', 'invisible' => false, 'start' => '', 'stop' => '', 'redirectBack' => false, 'jumpTo' => 0]),
            2 => self::contentElement(['id' => 2, 'type' => 'churchtools_login', 'invisible' => true, 'start' => '', 'stop' => '', 'redirectBack' => false, 'jumpTo' => 0]),
        ];
        $controller = $this->createController(contentElements: $elements);

        foreach (['ce=0', 'ce=abc', 'ce[]=1', 'ce=1', 'ce=2', 'ce=99'] as $query) {
            try {
                $controller->start(Request::create('https://site.example.org/_churchtools/oauth/start?'.$query));
                self::fail('Expected 404 for '.$query);
            } catch (NotFoundHttpException) {
                self::assertTrue(true);
            }
        }
    }

    public function testStartRedirectsAlreadyLoggedInFrontendUserWithoutStartingOAuthState(): void
    {
        $elements = [
            10 => self::contentElement(['id' => 10, 'type' => 'churchtools_login', 'invisible' => false, 'start' => '', 'stop' => '', 'redirectBack' => true, 'jumpTo' => 30]),
        ];
        $user = new class(['username' => 'ct_42', 'groups' => null]) extends FrontendUser {
            /** @param array<string, mixed> $data */
            public function __construct(array $data)
            {
                $this->arrData = $data;
            }
        };
        $tokenStorage = new TokenStorage();
        $tokenStorage->setToken(new PostAuthenticationToken($user, 'contao_frontend', $user->getRoles()));

        $controller = $this->createController(contentElements: $elements, tokenStorage: $tokenStorage);
        $session = new Session(new MockArraySessionStorage());
        $signer = new UriSigner('test-secret-key');
        $signed = $signer->sign('https://site.example.org/_churchtools/oauth/start?ce=10&redirect=/members', new \DateInterval('PT1H'));

        $request = Request::create($signed);
        $request->setSession($session);

        $response = $controller->start($request);

        self::assertSame(Response::HTTP_FOUND, $response->getStatusCode());
        self::assertSame('https://site.example.org/members', $response->headers->get('Location'));
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        self::assertFalse($session->has('_churchtools_oauth_state'));
    }

    public function testStartWithRememberMeTokenInitiatesOAuthFlow(): void
    {
        $elements = [
            10 => self::contentElement(['id' => 10, 'type' => 'churchtools_login', 'invisible' => false, 'start' => '', 'stop' => '', 'redirectBack' => true, 'jumpTo' => 30]),
        ];
        $user = new class(['username' => 'ct_42', 'groups' => null]) extends FrontendUser {
            /** @param array<string, mixed> $data */
            public function __construct(array $data)
            {
                $this->arrData = $data;
            }
        };
        $tokenStorage = new TokenStorage();
        $tokenStorage->setToken(new RememberMeToken($user, 'contao_frontend'));

        $stateStorage = new StateStorage(600, static fn (): int => 1700000000);
        $controller = $this->createController(contentElements: $elements, stateStorage: $stateStorage, tokenStorage: $tokenStorage);
        $session = new Session(new MockArraySessionStorage());
        $request = Request::create('https://site.example.org/_churchtools/oauth/start?ce=10');
        $request->setSession($session);

        $response = $controller->start($request);

        self::assertSame(Response::HTTP_FOUND, $response->getStatusCode());
        self::assertStringStartsWith('https://churchtools.example.org/oauth/authorize?', (string) $response->headers->get('Location'));
        parse_str((string) parse_url((string) $response->headers->get('Location'), \PHP_URL_QUERY), $query);
        $consumed = $stateStorage->consume($session, $query['state'] ?? null);
        self::assertSame(10, $consumed->contentElementId);
    }

    public function testStartFallsBackToElementPageUrlForFailurePathWhenRefererMissingOrCrossOrigin(): void
    {
        $articles = [
            50 => self::articleModel(['id' => 50, 'pid' => 20, 'published' => true, 'start' => '', 'stop' => '']),
        ];
        $pages = [
            1 => self::pageModel(['id' => 1, 'pid' => 0, 'type' => 'root', 'published' => true, 'start' => '', 'stop' => '']),
            20 => self::pageModel(['id' => 20, 'pid' => 1, 'type' => 'regular', 'published' => true, 'start' => '', 'stop' => '']),
        ];
        $elements = [
            10 => self::contentElement(['id' => 10, 'ptable' => 'tl_article', 'pid' => 50, 'type' => 'churchtools_login', 'invisible' => false, 'start' => '', 'stop' => '', 'redirectBack' => true, 'jumpTo' => 0]),
        ];
        $stateStorage = new StateStorage(600, static fn (): int => 1700000000);
        $controller = $this->createController(
            contentElements: $elements,
            stateStorage: $stateStorage,
            articles: $articles,
            pages: $pages,
        );

        // Missing Referer -> element page URL
        $sessionNoRef = new Session(new MockArraySessionStorage());
        $requestNoRef = Request::create('https://site.example.org/_churchtools/oauth/start?ce=10');
        $requestNoRef->setSession($sessionNoRef);
        $responseNoRef = $controller->start($requestNoRef);
        parse_str((string) parse_url((string) $responseNoRef->headers->get('Location'), \PHP_URL_QUERY), $queryNoRef);
        self::assertSame('https://site.example.org/login-page', $stateStorage->consume($sessionNoRef, $queryNoRef['state'] ?? null)->failurePath);

        // Cross-origin Referer -> ignored, falls back to element page URL
        $sessionCrossRef = new Session(new MockArraySessionStorage());
        $requestCrossRef = Request::create(
            'https://site.example.org/_churchtools/oauth/start?ce=10',
            server: ['HTTP_REFERER' => 'https://evil.example.org/login'],
        );
        $requestCrossRef->setSession($sessionCrossRef);
        $responseCrossRef = $controller->start($requestCrossRef);
        parse_str((string) parse_url((string) $responseCrossRef->headers->get('Location'), \PHP_URL_QUERY), $queryCrossRef);
        self::assertSame('https://site.example.org/login-page', $stateStorage->consume($sessionCrossRef, $queryCrossRef['state'] ?? null)->failurePath);

        // Same-origin Referer -> takes precedence over element page URL
        $sessionSameRef = new Session(new MockArraySessionStorage());
        $requestSameRef = Request::create(
            'https://site.example.org/_churchtools/oauth/start?ce=10',
            server: ['HTTP_REFERER' => 'https://site.example.org/custom-login'],
        );
        $requestSameRef->setSession($sessionSameRef);
        $responseSameRef = $controller->start($requestSameRef);
        parse_str((string) parse_url((string) $responseSameRef->headers->get('Location'), \PHP_URL_QUERY), $querySameRef);
        self::assertSame('https://site.example.org/custom-login', $stateStorage->consume($sessionSameRef, $querySameRef['state'] ?? null)->failurePath);
    }

    public function testStartStoresStateAndRedirectsToChurchToolsAuthorizeUrl(): void
    {
        $elements = [
            10 => self::contentElement(['id' => 10, 'type' => 'churchtools_login', 'invisible' => false, 'start' => '', 'stop' => '', 'redirectBack' => true, 'jumpTo' => 0]),
        ];
        $stateStorage = new StateStorage(600, static fn (): int => 1700000000);
        $controller = $this->createController(contentElements: $elements, stateStorage: $stateStorage);
        $session = new Session(new MockArraySessionStorage());

        $request = Request::create(
            'https://site.example.org/_churchtools/oauth/start?ce=10&target=/intern',
            server: ['HTTP_REFERER' => 'https://site.example.org/login'],
        );
        $request->setSession($session);

        $response = $controller->start($request);

        self::assertSame(Response::HTTP_FOUND, $response->getStatusCode());
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        $location = (string) $response->headers->get('Location');
        self::assertStringStartsWith('https://churchtools.example.org/oauth/authorize?', $location);
        parse_str((string) parse_url($location, \PHP_URL_QUERY), $query);

        $consumed = $stateStorage->consume($session, $query['state'] ?? null);
        self::assertSame(10, $consumed->contentElementId);
        self::assertSame('https://site.example.org/intern', $consumed->targetPath);
        self::assertSame('https://site.example.org/login', $consumed->failurePath);
        self::assertSame((new OAuthClient(new MockHttpClient()))->buildCodeChallenge($consumed->codeVerifier), $query['code_challenge'] ?? null);
    }

    public function testStartIgnoresCrossOriginRefererAndHandlesInvalidOriginGracefully(): void
    {
        $controller = $this->createController(instanceUrl: 'http://insecure.example.org');
        $session = new Session(new MockArraySessionStorage());

        $request = Request::create(
            'https://site.example.org/_churchtools/oauth/start',
            server: ['HTTP_REFERER' => 'https://evil.example.org/login'],
        );
        $request->setSession($session);

        $response = $controller->start($request);

        self::assertSame(Response::HTTP_FOUND, $response->getStatusCode());
        self::assertSame('https://site.example.org/', $response->headers->get('Location'));
        self::assertSame([FrontendAuthenticator::ERROR_GENERIC], $session->getFlashBag()->get(FrontendAuthenticator::FLASH_ERROR_KEY));
    }

    public function testCallbackFallbackThrowsNotFound(): void
    {
        $controller = $this->createController();

        $this->expectException(NotFoundHttpException::class);
        $controller->callback();
    }

    /**
     * @param array<int, ContentModel> $contentElements
     * @param array<int, ArticleModel> $articles
     * @param array<int, PageModel>    $pages
     */
    private function createController(
        bool $enabled = true,
        string $instanceUrl = 'https://churchtools.example.org',
        array $contentElements = [],
        ?StateStorage $stateStorage = null,
        ?TokenStorage $tokenStorage = null,
        array $articles = [],
        array $pages = [],
    ): OAuthController {
        $configResolver = new StaticClientConfigResolver(
            $enabled,
            $instanceUrl,
            'client-123',
            'secret-xyz',
        );

        $contentAdapter = $this->createStub(Adapter::class);
        $contentAdapter->method('__call')->willReturnCallback(
            static fn (string $method, array $args): ?ContentModel => 'findById' === $method ? ($contentElements[(int) ($args[0] ?? 0)] ?? null) : null,
        );
        $articleAdapter = $this->createStub(Adapter::class);
        $articleAdapter->method('__call')->willReturnCallback(
            static fn (string $method, array $args): ?ArticleModel => 'findById' === $method ? ($articles[(int) ($args[0] ?? 0)] ?? null) : null,
        );
        $pageAdapter = $this->createStub(Adapter::class);
        $pageAdapter->method('__call')->willReturnCallback(
            static fn (string $method, array $args): ?PageModel => 'findById' === $method ? ($pages[(int) ($args[0] ?? 0)] ?? null) : null,
        );

        $framework = $this->createStub(ContaoFramework::class);
        $framework->method('getAdapter')->willReturnCallback(
            static fn (string $class): Adapter => match ($class) {
                ContentModel::class => $contentAdapter,
                ArticleModel::class => $articleAdapter,
                default => $pageAdapter,
            },
        );

        $contentUrlGenerator = $this->createStub(ContentUrlGenerator::class);
        $contentUrlGenerator->method('generate')->willReturn('https://site.example.org/login-page');

        $targetUrlResolver = new TargetUrlResolver(
            $framework,
            $contentUrlGenerator,
            new UriSigner('test-secret-key'),
        );

        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturn('https://site.example.org/_churchtools/oauth/callback');

        return new OAuthController(
            $configResolver,
            new OAuthClient(new MockHttpClient()),
            $stateStorage ?? new StateStorage(),
            $targetUrlResolver,
            $urlGenerator,
            $tokenStorage ?? new TokenStorage(),
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function contentElement(array $data): ContentModel
    {
        $defaults = [
            'ptable' => '',
            'pid' => 0,
        ];

        $model = (new \ReflectionClass(ContentModel::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Model::class, 'arrData'))->setValue($model, $data + $defaults);

        return $model;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function articleModel(array $data): ArticleModel
    {
        $model = (new \ReflectionClass(ArticleModel::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Model::class, 'arrData'))->setValue($model, $data);

        return $model;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function pageModel(array $data): PageModel
    {
        $model = (new \ReflectionClass(PageModel::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Model::class, 'arrData'))->setValue($model, $data);

        return $model;
    }
}
