<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * One submission key per opened form, unique on the record it first stored (contract C1, F754).
 *
 * Generated with `doctrine:migrations:diff` and reduced to the two statements below. Nothing is back-filled (rule 8.4).
 */
final class Version20261222151729 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add data_rows.submission_key, unique when set (C1, F754).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE data_rows ADD submission_key CHAR(36) DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX uq_data_rows_submission_key ON data_rows (submission_key)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX uq_data_rows_submission_key ON data_rows');
        $this->addSql('ALTER TABLE data_rows DROP submission_key');
    }
}
