<?php

declare(strict_types=1);

namespace Koertho\ContaoChurchTools\ContaoManager;

use Contao\CalendarBundle\ContaoCalendarBundle;
use Contao\CoreBundle\ContaoCoreBundle;
use Contao\ManagerPlugin\Bundle\BundlePluginInterface;
use Contao\ManagerPlugin\Bundle\Config\BundleConfig;
use Contao\ManagerPlugin\Bundle\Parser\ParserInterface;
use Contao\ManagerPlugin\Config\ContainerBuilder;
use Contao\ManagerPlugin\Config\ExtensionPluginInterface;
use Contao\ManagerPlugin\Routing\RoutingPluginInterface;
use Koertho\ContaoChurchTools\ChurchToolsBundle;
use Koertho\ContaoChurchTools\Login\Security\FrontendAuthenticator;
use Symfony\Component\Config\Loader\LoaderResolverInterface;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Routing\RouteCollection;

final class Plugin implements BundlePluginInterface, ExtensionPluginInterface, RoutingPluginInterface
{
    public function getBundles(ParserInterface $parser): array
    {
        return [BundleConfig::create(ChurchToolsBundle::class)->setLoadAfter([ContaoCoreBundle::class, ContaoCalendarBundle::class])];
    }

    public function getExtensionConfig($extensionName, array $extensionConfigs, ContainerBuilder $container): array
    {
        if ('security' !== $extensionName) {
            return $extensionConfigs;
        }

        foreach ($extensionConfigs as $config) {
            $authenticators = $config['firewalls']['contao_frontend']['custom_authenticators'] ?? null;
            if (\is_array($authenticators) && \in_array(FrontendAuthenticator::class, $authenticators, true)) {
                return $extensionConfigs;
            }
        }

        $targetIndex = null;
        foreach ($extensionConfigs as $index => $config) {
            if (\is_array($config['firewalls']['contao_frontend'] ?? null)) {
                $targetIndex = $index;
            }
        }

        if (null === $targetIndex) {
            return $extensionConfigs;
        }

        $authenticators = $extensionConfigs[$targetIndex]['firewalls']['contao_frontend']['custom_authenticators'] ?? [];
        if (!\is_array($authenticators)) {
            $authenticators = [];
        }
        $authenticators[] = FrontendAuthenticator::class;
        $extensionConfigs[$targetIndex]['firewalls']['contao_frontend']['custom_authenticators'] = $authenticators;

        return $extensionConfigs;
    }

    public function getRouteCollection(LoaderResolverInterface $resolver, KernelInterface $kernel): ?RouteCollection
    {
        $file = __DIR__.'/../Controller/OAuthController.php';
        $loader = $resolver->resolve($file, 'attribute');

        if (false === $loader) {
            return null;
        }

        return $loader->load($file, 'attribute');
    }
}
