<?php

declare(strict_types=1);

namespace Koertho\ContaoChurchTools\Login\Config;

use Symfony\Component\HttpFoundation\Request;

/**
 * Resolves the ChurchTools OAuth client configuration for an incoming request.
 */
interface ClientConfigResolverInterface
{
    public function resolve(Request $request): OAuthClientConfig;
}
