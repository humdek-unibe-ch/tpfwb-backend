<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Admin;

use App\Entity\User;
use App\Service\Core\LookupService;
use App\Service\Security\DataAccessSecurityService;
use App\Tests\Support\Factories\GroupFactory;
use App\Tests\Support\Factories\RoleDataAccessFactory;
use App\Tests\Support\Factories\RoleFactory;
use App\Tests\Support\Factories\ScheduledJobFactory;
use App\Tests\Support\Factories\UserFactory;
use App\Tests\Support\QaWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group as TestGroup;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Staff see jobs about people they may read; a job with no person is for the superuser only (D352, F747).
 */
#[TestGroup('security')]
final class ScheduledJobScopeTest extends QaWebTestCase
{
    private const LIST = '/cms-api/v1/admin/scheduled-jobs?page=1&pageSize=100';
    private const STATS = '/cms-api/v1/admin/scheduled-jobs/stats';

    public function testStaffSeeOnlyTheirParticipants(): void
    {
        [$staffEmail, $jobA, $jobB, $jobExternal] = $this->seedScope();

        $staff = $this->loginAs($staffEmail);
        $list = $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::LIST, null, $staff));
        $ids = $this->jobIds($list);
        self::assertSame([$jobA], $ids);
        self::assertSame(1, $list['totalCount'] ?? null);
        $stats = $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::STATS, null, $staff));
        self::assertSame(1, $stats['total'] ?? null);

        $admin = $this->loginAsQaAdmin();
        $adminList = $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::LIST, null, $admin));
        $adminIds = $this->jobIds($adminList);
        self::assertContains($jobA, $adminIds);
        self::assertContains($jobB, $adminIds);
        self::assertContains($jobExternal, $adminIds);
        $adminStats = $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::STATS, null, $admin));
        self::assertSame($adminList['totalCount'] ?? null, $adminStats['total'] ?? null);
        self::assertGreaterThan(1, $adminStats['total'] ?? 0, 'The superuser sees jobs staff of A do not.');
    }

    /** The list is cached; access taken away must show in the very next answer. */
    public function testALostGroupLeavesTheCachedList(): void
    {
        [$staffEmail, $jobA] = $this->seedScope();
        $staff = $this->loginAs($staffEmail);
        self::assertSame([$jobA], $this->jobIds($this->assertEnvelopeSuccess($this->jsonRequest('GET', self::LIST, null, $staff))));

        $this->entityManager()->getConnection()->executeStatement(
            'DELETE rda FROM role_data_access rda INNER JOIN roles r ON r.id = rda.id_roles WHERE r.name = :role',
            ['role' => 'qa_role_job_scope_read'],
        );

        self::assertSame([], $this->jobIds($this->assertEnvelopeSuccess($this->jsonRequest('GET', self::LIST, null, $staff))));
    }

    public function testAForeignJobIsNotFound(): void
    {
        [$staffEmail, , $jobB] = $this->seedScope(true);
        $staff = $this->loginAs($staffEmail);
        $em = $this->entityManager();
        $snapshot = $em->getConnection()->fetchAssociative('SELECT id, id_users, id_subject_users, id_job_status, config, description FROM scheduled_jobs WHERE id = :id', ['id' => $jobB]);

        foreach ([
            ['GET', '/cms-api/v1/admin/scheduled-jobs/' . $jobB, null],
            ['GET', '/cms-api/v1/admin/scheduled-jobs/' . $jobB . '/transactions', null],
            ['POST', '/cms-api/v1/admin/scheduled-jobs/' . $jobB . '/execute', null],
            ['POST', '/cms-api/v1/admin/scheduled-jobs/' . $jobB . '/cancel', null],
            ['DELETE', '/cms-api/v1/admin/scheduled-jobs/' . $jobB, null],
            ['POST', '/cms-api/v1/admin/scheduled-jobs/' . $jobB . '/resolve-delivery', ['outcome' => 'sent', 'note' => 'qa']],
        ] as [$method, $uri, $body]) {
            $this->assertEnvelope404($this->jsonRequest($method, $uri, $body, $staff));
        }

        $after = $em->getConnection()->fetchAssociative('SELECT id, id_users, id_subject_users, id_job_status, config, description FROM scheduled_jobs WHERE id = :id', ['id' => $jobB]);
        self::assertSame($snapshot, $after, 'The foreign job is unchanged.');
    }

    public function testACoordinatorMailFollowsItsSubject(): void
    {
        $em = $this->entityManager();
        $groupA = (new GroupFactory($em))->createGroup('qa_job_scope_a');
        $groupB = (new GroupFactory($em))->createGroup('qa_job_scope_b');
        $users = $this->users();
        $personB = $users->createUser('qa.job.scope.b@tpfwb.test', 'QA Scope B', [$groupB]);
        $coordinator = $users->createUser('qa.job.scope.coord@tpfwb.test', 'QA Scope Coord', [$groupA]);
        $job = (new ScheduledJobFactory($em))->createDueQueuedEmailJob($coordinator, 'qa_job_scope_coord');
        $job->setSubjectUser($personB);
        $em->flush();

        $role = (new RoleFactory($em))->createRole('qa_role_job_scope_a');
        (new RoleFactory($em))->grantPermission($role, 'admin.scheduled_job.read');
        (new RoleDataAccessFactory(
            $em,
            $this->service(LookupService::class),
            $this->service(DataAccessSecurityService::class),
        ))->grantGroupAccess($role, (int) $groupA->getId(), DataAccessSecurityService::PERMISSION_READ);
        $staff = $users->createUser('qa.job.scope.staff@tpfwb.test', 'QA Scope Staff', [], [$role]);

        $token = $this->loginAs((string) $staff->getEmail());
        $list = $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::LIST, null, $token));
        self::assertNotContains((int) $job->getId(), $this->jobIds($list));
    }

    /**
     * @return array{0: string, 1: int, 2: int, 3: int}
     */
    private function seedScope(bool $allRights = false): array
    {
        $em = $this->entityManager();
        $groupA = (new GroupFactory($em))->createGroup('qa_job_scope_a');
        $groupB = (new GroupFactory($em))->createGroup('qa_job_scope_b');
        $users = $this->users();
        $personA = $users->createUser('qa.job.scope.a@tpfwb.test', 'QA Scope A', [$groupA]);
        $personB = $users->createUser('qa.job.scope.personb@tpfwb.test', 'QA Scope Person B', [$groupB]);
        $jobs = new ScheduledJobFactory($em);
        $jobA = (int) $jobs->createDueQueuedEmailJob($personA, 'qa_job_scope_a')->getId();
        $jobB = (int) $jobs->createDueQueuedEmailJob($personB, 'qa_job_scope_b')->getId();
        $external = $jobs->create(
            LookupService::JOB_TYPES_EMAIL,
            LookupService::SCHEDULED_JOBS_STATUS_QUEUED,
            null,
            new \DateTime('now', new \DateTimeZone('UTC')),
            'qa_job_scope_external',
            ['email' => [
                'recipient_emails' => 'qa.external@tpfwb.test',
                'subject' => 'QA external',
                'body' => 'QA external body',
                'from_email' => 'qa-noreply@tpfwb.test',
                'from_name' => 'QA',
                'is_html' => false,
            ]],
        );

        $role = (new RoleFactory($em))->createRole($allRights ? 'qa_role_job_scope_all' : 'qa_role_job_scope_read');
        $permissions = $allRights
            ? ['admin.scheduled_job.read', 'admin.scheduled_job.execute', 'admin.scheduled_job.cancel', 'admin.scheduled_job.delete', 'admin.scheduled_job.manage']
            : ['admin.scheduled_job.read'];
        foreach ($permissions as $permission) {
            (new RoleFactory($em))->grantPermission($role, $permission);
        }
        (new RoleDataAccessFactory(
            $em,
            $this->service(LookupService::class),
            $this->service(DataAccessSecurityService::class),
        ))->grantGroupAccess($role, (int) $groupA->getId(), DataAccessSecurityService::PERMISSION_READ);
        $staff = $users->createUser(
            $allRights ? 'qa.job.scope.staff.all@tpfwb.test' : 'qa.job.scope.staff.read@tpfwb.test',
            'QA Scope Staff',
            [],
            [$role],
        );

        return [(string) $staff->getEmail(), $jobA, $jobB, (int) $external->getId()];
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

    /**
     * @param array<string, mixed> $list
     * @return list<int>
     */
    private function jobIds(array $list): array
    {
        $rows = $list['scheduledJobs'] ?? [];
        self::assertIsArray($rows);
        $ids = [];
        foreach ($rows as $row) {
            self::assertIsArray($row);
            $id = $row['id'] ?? null;
            self::assertIsInt($id);
            $ids[] = $id;
        }
        sort($ids);

        return $ids;
    }

    private function entityManager(): EntityManagerInterface
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return $em;
    }
}
