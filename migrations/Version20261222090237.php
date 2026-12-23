<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

require_once __DIR__ . '/SeedFilesTrait.php';

/**
 * Rows of a fresh install, loaded from `db/seed/<table>.sql`.
 *
 * The order follows the foreign keys. System pages are seeded as drafts and
 * published by `PublishSystemPagesAfterMigrationsListener` after the run.
 */
final class Version20261222090237 extends AbstractMigration
{
    use SeedFilesTrait;

    public function getDescription(): string
    {
        return 'Rows of a fresh install (db/seed).';
    }

    public function up(Schema $schema): void
    {
        $this->seedTable('api_routes');
        $this->seedTable('field_types');
        $this->seedTable('groups');
        $this->seedTable('languages');
        $this->seedTable('lookups');
        $this->seedTable('page_types');
        $this->seedTable('permissions');
        $this->seedTable('plugin_sources');
        $this->seedTable('roles');
        $this->seedTable('style_groups');
        $this->seedTable('fields');
        $this->seedTable('navigation_menus');
        $this->seedTable('pages');
        $this->seedTable('rel_api_routes_permissions');
        $this->seedTable('rel_permissions_roles');
        $this->seedTable('styles');
        $this->seedTable('texts');
        $this->seedTable('navigation_menu_items');
        $this->seedTable('navigation_settings');
        $this->seedTable('page_acl_groups');
        $this->seedTable('page_properties');
        $this->seedTable('page_routes');
        $this->seedTable('rel_fields_page_types');
        $this->seedTable('rel_fields_styles');
        $this->seedTable('rel_styles_allowed_relationships');
        $this->seedTable('sections');
        $this->seedTable('rel_pages_sections');
        $this->seedTable('rel_sections_hierarchy');
        $this->seedTable('section_properties');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('The install root is irreversible: create a new database instead.');
    }
}
