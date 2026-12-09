<?php

declare(strict_types=1);

namespace Koertho\ContaoChurchTools\Login\Config;

/**
 * Immutable OAuth client configuration resolved for the current request.
 */
final readonly class OAuthClientConfig
{
    public function __construct(
        public bool $enabled,
        public string $instanceUrl,
        public string $clientId,
        #[\SensitiveParameter] public string $clientSecret,
        public bool $syncProfile = true,
        public bool $syncGroups = true,
        public bool $rememberMe = false,
    ) {
    }

    public function isReady(): bool
    {
        return $this->enabled
            && '' !== trim($this->instanceUrl)
            && '' !== trim($this->clientId);
    }
}
