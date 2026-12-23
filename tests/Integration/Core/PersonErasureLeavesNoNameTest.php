<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Core;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\User;
use App\Service\Auth\PasswordResetService;
use App\Service\CMS\Admin\AdminUserReader;
use App\Service\CMS\Admin\AdminUserService;
use App\Service\CMS\DataService;
use App\Service\Core\LookupService;
use App\Service\Core\ScheduledJobExecutor;
use App\Tests\Support\Factories\UserFactory;
use App\Tests\Support\QaKernelTestCase;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * After an erasure no text or JSON column holds the person's unique name or e-mail (F753, D348).
 */
#[Group('security')]
final class PersonErasureLeavesNoNameTest extends QaKernelTestCase
{
    private const NAME = 'Qa Uniquename';
    private const EMAIL = 'qa.uniquename@tpfwb.test';

    public function testNothingNamesTheErasedPerson(): void
    {
        $users = new UserFactory(
            $this->em,
            $this->service(UserPasswordHasherInterface::class),
            $this->service(LookupService::class),
            $this->service(\Psr\Clock\ClockInterface::class),
        );
        $person = $users->createUser(self::EMAIL, self::NAME);
        $userId = (int) $person->getId();
        $admin = $this->em->getRepository(User::class)->findOneBy(['email' => QaBaselineFixture::QA_ADMIN_EMAIL]);
        self::assertInstanceOf(User::class, $admin);

        $person->setName('Qa Renamed');
        $this->em->flush();

        $this->service(PasswordResetService::class)->requestReset(self::EMAIL);
        $jobId = $this->em->getConnection()->fetchOne(
            'SELECT id FROM scheduled_jobs WHERE id_users = :user ORDER BY id DESC',
            ['user' => $userId],
        );
        if (is_numeric($jobId)) {
            $this->service(ScheduledJobExecutor::class)->executeJob((int) $jobId, LookupService::TRANSACTION_BY_BY_CRON_JOB);
        }

        $this->actAs($admin);
        $read = $this->service(AdminUserReader::class)->getUserById($userId);
        self::assertSame(self::EMAIL, $read['email'] ?? null);

        $this->actAs($person);
        $record = $this->service(DataService::class)->saveData(
            'qa_erasure_name',
            ['title' => self::NAME, 'trigger_type' => LookupService::ACTION_TRIGGER_TYPES_FINISHED],
            LookupService::TRANSACTION_BY_BY_USER,
        );
        self::assertIsInt($record);

        $this->actAs($admin);
        $this->service(AdminUserService::class)->deleteUser((int) $admin->getId(), $userId);
        $this->em->clear();

        self::assertNull($this->em->getRepository(User::class)->find($userId));

        $hits = $this->searchEveryTextColumn([self::NAME, self::EMAIL]);
        self::assertSame([], $hits, 'No text or JSON column still holds the erased name or e-mail: ' . implode(', ', $hits));

        $deleteRows = $this->em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM transactions t INNER JOIN lookups l ON l.id = t.id_transaction_types'
            . ' WHERE l.lookup_code = :code AND t.table_name = :table AND t.id_table_name = :id',
            ['code' => 'delete', 'table' => 'users', 'id' => $userId],
        );
        self::assertIsNumeric($deleteRows);
        self::assertGreaterThanOrEqual(1, (int) $deleteRows, 'The transactions row of type delete exists.');
    }

    /**
     * @param list<string> $needles
     * @return list<string>
     */
    private function searchEveryTextColumn(array $needles): array
    {
        $db = $this->em->getConnection();
        $columns = $db->fetchAllAssociative(
            "SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS"
            . " WHERE TABLE_SCHEMA = DATABASE() AND DATA_TYPE IN ('char','varchar','tinytext','text','mediumtext','longtext','json')",
        );
        $hits = [];
        foreach ($columns as $column) {
            $table = $column['TABLE_NAME'] ?? null;
            $name = $column['COLUMN_NAME'] ?? null;
            self::assertIsString($table);
            self::assertIsString($name);
            foreach ($needles as $needle) {
                $count = $db->fetchOne(
                    'SELECT COUNT(*) FROM `' . str_replace('`', '``', $table) . '` WHERE `' . str_replace('`', '``', $name) . '` LIKE :needle',
                    ['needle' => '%' . $needle . '%'],
                );
                if (is_numeric($count) && (int) $count > 0) {
                    $hits[] = $table . '.' . $name . '=' . $needle;
                }
            }
        }

        return $hits;
    }

    private function actAs(User $user): void
    {
        $this->service(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
    }
}
