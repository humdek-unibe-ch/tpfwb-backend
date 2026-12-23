# Known Slow Tests Register

Audience: Developers and technical operators.
Status: active.
Applies to: TPF Workbench Symfony backend.
Last verified: 2026-12-23 (one chain test, one guard test, a dedicated test per new migration); 2026-11-30 (golden and certification tests exist; migration test list is no longer complete).
Source of truth: Runtime code, configuration, migrations, and tests in this repository.

Any test slower than **10 seconds** must be listed here with its location, the reason it is slow, its expected wall-clock, and the tier it runs in (PR / release / nightly). A test that grows beyond its expected wall-clock by 1.5× without justification must be split or moved to a higher tier in the same PR.

This keeps the PR-tier suite under control (canonical rule 19: PR-tier suites complete in under 10 minutes per repo).

| Test | Location | Reason | Expected | Tier | Status |
| --- | --- | --- | --- | --- | --- |
| `FormActionJobChainTest` | `tests/Golden/FormActionJobChainTest.php` | Boots the kernel and runs the full form → action → scheduled-job chain twice. | ~0.5 s locally (well under the 10 s threshold) | PR | Implemented — listed for visibility; **not currently slow** |
| `PageVersioningWorkflowTest` | `tests/Golden/PageVersioningWorkflowTest.php` | Page create → version → publish → cache-invalidation chain. | ~7 s | PR | Implemented |
| `CertFixturePluginCertificationTest`, `SurveyJsPluginCertificationTest` (base `InstallLifecycleCertificationTestCase`) | `tests/Certification/` | Real plugin install lifecycle against the host. | ~12 s | Certification suite in `backend-tests.yml` | Implemented |
| `form-action-job.spec.ts` | frontend `e2e/golden/` | Playwright browser run of the golden workflow + perf budgets. | ~25 s | Release | Implemented |
| `form-action-job.yaml` | mobile `e2e/golden/` | Maestro device flow of the golden workflow. | ~45 s | Release (self-hosted macOS only) | Implemented |

## Migration round-trip coverage

The migration suite (`composer test:migration`, `#[Group('migration')]`, run in
`migration-test.yml` on MySQL 8.4 and 9.1) has:

- **Chain round-trip** — `tests/Integration/Migrations/MigrationChainRoundTripTest.php`
  migrates the whole chain to `latest`, runs `doctrine:schema:validate`, then
  round-trips the head migration. The two install-root migrations are irreversible.
- **Guard test** — `tests/Support/MigrationRoundTripGuardTest.php`.
- **Dedicated per-migration round-trip** — a new Doctrine migration gets its own
  `Version<timestamp>RoundTripTest.php` in `tests/Integration/Migrations/`
  (backend `AGENTS.md`). Each reverts just that migration mid-chain and re-applies
  it.

The whole group is release-tier, never on the PR gate. Locally:
`python concepts/tools/migration-shards.py`.

## How to measure

```bash
# Per-test timing for a suite
php bin/phpunit --testsuite=Golden --testdox

# PHPUnit can rank the slowest tests
php bin/phpunit --testsuite=Golden --log-junit build/phpunit/golden.junit.xml
```

When adding a test that crosses 10 s:

1. Add a row above (name, location, reason, expected, tier).
2. Tag it `@group golden` (or move it to the release/nightly tier) so it does not bloat the PR gate.
3. If it is genuinely a workflow test, put it under `tests/Golden/`.
