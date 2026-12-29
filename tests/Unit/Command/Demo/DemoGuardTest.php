<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\Command\Demo;

use App\Command\Demo\DemoGuard;
use PHPUnit\Framework\TestCase;

final class DemoGuardTest extends TestCase
{
    public function testRefusalSentencesAndAFreshInstall(): void
    {
        self::assertSame(
            'Demo data is only written to a database on this computer.',
            DemoGuard::refusal('db.example.test', 'null://null', 1, 0, 0, 'dev'),
        );
        self::assertSame(
            'The fill must not send mail. Start it through demo-data.py.',
            DemoGuard::refusal('127.0.0.1', 'smtp://localhost:1025', 1, 0, 0, 'dev'),
        );
        self::assertSame(
            'The fill needs a fresh database. Start it through demo-data.py.',
            DemoGuard::refusal('127.0.0.1', 'null://null', 2, 0, 0, 'dev'),
        );
        self::assertSame(
            'The fill needs a fresh database. Start it through demo-data.py.',
            DemoGuard::refusal('localhost', 'null://null', 1, 1, 0, 'dev'),
        );
        self::assertSame(
            'The fill needs a fresh database. Start it through demo-data.py.',
            DemoGuard::refusal('127.0.0.1', 'null://null', 1, 0, 1, 'dev'),
        );
        self::assertNull(DemoGuard::refusal('127.0.0.1', 'null://null', 1, 0, 0, 'dev'));
        self::assertNull(DemoGuard::refusal('localhost', 'null://null', 0, 9, 9, 'test'));
        self::assertSame(
            'The fill needs a fresh database. Start it through demo-data.py.',
            DemoGuard::refusal('127.0.0.1', 'null://null', 1, 0, 0, 'test'),
        );
    }
}
