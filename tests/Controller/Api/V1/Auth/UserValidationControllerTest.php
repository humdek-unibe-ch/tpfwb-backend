<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Auth;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\Lookup;
use App\Entity\User;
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
use Symfony\Component\Mime\Email;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Coverage for the public account-validation flow
 * ({@see \App\Controller\Api\V1\Auth\UserValidationController}):
 *   - GET  /validate/{token}
 *   - POST /validate/{token}/complete
 */
#[Group('security')]
final class UserValidationControllerTest extends QaWebTestCase
{
    private const TOKEN = 'abcdef0123456789abcdef0123456789';
    private const WRONG_TOKEN = '0123456789abcdef0123456789abcdef';

    public function testTheMailedTokenValidates(): void
    {
        $this->client->disableReboot();
        $token = $this->registerAndReadMailedToken('qa_public_id_validate@tpfwb.test');
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $token);

        $this->assertEnvelopeSuccess(
            $this->jsonRequest('GET', '/cms-api/v1/validate/' . $token, null, null)
        );

        $this->em()->clear();
        $user = $this->em()->getRepository(User::class)->findOneBy(['email' => 'qa_public_id_validate@tpfwb.test']);
        self::assertInstanceOf(User::class, $user);
        self::assertNull($user->getActivatedAt());
    }

    public function testAnUnknownTokenIs404(): void
    {
        $envelope = $this->jsonRequest('GET', '/cms-api/v1/validate/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', null, null);
        $this->assertEnvelope404($envelope);
        self::assertSame('validation_token_invalid', $envelope['error'] ?? null);
    }

    public function testValidateTokenAcceptsTheCorrectToken(): void
    {
        $this->seedTokenOnGuest();

        $data = $this->assertEnvelopeSuccess(
            $this->jsonRequest('GET', $this->validateUri(self::TOKEN), null, null)
        );

        self::assertSame(QaBaselineFixture::QA_GUEST_EMAIL, $data['email']);
        self::assertTrue($data['token_valid']);
        self::assertArrayNotHasKey('user_id', $data);
    }

    public function testValidateTokenRejectsAWrongToken(): void
    {
        $this->seedTokenOnGuest();

        $envelope = $this->jsonRequest('GET', $this->validateUri(self::WRONG_TOKEN), null, null);
        $this->assertEnvelope404($envelope);
        self::assertSame('validation_token_invalid', $envelope['error'] ?? null);
    }

    public function testCompleteValidationActivatesTheAccount(): void
    {
        $userId = $this->seedTokenOnGuest();
        $newPassword = 'QaValidatedPassw0rd!2026';
        $newName = 'QA Validated Guest';

        $data = $this->assertEnvelopeSuccess(
            $this->jsonRequest('POST', $this->validateUri(self::TOKEN) . '/complete', [
                'password' => $newPassword,
                'name' => $newName,
            ], null)
        );

        self::assertArrayNotHasKey('user_id', $data);
        self::assertSame($newName, $data['name']);

        $this->em()->clear();
        $user = $this->em()->getRepository(User::class)->find($userId);
        self::assertInstanceOf(User::class, $user);
        self::assertNull($user->getToken(), 'Validation must consume (null) the token.');
        self::assertFalse($user->isBlocked(), 'Validation does not lift a block; this account was not blocked.');
        self::assertSame($newName, $user->getName());
        self::assertNotNull($user->getActivatedAt());
        self::assertTrue(
            $this->hasher()->isPasswordValid($user, $newPassword),
            'The new password must verify after validation.'
        );
    }

    public function testCompleteValidationRejectsWrongToken(): void
    {
        $this->seedTokenOnGuest();

        $envelope = $this->jsonRequest('POST', $this->validateUri(self::WRONG_TOKEN) . '/complete', [
            'password' => 'QaValidatedPassw0rd!2026',
            'name' => 'QA Validated Guest',
        ], null);
        $this->assertEnvelope404($envelope);
        self::assertSame('validation_token_invalid', $envelope['error'] ?? null);
    }

    public function testCompleteValidationRejectsMissingPassword(): void
    {
        $this->seedTokenOnGuest();

        $this->assertEnvelope400(
            $this->jsonRequest('POST', $this->validateUri(self::TOKEN) . '/complete', [
                'name' => 'QA Validated Guest',
            ], null)
        );
    }

    public function testInputsCannotNameAnOwner(): void
    {
        $token = 'bbbbbb0123456789abcdef0123456789';
        $user = (new UserFactory(
            $this->em(),
            $this->hasher(),
            $this->service(LookupService::class),
            $this->service(ClockInterface::class),
        ))->createUser(
            'qa_validate_owner@tpfwb.test',
            statusCode: LookupService::USER_STATUS_INVITED,
        );
        $user->setToken(hash('sha256', $token));
        $this->em()->flush();

        $sectionId = $this->validateSectionWithAge();
        $envelope = $this->jsonRequest('POST', $this->validateUri($token) . '/complete', [
            'password' => 'QaValidatedPassw0rd!2026',
            'name' => 'QA Validate Owner',
            'section_id' => $sectionId,
            'form_inputs' => ['id_users' => 1],
        ], null);
        $this->assertEnvelope400($envelope);

        $rows = $this->em()->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM data_rows r JOIN data_tables t ON t.id = r.id_data_tables WHERE t.name = :name AND r.id_users = :uid',
            ['name' => 'user_validation_inputs', 'uid' => 1],
        );
        self::assertSame(0, is_numeric($rows) ? (int) $rows : 0);

        $this->assertEnvelopeSuccess(
            $this->jsonRequest('GET', $this->validateUri($token), null, null)
        );
    }

    public function testOpeningTheLinkWritesNothing(): void
    {
        $token = 'cccccc0123456789abcdef0123456789';
        $user = (new UserFactory(
            $this->em(),
            $this->hasher(),
            $this->service(LookupService::class),
            $this->service(ClockInterface::class),
        ))->createUser(
            'qa_validate_open@tpfwb.test',
            statusCode: LookupService::USER_STATUS_INVITED,
        );
        $user->setToken(hash('sha256', $token));
        $this->em()->flush();

        $this->assertEnvelopeSuccess(
            $this->jsonRequest('GET', $this->validateUri($token), null, null)
        );

        $this->em()->clear();
        $reloaded = $this->em()->getRepository(User::class)->find($user->getId());
        self::assertInstanceOf(User::class, $reloaded);
        self::assertNull($reloaded->getActivatedAt());
    }

    private function validateSectionWithAge(): int
    {
        $pages = new PageSectionFactory(
            $this->em(),
            $this->service(ACLService::class),
            $this->service(LookupService::class),
            $this->service(CacheService::class),
        );
        $page = $pages->createPage('qa_validate_inputs', true);
        $section = $pages->createSection('qa_validate_form', 'validate');
        $pages->linkSectionToPage($page, $section, 10);
        $age = $pages->createSection('qa_validate_age', 'text-input');
        $pages->linkSectionToParent($section, $age, 10);
        $pages->setSectionField($age, 'name', 'age');

        return (int) $section->getId();
    }

    private function validateUri(string $token): string
    {
        return '/cms-api/v1/validate/' . $token;
    }

    private function seedTokenOnGuest(): int
    {
        $em = $this->em();
        $guest = $em->getRepository(User::class)->findOneBy(['email' => QaBaselineFixture::QA_GUEST_EMAIL]);
        self::assertInstanceOf(User::class, $guest);
        $guest->setToken(hash('sha256', self::TOKEN));
        $invited = $em->getRepository(Lookup::class)->findOneBy([
            'typeCode' => LookupService::USER_STATUS,
            'lookupCode' => LookupService::USER_STATUS_INVITED,
        ]);
        self::assertInstanceOf(Lookup::class, $invited, 'The invited user-status lookup must be seeded.');
        $guest->setStatus($invited);
        $em->flush();

        return (int) $guest->getId();
    }

    private function registerAndReadMailedToken(string $email): string
    {
        $admin = $this->loginAsQaAdmin();
        $group = (new GroupFactory($this->em()))->createGroup('qa_public_id_validate_group');
        $generated = $this->assertEnvelopeSuccess($this->jsonRequest('POST', '/cms-api/v1/admin/registration-codes/generate', [
            'count' => 1,
            'group_ids' => [(int) $group->getId()],
        ], $admin), 201);
        $codes = $generated['codes'] ?? null;
        self::assertIsArray($codes);
        $first = $codes[0] ?? null;
        self::assertIsArray($first);
        $code = $first['code'] ?? null;
        self::assertIsString($code);

        $registerPageId = $this->em()->getConnection()->fetchOne("SELECT id FROM pages WHERE keyword = 'register' LIMIT 1");
        self::assertTrue(is_numeric($registerPageId), 'The seeded register page must exist.');

        $this->assertEnvelopeSuccess($this->jsonRequest('POST', '/cms-api/v1/auth/register', [
            'page_id' => (int) $registerPageId,
            'email' => $email,
            'code' => $code,
        ]), 201);

        $link = $this->mailedValidationLink($email);
        self::assertMatchesRegularExpression('#/validate/[a-f0-9]{32}$#', $link);
        $token = substr($link, (int) strrpos($link, '/') + 1);
        self::assertSame(32, strlen($token));

        return $token;
    }

    private function mailedValidationLink(string $email): string
    {
        $messages = self::getMailerMessages();
        self::assertNotEmpty($messages, 'Registration must send a validation email.');
        foreach (array_reverse($messages) as $message) {
            if (!$message instanceof Email) {
                continue;
            }
            $to = $message->getTo();
            if ($to === [] || strcasecmp($to[0]->getAddress(), $email) !== 0) {
                continue;
            }
            $body = (string) ($message->getHtmlBody() ?: $message->getTextBody() ?: '');
            if (preg_match('#https?://[^"\s]+/validate/[a-f0-9]{32}#', $body, $match) === 1) {
                return $match[0];
            }
        }

        self::fail('The mailed validation link was not found.');
    }

    private function em(): EntityManagerInterface
    {
        return $this->service(EntityManagerInterface::class);
    }

    private function hasher(): UserPasswordHasherInterface
    {
        return $this->service(UserPasswordHasherInterface::class);
    }
}
