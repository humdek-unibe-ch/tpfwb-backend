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
 * The schema of TPF Workbench: every table, key and foreign key of a fresh install.
 *
 * Written from the tables MySQL held after the 193 migrations before release 0.1.0 (task
 * `2026-12-22-migration-squash`), because Doctrine's own generators lose the generated `*_live` columns, the
 * foreign key names and `messenger_messages`. The rows follow in `Version20261222090237`.
 * This is the install root: it does not go down. A later change is a new migration.
 */
final class Version20261222090234 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Schema of a fresh install.';
    }

    public function up(Schema $schema): void
    {
        // Hard guard: this migration is the install root. If the database
        // already has any of our canonical tables, bail out instead of
        // silently doing nothing. The seed migration `Version20261222090237`
        // runs after this one and depends on a clean schema being in place.
        $this->abortIf(
            $this->connection->createSchemaManager()->tablesExist(['pages']),
            'Refusing to re-create canonical baseline: schema already exists. Drop the database and re-run if a clean install is intended.'
        );

        // ============================================================
        // 0) Convert Doctrine migrations bookkeeping table to InnoDB.
        //    Doctrine Migrations creates `doctrine_migration_versions`
        //    with the default storage engine (MyISAM on MySQL), which is
        //    inconsistent with the rest of our InnoDB/FK-oriented schema
        //    (see AGENTS.md). It exists by the time this baseline runs.
        // ============================================================
        $this->addSql('ALTER TABLE `doctrine_migration_versions` ENGINE=InnoDB');

        $this->addSql(<<<'SQL'
            CREATE TABLE `action_assignments` (
                `id` int NOT NULL AUTO_INCREMENT,
                `block_keys` json NOT NULL,
                `method` varchar(24) NOT NULL,
                `random_elements` int NOT NULL DEFAULT '1',
                `sequence` varchar(8) NOT NULL,
                `position` int DEFAULT NULL,
                `inputs` json NOT NULL,
                `action_ref` varchar(191) NOT NULL,
                `algorithm` varchar(32) NOT NULL,
                `assigned_at` datetime NOT NULL,
                `id_actions` int NOT NULL,
                `id_users` int NOT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_action_assignments_id_actions_id_users` (`id_actions`,`id_users`),
                KEY `idx_action_assignments_id_actions` (`id_actions`),
                KEY `idx_action_assignments_id_users` (`id_users`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `action_random_sequences` (
                `id` int NOT NULL AUTO_INCREMENT,
                `sequence` varchar(8) NOT NULL,
                `position` int NOT NULL DEFAULT '0',
                `id_actions` int NOT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_action_random_sequences_id_actions_sequence` (`id_actions`,`sequence`),
                KEY `idx_action_random_sequences_id_actions` (`id_actions`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `action_randomization_counts` (
                `id` int NOT NULL AUTO_INCREMENT,
                `block_key` varchar(32) NOT NULL,
                `picked_count` int NOT NULL DEFAULT '0',
                `id_actions` int NOT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_action_randomization_counts_id_actions_block_key` (`id_actions`,`block_key`),
                KEY `idx_action_randomization_counts_id_actions` (`id_actions`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `action_trigger_logs` (
                `id` int NOT NULL AUTO_INCREMENT,
                `action_ref` varchar(191) NOT NULL,
                `record_ref` varchar(191) DEFAULT NULL,
                `trigger_type` varchar(32) NOT NULL,
                `occurred_at` datetime NOT NULL,
                `outcome` json NOT NULL,
                `id_scheduled_jobs` int DEFAULT NULL,
                `id_actions` int NOT NULL,
                `id_users` int DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_action_trigger_logs_id_scheduled_jobs_id_actions` (`id_scheduled_jobs`,`id_actions`),
                KEY `idx_action_trigger_logs_id_actions` (`id_actions`),
                KEY `idx_action_trigger_logs_id_users` (`id_users`),
                KEY `idx_action_trigger_logs_record_ref` (`record_ref`),
                KEY `idx_action_trigger_logs_occurred_at` (`occurred_at`),
                KEY `idx_action_trigger_logs_id_scheduled_jobs` (`id_scheduled_jobs`),
                KEY `idx_action_trigger_logs_id_actions_id_users_occurred_at` (`id_actions`,`id_users`,`occurred_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `actions` (
                `id` int NOT NULL AUTO_INCREMENT,
                `name` varchar(200) NOT NULL,
                `id_action_trigger_types` int NOT NULL,
                `config` longtext,
                `id_data_tables` int DEFAULT NULL,
                `deleted_at` datetime DEFAULT NULL,
                `id_deleted_by_users` int DEFAULT NULL,
                `trigger_config` json DEFAULT NULL,
                `random_seed` varchar(32) DEFAULT NULL,
                `paused_at` datetime DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `idx_actions_id_action_trigger_types` (`id_action_trigger_types`),
                KEY `idx_actions_id_data_tables` (`id_data_tables`),
                KEY `idx_actions_id_deleted_by_users` (`id_deleted_by_users`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `activity_events` (
                `id` bigint NOT NULL AUTO_INCREMENT,
                `client_event_id` char(36) NOT NULL,
                `session_id` char(36) NOT NULL,
                `kind` varchar(16) NOT NULL,
                `client_type` varchar(16) NOT NULL,
                `client_version` varchar(32) DEFAULT NULL,
                `page_ref` varchar(191) NOT NULL,
                `id_sections` int DEFAULT NULL,
                `started_at` datetime(3) NOT NULL,
                `ended_at` datetime(3) DEFAULT NULL,
                `visible_ms` int DEFAULT NULL,
                `is_test` tinyint NOT NULL,
                `id_scheduled_jobs` int DEFAULT NULL,
                `created_at` datetime NOT NULL,
                `id_users` int NOT NULL,
                `id_pages` int NOT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_activity_events_client` (`id_users`,`client_event_id`),
                KEY `IDX_1F1B74AFA06E4D9` (`id_users`),
                KEY `IDX_1F1B74ACEF1A445` (`id_pages`),
                KEY `idx_activity_events_user_time` (`id_users`,`started_at`),
                KEY `idx_activity_events_page_time` (`id_pages`,`started_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `api_request_logs` (
                `id` int NOT NULL AUTO_INCREMENT,
                `route_name` varchar(255) DEFAULT NULL,
                `path` varchar(255) NOT NULL,
                `method` varchar(10) NOT NULL,
                `status_code` int NOT NULL,
                `id_users` int DEFAULT NULL,
                `ip_address` varchar(45) DEFAULT NULL,
                `request_time` datetime NOT NULL,
                `response_time` datetime NOT NULL,
                `duration_ms` int NOT NULL,
                `request_params` longtext,
                `request_headers` longtext,
                `response_data` longtext,
                `error_message` longtext,
                PRIMARY KEY (`id`),
                KEY `idx_api_request_logs_id_users` (`id_users`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `api_routes` (
                `id` int NOT NULL AUTO_INCREMENT,
                `route_name` varchar(100) NOT NULL,
                `version` varchar(10) NOT NULL DEFAULT 'v1',
                `path` varchar(255) NOT NULL,
                `controller` varchar(255) NOT NULL,
                `methods` varchar(50) NOT NULL,
                `requirements` json DEFAULT NULL,
                `params` json DEFAULT NULL COMMENT 'Expected parameters: name → {in: body|query, required: bool}',
                `id_plugins` int DEFAULT NULL,
                `is_public` tinyint(1) NOT NULL DEFAULT '0',
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_api_routes_route_name_version` (`route_name`,`version`),
                UNIQUE KEY `uq_api_routes_version_path_methods` (`version`,`path`,`methods`),
                KEY `idx_api_routes_id_plugins` (`id_plugins`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `assets` (
                `id` int NOT NULL AUTO_INCREMENT,
                `id_asset_types` int NOT NULL,
                `uuid` varchar(36) NOT NULL,
                `name` varchar(255) DEFAULT NULL,
                `mime_type` varchar(150) DEFAULT NULL,
                `size` int DEFAULT NULL,
                `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `id_assets_folders` int DEFAULT NULL,
                `extension` varchar(20) DEFAULT NULL,
                `content_hash` char(64) DEFAULT NULL,
                `deleted_at` datetime DEFAULT NULL,
                `id_deleted_by_users` int DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_assets_uuid` (`uuid`),
                KEY `idx_assets_id_asset_types` (`id_asset_types`),
                KEY `IDX_79D17D8E51B7E443` (`id_assets_folders`),
                KEY `idx_assets_content_hash` (`content_hash`),
                KEY `idx_assets_id_deleted_by_users` (`id_deleted_by_users`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `assets_folders` (
                `id` int NOT NULL AUTO_INCREMENT,
                `name` varchar(100) NOT NULL,
                `id_parent` int DEFAULT NULL,
                `deleted_at` datetime DEFAULT NULL,
                `id_deleted_by_users` int DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `idx_assets_folders_id_parent` (`id_parent`),
                KEY `idx_assets_folders_id_deleted_by_users` (`id_deleted_by_users`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `attention_items` (
                `id` int NOT NULL AUTO_INCREMENT,
                `kind` varchar(32) NOT NULL,
                `action_ref` varchar(191) DEFAULT NULL,
                `record_ref` varchar(191) DEFAULT NULL,
                `detail` json NOT NULL,
                `created_at` datetime NOT NULL,
                `open_key` varchar(191) DEFAULT NULL,
                `resolved_at` datetime DEFAULT NULL,
                `resolution` varchar(8) DEFAULT NULL,
                `note` longtext,
                `id_actions` int DEFAULT NULL,
                `id_users` int DEFAULT NULL,
                `id_scheduled_jobs` int DEFAULT NULL,
                `id_resolved_by_users` int DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_attention_items_open_key` (`open_key`),
                KEY `idx_attention_items_kind` (`kind`),
                KEY `idx_attention_items_id_actions` (`id_actions`),
                KEY `idx_attention_items_id_users` (`id_users`),
                KEY `idx_attention_items_id_scheduled_jobs` (`id_scheduled_jobs`),
                KEY `idx_attention_items_id_resolved_by_users` (`id_resolved_by_users`),
                KEY `idx_attention_items_resolved_at` (`resolved_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `cms_apps` (
                `id` int NOT NULL AUTO_INCREMENT,
                `name` varchar(150) NOT NULL,
                `slug` varchar(100) NOT NULL,
                `description` longtext,
                `created_at` datetime NOT NULL,
                `updated_at` datetime DEFAULT NULL,
                `id_form_section` int DEFAULT NULL,
                `id_cms_list_page` int DEFAULT NULL,
                `id_cms_detail_page` int DEFAULT NULL,
                `id_public_list_page` int DEFAULT NULL,
                `id_public_detail_page` int DEFAULT NULL,
                `deleted_at` datetime DEFAULT NULL,
                `id_deleted_by_users` int DEFAULT NULL,
                `slug_live` varchar(100) GENERATED ALWAYS AS (if((`deleted_at` is null),`slug`,NULL)) STORED,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_cms_apps_slug_live` (`slug_live`),
                KEY `idx_cms_apps_id_form_section` (`id_form_section`),
                KEY `idx_cms_apps_id_cms_list_page` (`id_cms_list_page`),
                KEY `idx_cms_apps_id_cms_detail_page` (`id_cms_detail_page`),
                KEY `idx_cms_apps_id_public_list_page` (`id_public_list_page`),
                KEY `idx_cms_apps_id_public_detail_page` (`id_public_detail_page`),
                KEY `idx_cms_apps_id_deleted_by_users` (`id_deleted_by_users`),
                KEY `idx_cms_apps_slug` (`slug`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `data_access_audits` (
                `id` int NOT NULL AUTO_INCREMENT,
                `id_users` int DEFAULT NULL,
                `id_resource_types` int NOT NULL,
                `resource_id` int NOT NULL,
                `id_audit_actions` int NOT NULL,
                `id_permission_results` int NOT NULL,
                `crud_permission` smallint unsigned DEFAULT NULL,
                `http_method` varchar(10) DEFAULT NULL,
                `request_body_hash` varchar(64) DEFAULT NULL,
                `ip_address` varchar(45) DEFAULT NULL,
                `user_agent` longtext,
                `request_uri` longtext,
                `notes` longtext,
                `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `record_ref` varchar(191) DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `idx_data_access_audits_id_users` (`id_users`),
                KEY `idx_data_access_audits_id_resource_types` (`id_resource_types`),
                KEY `idx_data_access_audits_resource_id` (`resource_id`),
                KEY `idx_data_access_audits_id_audit_actions` (`id_audit_actions`),
                KEY `idx_data_access_audits_id_permission_results` (`id_permission_results`),
                KEY `idx_data_access_audits_created_at` (`created_at`),
                KEY `idx_data_access_audits_http_method` (`http_method`),
                KEY `idx_data_access_audits_request_body_hash` (`request_body_hash`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `data_cells` (
                `id` bigint unsigned NOT NULL AUTO_INCREMENT,
                `id_data_rows` int NOT NULL,
                `id_data_cols` int NOT NULL,
                `value` longtext NOT NULL,
                `id_languages` int DEFAULT NULL,
                `language_key` int GENERATED ALWAYS AS (coalesce(`id_languages`,0)) VIRTUAL NOT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_data_cells_row_col_language` (`id_data_rows`,`id_data_cols`,`language_key`),
                KEY `idx_data_cells_id_data_cols` (`id_data_cols`),
                KEY `idx_data_cells_id_languages` (`id_languages`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `data_cols` (
                `id` int NOT NULL AUTO_INCREMENT,
                `field_key` varchar(255) DEFAULT NULL,
                `id_data_tables` int DEFAULT NULL,
                `display_name` varchar(255) DEFAULT NULL,
                `id_display_name_source` int DEFAULT NULL,
                `id_value_type` int DEFAULT NULL,
                `deleted_at` datetime DEFAULT NULL,
                `id_deleted_by_users` int DEFAULT NULL,
                `field_key_live` varchar(255) GENERATED ALWAYS AS (if((`deleted_at` is null),`field_key`,NULL)) STORED,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_data_cols_id_data_tables_field_key_live` (`id_data_tables`,`field_key_live`),
                KEY `idx_data_cols_id_data_tables` (`id_data_tables`),
                KEY `IDX_F057C423BE6458B2` (`id_display_name_source`),
                KEY `IDX_F057C42380BB8C27` (`id_value_type`),
                KEY `idx_data_cols_id_deleted_by_users` (`id_deleted_by_users`),
                KEY `idx_data_cols_id_data_tables_field_key` (`id_data_tables`,`field_key`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `data_rows` (
                `id` int NOT NULL AUTO_INCREMENT,
                `id_data_tables` int DEFAULT NULL,
                `timestamp` datetime NOT NULL,
                `id_users` int DEFAULT NULL,
                `id_action_trigger_types` int DEFAULT NULL,
                `version` int NOT NULL DEFAULT '1',
                `content_ref` varchar(191) DEFAULT NULL,
                `deleted_at` datetime DEFAULT NULL,
                `id_deleted_by_users` int DEFAULT NULL,
                `page_ref` varchar(191) DEFAULT NULL,
                `excluded_at` datetime DEFAULT NULL,
                `excluded_reason` longtext,
                `id_excluded_by_users` int DEFAULT NULL,
                `public_id` char(36) NOT NULL,
                `prompt_ref` varchar(191) DEFAULT NULL,
                `submission_key` char(36) DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_data_rows_public_id` (`public_id`),
                UNIQUE KEY `uq_data_rows_submission_key` (`submission_key`),
                KEY `idx_data_rows_id_data_tables` (`id_data_tables`),
                KEY `idx_data_rows_id_users` (`id_users`),
                KEY `idx_data_rows_id_deleted_by_users` (`id_deleted_by_users`),
                KEY `idx_data_rows_table_timestamp` (`id_data_tables`,`timestamp`,`id`,`deleted_at`),
                KEY `idx_data_rows_table_user_timestamp` (`id_data_tables`,`id_users`,`timestamp`,`id`,`deleted_at`),
                KEY `idx_data_rows_id_excluded_by_users` (`id_excluded_by_users`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `data_tables` (
                `id` int NOT NULL AUTO_INCREMENT,
                `name` varchar(100) NOT NULL,
                `timestamp` datetime NOT NULL,
                `display_name` varchar(1000) DEFAULT NULL,
                `id_plugins` int DEFAULT NULL,
                `id_display_name_source` int DEFAULT NULL,
                `deleted_at` datetime DEFAULT NULL,
                `id_deleted_by_users` int DEFAULT NULL,
                `name_live` varchar(100) GENERATED ALWAYS AS (if((`deleted_at` is null),`name`,NULL)) STORED,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_data_tables_name_live` (`name_live`),
                KEY `idx_data_tables_id_plugins` (`id_plugins`),
                KEY `IDX_E4B93338BE6458B2` (`id_display_name_source`),
                KEY `idx_data_tables_id_deleted_by_users` (`id_deleted_by_users`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `devices` (
                `id` int NOT NULL AUTO_INCREMENT,
                `app_id` varchar(191) NOT NULL,
                `platform` varchar(16) NOT NULL,
                `token` varchar(512) NOT NULL,
                `device_name` varchar(191) DEFAULT NULL,
                `os_version` varchar(64) DEFAULT NULL,
                `app_version` varchar(32) DEFAULT NULL,
                `created_at` datetime NOT NULL,
                `last_seen_at` datetime NOT NULL,
                `id_users` int NOT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_devices_token` (`token`),
                KEY `idx_devices_user` (`id_users`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `field_types` (
                `id` int NOT NULL AUTO_INCREMENT,
                `name` varchar(100) NOT NULL,
                `position` int NOT NULL,
                `id_plugins` int DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_field_types_name` (`name`),
                KEY `idx_field_types_id_plugins` (`id_plugins`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `fields` (
                `id` int NOT NULL AUTO_INCREMENT,
                `name` varchar(100) NOT NULL,
                `id_field_types` int NOT NULL,
                `translatable` tinyint NOT NULL,
                `config` json DEFAULT NULL,
                `id_plugins` int DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_fields_name` (`name`),
                KEY `idx_fields_id_field_types` (`id_field_types`),
                KEY `idx_fields_id_plugins` (`id_plugins`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `firebase_apps` (
                `id` int NOT NULL AUTO_INCREMENT,
                `app_id` varchar(191) NOT NULL,
                `label` varchar(191) NOT NULL,
                `project_id` varchar(191) NOT NULL,
                `service_account` longtext NOT NULL,
                `key_hint` varchar(8) DEFAULT NULL,
                `created_at` datetime NOT NULL,
                `updated_at` datetime NOT NULL,
                `deleted_at` datetime DEFAULT NULL,
                `id_deleted_by_users` int DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `idx_firebase_apps_id_deleted_by_users` (`id_deleted_by_users`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `groups` (
                `id` int NOT NULL AUTO_INCREMENT,
                `name` varchar(100) NOT NULL,
                `description` varchar(250) NOT NULL,
                `requires_2fa` tinyint(1) NOT NULL,
                `add_to_new_pages` tinyint NOT NULL DEFAULT '0',
                `acl_version` varchar(36) DEFAULT NULL,
                `deleted_at` datetime DEFAULT NULL,
                `id_deleted_by_users` int DEFAULT NULL,
                `track_activity` tinyint NOT NULL DEFAULT '0',
                PRIMARY KEY (`id`),
                KEY `idx_groups_id_deleted_by_users` (`id_deleted_by_users`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `languages` (
                `id` int NOT NULL AUTO_INCREMENT,
                `locale` varchar(5) NOT NULL,
                `language` varchar(100) NOT NULL,
                `csv_separator` varchar(1) NOT NULL,
                `deleted_at` datetime DEFAULT NULL,
                `id_deleted_by_users` int DEFAULT NULL,
                `locale_live` varchar(5) GENERATED ALWAYS AS (if((`deleted_at` is null),`locale`,NULL)) STORED,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_languages_locale_live` (`locale_live`),
                KEY `idx_languages_id_deleted_by_users` (`id_deleted_by_users`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `lookups` (
                `id` int NOT NULL AUTO_INCREMENT,
                `type_code` varchar(100) NOT NULL,
                `lookup_code` varchar(100) DEFAULT NULL,
                `lookup_value` varchar(200) DEFAULT NULL,
                `lookup_description` varchar(500) DEFAULT NULL,
                `id_plugins` int DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_lookups_type_code_lookup_code` (`type_code`,`lookup_code`),
                KEY `idx_lookups_id_plugins` (`id_plugins`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        // The plugin worker may start before this migration and create its queue table itself (`auto_setup=true`,
        // `config/packages/messenger.yaml`). A plain CREATE TABLE loses that race on a fresh install (F800).
        $this->addSql(<<<'SQL'
            CREATE TABLE IF NOT EXISTS `messenger_messages` (
                `id` bigint NOT NULL AUTO_INCREMENT,
                `body` longtext NOT NULL,
                `headers` longtext NOT NULL,
                `queue_name` varchar(190) NOT NULL,
                `created_at` datetime NOT NULL,
                `available_at` datetime NOT NULL,
                `delivered_at` datetime DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `IDX_75EA56E0FB7336F0E3BD61CE16BA31DBBF396750` (`queue_name`,`available_at`,`delivered_at`,`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `navigation_menu_items` (
                `id` int NOT NULL AUTO_INCREMENT,
                `external_url` varchar(500) DEFAULT NULL,
                `icon` varchar(100) DEFAULT NULL,
                `mobile_icon` varchar(100) DEFAULT NULL,
                `position` int NOT NULL,
                `layer` varchar(16) DEFAULT NULL,
                `show_pager` tinyint DEFAULT NULL,
                `is_active` tinyint NOT NULL DEFAULT '1',
                `id_navigation_menus` int NOT NULL,
                `id_parent_item` int DEFAULT NULL,
                `id_item_type` int NOT NULL,
                `id_pages` int DEFAULT NULL,
                `id_children_nav` int DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `idx_navigation_menu_items_id_item_type` (`id_item_type`),
                KEY `idx_navigation_menu_items_id_children_nav` (`id_children_nav`),
                KEY `idx_navigation_menu_items_id_navigation_menus` (`id_navigation_menus`),
                KEY `idx_navigation_menu_items_id_parent_item` (`id_parent_item`),
                KEY `idx_navigation_menu_items_id_pages` (`id_pages`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `navigation_menus` (
                `id` int NOT NULL AUTO_INCREMENT,
                `max_depth` int DEFAULT NULL,
                `item_limit` int DEFAULT NULL,
                `show_breadcrumbs` tinyint NOT NULL DEFAULT '1',
                `show_pager` tinyint NOT NULL DEFAULT '1',
                `is_system` tinyint NOT NULL DEFAULT '1',
                `id_navigation_menu_key` int NOT NULL,
                `id_platform` int NOT NULL,
                `id_surface` int NOT NULL,
                `id_preset` int DEFAULT NULL,
                `id_children_nav` int DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_navigation_menus_id_navigation_menu_key` (`id_navigation_menu_key`),
                KEY `idx_navigation_menus_id_platform` (`id_platform`),
                KEY `idx_navigation_menus_id_surface` (`id_surface`),
                KEY `idx_navigation_menus_id_preset` (`id_preset`),
                KEY `idx_navigation_menus_id_children_nav` (`id_children_nav`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `navigation_settings` (
                `id` int NOT NULL,
                `web_header_search_min_chars` int NOT NULL DEFAULT '2',
                `web_header_search_result_limit` int NOT NULL DEFAULT '8',
                `logo_asset_path` varchar(500) DEFAULT NULL,
                `logo_size` varchar(8) NOT NULL DEFAULT 'md',
                `logo_variant` varchar(16) NOT NULL DEFAULT 'logo-and-name',
                `id_web_header_search_mode` int NOT NULL,
                `id_search_default_visibility` int NOT NULL,
                `id_search_field_policy` int NOT NULL,
                `id_web_guest_start_page` int DEFAULT NULL,
                `id_web_user_start_page` int DEFAULT NULL,
                `id_web_user_start_mode` int NOT NULL,
                `id_mobile_guest_start_page` int DEFAULT NULL,
                `id_mobile_user_start_page` int DEFAULT NULL,
                `id_mobile_user_start_mode` int NOT NULL,
                `id_mobile_start_page_source` int NOT NULL,
                `id_route_sync_old_route_policy` int NOT NULL,
                `id_logo_link_page` int DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `idx_navigation_settings_id_web_header_search_mode` (`id_web_header_search_mode`),
                KEY `idx_navigation_settings_id_search_default_visibility` (`id_search_default_visibility`),
                KEY `idx_navigation_settings_id_search_field_policy` (`id_search_field_policy`),
                KEY `idx_navigation_settings_id_web_guest_start_page` (`id_web_guest_start_page`),
                KEY `idx_navigation_settings_id_web_user_start_page` (`id_web_user_start_page`),
                KEY `idx_navigation_settings_id_web_user_start_mode` (`id_web_user_start_mode`),
                KEY `idx_navigation_settings_id_mobile_guest_start_page` (`id_mobile_guest_start_page`),
                KEY `idx_navigation_settings_id_mobile_user_start_page` (`id_mobile_user_start_page`),
                KEY `idx_navigation_settings_id_mobile_user_start_mode` (`id_mobile_user_start_mode`),
                KEY `idx_navigation_settings_id_mobile_start_page_source` (`id_mobile_start_page_source`),
                KEY `idx_navigation_settings_id_route_sync_old_route_policy` (`id_route_sync_old_route_policy`),
                KEY `idx_navigation_settings_id_logo_link_page` (`id_logo_link_page`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `page_acl_groups` (
                `id_groups` int NOT NULL,
                `id_pages` int NOT NULL,
                `acl_select` tinyint(1) NOT NULL DEFAULT '1',
                PRIMARY KEY (`id_groups`,`id_pages`),
                KEY `idx_page_acl_groups_id_pages` (`id_pages`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `page_properties` (
                `content` mediumtext NOT NULL,
                `id_pages` int NOT NULL,
                `id_fields` int NOT NULL,
                PRIMARY KEY (`id_pages`,`id_fields`),
                KEY `idx_page_properties_id_fields` (`id_fields`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `page_routes` (
                `id` int NOT NULL AUTO_INCREMENT,
                `path_pattern` varchar(255) NOT NULL,
                `requirements` json DEFAULT NULL,
                `is_canonical` tinyint NOT NULL DEFAULT '0',
                `is_active` tinyint NOT NULL DEFAULT '1',
                `priority` int NOT NULL DEFAULT '0',
                `created_at` datetime NOT NULL,
                `updated_at` datetime DEFAULT NULL,
                `id_pages` int NOT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_page_routes_id_pages_path_pattern` (`id_pages`,`path_pattern`),
                KEY `idx_page_routes_id_pages` (`id_pages`),
                KEY `idx_page_routes_path_pattern` (`path_pattern`),
                KEY `idx_page_routes_is_active` (`is_active`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `page_search_index` (
                `id` int NOT NULL AUTO_INCREMENT,
                `title_text` longtext,
                `description_text` longtext,
                `body_text` longtext,
                `updated_at` datetime NOT NULL,
                `id_pages` int NOT NULL,
                `id_languages` int NOT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_page_search_index_page_lang` (`id_pages`,`id_languages`),
                KEY `idx_page_search_index_id_pages` (`id_pages`),
                KEY `idx_page_search_index_id_languages` (`id_languages`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `page_types` (
                `id` int NOT NULL AUTO_INCREMENT,
                `name` varchar(100) NOT NULL,
                `kind` varchar(20) NOT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_page_types_name` (`name`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `page_view_referrers` (
                `id` int NOT NULL AUTO_INCREMENT,
                `view_date` date NOT NULL,
                `referrer_host` varchar(190) NOT NULL,
                `views` int NOT NULL DEFAULT '1',
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_page_view_referrers_day_host` (`view_date`,`referrer_host`),
                KEY `idx_page_view_referrers_view_date` (`view_date`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `page_views` (
                `id` int NOT NULL AUTO_INCREMENT,
                `view_date` date NOT NULL,
                `platform` varchar(16) NOT NULL,
                `visitor_hash` varchar(32) NOT NULL,
                `views` int NOT NULL DEFAULT '1',
                `id_pages` int NOT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_page_views_day_page_platform_visitor` (`view_date`,`id_pages`,`platform`,`visitor_hash`),
                KEY `idx_page_views_view_date` (`view_date`),
                KEY `idx_page_views_id_pages` (`id_pages`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `pages` (
                `id` int NOT NULL AUTO_INCREMENT,
                `keyword` varchar(100) NOT NULL,
                `url` varchar(255) DEFAULT NULL,
                `id_parent_page` int DEFAULT NULL,
                `is_headless` tinyint(1) NOT NULL DEFAULT '0',
                `id_page_types` int NOT NULL,
                `id_page_access_types` int NOT NULL,
                `is_open_access` tinyint DEFAULT '0',
                `cms_app_role` varchar(32) DEFAULT NULL,
                `id_page_surface` int DEFAULT NULL,
                `id_cms_app` int DEFAULT NULL,
                `draft_version` int NOT NULL DEFAULT '1',
                `deleted_at` datetime DEFAULT NULL,
                `id_deleted_by_users` int DEFAULT NULL,
                `published_json` longtext,
                `published_version` int DEFAULT NULL,
                `keyword_live` varchar(100) GENERATED ALWAYS AS (if((`deleted_at` is null),`keyword`,NULL)) STORED,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_pages_keyword_live` (`keyword_live`),
                KEY `idx_pages_id_parent_page` (`id_parent_page`),
                KEY `idx_pages_id_page_types` (`id_page_types`),
                KEY `idx_pages_id_page_access_types` (`id_page_access_types`),
                KEY `idx_pages_id_page_surface` (`id_page_surface`),
                KEY `idx_pages_id_cms_app` (`id_cms_app`),
                KEY `idx_pages_id_deleted_by_users` (`id_deleted_by_users`),
                KEY `idx_pages_keyword` (`keyword`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `permissions` (
                `id` int NOT NULL AUTO_INCREMENT,
                `name` varchar(100) NOT NULL,
                `description` varchar(255) DEFAULT NULL,
                `id_plugins` int DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_permissions_name` (`name`),
                KEY `idx_permissions_id_plugins` (`id_plugins`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `plugin_feature_flags` (
                `id_plugins` int NOT NULL,
                `flag_key` varchar(100) NOT NULL,
                `scope` varchar(20) NOT NULL DEFAULT 'global' COMMENT 'global | role | user | group',
                `scope_value` varchar(64) NOT NULL DEFAULT '' COMMENT 'Empty string for global scope',
                `enabled` tinyint(1) NOT NULL DEFAULT '0',
                `updated_at` datetime NOT NULL,
                `id_updated_by_users` int DEFAULT NULL,
                PRIMARY KEY (`id_plugins`,`flag_key`,`scope`,`scope_value`),
                KEY `idx_plugin_feature_flags_flag_key` (`flag_key`),
                KEY `fk_plugin_feature_flags_id_updated_by_users` (`id_updated_by_users`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `plugin_operations` (
                `id` int NOT NULL AUTO_INCREMENT,
                `id_plugins` int DEFAULT NULL,
                `plugin_id` varchar(100) NOT NULL,
                `type` varchar(30) NOT NULL COMMENT 'install | update | disable | enable | uninstall | purge | rollback | repair',
                `status` varchar(20) NOT NULL DEFAULT 'requested' COMMENT 'requested | running | succeeded | failed | cancelled | rolled_back',
                `requested_version` varchar(50) DEFAULT NULL,
                `from_version` varchar(50) DEFAULT NULL,
                `to_version` varchar(50) DEFAULT NULL,
                `id_requested_by_users` int DEFAULT NULL,
                `install_mode` varchar(20) NOT NULL DEFAULT 'managed',
                `snapshots_json` json DEFAULT NULL COMMENT 'Pre/post snapshots of plugin-owned rows',
                `rollback_plan_json` json DEFAULT NULL COMMENT 'Planned rollback actions',
                `logs_json` json DEFAULT NULL COMMENT 'Array of log entries',
                `error_summary` longtext,
                `started_at` datetime DEFAULT NULL,
                `finished_at` datetime DEFAULT NULL,
                `created_at` datetime NOT NULL,
                PRIMARY KEY (`id`),
                KEY `idx_plugin_operations_id_plugins` (`id_plugins`),
                KEY `idx_plugin_operations_plugin_id` (`plugin_id`),
                KEY `idx_plugin_operations_status` (`status`),
                KEY `idx_plugin_operations_created_at` (`created_at`),
                KEY `fk_plugin_operations_id_requested_by_users` (`id_requested_by_users`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `plugin_settings` (
                `id` int NOT NULL AUTO_INCREMENT,
                `plugin_id` varchar(100) NOT NULL,
                `setting_key` varchar(64) NOT NULL,
                `value` longtext,
                `is_secret` tinyint(1) NOT NULL DEFAULT '0',
                `updated_at` datetime NOT NULL,
                `id_users_updated` int DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_plugin_settings_plugin_key` (`plugin_id`,`setting_key`),
                KEY `idx_plugin_settings_id_users_updated` (`id_users_updated`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `plugin_sources` (
                `id` int NOT NULL AUTO_INCREMENT,
                `name` varchar(100) NOT NULL COMMENT 'Friendly source name',
                `kind` varchar(20) NOT NULL COMMENT 'public-registry | private-registry | git | local',
                `url` varchar(1000) NOT NULL,
                `auth_header_name` varchar(100) DEFAULT NULL COMMENT 'e.g. Authorization or X-Token',
                `auth_secret_env_var` varchar(100) DEFAULT NULL COMMENT 'Env var name holding the secret (never the secret itself)',
                `channel` varchar(20) NOT NULL DEFAULT 'stable' COMMENT 'stable | beta | nightly',
                `trust_level` varchar(20) NOT NULL DEFAULT 'untrusted' COMMENT 'official | reviewed | untrusted',
                `enabled` tinyint(1) NOT NULL DEFAULT '1',
                `is_system` tinyint(1) NOT NULL DEFAULT '0' COMMENT 'Host-managed source; read-only via admin API.',
                `last_synced_at` datetime DEFAULT NULL,
                `created_at` datetime NOT NULL,
                `updated_at` datetime NOT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_plugin_sources_name` (`name`),
                KEY `idx_plugin_sources_enabled` (`enabled`),
                KEY `idx_plugin_sources_kind` (`kind`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `plugins` (
                `id` int NOT NULL AUTO_INCREMENT,
                `plugin_id` varchar(100) NOT NULL COMMENT 'Plugin manifest id, e.g. tpfwb-pl-survey_js',
                `name` varchar(255) NOT NULL,
                `description` longtext,
                `version` varchar(50) NOT NULL,
                `plugin_api_version` varchar(20) NOT NULL,
                `trust_level` varchar(20) NOT NULL DEFAULT 'untrusted' COMMENT 'official | reviewed | untrusted',
                `enabled` tinyint(1) NOT NULL DEFAULT '0',
                `install_mode` varchar(20) NOT NULL DEFAULT 'managed' COMMENT 'development | managed | trusted',
                `backend_package` varchar(255) DEFAULT NULL,
                `backend_bundle_class` varchar(255) DEFAULT NULL,
                `mobile_package` varchar(255) DEFAULT NULL,
                `mobile_package_version` varchar(50) DEFAULT NULL,
                `manifest_json` json NOT NULL COMMENT 'Cached full plugin.json',
                `capabilities_json` json NOT NULL COMMENT 'Granted capabilities at install time',
                `checksum_sha256` varchar(128) DEFAULT NULL,
                `signature_ed25519` varchar(512) DEFAULT NULL COMMENT 'Base64 Ed25519 detached signature of the canonical signedPayload',
                `installed_at` datetime NOT NULL,
                `updated_at` datetime NOT NULL,
                `enabled_at` datetime DEFAULT NULL,
                `disabled_at` datetime DEFAULT NULL,
                `notes` longtext,
                `frontend_runtime_url` varchar(1024) DEFAULT NULL COMMENT 'ESM entrypoint URL or host-relative path served from public/plugin-artifacts',
                `frontend_runtime_stylesheet_url` varchar(1024) DEFAULT NULL,
                `frontend_runtime_integrity` varchar(255) DEFAULT NULL COMMENT 'Subresource integrity hash for the runtime entrypoint',
                `frontend_runtime_format` varchar(16) NOT NULL DEFAULT 'esm',
                `signing_key_id` varchar(64) DEFAULT NULL COMMENT 'Ed25519 keyId from the resolved source that signed the plugin',
                `pinned` tinyint(1) NOT NULL DEFAULT '0' COMMENT 'When true the resolver never auto-updates this plugin; the installed version is preserved until explicitly unpinned',
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_plugins_plugin_id` (`plugin_id`),
                KEY `idx_plugins_enabled` (`enabled`),
                KEY `idx_plugins_trust_level` (`trust_level`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `refresh_tokens` (
                `id` bigint NOT NULL AUTO_INCREMENT,
                `id_users` int NOT NULL,
                `token_hash` char(64) NOT NULL,
                `expires_at` datetime NOT NULL,
                `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_refresh_tokens_token_hash` (`token_hash`),
                KEY `idx_refresh_tokens_id_users` (`id_users`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `rel_api_routes_permissions` (
                `id_api_routes` int NOT NULL,
                `id_permissions` int NOT NULL,
                PRIMARY KEY (`id_api_routes`,`id_permissions`),
                KEY `IDX_FF2F649935FF0198` (`id_permissions`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `rel_assets_groups` (
                `id_assets` int NOT NULL,
                `id_groups` int NOT NULL,
                PRIMARY KEY (`id_assets`,`id_groups`),
                KEY `IDX_8736C2CA5FE6C863` (`id_assets`),
                KEY `IDX_8736C2CAD65A8C9D` (`id_groups`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `rel_fields_page_types` (
                `id_page_types` int NOT NULL,
                `id_fields` int NOT NULL,
                `default_value` longtext,
                `help` longtext,
                `title` varchar(255) DEFAULT NULL,
                PRIMARY KEY (`id_page_types`,`id_fields`),
                KEY `idx_rel_fields_page_types_id_fields` (`id_fields`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `rel_fields_styles` (
                `id_styles` int NOT NULL,
                `id_fields` int NOT NULL,
                `default_value` varchar(1000) DEFAULT NULL,
                `help` longtext,
                `disabled` tinyint NOT NULL,
                `hidden` int DEFAULT NULL,
                `title` varchar(255) DEFAULT NULL,
                PRIMARY KEY (`id_styles`,`id_fields`),
                KEY `idx_rel_fields_styles_id_styles` (`id_styles`),
                KEY `idx_rel_fields_styles_id_fields` (`id_fields`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `rel_groups_users` (
                `id_users` int NOT NULL,
                `id_groups` int NOT NULL,
                PRIMARY KEY (`id_users`,`id_groups`),
                KEY `IDX_73E3DE25FA06E4D9` (`id_users`),
                KEY `IDX_73E3DE25D65A8C9D` (`id_groups`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `rel_pages_sections` (
                `id_pages` int NOT NULL,
                `id_sections` int NOT NULL,
                `position` int DEFAULT NULL,
                PRIMARY KEY (`id_pages`,`id_sections`),
                KEY `idx_rel_pages_sections_id_sections` (`id_sections`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `rel_permissions_roles` (
                `id_permissions` int NOT NULL,
                `id_roles` int NOT NULL,
                PRIMARY KEY (`id_permissions`,`id_roles`),
                KEY `IDX_54B95B9F58BB6FF7` (`id_roles`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `rel_roles_users` (
                `id_users` int NOT NULL,
                `id_roles` int NOT NULL,
                PRIMARY KEY (`id_users`,`id_roles`),
                KEY `IDX_FDD66586FA06E4D9` (`id_users`),
                KEY `IDX_FDD6658658BB6FF7` (`id_roles`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `rel_sections_hierarchy` (
                `id_parent_section` int NOT NULL,
                `id_child_section` int NOT NULL,
                `position` int DEFAULT NULL,
                PRIMARY KEY (`id_parent_section`,`id_child_section`),
                KEY `idx_rel_sections_hierarchy_id_child_section` (`id_child_section`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `rel_styles_allowed_relationships` (
                `id_parent_style` int NOT NULL,
                `id_child_style` int NOT NULL,
                PRIMARY KEY (`id_parent_style`,`id_child_style`),
                KEY `idx_rel_styles_allowed_relationships_id_parent_style` (`id_parent_style`),
                KEY `idx_rel_styles_allowed_relationships_id_child_style` (`id_child_style`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `revision_changes` (
                `id` bigint NOT NULL AUTO_INCREMENT,
                `path` varchar(255) NOT NULL,
                `label` varchar(255) DEFAULT NULL,
                `is_snapshot` tinyint NOT NULL DEFAULT '0',
                `id_revisions` bigint NOT NULL,
                `id_languages` int DEFAULT NULL,
                `id_before_values` bigint DEFAULT NULL,
                `id_after_values` bigint DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `idx_revision_changes_id_revisions` (`id_revisions`),
                KEY `idx_revision_changes_id_languages` (`id_languages`),
                KEY `idx_revision_changes_id_before_values` (`id_before_values`),
                KEY `idx_revision_changes_id_after_values` (`id_after_values`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `revision_values` (
                `id` bigint NOT NULL AUTO_INCREMENT,
                `scope_key` varchar(191) NOT NULL,
                `content_hash` char(64) NOT NULL,
                `byte_length` int NOT NULL,
                `encoding_version` smallint NOT NULL DEFAULT '1',
                `content` longtext NOT NULL,
                PRIMARY KEY (`id`),
                KEY `idx_revision_values_scope_key_content_hash` (`scope_key`,`content_hash`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `revisions` (
                `id` bigint NOT NULL AUTO_INCREMENT,
                `item_id` bigint NOT NULL,
                `version` int NOT NULL,
                `scope_key` varchar(191) NOT NULL,
                `created_at` datetime NOT NULL,
                `actor_kind` varchar(16) NOT NULL,
                `writer` varchar(191) NOT NULL,
                `content_ref` varchar(191) DEFAULT NULL,
                `page_ref` varchar(191) DEFAULT NULL,
                `membership_ref` varchar(191) DEFAULT NULL,
                `random_seed` varchar(191) DEFAULT NULL,
                `restored_from_version` int DEFAULT NULL,
                `is_checkpoint` tinyint NOT NULL DEFAULT '0',
                `label` varchar(255) DEFAULT NULL,
                `published_at` datetime DEFAULT NULL,
                `hidden_at` datetime DEFAULT NULL,
                `id_users` int DEFAULT NULL,
                `id_impersonating_users` int DEFAULT NULL,
                `id_owner_users` int DEFAULT NULL,
                `id_sources` int NOT NULL,
                `id_operations` int NOT NULL,
                `id_transactions` int DEFAULT NULL,
                `id_scheduled_jobs` int DEFAULT NULL,
                `id_revision_kinds` int NOT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_revisions_kind_item_version` (`id_revision_kinds`,`item_id`,`version`),
                KEY `idx_revisions_id_owner_users_created_at` (`id_owner_users`,`created_at`),
                KEY `idx_revisions_scope_key` (`scope_key`),
                KEY `idx_revisions_id_users` (`id_users`),
                KEY `idx_revisions_id_impersonating_users` (`id_impersonating_users`),
                KEY `idx_revisions_id_owner_users` (`id_owner_users`),
                KEY `idx_revisions_id_sources` (`id_sources`),
                KEY `idx_revisions_id_operations` (`id_operations`),
                KEY `idx_revisions_id_transactions` (`id_transactions`),
                KEY `idx_revisions_id_scheduled_jobs` (`id_scheduled_jobs`),
                KEY `idx_revisions_kind_item_created_at` (`id_revision_kinds`,`item_id`,`created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `role_data_access` (
                `id` int NOT NULL AUTO_INCREMENT,
                `id_roles` int NOT NULL,
                `id_resource_types` int NOT NULL,
                `resource_id` int NOT NULL,
                `crud_permissions` smallint unsigned NOT NULL DEFAULT '2',
                `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_role_data_access_role_resource` (`id_roles`,`id_resource_types`,`resource_id`),
                KEY `idx_role_data_access_id_roles` (`id_roles`),
                KEY `idx_role_data_access_id_resource_types` (`id_resource_types`),
                KEY `idx_role_data_access_resource_id` (`resource_id`),
                KEY `idx_role_data_access_crud_permissions` (`crud_permissions`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `roles` (
                `id` int NOT NULL AUTO_INCREMENT,
                `name` varchar(50) NOT NULL,
                `description` varchar(255) DEFAULT NULL,
                `is_superuser` tinyint(1) NOT NULL DEFAULT '0',
                `acl_version` varchar(36) DEFAULT NULL,
                `deleted_at` datetime DEFAULT NULL,
                `id_deleted_by_users` int DEFAULT NULL,
                `name_live` varchar(50) GENERATED ALWAYS AS (if((`deleted_at` is null),`name`,NULL)) STORED,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_roles_name_live` (`name_live`),
                KEY `idx_roles_id_deleted_by_users` (`id_deleted_by_users`),
                KEY `idx_roles_name` (`name`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `scheduled_job_recipients` (
                `id` int NOT NULL AUTO_INCREMENT,
                `channel` varchar(32) NOT NULL DEFAULT 'email',
                `recipient_type` varchar(16) NOT NULL DEFAULT 'to',
                `recipient_email` varchar(255) DEFAULT NULL,
                `delivery_policy` varchar(64) NOT NULL DEFAULT 'respect_user_preferences',
                `resolved_from` varchar(32) DEFAULT NULL,
                `created_at` datetime NOT NULL,
                `id_scheduled_jobs` int NOT NULL,
                `id_users` int DEFAULT NULL,
                `opened_at` datetime DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `idx_scheduled_job_recipients_id_scheduled_jobs` (`id_scheduled_jobs`),
                KEY `idx_scheduled_job_recipients_id_users` (`id_users`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `scheduled_job_reminders` (
                `id` int NOT NULL AUTO_INCREMENT,
                `session_start_date` datetime DEFAULT NULL,
                `session_end_date` datetime DEFAULT NULL,
                `id_scheduled_jobs` int NOT NULL,
                `id_parent_scheduled_jobs` int DEFAULT NULL,
                `id_data_tables` int DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_scheduled_job_reminders_id_scheduled_jobs` (`id_scheduled_jobs`),
                KEY `idx_scheduled_job_reminders_id_parent_scheduled_jobs` (`id_parent_scheduled_jobs`),
                KEY `idx_scheduled_job_reminders_id_data_tables` (`id_data_tables`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `scheduled_job_runner_runs` (
                `id` int NOT NULL AUTO_INCREMENT,
                `trigger_type` varchar(32) NOT NULL,
                `status` varchar(32) NOT NULL,
                `started_at` datetime NOT NULL,
                `finished_at` datetime DEFAULT NULL,
                `duration_ms` int DEFAULT NULL,
                `due_count` int NOT NULL DEFAULT '0',
                `attempted_count` int NOT NULL DEFAULT '0',
                `done_count` int NOT NULL DEFAULT '0',
                `failed_count` int NOT NULL DEFAULT '0',
                `skipped_count` int NOT NULL DEFAULT '0',
                `lock_acquired` tinyint NOT NULL DEFAULT '0',
                `error_message` longtext,
                `settings_snapshot` json DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `idx_scheduled_job_runner_runs_started_at` (`started_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `scheduled_job_runner_settings` (
                `id` int NOT NULL AUTO_INCREMENT,
                `enabled` tinyint NOT NULL DEFAULT '1',
                `lock_ttl_seconds` int NOT NULL DEFAULT '120',
                `stale_running_after_seconds` int NOT NULL DEFAULT '900',
                `updated_at` datetime DEFAULT NULL,
                `id_updated_by_users` int DEFAULT NULL,
                `retention_max_runs` int DEFAULT '5000',
                PRIMARY KEY (`id`),
                KEY `IDX_F1E53295D29D97A` (`id_updated_by_users`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `scheduled_jobs` (
                `id` int NOT NULL AUTO_INCREMENT,
                `id_users` int DEFAULT NULL,
                `id_actions` int DEFAULT NULL,
                `id_data_tables` int DEFAULT NULL,
                `id_data_rows` int DEFAULT NULL,
                `id_job_types` int NOT NULL,
                `id_job_status` int NOT NULL,
                `date_create` datetime NOT NULL,
                `date_to_be_executed` datetime NOT NULL,
                `date_executed` datetime DEFAULT NULL,
                `description` varchar(1000) DEFAULT NULL,
                `config` json DEFAULT NULL,
                `date_started` datetime DEFAULT NULL,
                `record_ref` varchar(191) DEFAULT NULL,
                `action_ref` varchar(191) DEFAULT NULL,
                `position` json DEFAULT NULL,
                `arm` json DEFAULT NULL,
                `reason` varchar(64) DEFAULT NULL,
                `attempt` int NOT NULL DEFAULT '1',
                `redacted_at` datetime DEFAULT NULL,
                `id_action_trigger_logs` int DEFAULT NULL,
                `id_subject_users` int DEFAULT NULL,
                `public_id` char(36) NOT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_scheduled_jobs_public_id` (`public_id`),
                KEY `idx_scheduled_jobs_id_users` (`id_users`),
                KEY `idx_scheduled_jobs_id_actions` (`id_actions`),
                KEY `idx_scheduled_jobs_id_data_tables` (`id_data_tables`),
                KEY `idx_scheduled_jobs_id_data_rows` (`id_data_rows`),
                KEY `idx_scheduled_jobs_id_job_status` (`id_job_status`),
                KEY `idx_scheduled_jobs_id_job_types` (`id_job_types`),
                KEY `idx_scheduled_jobs_date_to_be_executed` (`date_to_be_executed`),
                KEY `idx_scheduled_jobs_id_users_date_to_be_executed` (`id_users`,`date_to_be_executed`),
                KEY `idx_scheduled_jobs_id_job_types_id_job_status` (`id_job_types`,`id_job_status`),
                KEY `idx_scheduled_jobs_id_data_tables_id_users` (`id_data_tables`,`id_users`),
                KEY `idx_scheduled_jobs_action_ref` (`action_ref`),
                KEY `idx_scheduled_jobs_id_action_trigger_logs` (`id_action_trigger_logs`),
                KEY `idx_scheduled_jobs_id_subject_users` (`id_subject_users`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `section_properties` (
                `content` mediumtext NOT NULL,
                `id_sections` int NOT NULL,
                `id_fields` int NOT NULL,
                PRIMARY KEY (`id_sections`,`id_fields`),
                KEY `idx_section_properties_id_fields` (`id_fields`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `sections` (
                `id` int NOT NULL AUTO_INCREMENT,
                `id_styles` int NOT NULL,
                `name` varchar(100) NOT NULL,
                PRIMARY KEY (`id`),
                KEY `idx_sections_id_styles` (`id_styles`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `style_groups` (
                `id` int NOT NULL AUTO_INCREMENT,
                `name` varchar(100) NOT NULL,
                `description` longtext,
                `position` int DEFAULT NULL,
                `id_plugins` int DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_style_groups_name` (`name`),
                KEY `idx_style_groups_id_plugins` (`id_plugins`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `styles` (
                `id` int NOT NULL AUTO_INCREMENT,
                `name` varchar(100) NOT NULL,
                `id_style_groups` int NOT NULL,
                `id_plugins` int DEFAULT NULL,
                `id_render_target` int NOT NULL,
                `description` longtext,
                `can_have_children` tinyint(1) NOT NULL DEFAULT '0',
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_styles_name` (`name`),
                KEY `idx_styles_id_style_groups` (`id_style_groups`),
                KEY `idx_styles_id_plugins` (`id_plugins`),
                KEY `idx_styles_id_render_target` (`id_render_target`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `system_update_operations` (
                `id` int NOT NULL AUTO_INCREMENT,
                `instance_id` varchar(190) NOT NULL,
                `operation_id` varchar(64) NOT NULL,
                `target_version` varchar(50) NOT NULL,
                `preflight_id` varchar(64) DEFAULT NULL,
                `status` varchar(20) NOT NULL DEFAULT 'requested' COMMENT 'Operation lifecycle status; CMS writes requested, manager writes execution states',
                `progress_percent` int NOT NULL DEFAULT '0',
                `steps_json` json DEFAULT NULL COMMENT 'Ordered execution steps written back by the manager',
                `message` longtext,
                `accepted_migration_risk` tinyint NOT NULL DEFAULT '0',
                `requested_at` datetime NOT NULL,
                `updated_at` datetime NOT NULL,
                `id_requested_by_users` int DEFAULT NULL,
                `kind` varchar(16) NOT NULL COMMENT 'What the operation updates: core (full-stack), frontend (stateless frontend-only swap) or mobile-preview (stateless preview-only swap)',
                `target_frontend_version` varchar(50) DEFAULT NULL,
                `target_mobile_preview_version` varchar(50) DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_system_update_operations_operation_id` (`operation_id`),
                KEY `idx_system_update_operations_instance_id` (`instance_id`),
                KEY `idx_system_update_operations_status` (`status`),
                KEY `idx_system_update_operations_requested_at` (`requested_at`),
                KEY `fk_system_update_operations_id_requested_by_users` (`id_requested_by_users`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `texts` (
                `id` bigint unsigned NOT NULL AUTO_INCREMENT,
                `owner_id` bigint unsigned NOT NULL,
                `text_key` varchar(191) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                `content` mediumtext NOT NULL,
                `updated_at` datetime NOT NULL,
                `id_languages` int NOT NULL,
                `id_text_owner_kinds` int NOT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_texts_owner_key_language` (`id_text_owner_kinds`,`owner_id`,`text_key`,`id_languages`),
                KEY `idx_texts_id_languages` (`id_languages`),
                KEY `idx_texts_owner` (`id_text_owner_kinds`,`owner_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `transactions` (
                `id` int NOT NULL AUTO_INCREMENT,
                `transaction_time` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `id_transaction_types` int DEFAULT NULL,
                `id_transaction_by` int DEFAULT NULL,
                `id_users` int DEFAULT NULL,
                `table_name` varchar(100) DEFAULT NULL,
                `id_table_name` int DEFAULT NULL,
                `transaction_log` longtext,
                PRIMARY KEY (`id`),
                KEY `idx_transactions_id_transaction_types` (`id_transaction_types`),
                KEY `idx_transactions_id_transaction_by` (`id_transaction_by`),
                KEY `idx_transactions_id_users` (`id_users`),
                KEY `idx_transactions_table_entry` (`table_name`,`id_table_name`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `user_2fa_codes` (
                `id` int NOT NULL AUTO_INCREMENT,
                `id_users` int NOT NULL,
                `code` varchar(6) NOT NULL,
                `created_at` datetime NOT NULL,
                `expires_at` datetime NOT NULL,
                `is_used` tinyint(1) NOT NULL,
                `challenge` char(36) NOT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_user_2fa_codes_challenge` (`challenge`),
                KEY `idx_user_2fa_codes_id_users` (`id_users`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `user_navigation_state` (
                `id` int NOT NULL AUTO_INCREMENT,
                `url_snapshot` varchar(255) DEFAULT NULL,
                `keyword_snapshot` varchar(100) DEFAULT NULL,
                `updated_at` datetime NOT NULL,
                `id_users` int NOT NULL,
                `id_platform` int NOT NULL,
                `id_pages` int NOT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_user_navigation_state_user_platform` (`id_users`,`id_platform`),
                KEY `idx_user_navigation_state_id_users` (`id_users`),
                KEY `idx_user_navigation_state_id_platform` (`id_platform`),
                KEY `idx_user_navigation_state_id_pages` (`id_pages`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `users` (
                `id` int NOT NULL AUTO_INCREMENT,
                `email` varchar(100) NOT NULL,
                `name` varchar(100) DEFAULT NULL,
                `password` varchar(255) DEFAULT NULL,
                `blocked` tinyint(1) NOT NULL DEFAULT '0',
                `id_status` int DEFAULT '1',
                `token` varchar(64) DEFAULT NULL,
                `id_languages` int DEFAULT NULL,
                `last_login` datetime DEFAULT NULL,
                `id_user_types` int NOT NULL,
                `id_timezones` int DEFAULT NULL,
                `user_name` varchar(100) DEFAULT NULL,
                `acl_version` varchar(36) DEFAULT NULL,
                `receives_notifications` tinyint NOT NULL DEFAULT '1',
                `receives_emails` tinyint NOT NULL DEFAULT '1',
                `password_reset_token` varchar(64) DEFAULT NULL,
                `password_reset_expires_at` datetime DEFAULT NULL,
                `is_system` tinyint(1) NOT NULL DEFAULT '0',
                `is_test` tinyint(1) NOT NULL DEFAULT '0',
                `test_clock_offset_seconds` int NOT NULL DEFAULT '0',
                `public_id` char(36) NOT NULL,
                `created_at` datetime NOT NULL,
                `activated_at` datetime DEFAULT NULL,
                `activity_choice` smallint DEFAULT NULL,
                `display_settings` json DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_users_email` (`email`),
                UNIQUE KEY `uq_users_public_id` (`public_id`),
                UNIQUE KEY `uq_users_user_name` (`user_name`),
                UNIQUE KEY `uq_users_token` (`token`),
                UNIQUE KEY `uq_users_password_reset_token` (`password_reset_token`),
                KEY `idx_users_id_languages` (`id_languages`),
                KEY `idx_users_id_status` (`id_status`),
                KEY `idx_users_id_user_types` (`id_user_types`),
                KEY `idx_users_id_timezones` (`id_timezones`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `validation_code_groups` (
                `code` varchar(16) NOT NULL,
                `id_groups` int NOT NULL,
                PRIMARY KEY (`code`,`id_groups`),
                KEY `idx_validation_code_groups_id_groups` (`id_groups`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE `validation_codes` (
                `code` varchar(16) NOT NULL,
                `id_users` int DEFAULT NULL,
                `created` datetime NOT NULL,
                `consumed` datetime DEFAULT NULL,
                PRIMARY KEY (`code`),
                KEY `idx_validation_codes_id_users` (`id_users`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `action_assignments` ADD CONSTRAINT `FK_4B58D919DBD5589F` FOREIGN KEY (`id_actions`) REFERENCES `actions` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `action_assignments` ADD CONSTRAINT `FK_4B58D919FA06E4D9` FOREIGN KEY (`id_users`) REFERENCES `users` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `action_random_sequences` ADD CONSTRAINT `FK_D0C68E3DDBD5589F` FOREIGN KEY (`id_actions`) REFERENCES `actions` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `action_randomization_counts` ADD CONSTRAINT `FK_5DCC6E91DBD5589F` FOREIGN KEY (`id_actions`) REFERENCES `actions` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `action_trigger_logs` ADD CONSTRAINT `FK_5D97A751DBD5589F` FOREIGN KEY (`id_actions`) REFERENCES `actions` (`id`) ON DELETE RESTRICT
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `action_trigger_logs` ADD CONSTRAINT `FK_5D97A751FA06E4D9` FOREIGN KEY (`id_users`) REFERENCES `users` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `actions` ADD CONSTRAINT `fk_actions_id_action_trigger_types` FOREIGN KEY (`id_action_trigger_types`) REFERENCES `lookups` (`id`) ON DELETE RESTRICT
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `actions` ADD CONSTRAINT `fk_actions_id_data_tables` FOREIGN KEY (`id_data_tables`) REFERENCES `data_tables` (`id`) ON DELETE RESTRICT
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `actions` ADD CONSTRAINT `fk_actions_id_deleted_by_users` FOREIGN KEY (`id_deleted_by_users`) REFERENCES `users` (`id`) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `activity_events` ADD CONSTRAINT `FK_1F1B74ACEF1A445` FOREIGN KEY (`id_pages`) REFERENCES `pages` (`id`)
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `activity_events` ADD CONSTRAINT `FK_1F1B74AFA06E4D9` FOREIGN KEY (`id_users`) REFERENCES `users` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `api_routes` ADD CONSTRAINT `fk_api_routes_id_plugins` FOREIGN KEY (`id_plugins`) REFERENCES `plugins` (`id`) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `assets` ADD CONSTRAINT `FK_79D17D8E51B7E443` FOREIGN KEY (`id_assets_folders`) REFERENCES `assets_folders` (`id`) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `assets` ADD CONSTRAINT `fk_assets_id_asset_types` FOREIGN KEY (`id_asset_types`) REFERENCES `lookups` (`id`) ON DELETE RESTRICT
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `assets` ADD CONSTRAINT `fk_assets_id_deleted_by_users` FOREIGN KEY (`id_deleted_by_users`) REFERENCES `users` (`id`) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `assets_folders` ADD CONSTRAINT `FK_6CD159451BB9D5A2` FOREIGN KEY (`id_parent`) REFERENCES `assets_folders` (`id`) ON DELETE RESTRICT
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `assets_folders` ADD CONSTRAINT `fk_assets_folders_id_deleted_by_users` FOREIGN KEY (`id_deleted_by_users`) REFERENCES `users` (`id`) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `attention_items` ADD CONSTRAINT `FK_100F22465A3497EA` FOREIGN KEY (`id_scheduled_jobs`) REFERENCES `scheduled_jobs` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `attention_items` ADD CONSTRAINT `FK_100F2246C93D910B` FOREIGN KEY (`id_resolved_by_users`) REFERENCES `users` (`id`) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `attention_items` ADD CONSTRAINT `FK_100F2246DBD5589F` FOREIGN KEY (`id_actions`) REFERENCES `actions` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `attention_items` ADD CONSTRAINT `FK_100F2246FA06E4D9` FOREIGN KEY (`id_users`) REFERENCES `users` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `cms_apps` ADD CONSTRAINT `fk_cms_apps_id_cms_detail_page` FOREIGN KEY (`id_cms_detail_page`) REFERENCES `pages` (`id`) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `cms_apps` ADD CONSTRAINT `fk_cms_apps_id_cms_list_page` FOREIGN KEY (`id_cms_list_page`) REFERENCES `pages` (`id`) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `cms_apps` ADD CONSTRAINT `fk_cms_apps_id_deleted_by_users` FOREIGN KEY (`id_deleted_by_users`) REFERENCES `users` (`id`) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `cms_apps` ADD CONSTRAINT `fk_cms_apps_id_form_section` FOREIGN KEY (`id_form_section`) REFERENCES `sections` (`id`) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `cms_apps` ADD CONSTRAINT `fk_cms_apps_id_public_detail_page` FOREIGN KEY (`id_public_detail_page`) REFERENCES `pages` (`id`) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `cms_apps` ADD CONSTRAINT `fk_cms_apps_id_public_list_page` FOREIGN KEY (`id_public_list_page`) REFERENCES `pages` (`id`) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `data_access_audits` ADD CONSTRAINT `FK_318C9F74FA06E4D9` FOREIGN KEY (`id_users`) REFERENCES `users` (`id`) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `data_access_audits` ADD CONSTRAINT `fk_data_access_audits_id_audit_actions` FOREIGN KEY (`id_audit_actions`) REFERENCES `lookups` (`id`)
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `data_access_audits` ADD CONSTRAINT `fk_data_access_audits_id_permission_results` FOREIGN KEY (`id_permission_results`) REFERENCES `lookups` (`id`)
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `data_access_audits` ADD CONSTRAINT `fk_data_access_audits_id_resource_types` FOREIGN KEY (`id_resource_types`) REFERENCES `lookups` (`id`)
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `data_cells` ADD CONSTRAINT `fk_data_cells_id_data_cols` FOREIGN KEY (`id_data_cols`) REFERENCES `data_cols` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `data_cells` ADD CONSTRAINT `fk_data_cells_id_data_rows` FOREIGN KEY (`id_data_rows`) REFERENCES `data_rows` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `data_cells` ADD CONSTRAINT `fk_data_cells_id_languages` FOREIGN KEY (`id_languages`) REFERENCES `languages` (`id`) ON DELETE RESTRICT
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `data_cols` ADD CONSTRAINT `fk_data_cols_id_data_tables` FOREIGN KEY (`id_data_tables`) REFERENCES `data_tables` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `data_cols` ADD CONSTRAINT `fk_data_cols_id_deleted_by_users` FOREIGN KEY (`id_deleted_by_users`) REFERENCES `users` (`id`) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `data_cols` ADD CONSTRAINT `FK_F057C42380BB8C27` FOREIGN KEY (`id_value_type`) REFERENCES `lookups` (`id`) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `data_cols` ADD CONSTRAINT `FK_F057C423BE6458B2` FOREIGN KEY (`id_display_name_source`) REFERENCES `lookups` (`id`) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `data_rows` ADD CONSTRAINT `fk_data_rows_id_data_tables` FOREIGN KEY (`id_data_tables`) REFERENCES `data_tables` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `data_rows` ADD CONSTRAINT `fk_data_rows_id_deleted_by_users` FOREIGN KEY (`id_deleted_by_users`) REFERENCES `users` (`id`) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `data_rows` ADD CONSTRAINT `fk_data_rows_id_excluded_by_users` FOREIGN KEY (`id_excluded_by_users`) REFERENCES `users` (`id`) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `data_rows` ADD CONSTRAINT `fk_data_rows_id_users` FOREIGN KEY (`id_users`) REFERENCES `users` (`id`) ON DELETE RESTRICT
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `data_tables` ADD CONSTRAINT `fk_data_tables_id_deleted_by_users` FOREIGN KEY (`id_deleted_by_users`) REFERENCES `users` (`id`) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `data_tables` ADD CONSTRAINT `fk_data_tables_id_plugins` FOREIGN KEY (`id_plugins`) REFERENCES `plugins` (`id`) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `data_tables` ADD CONSTRAINT `FK_E4B93338BE6458B2` FOREIGN KEY (`id_display_name_source`) REFERENCES `lookups` (`id`) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `devices` ADD CONSTRAINT `FK_11074E9AFA06E4D9` FOREIGN KEY (`id_users`) REFERENCES `users` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `field_types` ADD CONSTRAINT `FK_72971FCB32185F01` FOREIGN KEY (`id_plugins`) REFERENCES `plugins` (`id`) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `fields` ADD CONSTRAINT `fk_fields_id_field_types` FOREIGN KEY (`id_field_types`) REFERENCES `field_types` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `fields` ADD CONSTRAINT `fk_fields_id_plugins` FOREIGN KEY (`id_plugins`) REFERENCES `plugins` (`id`) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `firebase_apps` ADD CONSTRAINT `FK_E56F959A91632311` FOREIGN KEY (`id_deleted_by_users`) REFERENCES `users` (`id`) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `groups` ADD CONSTRAINT `fk_groups_id_deleted_by_users` FOREIGN KEY (`id_deleted_by_users`) REFERENCES `users` (`id`) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `languages` ADD CONSTRAINT `fk_languages_id_deleted_by_users` FOREIGN KEY (`id_deleted_by_users`) REFERENCES `users` (`id`) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `lookups` ADD CONSTRAINT `fk_lookups_id_plugins` FOREIGN KEY (`id_plugins`) REFERENCES `plugins` (`id`) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `navigation_menu_items` ADD CONSTRAINT `fk_navigation_menu_items_id_children_nav` FOREIGN KEY (`id_children_nav`) REFERENCES `lookups` (`id`) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `navigation_menu_items` ADD CONSTRAINT `fk_navigation_menu_items_id_item_type` FOREIGN KEY (`id_item_type`) REFERENCES `lookups` (`id`)
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `navigation_menu_items` ADD CONSTRAINT `fk_navigation_menu_items_id_navigation_menus` FOREIGN KEY (`id_navigation_menus`) REFERENCES `navigation_menus` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `navigation_menu_items` ADD CONSTRAINT `fk_navigation_menu_items_id_pages` FOREIGN KEY (`id_pages`) REFERENCES `pages` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `navigation_menu_items` ADD CONSTRAINT `fk_navigation_menu_items_id_parent_item` FOREIGN KEY (`id_parent_item`) REFERENCES `navigation_menu_items` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `navigation_menus` ADD CONSTRAINT `fk_navigation_menus_id_children_nav` FOREIGN KEY (`id_children_nav`) REFERENCES `lookups` (`id`) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `navigation_menus` ADD CONSTRAINT `fk_navigation_menus_id_navigation_menu_key` FOREIGN KEY (`id_navigation_menu_key`) REFERENCES `lookups` (`id`)
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `navigation_menus` ADD CONSTRAINT `fk_navigation_menus_id_platform` FOREIGN KEY (`id_platform`) REFERENCES `lookups` (`id`)
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `navigation_menus` ADD CONSTRAINT `fk_navigation_menus_id_preset` FOREIGN KEY (`id_preset`) REFERENCES `lookups` (`id`) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `navigation_menus` ADD CONSTRAINT `fk_navigation_menus_id_surface` FOREIGN KEY (`id_surface`) REFERENCES `lookups` (`id`)
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `navigation_settings` ADD CONSTRAINT `fk_navigation_settings_id_logo_link_page` FOREIGN KEY (`id_logo_link_page`) REFERENCES `pages` (`id`) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `navigation_settings` ADD CONSTRAINT `fk_navigation_settings_id_mobile_guest_start_page` FOREIGN KEY (`id_mobile_guest_start_page`) REFERENCES `pages` (`id`) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `navigation_settings` ADD CONSTRAINT `fk_navigation_settings_id_mobile_start_page_source` FOREIGN KEY (`id_mobile_start_page_source`) REFERENCES `lookups` (`id`)
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `navigation_settings` ADD CONSTRAINT `fk_navigation_settings_id_mobile_user_start_mode` FOREIGN KEY (`id_mobile_user_start_mode`) REFERENCES `lookups` (`id`)
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `navigation_settings` ADD CONSTRAINT `fk_navigation_settings_id_mobile_user_start_page` FOREIGN KEY (`id_mobile_user_start_page`) REFERENCES `pages` (`id`) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `navigation_settings` ADD CONSTRAINT `fk_navigation_settings_id_route_sync_old_route_policy` FOREIGN KEY (`id_route_sync_old_route_policy`) REFERENCES `lookups` (`id`)
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `navigation_settings` ADD CONSTRAINT `fk_navigation_settings_id_search_default_visibility` FOREIGN KEY (`id_search_default_visibility`) REFERENCES `lookups` (`id`)
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `navigation_settings` ADD CONSTRAINT `fk_navigation_settings_id_search_field_policy` FOREIGN KEY (`id_search_field_policy`) REFERENCES `lookups` (`id`)
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `navigation_settings` ADD CONSTRAINT `fk_navigation_settings_id_web_guest_start_page` FOREIGN KEY (`id_web_guest_start_page`) REFERENCES `pages` (`id`) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `navigation_settings` ADD CONSTRAINT `fk_navigation_settings_id_web_header_search_mode` FOREIGN KEY (`id_web_header_search_mode`) REFERENCES `lookups` (`id`)
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `navigation_settings` ADD CONSTRAINT `fk_navigation_settings_id_web_user_start_mode` FOREIGN KEY (`id_web_user_start_mode`) REFERENCES `lookups` (`id`)
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `navigation_settings` ADD CONSTRAINT `fk_navigation_settings_id_web_user_start_page` FOREIGN KEY (`id_web_user_start_page`) REFERENCES `pages` (`id`) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `page_acl_groups` ADD CONSTRAINT `fk_page_acl_groups_id_groups` FOREIGN KEY (`id_groups`) REFERENCES `groups` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `page_acl_groups` ADD CONSTRAINT `fk_page_acl_groups_id_pages` FOREIGN KEY (`id_pages`) REFERENCES `pages` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `page_properties` ADD CONSTRAINT `fk_page_properties_id_fields` FOREIGN KEY (`id_fields`) REFERENCES `fields` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `page_properties` ADD CONSTRAINT `fk_page_properties_id_pages` FOREIGN KEY (`id_pages`) REFERENCES `pages` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `page_routes` ADD CONSTRAINT `fk_page_routes_id_pages` FOREIGN KEY (`id_pages`) REFERENCES `pages` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `page_search_index` ADD CONSTRAINT `fk_page_search_index_id_languages` FOREIGN KEY (`id_languages`) REFERENCES `languages` (`id`) ON DELETE RESTRICT
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `page_search_index` ADD CONSTRAINT `fk_page_search_index_id_pages` FOREIGN KEY (`id_pages`) REFERENCES `pages` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `page_views` ADD CONSTRAINT `fk_page_views_id_pages` FOREIGN KEY (`id_pages`) REFERENCES `pages` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `pages` ADD CONSTRAINT `fk_pages_id_cms_app` FOREIGN KEY (`id_cms_app`) REFERENCES `cms_apps` (`id`) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `pages` ADD CONSTRAINT `fk_pages_id_deleted_by_users` FOREIGN KEY (`id_deleted_by_users`) REFERENCES `users` (`id`) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `pages` ADD CONSTRAINT `fk_pages_id_page_access_types` FOREIGN KEY (`id_page_access_types`) REFERENCES `lookups` (`id`) ON DELETE RESTRICT
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `pages` ADD CONSTRAINT `fk_pages_id_page_surface` FOREIGN KEY (`id_page_surface`) REFERENCES `lookups` (`id`) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `pages` ADD CONSTRAINT `fk_pages_id_page_types` FOREIGN KEY (`id_page_types`) REFERENCES `page_types` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `pages` ADD CONSTRAINT `fk_pages_id_parent_page` FOREIGN KEY (`id_parent_page`) REFERENCES `pages` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `permissions` ADD CONSTRAINT `fk_permissions_id_plugins` FOREIGN KEY (`id_plugins`) REFERENCES `plugins` (`id`) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `plugin_feature_flags` ADD CONSTRAINT `fk_plugin_feature_flags_id_plugins` FOREIGN KEY (`id_plugins`) REFERENCES `plugins` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `plugin_feature_flags` ADD CONSTRAINT `fk_plugin_feature_flags_id_updated_by_users` FOREIGN KEY (`id_updated_by_users`) REFERENCES `users` (`id`) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `plugin_operations` ADD CONSTRAINT `fk_plugin_operations_id_plugins` FOREIGN KEY (`id_plugins`) REFERENCES `plugins` (`id`) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `plugin_operations` ADD CONSTRAINT `fk_plugin_operations_id_requested_by_users` FOREIGN KEY (`id_requested_by_users`) REFERENCES `users` (`id`) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `plugin_settings` ADD CONSTRAINT `fk_plugin_settings_id_users_updated` FOREIGN KEY (`id_users_updated`) REFERENCES `users` (`id`) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `refresh_tokens` ADD CONSTRAINT `fk_refresh_tokens_id_users` FOREIGN KEY (`id_users`) REFERENCES `users` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `rel_api_routes_permissions` ADD CONSTRAINT `fk_rel_api_routes_permissions_id_api_routes` FOREIGN KEY (`id_api_routes`) REFERENCES `api_routes` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `rel_api_routes_permissions` ADD CONSTRAINT `fk_rel_api_routes_permissions_id_permissions` FOREIGN KEY (`id_permissions`) REFERENCES `permissions` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `rel_assets_groups` ADD CONSTRAINT `FK_8736C2CA5FE6C863` FOREIGN KEY (`id_assets`) REFERENCES `assets` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `rel_assets_groups` ADD CONSTRAINT `FK_8736C2CAD65A8C9D` FOREIGN KEY (`id_groups`) REFERENCES `groups` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `rel_fields_page_types` ADD CONSTRAINT `fk_rel_fields_page_types_id_fields` FOREIGN KEY (`id_fields`) REFERENCES `fields` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `rel_fields_page_types` ADD CONSTRAINT `fk_rel_fields_page_types_id_page_types` FOREIGN KEY (`id_page_types`) REFERENCES `page_types` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `rel_fields_styles` ADD CONSTRAINT `fk_rel_fields_styles_id_fields` FOREIGN KEY (`id_fields`) REFERENCES `fields` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `rel_fields_styles` ADD CONSTRAINT `fk_rel_fields_styles_id_styles` FOREIGN KEY (`id_styles`) REFERENCES `styles` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `rel_groups_users` ADD CONSTRAINT `fk_rel_groups_users_id_groups` FOREIGN KEY (`id_groups`) REFERENCES `groups` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `rel_groups_users` ADD CONSTRAINT `fk_rel_groups_users_id_users` FOREIGN KEY (`id_users`) REFERENCES `users` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `rel_pages_sections` ADD CONSTRAINT `fk_rel_pages_sections_id_pages` FOREIGN KEY (`id_pages`) REFERENCES `pages` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `rel_pages_sections` ADD CONSTRAINT `fk_rel_pages_sections_id_sections` FOREIGN KEY (`id_sections`) REFERENCES `sections` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `rel_permissions_roles` ADD CONSTRAINT `fk_rel_permissions_roles_id_permissions` FOREIGN KEY (`id_permissions`) REFERENCES `permissions` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `rel_permissions_roles` ADD CONSTRAINT `fk_rel_permissions_roles_id_roles` FOREIGN KEY (`id_roles`) REFERENCES `roles` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `rel_roles_users` ADD CONSTRAINT `fk_rel_roles_users_id_roles` FOREIGN KEY (`id_roles`) REFERENCES `roles` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `rel_roles_users` ADD CONSTRAINT `fk_rel_roles_users_id_users` FOREIGN KEY (`id_users`) REFERENCES `users` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `rel_sections_hierarchy` ADD CONSTRAINT `fk_rel_sections_hierarchy_id_child_section` FOREIGN KEY (`id_child_section`) REFERENCES `sections` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `rel_sections_hierarchy` ADD CONSTRAINT `fk_rel_sections_hierarchy_id_parent_section` FOREIGN KEY (`id_parent_section`) REFERENCES `sections` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `rel_styles_allowed_relationships` ADD CONSTRAINT `fk_rel_styles_allowed_id_child_style` FOREIGN KEY (`id_child_style`) REFERENCES `styles` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `rel_styles_allowed_relationships` ADD CONSTRAINT `fk_rel_styles_allowed_id_parent_style` FOREIGN KEY (`id_parent_style`) REFERENCES `styles` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `revision_changes` ADD CONSTRAINT `fk_revision_changes_id_after_values` FOREIGN KEY (`id_after_values`) REFERENCES `revision_values` (`id`)
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `revision_changes` ADD CONSTRAINT `fk_revision_changes_id_before_values` FOREIGN KEY (`id_before_values`) REFERENCES `revision_values` (`id`)
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `revision_changes` ADD CONSTRAINT `fk_revision_changes_id_languages` FOREIGN KEY (`id_languages`) REFERENCES `languages` (`id`) ON DELETE RESTRICT
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `revision_changes` ADD CONSTRAINT `fk_revision_changes_id_revisions` FOREIGN KEY (`id_revisions`) REFERENCES `revisions` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `revisions` ADD CONSTRAINT `fk_revisions_id_impersonating_users` FOREIGN KEY (`id_impersonating_users`) REFERENCES `users` (`id`) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `revisions` ADD CONSTRAINT `fk_revisions_id_operations` FOREIGN KEY (`id_operations`) REFERENCES `lookups` (`id`)
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `revisions` ADD CONSTRAINT `fk_revisions_id_owner_users` FOREIGN KEY (`id_owner_users`) REFERENCES `users` (`id`) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `revisions` ADD CONSTRAINT `fk_revisions_id_revision_kinds` FOREIGN KEY (`id_revision_kinds`) REFERENCES `lookups` (`id`)
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `revisions` ADD CONSTRAINT `fk_revisions_id_scheduled_jobs` FOREIGN KEY (`id_scheduled_jobs`) REFERENCES `scheduled_jobs` (`id`) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `revisions` ADD CONSTRAINT `fk_revisions_id_sources` FOREIGN KEY (`id_sources`) REFERENCES `lookups` (`id`)
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `revisions` ADD CONSTRAINT `fk_revisions_id_transactions` FOREIGN KEY (`id_transactions`) REFERENCES `transactions` (`id`) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `revisions` ADD CONSTRAINT `fk_revisions_id_users` FOREIGN KEY (`id_users`) REFERENCES `users` (`id`) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `role_data_access` ADD CONSTRAINT `fk_role_data_access_id_resource_types` FOREIGN KEY (`id_resource_types`) REFERENCES `lookups` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `role_data_access` ADD CONSTRAINT `fk_role_data_access_id_roles` FOREIGN KEY (`id_roles`) REFERENCES `roles` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `roles` ADD CONSTRAINT `fk_roles_id_deleted_by_users` FOREIGN KEY (`id_deleted_by_users`) REFERENCES `users` (`id`) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `scheduled_job_recipients` ADD CONSTRAINT `FK_FBF34CC65A3497EA` FOREIGN KEY (`id_scheduled_jobs`) REFERENCES `scheduled_jobs` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `scheduled_job_recipients` ADD CONSTRAINT `FK_FBF34CC6FA06E4D9` FOREIGN KEY (`id_users`) REFERENCES `users` (`id`) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `scheduled_job_reminders` ADD CONSTRAINT `fk_scheduled_job_reminders_id_data_tables` FOREIGN KEY (`id_data_tables`) REFERENCES `data_tables` (`id`) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `scheduled_job_reminders` ADD CONSTRAINT `fk_scheduled_job_reminders_id_parent_scheduled_jobs` FOREIGN KEY (`id_parent_scheduled_jobs`) REFERENCES `scheduled_jobs` (`id`) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `scheduled_job_reminders` ADD CONSTRAINT `fk_scheduled_job_reminders_id_scheduled_jobs` FOREIGN KEY (`id_scheduled_jobs`) REFERENCES `scheduled_jobs` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `scheduled_job_runner_settings` ADD CONSTRAINT `FK_F1E53295D29D97A` FOREIGN KEY (`id_updated_by_users`) REFERENCES `users` (`id`) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `scheduled_jobs` ADD CONSTRAINT `FK_67522AEC1B7D3B9A` FOREIGN KEY (`id_action_trigger_logs`) REFERENCES `action_trigger_logs` (`id`) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `scheduled_jobs` ADD CONSTRAINT `FK_67522AECBB38B554` FOREIGN KEY (`id_subject_users`) REFERENCES `users` (`id`) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `scheduled_jobs` ADD CONSTRAINT `fk_scheduled_jobs_id_actions` FOREIGN KEY (`id_actions`) REFERENCES `actions` (`id`) ON DELETE RESTRICT
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `scheduled_jobs` ADD CONSTRAINT `fk_scheduled_jobs_id_data_rows` FOREIGN KEY (`id_data_rows`) REFERENCES `data_rows` (`id`) ON DELETE RESTRICT
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `scheduled_jobs` ADD CONSTRAINT `fk_scheduled_jobs_id_data_tables` FOREIGN KEY (`id_data_tables`) REFERENCES `data_tables` (`id`) ON DELETE RESTRICT
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `scheduled_jobs` ADD CONSTRAINT `fk_scheduled_jobs_id_job_status` FOREIGN KEY (`id_job_status`) REFERENCES `lookups` (`id`) ON DELETE RESTRICT
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `scheduled_jobs` ADD CONSTRAINT `fk_scheduled_jobs_id_job_types` FOREIGN KEY (`id_job_types`) REFERENCES `lookups` (`id`) ON DELETE RESTRICT
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `scheduled_jobs` ADD CONSTRAINT `fk_scheduled_jobs_id_users` FOREIGN KEY (`id_users`) REFERENCES `users` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `section_properties` ADD CONSTRAINT `fk_section_properties_id_fields` FOREIGN KEY (`id_fields`) REFERENCES `fields` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `section_properties` ADD CONSTRAINT `fk_section_properties_id_sections` FOREIGN KEY (`id_sections`) REFERENCES `sections` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `sections` ADD CONSTRAINT `fk_sections_id_styles` FOREIGN KEY (`id_styles`) REFERENCES `styles` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `style_groups` ADD CONSTRAINT `FK_DAC8C7AA32185F01` FOREIGN KEY (`id_plugins`) REFERENCES `plugins` (`id`) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `styles` ADD CONSTRAINT `fk_styles_id_plugins` FOREIGN KEY (`id_plugins`) REFERENCES `plugins` (`id`) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `styles` ADD CONSTRAINT `fk_styles_id_render_target` FOREIGN KEY (`id_render_target`) REFERENCES `lookups` (`id`) ON DELETE RESTRICT
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `styles` ADD CONSTRAINT `fk_styles_id_style_groups` FOREIGN KEY (`id_style_groups`) REFERENCES `style_groups` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `system_update_operations` ADD CONSTRAINT `FK_6FB368695334FEBE` FOREIGN KEY (`id_requested_by_users`) REFERENCES `users` (`id`) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `texts` ADD CONSTRAINT `fk_texts_id_languages` FOREIGN KEY (`id_languages`) REFERENCES `languages` (`id`) ON DELETE RESTRICT
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `texts` ADD CONSTRAINT `fk_texts_id_text_owner_kinds` FOREIGN KEY (`id_text_owner_kinds`) REFERENCES `lookups` (`id`)
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `transactions` ADD CONSTRAINT `FK_EAA81A4CFA06E4D9` FOREIGN KEY (`id_users`) REFERENCES `users` (`id`) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `transactions` ADD CONSTRAINT `fk_transactions_id_transaction_by` FOREIGN KEY (`id_transaction_by`) REFERENCES `lookups` (`id`) ON DELETE RESTRICT
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `transactions` ADD CONSTRAINT `fk_transactions_id_transaction_types` FOREIGN KEY (`id_transaction_types`) REFERENCES `lookups` (`id`) ON DELETE RESTRICT
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `user_2fa_codes` ADD CONSTRAINT `fk_user_2fa_codes_id_users` FOREIGN KEY (`id_users`) REFERENCES `users` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `user_navigation_state` ADD CONSTRAINT `fk_user_navigation_state_id_pages` FOREIGN KEY (`id_pages`) REFERENCES `pages` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `user_navigation_state` ADD CONSTRAINT `fk_user_navigation_state_id_platform` FOREIGN KEY (`id_platform`) REFERENCES `lookups` (`id`)
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `user_navigation_state` ADD CONSTRAINT `fk_user_navigation_state_id_users` FOREIGN KEY (`id_users`) REFERENCES `users` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `users` ADD CONSTRAINT `fk_users_id_languages` FOREIGN KEY (`id_languages`) REFERENCES `languages` (`id`) ON DELETE RESTRICT
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `users` ADD CONSTRAINT `fk_users_id_status` FOREIGN KEY (`id_status`) REFERENCES `lookups` (`id`) ON DELETE RESTRICT
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `users` ADD CONSTRAINT `fk_users_id_timezones` FOREIGN KEY (`id_timezones`) REFERENCES `lookups` (`id`) ON DELETE RESTRICT
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `users` ADD CONSTRAINT `fk_users_id_user_types` FOREIGN KEY (`id_user_types`) REFERENCES `lookups` (`id`) ON DELETE RESTRICT
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `validation_code_groups` ADD CONSTRAINT `fk_validation_code_groups_code` FOREIGN KEY (`code`) REFERENCES `validation_codes` (`code`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `validation_code_groups` ADD CONSTRAINT `fk_validation_code_groups_id_groups` FOREIGN KEY (`id_groups`) REFERENCES `groups` (`id`) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `validation_codes` ADD CONSTRAINT `fk_validation_codes_id_users` FOREIGN KEY (`id_users`) REFERENCES `users` (`id`) ON DELETE CASCADE
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('The install root is irreversible: create a new database instead.');
    }
}
