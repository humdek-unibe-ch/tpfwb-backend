<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Auth;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\Group;
use App\Entity\User;
use App\Entity\UsersGroup;
use App\Service\Core\LookupService;
use App\Tests\Support\Factories\UserFactory;
use App\Tests\Support\QaWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group as TestGroup;
use Psr\Clock\ClockInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * A blocked account cannot sign in, refresh, or use a token issued before the block.
 */
#[TestGroup('security')]
final class BlockedAccountTest extends QaWebTestCase
{
    public function testABlockedUserCannotSignInOrRefresh(): void
    {
        $user = $this->users()->createUser('qa_blocked_signin@tpfwb.test');
        $first = $this->login($user->getEmail() ?? '');
        $refreshToken = $first['refresh_token'] ?? null;
        $accessToken = $first['access_token'] ?? null;
        self::assertIsString($refreshToken);
        self::assertIsString($accessToken);

        $this->block((int) $user->getId());

        $login = $this->jsonRequest('POST', '/cms-api/v1/auth/login', [
            'email' => $user->getEmail(),
            'password' => QaBaselineFixture::QA_PASSWORD,
        ], null);
        $this->assertEnvelope403($login);
        self::assertSame('account_blocked', $login['error'] ?? null);

        $refresh = $this->jsonRequest('POST', '/cms-api/v1/auth/refresh-token', [
            'refresh_token' => $refreshToken,
        ], null);
        $this->assertEnvelope401($refresh);

        $userData = $this->jsonRequest('GET', '/cms-api/v1/auth/user-data', null, $accessToken);
        self::assertFalse($userData['logged_in'] ?? true);
    }

    public function testABlockedUserGetsNoTwoFactorCode(): void
    {
        $user = $this->users()->createUser('qa_blocked_2fa@tpfwb.test');
        $this->optIntoTwoFactor($user);
        $this->block((int) $user->getId());

        $before = $this->jobCount((int) $user->getId());
        $login = $this->jsonRequest('POST', '/cms-api/v1/auth/login', [
            'email' => $user->getEmail(),
            'password' => QaBaselineFixture::QA_PASSWORD,
        ], null);
        $this->assertEnvelope403($login);
        self::assertSame('account_blocked', $login['error'] ?? null);
        self::assertSame($before, $this->jobCount((int) $user->getId()));
    }

    public function testAWrongPasswordSaysNothingAboutTheBlock(): void
    {
        $user = $this->users()->createUser('qa_blocked_wrongpw@tpfwb.test', blocked: true);

        $login = $this->jsonRequest('POST', '/cms-api/v1/auth/login', [
            'email' => $user->getEmail(),
            'password' => 'definitely-not-the-password',
        ], null);
        $this->assertEnvelope401($login);
        self::assertSame('invalid_credentials', $login['error'] ?? null);
    }

    public function testAValidationLinkDoesNotLiftABlock(): void
    {
        $token = 'abcdef0123456789abcdef0123456789';
        $user = $this->users()->createUser(
            'qa_blocked_validate@tpfwb.test',
            blocked: true,
            statusCode: LookupService::USER_STATUS_INVITED,
        );
        $user->setToken(hash('sha256', $token));
        $this->em()->flush();

        $complete = $this->jsonRequest('POST', '/cms-api/v1/validate/' . $token . '/complete', [
            'password' => 'QaValidatedPassw0rd!2026',
            'name' => 'QA Blocked Invite',
        ], null);
        $this->assertEnvelope403($complete);
        self::assertSame('account_blocked', $complete['error'] ?? null);

        $this->em()->clear();
        $reloaded = $this->em()->getRepository(User::class)->find($user->getId());
        self::assertInstanceOf(User::class, $reloaded);
        self::assertTrue($reloaded->isBlocked());
    }

    /**
     * @return array<string, mixed>
     */
    private function login(string $email): array
    {
        return $this->assertEnvelopeSuccess($this->jsonRequest('POST', '/cms-api/v1/auth/login', [
            'email' => $email,
            'password' => QaBaselineFixture::QA_PASSWORD,
        ], null));
    }

    private function block(int $userId): void
    {
        $this->assertEnvelopeSuccess($this->jsonRequest(
            'PATCH',
            '/cms-api/v1/admin/users/' . $userId . '/block',
            ['blocked' => true],
            $this->loginAsQaAdmin(),
        ));
    }

    private function optIntoTwoFactor(User $user): void
    {
        $em = $this->em();
        $group = new Group();
        $group->setName('qa_blocked_2fa_group');
        $group->setDescription('QA two-factor group');
        $group->setRequires2fa(true);
        $em->persist($group);
        $membership = new UsersGroup();
        $membership->setUser($user);
        $membership->setGroup($group);
        $em->persist($membership);
        $em->flush();
    }

    private function jobCount(int $userId): int
    {
        $count = $this->em()->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM scheduled_jobs WHERE id_users = :uid',
            ['uid' => $userId],
        );

        return is_numeric($count) ? (int) $count : 0;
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
