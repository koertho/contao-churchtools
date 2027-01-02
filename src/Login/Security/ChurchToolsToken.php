<?php

declare(strict_types=1);

namespace Koertho\ContaoChurchTools\Login\Security;

use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

/**
 * Distinct token subclass for ChurchTools-authenticated frontend members.
 *
 * Neither scheb/2fa-bundle nor Contao's TwoFactorFrontendListener treats subclasses of
 * PostAuthenticationToken as requiring local Contao two-factor authentication.
 */
final class ChurchToolsToken extends PostAuthenticationToken
{
}
