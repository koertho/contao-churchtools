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
            self::assertNull($e->failurePath);
        }
    }

    public function testMultiTabPendingStatesCanBeConsumedInAnyOrderWithoutInterference(): void
    {
        $now = 1700000000;
        $storage = new StateStorage(600, static fn (): int => $now);
        $session = new Session(new MockArraySessionStorage());

        $first = $storage->create($session, 10, '/first', '/login-1');
        $second = $storage->create($session, 20, '/second', '/login-2');

        // Consume newer tab first; older tab remains valid and consumable afterward.
        $consumedSecond = $storage->consume($session, $second->state);
        self::assertSame($second->state, $consumedSecond->state);
        self::assertSame(20, $consumedSecond->contentElementId);
        self::assertTrue($session->has('_churchtools_oauth_state'));

        $consumedFirst = $storage->consume($session, $first->state);
        self::assertSame($first->state, $consumedFirst->state);
        self::assertSame(10, $consumedFirst->contentElementId);
        self::assertFalse($session->has('_churchtools_oauth_state'));
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function invalidReturnedStateCases(): iterable
    {
        yield 'mismatching state' => ['wrong-state'];
        yield 'empty returned state' => [''];
        yield 'null returned state' => [null];
    }

    #[DataProvider('invalidReturnedStateCases')]
    public function testMismatchOrMissingReturnedStatePreservesPendingValidState(?string $returnedState): void
    {
        $now = 1700000000;
        $storage = new StateStorage(600, static fn (): int => $now);
        $session = new Session(new MockArraySessionStorage());

        $pending = $storage->create($session, 7, '/intern', '/login');

        try {
            $storage->consume($session, $returnedState);
            self::fail('Expected invalid state rejection.');
        } catch (OAuthException $e) {
            self::assertSame(OAuthException::CATEGORY_STATE, $e->category);
            self::assertNull($e->failurePath);
            self::assertTrue($session->has('_churchtools_oauth_state'));
        }

        // The unrelated active state can still be consumed afterwards.
        $consumed = $storage->consume($session, $pending->state);
        self::assertSame($pending->state, $consumed->state);
        self::assertFalse($session->has('_churchtools_oauth_state'));
    }

    public static function corruptedSessionCases(): iterable
    {
        yield 'missing session state' => ['any-state', null];
        yield 'corrupted non-array payload' => ['any-state', 'not-an-array'];
        yield 'flat legacy single entry without wrapper' => ['abc', ['state' => 'abc', 'code_verifier' => 'ver', 'created_at' => 1700000000]];
        yield 'missing code verifier' => ['abc', ['abc' => ['state' => 'abc', 'created_at' => 1700000000]]];
        yield 'non-int created_at' => ['abc', ['abc' => ['state' => 'abc', 'code_verifier' => 'ver', 'created_at' => '1700000000']]];
        yield 'non-int ce_id' => ['abc', ['abc' => ['state' => 'abc', 'code_verifier' => 'ver', 'created_at' => 1700000000, 'ce_id' => '42']]];
        yield 'non-string target_path' => ['abc', ['abc' => ['state' => 'abc', 'code_verifier' => 'ver', 'created_at' => 1700000000, 'target_path' => 123]]];
        yield 'non-string failure_path' => ['abc', ['abc' => ['state' => 'abc', 'code_verifier' => 'ver', 'created_at' => 1700000000, 'failure_path' => 123]]];
    }

    #[DataProvider('corruptedSessionCases')]
    public function testCorruptedSessionPayloadsCleanUpSessionAndThrow(
        ?string $returnedState,
        mixed $presetSessionValue,
    ): void {
        $now = 1700000000;
        $storage = new StateStorage(600, static fn (): int => $now);
        $session = new Session(new MockArraySessionStorage());

        if (null !== $presetSessionValue) {
            $session->set('_churchtools_oauth_state', $presetSessionValue);
        }

        try {
            $storage->consume($session, $returnedState);
            self::fail('Expected invalid state rejection.');
        } catch (OAuthException $e) {
            self::assertSame(OAuthException::CATEGORY_STATE, $e->category);
            self::assertNull($e->failurePath);
            self::assertFalse($session->has('_churchtools_oauth_state'));
        }
    }

    public function testExpiredMatchedStateExposesFailurePathRemovesMatchedAndKeepsFreshEntries(): void
    {
        $now = 1700000000;
        $storage = new StateStorage(600, static function () use (&$now): int {
            return $now;
        });
        $session = new Session(new MockArraySessionStorage());

        $expired = $storage->create($session, 10, '/members', 'https://site.example.org/login');

        $now = 1700000500;
        $fresh = $storage->create($session, 10, '/members', 'https://site.example.org/login');

        $now = 1700000601;

        try {
            $storage->consume($session, $expired->state);
            self::fail('Expected expired state rejection.');
        } catch (OAuthException $e) {
            self::assertSame(OAuthException::CATEGORY_STATE, $e->category);
            self::assertSame('https://site.example.org/login', $e->failurePath);
            self::assertTrue($session->has('_churchtools_oauth_state'));
        }

        // Fresh entry created later is still valid and removes the key when consumed.
        $consumedFresh = $storage->consume($session, $fresh->state);
        self::assertSame($fresh->state, $consumedFresh->state);
        self::assertFalse($session->has('_churchtools_oauth_state'));
    }

    public function testClockSkewBeforeCreatedAtIsRejectedWithFailurePath(): void
    {
        $now = 1700000010;
        $storage = new StateStorage(600, static function () use (&$now): int {
            return $now;
        });
        $session = new Session(new MockArraySessionStorage());
        $created = $storage->create($session, failurePath: 'https://site.example.org/login');

        $now = 1700000009;

        try {
            $storage->consume($session, $created->state);
            self::fail('Expected clock-skew state rejection.');
        } catch (OAuthException $e) {
            self::assertSame(OAuthException::CATEGORY_STATE, $e->category);
            self::assertSame('https://site.example.org/login', $e->failurePath);
            self::assertFalse($session->has('_churchtools_oauth_state'));
        }
    }

    public function testMaxPendingEvictsOldestEntry(): void
    {
        $now = 1700000000;
        $storage = new StateStorage(600, static fn (): int => $now, maxPending: 3);
        $session = new Session(new MockArraySessionStorage());

        $s1 = $storage->create($session);
        $s2 = $storage->create($session);
        $s3 = $storage->create($session);
        $s4 = $storage->create($session);

        try {
            $storage->consume($session, $s1->state);
            self::fail('Expected oldest evicted state to fail.');
        } catch (OAuthException $e) {
            self::assertSame(OAuthException::CATEGORY_STATE, $e->category);
        }

        self::assertSame($s2->state, $storage->consume($session, $s2->state)->state);
        self::assertSame($s3->state, $storage->consume($session, $s3->state)->state);
        self::assertSame($s4->state, $storage->consume($session, $s4->state)->state);
        self::assertFalse($session->has('_churchtools_oauth_state'));
    }

    public function testInvalidTtlThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new StateStorage(0);
    }

    public function testInvalidMaxPendingThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new StateStorage(600, maxPending: 0);
    }
}
