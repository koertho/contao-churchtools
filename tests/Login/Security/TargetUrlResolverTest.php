<?php

declare(strict_types=1);

namespace Koertho\ContaoChurchTools\Tests\Login\Security;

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
     */
    private function createResolver(
        ?UriSigner $signer = null,
        array $contentElements = [],
        array $pages = [],
        array $groupRedirectMap = [],
        ?\Closure $clock = null,
    ): TargetUrlResolver {
        $contentAdapter = $this->createStub(Adapter::class);
        $contentAdapter->method('__call')->willReturnCallback(
            static fn (string $method, array $args): ?ContentModel => 'findById' === $method ? ($contentElements[(int) ($args[0] ?? 0)] ?? null) : null,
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

                if ('findPublishedById' === $method) {
                    return $pages[(int) ($args[0] ?? 0)] ?? null;
                }

                return null;
            },
        );

        $framework = $this->createStub(ContaoFramework::class);
        $framework->method('getAdapter')->willReturnCallback(
            static fn (string $class): Adapter => ContentModel::class === $class ? $contentAdapter : $pageAdapter,
        );

        $urlGenerator = $this->createStub(ContentUrlGenerator::class);
        $urlGenerator->method('generate')->willReturnCallback(
            static fn (object $content): string => 'https://site.example.org/page-'.$content->id,
        );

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
        $model = (new \ReflectionClass(ContentModel::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Model::class, 'arrData'))->setValue($model, $data);

        return $model;
    }

    private static function pageModel(int $id, string $title): PageModel
    {
        $model = (new \ReflectionClass(PageModel::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Model::class, 'arrData'))->setValue($model, ['id' => $id, 'title' => $title]);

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
