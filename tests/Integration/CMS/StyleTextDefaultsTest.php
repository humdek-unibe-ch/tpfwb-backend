<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\CMS;

use App\Tests\Support\QaKernelTestCase;

/**
 * A style default has no language: a text default would be drawn in one language for every visitor and hide the
 * client's system text. A translatable field of a core style therefore has no default text.
 */
final class StyleTextDefaultsTest extends QaKernelTestCase
{
    public function testNoCoreStyleHasAnEnglishTextDefault(): void
    {
        $rows = $this->em->getConnection()->fetchFirstColumn(
            "SELECT CONCAT(s.name, '.', f.name, ' = ', rfs.default_value) FROM rel_fields_styles rfs "
            . 'INNER JOIN styles s ON s.id = rfs.id_styles INNER JOIN fields f ON f.id = rfs.id_fields '
            . "WHERE f.translatable = 1 AND s.id_plugins IS NULL AND f.id_plugins IS NULL AND rfs.default_value REGEXP '[A-Za-z]{2}'",
        );

        self::assertSame([], $rows, 'Give the text a system text key (config/texts) instead of a style default.');
    }
}
