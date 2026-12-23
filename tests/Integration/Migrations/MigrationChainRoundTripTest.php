<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Migrations;

use App\Tests\Support\MigrationRoundTripTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Proves the whole migration chain applies cleanly from scratch, that the head
 * migration is reversible (or refuses to go down, by a recorded decision), and that the resulting schema matches the ORM
 * mapping (`doctrine:schema:validate` clean) — the canonical migration safety
 * net (plan §"Migration testing").
 *
 * Release-tier (`#[Group('migration')]`): slow + needs CREATE DATABASE.
 */
#[Group('migration')]
final class MigrationChainRoundTripTest extends MigrationRoundTripTestCase
{
    /**
     * Migrations that cannot be reverted, each by a recorded decision. A new migration does not belong here: it gets a
     * working `down()`.
     *
     * - `Version20261222090234` and `Version20261222090237` are the install root (D344): they create the schema and
     *   load the rows of a fresh install, and after the publish step other tables point at the seeded rows.
     */
    private const IRREVERSIBLE = ['Version20261222090234', 'Version20261222090237'];

    public function testFullChainMigratesAndHeadMigrationRoundTrips(): void
    {
        $this->assertChainRoundTrips(self::IRREVERSIBLE);
    }
}
