<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Text;

use App\Tests\Support\QaKernelTestCase;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The committed system text list matches the catalogue (F699). CI runs it with
 * the `security` group.
 */
#[Group('security')]
final class SystemTextsExportFreshnessTest extends QaKernelTestCase
{
    public function testCommittedSystemTextListIsFresh(): void
    {
        self::assertNotNull(self::$kernel);
        $tester = new CommandTester((new Application(self::$kernel))->find('app:texts:export'));
        $tester->execute(['--check' => true]);
        self::assertSame(0, $tester->getStatusCode(), 'docs/reference/system-texts.json is stale. Run "php bin/console app:texts:export" and commit the result.');
    }
}
