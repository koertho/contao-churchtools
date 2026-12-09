<?php

declare(strict_types=1);

namespace Koertho\ContaoChurchTools;

use Koertho\ContaoChurchTools\Api\ChurchToolsClient;
use Koertho\ContaoChurchTools\Api\Transport;
use Koertho\ContaoChurchTools\Command\SetupTokenCommand;
use Koertho\ContaoChurchTools\Calendar\Command\SyncCalendarEventsCommand;
use Koertho\ContaoChurchTools\EventListener\Cron\SyncListener;
use Koertho\ContaoChurchTools\Calendar\Sync\SnapshotFetcher;
use Koertho\ContaoChurchTools\Calendar\Sync\CalendarEventSynchronizer;
use Koertho\ContaoChurchTools\Calendar\Image\CachedImageStore;
use Koertho\ContaoChurchTools\Calendar\Image\CachedImageStoreInterface;
use Koertho\ContaoChurchTools\Controller\ContentElement\ChurchToolsLoginController;
use Koertho\ContaoChurchTools\Controller\OAuthController;
use Koertho\ContaoChurchTools\EventListener\Security\PasswordLoginGuardListener;
use Koertho\ContaoChurchTools\Login\Config\ClientConfigResolverInterface;
use Koertho\ContaoChurchTools\Login\Config\StaticClientConfigResolver;
use Koertho\ContaoChurchTools\Login\OAuth\OAuthClient;
use Koertho\ContaoChurchTools\Login\OAuth\StateStorage;
use Koertho\ContaoChurchTools\Login\Provisioning\MemberProvisioner;
use Koertho\ContaoChurchTools\Login\Security\FrontendAuthenticator;
use Koertho\ContaoChurchTools\Login\Security\TargetUrlResolver;
use Koertho\ContaoChurchTools\Setup\TokenSetup;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\CacheStorage;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

final class ChurchToolsBundle extends AbstractBundle
{
    public const USER_AGENT = 'Contao-ChurchTools/1.0';

    protected string $extensionAlias = 'church_tools';

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()->children()
            ->stringNode('instance_url')->defaultValue('')->end()
            ->stringNode('token')->defaultValue('')->end()
            ->arrayNode('setup')->addDefaultsIfNotSet()->children()
                ->stringNode('username')->defaultValue('')->end()
                ->stringNode('password')->defaultValue('')->end()
            ->end()->end()
            ->arrayNode('sync')->addDefaultsIfNotSet()->children()
                ->integerNode('future_months')->min(1)->max(120)->defaultValue(6)->end()
                ->integerNode('past_months')->min(0)->max(120)->defaultValue(1)->end()
                ->stringNode('image_path')->defaultValue('churchtools-import')
                    ->validate()->ifTrue(static function (string $path): bool {
                        $plain = str_replace(['{year}', '{month}', '{day}', '{alias}'], 'placeholder', $path);
                        return strlen($path) > 512 || !preg_match('~^[A-Za-z0-9_-]+(?:/[A-Za-z0-9_-]+)*$~D', $plain);
                    })->thenInvalid('Image path must be relative and may contain only safe path segments and {year}, {month}, {day}, {alias} placeholders.')->end()
                ->end()
            ->end()->end()
            ->arrayNode('login')->addDefaultsIfNotSet()->children()
                ->booleanNode('enabled')->defaultFalse()->end()
                ->stringNode('client_id')->defaultValue('')->end()
                ->stringNode('client_secret')->defaultValue('')->end()
                ->booleanNode('sync_profile')->defaultTrue()->end()
                ->booleanNode('sync_groups')->defaultTrue()->end()
                ->booleanNode('remember_me')->defaultFalse()->end()
            ->end()->end()
        ->end();
    }

    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $builder->setParameter('church_tools.sync.future_months', $config['sync']['future_months']);
        $builder->setParameter('church_tools.sync.past_months', $config['sync']['past_months']);
        $services = $container->services()->defaults()->autowire()->autoconfigure();
        // Dedicated, untraced client: credentials/private payloads must not enter the profiler.
        $services->set('church_tools.http_client')->class(\Symfony\Contracts\HttpClient\HttpClientInterface::class)
            ->factory([HttpClient::class, 'create'])
            ->args([['headers' => ['User-Agent' => self::USER_AGENT]]]);
        $services->set(Transport::class)->args([service('church_tools.http_client'), $config['instance_url']]);
        $services->set(ChurchToolsClient::class)->args([service(Transport::class), $config['token']]);
        $services->set(CachedImageStore::class)->args([service('church_tools.http_client'), $config['instance_url'], service('contao.framework'), '%kernel.project_dir%', '%contao.upload_path%', '%contao.web_dir%', $config['sync']['image_path'], service('database_connection')]);
        $services->alias(CachedImageStoreInterface::class, CachedImageStore::class);
        $services->set(TokenSetup::class)->args([service(Transport::class), $config['setup']['username'], $config['setup']['password']]);
        $services->set(SetupTokenCommand::class);
        $services->load('Koertho\\ContaoChurchTools\\Calendar\\Sync\\', __DIR__.'/Calendar/Sync/')->exclude([__DIR__.'/Calendar/Sync/SourceOccurrence.php', __DIR__.'/Calendar/Sync/SyncWindow.php']);
        $services->set(CalendarEventSynchronizer::class)
            ->arg('$slug', service('contao.slug'))
            ->arg('$imagePath', $config['sync']['image_path'])
            ->arg('$pastMonths', $config['sync']['past_months'])
            ->arg('$futureMonths', $config['sync']['future_months']);
        $services->set(SyncCalendarEventsCommand::class);
        $services->set(SyncListener::class);
        $services->load('Koertho\\ContaoChurchTools\\Calendar\\Backend\\', __DIR__.'/Calendar/Backend/');
        $services->load('Koertho\\ContaoChurchTools\\Calendar\\Security\\', __DIR__.'/Calendar/Security/');
        $services->load('Koertho\\ContaoChurchTools\\Calendar\\Frontend\\', __DIR__.'/Calendar/Frontend/');
        $services->load('Koertho\\ContaoChurchTools\\EventListener\\Frontend\\', __DIR__.'/EventListener/Frontend/');
        $services->load('Koertho\\ContaoChurchTools\\EventListener\\DataContainer\\', __DIR__.'/EventListener/DataContainer/');
        $services->set(StaticClientConfigResolver::class)->args([
            $config['login']['enabled'],
            $config['instance_url'],
            $config['login']['client_id'],
            $config['login']['client_secret'],
            $config['login']['sync_profile'],
            $config['login']['sync_groups'],
            $config['login']['remember_me'],
        ]);
        $services->alias(ClientConfigResolverInterface::class, StaticClientConfigResolver::class);
        $services->set(OAuthClient::class)->args([service('church_tools.http_client')]);
        $services->set(StateStorage::class);
        $services->set(MemberProvisioner::class)->arg('$clock', null);
        $services->set('church_tools.login.rate_limit_storage', CacheStorage::class)
            ->args([service('cache.rate_limiter')]);
        $services->set('church_tools.login.callback_rate_limiter', RateLimiterFactory::class)->args([
            ['id' => 'church_tools.oauth_callback', 'policy' => 'sliding_window', 'limit' => 20, 'interval' => '5 minutes'],
            service('church_tools.login.rate_limit_storage'),
            service('lock_factory')->nullOnInvalid(),
        ]);
        $services->set(TargetUrlResolver::class)->arg('$clock', null);
        $services->set(FrontendAuthenticator::class)
            ->arg('$userProvider', service('contao.security.frontend_user_provider'))
            ->arg('$callbackRateLimiter', service('church_tools.login.callback_rate_limiter'));
        $services->set(OAuthController::class);
        $services->set(PasswordLoginGuardListener::class);
        $services->set(ChurchToolsLoginController::class)
            ->arg('$logoutUrlGenerator', service('security.logout_url_generator'));
    }
}
