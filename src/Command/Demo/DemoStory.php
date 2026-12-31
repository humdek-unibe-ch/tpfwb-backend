<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Command\Demo;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\DependencyInjection\Attribute\When;

/**
 * One story file: setup, people, visits and dated events on a shared clock.
 */
#[When(env: 'dev')]
#[When(env: 'test')]
#[Exclude]
final class DemoStory
{
    private const TOP = ['name', 'start_days_ago', 'setup', 'people', 'cast', 'visits', 'events', 'guest_views'];

    private const REQUEST = [
        'as', 'method', 'path', 'body', 'bundle', 'body_file', 'expect', 'files', 'lock_page',
        'options', 'on_behalf_of', 'make_staff', 'day', 'hour', 'minute', 'advance', 'reset',
    ];

    private const PEOPLE = ['key', 'count', 'languages', 'groups', 'join_days', 'profiles', 'test', 'invited'];

    private const CAST = [
        'key', 'people', 'first', 'last', 'language', 'join_day', 'until_day', 'skip_days',
        'shows', 'email', 'groups', 'test', 'invited', 'never_visits',
    ];

    private const VISIT = [
        'people', 'page', 'section', 'every_days', 'for_days', 'hours', 'chance',
        'stops_after_days', 'answers', 'activity', 'once', 'after_days', 'mobile', 'on_day',
    ];

    private const GUESTS = ['page', 'from_day', 'to_day', 'per_day', 'mobile', 'referrers'];

    /**
     * @param array<string, mixed> $data
     */
    private function __construct(
        public readonly string $path,
        public readonly array $data,
    ) {
    }

    public static function fromFile(string $path): self
    {
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new \RuntimeException('Cannot read story ' . $path);
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new \RuntimeException('Story ' . $path . ' is not JSON');
        }
        $decoded = self::stringMap($decoded);
        self::onlyKeys($path, $decoded, self::TOP);
        if (!isset($decoded['name']) || !is_string($decoded['name']) || $decoded['name'] === '') {
            throw new \RuntimeException('Story ' . $path . ' needs a name');
        }
        foreach (['setup', 'people', 'cast', 'visits', 'events', 'guest_views'] as $list) {
            if (isset($decoded[$list]) && !is_array($decoded[$list])) {
                throw new \RuntimeException('Story ' . $path . ' key ' . $list . ' must be a list');
            }
        }
        foreach (self::objectList($path, 'setup', $decoded['setup'] ?? []) as $row) {
            self::onlyKeys($path, $row, self::REQUEST);
        }
        foreach (self::objectList($path, 'people', $decoded['people'] ?? []) as $row) {
            self::onlyKeys($path, $row, self::PEOPLE);
        }
        foreach (self::objectList($path, 'cast', $decoded['cast'] ?? []) as $row) {
            self::onlyKeys($path, $row, self::CAST);
        }
        foreach (self::objectList($path, 'visits', $decoded['visits'] ?? []) as $row) {
            self::onlyKeys($path, $row, self::VISIT);
        }
        foreach (self::objectList($path, 'guest_views', $decoded['guest_views'] ?? []) as $row) {
            self::onlyKeys($path, $row, self::GUESTS);
        }
        foreach (self::objectList($path, 'events', $decoded['events'] ?? []) as $row) {
            self::onlyKeys($path, $row, self::REQUEST);
        }

        $story = new self($path, $decoded);
        $story->assertPossibleEvents();
        $story->assertPossibleVisits();

        return $story;
    }

    public function name(): string
    {
        $name = $this->data['name'] ?? '';

        return is_string($name) ? $name : '';
    }

    public function startDaysAgo(): int
    {
        $value = $this->data['start_days_ago'] ?? 0;

        return is_numeric($value) ? (int) $value : 0;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function setup(): array
    {
        return $this->rows('setup');
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function people(): array
    {
        return $this->rows('people');
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function cast(): array
    {
        return $this->rows('cast');
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function visits(): array
    {
        return $this->rows('visits');
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function events(): array
    {
        return $this->rows('events');
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function guestViews(): array
    {
        return $this->rows('guest_views');
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string>         $allowed
     */
    private static function onlyKeys(string $path, array $row, array $allowed): void
    {
        foreach (array_keys($row) as $key) {
            if (!in_array($key, $allowed, true)) {
                throw new \RuntimeException($path . ' unknown key ' . $key);
            }
        }
    }

    /**
     * @param array<mixed, mixed> $value
     *
     * @return array<string, mixed>
     */
    private static function stringMap(array $value): array
    {
        $out = [];
        foreach ($value as $key => $item) {
            if (is_string($key)) {
                $out[$key] = $item;
            }
        }

        return $out;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function objectList(string $path, string $list, mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $rows = [];
        foreach ($value as $i => $row) {
            if (!is_array($row)) {
                $index = (string) $i;
                throw new \RuntimeException($path . ' ' . $list . ' ' . $index . ' is not an object');
            }
            $rows[] = self::stringMap($row);
        }

        return $rows;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(string $key): array
    {
        return self::objectList($this->path, $key, $this->data[$key] ?? []);
    }

    private function assertPossibleEvents(): void
    {
        $cast = [];
        foreach ($this->cast() as $member) {
            $key = is_string($member['key'] ?? null) ? $member['key'] : '';
            if ($key !== '') {
                $cast[$key] = $member;
            }
        }
        foreach ($this->events() as $event) {
            $day = is_numeric($event['day'] ?? null) ? (int) $event['day'] : 0;
            $who = $this->eventCastKey($event, $cast);
            if ($who === null) {
                continue;
            }
            $member = $cast[$who];
            $join = is_numeric($member['join_day'] ?? null) ? (int) $member['join_day'] : 0;
            if ($day < $join) {
                throw new \RuntimeException($this->path . ' event about ' . $who . ' before join_day');
            }
            $path = is_string($event['path'] ?? null) ? $event['path'] : '';
            $body = is_array($event['body'] ?? null) ? $event['body'] : [];
            $blocking = str_contains($path, '/block') && (($body['blocked'] ?? false) === true);
            if ($blocking && !array_key_exists('until_day', $member)) {
                throw new \RuntimeException($this->path . ' block of ' . $who . ' without until_day');
            }
            if ($blocking && is_numeric($member['until_day']) && $day < (int) $member['until_day']) {
                throw new \RuntimeException($this->path . ' block of ' . $who . ' before until_day');
            }
        }
    }

    /**
     * A person is made at 09:00 UTC and signs in two minutes before the first
     * visit, so a visit on the join day cannot start in the morning.
     */
    private function assertPossibleVisits(): void
    {
        foreach ($this->visits() as $visit) {
            if (array_key_exists('on_day', $visit)) {
                continue;
            }
            $afterDays = is_numeric($visit['after_days'] ?? null) ? (int) $visit['after_days'] : 0;
            if (($visit['once'] ?? false) === true && $afterDays > 0) {
                continue;
            }
            $hours = is_array($visit['hours'] ?? null) ? $visit['hours'] : [];
            if (is_numeric($hours[0] ?? null) && (int) $hours[0] < 12) {
                $people = is_string($visit['people'] ?? null) ? $visit['people'] : '';
                throw new \RuntimeException($this->path . ' visit of ' . $people . ' before 12:00 on the join day');
            }
        }
    }

    /**
     * @param array<string, mixed>                $event
     * @param array<string, array<string, mixed>> $cast
     */
    private function eventCastKey(array $event, array $cast): ?string
    {
        $as = is_string($event['as'] ?? null) ? $event['as'] : '';
        if ($as !== '' && isset($cast[$as])) {
            return $as;
        }
        $blob = json_encode($event);
        if (!is_string($blob)) {
            return null;
        }
        foreach (array_keys($cast) as $key) {
            if (str_contains($blob, '${person:' . $key . '}') || str_contains($blob, '${public:' . $key . '}')) {
                return $key;
            }
        }

        return null;
    }
}
