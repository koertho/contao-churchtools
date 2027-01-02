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
        private readonly int $maxPending = 10,
    ) {
        if ($this->ttl < 1) {
            throw new \InvalidArgumentException('OAuth state TTL must be a positive integer.');
        }

        if ($this->maxPending < 1) {
            throw new \InvalidArgumentException('OAuth state maxPending must be a positive integer.');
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
        $now = $this->now();

        $entries = [];
        $stored = $session->get(self::SESSION_KEY);
        if (\is_array($stored)) {
            foreach ($stored as $rawEntry) {
                $entry = $this->normalizeEntry($rawEntry);
                if (null !== $entry && $this->isValidTimestamp($entry['created_at'], $now)) {
                    $entries[$entry['state']] = $entry;
                }
            }
        }

        $entries[$state] = [
            'state' => $state,
            'code_verifier' => $codeVerifier,
            'created_at' => $now,
            'ce_id' => $contentElementId,
            'target_path' => $targetPath,
            'failure_path' => $failurePath,
        ];

        while (\count($entries) > $this->maxPending) {
            $oldestKey = array_key_first($entries);
            if (null === $oldestKey) {
                break;
            }
            unset($entries[$oldestKey]);
        }

        $session->set(self::SESSION_KEY, $entries);

        return new OAuthState(
            state: $state,
            codeVerifier: $codeVerifier,
            createdAt: $now,
            contentElementId: $contentElementId,
            targetPath: $targetPath,
            failurePath: $failurePath,
        );
    }

    public function consume(SessionInterface $session, ?string $returnedState): OAuthState
    {
        $stored = $session->get(self::SESSION_KEY);
        if (!\is_array($stored)) {
            $session->remove(self::SESSION_KEY);

            throw new OAuthException('Invalid or expired OAuth state.', OAuthException::CATEGORY_STATE);
        }

        $hasReturnedState = \is_string($returnedState) && '' !== $returnedState;
        $now = $this->now();
        $matched = null;
        $remaining = [];

        foreach ($stored as $rawEntry) {
            $entry = $this->normalizeEntry($rawEntry);
            if (null === $entry) {
                continue;
            }

            if ($hasReturnedState && hash_equals($entry['state'], $returnedState)) {
                $matched = $entry;
                continue;
            }

            if ($this->isValidTimestamp($entry['created_at'], $now)) {
                $remaining[$entry['state']] = $entry;
            }
        }

        if ([] === $remaining) {
            $session->remove(self::SESSION_KEY);
        } else {
            $session->set(self::SESSION_KEY, $remaining);
        }

        if (null === $matched) {
            throw new OAuthException('Invalid or expired OAuth state.', OAuthException::CATEGORY_STATE);
        }

        if (!$this->isValidTimestamp($matched['created_at'], $now)) {
            throw new OAuthException(
                'Invalid or expired OAuth state.',
                OAuthException::CATEGORY_STATE,
                failurePath: $matched['failure_path'],
            );
        }

        return new OAuthState(
            state: $matched['state'],
            codeVerifier: $matched['code_verifier'],
            createdAt: $matched['created_at'],
            contentElementId: $matched['ce_id'],
            targetPath: $matched['target_path'],
            failurePath: $matched['failure_path'],
        );
    }

    /**
     * @return array{
     *     state: string,
     *     code_verifier: string,
     *     created_at: int,
     *     ce_id: ?int,
     *     target_path: ?string,
     *     failure_path: ?string,
     * }|null
     */
    private function normalizeEntry(mixed $entry): ?array
    {
        if (!\is_array($entry)) {
            return null;
        }

        $state = $entry['state'] ?? null;
        $codeVerifier = $entry['code_verifier'] ?? null;
        $createdAt = $entry['created_at'] ?? null;
        $contentElementId = $entry['ce_id'] ?? null;
        $targetPath = $entry['target_path'] ?? null;
        $failurePath = $entry['failure_path'] ?? null;

        if (
            !\is_string($state) || '' === $state
            || !\is_string($codeVerifier) || '' === $codeVerifier
            || !\is_int($createdAt)
            || (null !== $contentElementId && !\is_int($contentElementId))
            || (null !== $targetPath && !\is_string($targetPath))
            || (null !== $failurePath && !\is_string($failurePath))
        ) {
            return null;
        }

        return [
            'state' => $state,
            'code_verifier' => $codeVerifier,
            'created_at' => $createdAt,
            'ce_id' => $contentElementId,
            'target_path' => $targetPath,
            'failure_path' => $failurePath,
        ];
    }

    private function isValidTimestamp(int $createdAt, int $now): bool
    {
        return $now >= $createdAt && ($now - $createdAt) <= $this->ttl;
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
