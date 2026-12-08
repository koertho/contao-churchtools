<?php

declare(strict_types=1);

namespace Koertho\ContaoChurchTools\Login\OAuth;

use Symfony\Component\HttpFoundation\Session\SessionInterface;

/**
 * Manages single-use, time-limited OAuth state and PKCE verifiers in the user session.
 */
final class StateStorage
{
    private const SESSION_KEY = '_churchtools_oauth_state';

    public function __construct(
        private readonly int $ttl = 600,
        private readonly ?\Closure $clock = null,
    ) {
        if ($this->ttl < 1) {
            throw new \InvalidArgumentException('OAuth state TTL must be a positive integer.');
        }
    }

    public function create(
        SessionInterface $session,
        ?int $contentElementId = null,
        ?string $targetPath = null,
        ?string $failurePath = null,
    ): OAuthState {
        $state = self::encodeBase64Url(random_bytes(32));
        $codeVerifier = self::encodeBase64Url(random_bytes(48));
        $createdAt = $this->now();

        $session->set(self::SESSION_KEY, [
            'state' => $state,
            'code_verifier' => $codeVerifier,
            'created_at' => $createdAt,
            'ce_id' => $contentElementId,
            'target_path' => $targetPath,
            'failure_path' => $failurePath,
        ]);

        return new OAuthState(
            state: $state,
            codeVerifier: $codeVerifier,
            createdAt: $createdAt,
            contentElementId: $contentElementId,
            targetPath: $targetPath,
            failurePath: $failurePath,
        );
    }

    public function consume(SessionInterface $session, ?string $returnedState): OAuthState
    {
        $stored = $session->get(self::SESSION_KEY);
        // Consume immediately before validating so failed or replayed callbacks cannot retry the same state.
        $session->remove(self::SESSION_KEY);

        if (!\is_array($stored)) {
            throw new OAuthException('Invalid or expired OAuth state.', OAuthException::CATEGORY_STATE);
        }

        $storedState = $stored['state'] ?? null;
        $codeVerifier = $stored['code_verifier'] ?? null;
        $createdAt = $stored['created_at'] ?? null;
        $contentElementId = $stored['ce_id'] ?? null;
        $targetPath = $stored['target_path'] ?? null;
        $failurePath = $stored['failure_path'] ?? null;

        if (
            !\is_string($storedState) || '' === $storedState
            || !\is_string($codeVerifier) || '' === $codeVerifier
            || !\is_int($createdAt)
            || (null !== $contentElementId && !\is_int($contentElementId))
            || (null !== $targetPath && !\is_string($targetPath))
            || (null !== $failurePath && !\is_string($failurePath))
            || !\is_string($returnedState) || '' === $returnedState
            || !hash_equals($storedState, $returnedState)
        ) {
            throw new OAuthException('Invalid or expired OAuth state.', OAuthException::CATEGORY_STATE);
        }

        $now = $this->now();
        if ($now < $createdAt || ($now - $createdAt) > $this->ttl) {
            throw new OAuthException('Invalid or expired OAuth state.', OAuthException::CATEGORY_STATE);
        }

        return new OAuthState(
            state: $storedState,
            codeVerifier: $codeVerifier,
            createdAt: $createdAt,
            contentElementId: $contentElementId,
            targetPath: $targetPath,
            failurePath: $failurePath,
        );
    }

    private function now(): int
    {
        return null !== $this->clock ? (int) ($this->clock)() : time();
    }

    private static function encodeBase64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
