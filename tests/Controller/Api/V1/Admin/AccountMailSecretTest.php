<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Admin;

use App\Entity\ScheduledJob;
use App\Service\CMS\Admin\AdminScheduledJobFormatter;
use App\Service\Core\JobSchedulerService;
use App\Service\Core\LookupService;
use App\Service\Core\ScheduledJobExecutor;
use App\Service\Security\DataAccessSecurityService;
use App\Tests\Support\Factories\GroupFactory;
use App\Tests\Support\Factories\RoleDataAccessFactory;
use App\Tests\Support\Factories\RoleFactory;
use App\Tests\Support\Factories\UserFactory;
use App\Tests\Support\QaWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group as TestGroup;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Account mails keep no secret in the job list, the detail, the transactions or the stored job (F746).
 */
#[TestGroup('security')]
final class AccountMailSecretTest extends QaWebTestCase
{
    public function testAResetLinkIsNowhere(): void
    {
        $em = $this->entityManager();
        $group = (new GroupFactory($em))->createGroup('qa_account_mail_group');
        $users = new UserFactory(
            $em,
            $this->service(UserPasswordHasherInterface::class),
            $this->service(LookupService::class),
            $this->service(\Psr\Clock\ClockInterface::class),
        );
        $person = $users->createUser('qa.account.mail.reset@tpfwb.test', 'QA Account Mail', [$group]);
        $role = (new RoleFactory($em))->createRole('qa_role_account_mail_reader');
        (new RoleFactory($em))->grantPermission($role, 'admin.scheduled_job.read');
        (new RoleDataAccessFactory(
            $em,
            $this->service(LookupService::class),
            $this->service(DataAccessSecurityService::class),
        ))->grantGroupAccess($role, (int) $group->getId(), DataAccessSecurityService::PERMISSION_READ);
        $reader = $users->createUser('qa.account.mail.reader@tpfwb.test', 'QA Account Mail Reader', [], [$role]);

        $this->assertEnvelopeSuccess($this->jsonRequest('POST', '/cms-api/v1/auth/forgot-password', [
            'email' => (string) $person->getEmail(),
        ]));

        $job = $em->getRepository(ScheduledJob::class)->findOneBy(['user' => $person], ['id' => 'DESC']);
        self::assertInstanceOf(ScheduledJob::class, $job);
        $jobId = (int) $job->getId();
        $this->service(ScheduledJobExecutor::class)->executeJob($jobId, LookupService::TRANSACTION_BY_BY_CRON_JOB);
        $em->clear();

        $token = $this->loginAs((string) $reader->getEmail());
        $list = $this->assertEnvelopeSuccess($this->jsonRequest(
            'GET',
            '/cms-api/v1/admin/scheduled-jobs?page=1&pageSize=50',
            null,
            $token,
        ));
        $detail = $this->assertEnvelopeSuccess($this->jsonRequest(
            'GET',
            '/cms-api/v1/admin/scheduled-jobs/' . $jobId,
            null,
            $token,
        ));
        $transactions = $this->assertEnvelopeSuccess($this->jsonRequest(
            'GET',
            '/cms-api/v1/admin/scheduled-jobs/' . $jobId . '/transactions',
            null,
            $token,
        ));

        $answers = (string) json_encode([$list, $detail, $transactions]);
        self::assertStringNotContainsString('/reset/', $answers);

        $db = $em->getConnection();
        $config = $db->fetchOne('SELECT config FROM scheduled_jobs WHERE id = :id', ['id' => $jobId]);
        self::assertIsString($config);
        self::assertStringNotContainsString('/reset/', $config);
        $logs = $db->fetchFirstColumn(
            'SELECT transaction_log FROM transactions WHERE table_name = :table AND id_table_name = :id',
            ['table' => 'scheduled_jobs', 'id' => $jobId],
        );
        foreach ($logs as $log) {
            self::assertIsString($log);
            self::assertStringNotContainsString('/reset/', $log);
        }
    }

    public function testAQueuedAccountMailShowsNoBody(): void
    {
        $em = $this->entityManager();
        $group = (new GroupFactory($em))->createGroup('qa_account_mail_queued');
        $users = new UserFactory(
            $em,
            $this->service(UserPasswordHasherInterface::class),
            $this->service(LookupService::class),
            $this->service(\Psr\Clock\ClockInterface::class),
        );
        $person = $users->createUser('qa.account.mail.queued@tpfwb.test', 'QA Queued Mail', [$group]);
        $role = (new RoleFactory($em))->createRole('qa_role_account_mail_queued');
        (new RoleFactory($em))->grantPermission($role, 'admin.scheduled_job.read');
        (new RoleDataAccessFactory(
            $em,
            $this->service(LookupService::class),
            $this->service(DataAccessSecurityService::class),
        ))->grantGroupAccess($role, (int) $group->getId(), DataAccessSecurityService::PERMISSION_READ);
        $reader = $users->createUser('qa.account.mail.queued.reader@tpfwb.test', 'QA Queued Reader', [], [$role]);

        $job = $this->service(JobSchedulerService::class)->scheduleUserValidationEmail(
            (int) $person->getId(),
            'qa-validation-token',
        );
        self::assertInstanceOf(ScheduledJob::class, $job);
        $jobId = (int) $job->getId();
        $stored = $job->getConfig();
        self::assertIsArray($stored);
        $storedEmail = $stored['email'] ?? null;
        self::assertIsArray($storedEmail);
        $subject = $storedEmail['subject'] ?? null;
        self::assertIsString($subject);
        self::assertNotSame('', $subject);

        $token = $this->loginAs((string) $reader->getEmail());
        $detail = $this->assertEnvelopeSuccess($this->jsonRequest(
            'GET',
            '/cms-api/v1/admin/scheduled-jobs/' . $jobId,
            null,
            $token,
        ));
        $config = $detail['config'] ?? null;
        self::assertIsArray($config);
        $email = $config['email'] ?? null;
        self::assertIsArray($email);
        self::assertSame(AdminScheduledJobFormatter::ACCOUNT_MAIL_TEXT, $email['body'] ?? null);
        self::assertSame($subject, $email['subject'] ?? null);
    }

    private function entityManager(): EntityManagerInterface
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return $em;
    }
}
