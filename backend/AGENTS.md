# CBMS Backend Agent Adapter

The repository-wide `AGENTS.md` and `Instructions.md` are authoritative. Read them first, then read `Documentation/README.md` and the applicable approved requirements. This file is a scoped navigation adapter for work under `backend/`; it does not override root governance or authorize application development.

## Backend environment

The backend is a Laravel 13 API-only scaffold. Verify the installed PHP and Composer versions before version-sensitive work:

```sh
php -v
composer -V
php artisan --version
```

Use the existing `composer.lock` and `.env.example`. Do not install, update, remove, or publish dependencies without explicit task authority. Do not run `composer` scripts, Artisan setup, migrations, seeders, cache-clearing commands, or database operations unless the task explicitly authorizes their side effects and the environment is identified as an isolated development context.

## Development boundary

Do not install Laravel Boost into the CBMS backend. The qualified Laravel skills are already available under the repository `.agents/skills/` tree. Do not initialize the frontend, add MCP/plugin/hook integrations, or implement CBMS business functionality under a preparation-only task.

For authorized backend implementation, follow the approved Laravel 13 API-only, PostgreSQL, domain-oriented Modular Monolith, centralized authorization, tenant-isolation, Secure Error Disclosure, testing, coverage, and recovery requirements. Verify version-sensitive Laravel behavior against official Laravel documentation and inspect relevant source, consumers, and tests before changing files.

## Development and pre-publication checks

Follow Instructions §§7 and 9. Use the [managed development runtime tooling](tools/dev-runtime/README.md) from this checkout; reuse the working runtime. Write tests with source and record deferred checks. The following checks govern formal publication readiness.

Use the credential-free scripts in [`tools/dev-runtime/README.md`](tools/dev-runtime/README.md) for managed test-runtime startup, identity selection, endpoint discovery, and database attestation. From `backend/`, run `bash tools/dev-runtime/start-db`, then source `tools/dev-runtime/testenv fixture` for focused fixture tests or `tools/dev-runtime/testenv runtime` for restricted-runtime checks. Run authorized migrations only through `tools/dev-runtime/migrate-db`, which performs temporary migration privilege elevation, ownership handoff, revocation, and post-migration attestation. The managed environment must provision the private PostgreSQL runtime and credentials; stop if those prerequisites are unavailable. For formal qualification in a qualified isolated environment with dependencies installed from `composer.lock`, run `bash tools/prepublish.sh --static` before formal publication: it audits locked dependencies, applies Pint, then checks Pint and PHPStan. The roles remain distinct: `cbms_test_migrator` receives DDL authority only during migration; `cbms_test_fixture` owns objects after migration and is used only for owner-authorized schema/integrity tests; `cbms_test_runner` has no object ownership, table/sequence privileges or schema-create permission and is the restricted runtime identity. None may be a database owner, superuser, createdb/createrole/bypassrls role, member of another role, or connect to another non-template application database. Do not add permissive RLS policies to simulate serving access: GF-02B tables remain default-deny until their owning operations qualify exact evaluator-bound policies. CI must run the same PostgreSQL 17 identity split and explicit runtime denial tests. Never present owner-authorized suite results as restricted-runtime evidence.

If PHP or Composer is unavailable, record the limitation and continue independent source work. Require complete exact-revision Backend CI (PostgreSQL 17 migrations, tests, coverage ≥90%, Pint, PHPStan and dependency checks) for publication. Correct and recheck failures. Do not add intentionally failing diagnostic tests; use local `vendor/bin/pint --test -v` / `vendor/bin/phpstan analyse -v` or the CI job logs to obtain actionable diagnostics. Keep independent acceptance separate from CI success.

GF-02B business/tenant tables are non-serving and enable RLS without runtime policies. A table-owning migration connection can create isolated fixtures; a separate runtime role must remain denied until qualified evaluator-bound policies and per-table operations are verified at their owning packages. Never treat the Owner Registry, structural Parent or Provider relationship as tenant access authority.
