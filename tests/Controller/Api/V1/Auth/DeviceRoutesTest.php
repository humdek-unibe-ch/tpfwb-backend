<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Auth;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\User;
use App\Security\JWTService;
use App\Service\Core\LookupService;
use App\Tests\Support\Factories\UserFactory;
use App\Tests\Support\QaWebTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Psr\Clock\ClockInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * Device register, token move, remove own, logout removes the device (P6-A1).
 */
#[Group('security')]
final class DeviceRoutesTest extends QaWebTestCase
{
    private const REGISTER = '/cms-api/v1/auth/devices';
    private const REMOVE = '/cms-api/v1/auth/devices/remove';
    private const LOGOUT = '/cms-api/v1/auth/logout';
    private const TOKEN = 'qa-device-token-one';

    /**
     * The access token a logout put on the blacklist. The blacklist lives in Redis, which the database rollback does
     * not reach, and a login of the same persona in the same second gets the identical token (F788): left there, the
     * next test class would be a guest.
     */
    private ?string $tokenToUnblacklist = null;

    protected function tearDown(): void
    {
        if ($this->tokenToUnblacklist !== null) {
            $cache = self::getContainer()->get('cache.app');
            self::assertInstanceOf(CacheInterface::class, $cache);
            $cache->delete(JWTService::BLACKLIST_PREFIX . md5($this->tokenToUnblacklist));
            $this->tokenToUnblacklist = null;
        }

        parent::tearDown();
    }

    public function testRegister(): void
    {
        $user = $this->qaUser(QaBaselineFixture::QA_USER_EMAIL);
        $token = $this->loginAsQaUser();

        $data = $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::REGISTER, [
            'token' => self::TOKEN,
            'platform' => 'android',
            'app_id' => 'qa.app.a',
            'device_name' => 'QA phone',
        ], $token));

        self::assertTrue($data['registered'] ?? false);
        self::assertSame(1, $this->deviceCount());
        self::assertSame($user->getId(), $this->deviceUserId(self::TOKEN));
    }

    public function testTokenMovesToTheCaller(): void
    {
        $first = $this->qaUser(QaBaselineFixture::QA_USER_EMAIL);
        $second = $this->otherUser();
        $firstToken = $this->loginAsQaUser();
        $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::REGISTER, [
            'token' => self::TOKEN,
            'platform' => 'ios',
            'app_id' => 'qa.app.b',
        ], $firstToken));
        self::assertSame($first->getId(), $this->deviceUserId(self::TOKEN));

        $secondToken = $this->loginAs($second->getEmail() ?? '');
        $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::REGISTER, [
            'token' => self::TOKEN,
            'platform' => 'ios',
            'app_id' => 'qa.app.b',
        ], $secondToken));

        self::assertSame(1, $this->deviceCount());
        self::assertSame($second->getId(), $this->deviceUserId(self::TOKEN));
    }

    public function testRemoveOnlyOwn(): void
    {
        $owner = $this->qaUser(QaBaselineFixture::QA_USER_EMAIL);
        $other = $this->otherUser();
        $ownerToken = $this->loginAsQaUser();
        $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::REGISTER, [
            'token' => self::TOKEN,
            'platform' => 'android',
            'app_id' => 'qa.app.a',
        ], $ownerToken));

        $otherToken = $this->loginAs($other->getEmail() ?? '');
        $refused = $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::REMOVE, [
            'token' => self::TOKEN,
        ], $otherToken));
        self::assertFalse($refused['removed'] ?? true);
        self::assertSame(1, $this->deviceCount());
        self::assertSame($owner->getId(), $this->deviceUserId(self::TOKEN));

        $removed = $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::REMOVE, [
            'token' => self::TOKEN,
        ], $ownerToken));
        self::assertTrue($removed['removed'] ?? false);
        self::assertSame(0, $this->deviceCount());
    }

    public function testLogoutRemovesTheDevice(): void
    {
        $user = $this->qaUser(QaBaselineFixture::QA_USER_EMAIL);
        $token = $this->loginAsQaUser();
        $this->tokenToUnblacklist = $token;
        $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::REGISTER, [
            'token' => self::TOKEN,
            'platform' => 'android',
            'app_id' => 'qa.app.a',
        ], $token));
        self::assertSame($user->getId(), $this->deviceUserId(self::TOKEN));

        $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::LOGOUT, [
            'device_token' => self::TOKEN,
        ], $token));
        self::assertSame(0, $this->deviceCount());
    }

    private function otherUser(): User
    {
        return $this->users()->createUser('qa_device_other@tpfwb.test', 'QA Device Other');
    }

    private function users(): UserFactory
    {
        return new UserFactory(
            $this->service(EntityManagerInterface::class),
            $this->service(UserPasswordHasherInterface::class),
            $this->service(LookupService::class),
            $this->service(ClockInterface::class),
        );
    }

    private function qaUser(string $email): User
    {
        $user = $this->service(EntityManagerInterface::class)->getRepository(User::class)->findOneBy(['email' => $email]);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }

    private function deviceCount(): int
    {
        return $this->intOf($this->connection()->fetchOne('SELECT COUNT(*) FROM devices'));
    }

    private function deviceUserId(string $token): int
    {
        $id = $this->connection()->fetchOne('SELECT id_users FROM devices WHERE token = ?', [$token]);
        self::assertNotFalse($id);

        return $this->intOf($id);
    }

    private function intOf(mixed $value): int
    {
        self::assertTrue(is_int($value) || (is_string($value) && ctype_digit($value)), 'Expected an integer.');

        return (int) $value;
    }

    private function connection(): Connection
    {
        return $this->service(EntityManagerInterface::class)->getConnection();
    }
}
