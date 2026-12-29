<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Command\Demo;

use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\When;

/**
 * Turns ${kind:name} placeholders into ids read from the database.
 */
#[When(env: 'dev')]
#[When(env: 'test')]
final class DemoReferences
{
    /** @var array<string, array{number: int, email: string}> */
    private array $people = [];

    /** @var array<string, array{email: string, id: int|null}> */
    private array $accounts = [];

    /** @var array<string, list<string>> people-set key => emails */
    private array $sets = [];

    public function __construct(
        private readonly Connection $db,
    ) {
    }

    public function rememberPerson(string $key, int $number, string $email): void
    {
        $this->people[$key] = ['number' => $number, 'email' => $email];
    }

    public function emailOfPerson(string $key): string
    {
        if (!isset($this->people[$key])) {
            throw new \RuntimeException('Unknown reference ${person:' . $key . '}');
        }

        return $this->people[$key]['email'];
    }

    /**
     * @param array<string, string> $accounts key => email
     */
    public function rememberAccounts(array $accounts): void
    {
        foreach ($accounts as $key => $email) {
            $this->accounts[$key] = ['email' => $email, 'id' => null];
        }
    }

    public function rememberSet(string $peopleKey, string $email): void
    {
        $this->sets[$peopleKey][] = $email;
    }

    public function resolve(mixed $value, \DateTimeImmutable $start): mixed
    {
        if (is_array($value)) {
            $resolved = [];
            foreach ($value as $key => $item) {
                if (is_string($key) && str_contains($key, '${')) {
                    $name = $this->resolve($key, $start);
                    $key = is_scalar($name) ? (string) $name : throw new \RuntimeException('Not a key: ' . $key);
                }
                $resolved[$key] = $this->resolve($item, $start);
            }

            return $resolved;
        }
        if (!is_string($value) || !str_contains($value, '${')) {
            return $value;
        }

        if (preg_match('/^\$\{([a-z]+):(.+)\}$/', $value, $whole) === 1) {
            return $this->one($whole[1], $whole[2], $value, $start);
        }

        return (string) preg_replace_callback(
            '/\$\{([a-z]+):([^}]+)\}/',
            function (array $match) use ($start): string {
                $resolved = $this->one($match[1], $match[2], $match[0], $start);
                if (is_array($resolved)) {
                    $encoded = json_encode($resolved);

                    return $encoded === false ? '' : $encoded;
                }

                if (is_string($resolved) || is_int($resolved) || is_float($resolved)) {
                    return (string) $resolved;
                }

                return '';
            },
            $value,
        );
    }

    public function userIdByEmail(string $email): int
    {
        $id = $this->db->fetchOne('SELECT id FROM users WHERE email = ?', [$email]);
        if (!is_numeric($id)) {
            throw new \RuntimeException('Unknown reference ${person:' . $email . '}');
        }

        return (int) $id;
    }

    public function publicIdOfUser(int $userId): string
    {
        $id = $this->db->fetchOne('SELECT public_id FROM users WHERE id = ?', [$userId]);
        if (!is_string($id) || $id === '') {
            throw new \RuntimeException('Unknown reference ${public:' . $userId . '}');
        }

        return $id;
    }

    public function publishedVersion(int $pageId): int
    {
        $version = $this->db->fetchOne('SELECT published_version FROM pages WHERE id = ?', [$pageId]);

        return is_numeric($version) ? (int) $version : 0;
    }

    private function one(string $kind, string $name, string $raw, \DateTimeImmutable $start): mixed
    {
        return match ($kind) {
            'group' => $this->idByName('`groups`', 'name', $name, $raw),
            'role' => $this->idByName('roles', 'name', $name, $raw),
            'page' => $this->idByName('pages', 'keyword', $name, $raw),
            'section' => $this->sectionId($name, $raw),
            'table' => $this->tableId($name, $raw),
            'column' => 'section_' . $this->sectionId($name, $raw),
            'action' => $this->idByName('actions', 'name', $name, $raw),
            'app' => $this->idByName('cms_apps', 'name', $name, $raw),
            'asset' => $this->idByName('assets', 'name', $name, $raw),
            'folder' => $this->idByName('assets_folders', 'name', $name, $raw),
            'language' => $this->languageId($name, $raw),
            'lookup' => $this->lookupId($name, $raw),
            'permission' => $this->idByName('permissions', 'name', $name, $raw),
            'person' => $this->personId($name, $raw),
            'public' => $this->publicIdOfUser($this->personId($name, $raw)),
            'people' => $this->peopleIds($name, $raw),
            'job' => $this->queuedJob($name, $raw),
            'attention' => $this->openAttention($name, $raw),
            'account' => $this->accountId($name, $raw),
            'record' => $this->newestRecord($name, $raw),
            'date' => $this->studyDate($name, $start, $raw),
            'code' => $this->availableCode($name, $raw),
            default => throw new \RuntimeException('Unknown reference ' . $raw),
        };
    }

    private function idByName(string $table, string $column, string $name, string $raw): int
    {
        $id = $this->db->fetchOne(
            sprintf('SELECT id FROM %s WHERE %s = ? ORDER BY id DESC LIMIT 1', $table, $column),
            [$name],
        );
        if (!is_numeric($id)) {
            throw new \RuntimeException('Unknown reference ' . $raw);
        }

        return (int) $id;
    }

    private function sectionId(string $name, string $raw): int
    {
        $id = $this->db->fetchOne(
            'SELECT id FROM sections WHERE name = ? OR name REGEXP ? ORDER BY id DESC LIMIT 1',
            [$name, '^' . preg_quote($name, '/') . '-[0-9]+$'],
        );
        if (!is_numeric($id)) {
            throw new \RuntimeException('Unknown reference ' . $raw);
        }

        return (int) $id;
    }

    private function tableId(string $sectionName, string $raw): int
    {
        $sectionId = $this->sectionId($sectionName, $raw);
        $id = $this->db->fetchOne(
            'SELECT id FROM data_tables WHERE name = ? ORDER BY id DESC LIMIT 1',
            [(string) $sectionId],
        );
        if (!is_numeric($id)) {
            throw new \RuntimeException('Unknown reference ' . $raw);
        }

        return (int) $id;
    }

    private function languageId(string $locale, string $raw): int
    {
        $id = $this->db->fetchOne(
            'SELECT id FROM languages WHERE locale = ? AND deleted_at IS NULL ORDER BY id DESC LIMIT 1',
            [$locale],
        );
        if (!is_numeric($id)) {
            throw new \RuntimeException('Unknown reference ' . $raw);
        }

        return (int) $id;
    }

    private function lookupId(string $spec, string $raw): int
    {
        $parts = explode('/', $spec, 2);
        if (count($parts) !== 2) {
            throw new \RuntimeException('Unknown reference ' . $raw);
        }
        $id = $this->db->fetchOne(
            'SELECT id FROM lookups WHERE type_code = ? AND lookup_code = ? ORDER BY id DESC LIMIT 1',
            [$parts[0], $parts[1]],
        );
        if (!is_numeric($id)) {
            throw new \RuntimeException('Unknown reference ' . $raw);
        }

        return (int) $id;
    }

    private function personId(string $key, string $raw): int
    {
        if (!isset($this->people[$key])) {
            throw new \RuntimeException('Unknown reference ' . $raw);
        }

        return $this->userIdByEmail($this->people[$key]['email']);
    }

    /**
     * @return list<int>
     */
    private function peopleIds(string $peopleKey, string $raw): array
    {
        $emails = $this->sets[$peopleKey] ?? [];
        if ($emails === []) {
            throw new \RuntimeException('Unknown reference ' . $raw);
        }
        $ids = [];
        foreach ($emails as $email) {
            $ids[] = $this->userIdByEmail($email);
        }

        return $ids;
    }

    private function queuedJob(string $spec, string $raw): int
    {
        if (!preg_match('/^queued:([0-9]+)$/', $spec, $match)) {
            throw new \RuntimeException('Unknown reference ' . $raw);
        }
        $n = (int) $match[1];
        $id = $this->db->fetchOne(
            'SELECT sj.id FROM scheduled_jobs sj
             INNER JOIN lookups st ON st.id = sj.id_job_status AND st.type_code = ? AND st.lookup_code = ?
             ORDER BY sj.date_to_be_executed ASC, sj.id ASC
             LIMIT 1 OFFSET ' . max(0, $n - 1),
            ['scheduledJobsStatus', 'queued'],
        );
        if (!is_numeric($id)) {
            throw new \RuntimeException('Unknown reference ' . $raw);
        }

        return (int) $id;
    }

    private function openAttention(string $spec, string $raw): int
    {
        if (!preg_match('/^open:([0-9]+)$/', $spec, $match)) {
            throw new \RuntimeException('Unknown reference ' . $raw);
        }
        $n = (int) $match[1];
        $id = $this->db->fetchOne(
            'SELECT id FROM attention_items WHERE resolved_at IS NULL ORDER BY id ASC LIMIT 1 OFFSET ' . max(0, $n - 1),
        );
        if (!is_numeric($id)) {
            throw new \RuntimeException('Unknown reference ' . $raw);
        }

        return (int) $id;
    }

    private function accountId(string $key, string $raw): int
    {
        if (!isset($this->accounts[$key])) {
            throw new \RuntimeException('Unknown reference ' . $raw);
        }

        return $this->userIdByEmail($this->accounts[$key]['email']);
    }

    private function newestRecord(string $spec, string $raw): int
    {
        $parts = explode(':', $spec, 2);
        if (count($parts) !== 2 || !isset($this->people[$parts[0]])) {
            throw new \RuntimeException('Unknown reference ' . $raw);
        }
        $userId = $this->personId($parts[0], $raw);
        $tableId = $this->tableId($parts[1], $raw);
        $id = $this->db->fetchOne(
            'SELECT id FROM data_rows WHERE id_data_tables = ? AND id_users = ? ORDER BY id DESC LIMIT 1',
            [$tableId, $userId],
        );
        if (!is_numeric($id)) {
            throw new \RuntimeException('Unknown reference ' . $raw);
        }

        return (int) $id;
    }

    private function availableCode(string $spec, string $raw): string
    {
        if (!preg_match('/^available:([0-9]+)$/', $spec, $match)) {
            throw new \RuntimeException('Unknown reference ' . $raw);
        }
        $n = (int) $match[1];
        $code = $this->db->fetchOne(
            'SELECT code FROM validation_codes WHERE consumed IS NULL AND id_users IS NULL ORDER BY created ASC, code ASC LIMIT 1 OFFSET ' . max(0, $n - 1),
        );
        if (!is_string($code) || $code === '') {
            throw new \RuntimeException('Unknown reference ' . $raw);
        }

        return $code;
    }

    private function studyDate(string $day, \DateTimeImmutable $start, string $raw): string
    {
        if (!preg_match('/^-?[0-9]+$/', $day)) {
            throw new \RuntimeException('Unknown reference ' . $raw);
        }

        return $start->modify('+' . (int) $day . ' days')->format('Y-m-d');
    }
}
