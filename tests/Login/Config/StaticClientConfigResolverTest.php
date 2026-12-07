<?php

declare(strict_types=1);

namespace Koertho\ContaoChurchTools\Tests\Login\Config;

use Koertho\ContaoChurchTools\Login\Config\OAuthClientConfig;
use Koertho\ContaoChurchTools\Login\Config\StaticClientConfigResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class StaticClientConfigResolverTest extends TestCase
{
    public function testResolvesConfiguredValues(): void
    {
        $resolver = new StaticClientConfigResolver(
            enabled: true,
            instanceUrl: 'https://churchtools.example.org',
            clientId: 'client-1',
            clientSecret: 'secret-1',
            syncProfile: false,
            syncGroups: true,
            rememberMe: true,
        );

        $config = $resolver->resolve(Request::create('https://site.example.org/_churchtools/oauth/start'));

        self::assertTrue($config->enabled);
        self::assertSame('https://churchtools.example.org', $config->instanceUrl);
        self::assertSame('client-1', $config->clientId);
        self::assertSame('secret-1', $config->clientSecret);
        self::assertFalse($config->syncProfile);
        self::assertTrue($config->syncGroups);
        self::assertTrue($config->rememberMe);
        self::assertTrue($config->isReady());
    }

    public static function readinessCases(): iterable
    {
        yield 'confidential client ready' => [true, 'https://ct.example', 'cid', 'csec', true];
        yield 'public client ready' => [true, 'https://ct.example', 'cid', '', true];
        yield 'disabled' => [false, 'https://ct.example', 'cid', 'csec', false];
        yield 'empty instance url' => [true, '', 'cid', 'csec', false];
        yield 'whitespace instance url' => [true, '   ', 'cid', 'csec', false];
        yield 'empty client id' => [true, 'https://ct.example', '', 'csec', false];
        yield 'whitespace client id' => [true, 'https://ct.example', '   ', 'csec', false];
    }

    #[DataProvider('readinessCases')]
    public function testIsReady(
        bool $enabled,
        string $instanceUrl,
        string $clientId,
        string $clientSecret,
        bool $expected,
    ): void {
        $config = new OAuthClientConfig(
            enabled: $enabled,
            instanceUrl: $instanceUrl,
            clientId: $clientId,
            clientSecret: $clientSecret,
        );

        self::assertSame($expected, $config->isReady());
    }
}
