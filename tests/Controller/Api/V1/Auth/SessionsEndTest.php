<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Auth;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\User;
use App\Service\Core\LookupService;
use App\Tests\Support\Factories\UserFactory;
use App\Tests\Support\QaWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Psr\Clock\ClockInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * A password reset, a password change and a block end every refresh session.
 */
#[Group('security')]
final class SessionsEndTest extends QaWebTestCase
{
    public function testAResetEndsEverySession(): void
    {
        $this->client->disableReboot();
        $user = $this->users()->createUser('qa_sessions_reset@tpfwb.test');
        $factory = self::getContainer()->get('limiter.auth_forgot_password');
        self::assertInstanceOf(RateLimiterFactoryInterface::class, $factory);
        $factory->create('forgot:' . ($user->getEmail() ?? ''))->reset();

        [$first, $second] = $this->twoRefreshTokens($user->getEmail() ?? '');

        $this->assertEnvelopeSuccess(
            $this->jsonRequest('POST', '/cms-api/v1/auth/forgot-password', [
                'email' => $user->getEmail(),
            ], null)
        );
        $token = $this->mailedResetToken();
        $this->assertEnvelopeSuccess(
            $this->jsonRequest('POST', '/cms-api/v1/auth/reset-password', [
                'token' => $token,
                'password' => 'QaResetPassw0rd!2026',
            ], null)
        );

        $this->assertEnvelope401($this->jsonRequest('POST', '/cms-api/v1/auth/refresh-token', [
            'refresh_token' => $first,
        ], null));
        $this->assertEnvelope401($this->jsonRequest('POST', '/cms-api/v1/auth/refresh-token', [
            'refresh_token' => $second,
        ], null));
        self::assertSame(0, $this->refreshCount((int) $user->getId()));
    }

    public function testAPasswordChangeEndsEverySession(): void
    {
        $user = $this->users()->createUser('qa_sessions_change@tpfwb.test');
        [$first, $second] = $this->twoRefreshTokens($user->getEmail() ?? '');
        $access = $this->login($user->getEmail() ?? '')['access_token'] ?? null;
        self::assertIsString($access);

        $this->assertEnvelopeSuccess($this->jsonRequest('PUT', '/cms-api/v1/auth/user/password', [
            'current_password' => QaBaselineFixture::QA_PASSWORD,
            'new_password' => 'BrandNewQaPassw0rd!2026',
        ], $access));

        $this->assertEnvelope401($this->jsonRequest('POST', '/cms-api/v1/auth/refresh-token', [
            'refresh_token' => $first,
        ], null));
        $this->assertEnvelope401($this->jsonRequest('POST', '/cms-api/v1/auth/refresh-token', [
            'refresh_token' => $second,
        ], null));
    }

    public function testABlockEndsEverySession(): void
    {
        $user = $this->users()->createUser('qa_sessions_block@tpfwb.test');
        [$first, $second] = $this->twoRefreshTokens($user->getEmail() ?? '');

        $this->assertEnvelopeSuccess($this->jsonRequest(
            'PATCH',
            '/cms-api/v1/admin/users/' . $user->getId() . '/block',
            ['blocked' => true],
            $this->loginAsQaAdmin(),
        ));

        $this->assertEnvelope401($this->jsonRequest('POST', '/cms-api/v1/auth/refresh-token', [
            'refresh_token' => $first,
        ], null));
        $this->assertEnvelope401($this->jsonRequest('POST', '/cms-api/v1/auth/refresh-token', [
            'refresh_token' => $second,
        ], null));
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function twoRefreshTokens(string $email): array
    {
        $one = $this->login($email)['refresh_token'] ?? null;
        $two = $this->login($email)['refresh_token'] ?? null;
        self::assertIsString($one);
        self::assertIsString($two);

        return [$one, $two];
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

    private function mailedResetToken(): string
    {
        $messages = self::getMailerMessages();
        self::assertNotEmpty($messages, 'Forgot-password must send a recovery email.');
        foreach (array_reverse($messages) as $message) {
            if (!$message instanceof Email) {
                continue;
            }
            $body = (string) ($message->getHtmlBody() ?: $message->getTextBody() ?: '');
            if (preg_match('#/reset/([a-f0-9]{64})#', $body, $match) === 1) {
                return $match[1];
            }
        }

        self::fail('The mailed reset token was not found.');
    }

    private function refreshCount(int $userId): int
    {
        $count = $this->em()->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM refresh_tokens WHERE id_users = :uid',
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
