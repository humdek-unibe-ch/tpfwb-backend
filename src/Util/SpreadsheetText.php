<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Util;

/**
 * A CSV cell a spreadsheet would run as a formula. A leading apostrophe stops
 * that. A plain number such as `-5` or `+3.2` stays as it is.
 */
final class SpreadsheetText
{
    public static function safe(string $value): string
    {
        if ($value === '' || !str_contains("=+-@\t\n\r", $value[0])) {
            return $value;
        }
        if (($value[0] === '-' || $value[0] === '+') && is_numeric($value)) {
            return $value;
        }

        return "'" . $value;
    }
}
