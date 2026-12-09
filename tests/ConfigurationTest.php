<?php

declare(strict_types=1);

namespace Koertho\ContaoChurchTools\Tests;

use Contao\CoreBundle\DependencyInjection\Attribute\AsContentElement;
use Koertho\ContaoChurchTools\ChurchToolsBundle;
use Koertho\ContaoChurchTools\Controller\ContentElement\ChurchToolsLoginController;
use Koertho\ContaoChurchTools\Controller\OAuthController;
use Koertho\ContaoChurchTools\EventListener\DataContainer\Member\FieldsPasswordAttributesListener;
use Koertho\ContaoChurchTools\EventListener\Security\PasswordLoginGuardListener;
use Koertho\ContaoChurchTools\Login\Config\ClientConfigResolverInterface;
use Koertho\ContaoChurchTools\Login\Config\StaticClientConfigResolver;
use Koertho\ContaoChurchTools\Login\OAuth\OAuthClient;
use Koertho\ContaoChurchTools\Login\OAuth\StateStorage;
use Koertho\ContaoChurchTools\Login\Provisioning\MemberProvisioner;
use Koertho\ContaoChurchTools\Login\Security\FrontendAuthenticator;
use Koertho\ContaoChurchTools\Login\Security\TargetUrlResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\RateLimiter\Storage\CacheStorage;

final class ConfigurationTest extends TestCase
{
    public function testDefaultsAndZeroRetention(): void
    {
        $extension = (new ChurchToolsBundle())->getContainerExtension();
        $config = (new \Symfony\Component\Config\Definition\Processor())->processConfiguration(
            $extension->getConfiguration([], new ContainerBuilder()),
            [['sync' => ['past_months' => 0]]],
        );
        self::assertSame(0, $config['sync']['past_months']);
        self::assertSame(6, $config['sync']['future_months']);
        self::assertSame('churchtools-import', $config['sync']['image_path']);
        self::assertSame([
            'enabled' => false,
            'client_id' => '',
            'client_secret' => '',
            'sync_profile' => true,
            'sync_groups' => true,
            'remember_me' => false,
        ], $config['login']);
    }

    public static function invalidConfig(): iterable
    {
        yield 'negative retention' => [['sync' => ['past_months' => -1]]];
        yield 'empty future window' => [['sync' => ['future_months' => 0]]];
        yield 'unknown key' => [['instance' => 'https://example.org']];
        yield 'path traversal' => [['sync' => ['image_path' => '../private']]];
        yield 'unknown placeholder' => [['sync' => ['image_path' => 'churchtools/{unknown}']]];
        yield 'absolute path' => [['sync' => ['image_path' => '/outside']]];
        yield 'unknown login key' => [['login' => ['unknown' => true]]];
        yield 'non-boolean login enabled' => [['login' => ['enabled' => 'yes']]];
        yield 'non-boolean sync_profile' => [['login' => ['sync_profile' => 'yes']]];
    }

    public function testHttpClientUsesFixedUserAgent(): void
    {
        $container = new ContainerBuilder(new ParameterBag([
            'kernel.environment' => 'prod',
            'kernel.build_dir' => sys_get_temp_dir(),
        ]));
        (new ChurchToolsBundle())->getContainerExtension()->load([[]], $container);

        $definition = $container->getDefinition('church_tools.http_client');
        self::assertSame([HttpClient::class, 'create'], $definition->getFactory());
        self::assertSame([['headers' => ['User-Agent' => 'Contao-ChurchTools/1.0']]], $definition->getArguments());
    }

    #[DataProvider('invalidConfig')]
    public function testInvalidConfiguration(array $config): void
    {
        $this->expectException(InvalidConfigurationException::class);
        (new ChurchToolsBundle())->getContainerExtension()->load(
            [$config],
            new ContainerBuilder(new ParameterBag([
                'kernel.environment' => 'prod',
                'kernel.build_dir' => sys_get_temp_dir(),
            ])),
        );
    }

    public function testLoginServicesRegistered(): void
    {
        $container = new ContainerBuilder(new ParameterBag([
            'kernel.environment' => 'prod',
            'kernel.build_dir' => sys_get_temp_dir(),
        ]));
        (new ChurchToolsBundle())->getContainerExtension()->load([[
            'instance_url' => 'https://example.org',
            'login' => [
                'enabled' => true,
                'client_id' => 'client-123',
                'client_secret' => 'secret-456',
                'sync_profile' => false,
                'sync_groups' => false,
                'remember_me' => true,
            ],
        ]], $container);

        self::assertTrue($container->hasDefinition(StaticClientConfigResolver::class));
        self::assertSame([
            true,
            'https://example.org',
            'client-123',
            'secret-456',
            false,
            false,
            true,
        ], $container->getDefinition(StaticClientConfigResolver::class)->getArguments());

        self::assertTrue($container->hasAlias(ClientConfigResolverInterface::class));
        self::assertSame(
            StaticClientConfigResolver::class,
            (string) $container->getAlias(ClientConfigResolverInterface::class),
        );

        self::assertTrue($container->hasDefinition(OAuthClient::class));
        $oauthClientArgs = $container->getDefinition(OAuthClient::class)->getArguments();
        self::assertCount(1, $oauthClientArgs);
        self::assertInstanceOf(Reference::class, $oauthClientArgs[0]);
        self::assertSame('church_tools.http_client', (string) $oauthClientArgs[0]);

        self::assertTrue($container->hasDefinition(StateStorage::class));
        self::assertTrue($container->hasDefinition(MemberProvisioner::class));
        self::assertTrue($container->hasDefinition(FieldsPasswordAttributesListener::class));

        self::assertTrue($container->hasDefinition('church_tools.login.rate_limit_storage'));
        $rateLimitStorage = $container->getDefinition('church_tools.login.rate_limit_storage');
        self::assertSame(CacheStorage::class, $rateLimitStorage->getClass());
        self::assertCount(1, $rateLimitStorage->getArguments());
        self::assertInstanceOf(Reference::class, $rateLimitStorage->getArgument(0));
        self::assertSame('cache.rate_limiter', (string) $rateLimitStorage->getArgument(0));

        self::assertTrue($container->hasDefinition('church_tools.login.callback_rate_limiter'));
        $rateLimiterArgs = $container->getDefinition('church_tools.login.callback_rate_limiter')->getArguments();
        self::assertInstanceOf(Reference::class, $rateLimiterArgs[1]);
        self::assertSame('church_tools.login.rate_limit_storage', (string) $rateLimiterArgs[1]);

        self::assertTrue($container->hasDefinition(TargetUrlResolver::class));
        self::assertTrue($container->hasDefinition(FrontendAuthenticator::class));
        self::assertTrue($container->hasDefinition(OAuthController::class));
        self::assertTrue($container->hasDefinition(PasswordLoginGuardListener::class));
        self::assertTrue($container->hasDefinition(ChurchToolsLoginController::class));

        $loginControllerArgs = $container->getDefinition(ChurchToolsLoginController::class)->getArguments();
        self::assertArrayHasKey('$logoutUrlGenerator', $loginControllerArgs);
        self::assertInstanceOf(Reference::class, $loginControllerArgs['$logoutUrlGenerator']);
        self::assertSame('security.logout_url_generator', (string) $loginControllerArgs['$logoutUrlGenerator']);

        $contentElementAttributes = (new \ReflectionClass(ChurchToolsLoginController::class))
            ->getAttributes(AsContentElement::class);
        self::assertCount(1, $contentElementAttributes);
        $attribute = $contentElementAttributes[0]->newInstance();
        self::assertSame('churchtools_login', $attribute->attributes['type']);
        self::assertSame('user', $attribute->attributes['category']);
        self::assertSame('content_element/churchtools_login', $attribute->attributes['template']);
    }
}
