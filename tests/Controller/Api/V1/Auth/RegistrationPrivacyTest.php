<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Auth;

use App\Service\ACL\ACLService;
use App\Service\Cache\Core\CacheService;
use App\Service\Core\LookupService;
use App\Tests\Support\Factories\GroupFactory;
use App\Tests\Support\Factories\PageSectionFactory;
use App\Tests\Support\Factories\UserFactory;
use App\Tests\Support\QaWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Psr\Clock\ClockInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Registration answers the same for a known and a new address, and is limited.
 */
#[Group('security')]
final class RegistrationPrivacyTest extends QaWebTestCase
{
    public function testAKnownAddressGetsTheSameAnswer(): void
    {
        $this->client->disableReboot();
        $known = $this->users()->createUser('qa_reg_known@tpfwb.test');
        $this->resetRegisterLimit('qa_reg_known@tpfwb.test');
        $this->resetRegisterLimit('qa_reg_new@tpfwb.test');

        $pageId = $this->registerPageId();
        $knownCode = $this->freshCode();
        $newCode = $this->freshCode();

        $knownEnvelope = $this->jsonRequest('POST', '/cms-api/v1/auth/register', [
            'page_id' => $pageId,
            'email' => 'qa_reg_known@tpfwb.test',
            'code' => $knownCode,
        ], null);
        $newEnvelope = $this->jsonRequest('POST', '/cms-api/v1/auth/register', [
            'page_id' => $pageId,
            'email' => 'qa_reg_new@tpfwb.test',
            'code' => $newCode,
        ], null);

        $this->assertEnvelopeSuccess($knownEnvelope, 201);
        $this->assertEnvelopeSuccess($newEnvelope, 201);
        self::assertSame($knownEnvelope['status'] ?? null, $newEnvelope['status'] ?? null);
        self::assertSame($knownEnvelope['data'] ?? null, $newEnvelope['data'] ?? null);

        $jobs = $this->em()->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM scheduled_jobs WHERE id_users = :uid',
            ['uid' => $known->getId()],
        );
        self::assertSame(1, is_numeric($jobs) ? (int) $jobs : 0);

        $consumed = $this->em()->getConnection()->fetchOne(
            'SELECT consumed FROM validation_codes WHERE code = :code',
            ['code' => $knownCode],
        );
        self::assertNull($consumed);
    }

    public function testRegistrationIsLimited(): void
    {
        $email = 'qa_reg_limited@tpfwb.test';
        $this->resetRegisterLimit($email);
        $pageId = $this->openRegisterPageId();

        for ($i = 1; $i <= 5; $i++) {
            $this->assertEnvelopeSuccess($this->jsonRequest('POST', '/cms-api/v1/auth/register', [
                'page_id' => $pageId,
                'email' => $email,
            ], null), 201);
        }

        $sixth = $this->jsonRequest('POST', '/cms-api/v1/auth/register', [
            'page_id' => $pageId,
            'email' => $email,
        ], null);
        $this->assertEnvelopeError($sixth, 429);
        self::assertSame('too_many_registrations', $sixth['error'] ?? null);
    }

    private function resetRegisterLimit(string $email): void
    {
        $factory = self::getContainer()->get('limiter.auth_register');
        self::assertInstanceOf(RateLimiterFactoryInterface::class, $factory);
        $factory->create('register:' . mb_strtolower($email))->reset();
    }

    private function registerPageId(): int
    {
        $raw = $this->em()->getConnection()->fetchOne("SELECT id FROM pages WHERE keyword = 'register' LIMIT 1");
        self::assertTrue(is_numeric($raw), 'The seeded register page must exist.');

        return (int) $raw;
    }

    private function openRegisterPageId(): int
    {
        $pages = new PageSectionFactory(
            $this->em(),
            $this->service(ACLService::class),
            $this->service(LookupService::class),
            $this->service(CacheService::class),
        );
        $group = (new GroupFactory($this->em()))->createGroup('qa_reg_limit_group');
        $page = $pages->createPage('qa_reg_limit', true);
        $section = $pages->createSection('qa_reg_limit_form', 'register');
        $pages->linkSectionToPage($page, $section, 10);
        $pages->setSectionField($section, 'open_registration', '1');
        $pages->setSectionField($section, 'group', (string) $group->getId());

        return (int) $page->getId();
    }

    private function freshCode(): string
    {
        $group = (new GroupFactory($this->em()))->createGroup('qa_reg_privacy_group');
        $generated = $this->assertEnvelopeSuccess($this->jsonRequest('POST', '/cms-api/v1/admin/registration-codes/generate', [
            'count' => 1,
            'group_ids' => [(int) $group->getId()],
        ], $this->loginAsQaAdmin()), 201);
        $codes = $generated['codes'] ?? null;
        self::assertIsArray($codes);
        $first = $codes[0] ?? null;
        self::assertIsArray($first);
        $code = $first['code'] ?? null;
        self::assertIsString($code);

        return $code;
    }

    private function users(): UserFactory
    {
        return new UserFactory(
            $this->em(),
            $this->service(UserPasswordHasherInterface::class),
            $this->service(LookupService::class),
            $this->service(ClockInterface::class),
        );
    }

    private function em(): EntityManagerInterface
    {
        return $this->service(EntityManagerInterface::class);
    }
}
