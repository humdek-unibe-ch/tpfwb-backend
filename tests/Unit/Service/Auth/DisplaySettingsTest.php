<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\Service\Auth;

use App\Service\Auth\DisplaySettings;
use PHPUnit\Framework\TestCase;

/**
 * The look a person chose (D399, D401): what is stored may be old or broken, a change names only what it changes.
 */
final class DisplaySettingsTest extends TestCase
{
    public function testNothingStoredGivesTheDefaults(): void
    {
        self::assertSame(
            self::look(null, 'rail', 'ink', false, false),
            DisplaySettings::fromStored(null)->toArray()
        );
    }

    public function testAnUnknownStoredValueGivesTheDefault(): void
    {
        $stored = [
            'color_scheme' => 'sepia',
            'admin' => ['layout' => 7, 'accent' => 'pink', 'menu_collapsed' => 'yes', 'shade_branch' => true],
        ];

        self::assertSame(
            self::look(null, 'rail', 'ink', false, true),
            DisplaySettings::fromStored($stored)->toArray()
        );
    }

    public function testAPatchChangesOnlyWhatItNames(): void
    {
        $settings = DisplaySettings::fromStored(self::look('light', 'two', 'teal', true, false));

        self::assertSame(
            self::look('light', 'two', 'indigo', true, false),
            $settings->with(['admin' => ['accent' => 'indigo']])->toArray()
        );
    }

    public function testAColourSchemeLeavesTheAdminLook(): void
    {
        $settings = DisplaySettings::fromStored(self::look(null, 'rail', 'teal', false, true));

        self::assertSame(
            self::look('dark', 'rail', 'teal', false, true),
            $settings->with(['color_scheme' => 'dark'])->toArray()
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function look(?string $scheme, string $layout, string $accent, bool $collapsed, bool $shade): array
    {
        return [
            'color_scheme' => $scheme,
            'admin' => [
                'layout' => $layout,
                'accent' => $accent,
                'menu_collapsed' => $collapsed,
                'shade_branch' => $shade,
            ],
        ];
    }
}
