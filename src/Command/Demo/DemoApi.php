<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Command\Demo;

use App\Entity\User;
use App\Security\JWTService;
use App\Service\Cache\Core\CacheService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\When;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\HttpKernel\TerminableInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Sends platform API requests inside this process, with a fresh token per call.
 */
#[When(env: 'dev')]
#[When(env: 'test')]
final class DemoApi
{
    private int $requests = 0;

    public function __construct(
        private readonly KernelInterface $kernel,
        private readonly JWTService $tokens,
        private readonly EntityManagerInterface $em,
        private readonly CacheService $cache,
    ) {
    }

    public function login(string $email, string $password): void
    {
        $this->dispatch('POST', '/auth/login', ['email' => $email, 'password' => $password], null, [], [], null);
    }

    /**
     * @param array<string, mixed>|null $body
     * @param array<string, string>     $headers
     * @param array<string, string>     $files   field => absolute path
     */
    public function send(
        string $email,
        string $method,
        string $path,
        ?array $body = null,
        array $headers = [],
        array $files = [],
        ?int $expect = null,
    ): mixed {
        $this->em->clear();
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => $email]);
        if (!$user instanceof User) {
            throw new DemoRequestFailed(sprintf('%s %s: no user %s', $method, $path, $email));
        }

        $userId = $user->getId();
        if (is_int($userId) && $userId > 0) {
            $this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_USER, $userId);
        }

        return $this->dispatch($method, $path, $body, $this->tokens->createToken($user), $headers, $files, $expect);
    }

    /**
     * A guest GET with no token: a real page visit for the analytics tables.
     *
     * @param array<string, string> $headers
     */
    public function visit(string $path, array $headers): void
    {
        $this->dispatch('GET', $path, null, null, $headers, [], null);
    }

    public function requests(): int
    {
        return $this->requests;
    }

    /**
     * @param array<string, mixed>|null $body
     * @param array<string, string>     $headers
     * @param array<string, string>     $files
     */
    private function dispatch(
        string $method,
        string $path,
        ?array $body,
        ?string $token,
        array $headers,
        array $files,
        ?int $expect,
    ): mixed {
        $server = [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_CLIENT_TYPE' => 'web',
        ];
        foreach ($headers as $name => $value) {
            $key = str_starts_with($name, 'HTTP_') || $name === 'CONTENT_TYPE'
                ? $name
                : 'HTTP_' . strtoupper(str_replace('-', '_', $name));
            $server[$key] = $value;
        }
        if ($token !== null) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
        }

        $parameters = [];
        $uploaded = [];
        $temps = [];
        $content = null;
        if ($files !== []) {
            unset($server['CONTENT_TYPE']);
            $parameters = $this->formFields($body ?? []);
            foreach ($files as $field => $source) {
                $copy = tempnam(sys_get_temp_dir(), 'demo');
                if ($copy === false) {
                    throw new DemoRequestFailed(sprintf('%s %s: could not copy upload', $method, $path));
                }
                copy($source, $copy);
                $temps[] = $copy;
                $uploaded[$field] = new UploadedFile($copy, basename($source), null, null, true);
            }
        } elseif ($body !== null) {
            $encoded = json_encode($body);
            $content = $encoded === false ? '{}' : $encoded;
        }

        $request = Request::create(
            'http://localhost/cms-api/v1' . $path,
            $method,
            $parameters,
            [],
            $uploaded,
            $server,
            $content,
        );

        try {
            $response = $this->kernel->handle($request, HttpKernelInterface::MAIN_REQUEST, true);
            if ($this->kernel instanceof TerminableInterface) {
                $this->kernel->terminate($request, $response);
            }
        } finally {
            foreach ($temps as $temp) {
                if (is_file($temp)) {
                    unlink($temp);
                }
            }
            $this->resetAfterRequest();
        }

        ++$this->requests;
        $status = $response->getStatusCode();
        $raw = (string) $response->getContent();
        $failed = $expect !== null ? $status !== $expect : $status >= 400;
        if ($failed) {
            throw new DemoRequestFailed(sprintf(
                '%s %s: %d %s',
                $method,
                $path,
                $status,
                substr($raw, 0, 600),
            ));
        }

        $answer = json_decode($raw, true);
        if (!is_array($answer)) {
            return $answer;
        }

        return $answer['data'] ?? $answer;
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function formFields(array $body): array
    {
        $fields = [];
        foreach ($body as $key => $value) {
            if (is_bool($value)) {
                $fields[$key] = $value ? '1' : '0';
            } elseif (is_scalar($value) || $value === null) {
                $fields[$key] = $value === null ? '' : (string) $value;
            } else {
                $encoded = json_encode($value);
                $fields[$key] = $encoded === false ? '' : $encoded;
            }
        }

        return $fields;
    }

    private function resetAfterRequest(): void
    {
        if ($this->em->isOpen()) {
            $this->em->clear();
        }
        $container = $this->kernel->getContainer();
        if ($container->has('services_resetter')) {
            $resetter = $container->get('services_resetter');
            if ($resetter instanceof ResetInterface) {
                $resetter->reset();
            }
        }
    }
}
