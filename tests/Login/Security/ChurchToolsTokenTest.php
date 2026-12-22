<?php

declare(strict_types=1);

namespace Koertho\ContaoChurchTools\Tests\Login\Security;

use Koertho\ContaoChurchTools\Login\Security\ChurchToolsToken;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

final class ChurchToolsTokenTest extends TestCase
{
    public function testTokenExtendsPostAuthenticationWithDistinctClassAndRoundTrips(): void
    {
        $user = new InMemoryUser('ct_42', null, ['ROLE_MEMBER']);
        $token = new ChurchToolsToken($user, 'contao_frontend', $user->getRoles());

        self::assertInstanceOf(PostAuthenticationToken::class, $token);
        self::assertNotSame(PostAuthenticationToken::class, $token::class);
        self::assertSame('contao_frontend', $token->getFirewallName());
        self::assertSame(['ROLE_MEMBER'], $token->getRoleNames());
        self::assertSame([], $token->getCredentials());

        $restored = unserialize(serialize($token), ['allowed_classes' => [ChurchToolsToken::class, InMemoryUser::class]]);
        self::assertInstanceOf(ChurchToolsToken::class, $restored);
        self::assertSame('contao_frontend', $restored->getFirewallName());
        self::assertSame('ct_42', $restored->getUserIdentifier());
        self::assertSame(['ROLE_MEMBER'], $restored->getRoleNames());
    }
}
