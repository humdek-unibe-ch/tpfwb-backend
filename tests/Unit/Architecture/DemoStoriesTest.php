<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\Architecture;

use App\Command\Demo\DemoStory;
use JWadhams\JsonLogic;
use PHPUnit\Framework\TestCase;

/**
 * The committed demo stories stay readable, name only routes of the catalogue,
 * use made-up addresses and JSON Logic conditions, so a renamed route or a
 * condition that decides nothing fails a fast test.
 */
final class DemoStoriesTest extends TestCase
{
    public function testEveryStoryIsReadable(): void
    {
        $files = $this->storyFiles();
        self::assertNotSame([], $files);

        foreach ($files as $file) {
            $story = DemoStory::fromFile($file);
            self::assertNotSame('', $story->name(), $file);
        }
    }

    public function testEveryRequestNamesAKnownRoute(): void
    {
        $known = $this->knownRoutes();
        self::assertNotSame([], $known);

        foreach ($this->storyFiles() as $file) {
            $story = DemoStory::fromFile($file);
            foreach (['setup' => $story->setup(), 'events' => $story->events()] as $list => $rows) {
                foreach ($rows as $i => $row) {
                    if ($this->isClockOrStaff($row)) {
                        continue;
                    }
                    $method = is_string($row['method'] ?? null) ? strtoupper($row['method']) : '';
                    $path = is_string($row['path'] ?? null) ? $row['path'] : '';
                    self::assertNotSame('', $method, $file . ' ' . $list . ' ' . $i . ' needs a method');
                    self::assertNotSame('', $path, $file . ' ' . $list . ' ' . $i . ' needs a path');
                    $normalized = $this->normalizeStoryPath($path);
                    self::assertTrue(
                        $this->routeExists($method, $normalized, $known),
                        $file . ' ' . $method . ' ' . $path . ' is not a known route',
                    );
                }
            }
        }
    }

    public function testEveryAddressIsAMadeUpOne(): void
    {
        $root = $this->demoRoot();
        $found = 0;
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
        );
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || !$file->isFile()) {
                continue;
            }
            $raw = file_get_contents($file->getPathname());
            self::assertNotFalse($raw, $file->getPathname());
            if (preg_match_all('/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/', $raw, $matches) < 1) {
                continue;
            }
            foreach ($matches[0] as $address) {
                if ($address === 'not-an-address') {
                    continue;
                }
                ++$found;
                self::assertTrue(
                    str_ends_with(strtolower($address), '.test'),
                    $file->getPathname() . ' has address ' . $address,
                );
            }
        }
        self::assertGreaterThan(0, $found);
    }

    /**
     * An object that is not JSON Logic counts as true and shows its section to everybody.
     */
    public function testEveryConditionIsJsonLogic(): void
    {
        $checked = 0;
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->demoRoot() . '/bundles', \FilesystemIterator::SKIP_DOTS),
        );
        $files = $this->storyFiles();
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'json') {
                $files[] = $file->getPathname();
            }
        }
        foreach ($files as $file) {
            foreach ($this->conditionsIn($this->json($file)) as $condition) {
                ++$checked;
                $decoded = json_decode((string) preg_replace('/\$\{[^}]+\}/', '1', $condition), true);
                self::assertIsArray($decoded, $file . ' ' . $condition);
                self::assertFalse(array_is_list($decoded), $file . ' ' . $condition);
                self::assertCount(1, $decoded, $file . ' ' . $condition);
            }
        }
        self::assertGreaterThanOrEqual(5, $checked);
    }

    public function testTheInfoPageConditionsDecide(): void
    {
        $bundle = $this->json($this->demoRoot() . '/bundles/diary.bundle.json');

        $language = $this->conditionOf('diary-info-lang', $bundle);
        self::assertTrue(JsonLogic::apply($language, ['language' => 2]));
        self::assertFalse(JsonLogic::apply($language, ['language' => 1]));

        $pilot = $this->conditionOf('diary-info-pilot', $bundle);
        self::assertTrue($this->holdsForAGroup($pilot, ['diary-pilot']));
        self::assertFalse($this->holdsForAGroup($pilot, ['diary-participants']));
    }

    /**
     * ConditionService reads "in" on a list as "one of", which the plain
     * library does not, so each group of the person is asked for on its own.
     *
     * @param array<mixed, mixed> $condition
     * @param list<string>        $groups
     */
    private function holdsForAGroup(array $condition, array $groups): bool
    {
        foreach ($groups as $group) {
            if (JsonLogic::apply($condition, ['user_group' => $group]) === true) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function conditionsIn(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $found = [];
        foreach ($value as $key => $item) {
            if ($key === 'condition' && is_string($item) && $item !== '') {
                $found[] = $item;
            }
            array_push($found, ...$this->conditionsIn($item));
        }

        return $found;
    }

    /**
     * @return array<mixed, mixed>
     */
    private function conditionOf(string $sectionName, mixed $bundle): array
    {
        $section = $this->sectionIn($sectionName, $bundle);
        self::assertIsArray($section, $sectionName);
        $conditions = $this->conditionsIn($section['properties'] ?? null);
        self::assertCount(1, $conditions, $sectionName);
        $decoded = json_decode($conditions[0], true);
        self::assertIsArray($decoded, $sectionName);

        return $decoded;
    }

    /**
     * @return array<mixed, mixed>|null
     */
    private function sectionIn(string $sectionName, mixed $value): ?array
    {
        if (!is_array($value)) {
            return null;
        }
        if (($value['section_name'] ?? null) === $sectionName) {
            return $value;
        }
        foreach ($value as $item) {
            $found = $this->sectionIn($sectionName, $item);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    private function json(string $file): mixed
    {
        $raw = file_get_contents($file);
        self::assertNotFalse($raw, $file);

        return json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @return list<string>
     */
    private function storyFiles(): array
    {
        $files = glob($this->demoRoot() . '/stories/*.json');
        self::assertIsArray($files);
        sort($files);

        return $files;
    }

    private function demoRoot(): string
    {
        return \dirname(__DIR__, 3) . '/db/demo';
    }

    /**
     * @return list<array{0: string, 1: string}>
     */
    private function knownRoutes(): array
    {
        $path = \dirname(__DIR__, 3) . '/docs/reference/access/api-routes.json';
        $raw = file_get_contents($path);
        self::assertNotFalse($raw, $path);
        $decoded = json_decode($raw, true);
        self::assertIsArray($decoded);
        $routes = $decoded['routes'] ?? null;
        self::assertIsArray($routes);

        $known = [];
        foreach ($routes as $route) {
            if (!is_array($route) || !is_string($route['path'] ?? null) || !is_array($route['methods'] ?? null)) {
                continue;
            }
            $pattern = $this->normalizeCatalogPath($route['path']);
            foreach ($route['methods'] as $method) {
                if (is_string($method) && $method !== '') {
                    $known[] = [strtoupper($method), $pattern];
                }
            }
        }

        return $known;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function isClockOrStaff(array $row): bool
    {
        return ($row['make_staff'] ?? false) === true
            || array_key_exists('advance', $row)
            || array_key_exists('reset', $row);
    }

    private function normalizeStoryPath(string $path): string
    {
        $cut = strpos($path, '?');
        if ($cut !== false) {
            $path = substr($path, 0, $cut);
        }

        return (string) preg_replace('/\$\{[^}]+\}/', '{…}', $path);
    }

    private function normalizeCatalogPath(string $path): string
    {
        return (string) preg_replace('/\{[^}]+\}/', '{…}', $path);
    }

    /**
     * @param list<array{0: string, 1: string}> $known
     */
    private function routeExists(string $method, string $storyPath, array $known): bool
    {
        foreach ($known as [$knownMethod, $pattern]) {
            if ($knownMethod === $method && $this->pathMatches($storyPath, $pattern)) {
                return true;
            }
        }

        return false;
    }

    private function pathMatches(string $storyPath, string $pattern): bool
    {
        $story = explode('/', trim($storyPath, '/'));
        $route = explode('/', trim($pattern, '/'));
        if (\count($story) !== \count($route)) {
            return false;
        }
        foreach ($story as $i => $segment) {
            $want = $route[$i];
            if ($want === $segment || $want === '{…}') {
                continue;
            }

            return false;
        }

        return true;
    }
}
