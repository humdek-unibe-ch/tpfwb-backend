<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\CMS;

use App\Tests\Support\QaKernelTestCase;

/**
 * The committed style audit is a copy of the seeded catalogue, and the web builds its AI schema snapshot from it. The
 * parts that come from other repositories are not checked: CI has only this one.
 */
final class StyleAuditFreshnessTest extends QaKernelTestCase
{
    public function testTheAuditListsTheFieldsOfEveryCoreStyle(): void
    {
        $file = \dirname(__DIR__, 3) . '/docs/reference/styles/style-field-audit.generated.json';
        $audit = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($audit);
        self::assertIsArray($audit['styles'] ?? null);

        $documented = [];
        foreach ($audit['styles'] as $style => $entry) {
            self::assertIsArray($entry);
            self::assertIsArray($entry['fields'] ?? null);
            foreach ($entry['fields'] as $field => $facts) {
                self::assertIsArray($facts);
                $documented[] = json_encode([$style, $field, $facts['type'], $facts['translatable'], $facts['default']], JSON_THROW_ON_ERROR);
            }
        }

        $seeded = [];
        foreach ($this->em->getConnection()->fetchAllAssociative(
            'SELECT s.name AS style, f.name AS field, ft.name AS type, f.translatable, rfs.default_value FROM rel_fields_styles rfs '
            . 'INNER JOIN styles s ON s.id = rfs.id_styles INNER JOIN fields f ON f.id = rfs.id_fields '
            . 'LEFT JOIN field_types ft ON ft.id = f.id_field_types WHERE s.id_plugins IS NULL AND f.id_plugins IS NULL',
        ) as $row) {
            self::assertIsNumeric($row['translatable']);
            $seeded[] = json_encode([$row['style'], $row['field'], $row['type'], (int) $row['translatable'], $row['default_value']], JSON_THROW_ON_ERROR);
        }

        sort($documented);
        sort($seeded);
        self::assertSame(
            ['missing' => [], 'gone' => []],
            ['missing' => array_values(array_diff($seeded, $documented)), 'gone' => array_values(array_diff($documented, $seeded))],
            'Run "php scripts/build-style-audit.php" against a freshly installed database and commit the result.',
        );
    }
}
