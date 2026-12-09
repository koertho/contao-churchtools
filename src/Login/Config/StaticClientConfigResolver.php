<?php

declare(strict_types=1);

namespace Koertho\ContaoChurchTools\Login\Config;

use Symfony\Component\HttpFoundation\Request;

/**
 * Returns the static bundle-wide ChurchTools OAuth configuration.
 */
final readonly class StaticClientConfigResolver implements ClientConfigResolverInterface
{
    private OAuthClientConfig $config;

    public function __construct(
        bool $enabled,
        string $instanceUrl,
        string $clientId,
        #[\SensitiveParameter] string $clientSecret,
        bool $syncProfile = true,
        bool $syncGroups = true,
        bool $rememberMe = false,
    ) {
        $this->config = new OAuthClientConfig(
            enabled: $enabled,
            instanceUrl: $instanceUrl,
            clientId: $clientId,
            clientSecret: $clientSecret,
            syncProfile: $syncProfile,
            syncGroups: $syncGroups,
            rememberMe: $rememberMe,
        );
    }

    public function resolve(Request $request): OAuthClientConfig
    {
        return $this->config;
    }
}
