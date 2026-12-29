<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\Command\Demo;

use App\Command\Demo\DemoReferences;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;

final class DemoReferencesTest extends TestCase
{
    public function testResolvesEachKindAndNamesAnUnknownReference(): void
    {
        $db = $this->createStub(Connection::class);
        $db->method('fetchOne')->willReturnCallback(function (string $sql, array $params = []): mixed {
            if (str_contains($sql, 'FROM `groups`')) {
                return $params[0] === 'qa_demo' ? 11 : false;
            }
            if (str_contains($sql, 'FROM roles')) {
                return 12;
            }
            if (str_contains($sql, 'FROM pages') && str_contains($sql, 'keyword')) {
                return 13;
            }
            if (str_contains($sql, 'FROM sections')) {
                return 14;
            }
            if (str_contains($sql, 'FROM data_tables')) {
                return 15;
            }
            if (str_contains($sql, 'FROM actions')) {
                return 16;
            }
            if (str_contains($sql, 'FROM cms_apps WHERE name')) {
                return 61;
            }
            if (str_contains($sql, 'FROM assets_folders')) {
                return 18;
            }
            if (str_contains($sql, 'FROM assets')) {
                return 17;
            }
            if (str_contains($sql, 'FROM languages')) {
                return 2;
            }
            if (str_contains($sql, 'FROM lookups') && str_contains($sql, 'lookup_code')) {
                return 9;
            }
            if (str_contains($sql, 'FROM permissions')) {
                return 19;
            }
            if (str_contains($sql, 'FROM users WHERE email')) {
                return 21;
            }
            if (str_contains($sql, 'public_id FROM users')) {
                return 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee';
            }
            if (str_contains($sql, 'FROM scheduled_jobs')) {
                return 31;
            }
            if (str_contains($sql, 'FROM attention_items')) {
                return 41;
            }
            if (str_contains($sql, 'FROM data_rows')) {
                return 51;
            }
            if (str_contains($sql, 'FROM validation_codes')) {
                return 'AB12CD34';
            }

            return false;
        });

        $refs = new DemoReferences($db);
        $refs->rememberPerson('luca', 1, 'luca.bernasconi.1@demo.tpfwb.test');
        $refs->rememberAccounts(['admin' => 'qa.admin@tpfwb.test']);
        $refs->rememberSet('diary', 'luca.bernasconi.1@demo.tpfwb.test');
        $start = new \DateTimeImmutable('2026-11-01 08:00:00', new \DateTimeZone('UTC'));

        self::assertSame(11, $refs->resolve('${group:qa_demo}', $start));
        self::assertSame(12, $refs->resolve('${role:study-lead}', $start));
        self::assertSame(13, $refs->resolve('${page:qa-demo}', $start));
        self::assertSame(14, $refs->resolve('${section:mood}', $start));
        self::assertSame(15, $refs->resolve('${table:qa-demo-form}', $start));
        self::assertSame('section_14', $refs->resolve('${column:mood}', $start));
        self::assertSame(16, $refs->resolve('${action:Remind}', $start));
        self::assertSame(61, $refs->resolve('${app:a}', $start));
        self::assertSame(['section_14' => 'x'], $refs->resolve(['${column:a}' => 'x'], $start));
        self::assertSame(17, $refs->resolve('${asset:logo}', $start));
        self::assertSame(18, $refs->resolve('${folder:study}', $start));
        self::assertSame(2, $refs->resolve('${language:en-GB}', $start));
        self::assertSame(9, $refs->resolve('${lookup:actionTriggerTypes/finished}', $start));
        self::assertSame(19, $refs->resolve('${permission:admin.page.read}', $start));
        self::assertSame(21, $refs->resolve('${person:luca}', $start));
        self::assertSame('aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee', $refs->resolve('${public:luca}', $start));
        self::assertSame([21], $refs->resolve('${people:diary}', $start));
        self::assertSame(31, $refs->resolve('${job:queued:1}', $start));
        self::assertSame(41, $refs->resolve('${attention:open:1}', $start));
        self::assertSame(21, $refs->resolve('${account:admin}', $start));
        self::assertSame(51, $refs->resolve('${record:luca:qa-demo-form}', $start));
        self::assertSame('2026-11-03', $refs->resolve('${date:2}', $start));
        self::assertSame('AB12CD34', $refs->resolve('${code:available:1}', $start));
        self::assertSame(
            ['group_ids' => [11], 'note' => 'day 2026-11-03'],
            $refs->resolve(['group_ids' => ['${group:qa_demo}'], 'note' => 'day ${date:2}'], $start),
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unknown reference ${group:missing}');
        $refs->resolve('${group:missing}', $start);
    }

    public function testNamesAnUnknownReference(): void
    {
        $db = $this->createStub(Connection::class);
        $db->method('fetchOne')->willReturn(false);
        $refs = new DemoReferences($db);
        $start = new \DateTimeImmutable('2026-11-01 08:00:00', new \DateTimeZone('UTC'));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unknown reference ${page:nowhere}');
        $refs->resolve('${page:nowhere}', $start);
    }
}
