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
 * Seeded draws and the values derived from them, so a story gives the same people every time.
 */
#[When(env: 'dev')]
#[When(env: 'test')]
#[Exclude]
final class DemoDraw
{
    public static function randomizer(string $story, string $peopleKey, int $number): \Random\Randomizer
    {
        return new \Random\Randomizer(new \Random\Engine\Xoshiro256StarStar(hash('sha256', $story . ':' . $peopleKey . ':' . $number, true)));
    }

    public static function unit(\Random\Randomizer $draw): float
    {
        return $draw->getFloat(0.0, 1.0, \Random\IntervalBoundary::ClosedOpen);
    }

    /**
     * @param array<string, mixed> $weights
     */
    public static function weighted(\Random\Randomizer $draw, array $weights): string
    {
        $total = 0.0;
        foreach ($weights as $weight) {
            $total += is_numeric($weight) ? (float) $weight : 0.0;
        }
        if ($total <= 0) {
            $keys = array_keys($weights);

            return (string) ($keys[0] ?? 'en-GB');
        }
        $pick = self::unit($draw) * $total;
        $acc = 0.0;
        $last = 'en-GB';
        foreach ($weights as $name => $weight) {
            $last = (string) $name;
            $acc += is_numeric($weight) ? (float) $weight : 0.0;
            if ($pick <= $acc) {
                return $last;
            }
        }

        return $last;
    }

    public static function email(string $first, string $last, int $number): string
    {
        $ascii = static function (string $value): string {
            $map = ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'Ä' => 'ae', 'Ö' => 'oe', 'Ü' => 'ue', 'ß' => 'ss'];
            $value = strtr($value, $map);
            $converted = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
            $value = is_string($converted) ? $converted : $value;
            $value = strtolower((string) preg_replace('/[^a-zA-Z0-9]+/', '', $value));

            return $value === '' ? 'person' : $value;
        };

        return $ascii($first) . '.' . $ascii($last) . '.' . $number . '@demo.tpfwb.test';
    }

    public static function uuid(string $seed): string
    {
        $hash = md5($seed);
        $hash[12] = '4';
        $hash[16] = '8';

        return substr($hash, 0, 8) . '-' . substr($hash, 8, 4) . '-' . substr($hash, 12, 4) . '-' . substr($hash, 16, 4) . '-' . substr($hash, 20, 12);
    }
}
