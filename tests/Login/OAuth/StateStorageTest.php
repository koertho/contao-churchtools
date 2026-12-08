<?php

declare(strict_types=1);

namespace Koertho\ContaoChurchTools\Tests\Login\OAuth;

use Koertho\ContaoChurchTools\Login\OAuth\OAuthException;
use Koertho\ContaoChurchTools\Login\OAuth\StateStorage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class StateStorageTest extends TestCase
{
    public function testCreateAndConsumeAtExactTtlBoundaryThenRejectReplay(): void
    {
        $now = 1700000000;
        $storage = new StateStorage(600, static function () use (&$now): int {
            return $now;
        });
        $session = new Session(new MockArraySessionStorage());

        $created = $storage->create($session, 42, 'https://site.example.org/intern', 'https://site.example.org/login');

        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $created->state);
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{64}$/', $created->codeVerifier);
        self::assertSame(1700000000, $created->createdAt);
        self::assertSame(42, $created->contentElementId);
        self::assertSame('https://site.example.org/intern', $created->targetPath);
        self::assertSame('https://site.example.org/login', $created->failurePath);
        self::assertTrue($session->has('_churchtools_oauth_state'));

        $now = 1700000600;
        $consumed = $storage->consume($session, $created->state);

        self::assertSame($created->state, $consumed->state);
        self::assertSame($created->codeVerifier, $consumed->codeVerifier);
        self::assertSame(1700000000, $consumed->createdAt);
        self::assertSame(42, $consumed->contentElementId);
        self::assertSame('https://site.example.org/intern', $consumed->targetPath);
        self::assertSame('https://site.example.org/login', $consumed->failurePath);
        self::assertFalse($session->has('_churchtools_oauth_state'));

        try {
            $storage->consume($session, $created->state);
            self::fail('Expected replay rejection.');
        } catch (OAuthException $e) {
            self::assertSame(OAuthException::CATEGORY_STATE, $e->category);
        }
    }

    public static function invalidStateCases(): iterable
    {
        yield 'mismatching state' => [true, 'wrong-state', null];
        yield 'empty returned state' => [true, '', null];
        yield 'null returned state' => [true, null, null];
        yield 'missing session state' => [false, 'any-state', null];
        yield 'corrupted non-array payload' => [false, 'any-state', 'not-an-array'];
        yield 'missing code verifier' => [false, 'abc', ['state' => 'abc', 'created_at' => 1700000000]];
        yield 'non-int created_at' => [false, 'abc', ['state' => 'abc', 'code_verifier' => 'ver', 'created_at' => '1700000000']];
        yield 'non-int ce_id' => [false, 'abc', ['state' => 'abc', 'code_verifier' => 'ver', 'created_at' => 1700000000, 'ce_id' => '42']];
        yield 'non-string target_path' => [false, 'abc', ['state' => 'abc', 'code_verifier' => 'ver', 'created_at' => 1700000000, 'target_path' => 123]];
        yield 'non-string failure_path' => [false, 'abc', ['state' => 'abc', 'code_verifier' => 'ver', 'created_at' => 1700000000, 'failure_path' => 123]];
    }

    #[DataProvider('invalidStateCases')]
    public function testInvalidStateClearsSessionAndThrows(
        bool $createFirst,
        ?string $returnedState,
        mixed $presetSessionValue,
    ): void {
        $now = 1700000000;
        $storage = new StateStorage(600, static fn (): int => $now);
        $session = new Session(new MockArraySessionStorage());

        if ($createFirst) {
            $storage->create($session);
        } elseif (null !== $presetSessionValue) {
            $session->set('_churchtools_oauth_state', $presetSessionValue);
        }

        try {
            $storage->consume($session, $returnedState);
            self::fail('Expected invalid state rejection.');
        } catch (OAuthException $e) {
            self::assertSame(OAuthException::CATEGORY_STATE, $e->category);
            self::assertFalse($session->has('_churchtools_oauth_state'));
        }
    }

    public function testExpiredStateIsRejectedAndCleared(): void
    {
        $now = 1700000000;
        $storage = new StateStorage(600, static function () use (&$now): int {
            return $now;
        });
        $session = new Session(new MockArraySessionStorage());
        $created = $storage->create($session);

        $now = 1700000601;

        try {
            $storage->consume($session, $created->state);
            self::fail('Expected expired state rejection.');
        } catch (OAuthException $e) {
            self::assertSame(OAuthException::CATEGORY_STATE, $e->category);
            self::assertFalse($session->has('_churchtools_oauth_state'));
        }
    }

    public function testClockSkewBeforeCreatedAtIsRejected(): void
    {
        $now = 1700000010;
        $storage = new StateStorage(600, static function () use (&$now): int {
            return $now;
        });
        $session = new Session(new MockArraySessionStorage());
        $created = $storage->create($session);

        $now = 1700000009;

        try {
            $storage->consume($session, $created->state);
            self::fail('Expected clock-skew state rejection.');
        } catch (OAuthException $e) {
            self::assertSame(OAuthException::CATEGORY_STATE, $e->category);
            self::assertFalse($session->has('_churchtools_oauth_state'));
        }
    }

    public function testInvalidTtlThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new StateStorage(0);
    }
}
