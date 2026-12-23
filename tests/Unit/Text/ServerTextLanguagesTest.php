<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\Text;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Every shipped server text has a German default, and both languages use the same placeholders (F738).
 */
final class ServerTextLanguagesTest extends TestCase
{
    public function testEveryServerTextHasAGermanDefault(): void
    {
        $parsed = Yaml::parseFile(dirname(__DIR__, 3) . '/config/texts/server.yaml');
        self::assertIsArray($parsed);
        self::assertIsArray($parsed['texts'] ?? null);
        $texts = $parsed['texts'];
        self::assertGreaterThanOrEqual(123, count($texts));

        foreach ($texts as $entry) {
            self::assertIsArray($entry);
            $key = is_string($entry['key'] ?? null) ? $entry['key'] : '';
            self::assertNotSame('', $key);
            self::assertIsArray($entry['defaults'] ?? null);
            $english = $entry['defaults']['en-GB'] ?? null;
            $german = $entry['defaults']['de-CH'] ?? null;
            self::assertIsString($english, $key . ' has no English default.');
            self::assertIsString($german, $key . ' has no German default.');
            self::assertNotSame('', $german, $key . ' has an empty German default.');
            self::assertSame(
                $this->placeholders($english),
                $this->placeholders($german),
                $key . ': the placeholders of en-GB and de-CH differ.',
            );
        }
    }

    /**
     * @return list<string>
     */
    private function placeholders(string $text): array
    {
        preg_match_all('/\{\{.*?\}\}/', $text, $matches);
        $names = $matches[0];
        sort($names);

        return $names;
    }
}
