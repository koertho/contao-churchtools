<?php

declare(strict_types=1);

namespace Koertho\ContaoChurchTools\Login\OAuth;

/**
 * Immutable OAuth CSRF and PKCE state restored from or stored in the session.
 */
final readonly class OAuthState
{
    public function __construct(
        public string $state,
        #[\SensitiveParameter] public string $codeVerifier,
        public int $createdAt,
        public ?int $contentElementId = null,
        public ?string $targetPath = null,
        public ?string $failurePath = null,
    ) {
    }
}
