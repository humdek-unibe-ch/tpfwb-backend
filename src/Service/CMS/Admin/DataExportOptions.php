<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Admin;

/**
 * Options of an admin data export. `spreadsheetSafe` applies to CSV only;
 * `withoutNames` removes the person columns of every format.
 */
final readonly class DataExportOptions
{
    public function __construct(
        public bool $spreadsheetSafe = false,
        public bool $withoutNames = false,
    ) {
    }
}
