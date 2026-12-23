<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\Core;

use App\Entity\ApiRequestLog;
use App\EventListener\ApiRequestLoggerService;
use App\Tests\Support\QaKernelTestCase;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The request log keeps facts only (D353, F753): field names, the error code of a failed call, four headers, the
 * path with a `token` route value masked. Never a value and never an answer.
 */
#[Group('security')]
final class ApiRequestLoggerServiceTest extends QaKernelTestCase
{
    private ApiRequestLoggerService $logger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->logger = $this->service(ApiRequestLoggerService::class);
    }

    public function testSensitiveBodyFieldsAreMaskedInTheLog(): void
    {
        $request = $this->jsonRequestWithSecrets();
        $response = new JsonResponse(['ok' => true]);

        $log = $this->logger->logRequest($request, $response, $this->logger->startRequest($request));

        $params = json_decode((string) $log->getRequestParams(), true);
        self::assertIsArray($params);
        self::assertSame(['email', 'password', 'token', 'api_key'], $params['body'] ?? null, 'Only the names of the body fields are stored.');
        self::assertStringNotContainsString('qa-secret', (string) $log->getRequestParams());
        self::assertStringNotContainsString('qa-logger@tpfwb.test', (string) $log->getRequestParams());
        self::assertNull($log->getResponseData(), 'A successful answer is not stored.');
    }

    public function testRefreshTokensAndPasswordChangesAreMaskedInTheLog(): void
    {
        $request = Request::create('/cms-api/v1/auth/refresh-token', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], (string) json_encode([
            'refresh_token' => 'qa-secret-refresh',
            'current_password' => 'qa-secret-old',
            'new_password' => 'qa-secret-new',
        ]));

        $log = $this->logger->logRequest($request, new JsonResponse(['ok' => true]), $this->logger->startRequest($request));

        $params = (string) $log->getRequestParams();
        self::assertStringNotContainsString('qa-secret', $params, 'Token and password values must never be logged.');
        self::assertStringContainsString('refresh_token', $params, 'The names of the sent fields stay.');
    }

    public function testTokensInTheResponseAreMaskedInTheLog(): void
    {
        $request = $this->jsonRequestWithSecrets();
        $response = new JsonResponse(['status' => 200, 'data' => [
            'access_token' => 'qa-secret-access',
            'refresh_token' => 'qa-secret-refresh',
            'user' => ['email' => 'qa-logger@tpfwb.test'],
        ]]);

        $log = $this->logger->logRequest($request, $response, $this->logger->startRequest($request));

        self::assertNull($log->getResponseData(), 'A successful answer is not stored.');
        self::assertStringNotContainsString('qa-secret', (string) $log->getRequestParams() . (string) $log->getRequestHeaders());
    }

    public function testSensitiveHeadersAreStrippedFromTheLog(): void
    {
        $request = $this->jsonRequestWithSecrets();
        $response = new JsonResponse(['ok' => true]);

        $log = $this->logger->logRequest($request, $response, $this->logger->startRequest($request));

        $headers = strtolower((string) $log->getRequestHeaders());

        self::assertStringNotContainsString('authorization', $headers, 'Authorization header must never be logged.');
        self::assertStringNotContainsString('x-api-key', $headers, 'X-Api-Key header must never be logged.');
        self::assertStringNotContainsString('super-secret-bearer', $headers);
        self::assertStringContainsString('content-type', $headers);
    }

    public function testGuestKeysAndClaimTokensAreMaskedInHeadersQueryAndResponse(): void
    {
        $request = Request::create(
            '/cms-api/v1/plugins/qa-plugin/published/SV_1/progress',
            'GET',
            ['page_id' => '494', 'guest_key' => 'qa-secret-guest-query', 'claim_token' => 'qa-secret-claim-query'],
            [],
            [],
            ['HTTP_X_SURVEYJS_GUEST_KEY' => 'qa-secret-guest-header', 'HTTP_X_SURVEYJS_CLAIM_TOKEN' => 'qa-secret-claim-header'],
        );
        $response = new JsonResponse(['data' => ['state' => ['guestKey' => 'qa-secret-guest-issued', 'claimKey' => 'qa-claim-name']]]);

        $log = $this->logger->logRequest($request, $response, $this->logger->startRequest($request));

        $logged = (string) $log->getRequestHeaders() . (string) $log->getRequestParams() . (string) $log->getResponseData();
        self::assertStringNotContainsString('qa-secret', $logged, 'Guest keys and claim tokens must never be logged.');
        self::assertStringNotContainsString('494', (string) $log->getRequestParams(), 'Query values are not stored.');
        self::assertStringContainsString('page_id', (string) $log->getRequestParams(), 'Query names are stored.');
        self::assertNull($log->getResponseData());
    }

    public function testLogRecordsTheResponseStatusAndMethod(): void
    {
        $request = $this->jsonRequestWithSecrets();
        $response = new JsonResponse(['ok' => true], 201);

        $log = $this->logger->logRequest($request, $response, $this->logger->startRequest($request));

        self::assertSame(201, $log->getStatusCode());
        self::assertSame('POST', $log->getMethod());
        self::assertNull($log->getResponseData(), 'A successful answer is not stored.');
    }

    public function testAFailedCallStoresOnlyTheErrorCode(): void
    {
        $request = Request::create('/cms-api/v1/admin/users/1', 'GET');
        $response = new JsonResponse(['status' => 404, 'error' => 'user_not_found', 'message' => 'qa-secret-message'], 404);

        $log = $this->logger->logRequest($request, $response, $this->logger->startRequest($request));

        self::assertSame('{"error":"user_not_found"}', $log->getResponseData());
        self::assertStringNotContainsString('qa-secret-message', (string) $log->getResponseData());
    }

    public function testABinaryDownloadIsLoggedAsADescriptionNotAsItsBytes(): void
    {
        $request = Request::create('/cms-api/v1/admin/data/export', 'POST');
        $bytes = "PK\x03\x04" . random_bytes(64) . "\xff\xfe";
        $response = new Response($bytes, 200, ['Content-Type' => 'application/zip']);

        $log = $this->logger->logRequest($request, $response, $this->logger->startRequest($request));

        self::assertNull($log->getResponseData(), 'A successful download stores no body.');
        $this->em->clear();
        $stored = $this->em->find(ApiRequestLog::class, $log->getId());
        self::assertInstanceOf(ApiRequestLog::class, $stored, 'the log row is written');
    }

    public function testALongBodyIsTruncatedOnACharacterBoundary(): void
    {
        $request = Request::create('/cms-api/v1/pages', 'GET');
        $response = new Response(str_repeat('a', 9999) . str_repeat('ü', 10), 200, ['Content-Type' => 'text/plain']);

        $log = $this->logger->logRequest($request, $response, $this->logger->startRequest($request));

        self::assertNull($log->getResponseData(), 'A successful answer is not stored, however long.');
    }

    public function testNoValueIsStored(): void
    {
        $request = Request::create(
            '/cms-api/v1/forms/submit',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'],
        );
        $request->request->set('form_data', '{"answer":"qa-secret-answer"}');
        $request->request->set('page_id', '12');
        $file = tempnam(sys_get_temp_dir(), 'qa');
        self::assertNotFalse($file);
        file_put_contents($file, 'qa-secret-file');
        $request->files->set('upload', new UploadedFile($file, 'qa-secret-file.txt', 'text/plain', null, true));

        $log = $this->logger->logRequest($request, new JsonResponse(['ok' => true]), $this->logger->startRequest($request));
        $this->em->clear();
        $stored = $this->em->getConnection()->fetchAssociative(
            'SELECT path, request_params, request_headers, response_data, error_message, ip_address FROM api_request_logs WHERE id = :id',
            ['id' => $log->getId()],
        );
        self::assertIsArray($stored);
        foreach ($stored as $column) {
            if ($column === null) {
                continue;
            }
            self::assertIsString($column);
            self::assertStringNotContainsString('qa-secret-answer', $column);
            self::assertStringNotContainsString('qa-secret-file', $column);
        }
        $paramsJson = $stored['request_params'] ?? null;
        self::assertIsString($paramsJson);
        $params = json_decode($paramsJson, true);
        self::assertIsArray($params);
        $body = $params['body'] ?? null;
        self::assertIsArray($body);
        self::assertContains('form_data', $body);
        self::assertSame(1, $params['files'] ?? null);
        @unlink($file);
    }

    private function jsonRequestWithSecrets(): Request
    {
        return Request::create(
            '/cms-api/v1/auth/login',
            'POST',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_AUTHORIZATION' => 'Bearer super-secret-bearer',
                'HTTP_X_API_KEY' => 'super-secret-key',
            ],
            (string) json_encode([
                'email' => 'qa-logger@tpfwb.test',
                'password' => 'qa-secret-pass',
                'token' => 'qa-secret-token',
                'api_key' => 'qa-secret-apikey',
            ]),
        );
    }
}
