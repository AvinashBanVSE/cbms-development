# Requirement matrix maintenance

`Documentation/Development/Backlog/authorization-development-backlog.md` remains the only authoritative status register. Its `CBMS_REQUIREMENT_MATRIX` block is the only current requirement inventory; do not create a second register.

Run the credential-free structural validator from the repository root:

```sh
python3 backend/tools/requirement-matrix/validate_matrix.py
```

Run the focused validator tests:

```sh
python3 -m unittest discover -s backend/tools/requirement-matrix/tests -v
```

The version 3 schema separates canonical requirements/scenarios from normalized applicability scopes and allocation groups. A canonical item identifies the normative document and exact clause. A scope names its category and exact Backend package set; ownership is checked against the package inventory. An allocation group contains one evidence/status state for that exact scope. The validator expands groups to requirement/package pairs and checks the before/after canonical, scenario and pair digests so normalization cannot silently drop an obligation.

Groups with multiple packages may share references or an unassessed state. They cannot claim implemented, passed, integrated or accepted status from shared evidence. Use a package-specific allocation group when actual consumer behavior or acceptance differs. `SHARED_REFERENCE_ONLY` records shared paths; it does not certify package enforcement. Independent acceptance remains bound to evidence references and exact package scope.

For each functional development batch, reconcile only affected scopes and their cross-package consumers. Preserve prior evidence and aliases, bind new test results and integration evidence to a full non-zero 40-character lowercase revision, and leave absent evidence explicitly unverified. Never change implementation, execution, integration, or acceptance states based solely on file presence. Update dependency and migration references when the owning source changes. Run the structural validator and focused validator tests, then review the changed matrix block and path/status diff before publication.

`PASSED` test execution requires test-source status `PRESENT` and test file references. `ACCEPTED` package-specific allocation status requires `IMPLEMENTED` application source, `PRESENT` test source, `PASSED` test execution, `INTEGRATED` status, and acceptance evidence references. There is no implicit acceptance exception. Client-only and integrated-only requirements use their explicit applicability scopes rather than an exception to package acceptance prerequisites.

Revision checks validate only the shape of a non-zero, full 40-character lowercase hexadecimal revision. They do not resolve the value to an actual Git commit, verify that the referenced source matches that commit, or prove that a test or integration ran. Evidence and acceptance claims still require independent source and execution evidence review.

Each `protected_runtime_dependencies` value is an array. Every dependency entry is an object with non-empty string `name` and `purpose` fields; names are unique within that allocation. This validates register structure only and does not attest to an available or qualified runtime.

### Controlled inventory maintenance

The existing `normalization_audit.before` and `.after` snapshots are historical evidence. Keep their existing values unchanged. The separate `maintenance_baseline.inventory_state` freezes the post-normalization inventory, including canonical and scenario digests, expanded requirement/package pair digest, package and legacy counts, allocation-group and applicability-scope digests/counts, and normative-family counts. `maintenance_history` starts empty and is append-only.

When an approved requirement or scenario is added, applicability is corrected, or allocation groups change:

1. Update the canonical records, scopes, allocations, and current normative-family counts as supported by the authoritative source.
2. Append one `maintenance_history` object with a unique `change_id`, concise `reason`, one or more supported `change_types`, and exact `previous_state` and `resulting_state` snapshots. Supported types are `REQUIREMENT_ADDED`, `SCENARIO_ADDED`, `APPLICABILITY_CORRECTED`, and `ALLOCATION_GROUPS_CHANGED`; the validator confirms each declared type corresponds to the recorded state delta.
3. Leave `maintenance_baseline` and all historical `normalization_audit` values unchanged. The next history entry’s `previous_state` must equal the previous entry’s `resulting_state`; the last resulting state must equal the current matrix inventory.
4. Review the Git diff to confirm that prior history was only appended to and that its new snapshots match the change. The validator checks state shape, digest continuity, current-state equality, and preserved package/legacy boundaries. It does not verify Git commit existence or source-level correctness; Git history and normal review supply that context.
5. Run the structural validator and focused tests, then inspect the complete proposed diff before publication.

The validator checks package coverage, stable/unique identifiers, normalized applicability scopes, expanded pair preservation, mandatory scenario allocations, legacy aliases, file references, status/evidence consistency, dependency acyclicity, and exact migration-file inventory. The migration inventory records extracted schema-object names and separates direct register links from unassessed ownership/mapping. It does not execute migration code.

Six Group 14 gates are recorded as Client or integrated scope and intentionally have no Backend allocation. Client-only evidence must not be counted as Backend completion. Backend-relevant gates retain their exact package allocations.

Structural validation cannot prove normative completeness, correct business semantics, source behavior, test execution, migration safety, qualification, or independent acceptance. Continue clause-by-clause reconciliation against the authoritative documents and the existing Roadmap gates. For each newly applicable source clause, preserve its exact locator, allocate it to each applicable Backend package, attach only verified source/test/migration references, and leave unsupported evidence states unverified.

## P03-005 bounded reconciliation evidence

`reconciliation-ledger.json` records the 18 still-open source scopes from the accepted v3 matrix, the exact authoritative source-file SHA-256, section heading/line inventory, and current canonical entries and allocations whose authority points to each file. It is supporting evidence only; the backlog matrix remains the sole status register. The ledger explicitly marks all 18 scopes OPEN because entry presence, heading inventory, and existing rule/scenario totals do not prove clause-level applicability or package coverage. No requirements or package allocations were inferred to close these gaps. P03 normative reconciliation therefore remains incomplete.

## Group 15 Support allocation reconciliation

Group 15 is allocated from its normative tables, not from the shared source locator or historical package fallback. The 58 Support rules use the explicit Primary package(s) in §24, restricted to the existing GF-01A through GF-10D Backend inventory. The 64 acceptance scenarios use the union of the packages assigned to the exact rules listed in each §23 scenario row. This preserves common authorization/control responsibilities where the rule crosswalk explicitly names them, without assigning unrelated Support scenarios to every package. Each allocation remains UNASSESSED until its package evidence is reconciled.

The validator checks every Group 15 rule allocation against §24 and every scenario allocation against its §23 rule references. Focused tests reject an exclusive GF-04D fallback for SUP.R039 and SUP.S060. The approved inventory-maintenance history records the applicability and allocation change. Historical normalization snapshots remain unchanged. Review the normative tables and resulting pairs whenever Group 15 changes.
