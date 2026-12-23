<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\EventListener;

use App\Entity\ApiRequestLog;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * ApiRequestLoggerService
 * 
 * Service for logging API requests and responses
 */
class ApiRequestLoggerService
{
    /** Route parameters whose value is replaced in the stored path (F697). */
    public const SECRET_ROUTE_PARAMETERS = ['token'];

    /** Headers the request log keeps, by their usual spelling (D353).
     *
     * @var list<string>
     */
    private const KEPT_HEADERS = ['X-Client-Type', 'X-Client-Version', 'Content-Type', 'User-Agent'];

    /**
     * @var EntityManagerInterface
     */
    private $entityManager;

    /**
     * @var TokenStorageInterface
     */
    private $tokenStorage;

    /**
     * @var array<string, array{hr: int, at: \DateTimeImmutable}> Request start times indexed by request hash
     */
    private $requestStartTimes = [];

    /**
     * Constructor
     * 
     * @param EntityManagerInterface $entityManager
     * @param TokenStorageInterface $tokenStorage
     */
    public function __construct(
        EntityManagerInterface $entityManager,
        TokenStorageInterface $tokenStorage,
        private readonly ClockInterface $clock,
    ) {
        $this->entityManager = $entityManager;
        $this->tokenStorage = $tokenStorage;
    }

    /**
     * Start timing an API request
     * 
     * @param Request $request HTTP request
     * @return string Request hash for identifying this request later
     */
    public function startRequest(Request $request): string
    {
        // Generate a unique hash for this request
        $requestHash = spl_object_hash($request);
        
        $this->requestStartTimes[$requestHash] = [
            'hr' => (int) hrtime(true),
            'at' => \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC')),
        ];
        
        return $requestHash;
    }

    /**
     * Log an API request and response
     * 
     * @param Request $request HTTP request
     * @param Response $response HTTP response
     * @param string $requestHash Request hash from startRequest()
     * @param string|null $errorMessage Optional error message if request failed
     * @return ApiRequestLog The created log entity
     */
    public function logRequest(
        Request $request, 
        Response $response, 
        string $requestHash,
        ?string $errorMessage = null
    ): ApiRequestLog {
        $endHr = (int) hrtime(true);
        $endAt = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'));
        $start = $this->requestStartTimes[$requestHash] ?? ['hr' => $endHr, 'at' => $endAt];
        $duration = (int) round(($endHr - $start['hr']) / 1_000_000);
        
        unset($this->requestStartTimes[$requestHash]);
        
        // Get authenticated user ID if available
        $userId = null;
        $token = $this->tokenStorage->getToken();
        if ($token !== null) {
            $user = $token->getUser();
            if ($user instanceof UserInterface && method_exists($user, 'getId')) {
                $id = $user->getId();
                $userId = is_numeric($id) ? (int) $id : null;
            }
        }
        
        $requestDateTime = $start['at'];
        $responseDateTime = $endAt;

        $routeName = $request->attributes->get('_route');
        $requestParams = $this->factsOfRequest($request);
        $responseContent = $this->factsOfResponse($response);

        $requestParamsJson = json_encode($requestParams);
        $requestHeadersJson = json_encode($this->getHeadersArray($request));

        // Create log entity
        $log = new ApiRequestLog(\DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC')));
        $log->setRouteName(is_string($routeName) ? $routeName : null)
            ->setPath(self::redactPath($request->getPathInfo(), $request->attributes->get('_route_params', [])))
            ->setMethod($request->getMethod())
            ->setStatusCode($response->getStatusCode())
            ->setUserId($userId)
            ->setIpAddress($request->getClientIp())
            ->setRequestTime($requestDateTime)
            ->setResponseTime($responseDateTime)
            ->setDurationMs($duration)
            ->setRequestParams($requestParamsJson === false ? null : $requestParamsJson)
            ->setRequestHeaders($requestHeadersJson === false ? null : $requestHeadersJson)
            ->setResponseData($responseContent)
            ->setErrorMessage($errorMessage);
        
        // Persist the log
        $this->entityManager->persist($log);
        $this->entityManager->flush();
        
        return $log;
    }
    
    /**
     * The four headers the request log keeps.
     *
     * @return array<string, string>
     */
    private function getHeadersArray(Request $request): array
    {
        $headers = [];
        foreach (self::KEPT_HEADERS as $name) {
            $value = $request->headers->get($name);
            if (is_string($value) && $value !== '') {
                $headers[$name] = $value;
            }
        }

        return $headers;
    }

    /**
     * Names of the first-level query and body fields, and how many files were sent. Never a value.
     *
     * @return array{query: list<string>, body: list<string>, files: int}
     */
    private function factsOfRequest(Request $request): array
    {
        $body = [];
        foreach (array_keys($request->request->all()) as $name) {
            $body[] = (string) $name;
        }
        $content = $request->getContent();
        if ($content !== '' && str_contains((string) $request->headers->get('Content-Type', ''), 'json')) {
            $decoded = json_decode($content, true);
            if (is_array($decoded)) {
                foreach (array_keys($decoded) as $name) {
                    $body[] = (string) $name;
                }
            }
        }
        $body = array_values(array_unique($body));

        $query = [];
        foreach (array_keys($request->query->all()) as $name) {
            $query[] = (string) $name;
        }

        return [
            'query' => $query,
            'body' => $body,
            'files' => $this->fileCount($request->files->all()),
        ];
    }

    /**
     * @param array<array-key, mixed> $files
     */
    private function fileCount(array $files): int
    {
        $count = 0;
        foreach ($files as $file) {
            if ($file instanceof UploadedFile) {
                ++$count;
            } elseif (is_array($file)) {
                $count += $this->fileCount($file);
            }
        }

        return $count;
    }

    /**
     * A failed call keeps the envelope's error code; every other answer keeps nothing.
     */
    private function factsOfResponse(Response $response): ?string
    {
        if ($response->getStatusCode() < 400) {
            return null;
        }
        $content = $response->getContent();
        if (!is_string($content) || $content === '') {
            return null;
        }
        $decoded = json_decode($content, true);
        if (!is_array($decoded) || !isset($decoded['error']) || !is_string($decoded['error']) || $decoded['error'] === '') {
            return null;
        }

        return (string) json_encode(['error' => $decoded['error']]);
    }

    /**
     * Mask secret values at any depth: keys containing password/token/secret
     * (refresh_token, new_password, ...), credential keys (api, guest, access,
     * private or session key, in any spelling: guest_key, X-Guest-Key,
     * guestKey) plus the exact key/card names. Used by the exception listener
     * when it echoes request data outside production.
     *
     * @template TKey of array-key
     * @param array<TKey, mixed> $data
     * @return array<TKey, mixed>
     */
    public static function maskSecrets(array $data): array
    {
        $exactFields = ['key', 'apikey', 'api_key', 'credit_card', 'creditcard', 'card_number', 'cardnumber', 'service_account'];

        foreach ($data as $key => $value) {
            $name = strtolower((string) $key);
            if (is_string($key) && (preg_match('/password|token|secret|(?:api|guest|access|private|session)[-_]?key$/', $name) === 1 || in_array($name, $exactFields, true))) {
                $data[$key] = '********';
            } elseif (is_array($value)) {
                $data[$key] = self::maskSecrets($value);
            }
        }

        return $data;
    }

    /**
     * @param mixed $routeParams
     */
    private static function redactPath(string $path, mixed $routeParams): string
    {
        if (!is_array($routeParams)) {
            return $path;
        }
        foreach (self::SECRET_ROUTE_PARAMETERS as $name) {
            $value = $routeParams[$name] ?? null;
            if (!is_string($value) || $value === '') {
                continue;
            }
            $segments = explode('/', $path);
            foreach ($segments as $i => $segment) {
                if ($segment === $value) {
                    $segments[$i] = '********';
                }
            }
            $path = implode('/', $segments);
        }

        return $path;
    }
}
