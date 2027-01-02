# CBMS Standard Development Environment Specification

## Purpose and authority

This specification defines the repeatable local prerequisites for authorized CBMS Backend development and focused testing. It does not authorize implementation, branch synchronization, publication, migrations, database provisioning, production access, paid services, or Goal activation. The Project Owner retains restart authority. Package owners retain their current ownership. Each developer uses an assigned persistent workspace and an independently isolated test database.

## Required toolchain

- PHP 8.4 with Composer platform requirements satisfied from the repository's committed lockfile.
- Composer version compatible with the lockfile.
- PostgreSQL 17 client and server tools for approved isolated testing.
- The locked PHPUnit, PHPStan and Pint binaries from `backend/vendor/bin`.
- Python 3 with the standard library for the credential-free Requirement Matrix validator and tests.
- Git with the assigned owner branch, verified remote and upstream, and repository safeguards intact.

The current managed bundle is `/workspace/cbms-dev-tools-v2`. It is an existing environment-provisioner artifact, not a repository-managed installer. Preserve and reuse it when available. Do not download packages, change its contents, or create replacement credentials under this procedure. `activate` sets the tool paths and library environment. Never print credential files or full environment dumps.

## Standard startup and checks

Start from a clean Bash shell and the developer's persistent checkout. First record `git rev-parse --show-toplevel`, branch, HEAD, tree, upstream, and staged, unstaged, untracked, ignored, stash, and worktree inventory. Preserve any local work before continuing. Do not use a disposable remediation worktree as a developer workspace.

After confirming the assigned branch and expected upstream through the owner's receipt, run:

```bash
cd backend
bash tools/dev-runtime/check-environment --branch development/codex-a --upstream origin/development/codex-a
```

Replace the branch for the assigned owner. The check fails on a wrong/detached branch, missing or unexpected upstream, local divergence, uncommitted/untracked files, unavailable managed tools, PHP other than 8.4, PostgreSQL tools other than 17, missing vendor autoload, or Composer lock platform failures. It does not fetch or push. It does not start or alter PostgreSQL, disclose credentials, inspect Goal state, or prove persistence after restart. Owners must retain the raw safe command result with revision-bound evidence.

For the Requirement Matrix, from repository root run:

```bash
python3 backend/tools/requirement-matrix/validate_matrix.py
python3 -m unittest discover -s backend/tools/requirement-matrix/tests -v
```

For an authorized focused database test only, use the existing provisioned runtime and its existing safeguards:

```bash
cd backend
bash tools/dev-runtime/start-db
source tools/dev-runtime/testenv fixture
bash tools/prepublish.sh --verify-db
php vendor/bin/phpunit <focused-test>
```

Use `runtime` instead of `fixture` for restricted-runtime verification. Never invoke migrations in startup or test preparation. The existing `migrate-db` workflow is only for a separately authorized migration qualification. No command in this specification is permission to use it.

## Database isolation and identity

An approved managed environment must supply a dedicated private cluster, database, non-production marker and three separate roles for migration, fixture and restricted application runtime. The provisioner creates and owns credentials, initializes the disposable cluster, applies an explicitly authorized migration set, then transfers schema ownership to the fixture identity. Keep private directory mode `0700` and credential, marker and key file modes `0600`, owned by the executing account. The current scripts read the endpoint from PostgreSQL's process metadata, verify readiness and role separation, and reject unavailable prerequisites.

Each developer must have a separate mutable cluster or an independently provisioned non-sharing equivalent. Do not share a writable test database across developers. Verify database name, marker, host, port, owner and effective grants using the supported attestation command before testing. Runtime must not own schema or hold migration privileges. If identity, isolation, persistence, ownership or role evidence is absent, stop database work and ask the managed environment provisioner for a safe environment. Never infer isolation from a directory or environment name. Never connect to production or staging.

## Git and publication safeguards

Each developer must establish account identity, repository access, assigned branch, upstream, branch protection, required reviews, secret-safe hooks and publication permissions in an individual receipt. Do not embed credentials in scripts, arguments, logs or Git configuration. `check-environment` is a local clean-state check. It does not prove account identity, write permission, remote branch protection or absence of push-triggered workflows. Before any publication, verify those controls and the no-cost condition separately. Without proof, keep the commit local. Never reset, force-push, rewrite, merge or synchronize branches under this specification.

## Persistence and recovery

Use the approved persistent workspace for developer work. Before changing a checkout or branch, make a recoverable copy using the authorized preservation procedure, hash its contents and restore it in a separate temporary location for exact comparison. Record local-only commits, worktrees, index, ignored work and stashes. Do not delete the source checkout as part of a test. The runtime bundle is separately provisioned; persistence across a machine restart is only claimed after an actual authorized restart check.

## Failure and escalation

Stop on baseline drift, unknown local changes, mismatched owner or branch, unavailable dependencies, wrong PostgreSQL major version, failed lock platform check, missing isolation marker, privilege mismatch, ambiguous endpoint, unexpected runtime processes, or any suspected production/staging connection. Preserve evidence and report the exact failing condition. Do not silently substitute system tools or another database. No paid replacement is permitted.

## Qualification boundaries

Passing the environment check establishes tool availability and lock compatibility only. It does not establish application correctness, functional test passage, database isolation, schema qualification, migration safety, branch authorization, Goal/session state, independent acceptance, or formal release qualification. Record each separately under the existing Status Register and P04/P08/P09 gates.
