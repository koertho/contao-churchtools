<?php

declare(strict_types=1);

namespace Koertho\ContaoChurchTools\Login\Provisioning;

/**
 * Safe provisioning exception with fixed error category; never chains SQL exceptions or leaks PII.
 */
final class ProvisioningException extends \RuntimeException
{
    public const CATEGORY_ARCHIVED = 'archived';
    public const CATEGORY_EMAIL_COLLISION = 'email_collision';
    public const CATEGORY_USERNAME_COLLISION = 'username_collision';
    public const CATEGORY_DATABASE = 'database';

    public function __construct(
        string $message,
        public readonly string $category = self::CATEGORY_DATABASE,
        int $code = 0,
    ) {
        parent::__construct($message, $code);
    }
}
