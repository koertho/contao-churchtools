<?php

declare(strict_types=1);

namespace Koertho\ContaoChurchTools\Tests\ContaoManager;

use Contao\CalendarBundle\ContaoCalendarBundle;
use Contao\CoreBundle\ContaoCoreBundle;
use Contao\ManagerPlugin\Bundle\Config\BundleConfig;
use Contao\ManagerPlugin\Bundle\Parser\ParserInterface;
use Contao\ManagerPlugin\Config\ContainerBuilder;
use Contao\ManagerPlugin\PluginLoader;
use Koertho\ContaoChurchTools\ChurchToolsBundle;
use Koertho\ContaoChurchTools\ContaoManager\Plugin;
use Koertho\ContaoChurchTools\Controller\OAuthController;
use Koertho\ContaoChurchTools\Login\Security\FrontendAuthenticator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\Config\Loader\LoaderResolver;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Routing\Loader\AttributeFileLoader;

final class PluginTest extends TestCase
{
    public function testGetBundlesRegistersChurchToolsAfterCoreAndCalendar(): void
    {
        $bundles = (new Plugin())->getBundles($this->createStub(ParserInterface::class));

        self::assertCount(1, $bundles);
        self::assertInstanceOf(BundleConfig::class, $bundles[0]);
        self::assertSame(ChurchToolsBundle::class, $bundles[0]->getName());
        self::assertEqualsCanonicalizing([ContaoCoreBundle::class, ContaoCalendarBundle::class], $bundles[0]->getLoadAfter());
    }

    public function testGetRouteCollectionLoadsOAuthRoutesWithFrontendScope(): void
    {
        $classLoaderClass = class_exists(\Symfony\Component\Routing\Loader\AttributeRouteControllerLoader::class)
            ? \Symfony\Component\Routing\Loader\AttributeRouteControllerLoader::class
            : \Symfony\Bundle\FrameworkBundle\Routing\AttributeRouteControllerLoader::class;

        $resolver = new LoaderResolver([
            new AttributeFileLoader(new FileLocator(), new $classLoaderClass()),
        ]);

        $routes = (new Plugin())->getRouteCollection($resolver, $this->createStub(KernelInterface::class));

        self::assertNotNull($routes);

        $start = $routes->get(OAuthController::ROUTE_START);
        self::assertNotNull($start);
        self::assertSame('/_churchtools/oauth/start', $start->getPath());
        self::assertSame(['GET'], $start->getMethods());
        self::assertSame('frontend', $start->getDefault('_scope'));

        $callback = $routes->get(OAuthController::ROUTE_CALLBACK);
        self::assertNotNull($callback);
        self::assertSame('/_churchtools/oauth/callback', $callback->getPath());
        self::assertSame(['GET'], $callback->getMethods());
        self::assertSame('frontend', $callback->getDefault('_scope'));
    }

    public function testExtensionConfigAttachesAuthenticatorOnceToSkeletonOrCustomSecurityYaml(): void
    {
        $plugin = new Plugin();
        $container = new ContainerBuilder($this->createStub(PluginLoader::class), []);

        // Non-security extensions remain untouched
        $nonSecurity = [['foo' => 'bar']];
        self::assertSame($nonSecurity, $plugin->getExtensionConfig('contao', $nonSecurity, $container));

        // Config without contao_frontend firewall remains untouched
        $noFrontend = [['firewalls' => ['contao_backend' => []]]];
        self::assertSame($noFrontend, $plugin->getExtensionConfig('security', $noFrontend, $container));

        // Skeleton only
        $skeletonOnly = [
            ['firewalls' => ['contao_frontend' => ['contao_login' => true]]],
        ];
        $resultSkeleton = $plugin->getExtensionConfig('security', $skeletonOnly, $container);
        self::assertSame(
            [FrontendAuthenticator::class],
            $resultSkeleton[0]['firewalls']['contao_frontend']['custom_authenticators'],
        );

        // Skeleton + custom app security.yaml overriding contao_frontend -> added only once on last config
        $skeletonPlusApp = [
            ['firewalls' => ['contao_frontend' => ['contao_login' => true]]],
            ['firewalls' => ['contao_frontend' => ['custom_authenticators' => ['App\\CustomAuth']]]],
        ];
        $resultMerged = $plugin->getExtensionConfig('security', $skeletonPlusApp, $container);
        self::assertArrayNotHasKey('custom_authenticators', $resultMerged[0]['firewalls']['contao_frontend']);
        self::assertSame(
            ['App\\CustomAuth', FrontendAuthenticator::class],
            $resultMerged[1]['firewalls']['contao_frontend']['custom_authenticators'],
        );

        // Already configured manually in custom security.yaml -> deduplicated (no duplicate entry)
        $alreadyConfigured = [
            ['firewalls' => ['contao_frontend' => ['contao_login' => true]]],
            ['firewalls' => ['contao_frontend' => ['custom_authenticators' => [FrontendAuthenticator::class]]]],
        ];
        self::assertSame($alreadyConfigured, $plugin->getExtensionConfig('security', $alreadyConfigured, $container));
    }
}
