<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\Command\Demo;

use App\Command\Demo\DemoMoment;
use App\Command\Demo\DemoReferences;
use App\Command\Demo\DemoStory;
use App\Command\Demo\DemoTimeline;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;

final class DemoTimelineTest extends TestCase
{
    public function testSameSeedSameMoments(): void
    {
        $folder = $this->folderWithStory($this->storyJson());
        $now = new \DateTimeImmutable('2026-12-29 12:00:00', new \DateTimeZone('UTC'));
        $first = $this->labels($this->timeline($folder)->moments([DemoStory::fromFile($folder . '/stories/qa-small.json')], $now));
        $second = $this->labels($this->timeline($folder)->moments([DemoStory::fromFile($folder . '/stories/qa-small.json')], $now));

        self::assertSame($first, $second);
        self::assertNotSame([], $first);
        $sorted = $first;
        usort($sorted, static fn (array $a, array $b): int => [$a['at'], $a['order']] <=> [$b['at'], $b['order']]);
        self::assertSame($sorted, $first);
        foreach ($first as $row) {
            self::assertLessThanOrEqual($now->format('c'), $row['at']);
        }
    }

    public function testAnEarlyRebuildEndsYesterday(): void
    {
        $folder = $this->folderWithStory($this->storyJson());
        $utc = new \DateTimeZone('UTC');
        $created = [];
        foreach (['06:00' => '2026-12-22 08:00', '12:00' => '2026-12-23 08:00'] as $time => $firstMoment) {
            $moments = $this->timeline($folder)->moments(
                [DemoStory::fromFile($folder . '/stories/qa-small.json')],
                new \DateTimeImmutable('2026-12-29 ' . $time, $utc),
            );
            self::assertNotSame([], $moments);
            self::assertSame($firstMoment, $moments[0]->at->format('Y-m-d H:i'));
            $created[] = count(array_filter($moments, static fn (DemoMoment $moment): bool => str_contains($moment->label, ' create ')));
        }

        self::assertSame(3, $created[0]);
        self::assertSame($created[0], $created[1]);
    }

    public function testAMorningOnOneDayMovesNothingElse(): void
    {
        $now = new \DateTimeImmutable('2026-12-29 12:00:00', new \DateTimeZone('UTC'));
        $plain = json_decode($this->storyJson(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($plain);
        $cast = $plain['cast'] ?? null;
        self::assertIsArray($cast);
        $cast[] = [
            'key' => 'joiner',
            'people' => 'diary',
            'first' => 'Lea',
            'last' => 'Schmid',
            'language' => 'de-CH',
            'join_day' => 5,
            'shows' => 'joined that day',
        ];
        $plain['cast'] = $cast;
        $withMorning = $plain;
        $visits = $withMorning['visits'] ?? null;
        self::assertIsArray($visits);
        $visits[] = [
            'people' => 'diary',
            'page' => 'qa-demo',
            'section' => 'qa-demo-form',
            'once' => true,
            'on_day' => 5,
            'hours' => [8, 10],
            'chance' => ['steady' => 1],
        ];
        $withMorning['visits'] = $visits;

        $plainJson = json_encode($plain, JSON_THROW_ON_ERROR);
        $morningJson = json_encode($withMorning, JSON_THROW_ON_ERROR);
        $folderPlain = $this->folderWithStory($plainJson);
        $folderMorning = $this->folderWithStory($morningJson);

        $first = $this->labels($this->timeline($folderPlain)->moments([DemoStory::fromFile($folderPlain . '/stories/qa-small.json')], $now));
        $second = $this->labels($this->timeline($folderMorning)->moments([DemoStory::fromFile($folderMorning . '/stories/qa-small.json')], $now));
        $firstAgain = $this->labels($this->timeline($folderPlain)->moments([DemoStory::fromFile($folderPlain . '/stories/qa-small.json')], $now));
        $secondAgain = $this->labels($this->timeline($folderMorning)->moments([DemoStory::fromFile($folderMorning . '/stories/qa-small.json')], $now));
        self::assertSame($first, $firstAgain);
        self::assertSame($second, $secondAgain);

        $firstVisits = array_values(array_filter($first, static fn (array $row): bool => str_contains($row['label'], ' visit ')));
        $secondVisits = array_values(array_filter($second, static fn (array $row): bool => str_contains($row['label'], ' visit ')));
        foreach ($firstVisits as $visit) {
            $found = false;
            foreach ($secondVisits as $later) {
                if ($later['at'] === $visit['at'] && $later['label'] === $visit['label']) {
                    $found = true;
                    break;
                }
            }
            self::assertTrue($found, $visit['label'] . ' at ' . $visit['at']);
        }
        $extra = count($secondVisits) - count($firstVisits);
        self::assertLessThanOrEqual(2, $extra);
        self::assertGreaterThan(0, $extra);
        $morning = [];
        foreach ($secondVisits as $visit) {
            $already = false;
            foreach ($firstVisits as $old) {
                if ($old['at'] === $visit['at'] && $old['label'] === $visit['label']) {
                    $already = true;
                    break;
                }
            }
            if (!$already) {
                $morning[] = $visit;
            }
        }
        foreach ($morning as $visit) {
            self::assertStringEndsNotWith(' visit luca', $visit['label']);
            self::assertStringEndsNotWith(' visit joiner', $visit['label']);
        }
    }

    public function testNamesAnUnknownKey(): void
    {
        $folder = $this->folderWithStory('{"name":"qa-small","start_days_ago":1,"extra":true}');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('unknown key extra');
        DemoStory::fromFile($folder . '/stories/qa-small.json');
    }

    public function testRefusesAnImpossibleEvent(): void
    {
        $json = <<<'JSON'
{
  "name": "qa-small",
  "start_days_ago": 6,
  "cast": [
    { "key": "luca", "people": "diary", "first": "Luca", "last": "Bernasconi", "language": "de-CH", "join_day": 12, "shows": "short" }
  ],
  "events": [
    { "day": 10, "hour": 10, "as": "admin", "method": "PATCH", "path": "/admin/users/${person:luca}/block", "body": { "blocked": true } }
  ]
}
JSON;
        $folder = $this->folderWithStory($json);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('before join_day');
        DemoStory::fromFile($folder . '/stories/qa-small.json');
    }

    public function testRefusesABlockWithoutUntilDay(): void
    {
        $json = <<<'JSON'
{
  "name": "qa-small",
  "start_days_ago": 6,
  "cast": [
    { "key": "luca", "people": "diary", "first": "Luca", "last": "Bernasconi", "language": "de-CH", "join_day": 2, "shows": "short" }
  ],
  "events": [
    { "day": 4, "hour": 10, "as": "admin", "method": "PATCH", "path": "/admin/users/${person:luca}/block", "body": { "blocked": true } }
  ]
}
JSON;
        $folder = $this->folderWithStory($json);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('without until_day');
        DemoStory::fromFile($folder . '/stories/qa-small.json');
    }

    public function testRefusesABlockBeforeUntilDay(): void
    {
        $allowed = DemoStory::fromFile($this->folderWithStory($this->blockedOnDay(5)) . '/stories/qa-small.json');
        self::assertCount(1, $allowed->events());

        $folder = $this->folderWithStory($this->blockedOnDay(4));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('block of luca before until_day');
        DemoStory::fromFile($folder . '/stories/qa-small.json');
    }

    public function testRefusesAnEarlyVisitOnTheJoinDay(): void
    {
        $allowed = DemoStory::fromFile($this->folderWithStory($this->visitAfterDays(1)) . '/stories/qa-small.json');
        self::assertCount(1, $allowed->visits());

        $folder = $this->folderWithStory($this->visitAfterDays(0));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('visit of diary before 12:00 on the join day');
        DemoStory::fromFile($folder . '/stories/qa-small.json');
    }

    private function blockedOnDay(int $day): string
    {
        return json_encode([
            'name' => 'qa-small',
            'start_days_ago' => 6,
            'cast' => [
                ['key' => 'luca', 'people' => 'diary', 'first' => 'Luca', 'last' => 'Bernasconi', 'language' => 'de-CH', 'join_day' => 2, 'until_day' => 5, 'shows' => 'short'],
            ],
            'events' => [
                ['day' => $day, 'hour' => 10, 'as' => 'admin', 'method' => 'PATCH', 'path' => '/admin/users/${person:luca}/block', 'body' => ['blocked' => true]],
            ],
        ], JSON_THROW_ON_ERROR);
    }

    private function visitAfterDays(int $afterDays): string
    {
        return json_encode([
            'name' => 'qa-small',
            'start_days_ago' => 6,
            'visits' => [
                ['people' => 'diary', 'page' => 'qa-demo', 'section' => 'qa-demo-form', 'once' => true, 'after_days' => $afterDays, 'hours' => [9, 12]],
            ],
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * @param list<DemoMoment> $moments
     *
     * @return list<array{at: string, order: int, label: string}>
     */
    private function labels(array $moments): array
    {
        $rows = [];
        foreach ($moments as $moment) {
            $rows[] = [
                'at' => $moment->at->format('c'),
                'order' => $moment->order,
                'label' => $moment->label,
            ];
        }

        return $rows;
    }

    private function timeline(string $folder): DemoTimeline
    {
        $db = $this->createStub(Connection::class);
        $db->method('fetchOne')->willReturn(1);

        return new DemoTimeline(null, new DemoReferences($db), $folder);
    }

    private function folderWithStory(string $json): string
    {
        $folder = sys_get_temp_dir() . '/qa_demo_timeline_' . bin2hex(random_bytes(4));
        mkdir($folder . '/stories', 0777, true);
        file_put_contents($folder . '/stories/qa-small.json', $json);
        file_put_contents($folder . '/accounts.json', json_encode([
            'password' => 'QaDemoFill!2026',
            'admin' => ['email' => 'qa.admin@tpfwb.test', 'name' => 'QA Admin'],
            'staff' => [],
        ], JSON_THROW_ON_ERROR));
        file_put_contents($folder . '/names.json', json_encode([
            'first' => ['Ada', 'Bea'],
            'last' => ['Muster', 'Beispiel'],
        ], JSON_THROW_ON_ERROR));
        file_put_contents($folder . '/texts.json', json_encode([
            'notes' => ['de-CH' => ['Notiz'], 'en-GB' => ['Note']],
        ], JSON_THROW_ON_ERROR));

        return $folder;
    }

    private function storyJson(): string
    {
        return <<<'JSON'
{
  "name": "qa-small",
  "start_days_ago": 6,
  "setup": [
    { "as": "admin", "method": "POST", "path": "/admin/groups", "body": { "name": "qa_demo", "description": "Demo" } }
  ],
  "people": [
    { "key": "diary", "count": 2, "languages": { "de-CH": 0.7, "en-GB": 0.3 }, "groups": ["qa_demo"], "join_days": [0, 1], "profiles": { "steady": 1 } }
  ],
  "cast": [
    { "key": "luca", "people": "diary", "first": "Luca", "last": "Bernasconi", "language": "de-CH", "join_day": 1, "skip_days": [2], "shows": "skip" }
  ],
  "visits": [
    { "people": "diary", "page": "qa-demo", "section": "qa-demo-form", "every_days": 1, "for_days": 4, "hours": [17, 22], "chance": { "steady": 1 }, "answers": { "mood": { "int": [1, 9] } } }
  ]
}
JSON;
    }
}
