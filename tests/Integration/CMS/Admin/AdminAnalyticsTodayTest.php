<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\CMS\Admin;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Service\Core\LookupService;
use App\Service\Core\PublicId;
use App\Service\Security\DataAccessSecurityService;
use App\Tests\Support\Factories\GroupFactory;
use App\Tests\Support\Factories\RoleDataAccessFactory;
use App\Tests\Support\Factories\RoleFactory;
use App\Tests\Support\Factories\ScheduledJobFactory;
use App\Tests\Support\Factories\UserFactory;
use App\Tests\Support\QaWebTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * GET /admin/analytics/today: real people and test participants apart, staff
 * without the numbers see only the jobs they may read (C1, D352, D459, D469).
 */
#[Group('integration')]
#[Group('security')]
final class AdminAnalyticsTodayTest extends QaWebTestCase
{
    private const TODAY = '/cms-api/v1/admin/analytics/today';

    public function testTestParticipantsCountApart(): void
    {
        $admin = $this->loginAsQaAdmin();
        $before = $this->todayAs($admin);

        $em = $this->entityManager();
        $users = $this->users();
        $real = $users->createUser('qa.dash.real@tpfwb.test', 'QA Dash Real');
        $test = $users->createUser('qa.dash.test@tpfwb.test', 'QA Dash Test');
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $real->setLastLogin($now);
        $test->setIsTest(true);
        $test->setLastLogin($now);
        $em->flush();

        $jobs = new ScheduledJobFactory($em);
        $jobs->createDueQueuedEmailJob($real, 'qa_dash_real_job');
        $jobs->createDueQueuedEmailJob($test, 'qa_dash_test_job');

        $tableId = $this->insertTable('qa_dash_entries');
        $this->insertRow($tableId, (int) $real->getId());
        $this->insertRow($tableId, (int) $test->getId());

        $after = $this->todayAs($admin);
        self::assertSame(1, $this->intOf($after, ['scheduled_jobs', 'due_today']) - $this->intOf($before, ['scheduled_jobs', 'due_today']));
        self::assertSame(1, $this->intOf($after, ['scheduled_jobs', 'test_due_today']) - $this->intOf($before, ['scheduled_jobs', 'test_due_today']));
        self::assertSame(1, $this->intOf($after, ['data', 'entries_today']) - $this->intOf($before, ['data', 'entries_today']));
        self::assertSame(1, $this->intOf($after, ['data', 'test_entries_today']) - $this->intOf($before, ['data', 'test_entries_today']));
        self::assertSame(1, $this->intOf($after, ['data', 'users_submitted_today']) - $this->intOf($before, ['data', 'users_submitted_today']));
        self::assertSame(1, $this->intOf($after, ['people', 'signed_in_today']) - $this->intOf($before, ['people', 'signed_in_today']));
        self::assertSame(1, $this->intOf($after, ['people', 'test_signed_in_today']) - $this->intOf($before, ['people', 'test_signed_in_today']));
    }

    public function testStaffWithoutNumbersSeeTheirJobsOnly(): void
    {
        $staffEmail = $this->seedStaffJobs();
        $staff = $this->loginAs($staffEmail);
        $envelope = $this->jsonRequest('GET', self::TODAY, null, $staff);
        $today = $this->assertEnvelopeSuccess($envelope);

        self::assertSame(Response::HTTP_OK, $envelope['status'] ?? null);
        self::assertSame(1, $this->intOf($today, ['scheduled_jobs', 'due_today']));
        $jobs = $today['scheduled_jobs'] ?? null;
        self::assertIsArray($jobs);
        $byStatus = $jobs['by_status'] ?? null;
        self::assertIsArray($byStatus);
        self::assertSame(['queued' => 1], $byStatus);
        self::assertArrayHasKey('data', $today);
        self::assertArrayHasKey('people', $today);
        self::assertArrayHasKey('visits', $today);
        self::assertNull($today['data']);
        self::assertNull($today['people']);
        self::assertNull($today['visits']);
    }

    public function testNumbersComeWithAllJobs(): void
    {
        $this->seedStaffJobs();
        $admin = $this->loginAsQaAdmin();
        $adminToday = $this->todayAs($admin);

        $em = $this->entityManager();
        $role = (new RoleFactory($em))->createRole('qa_role_dash_both');
        (new RoleFactory($em))->grantPermission($role, 'admin.analytics.read');
        (new RoleFactory($em))->grantPermission($role, 'admin.scheduled_job.read');
        $person = $this->users()->createUser('qa.dash.both@tpfwb.test', 'QA Dash Both', [], [$role]);
        $token = $this->loginAs((string) $person->getEmail());
        $today = $this->todayAs($token);

        self::assertSame(
            $this->intOf($adminToday, ['scheduled_jobs', 'due_today']),
            $this->intOf($today, ['scheduled_jobs', 'due_today']),
        );
        self::assertIsArray($today['visits'] ?? null);
        self::assertIsArray($today['data'] ?? null);
        self::assertIsArray($today['people'] ?? null);
    }

    public function testSignedInCountsPeopleOfToday(): void
    {
        $admin = $this->loginAsQaAdmin();
        $before = $this->todayAs($admin);

        $em = $this->entityManager();
        $users = $this->users();
        $users->createUser('qa.dash.login.once@tpfwb.test', 'QA Dash Login');
        $yesterdayPerson = $users->createUser('qa.dash.login.yesterday@tpfwb.test', 'QA Dash Yesterday');
        $yesterday = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->setTime(0, 0)->modify('-1 second');
        $yesterdayPerson->setLastLogin($yesterday);
        $em->flush();

        $this->loginTwice('qa.dash.login.once@tpfwb.test');

        $after = $this->todayAs($admin);
        self::assertSame(1, $this->intOf($after, ['people', 'signed_in_today']) - $this->intOf($before, ['people', 'signed_in_today']));
    }

    public function testDeletedTablesDoNotCount(): void
    {
        $admin = $this->loginAsQaAdmin();
        $tableId = $this->insertTable('qa_dash_deleted_table');
        $n = $this->intOf($this->todayAs($admin), ['data', 'total_tables']);

        $this->connection()->executeStatement(
            'UPDATE data_tables SET deleted_at = UTC_TIMESTAMP() WHERE id = :id',
            ['id' => $tableId],
        );
        self::assertSame($n - 1, $this->intOf($this->todayAs($admin), ['data', 'total_tables']));

        $this->connection()->executeStatement(
            'UPDATE data_tables SET deleted_at = NULL WHERE id = :id',
            ['id' => $tableId],
        );
        self::assertSame($n, $this->intOf($this->todayAs($admin), ['data', 'total_tables']));
    }

    /**
     * @return array<string, mixed>
     */
    private function todayAs(string $token): array
    {
        return $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::TODAY, null, $token));
    }

    private function seedStaffJobs(): string
    {
        $em = $this->entityManager();
        $groupA = (new GroupFactory($em))->createGroup('qa_dash_a');
        $groupB = (new GroupFactory($em))->createGroup('qa_dash_b');
        $users = $this->users();
        $personA = $users->createUser('qa.dash.a@tpfwb.test', 'QA Dash A', [$groupA]);
        $personB = $users->createUser('qa.dash.b@tpfwb.test', 'QA Dash B', [$groupB]);
        $jobs = new ScheduledJobFactory($em);
        $jobs->createDueQueuedEmailJob($personA, 'qa_dash_job_a');
        $jobs->createDueQueuedEmailJob($personB, 'qa_dash_job_b');
        $jobs->create(
            LookupService::JOB_TYPES_EMAIL,
            LookupService::SCHEDULED_JOBS_STATUS_QUEUED,
            null,
            new \DateTime('now', new \DateTimeZone('UTC')),
            'qa_dash_job_none',
            ['email' => [
                'recipient_emails' => 'qa.external@tpfwb.test',
                'subject' => 'QA external',
                'body' => 'QA external body',
                'from_email' => 'qa-noreply@tpfwb.test',
                'from_name' => 'QA',
                'is_html' => false,
            ]],
        );

        $role = (new RoleFactory($em))->createRole('qa_role_dash_jobs');
        (new RoleFactory($em))->grantPermission($role, 'admin.scheduled_job.read');
        (new RoleDataAccessFactory(
            $em,
            $this->service(LookupService::class),
            $this->service(DataAccessSecurityService::class),
        ))->grantGroupAccess($role, (int) $groupA->getId(), DataAccessSecurityService::PERMISSION_READ);
        $staff = $users->createUser('qa.dash.staff@tpfwb.test', 'QA Dash Staff', [], [$role]);

        return (string) $staff->getEmail();
    }

    private function loginTwice(string $email): void
    {
        foreach ([1, 2] as $_) {
            $this->client->request(
                'POST',
                '/cms-api/v1/auth/login',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode(['email' => $email, 'password' => QaBaselineFixture::QA_PASSWORD], JSON_THROW_ON_ERROR),
            );
            self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        }
    }

    private function insertTable(string $name): int
    {
        $this->connection()->executeStatement(
            'INSERT INTO data_tables (name, timestamp) VALUES (:n, UTC_TIMESTAMP())',
            ['n' => $name],
        );

        return (int) $this->connection()->lastInsertId();
    }

    private function insertRow(int $tableId, int $userId): void
    {
        $this->connection()->executeStatement(
            'INSERT INTO data_rows (id_data_tables, id_users, timestamp, version, public_id) VALUES (:t, :u, UTC_TIMESTAMP(), 1, :p)',
            ['t' => $tableId, 'u' => $userId, 'p' => PublicId::generate()],
        );
    }

    /**
     * @param array<string, mixed> $payload
     * @param list<string> $path
     */
    private function intOf(array $payload, array $path): int
    {
        $value = $payload;
        foreach ($path as $key) {
            self::assertIsArray($value);
            $value = $value[$key] ?? null;
        }
        self::assertIsInt($value);

        return $value;
    }

    private function users(): UserFactory
    {
        return new UserFactory(
            $this->entityManager(),
            $this->service(UserPasswordHasherInterface::class),
            $this->service(LookupService::class),
            $this->service(\Psr\Clock\ClockInterface::class),
        );
    }

    private function entityManager(): EntityManagerInterface
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return $em;
    }

    private function connection(): Connection
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }
}
