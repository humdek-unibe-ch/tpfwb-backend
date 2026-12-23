# Deployment Process

Audience: Developers and technical operators.
Status: active.
Applies to: TPF Workbench Symfony backend.
Last verified: 2026-12-23 (rewritten: the manual SelfHelp 1 deployment is gone, F662).
Source of truth: `migrations/`, `db/seed/`, `docker/`, `.github/workflows/`, and the manager repository.

Production instances are installed and updated by the TPF Workbench Manager from signed registry releases (Docker images). Nobody copies code or runs SQL files on a server by hand.

## Where each step is described

| Step | Document |
| --- | --- |
| How the repositories and releases fit together | [../operations/platform-and-plugin-ecosystem.md](../operations/platform-and-plugin-ecosystem.md) |
| Release a version | [../operations/ecosystem-release-and-update-runbook.md](../operations/ecosystem-release-and-update-runbook.md) |
| How the images are built and published | [../operations/docker-release-pipeline.md](../operations/docker-release-pipeline.md) |
| Install, update, back up and restore an instance | the manager repository, `docs/operator/` (`install.md`, `update.md`, `backup-restore.md`) |
| Version numbers | [07-versioning-strategy.md](./07-versioning-strategy.md) |

An update by the manager makes a backup, closes the site, runs the migrations, reinstalls the plugins and opens the site again after the health check. To go back, restore the backup: migrations are not run backwards.

## Database

A fresh install runs `migrations/Version20261222090234.php` (schema) and `migrations/Version20261222090237.php` (rows from `db/seed/`), then every later migration. After the run the system pages are published. No stored procedure exists.

- The supported version is MySQL 8.4; 9.1 is also tested (D345).
- Before release 0.1.0 a schema or seed change may be made in these two files. After it, only in a new generated migration.
- An existing database from before 2026-12 is created again with `composer fresh-test-install`. **It drops the database.**

## Without the manager

For a development machine or another install without the manager, the database steps are:

```bash
php bin/console doctrine:migrations:status
php bin/console doctrine:migrations:migrate --no-interaction
php bin/console doctrine:schema:validate
php bin/console cache:clear --env=prod
```

A successful migration run clears the API route and permission caches itself. The daily workflow is in [14-development-workflow.md](./14-development-workflow.md).
