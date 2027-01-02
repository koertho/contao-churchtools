<?php

declare(strict_types=1);

namespace Koertho\ContaoChurchTools\EventListener\Security;

use Contao\FrontendUser;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;

/**
 * Blocks password-based frontend logins for members linked to a ChurchTools account.
 *
 * Priority -10 runs after CheckCredentialsListener (0) so password verification timing stays uniform.
 */
#[AsEventListener(event: CheckPassportEvent::class, priority: -10)]
final class PasswordLoginGuardListener
{
    public function __invoke(CheckPassportEvent $event): void
    {
        if (!$event->getPassport()->hasBadge(PasswordCredentials::class)) {
            return;
        }

        $user = $event->getPassport()->getUser();
        if (!$user instanceof FrontendUser) {
            return;
        }

        $personId = $user->ct_person_id;
        if (null !== $personId && '' !== (string) $personId && (int) $personId > 0) {
            throw new BadCredentialsException('Password login is disabled for ChurchTools-linked members.');
        }
    }
}
