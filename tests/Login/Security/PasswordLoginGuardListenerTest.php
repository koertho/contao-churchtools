<?php

declare(strict_types=1);

namespace Koertho\ContaoChurchTools\Tests\Login\Security;

use Contao\FrontendUser;
use Koertho\ContaoChurchTools\EventListener\Security\PasswordLoginGuardListener;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Http\Authenticator\AuthenticatorInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;

final class PasswordLoginGuardListenerTest extends TestCase
{
    public function testRegisteredViaAsEventListenerAttribute(): void
    {
        $attributes = (new \ReflectionClass(PasswordLoginGuardListener::class))->getAttributes(AsEventListener::class);
        self::assertCount(1, $attributes);

        /** @var AsEventListener $attribute */
        $attribute = $attributes[0]->newInstance();
        self::assertSame(CheckPassportEvent::class, $attribute->event);
        self::assertSame(-10, $attribute->priority);
    }

    public function testBlocksPasswordLoginForLinkedFrontendMember(): void
    {
        $listener = new PasswordLoginGuardListener();
        $user = self::frontendUser(['username' => 'ct_42', 'ct_person_id' => 42]);
        $passport = new Passport(
            new UserBadge('ct_42', static fn (): FrontendUser => $user),
            new PasswordCredentials('some-password'),
        );

        $this->expectException(BadCredentialsException::class);
        $listener(new CheckPassportEvent($this->createStub(AuthenticatorInterface::class), $passport));
    }

    public static function unlinkedPersonIdValues(): iterable
    {
        yield 'null' => [null];
        yield 'empty string' => [''];
        yield 'zero int' => [0];
        yield 'zero string' => ['0'];
    }

    #[DataProvider('unlinkedPersonIdValues')]
    public function testAllowsPasswordLoginForUnlinkedFrontendMember(mixed $ctPersonId): void
    {
        $listener = new PasswordLoginGuardListener();
        $user = self::frontendUser(['username' => 'local_member', 'ct_person_id' => $ctPersonId]);
        $passport = new Passport(
            new UserBadge('local_member', static fn (): FrontendUser => $user),
            new PasswordCredentials('secret'),
        );

        $listener(new CheckPassportEvent($this->createStub(AuthenticatorInterface::class), $passport));
        self::assertTrue(true);
    }

    public function testAllowsSelfValidatingPassportEvenWhenLinked(): void
    {
        $listener = new PasswordLoginGuardListener();
        $user = self::frontendUser(['username' => 'ct_42', 'ct_person_id' => 42]);
        $passport = new SelfValidatingPassport(new UserBadge('ct_42', static fn (): FrontendUser => $user));

        $listener(new CheckPassportEvent($this->createStub(AuthenticatorInterface::class), $passport));
        self::assertTrue(true);
    }

    public function testIgnoresNonFrontendUser(): void
    {
        $listener = new PasswordLoginGuardListener();
        $user = new InMemoryUser('backend_admin', 'hash', ['ROLE_ADMIN']);
        $passport = new Passport(
            new UserBadge('backend_admin', static fn (): InMemoryUser => $user),
            new PasswordCredentials('secret'),
        );

        $listener(new CheckPassportEvent($this->createStub(AuthenticatorInterface::class), $passport));
        self::assertTrue(true);
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function frontendUser(array $data): FrontendUser
    {
        return new class($data) extends FrontendUser {
            /** @param array<string, mixed> $data */
            public function __construct(array $data)
            {
                $this->arrData = $data;
            }
        };
    }
}
