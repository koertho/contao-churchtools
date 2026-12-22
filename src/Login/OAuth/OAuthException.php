<?php

declare(strict_types=1);

namespace Koertho\ContaoChurchTools\Login\OAuth;

/**
 * Safe OAuth exception with fixed error category; never chains exceptions or leaks payloads.
 */
final class OAuthException extends \RuntimeException
{
    public const CATEGORY_CONFIGURATION = 'configuration';
    public const CATEGORY_STATE = 'state';
    public const CATEGORY_ACCESS_DENIED = 'access_denied';
    public const CATEGORY_PROVIDER_ERROR = 'provider_error';
    public const CATEGORY_TOKEN_EXCHANGE = 'token_exchange';
    public const CATEGORY_USERINFO = 'userinfo';

    public function __construct(
        string $message,
        public readonly string $category = self::CATEGORY_PROVIDER_ERROR,
        int $code = 0,
        public readonly ?string $failurePath = null,
    ) {
        parent::__construct($message, $code);
    }
}
