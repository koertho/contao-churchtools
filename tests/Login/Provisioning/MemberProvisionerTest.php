<?php

declare(strict_types=1);

namespace Koertho\ContaoChurchTools\Tests\Login\Provisioning;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractStatementMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use Doctrine\DBAL\DriverManager;
use Koertho\ContaoChurchTools\Login\Config\OAuthClientConfig;
use Koertho\ContaoChurchTools\Login\OAuth\UserInfo;
use Koertho\ContaoChurchTools\Login\Provisioning\MemberProvisioner;
use Koertho\ContaoChurchTools\Login\Provisioning\ProvisioningException;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

final class MemberProvisionerTest extends TestCase
{
    public function testAutoCreateWithMultipleDefaultGroupsAndSelectiveMappings(): void
    {
        $db = self::createDatabase();
        $db->insert('tl_member_group', ['id' => 1, 'name' => 'Default A', 'ct_default_group' => 1, 'ct_group_identifier' => null]);
        $db->insert('tl_member_group', ['id' => 2, 'name' => 'Default B', 'ct_default_group' => 1, 'ct_group_identifier' => null]);
        $db->insert('tl_member_group', ['id' => 3, 'name' => 'Default + Mapped Unmatched', 'ct_default_group' => 1, 'ct_group_identifier' => 'Leitung']);
        $db->insert('tl_member_group', ['id' => 4, 'name' => 'Technik One', 'ct_default_group' => 0, 'ct_group_identifier' => 'Technik']);
        $db->insert('tl_member_group', ['id' => 5, 'name' => 'Technik Two', 'ct_default_group' => 0, 'ct_group_identifier' => 'Technik']);
        $db->insert('tl_member_group', ['id' => 6, 'name' => 'Hauskreis Leiter', 'ct_default_group' => 0, 'ct_group_identifier' => 'Hauskreis_Leiter']);
        $db->insert('tl_member_group', ['id' => 7, 'name' => 'Unmatched', 'ct_default_group' => 0, 'ct_group_identifier' => 'Other']);

        $now = 1700000100;
        $provisioner = new MemberProvisioner($db, null, static fn (): int => $now);

        $username = $provisioner->provision(
            new UserInfo(
                id: 42,
                firstName: 'Max',
                lastName: 'Mustermann',
                email: 'max@example.invalid',
                userName: 'mmustermann',
                groups: ['Technik', 'Hauskreis_Leiter'],
            ),
            self::config(),
        );

        self::assertSame('ct_42', $username);

        $member = $db->fetchAssociative('SELECT * FROM tl_member WHERE ct_person_id = 42');
        self::assertIsArray($member);
        self::assertSame('ct_42', $member['username']);
        self::assertSame('', $member['password']);
        self::assertSame(1, (int) $member['login']);
        self::assertSame(0, (int) $member['disable']);
        self::assertSame(1700000100, (int) $member['dateAdded']);
        self::assertSame(1700000100, (int) $member['tstamp']);
        self::assertSame(1700000100, (int) $member['ct_last_sync']);
        self::assertSame('Max', $member['firstname']);
        self::assertSame('Mustermann', $member['lastname']);
        self::assertSame('max@example.invalid', $member['email']);
        self::assertSame(['1', '2', '4', '5', '6'], unserialize((string) $member['groups'], ['allowed_classes' => false]));
    }

    public function testAutoCreateWithoutDefaultOrMatchedGroupsStoresNull(): void
    {
        $db = self::createDatabase();
        $now = 1700000200;
        $provisioner = new MemberProvisioner($db, null, static fn (): int => $now);

        $username = $provisioner->provision(
            new UserInfo(id: 5, firstName: 'Anna', lastName: 'Beispiel', email: 'anna@example.invalid', groups: []),
            self::config(),
        );

        self::assertSame('ct_5', $username);
        self::assertNull($db->fetchOne('SELECT groups FROM tl_member WHERE ct_person_id = 5'));
    }

    public function testExistingManuallyLinkedMemberUsesDatabaseUsernameAndRespectsSyncProfile(): void
    {
        $db = self::createDatabase();
        $db->insert('tl_member', [
            'id' => 10,
            'tstamp' => 1690000000,
            'dateAdded' => 1680000000,
            'firstname' => 'OldFirst',
            'lastname' => 'OldLast',
            'email' => 'old@example.invalid',
            'username' => 'max.custom',
            'password' => '$2y$13$existinghash',
            'login' => 1,
            'disable' => 0,
            'groups' => null,
            'ct_person_id' => 99,
            'ct_last_sync' => null,
        ]);

        $now = 1700000300;
        $provisioner = new MemberProvisioner($db, null, static function () use (&$now): int {
            return $now;
        });

        // With syncProfile: false -> profile & tstamp untouched, ct_last_sync updated, real username returned
        $username = $provisioner->provision(
            new UserInfo(id: 99, firstName: 'NewFirst', lastName: 'NewLast', email: 'new@example.invalid', userName: 'ignored', groups: null),
            self::config(syncProfile: false),
        );

        self::assertSame('max.custom', $username);
        $row = $db->fetchAssociative('SELECT firstname, lastname, email, tstamp, ct_last_sync FROM tl_member WHERE id = 10');
        self::assertSame('OldFirst', $row['firstname']);
        self::assertSame('OldLast', $row['lastname']);
        self::assertSame('old@example.invalid', $row['email']);
        self::assertSame(1690000000, (int) $row['tstamp']);
        self::assertSame(1700000300, (int) $row['ct_last_sync']);

        // With syncProfile: true -> profile & tstamp updated
        $now = 1700000400;
        $username = $provisioner->provision(
            new UserInfo(id: 99, firstName: 'NewFirst', lastName: 'NewLast', email: 'new@example.invalid', groups: null),
            self::config(syncProfile: true),
        );

        self::assertSame('max.custom', $username);
        $row = $db->fetchAssociative('SELECT firstname, lastname, email, tstamp, ct_last_sync FROM tl_member WHERE id = 10');
        self::assertSame('NewFirst', $row['firstname']);
        self::assertSame('NewLast', $row['lastname']);
        self::assertSame('new@example.invalid', $row['email']);
        self::assertSame(1700000400, (int) $row['tstamp']);
        self::assertSame(1700000400, (int) $row['ct_last_sync']);
    }

    public function testExistingMemberProfileEmailCollisionPreservesEmailAndLogsWithoutPii(): void
    {
        $db = self::createDatabase();
        $db->insert('tl_member', [
            'id' => 1,
            'tstamp' => 1690000000,
            'firstname' => 'First',
            'lastname' => 'One',
            'email' => 'first@example.invalid',
            'username' => 'ct_10',
            'login' => 1,
            'disable' => 0,
            'ct_person_id' => 10,
        ]);
        $db->insert('tl_member', [
            'id' => 2,
            'tstamp' => 1690000000,
            'firstname' => 'Second',
            'lastname' => 'Two',
            'email' => 'Taken@Example.Invalid',
            'username' => 'other_user',
            'login' => 1,
            'disable' => 0,
            'ct_person_id' => null,
        ]);

        $logger = self::createCapturingLogger();
        $now = 1700000500;
        $provisioner = new MemberProvisioner($db, $logger, static fn (): int => $now);

        $username = $provisioner->provision(
            new UserInfo(id: 10, firstName: 'UpdatedFirst', lastName: 'UpdatedLast', email: 'taken@example.invalid', groups: null),
            self::config(),
        );

        self::assertSame('ct_10', $username);
        $row = $db->fetchAssociative('SELECT firstname, lastname, email FROM tl_member WHERE id = 1');
        self::assertSame('UpdatedFirst', $row['firstname']);
        self::assertSame('UpdatedLast', $row['lastname']);
        self::assertSame('first@example.invalid', $row['email']);

        self::assertCount(1, $logger->records);
        self::assertSame('warning', $logger->records[0]['level']);
        $serialized = json_encode($logger->records[0], \JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('taken@example.invalid', strtolower($serialized));
        self::assertStringNotContainsString('UpdatedFirst', $serialized);
        self::assertStringNotContainsString('UpdatedLast', $serialized);

        // Changing casing of the member's own email succeeds without self-collision
        $provisioner->provision(
            new UserInfo(id: 10, firstName: 'UpdatedFirst', lastName: 'UpdatedLast', email: 'First@Example.Invalid', groups: null),
            self::config(),
        );
        self::assertSame('First@Example.Invalid', $db->fetchOne('SELECT email FROM tl_member WHERE id = 1'));
    }

    public function testSelectiveGroupSyncPreservesManualGroupsAndRespectsNullVsEmptyAndSyncFlag(): void
    {
        $db = self::createDatabase();
        $db->insert('tl_member_group', ['id' => 1, 'name' => 'Manual', 'ct_default_group' => 0, 'ct_group_identifier' => null]);
        $db->insert('tl_member_group', ['id' => 2, 'name' => 'Default Pure', 'ct_default_group' => 1, 'ct_group_identifier' => null]);
        $db->insert('tl_member_group', ['id' => 3, 'name' => 'Mapped Old', 'ct_default_group' => 0, 'ct_group_identifier' => 'GroupA']);
        $db->insert('tl_member_group', ['id' => 4, 'name' => 'Mapped New', 'ct_default_group' => 0, 'ct_group_identifier' => 'GroupB']);

        $db->insert('tl_member', [
            'id' => 1,
            'tstamp' => 1690000000,
            'firstname' => 'Max',
            'lastname' => 'Test',
            'email' => 'max@example.invalid',
            'username' => 'ct_20',
            'login' => 1,
            'disable' => 0,
            'groups' => serialize(['1', '2', '3']),
            'ct_person_id' => 20,
        ]);

        $now = 1700000600;
        $provisioner = new MemberProvisioner($db, null, static fn (): int => $now);

        // 1. groups === null skips group sync completely (group 3 is kept!)
        $provisioner->provision(
            new UserInfo(id: 20, firstName: 'Max', lastName: 'Test', email: 'max@example.invalid', groups: null),
            self::config(),
        );
        self::assertSame(['1', '2', '3'], unserialize((string) $db->fetchOne('SELECT groups FROM tl_member WHERE id = 1'), ['allowed_classes' => false]));

        // 2. syncGroups: false skips group sync completely
        $provisioner->provision(
            new UserInfo(id: 20, firstName: 'Max', lastName: 'Test', email: 'max@example.invalid', groups: ['GroupB']),
            self::config(syncGroups: false),
        );
        self::assertSame(['1', '2', '3'], unserialize((string) $db->fetchOne('SELECT groups FROM tl_member WHERE id = 1'), ['allowed_classes' => false]));

        // 3. Reconcile with ['GroupB']: keeps 1 & 2, removes 3, adds 4
        $provisioner->provision(
            new UserInfo(id: 20, firstName: 'Max', lastName: 'Test', email: 'max@example.invalid', groups: ['GroupB']),
            self::config(syncGroups: true),
        );
        self::assertSame(['1', '2', '4'], unserialize((string) $db->fetchOne('SELECT groups FROM tl_member WHERE id = 1'), ['allowed_classes' => false]));

        // 4. Empty groups [] removes configured group 4 while preserving manual 1 and pure default 2
        $provisioner->provision(
            new UserInfo(id: 20, firstName: 'Max', lastName: 'Test', email: 'max@example.invalid', groups: []),
            self::config(syncGroups: true),
        );
        self::assertSame(['1', '2'], unserialize((string) $db->fetchOne('SELECT groups FROM tl_member WHERE id = 1'), ['allowed_classes' => false]));
    }

    public function testDisabledAndLoginDisabledMembersSkipSyncAndReturnActualUsername(): void
    {
        $db = self::createDatabase();
        $db->insert('tl_member_group', ['id' => 1, 'name' => 'Mapped', 'ct_default_group' => 0, 'ct_group_identifier' => 'Technik']);
        $db->insert('tl_member', [
            'id' => 1,
            'tstamp' => 1690000000,
            'firstname' => 'Disabled',
            'lastname' => 'User',
            'email' => 'disabled@example.invalid',
            'username' => 'custom.disabled',
            'login' => 1,
            'disable' => 1,
            'groups' => serialize(['1']),
            'ct_person_id' => 30,
            'ct_last_sync' => 1690000000,
        ]);
        $db->insert('tl_member', [
            'id' => 2,
            'tstamp' => 1690000000,
            'firstname' => 'NoLogin',
            'lastname' => 'User',
            'email' => 'nologin@example.invalid',
            'username' => 'custom.nologin',
            'login' => 0,
            'disable' => 0,
            'groups' => serialize(['1']),
            'ct_person_id' => 31,
            'ct_last_sync' => 1690000000,
        ]);

        $now = 1700000700;
        $provisioner = new MemberProvisioner($db, null, static fn (): int => $now);

        self::assertSame('custom.disabled', $provisioner->provision(
            new UserInfo(id: 30, firstName: 'Changed', lastName: 'Changed', email: 'changed1@example.invalid', groups: []),
            self::config(),
        ));
        self::assertSame('Disabled', $db->fetchOne('SELECT firstname FROM tl_member WHERE id = 1'));
        self::assertSame(1690000000, (int) $db->fetchOne('SELECT ct_last_sync FROM tl_member WHERE id = 1'));
        self::assertSame(['1'], unserialize((string) $db->fetchOne('SELECT groups FROM tl_member WHERE id = 1'), ['allowed_classes' => false]));

        self::assertSame('custom.nologin', $provisioner->provision(
            new UserInfo(id: 31, firstName: 'Changed', lastName: 'Changed', email: 'changed2@example.invalid', groups: []),
            self::config(),
        ));
        self::assertSame('NoLogin', $db->fetchOne('SELECT firstname FROM tl_member WHERE id = 2'));
        self::assertSame(1690000000, (int) $db->fetchOne('SELECT ct_last_sync FROM tl_member WHERE id = 2'));
    }

    public function testScheduledInactiveStartStopMembersSkipSyncAndActiveBoundarySyncs(): void
    {
        $db = self::createDatabase();
        $db->insert('tl_member_group', ['id' => 1, 'name' => 'Mapped', 'ct_default_group' => 0, 'ct_group_identifier' => 'Technik']);
        $now = 1700000700;

        // 1. start > now -> inactive, skips sync
        $db->insert('tl_member', [
            'id' => 1,
            'tstamp' => 1690000000,
            'firstname' => 'FutureStart',
            'lastname' => 'User',
            'email' => 'future@example.invalid',
            'username' => 'custom.future',
            'login' => 1,
            'disable' => 0,
            'start' => (string) ($now + 1),
            'stop' => '',
            'groups' => serialize(['1']),
            'ct_person_id' => 32,
            'ct_last_sync' => 1690000000,
        ]);

        // 2. stop <= now -> expired, skips sync
        $db->insert('tl_member', [
            'id' => 2,
            'tstamp' => 1690000000,
            'firstname' => 'PastStop',
            'lastname' => 'User',
            'email' => 'past@example.invalid',
            'username' => 'custom.past',
            'login' => 1,
            'disable' => 0,
            'start' => '',
            'stop' => (string) $now,
            'groups' => serialize(['1']),
            'ct_person_id' => 33,
            'ct_last_sync' => 1690000000,
        ]);

        // 3. start == now && stop == now + 1 -> active, syncs normally
        $db->insert('tl_member', [
            'id' => 3,
            'tstamp' => 1690000000,
            'firstname' => 'ActiveBoundary',
            'lastname' => 'User',
            'email' => 'active@example.invalid',
            'username' => 'custom.active',
            'login' => 1,
            'disable' => 0,
            'start' => (string) $now,
            'stop' => (string) ($now + 1),
            'groups' => serialize(['1']),
            'ct_person_id' => 34,
            'ct_last_sync' => 1690000000,
        ]);

        $provisioner = new MemberProvisioner($db, null, static fn (): int => $now);

        self::assertSame('custom.future', $provisioner->provision(
            new UserInfo(id: 32, firstName: 'Changed', lastName: 'User', email: 'changed1@example.invalid', groups: []),
            self::config(),
        ));
        self::assertSame('FutureStart', $db->fetchOne('SELECT firstname FROM tl_member WHERE id = 1'));
        self::assertSame(1690000000, (int) $db->fetchOne('SELECT ct_last_sync FROM tl_member WHERE id = 1'));
        self::assertSame(['1'], unserialize((string) $db->fetchOne('SELECT groups FROM tl_member WHERE id = 1'), ['allowed_classes' => false]));

        self::assertSame('custom.past', $provisioner->provision(
            new UserInfo(id: 33, firstName: 'Changed', lastName: 'User', email: 'changed2@example.invalid', groups: []),
            self::config(),
        ));
        self::assertSame('PastStop', $db->fetchOne('SELECT firstname FROM tl_member WHERE id = 2'));
        self::assertSame(1690000000, (int) $db->fetchOne('SELECT ct_last_sync FROM tl_member WHERE id = 2'));
        self::assertSame(['1'], unserialize((string) $db->fetchOne('SELECT groups FROM tl_member WHERE id = 2'), ['allowed_classes' => false]));

        self::assertSame('custom.active', $provisioner->provision(
            new UserInfo(id: 34, firstName: 'Synced', lastName: 'User', email: 'active@example.invalid', groups: []),
            self::config(),
        ));
        self::assertSame('Synced', $db->fetchOne('SELECT firstname FROM tl_member WHERE id = 3'));
        self::assertSame($now, (int) $db->fetchOne('SELECT ct_last_sync FROM tl_member WHERE id = 3'));
        self::assertNull($db->fetchOne('SELECT groups FROM tl_member WHERE id = 3'));
    }

    public function testArchivedChurchToolsAccountIsRejectedWithoutModifyingDatabase(): void
    {
        $db = self::createDatabase();
        $db->insert('tl_member', [
            'id' => 1,
            'tstamp' => 1690000000,
            'firstname' => 'Existing',
            'lastname' => 'User',
            'email' => 'archived@example.invalid',
            'username' => 'ct_40',
            'login' => 1,
            'disable' => 0,
            'ct_person_id' => 40,
            'ct_last_sync' => 1690000000,
        ]);

        $logger = self::createCapturingLogger();
        $provisioner = new MemberProvisioner($db, $logger, static fn (): int => 1700000800);

        try {
            $provisioner->provision(
                new UserInfo(id: 40, firstName: 'Changed', lastName: 'User', email: 'archived@example.invalid', isArchived: true),
                self::config(),
            );
            self::fail('Expected archived exception.');
        } catch (ProvisioningException $e) {
            self::assertSame(ProvisioningException::CATEGORY_ARCHIVED, $e->category);
            self::assertSame('Existing', $db->fetchOne('SELECT firstname FROM tl_member WHERE id = 1'));
            self::assertSame(1690000000, (int) $db->fetchOne('SELECT ct_last_sync FROM tl_member WHERE id = 1'));
            self::assertCount(1, $logger->records);
            self::assertSame('notice', $logger->records[0]['level']);
        }
    }

    public function testEmailCollisionOnAutoCreateRejectsUnlinkedAndOtherCtMemberWithoutPii(): void
    {
        $db = self::createDatabase();
        $db->insert('tl_member', [
            'id' => 1,
            'firstname' => 'Local',
            'lastname' => 'User',
            'email' => 'Family@Example.Invalid',
            'username' => 'local_member',
            'login' => 1,
            'disable' => 0,
            'ct_person_id' => null,
        ]);
        $db->insert('tl_member', [
            'id' => 2,
            'firstname' => 'Linked',
            'lastname' => 'Partner',
            'email' => 'Couple@Example.Invalid',
            'username' => 'ct_51',
            'login' => 1,
            'disable' => 0,
            'ct_person_id' => 51,
        ]);

        $logger = self::createCapturingLogger();
        $provisioner = new MemberProvisioner($db, $logger, static fn (): int => 1700000900);

        foreach ([
            [60, 'family@example.invalid'],
            [61, 'couple@example.invalid'],
        ] as [$ctId, $email]) {
            try {
                $provisioner->provision(
                    new UserInfo(id: $ctId, firstName: 'SecretFirst', lastName: 'SecretLast', email: $email),
                    self::config(),
                );
                self::fail('Expected email collision exception.');
            } catch (ProvisioningException $e) {
                self::assertSame(ProvisioningException::CATEGORY_EMAIL_COLLISION, $e->category);
                self::assertNull($e->getPrevious());
                self::assertStringNotContainsString($email, strtolower((string) $e));
                self::assertFalse($db->fetchOne('SELECT id FROM tl_member WHERE ct_person_id = ?', [$ctId]));
            }
        }

        self::assertCount(2, $logger->records);
        $serializedLogs = json_encode($logger->records, \JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('family@example.invalid', strtolower($serializedLogs));
        self::assertStringNotContainsString('couple@example.invalid', strtolower($serializedLogs));
        self::assertStringNotContainsString('SecretFirst', $serializedLogs);
        self::assertStringNotContainsString('SecretLast', $serializedLogs);
    }

    public function testUsernameCollisionDoesNotHijackExistingMember(): void
    {
        $db = self::createDatabase();
        $db->insert('tl_member', [
            'id' => 1,
            'firstname' => 'Existing',
            'lastname' => 'Owner',
            'email' => 'owner@example.invalid',
            'username' => 'ct_77',
            'login' => 1,
            'disable' => 0,
            'ct_person_id' => null,
        ]);

        $logger = self::createCapturingLogger();
        $provisioner = new MemberProvisioner($db, $logger, static fn (): int => 1700001000);

        try {
            $provisioner->provision(
                new UserInfo(id: 77, firstName: 'New', lastName: 'Person', email: 'new@example.invalid'),
                self::config(),
            );
            self::fail('Expected username collision exception.');
        } catch (ProvisioningException $e) {
            self::assertSame(ProvisioningException::CATEGORY_USERNAME_COLLISION, $e->category);
            self::assertNull($db->fetchOne('SELECT ct_person_id FROM tl_member WHERE id = 1'));
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM tl_member'));
            self::assertCount(1, $logger->records);
        }
    }

    public function testConcurrentDoubleClickRaceRecoversOnceRowExists(): void
    {
        $raceMiddleware = new class implements Middleware {
            public bool $armed = true;

            public function wrap(Driver $driver): Driver
            {
                $middleware = $this;

                return new class($driver, $middleware) extends AbstractDriverMiddleware {
                    public function __construct(Driver $driver, private readonly object $middleware)
                    {
                        parent::__construct($driver);
                    }

                    public function connect(#[\SensitiveParameter] array $params): DriverConnection
                    {
                        $conn = parent::connect($params);
                        $middleware = $this->middleware;

                        return new class($conn, $middleware) extends AbstractConnectionMiddleware {
                            private bool $commitWinnerOnRollback = false;

                            public function __construct(
                                private readonly DriverConnection $inner,
                                private readonly object $middleware,
                            ) {
                                parent::__construct($inner);
                            }

                            public function prepare(string $sql): Statement
                            {
                                $stmt = parent::prepare($sql);
                                if (!$this->middleware->armed || !str_starts_with($sql, 'INSERT INTO tl_member')) {
                                    return $stmt;
                                }

                                $this->middleware->armed = false;
                                $this->commitWinnerOnRollback = true;
                                $inner = $this->inner;

                                return new class($stmt, $inner) extends AbstractStatementMiddleware {
                                    public function __construct(
                                        Statement $stmt,
                                        private readonly DriverConnection $inner,
                                    ) {
                                        parent::__construct($stmt);
                                    }

                                    public function execute(): Result
                                    {
                                        // Simulate another request inserting ct_person_id=88 right before our INSERT.
                                        $this->inner->exec("INSERT INTO tl_member (tstamp, dateAdded, firstname, lastname, email, username, password, login, disable, ct_person_id, ct_last_sync) VALUES (1700001099, 1700001099, 'Max', 'Race', 'race@example.invalid', 'ct_88', '', 1, 0, 88, 1700001099)");

                                        return parent::execute();
                                    }
                                };
                            }

                            public function rollBack(): void
                            {
                                parent::rollBack();

                                if ($this->commitWinnerOnRollback) {
                                    $this->commitWinnerOnRollback = false;
                                    // Persist the concurrent winner outside the rolled-back transaction.
                                    $this->inner->exec("INSERT INTO tl_member (tstamp, dateAdded, firstname, lastname, email, username, password, login, disable, ct_person_id, ct_last_sync) VALUES (1700001099, 1700001099, 'Max', 'Race', 'race@example.invalid', 'ct_88', '', 1, 0, 88, 1700001099)");
                                }
                            }
                        };
                    }
                };
            }
        };

        $db = self::createDatabase($raceMiddleware);
        $now = 1700001100;
        $provisioner = new MemberProvisioner($db, null, static fn (): int => $now);

        $username = $provisioner->provision(
            new UserInfo(id: 88, firstName: 'Max', lastName: 'Race', email: 'race@example.invalid', groups: []),
            self::config(),
        );

        self::assertSame('ct_88', $username);
        self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM tl_member WHERE ct_person_id = 88'));
        self::assertSame(1700001100, (int) $db->fetchOne('SELECT ct_last_sync FROM tl_member WHERE ct_person_id = 88'));
    }

    private static function createDatabase(?Middleware $middleware = null): Connection
    {
        $configuration = new Configuration();
        if (null !== $middleware) {
            $configuration->setMiddlewares([$middleware]);
        }

        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration);
        $db->executeStatement(<<<'SQL'
            CREATE TABLE tl_member (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                tstamp INTEGER NOT NULL DEFAULT 0,
                dateAdded INTEGER NOT NULL DEFAULT 0,
                firstname TEXT NOT NULL DEFAULT '',
                lastname TEXT NOT NULL DEFAULT '',
                email TEXT NOT NULL DEFAULT '',
                username TEXT UNIQUE,
                password TEXT NOT NULL DEFAULT '',
                login INTEGER NOT NULL DEFAULT 0,
                disable INTEGER NOT NULL DEFAULT 0,
                start TEXT NOT NULL DEFAULT '',
                stop TEXT NOT NULL DEFAULT '',
                groups BLOB NULL,
                ct_person_id INTEGER UNIQUE,
                ct_last_sync INTEGER NULL
            )
            SQL);
        $db->executeStatement(<<<'SQL'
            CREATE TABLE tl_member_group (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL DEFAULT '',
                ct_default_group INTEGER NOT NULL DEFAULT 0,
                ct_group_identifier TEXT NULL
            )
            SQL);

        return $db;
    }

    private static function config(bool $syncProfile = true, bool $syncGroups = true): OAuthClientConfig
    {
        return new OAuthClientConfig(
            enabled: true,
            instanceUrl: 'https://churchtools.example.org',
            clientId: 'client-123',
            clientSecret: 'secret-xyz',
            syncProfile: $syncProfile,
            syncGroups: $syncGroups,
            rememberMe: false,
        );
    }

    private static function createCapturingLogger(): object
    {
        return new class extends AbstractLogger {
            /** @var list<array{level: mixed, message: string, context: array<mixed>}> */
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = [
                    'level' => $level,
                    'message' => (string) $message,
                    'context' => $context,
                ];
            }
        };
    }
}
