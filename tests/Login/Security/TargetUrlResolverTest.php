<?php

declare(strict_types=1);

namespace Koertho\ContaoChurchTools\Tests\Login\Security;

use Contao\ArticleModel;
use Contao\ContentModel;
use Contao\CoreBundle\Framework\Adapter;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\CoreBundle\Routing\ContentUrlGenerator;
use Contao\FrontendUser;
use Contao\Model;
use Contao\PageModel;
use Koertho\ContaoChurchTools\Login\Security\TargetUrlResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class TargetUrlResolverTest extends TestCase
{
    public static function targetValidationCases(): iterable
    {
        yield 'relative path' => ['https://site.example.org/login', '/intern?tab=1#sec', 'https://site.example.org/intern?tab=1#sec'];
        yield 'same origin absolute' => ['https://site.example.org/login', 'https://site.example.org/intern', 'https://site.example.org/intern'];
        yield 'case-insensitive host and default https port' => ['https://site.example.org/login', 'HTTPS://SITE.EXAMPLE.ORG:443/intern', 'HTTPS://SITE.EXAMPLE.ORG:443/intern'];
        yield 'matching explicit custom port' => ['https://site.example.org:8443/login', 'https://site.example.org:8443/intern', 'https://site.example.org:8443/intern'];
        yield 'null' => ['https://site.example.org/login', null, null];
        yield 'empty' => ['https://site.example.org/login', '   ', null];
        yield 'protocol-relative' => ['https://site.example.org/login', '//evil.example.org/phish', null];
        yield 'triple slash' => ['https://site.example.org/login', '///evil.example.org', null];
        yield 'cross origin' => ['https://site.example.org/login', 'https://evil.example.org/intern', null];
        yield 'scheme mismatch' => ['https://site.example.org/login', 'http://site.example.org/intern', null];
        yield 'port mismatch' => ['https://site.example.org/login', 'https://site.example.org:8443/intern', null];
        yield 'userinfo in url' => ['https://site.example.org/login', 'https://user@site.example.org/intern', null];
        yield 'backslash' => ['https://site.example.org/login', '/\\evil.example.org', null];
        yield 'control chars' => ['https://site.example.org/login', "/intern\nLocation: evil", null];
        yield 'javascript scheme' => ['https://site.example.org/login', 'javascript:alert(1)', null];
    }

    #[DataProvider('targetValidationCases')]
    public function testValidateSafeTarget(string $requestUrl, ?string $rawTarget, ?string $expected): void
    {
        $resolver = $this->createResolver();
        $request = Request::create($requestUrl);

        self::assertSame($expected, $resolver->validateSafeTarget($request, $rawTarget));
    }

    public function testExtractRequestedTargetValidatesSignatureAndSafety(): void
    {
        $signer = new UriSigner('test-secret-key');
        $resolver = $this->createResolver($signer);
        $expiration = new \DateInterval('PT1H');

        $signedSafe = $signer->sign('https://site.example.org/_churchtools/oauth/start?redirect=/members', $expiration);
        self::assertSame('https://site.example.org/members', $resolver->extractRequestedTarget(Request::create($signedSafe)));

        $signedUnsafe = $signer->sign('https://site.example.org/_churchtools/oauth/start?redirect=https://evil.example.org/phish', $expiration);
        self::assertNull($resolver->extractRequestedTarget(Request::create($signedUnsafe)));

        self::assertNull($resolver->extractRequestedTarget(Request::create($signedSafe.'tamper')));
        self::assertNull($resolver->extractRequestedTarget(Request::create('https://site.example.org/_churchtools/oauth/start?redirect=/members')));
        self::assertNull($resolver->extractRequestedTarget(Request::create('https://site.example.org/_churchtools/oauth/start?redirect[]=x')));

        self::assertSame('https://site.example.org/area', $resolver->extractRequestedTarget(Request::create('https://site.example.org/_churchtools/oauth/start?target=/area')));
        self::assertNull($resolver->extractRequestedTarget(Request::create('https://site.example.org/_churchtools/oauth/start?target=//evil.example.org')));
        self::assertNull($resolver->extractRequestedTarget(Request::create('https://site.example.org/_churchtools/oauth/start?target[]=x')));
    }

    public function testFindPublishedLoginElementEnforcesTypeVisibilityAndSchedule(): void
    {
        $now = 1700000000;
        $elements = [
            1 => self::contentElement(['id' => 1, 'type' => 'churchtools_login', 'invisible' => false, 'start' => '', 'stop' => '', 'redirectBack' => false, 'jumpTo' => 0]),
            2 => self::contentElement(['id' => 2, 'type' => 'login', 'invisible' => false, 'start' => '', 'stop' => '', 'redirectBack' => false, 'jumpTo' => 0]),
            3 => self::contentElement(['id' => 3, 'type' => 'churchtools_login', 'invisible' => true, 'start' => '', 'stop' => '', 'redirectBack' => false, 'jumpTo' => 0]),
            4 => self::contentElement(['id' => 4, 'type' => 'churchtools_login', 'invisible' => false, 'start' => (string) ($now + 1), 'stop' => '', 'redirectBack' => false, 'jumpTo' => 0]),
            5 => self::contentElement(['id' => 5, 'type' => 'churchtools_login', 'invisible' => false, 'start' => '', 'stop' => (string) $now, 'redirectBack' => false, 'jumpTo' => 0]),
            6 => self::contentElement(['id' => 6, 'type' => 'churchtools_login', 'invisible' => false, 'start' => (string) $now, 'stop' => (string) ($now + 1), 'redirectBack' => false, 'jumpTo' => 0]),
        ];

        $resolver = $this->createResolver(contentElements: $elements, clock: static fn (): int => $now);

        self::assertNull($resolver->findPublishedLoginElement(0));
        self::assertNull($resolver->findPublishedLoginElement(99));
        self::assertNull($resolver->findPublishedLoginElement(2));
        self::assertNull($resolver->findPublishedLoginElement(3));
        self::assertNull($resolver->findPublishedLoginElement(4));
        self::assertNull($resolver->findPublishedLoginElement(5));
        self::assertSame($elements[1], $resolver->findPublishedLoginElement(1));
        self::assertSame($elements[6], $resolver->findPublishedLoginElement(6));
    }

    public function testFindPublishedLoginElementEnforcesParentArticlePageAndRootPublication(): void
    {
        $now = 1700000000;
        $articles = [
            10 => self::articleModel(['id' => 10, 'pid' => 20, 'published' => true, 'start' => '', 'stop' => '']),
            11 => self::articleModel(['id' => 11, 'pid' => 20, 'published' => false, 'start' => '', 'stop' => '']),
            12 => self::articleModel(['id' => 12, 'pid' => 20, 'published' => true, 'start' => (string) ($now + 1), 'stop' => '']),
            13 => self::articleModel(['id' => 13, 'pid' => 20, 'published' => true, 'start' => '', 'stop' => (string) $now]),
            14 => self::articleModel(['id' => 14, 'pid' => 21, 'published' => true, 'start' => '', 'stop' => '']),
            15 => self::articleModel(['id' => 15, 'pid' => 22, 'published' => true, 'start' => '', 'stop' => '']),
            16 => self::articleModel(['id' => 16, 'pid' => 23, 'published' => true, 'start' => '', 'stop' => '']),
            17 => self::articleModel(['id' => 17, 'pid' => 999, 'published' => true, 'start' => '', 'stop' => '']),
            18 => self::articleModel(['id' => 18, 'pid' => 24, 'published' => true, 'start' => '', 'stop' => '']),
            19 => self::articleModel(['id' => 19, 'pid' => 25, 'published' => true, 'start' => '', 'stop' => '']),
            110 => self::articleModel(['id' => 110, 'pid' => 26, 'published' => true, 'start' => '', 'stop' => '']),
        ];

        $pages = [
            1 => self::pageModel(1, 'Root Valid', ['pid' => 0, 'type' => 'root', 'published' => true, 'start' => '', 'stop' => '']),
            2 => self::pageModel(2, 'Root Unpublished', ['pid' => 0, 'type' => 'root', 'published' => false, 'start' => '', 'stop' => '']),
            3 => self::pageModel(3, 'Root Expired', ['pid' => 0, 'type' => 'root', 'published' => true, 'start' => '', 'stop' => (string) $now]),
            100 => self::pageModel(100, 'Parent Folder', ['pid' => 1, 'type' => 'regular', 'published' => true, 'start' => '', 'stop' => '']),
            20 => self::pageModel(20, 'Login Page', ['pid' => 100, 'type' => 'regular', 'published' => true, 'start' => '', 'stop' => '']),
            21 => self::pageModel(21, 'Unpublished Page', ['pid' => 1, 'type' => 'regular', 'published' => false, 'start' => '', 'stop' => '']),
            22 => self::pageModel(22, 'Future Page', ['pid' => 1, 'type' => 'regular', 'published' => true, 'start' => (string) ($now + 1), 'stop' => '']),
            23 => self::pageModel(23, 'Expired Page', ['pid' => 1, 'type' => 'regular', 'published' => true, 'start' => '', 'stop' => (string) $now]),
            24 => self::pageModel(24, 'Under Unpublished Root', ['pid' => 2, 'type' => 'regular', 'published' => true, 'start' => '', 'stop' => '']),
            25 => self::pageModel(25, 'Under Expired Root', ['pid' => 3, 'type' => 'regular', 'published' => true, 'start' => '', 'stop' => '']),
            26 => self::pageModel(26, 'Cyclic A', ['pid' => 27, 'type' => 'regular', 'published' => true, 'start' => '', 'stop' => '']),
            27 => self::pageModel(27, 'Cyclic B', ['pid' => 26, 'type' => 'regular', 'published' => true, 'start' => '', 'stop' => '']),
        ];

        $elements = [
            1 => self::contentElement(['id' => 1, 'ptable' => 'tl_article', 'pid' => 10, 'type' => 'churchtools_login', 'invisible' => false, 'start' => '', 'stop' => '']),
            2 => self::contentElement(['id' => 2, 'ptable' => 'tl_article', 'pid' => 11, 'type' => 'churchtools_login', 'invisible' => false, 'start' => '', 'stop' => '']),
            3 => self::contentElement(['id' => 3, 'ptable' => 'tl_article', 'pid' => 12, 'type' => 'churchtools_login', 'invisible' => false, 'start' => '', 'stop' => '']),
            4 => self::contentElement(['id' => 4, 'ptable' => 'tl_article', 'pid' => 13, 'type' => 'churchtools_login', 'invisible' => false, 'start' => '', 'stop' => '']),
            5 => self::contentElement(['id' => 5, 'ptable' => 'tl_article', 'pid' => 14, 'type' => 'churchtools_login', 'invisible' => false, 'start' => '', 'stop' => '']),
            6 => self::contentElement(['id' => 6, 'ptable' => 'tl_article', 'pid' => 15, 'type' => 'churchtools_login', 'invisible' => false, 'start' => '', 'stop' => '']),
            7 => self::contentElement(['id' => 7, 'ptable' => 'tl_article', 'pid' => 16, 'type' => 'churchtools_login', 'invisible' => false, 'start' => '', 'stop' => '']),
            8 => self::contentElement(['id' => 8, 'ptable' => 'tl_article', 'pid' => 17, 'type' => 'churchtools_login', 'invisible' => false, 'start' => '', 'stop' => '']),
            9 => self::contentElement(['id' => 9, 'ptable' => 'tl_article', 'pid' => 18, 'type' => 'churchtools_login', 'invisible' => false, 'start' => '', 'stop' => '']),
            10 => self::contentElement(['id' => 10, 'ptable' => 'tl_article', 'pid' => 19, 'type' => 'churchtools_login', 'invisible' => false, 'start' => '', 'stop' => '']),
            11 => self::contentElement(['id' => 11, 'ptable' => 'tl_article', 'pid' => 110, 'type' => 'churchtools_login', 'invisible' => false, 'start' => '', 'stop' => '']),
            12 => self::contentElement(['id' => 12, 'ptable' => 'tl_article', 'pid' => 999, 'type' => 'churchtools_login', 'invisible' => false, 'start' => '', 'stop' => '']),
        ];

        $resolver = $this->createResolver(contentElements: $elements, pages: $pages, articles: $articles, clock: static fn (): int => $now);

        self::assertSame($elements[1], $resolver->findPublishedLoginElement(1));
        for ($id = 2; $id <= 12; ++$id) {
            self::assertNull($resolver->findPublishedLoginElement($id), 'Expected element '.$id.' to be rejected.');
        }

        // Root page lookup helper across multi-level pages and invalid/non-article parents
        self::assertSame($pages[1], $resolver->findRootPageForContentElement($elements[1]));
        self::assertNull($resolver->findRootPageForContentElement($elements[11]));
        self::assertNull($resolver->findRootPageForContentElement(self::contentElement(['id' => 20, 'ptable' => 'tl_ct_series_templates', 'pid' => 10])));
        self::assertNull($resolver->findRootPageForContentElement(self::contentElement(['id' => 21, 'ptable' => 'tl_article', 'pid' => 0])));
    }

    public function testFindPublishedLoginElementAndRootPageAcrossNestedContentElements(): void
    {
        $now = 1700000000;
        $articles = [
            10 => self::articleModel(['id' => 10, 'pid' => 20, 'published' => true, 'start' => '', 'stop' => '']),
            11 => self::articleModel(['id' => 11, 'pid' => 21, 'published' => false, 'start' => '', 'stop' => '']),
            12 => self::articleModel(['id' => 12, 'pid' => 22, 'published' => true, 'start' => '', 'stop' => '']),
            13 => self::articleModel(['id' => 13, 'pid' => 23, 'published' => true, 'start' => '', 'stop' => '']),
        ];

        $pages = [
            1 => self::pageModel(1, 'Root Valid', ['pid' => 0, 'type' => 'root', 'published' => true, 'start' => '', 'stop' => '']),
            2 => self::pageModel(2, 'Root Unpublished', ['pid' => 0, 'type' => 'root', 'published' => false, 'start' => '', 'stop' => '']),
            20 => self::pageModel(20, 'Regular Page', ['pid' => 1, 'type' => 'regular', 'published' => true, 'start' => '', 'stop' => '']),
            21 => self::pageModel(21, 'Unpublished Article Page', ['pid' => 1, 'type' => 'regular', 'published' => true, 'start' => '', 'stop' => '']),
            22 => self::pageModel(22, 'Unpublished Page', ['pid' => 1, 'type' => 'regular', 'published' => false, 'start' => '', 'stop' => '']),
            23 => self::pageModel(23, 'Under Unpublished Root', ['pid' => 2, 'type' => 'regular', 'published' => true, 'start' => '', 'stop' => '']),
        ];

        $elements = [
            // Direct wrapper -> article 10
            100 => self::contentElement(['id' => 100, 'ptable' => 'tl_article', 'pid' => 10, 'type' => 'element_group', 'invisible' => false, 'start' => '', 'stop' => '']),
            // Multi-level wrapper -> wrapper 100
            101 => self::contentElement(['id' => 101, 'ptable' => 'tl_content', 'pid' => 100, 'type' => 'element_group', 'invisible' => false, 'start' => '', 'stop' => '']),
            // Invisible wrapper
            102 => self::contentElement(['id' => 102, 'ptable' => 'tl_article', 'pid' => 10, 'type' => 'element_group', 'invisible' => true, 'start' => '', 'stop' => '']),
            // Future wrapper
            103 => self::contentElement(['id' => 103, 'ptable' => 'tl_article', 'pid' => 10, 'type' => 'element_group', 'invisible' => false, 'start' => (string) ($now + 1), 'stop' => '']),
            // Expired wrapper
            104 => self::contentElement(['id' => 104, 'ptable' => 'tl_article', 'pid' => 10, 'type' => 'element_group', 'invisible' => false, 'start' => '', 'stop' => (string) $now]),
            // Wrapper under unpublished article / page / root
            105 => self::contentElement(['id' => 105, 'ptable' => 'tl_article', 'pid' => 11, 'type' => 'element_group', 'invisible' => false, 'start' => '', 'stop' => '']),
            106 => self::contentElement(['id' => 106, 'ptable' => 'tl_article', 'pid' => 12, 'type' => 'element_group', 'invisible' => false, 'start' => '', 'stop' => '']),
            107 => self::contentElement(['id' => 107, 'ptable' => 'tl_article', 'pid' => 13, 'type' => 'element_group', 'invisible' => false, 'start' => '', 'stop' => '']),
            // Cycle A <-> B
            108 => self::contentElement(['id' => 108, 'ptable' => 'tl_content', 'pid' => 109, 'type' => 'element_group', 'invisible' => false, 'start' => '', 'stop' => '']),
            109 => self::contentElement(['id' => 109, 'ptable' => 'tl_content', 'pid' => 108, 'type' => 'element_group', 'invisible' => false, 'start' => '', 'stop' => '']),

            1 => self::contentElement(['id' => 1, 'ptable' => 'tl_content', 'pid' => 100, 'type' => 'churchtools_login', 'invisible' => false, 'start' => '', 'stop' => '']),
            2 => self::contentElement(['id' => 2, 'ptable' => 'tl_content', 'pid' => 101, 'type' => 'churchtools_login', 'invisible' => false, 'start' => '', 'stop' => '']),
            3 => self::contentElement(['id' => 3, 'ptable' => 'tl_content', 'pid' => 102, 'type' => 'churchtools_login', 'invisible' => false, 'start' => '', 'stop' => '']),
            4 => self::contentElement(['id' => 4, 'ptable' => 'tl_content', 'pid' => 103, 'type' => 'churchtools_login', 'invisible' => false, 'start' => '', 'stop' => '']),
            5 => self::contentElement(['id' => 5, 'ptable' => 'tl_content', 'pid' => 104, 'type' => 'churchtools_login', 'invisible' => false, 'start' => '', 'stop' => '']),
            6 => self::contentElement(['id' => 6, 'ptable' => 'tl_content', 'pid' => 999, 'type' => 'churchtools_login', 'invisible' => false, 'start' => '', 'stop' => '']),
            7 => self::contentElement(['id' => 7, 'ptable' => 'tl_content', 'pid' => 0, 'type' => 'churchtools_login', 'invisible' => false, 'start' => '', 'stop' => '']),
            8 => self::contentElement(['id' => 8, 'ptable' => 'tl_content', 'pid' => 108, 'type' => 'churchtools_login', 'invisible' => false, 'start' => '', 'stop' => '']),
            9 => self::contentElement(['id' => 9, 'ptable' => 'tl_content', 'pid' => 105, 'type' => 'churchtools_login', 'invisible' => false, 'start' => '', 'stop' => '']),
            10 => self::contentElement(['id' => 10, 'ptable' => 'tl_content', 'pid' => 106, 'type' => 'churchtools_login', 'invisible' => false, 'start' => '', 'stop' => '']),
            11 => self::contentElement(['id' => 11, 'ptable' => 'tl_content', 'pid' => 107, 'type' => 'churchtools_login', 'invisible' => false, 'start' => '', 'stop' => '']),
        ];

        $resolver = $this->createResolver(contentElements: $elements, pages: $pages, articles: $articles, clock: static fn (): int => $now);

        self::assertSame($elements[1], $resolver->findPublishedLoginElement(1));
        self::assertSame($elements[2], $resolver->findPublishedLoginElement(2));
        for ($id = 3; $id <= 11; ++$id) {
            self::assertNull($resolver->findPublishedLoginElement($id), 'Expected nested element '.$id.' to be rejected.');
        }

        self::assertSame($pages[1], $resolver->findRootPageForContentElement($elements[1]));
        self::assertSame($pages[1], $resolver->findRootPageForContentElement($elements[2]));
        self::assertNull($resolver->findRootPageForContentElement($elements[6]));
        self::assertNull($resolver->findRootPageForContentElement($elements[8]));
    }

    public function testResolveElementPageUrlHandlesDirectNestedNonRegularCrossOriginAndErrors(): void
    {
        $articles = [
            10 => self::articleModel(['id' => 10, 'pid' => 20, 'published' => true, 'start' => '', 'stop' => '']),
            11 => self::articleModel(['id' => 11, 'pid' => 21, 'published' => true, 'start' => '', 'stop' => '']),
            12 => self::articleModel(['id' => 12, 'pid' => 22, 'published' => true, 'start' => '', 'stop' => '']),
            13 => self::articleModel(['id' => 13, 'pid' => 23, 'published' => true, 'start' => '', 'stop' => '']),
        ];
        $pages = [
            20 => self::pageModel(20, 'Regular', ['pid' => 1, 'type' => 'regular']),
            21 => self::pageModel(21, 'Error 401', ['pid' => 1, 'type' => 'error_401']),
            22 => self::pageModel(22, 'Cross Origin', ['pid' => 1, 'type' => 'regular']),
            23 => self::pageModel(23, 'Throws', ['pid' => 1, 'type' => 'regular']),
        ];
        $elements = [
            100 => self::contentElement(['id' => 100, 'ptable' => 'tl_article', 'pid' => 10, 'type' => 'element_group']),
            1 => self::contentElement(['id' => 1, 'ptable' => 'tl_article', 'pid' => 10, 'type' => 'churchtools_login']),
            2 => self::contentElement(['id' => 2, 'ptable' => 'tl_content', 'pid' => 100, 'type' => 'churchtools_login']),
            3 => self::contentElement(['id' => 3, 'ptable' => 'tl_article', 'pid' => 11, 'type' => 'churchtools_login']),
            4 => self::contentElement(['id' => 4, 'ptable' => 'tl_article', 'pid' => 12, 'type' => 'churchtools_login']),
            5 => self::contentElement(['id' => 5, 'ptable' => 'tl_article', 'pid' => 13, 'type' => 'churchtools_login']),
            6 => self::contentElement(['id' => 6, 'ptable' => 'tl_ct_series_templates', 'pid' => 10, 'type' => 'churchtools_login']),
        ];

        $urlGenerator = $this->createStub(ContentUrlGenerator::class);
        $urlGenerator->method('generate')->willReturnCallback(
            static function (object $content): string {
                return match ($content->id) {
                    22 => 'https://other.example.org/login',
                    23 => throw new \RuntimeException('Route generation failed'),
                    default => 'https://site.example.org/page-'.$content->id,
                };
            },
        );

        $resolver = $this->createResolver(contentElements: $elements, pages: $pages, articles: $articles, urlGenerator: $urlGenerator);
        $request = Request::create('https://site.example.org/_churchtools/oauth/start');

        self::assertSame('https://site.example.org/page-20', $resolver->resolveElementPageUrl($request, $elements[1]));
        self::assertSame('https://site.example.org/page-20', $resolver->resolveElementPageUrl($request, $elements[2]));
        self::assertNull($resolver->resolveElementPageUrl($request, $elements[3]));
        self::assertNull($resolver->resolveElementPageUrl($request, $elements[4]));
        self::assertNull($resolver->resolveElementPageUrl($request, $elements[5]));
        self::assertNull($resolver->resolveElementPageUrl($request, $elements[6]));
    }

    public function testResolveSuccessUrlPriorityChainAndFailureUrl(): void
    {
        $groupPage = self::pageModel(20, 'Group Target');
        $jumpToPage = self::pageModel(30, 'Element Target');

        $elements = [
            10 => self::contentElement(['id' => 10, 'type' => 'churchtools_login', 'invisible' => false, 'start' => '', 'stop' => '', 'redirectBack' => true, 'jumpTo' => 30]),
            11 => self::contentElement(['id' => 11, 'type' => 'churchtools_login', 'invisible' => false, 'start' => '', 'stop' => '', 'redirectBack' => false, 'jumpTo' => 30]),
            12 => self::contentElement(['id' => 12, 'type' => 'churchtools_login', 'invisible' => false, 'start' => '', 'stop' => '', 'redirectBack' => false, 'jumpTo' => 0]),
        ];

        $resolver = $this->createResolver(
            contentElements: $elements,
            pages: [20 => $groupPage, 30 => $jumpToPage],
            groupRedirectMap: ['5' => $groupPage],
        );

        $request = Request::create('https://site.example.org/_churchtools/oauth/callback');
        $userWithGroup = self::frontendUser(['username' => 'ct_1', 'groups' => serialize(['5'])]);
        $userWithoutGroup = self::frontendUser(['username' => 'ct_2', 'groups' => null]);

        // 1. CE with redirectBack=true uses saved target path over group/CE jumpTo
        self::assertSame(
            'https://site.example.org/back',
            $resolver->resolveSuccessUrl($request, $userWithGroup, 10, '/back'),
        );

        // 1b. Direct start without CE honors saved target path
        self::assertSame(
            'https://site.example.org/direct',
            $resolver->resolveSuccessUrl($request, $userWithGroup, null, '/direct'),
        );

        // 2. CE with redirectBack=false skips saved target path and uses group jumpTo over CE jumpTo
        self::assertSame(
            'https://site.example.org/page-20',
            $resolver->resolveSuccessUrl($request, $userWithGroup, 11, '/back'),
        );

        // 3. No group jumpTo falls back to CE jumpTo
        self::assertSame(
            'https://site.example.org/page-30',
            $resolver->resolveSuccessUrl($request, $userWithoutGroup, 11, '/back'),
        );

        // 4. No group jumpTo and no CE jumpTo falls back to home
        self::assertSame(
            'https://site.example.org/',
            $resolver->resolveSuccessUrl($request, $userWithoutGroup, 12, null),
        );

        // Failure URL resolution
        self::assertSame('https://site.example.org/login', $resolver->resolveFailureUrl($request, 'https://site.example.org/login'));
        self::assertSame('https://site.example.org/', $resolver->resolveFailureUrl($request, 'https://evil.example.org/phish'));
        self::assertSame('https://site.example.org/', $resolver->resolveFailureUrl($request, null));
    }

    /**
     * @param array<int, ContentModel> $contentElements
     * @param array<int, PageModel>    $pages
     * @param array<string, PageModel> $groupRedirectMap
     * @param array<int, ArticleModel> $articles
     */
    private function createResolver(
        ?UriSigner $signer = null,
        array $contentElements = [],
        array $pages = [],
        array $groupRedirectMap = [],
        ?\Closure $clock = null,
        array $articles = [],
        ?ContentUrlGenerator $urlGenerator = null,
    ): TargetUrlResolver {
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
            static function (string $method, array $args) use ($pages, $groupRedirectMap): ?PageModel {
                if ('findFirstActiveByMemberGroups' === $method) {
                    foreach ((array) ($args[0] ?? []) as $groupId) {
                        if (isset($groupRedirectMap[(string) $groupId])) {
                            return $groupRedirectMap[(string) $groupId];
                        }
                    }

                    return null;
                }

                if ('findPublishedById' === $method || 'findById' === $method) {
                    return $pages[(int) ($args[0] ?? 0)] ?? null;
                }

                return null;
            },
        );

        $framework = $this->createStub(ContaoFramework::class);
        $framework->method('getAdapter')->willReturnCallback(
            static fn (string $class): Adapter => match ($class) {
                ContentModel::class => $contentAdapter,
                ArticleModel::class => $articleAdapter,
                default => $pageAdapter,
            },
        );

        if (null === $urlGenerator) {
            $urlGenerator = $this->createStub(ContentUrlGenerator::class);
            $urlGenerator->method('generate')->willReturnCallback(
                static fn (object $content): string => 'https://site.example.org/page-'.$content->id,
            );
        }

        return new TargetUrlResolver(
            $framework,
            $urlGenerator,
            $signer ?? new UriSigner('test-secret-key'),
            $clock,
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
     * @param array<string, mixed> $extra
     */
    private static function pageModel(int $id, string $title, array $extra = []): PageModel
    {
        $model = (new \ReflectionClass(PageModel::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Model::class, 'arrData'))->setValue($model, $extra + ['id' => $id, 'title' => $title]);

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
