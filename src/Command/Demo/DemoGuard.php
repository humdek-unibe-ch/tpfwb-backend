<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Command\Demo;

use Symfony\Component\DependencyInjection\Attribute\When;

/**
 * The fill refuses a remote host, a real mailer and a database that is not empty.
 */
#[When(env: 'dev')]
#[When(env: 'test')]
final class DemoGuard
{
    public static function refusal(
        string $host,
        string $mailer,
        int $users,
        int $dataTables,
        int $actions,
        string $environment,
    ): ?string {
        if ($host !== '127.0.0.1' && $host !== 'localhost') {
            return 'Demo data is only written to a database on this computer.';
        }
        if (!str_starts_with($mailer, 'null://')) {
            return 'The fill must not send mail. Start it through demo-data.py.';
        }
        if ($environment === 'test') {
            if ($users > 0) {
                return 'The fill needs a fresh database. Start it through demo-data.py.';
            }

            return null;
        }
        if ($users !== 1 || $dataTables !== 0 || $actions !== 0) {
            return 'The fill needs a fresh database. Start it through demo-data.py.';
        }

        return null;
    }
}
