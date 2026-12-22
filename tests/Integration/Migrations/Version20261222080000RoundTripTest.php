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
 * The English defaults of translatable style fields leave (and come back on the way down).
 */
#[Group('migration')]
final class Version20261222080000RoundTripTest extends MigrationRoundTripTestCase
{
    private const VERSION = 'DoctrineMigrations\\Version20261222080000';

    public function testStyleTextDefaultsRoundTrip(): void
    {
        $this->migrate(self::VERSION);
        self::assertSame(0, $this->textDefaults());

        $this->migrate('prev');
        self::assertSame(162, $this->textDefaults());
        self::assertSame(1, $this->queryInt(
            "SELECT COUNT(*) FROM rel_fields_styles rfs INNER JOIN styles s ON s.id = rfs.id_styles "
            . "INNER JOIN fields f ON f.id = rfs.id_fields "
            . "WHERE s.name = 'form-record' AND f.name = 'btn_save_label' AND rfs.default_value = 'Save'",
        ));

        $this->migrate(self::VERSION);
        self::assertSame(0, $this->textDefaults());
        $this->migrate('latest');
        $this->assertSchemaInSync('after the style text defaults round trip');
    }

    private function textDefaults(): int
    {
        return $this->queryInt(
            'SELECT COUNT(*) FROM rel_fields_styles rfs INNER JOIN fields f ON f.id = rfs.id_fields '
            . "WHERE f.translatable = 1 AND f.id_plugins IS NULL AND rfs.default_value REGEXP '[A-Za-z]{2}'",
        );
    }
}
