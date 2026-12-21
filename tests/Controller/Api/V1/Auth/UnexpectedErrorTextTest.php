<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Auth;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Service\Auth\LoginService;
use App\Tests\Support\QaWebTestCase;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;

/**
 * A 500 from a login catch answers the generic unexpected-error text (D340).
 */
#[Group('security')]
final class UnexpectedErrorTextTest extends QaWebTestCase
{
    public function testLoginFailureAnswersTheGenericText(): void
    {
        $envelope = $this->loginThatThrows('language_id=2');
        $raw = (string) $this->client->getResponse()->getContent();

        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $this->client->getResponse()->getStatusCode(), $raw);
        self::assertSame('login_failed', $envelope['error'] ?? null);
        self::assertSame('Something went wrong, please try again.', $envelope['message'] ?? null);
        self::assertStringNotContainsString('qa boom', $raw);
    }

    public function testGermanRequestGetsTheGermanText(): void
    {
        $envelope = $this->loginThatThrows('language_id=1');
        $raw = (string) $this->client->getResponse()->getContent();

        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $this->client->getResponse()->getStatusCode(), $raw);
        self::assertSame('login_failed', $envelope['error'] ?? null);
        self::assertSame('Etwas ist schiefgelaufen. Bitte versuchen Sie es noch einmal.', $envelope['message'] ?? null);
        self::assertStringNotContainsString('qa boom', $raw);
    }

    /**
     * @return array<string, mixed>
     */
    private function loginThatThrows(string $query = ''): array
    {
        $this->client->disableReboot();

        $double = $this->getMockBuilder(LoginService::class)->disableOriginalConstructor()->onlyMethods(['validateUser'])->getMock();
        $double->expects(self::once())->method('validateUser')->willThrowException(new \RuntimeException('qa boom'));
        self::getContainer()->set(LoginService::class, $double);

        $uri = '/cms-api/v1/auth/login' . ($query === '' ? '' : '?' . $query);

        return $this->jsonRequest('POST', $uri, [
            'email' => QaBaselineFixture::QA_USER_EMAIL,
            'password' => QaBaselineFixture::QA_PASSWORD,
        ]);
    }
}
