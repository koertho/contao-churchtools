<?php

declare(strict_types=1);

namespace Koertho\ContaoChurchTools\Login\OAuth;

/**
 * Validated person identity returned by ChurchTools /oauth/userinfo.
 */
final readonly class UserInfo
{
    /**
     * @param list<string>|null $groups Null when provider returned no group/role data (skip sync); [] when explicitly empty
     */
    public function __construct(
        public int $id,
        public string $firstName,
        public string $lastName,
        public string $email,
        public ?string $userName = null,
        public ?array $groups = null,
        public bool $isArchived = false,
    ) {
    }
}
