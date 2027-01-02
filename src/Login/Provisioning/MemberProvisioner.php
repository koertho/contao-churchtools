<?php

declare(strict_types=1);

namespace Koertho\ContaoChurchTools\Login\Provisioning;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Koertho\ContaoChurchTools\Login\Config\OAuthClientConfig;
use Koertho\ContaoChurchTools\Login\OAuth\UserInfo;
use Psr\Log\LoggerInterface;

/**
 * Transactionally provisions and synchronizes Contao frontend members from ChurchTools identities.
 */
final class MemberProvisioner
{
    public function __construct(
        private readonly Connection $connection,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?\Closure $clock = null,
    ) {
    }

    public function provision(UserInfo $userInfo, OAuthClientConfig $config): string
    {
        if ($userInfo->isArchived) {
            $this->logger?->notice('Rejected login for archived ChurchTools account.', [
                'category' => ProvisioningException::CATEGORY_ARCHIVED,
                'ct_person_id' => $userInfo->id,
            ]);

            throw new ProvisioningException('ChurchTools account is archived.', ProvisioningException::CATEGORY_ARCHIVED);
        }

        try {
            return $this->connection->transactional(fn (): string => $this->provisionAttempt($userInfo, $config));
        } catch (ProvisioningException $e) {
            throw $e;
        } catch (UniqueConstraintViolationException) {
            // Concurrent first-login double-click can race on ct_person_id; retry once if the row now exists.
            try {
                $existing = $this->connection->fetchOne(
                    'SELECT id FROM tl_member WHERE ct_person_id = ?',
                    [$userInfo->id],
                );
                if (false !== $existing) {
                    return $this->connection->transactional(fn (): string => $this->provisionAttempt($userInfo, $config));
                }
            } catch (ProvisioningException $e) {
                throw $e;
            } catch (DbalException) {
                throw new ProvisioningException('Failed to provision ChurchTools member.', ProvisioningException::CATEGORY_DATABASE);
            }

            $this->logger?->warning('Rejected ChurchTools member creation due to username uniqueness conflict.', [
                'category' => ProvisioningException::CATEGORY_USERNAME_COLLISION,
                'ct_person_id' => $userInfo->id,
            ]);

            throw new ProvisioningException('Generated username is already in use.', ProvisioningException::CATEGORY_USERNAME_COLLISION);
        } catch (DbalException) {
            throw new ProvisioningException('Failed to provision ChurchTools member.', ProvisioningException::CATEGORY_DATABASE);
        }
    }

    private function provisionAttempt(UserInfo $userInfo, OAuthClientConfig $config): string
    {
        $row = $this->connection->fetchAssociative(
            'SELECT id, username, firstname, lastname, email, groups, login, disable, start, stop FROM tl_member WHERE ct_person_id = ?',
            [$userInfo->id],
        );

        if (false !== $row) {
            return $this->updateExistingMember($row, $userInfo, $config);
        }

        $emailOwner = $this->connection->fetchOne(
            'SELECT id FROM tl_member WHERE LOWER(email) = LOWER(?) LIMIT 1',
            [$userInfo->email],
        );
        if (false !== $emailOwner) {
            $this->logger?->warning('Rejected ChurchTools login because email belongs to another member.', [
                'category' => ProvisioningException::CATEGORY_EMAIL_COLLISION,
                'ct_person_id' => $userInfo->id,
            ]);

            throw new ProvisioningException('Email address is already assigned to another member.', ProvisioningException::CATEGORY_EMAIL_COLLISION);
        }

        return $this->createMember($userInfo, $config);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function updateExistingMember(array $row, UserInfo $userInfo, OAuthClientConfig $config): string
    {
        $username = \is_string($row['username'] ?? null) ? trim($row['username']) : '';
        $now = $this->now();
        $start = (string) ($row['start'] ?? '');
        $stop = (string) ($row['stop'] ?? '');
        $isInactive = (bool) $row['disable']
            || !(bool) $row['login']
            || ('' !== $start && (int) $start > $now)
            || ('' !== $stop && (int) $stop <= $now);

        if ($isInactive) {
            if ('' !== $username) {
                return $username;
            }

            throw new ProvisioningException('Linked member cannot log in.', ProvisioningException::CATEGORY_DATABASE);
        }

        if ('' === $username) {
            throw new ProvisioningException('Linked member has no username.', ProvisioningException::CATEGORY_DATABASE);
        }

        $memberId = (int) $row['id'];
        $updates = ['ct_last_sync' => $now];
        $changed = false;

        if ($config->syncProfile) {
            if ((string) ($row['firstname'] ?? '') !== $userInfo->firstName) {
                $updates['firstname'] = $userInfo->firstName;
                $changed = true;
            }

            if ((string) ($row['lastname'] ?? '') !== $userInfo->lastName) {
                $updates['lastname'] = $userInfo->lastName;
                $changed = true;
            }

            if ((string) ($row['email'] ?? '') !== $userInfo->email) {
                $collision = $this->connection->fetchOne(
                    'SELECT id FROM tl_member WHERE LOWER(email) = LOWER(?) AND id != ? LIMIT 1',
                    [$userInfo->email, $memberId],
                );
                if (false !== $collision) {
                    $this->logger?->warning('Skipped email update due to collision with another member.', [
                        'category' => ProvisioningException::CATEGORY_EMAIL_COLLISION,
                        'member_id' => $memberId,
                        'ct_person_id' => $userInfo->id,
                    ]);
                } else {
                    $updates['email'] = $userInfo->email;
                    $changed = true;
                }
            }
        }

        if ($config->syncGroups && null !== $userInfo->groups) {
            $currentGroupIds = $this->deserializeGroupIds($row['groups'] ?? null);
            $configuredMappings = $this->loadConfiguredGroupMappings();
            $reconciledGroupIds = $this->reconcileGroups($currentGroupIds, $userInfo->groups, $configuredMappings);

            if (!$this->sameGroupIds($currentGroupIds, $reconciledGroupIds)) {
                $updates['groups'] = $this->serializeGroupIds($reconciledGroupIds);
                $changed = true;
            }
        }

        if ($changed) {
            $updates['tstamp'] = $now;
        }

        $this->connection->update('tl_member', $updates, ['id' => $memberId]);

        return $username;
    }

    private function createMember(UserInfo $userInfo, OAuthClientConfig $config): string
    {
        $username = 'ct_'.$userInfo->id;
        $usernameOwner = $this->connection->fetchOne(
            'SELECT id FROM tl_member WHERE username = ? LIMIT 1',
            [$username],
        );
        if (false !== $usernameOwner) {
            $this->logger?->warning('Rejected ChurchTools member creation due to username uniqueness conflict.', [
                'category' => ProvisioningException::CATEGORY_USERNAME_COLLISION,
                'ct_person_id' => $userInfo->id,
            ]);

            throw new ProvisioningException('Generated username is already in use.', ProvisioningException::CATEGORY_USERNAME_COLLISION);
        }

        $defaultGroupIds = array_map(
            static fn (mixed $id): int => (int) $id,
            $this->connection->fetchFirstColumn('SELECT id FROM tl_member_group WHERE ct_default_group = 1'),
        );

        if ($config->syncGroups && null !== $userInfo->groups) {
            $groupIds = $this->reconcileGroups($defaultGroupIds, $userInfo->groups, $this->loadConfiguredGroupMappings());
        } else {
            $groupIds = array_values(array_unique($defaultGroupIds));
        }

        $now = $this->now();
        $this->connection->insert('tl_member', [
            'tstamp' => $now,
            'dateAdded' => $now,
            'firstname' => $userInfo->firstName,
            'lastname' => $userInfo->lastName,
            'email' => $userInfo->email,
            'username' => $username,
            'password' => '',
            'login' => 1,
            'disable' => 0,
            'groups' => $this->serializeGroupIds($groupIds),
            'ct_person_id' => $userInfo->id,
            'ct_last_sync' => $now,
        ]);

        return $username;
    }

    /**
     * @return array<int, string>
     */
    private function loadConfiguredGroupMappings(): array
    {
        $rows = $this->connection->fetchAllAssociative(
            "SELECT id, ct_group_identifier FROM tl_member_group WHERE ct_group_identifier IS NOT NULL AND ct_group_identifier != ''",
        );

        $mappings = [];
        foreach ($rows as $row) {
            $identifier = trim((string) ($row['ct_group_identifier'] ?? ''));
            if ('' !== $identifier) {
                $mappings[(int) $row['id']] = $identifier;
            }
        }

        return $mappings;
    }

    /**
     * Keeps unmapped/manual Contao groups untouched while reconciling CT-mapped groups.
     *
     * @param list<int>          $currentGroupIds
     * @param list<string>       $ctGroups
     * @param array<int, string> $configuredMappings
     *
     * @return list<int>
     */
    private function reconcileGroups(array $currentGroupIds, array $ctGroups, array $configuredMappings): array
    {
        $result = [];
        foreach ($currentGroupIds as $id) {
            if (!isset($configuredMappings[$id])) {
                $result[] = $id;
            }
        }

        foreach ($configuredMappings as $id => $identifier) {
            if (\in_array($identifier, $ctGroups, true)) {
                $result[] = $id;
            }
        }

        return array_values(array_unique($result));
    }

    /**
     * @return list<int>
     */
    private function deserializeGroupIds(mixed $raw): array
    {
        if (!\is_string($raw) && !\is_int($raw)) {
            return [];
        }

        $value = trim((string) $raw);
        if ('' === $value) {
            return [];
        }

        $unserialized = @unserialize($value, ['allowed_classes' => false]);
        if (!\is_array($unserialized)) {
            return [];
        }

        $ids = [];
        foreach ($unserialized as $item) {
            if (\is_int($item) && $item > 0) {
                $ids[] = $item;
            } elseif (\is_string($item) && 1 === preg_match('/^[1-9][0-9]*$/', $item)) {
                $ids[] = (int) $item;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param list<int> $groupIds
     */
    private function serializeGroupIds(array $groupIds): ?string
    {
        return [] === $groupIds ? null : serialize(array_map('strval', $groupIds));
    }

    /**
     * @param list<int> $a
     * @param list<int> $b
     */
    private function sameGroupIds(array $a, array $b): bool
    {
        sort($a, \SORT_NUMERIC);
        sort($b, \SORT_NUMERIC);

        return $a === $b;
    }

    private function now(): int
    {
        return null !== $this->clock ? (int) ($this->clock)() : time();
    }
}
