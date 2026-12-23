<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * A fresh install loads every file of `db/seed/` exactly once (D344), and each file is one INSERT with one
 * row per line, so a seeded row can be read and changed in its file.
 */
final class SeedFilesTest extends TestCase
{
    public function testEverySeedFileIsLoadedOnce(): void
    {
        $root = \dirname(__DIR__, 3);
        $files = glob($root . '/db/seed/*.sql');
        self::assertIsArray($files);
        self::assertNotSame([], $files);

        $fileNames = array_map(static fn (string $file): string => basename($file, '.sql'), $files);
        sort($fileNames);

        $source = (string) file_get_contents($root . '/migrations/Version20261222090237.php');
        preg_match_all("/seedTable\\('([^']+)'\\)/", $source, $matches);
        $loaded = $matches[1];
        $sortedLoaded = $loaded;
        sort($sortedLoaded);

        self::assertSame($fileNames, $sortedLoaded);
        self::assertCount(29, $fileNames);
        self::assertSame($loaded, array_values(array_unique($loaded)));
        self::assertSame($fileNames, array_values(array_unique($fileNames)));
    }

    public function testEveryFileIsOneInsertWithOneRowPerLine(): void
    {
        $root = \dirname(__DIR__, 3);
        $files = glob($root . '/db/seed/*.sql');
        self::assertIsArray($files);
        self::assertNotSame([], $files);

        foreach ($files as $file) {
            $table = basename($file, '.sql');
            $lines = file($file, FILE_IGNORE_NEW_LINES);
            self::assertIsArray($lines, $file);
            self::assertGreaterThanOrEqual(3, \count($lines), $file);

            self::assertStringStartsWith('-- TPF Workbench seed: table ', $lines[0], $file);
            self::assertStringStartsWith('INSERT INTO `' . $table . '` (', $lines[1], $file);
            self::assertStringEndsWith(') VALUES', $lines[1], $file);

            $rows = [];
            foreach (\array_slice($lines, 2) as $line) {
                if ($line === '') {
                    continue;
                }
                self::assertStringStartsWith('(', $line, $file);
                $rows[] = $line;
            }
            self::assertNotSame([], $rows, $file);

            $last = array_pop($rows);
            self::assertIsString($last, $file);
            foreach ($rows as $row) {
                self::assertStringEndsWith('),', $row, $file);
            }
            self::assertStringEndsWith(');', $last, $file);
        }
    }
}
