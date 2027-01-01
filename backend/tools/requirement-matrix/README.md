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

For each functional development batch, reconcile only affected scopes and their cross-package consumers. Preserve prior evidence and aliases, bind new test results and integration evidence to the exact 40-character commit SHA, and leave absent evidence explicitly unverified. Never change implementation, execution, integration, or acceptance states based solely on file presence. Update dependency and migration references when the owning source changes. Run the structural validator and focused validator tests, then review the changed matrix block and path/status diff before publication.

The validator checks package coverage, stable/unique identifiers, normalized applicability scopes, expanded pair preservation, mandatory scenario allocations, legacy aliases, file references, status/evidence consistency, dependency acyclicity, and exact migration-file inventory. The migration inventory records extracted schema-object names and separates direct register links from unassessed ownership/mapping. It does not execute migration code.

Six Group 14 gates are recorded as Client or integrated scope and intentionally have no Backend allocation. Client-only evidence must not be counted as Backend completion. Backend-relevant gates retain their exact package allocations.

Structural validation cannot prove normative completeness, correct business semantics, source behavior, test execution, migration safety, qualification, or independent acceptance. Continue clause-by-clause reconciliation against the authoritative documents and the existing Roadmap gates. For each newly applicable source clause, preserve its exact locator, allocate it to each applicable Backend package, attach only verified source/test/migration references, and leave unsupported evidence states unverified.

## P03-005 bounded reconciliation evidence

`reconciliation-ledger.json` records the 18 still-open source scopes from the accepted v3 matrix, the exact authoritative source-file SHA-256, section heading/line inventory, and current canonical entries and allocations whose authority points to each file. It is supporting evidence only; the backlog matrix remains the sole status register. The ledger explicitly marks all 18 scopes OPEN because entry presence, heading inventory, and existing rule/scenario totals do not prove clause-level applicability or package coverage. No requirements or package allocations were inferred to close these gaps. P03 normative reconciliation therefore remains incomplete.
