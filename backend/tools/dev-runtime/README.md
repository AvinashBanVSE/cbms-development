# Managed CBMS development runtime

These tools use the managed environment's private PostgreSQL runtime and credential files. They contain no credentials, marker values, environment IDs, or fixed PostgreSQL port. They fail closed if the managed runtime prerequisites are missing.

## Managed prerequisites

The Cloud environment must provide a trusted runtime bundle discoverable as `cbms-dev-tools-v2` beside the repository, or through `CBMS_DEV_TOOLS_DIR`. The bundle must include `activate`, PostgreSQL 17 client/server tools, the private isolated database directory, and private `migrator`, `fixture`, `runner`, `marker`, and `key` files. The environment provisioner owns those files and must keep the private directory mode `0700` and credential/marker/key files mode `0600`. The active PostgreSQL endpoint is read from its `postmaster.pid` after `pg_ctl` and `pg_isready` checks.

Initial provisioning of the private cluster and credentials remains the managed environment provisioner's responsibility; it runs the repository migrations and hands schema ownership to the fixture identity. The version-controlled `start-db` command only starts an already-provisioned private cluster and attests fixture/runtime roles. It never creates a database or migrates. Do not use these scripts with a production, shared, or unverified database. If the managed runtime bundle or isolated database is unavailable, stop and have the environment provisioned; do not create credentials or substitute another database locally.

## Focused test startup

From a clean Bash shell in the repository:

```bash
cd backend
bash tools/dev-runtime/start-db
source tools/dev-runtime/testenv fixture
bash tools/prepublish.sh --verify-db
php vendor/bin/phpunit <focused-test>
```

For restricted-runtime security checks:

```bash
cd backend
bash tools/dev-runtime/start-db
source tools/dev-runtime/testenv runtime
bash tools/prepublish.sh --verify-db
composer test:runtime
```

## Migrations

Run an authorized migration only through:

```bash
cd backend
bash tools/dev-runtime/migrate-db
```

The helper first attests runtime and fixture isolation. It temporarily grants schema `CREATE` to the migration identity, verifies that identity, and runs migrations. On success, failure, or handled termination, it reassigns migration-owned objects to the fixture identity, restores fixture schema ownership, revokes migration `CREATE`, and verifies fixture/runtime attestation. It preserves the migration command's exit status unless cleanup or post-migration attestation fails, in which case it exits nonzero with a cleanup diagnostic. Do not run migrations directly or run `migrate-db` before the managed database has been provisioned.

The repository tools do not install PHP, Composer, PostgreSQL, the managed database cluster, private credentials, or backend dependencies. Provision backend dependencies from `composer.lock` in the environment before database checks.
