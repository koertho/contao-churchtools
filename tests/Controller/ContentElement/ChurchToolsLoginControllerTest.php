<?php

declare(strict_types=1);

namespace Koertho\ContaoChurchTools\Tests\Controller\ContentElement;

use Contao\ArticleModel;
use Contao\ContentModel;
use Contao\CoreBundle\Cache\CacheTagManager;
use Contao\CoreBundle\Controller\ContentElement\AbstractContentElementController;
use Contao\CoreBundle\EventListener\SubrequestCacheSubscriber;
use Contao\CoreBundle\Framework\Adapter;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\CoreBundle\Routing\ContentUrlGenerator;
use Contao\CoreBundle\Routing\PageFinder;
use Contao\CoreBundle\Routing\ScopeMatcher;
use Contao\CoreBundle\String\HtmlAttributes;
use Contao\CoreBundle\Twig\Interop\ContextFactory;
use Contao\CoreBundle\Twig\Loader\ContaoFilesystemLoader;
use Contao\FrontendUser;
use Contao\Model;
use Contao\PageModel;
use Doctrine\ORM\EntityManagerInterface;
use FOS\HttpCache\ResponseTagger;
use Koertho\ContaoChurchTools\Controller\ContentElement\ChurchToolsLoginController;
use Koertho\ContaoChurchTools\Controller\OAuthController;
use Koertho\ContaoChurchTools\Login\Config\StaticClientConfigResolver;
use Koertho\ContaoChurchTools\Login\Security\FrontendAuthenticator;
use Koertho\ContaoChurchTools\Login\Security\TargetUrlResolver;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Twig\Extension\AssetExtension;
use Symfony\Bridge\Twig\Extension\TranslationExtension;
use Symfony\Component\Asset\Packages;
use Symfony\Component\Asset\PathPackage;
use Symfony\Component\Asset\VersionStrategy\EmptyVersionStrategy;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcherInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\Matcher\RequestMatcherInterface as RoutingRequestMatcherInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;
use Symfony\Component\Security\Http\Logout\LogoutUrlGenerator;
use Symfony\Component\Translation\Loader\PhpFileLoader;
use Symfony\Component\Translation\Translator;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\Runtime\EscaperRuntime;
use Twig\TwigFilter;
use Twig\TwigFunction;

final class ChurchToolsLoginControllerTest extends TestCase
{
    public function testBackendPreviewRendersStatusesAndRedirectUriInGermanAndEnglish(): void
    {
        $nonFrontendToken = new TokenStorage();
        $adminUser = new InMemoryUser('admin', null, ['ROLE_ADMIN']);
        $nonFrontendToken->setToken(new PostAuthenticationToken($adminUser, 'contao_backend', $adminUser->getRoles()));

        $model = self::contentElement(['id' => 10, 'type' => 'churchtools_login']);

        // Disabled state (German), even when a backend user is authenticated
        $requestDeDisabled = Request::create('https://site.example.org/contao');
        $requestDeDisabled->attributes->set('_scope', 'backend');
        $responseDisabled = $this->invokeController($requestDeDisabled, $model, enabled: false, locale: 'de', tokenStorage: $nonFrontendToken);
        self::assertSame(Response::HTTP_OK, $responseDisabled->getStatusCode());
        $htmlDisabled = (string) $responseDisabled->getContent();
        self::assertStringContainsString('<p class="tl_error">ChurchTools-Login ist nicht aktiviert.</p>', $htmlDisabled);
        self::assertStringContainsString('<code>https://site.example.org/_churchtools/oauth/callback</code>', $htmlDisabled);
        self::assertStringNotContainsString('churchtools-login-button', $htmlDisabled);

        // Incomplete state (English: enabled=true, missing client_id)
        $requestEnIncomplete = Request::create('https://site.example.org/contao');
        $requestEnIncomplete->attributes->set('_scope', 'backend');
        $responseIncomplete = $this->invokeController($requestEnIncomplete, $model, enabled: true, clientId: '', locale: 'en', tokenStorage: $nonFrontendToken);
        $htmlIncomplete = (string) $responseIncomplete->getContent();
        self::assertStringContainsString('tl_error', $htmlIncomplete);
        self::assertStringContainsString('configuration is incomplete', $htmlIncomplete);
        self::assertStringContainsString('<code>https://churchtools.example.org</code>', $htmlIncomplete);
        self::assertStringContainsString('<code>https://site.example.org/_churchtools/oauth/callback</code>', $htmlIncomplete);

        // Ready state (German)
        $requestDeReady = Request::create('https://site.example.org/contao');
        $requestDeReady->attributes->set('_scope', 'backend');
        $responseReady = $this->invokeController($requestDeReady, $model, enabled: true, locale: 'de', tokenStorage: $nonFrontendToken);
        $htmlReady = (string) $responseReady->getContent();
        self::assertStringContainsString('<p class="tl_confirm">ChurchTools-Login ist aktiviert.</p>', $htmlReady);
        self::assertStringContainsString('<code>https://churchtools.example.org</code>', $htmlReady);
        self::assertStringContainsString('<code>https://site.example.org/_churchtools/oauth/callback</code>', $htmlReady);
        self::assertStringNotContainsString(' login"', $htmlReady);
    }

    public function testBackendPreviewUsesRootPageDomainAndSslWhenArticleParentResolves(): void
    {
        $articles = [
            50 => self::articleModel(['id' => 50, 'pid' => 20]),
        ];
        $pages = [
            20 => self::pageModel(['id' => 20, 'pid' => 1, 'type' => 'regular']),
            1 => self::pageModel(['id' => 1, 'pid' => 0, 'type' => 'root', 'dns' => 'members.example.org/', 'useSSL' => true]),
        ];
        $model = self::contentElement(['id' => 10, 'ptable' => 'tl_article', 'pid' => 50, 'type' => 'churchtools_login']);

        $requestHttps = Request::create('https://backend-host.example.org/contao');
        $requestHttps->attributes->set('_scope', 'backend');
        $responseHttps = $this->invokeController($requestHttps, $model, articles: $articles, pages: $pages);
        self::assertStringContainsString('<code>https://members.example.org/_churchtools/oauth/callback</code>', (string) $responseHttps->getContent());

        // Plain HTTP when root page has useSSL=false
        $pagesHttp = [
            20 => self::pageModel(['id' => 20, 'pid' => 1, 'type' => 'regular']),
            1 => self::pageModel(['id' => 1, 'pid' => 0, 'type' => 'root', 'dns' => 'members.example.org', 'useSSL' => false]),
        ];
        $requestHttp = Request::create('https://backend-host.example.org/contao');
        $requestHttp->attributes->set('_scope', 'backend');
        $responseHttp = $this->invokeController($requestHttp, $model, articles: $articles, pages: $pagesHttp);
        self::assertStringContainsString('<code>http://members.example.org/_churchtools/oauth/callback</code>', (string) $responseHttp->getContent());

        // Empty root dns falls back to current request host URL
        $pagesNoDns = [
            20 => self::pageModel(['id' => 20, 'pid' => 1, 'type' => 'regular']),
            1 => self::pageModel(['id' => 1, 'pid' => 0, 'type' => 'root', 'dns' => '', 'useSSL' => true]),
        ];
        $requestFallback = Request::create('https://backend-host.example.org/contao');
        $requestFallback->attributes->set('_scope', 'backend');
        $responseFallback = $this->invokeController($requestFallback, $model, articles: $articles, pages: $pagesNoDns);
        self::assertStringContainsString('<code>https://site.example.org/_churchtools/oauth/callback</code>', (string) $responseFallback->getContent());
    }

    public function testFrontendReturnsNoContentWhenDisabledIncompleteBackendUserOrTwoFactorInProgress(): void
    {
        $model = self::contentElement(['id' => 10, 'type' => 'churchtools_login']);

        $requestDisabled = Request::create('https://site.example.org/login');
        $requestDisabled->attributes->set('_scope', 'frontend');
        self::assertSame(
            Response::HTTP_NO_CONTENT,
            $this->invokeController($requestDisabled, $model, enabled: false)->getStatusCode(),
        );

        $requestIncomplete = Request::create('https://site.example.org/login');
        $requestIncomplete->attributes->set('_scope', 'frontend');
        self::assertSame(
            Response::HTTP_NO_CONTENT,
            $this->invokeController($requestIncomplete, $model, enabled: true, clientId: '')->getStatusCode(),
        );

        $backendToken = new TokenStorage();
        $backendUser = new InMemoryUser('backend_user', null, ['ROLE_ADMIN']);
        $backendToken->setToken(new PostAuthenticationToken($backendUser, 'contao_backend', $backendUser->getRoles()));
        $requestBackendUser = Request::create('https://site.example.org/login');
        $requestBackendUser->attributes->set('_scope', 'frontend');
        self::assertSame(
            Response::HTTP_NO_CONTENT,
            $this->invokeController($requestBackendUser, $model, tokenStorage: $backendToken)->getStatusCode(),
        );

        $feToken = new TokenStorage();
        $feUser = self::frontendUser(['username' => 'ct_42', 'firstname' => 'Max', 'lastname' => 'Mustermann']);
        $feToken->setToken(new PostAuthenticationToken($feUser, 'contao_frontend', $feUser->getRoles()));
        $request2fa = Request::create('https://site.example.org/login');
        $request2fa->attributes->set('_scope', 'frontend');
        self::assertSame(
            Response::HTTP_NO_CONTENT,
            $this->invokeController($request2fa, $model, tokenStorage: $feToken, twoFactorInProgress: true)->getStatusCode(),
        );
    }

    public function testAnonymousVisitorWithoutSessionRendersCacheableLoginButtonWithoutStartingSession(): void
    {
        $model = self::contentElement([
            'id' => 10,
            'type' => 'churchtools_login',
            'headline' => serialize(['value' => 'Member Area', 'unit' => 'h2']),
            'cssID' => serialize(['ct-login-box', 'custom-class']),
            'redirectBack' => '',
        ]);

        $session = new Session(new MockArraySessionStorage());
        $request = Request::create('https://site.example.org/login');
        $request->attributes->set('_scope', 'frontend');
        $request->setSession($session);

        $response = $this->invokeController($request, $model, locale: 'de');
        $html = (string) $response->getContent();

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertFalse($session->isStarted());
        self::assertSame('1', $response->headers->get(SubrequestCacheSubscriber::MERGE_CACHE_HEADER));
        self::assertFalse($response->headers->has('Cache-Control'));

        self::assertStringContainsString('id="ct-login-box"', $html);
        self::assertStringContainsString('custom-class content-churchtools-login login', $html);
        self::assertStringContainsString('<h2>Member Area</h2>', $html);
        self::assertStringContainsString('href="/_churchtools/oauth/start?ce=10"', $html);
        self::assertStringContainsString('rel="nofollow"', $html);
        self::assertStringContainsString('/bundles/churchtools/icons/churchtools-mark.svg', $html);
        self::assertStringContainsString('Mit ChurchTools anmelden', $html);

        // Also ensure a lazy session factory is never triggered on anonymous requests without cookie
        $lazyRequest = Request::create('https://site.example.org/login');
        $lazyRequest->attributes->set('_scope', 'frontend');
        $lazyRequest->setSessionFactory(static function (): never {
            throw new \RuntimeException('Anonymous login render must not initialize session.');
        });
        $lazyResponse = $this->invokeController($lazyRequest, $model, locale: 'en');
        self::assertStringContainsString('Sign in with ChurchTools', (string) $lazyResponse->getContent());
    }

    public function testAnonymousVisitorWithRedirectBackValidSignedQueryAndIgnoresTamperedQuery(): void
    {
        $signer = new UriSigner('test-secret-key');
        $model = self::contentElement([
            'id' => 10,
            'type' => 'churchtools_login',
            'redirectBack' => '1',
        ]);

        $signedPageUrl = $signer->sign('https://site.example.org/login?redirect=/members');
        $request = Request::create($signedPageUrl);
        $request->attributes->set('_scope', 'frontend');

        $response = $this->invokeController($request, $model, signer: $signer);
        $html = (string) $response->getContent();

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertFalse($response->headers->has('Cache-Control'));

        self::assertSame(1, preg_match('/href="([^"]+)"/', $html, $matches));
        $href = html_entity_decode($matches[1], \ENT_QUOTES | \ENT_HTML5);
        self::assertStringStartsWith('https://site.example.org/_churchtools/oauth/start?', $href);

        $resolver = new TargetUrlResolver(
            $this->createStub(ContaoFramework::class),
            $this->createStub(ContentUrlGenerator::class),
            $signer,
        );
        self::assertSame('https://site.example.org/members', $resolver->extractRequestedTarget(Request::create($href)));

        // Tampered ?redirect= must be ignored and must not fall back to Referer
        $tamperedRequest = Request::create(
            'https://site.example.org/login?redirect=/evil&_hash=invalid',
            server: ['HTTP_REFERER' => 'https://site.example.org/internal'],
        );
        $tamperedRequest->attributes->set('_scope', 'frontend');

        $tamperedResponse = $this->invokeController($tamperedRequest, $model, signer: $signer);
        $tamperedHtml = (string) $tamperedResponse->getContent();
        self::assertStringContainsString('href="/_churchtools/oauth/start?ce=10"', $tamperedHtml);
        self::assertFalse($tamperedResponse->headers->has('Cache-Control'));
    }

    public function testAnonymousVisitorWithRefererSignsSameOriginAndIgnoresCrossOrigin(): void
    {
        $signer = new UriSigner('test-secret-key');
        $model = self::contentElement([
            'id' => 10,
            'type' => 'churchtools_login',
            'redirectBack' => '1',
        ]);

        $sameOriginRequest = Request::create(
            'https://site.example.org/login',
            server: ['HTTP_REFERER' => 'https://site.example.org/internal?tab=files'],
        );
        $sameOriginRequest->attributes->set('_scope', 'frontend');

        $sameOriginResponse = $this->invokeController($sameOriginRequest, $model, signer: $signer);
        self::assertStringContainsString('private', (string) $sameOriginResponse->headers->get('Cache-Control'));

        $html = (string) $sameOriginResponse->getContent();
        self::assertSame(1, preg_match('/href="([^"]+)"/', $html, $matches));
        $href = html_entity_decode($matches[1], \ENT_QUOTES | \ENT_HTML5);

        $resolver = new TargetUrlResolver(
            $this->createStub(ContaoFramework::class),
            $this->createStub(ContentUrlGenerator::class),
            $signer,
        );
        self::assertSame(
            'https://site.example.org/internal?tab=files',
            $resolver->extractRequestedTarget(Request::create($href)),
        );

        $crossOriginRequest = Request::create(
            'https://site.example.org/login',
            server: ['HTTP_REFERER' => 'https://evil.example.org/phish'],
        );
        $crossOriginRequest->attributes->set('_scope', 'frontend');

        $crossOriginResponse = $this->invokeController($crossOriginRequest, $model, signer: $signer);
        self::assertFalse($crossOriginResponse->headers->has('Cache-Control'));
        self::assertStringContainsString('href="/_churchtools/oauth/start?ce=10"', (string) $crossOriginResponse->getContent());
    }

    public function testAnonymousVisitorWithSessionCookieDisplaysTranslatedFlashErrorsAndSharesAcrossElements(): void
    {
        $model1 = self::contentElement(['id' => 10, 'type' => 'churchtools_login']);
        $model2 = self::contentElement(['id' => 11, 'type' => 'churchtools_login']);

        $session = new Session(new MockArraySessionStorage());
        $session->start();
        $session->getFlashBag()->add(FrontendAuthenticator::FLASH_ERROR_KEY, FrontendAuthenticator::ERROR_ACCESS_DENIED);
        $session->getFlashBag()->add(FrontendAuthenticator::FLASH_ERROR_KEY, FrontendAuthenticator::ERROR_ACCOUNT_UNAVAILABLE);
        $session->getFlashBag()->add(FrontendAuthenticator::FLASH_ERROR_KEY, 'unexpected.error.key');

        $request = Request::create('https://site.example.org/login');
        $request->attributes->set('_scope', 'frontend');
        $request->cookies->set($session->getName(), $session->getId());
        $request->setSession($session);

        $requestStack = new RequestStack();
        $requestStack->push($request);

        // Simulate ForwardFragmentRenderer duplicating the request per content element fragment.
        $subRequest1 = $request->duplicate();
        $response1 = $this->invokeController($subRequest1, $model1, locale: 'de', requestStack: $requestStack);
        self::assertSame(Response::HTTP_OK, $response1->getStatusCode());
        self::assertTrue($response1->headers->hasCacheControlDirective('private'));
        self::assertTrue($response1->headers->hasCacheControlDirective('no-store'));
        self::assertSame([], $session->getFlashBag()->peek(FrontendAuthenticator::FLASH_ERROR_KEY));

        $html1 = (string) $response1->getContent();
        self::assertStringContainsString('role="alert"', $html1);
        self::assertStringContainsString('Die Anmeldung über ChurchTools wurde abgebrochen.', $html1);
        self::assertStringContainsString('Anmeldung nicht möglich. Bitte wende dich an die Administration.', $html1);
        self::assertStringContainsString('Die Anmeldung über ChurchTools ist fehlgeschlagen. Bitte versuche es erneut.', $html1);

        // Second element on the same page receives a distinct duplicated subrequest yet still displays popped errors.
        $subRequest2 = $request->duplicate();
        $response2 = $this->invokeController($subRequest2, $model2, locale: 'de', requestStack: $requestStack);
        $html2 = (string) $response2->getContent();
        self::assertTrue($response2->headers->hasCacheControlDirective('no-store'));
        self::assertStringContainsString('Die Anmeldung über ChurchTools wurde abgebrochen.', $html2);
    }

    public function testLoggedInFrontendUserRendersLogoutFormAndResolvesTargetPaths(): void
    {
        $signer = new UriSigner('test-secret-key');
        $feUser = self::frontendUser([
            'username' => 'ct_42',
            'firstname' => 'Max',
            'lastname' => 'Mustermann',
        ]);
        $tokenStorage = new TokenStorage();
        $tokenStorage->setToken(new PostAuthenticationToken($feUser, 'contao_frontend', $feUser->getRoles()));

        // Regular page without redirectBack: targets current URI
        $model = self::contentElement(['id' => 10, 'type' => 'churchtools_login', 'redirectBack' => '']);
        $request = Request::create('https://site.example.org/login');
        $request->attributes->set('_scope', 'frontend');

        $response = $this->invokeController($request, $model, locale: 'de', tokenStorage: $tokenStorage, signer: $signer);
        $html = (string) $response->getContent();

        self::assertTrue($response->headers->hasCacheControlDirective('private'));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertStringContainsString('content-churchtools-login logout', $html);
        self::assertStringContainsString('action="/_contao/logout"', $html);
        self::assertStringContainsString('id="tl_logout_10"', $html);
        self::assertStringContainsString('name="FORM_SUBMIT" value="tl_logout_10"', $html);
        self::assertStringContainsString('name="REQUEST_TOKEN" value="test-csrf-token"', $html);
        self::assertStringContainsString('name="_target_path" value="https://site.example.org/login"', $html);
        self::assertStringContainsString('Angemeldet als Max Mustermann.', $html);
        self::assertStringContainsString('>Abmelden</button>', $html);

        // Protected page without redirectBack and empty first/last name: falls back to home + userIdentifier
        $userNoName = self::frontendUser(['username' => 'ct_77', 'firstname' => '', 'lastname' => '']);
        $tokenNoName = new TokenStorage();
        $tokenNoName->setToken(new PostAuthenticationToken($userNoName, 'contao_frontend', $userNoName->getRoles()));
        $protectedPage = self::pageModel(['id' => 5, 'protected' => '1']);

        $protectedRequest = Request::create('https://site.example.org/members/profile');
        $protectedRequest->attributes->set('_scope', 'frontend');
        $protectedRequest->attributes->set('pageModel', $protectedPage);

        $protectedResponse = $this->invokeController($protectedRequest, $model, locale: 'en', tokenStorage: $tokenNoName, signer: $signer);
        $protectedHtml = (string) $protectedResponse->getContent();
        self::assertStringContainsString('name="_target_path" value="https://site.example.org/"', $protectedHtml);
        self::assertStringContainsString('Signed in as ct_77.', $protectedHtml);
        self::assertStringContainsString('>Logout</button>', $protectedHtml);

        // redirectBack enabled with signed ?redirect= overrides protected-page home fallback
        $modelRedirectBack = self::contentElement(['id' => 10, 'type' => 'churchtools_login', 'redirectBack' => '1']);
        $signedRequest = Request::create($signer->sign('https://site.example.org/members/profile?redirect=/news'));
        $signedRequest->attributes->set('_scope', 'frontend');
        $signedRequest->attributes->set('pageModel', $protectedPage);

        $redirectResponse = $this->invokeController($signedRequest, $modelRedirectBack, locale: 'de', tokenStorage: $tokenStorage, signer: $signer);
        self::assertStringContainsString(
            'name="_target_path" value="https://site.example.org/news"',
            (string) $redirectResponse->getContent(),
        );
    }

    public function testRememberedFrontendUserCanReauthenticateOnlyOnError401OrWithSignedRedirect(): void
    {
        $signer = new UriSigner('test-secret-key');
        $feUser = self::frontendUser([
            'username' => 'ct_42',
            'firstname' => 'Max',
            'lastname' => 'Mustermann',
        ]);
        $tokenStorage = new TokenStorage();
        $tokenStorage->setToken(new PostAuthenticationToken($feUser, 'contao_frontend', $feUser->getRoles()));
        $model = self::contentElement(['id' => 10, 'type' => 'churchtools_login', 'redirectBack' => '1']);

        // 1. error_401 page with IS_REMEMBERED -> login button, private/no-store
        $error401Request = Request::create('https://site.example.org/error-401');
        $error401Request->attributes->set('_scope', 'frontend');
        $error401Request->attributes->set('pageModel', self::pageModel(['id' => 2, 'type' => 'error_401']));
        $error401Response = $this->invokeController($error401Request, $model, locale: 'en', tokenStorage: $tokenStorage, signer: $signer, remembered: true);
        self::assertTrue($error401Response->headers->hasCacheControlDirective('private'));
        self::assertTrue($error401Response->headers->hasCacheControlDirective('no-store'));
        self::assertStringContainsString('Sign in with ChurchTools', (string) $error401Response->getContent());
        self::assertStringNotContainsString('tl_logout_10', (string) $error401Response->getContent());

        // 2. Regular page with signed ?redirect= and IS_REMEMBERED -> login button, private/no-store
        $signedRequest = Request::create($signer->sign('https://site.example.org/login?redirect=/members'));
        $signedRequest->attributes->set('_scope', 'frontend');
        $signedRequest->attributes->set('pageModel', self::pageModel(['id' => 3, 'type' => 'regular']));
        $signedResponse = $this->invokeController($signedRequest, $model, locale: 'en', tokenStorage: $tokenStorage, signer: $signer, remembered: true);
        self::assertTrue($signedResponse->headers->hasCacheControlDirective('private'));
        self::assertTrue($signedResponse->headers->hasCacheControlDirective('no-store'));
        self::assertStringContainsString('Sign in with ChurchTools', (string) $signedResponse->getContent());
        self::assertStringNotContainsString('tl_logout_10', (string) $signedResponse->getContent());

        // 3. Regular page without signed ?redirect= and IS_REMEMBERED -> still logout form
        $regularRequest = Request::create('https://site.example.org/login');
        $regularRequest->attributes->set('_scope', 'frontend');
        $regularRequest->attributes->set('pageModel', self::pageModel(['id' => 3, 'type' => 'regular']));
        $regularResponse = $this->invokeController($regularRequest, $model, locale: 'en', tokenStorage: $tokenStorage, signer: $signer, remembered: true);
        self::assertTrue($regularResponse->headers->hasCacheControlDirective('private'));
        self::assertTrue($regularResponse->headers->hasCacheControlDirective('no-store'));
        self::assertStringContainsString('id="tl_logout_10"', (string) $regularResponse->getContent());
        self::assertStringNotContainsString('Sign in with ChurchTools', (string) $regularResponse->getContent());

        // 4. Tampered ?redirect= on regular page with IS_REMEMBERED -> logout form
        $tamperedRequest = Request::create('https://site.example.org/login?redirect=/members&_hash=invalid');
        $tamperedRequest->attributes->set('_scope', 'frontend');
        $tamperedRequest->attributes->set('pageModel', self::pageModel(['id' => 3, 'type' => 'regular']));
        $tamperedResponse = $this->invokeController($tamperedRequest, $model, locale: 'en', tokenStorage: $tokenStorage, signer: $signer, remembered: true);
        self::assertStringContainsString('id="tl_logout_10"', (string) $tamperedResponse->getContent());
        self::assertStringNotContainsString('Sign in with ChurchTools', (string) $tamperedResponse->getContent());
    }

    /**
     * @param array<int, ArticleModel> $articles
     * @param array<int, PageModel>    $pages
     */
    private function invokeController(
        Request $request,
        ContentModel $model,
        bool $enabled = true,
        string $instanceUrl = 'https://churchtools.example.org',
        string $clientId = 'client-123',
        string $locale = 'de',
        ?TokenStorage $tokenStorage = null,
        ?UriSigner $signer = null,
        bool $twoFactorInProgress = false,
        ?RequestStack $requestStack = null,
        array $articles = [],
        array $pages = [],
        bool $remembered = false,
    ): Response {
        $root = \dirname(__DIR__, 3);
        $ownStack = null === $requestStack;
        $requestStack ??= new RequestStack();
        $pushedSubrequest = false;
        if ($ownStack || $requestStack->getCurrentRequest() !== $request) {
            $requestStack->push($request);
            $pushedSubrequest = !$ownStack;
        }

        $backendMatcher = $this->createStub(RequestMatcherInterface::class);
        $backendMatcher->method('matches')->willReturnCallback(
            static fn (Request $req): bool => 'backend' === $req->attributes->get('_scope'),
        );
        $frontendMatcher = $this->createStub(RequestMatcherInterface::class);
        $frontendMatcher->method('matches')->willReturnCallback(
            static fn (Request $req): bool => 'frontend' === $req->attributes->get('_scope'),
        );
        $scopeMatcher = new ScopeMatcher($backendMatcher, $frontendMatcher, $requestStack);

        $pageFinder = new PageFinder(
            $this->createStub(ContaoFramework::class),
            $this->createStub(RoutingRequestMatcherInterface::class),
            $requestStack,
        );

        $loader = new FilesystemLoader();
        $loader->addPath($root.'/contao/templates', 'Contao');
        $coreBundleDir = \dirname((new \ReflectionClass(AbstractContentElementController::class))->getFileName(), 4);
        $coreTemplateDir = is_dir($coreBundleDir.'/contao/templates/twig')
            ? $coreBundleDir.'/contao/templates/twig'
            : $coreBundleDir.'/contao/templates';
        $loader->addPath($coreTemplateDir, 'Contao');

        $translator = new Translator($locale);
        $translator->addLoader('php', new PhpFileLoader());
        $translator->addResource('php', $root.'/translations/church_tools_login.de.php', 'de', 'church_tools_login');
        $translator->addResource('php', $root.'/translations/church_tools_login.en.php', 'en', 'church_tools_login');

        $packages = new Packages(null, [
            'church_tools' => new PathPackage('/bundles/churchtools', new EmptyVersionStrategy()),
        ]);

        $twig = new Environment($loader, ['strict_variables' => false]);
        $twig->getRuntime(EscaperRuntime::class)->addSafeClass(HtmlAttributes::class, ['html', 'contao_html']);
        $twig->addGlobal('contao', ['request_token' => 'test-csrf-token']);
        $twig->addFunction(new TwigFunction(
            'attrs',
            static fn (HtmlAttributes|iterable|string|null $attributes = null): HtmlAttributes => new HtmlAttributes($attributes),
        ));
        $twig->addFilter(new TwigFilter(
            'insert_tag_html',
            static fn (string $value): string => $value,
            ['pre_escape' => 'html', 'is_safe' => ['html']],
        ));
        $twig->addFilter(new TwigFilter(
            'insert_tag_raw',
            static fn (string $value): string => $value,
            ['pre_escape' => 'html', 'is_safe' => ['html']],
        ));
        $twig->addExtension(new TranslationExtension($translator));
        $twig->addExtension(new AssetExtension($packages));

        $filesystemLoader = $this->createStub(ContaoFilesystemLoader::class);
        $filesystemLoader->method('exists')->willReturnCallback(
            static fn (string $name): bool => $loader->exists($name),
        );

        $articleAdapter = $this->createStub(Adapter::class);
        $articleAdapter->method('__call')->willReturnCallback(
            static fn (string $method, array $args): ?ArticleModel => 'findById' === $method ? ($articles[(int) ($args[0] ?? 0)] ?? null) : null,
        );
        $contentAdapter = $this->createStub(Adapter::class);
        $contentAdapter->method('__call')->willReturn(null);
        $pageAdapter = $this->createStub(Adapter::class);
        $pageAdapter->method('__call')->willReturnCallback(
            static fn (string $method, array $args): ?PageModel => 'findById' === $method ? ($pages[(int) ($args[0] ?? 0)] ?? null) : null,
        );
        $framework = $this->createStub(ContaoFramework::class);
        $framework->method('getAdapter')->willReturnCallback(
            static fn (string $class): Adapter => match ($class) {
                ArticleModel::class => $articleAdapter,
                ContentModel::class => $contentAdapter,
                default => $pageAdapter,
            },
        );

        $uriSigner = $signer ?? new UriSigner('test-secret-key');
        $targetUrlResolver = new TargetUrlResolver(
            $framework,
            $this->createStub(ContentUrlGenerator::class),
            $uriSigner,
        );

        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturnCallback(
            static function (string $name, array $parameters = [], int $referenceType = UrlGeneratorInterface::ABSOLUTE_PATH): string {
                if (OAuthController::ROUTE_CALLBACK === $name) {
                    return UrlGeneratorInterface::ABSOLUTE_URL === $referenceType
                        ? 'https://site.example.org/_churchtools/oauth/callback'
                        : '/_churchtools/oauth/callback';
                }

                $query = [] !== $parameters ? '?'.http_build_query($parameters, '', '&', PHP_QUERY_RFC3986) : '';
                $path = '/_churchtools/oauth/start'.$query;

                return UrlGeneratorInterface::ABSOLUTE_URL === $referenceType
                    ? 'https://site.example.org'.$path
                    : $path;
            },
        );

        $tokenStorage ??= new TokenStorage();
        $logoutUrlGenerator = new LogoutUrlGenerator($requestStack, null, $tokenStorage);
        $logoutUrlGenerator->registerListener('contao_frontend', '/_contao/logout', null, null);

        $authorizationChecker = $this->createStub(AuthorizationCheckerInterface::class);
        $authorizationChecker->method('isGranted')->willReturnCallback(
            static fn (mixed $attribute): bool => ('IS_AUTHENTICATED_2FA_IN_PROGRESS' === $attribute && $twoFactorInProgress)
                || ('IS_REMEMBERED' === $attribute && $remembered),
        );

        $cacheTagManager = new CacheTagManager(
            $this->createStub(EntityManagerInterface::class),
            new EventDispatcher(),
            new ResponseTagger(),
        );

        $container = new Container();
        $container->set('request_stack', $requestStack);
        $container->set('contao.routing.scope_matcher', $scopeMatcher);
        $container->set('contao.routing.page_finder', $pageFinder);
        $container->set('contao.twig.filesystem_loader', $filesystemLoader);
        $container->set('contao.twig.interop.context_factory', new ContextFactory($scopeMatcher));
        $container->set('contao.cache.tag_manager', $cacheTagManager);
        $container->set('twig', $twig);
        $container->set('security.token_storage', $tokenStorage);
        $container->set('security.authorization_checker', $authorizationChecker);

        $controller = new ChurchToolsLoginController(
            new StaticClientConfigResolver($enabled, $instanceUrl, $clientId, 'secret-xyz'),
            $targetUrlResolver,
            $urlGenerator,
            $uriSigner,
            $logoutUrlGenerator,
            $translator,
        );
        $controller->setContainer($container);
        $controller->setFragmentOptions([
            'type' => 'churchtools_login',
            'category' => 'user',
            'template' => 'content_element/churchtools_login',
        ]);

        try {
            return $controller($request, $model, 'main');
        } finally {
            if ($pushedSubrequest) {
                $requestStack->pop();
            }
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function contentElement(array $data): ContentModel
    {
        $defaults = [
            'id' => 0,
            'ptable' => '',
            'pid' => 0,
            'type' => 'churchtools_login',
            'headline' => '',
            'cssID' => '',
            'customTpl' => '',
            'redirectBack' => '',
            'jumpTo' => 0,
            'invisible' => false,
            'start' => '',
            'stop' => '',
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
        $defaults = [
            'id' => 0,
            'pid' => 0,
            'published' => true,
            'start' => '',
            'stop' => '',
        ];

        $model = (new \ReflectionClass(ArticleModel::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Model::class, 'arrData'))->setValue($model, $data + $defaults);

        return $model;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function pageModel(array $data): PageModel
    {
        $defaults = [
            'id' => 0,
            'pid' => 0,
            'type' => 'regular',
            'dns' => '',
            'useSSL' => true,
            'protected' => '',
            'published' => true,
            'start' => '',
            'stop' => '',
        ];

        $model = (new \ReflectionClass(PageModel::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Model::class, 'arrData'))->setValue($model, $data + $defaults);

        return $model;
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
