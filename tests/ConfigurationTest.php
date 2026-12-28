<?php

declare(strict_types=1);

namespace Koertho\ContaoChurchTools\Tests;

use Koertho\ContaoChurchTools\ChurchToolsBundle;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\HttpClient\HttpClient;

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
    }

    public static function invalidConfig(): iterable
    {
        yield 'negative retention' => [['sync' => ['past_months' => -1]]];
        yield 'empty future window' => [['sync' => ['future_months' => 0]]];
        yield 'unknown key' => [['instance' => 'https://example.org']];
        yield 'path traversal' => [['sync' => ['image_path' => '../private']]];
        yield 'unknown placeholder' => [['sync' => ['image_path' => 'churchtools/{unknown}']]];
        yield 'absolute path' => [['sync' => ['image_path' => '/outside']]];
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
}
