import sys
import tempfile
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
from validate_matrix import PACKAGES, OWNERS, inventory_state, read_register, validate_matrix, validate_support_crosswalk


class MatrixValidationTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.root = Path(self.temp.name)
        (self.root / "src").mkdir()
        (self.root / "tests").mkdir()
        (self.root / "src/example.php").write_text("<?php\n", encoding="utf-8")
        (self.root / "tests/example.php").write_text("<?php\n", encoding="utf-8")
        all_packages = list(PACKAGES)
        package_owner_map = {package: OWNERS[package] for package in all_packages}
        pair_count = len(all_packages) * 2
        canonical_ids = ["TEST.R001", "TEST.S001"]
        scenario_ids = ["TEST.S001"]
        import hashlib
        def ids_hash(values):
            return hashlib.sha256(("\n".join(sorted(values)) + "\n").encode()).hexdigest()
        def pair_hash():
            pairs = sorted((rid, package) for rid in canonical_ids for package in all_packages)
            return hashlib.sha256("".join(f"{rid}\t{package}\n" for rid, package in pairs).encode()).hexdigest()
        pair_sha = pair_hash()
        digest = ids_hash(canonical_ids)
        scenario_digest = ids_hash(scenario_ids)
        self.matrix = {
            "version": 3,
            "repository": "AvinashBanVSE/cbms-development",
            "baseline": {"branch": "integration/a16-backend-consolidation", "commit": "a" * 40},
            "inventory_status": "INVENTORIED",
            "remaining_normative_reconciliation": [
                {"document": "src/example.php", "clause_scope": "§1", "gap": "Fixture scope"}
            ],
            "packages": [
                {"id": package, "owner": OWNERS[package], "roadmap_clause": "Roadmap §4",
                 "dependencies": []} for package in PACKAGES
            ],
            "requirements": [
                {"id": "TEST.R001", "kind": "requirement",
                 "authority": {"document": "src/example.php", "clause": "§1"},
                 "title": "Test requirement", "scenario_refs": ["TEST.S001"],
                 "applicability_scope_ids": ["SCOPE.ALL"]},
                {"id": "TEST.S001", "kind": "scenario",
                 "authority": {"document": "tests/example.php", "clause": "Test case 1"},
                 "title": "Test scenario", "scenario_refs": [],
                 "applicability_scope_ids": ["SCOPE.ALL"]},
            ],
            "applicability_scopes": [{"id": "SCOPE.ALL", "category": "BACKEND_WIDE_SHARED_CONTROL",
                                      "package_ids": all_packages, "owner_by_package": package_owner_map}],
            "allocations": [
                self.allocation("TEST.R001", "SCOPE.ALL", all_packages, ["TEST.S001"], "AG-R"),
                self.allocation("TEST.S001", "SCOPE.ALL", all_packages, [], "AG-S"),
            ],
            "legacy_record_count": 0,
            "legacy_records": [],
            "migration_inventory": {"baseline_migration_file_count": 0, "records": []},
            "normalization_audit": {
                "before": {"canonical_requirement_count": 2, "canonical_ids_sha256": digest,
                           "mandatory_scenario_count": 1, "scenario_ids_sha256": scenario_digest,
                           "expanded_requirement_package_pair_count": pair_count,
                           "expanded_pair_sha256": pair_sha, "package_ids": sorted(PACKAGES),
                           "legacy_record_count": 0},
                "after": {"canonical_requirement_count": 2, "canonical_ids_sha256": digest,
                          "mandatory_scenario_count": 1, "scenario_ids_sha256": scenario_digest,
                          "expanded_requirement_package_pair_count": pair_count,
                          "expanded_pair_sha256": pair_sha, "package_ids": sorted(PACKAGES),
                          "legacy_record_count": 0},
                "allocation_group_count": 2, "expanded_package_pair_count": pair_count,
                "pair_preservation_verified": True,
            },
        }
        self.matrix["maintenance_baseline"] = {"inventory_state": inventory_state(self.matrix)}
        self.matrix["maintenance_history"] = []
    def tearDown(self):
        self.temp.cleanup()

    @staticmethod
    def allocation(requirement, scope, packages, scenarios, group_id):
        return {
            "requirement_id": requirement, "scope_id": scope, "package_ids": list(packages),
            "allocation_group_id": group_id, "evidence_scope": "NO_EVIDENCE",
            "applicability": "Explicit normalized test allocation", "scenario_refs": scenarios,
            "application_source_refs": [], "test_source_refs": [], "migration_refs": [],
            "protected_runtime_dependencies": [], "implementation_status": "UNASSESSED",
            "test_source_status": "UNASSESSED", "test_execution_status": "UNVERIFIED",
            "test_evidence_revision": None, "integration_status": "UNVERIFIED",
            "integration_evidence_revision": None, "independent_acceptance_status": "PENDING",
            "acceptance_evidence_refs": [], "blocker": None, "legacy_record_ids": [],
        }

    def errors(self):
        return validate_matrix(self.matrix, self.root)

    def record_change(self, change_id, change_types, mutation):
        previous_state = inventory_state(self.matrix)
        mutation()
        self.matrix["maintenance_history"].append({
            "change_id": change_id,
            "reason": "Focused validator maintenance regression fixture",
            "change_types": change_types,
            "previous_state": previous_state,
            "resulting_state": inventory_state(self.matrix),
        })

    def make_requirement_package_specific(self):
        package = PACKAGES[0]

        def mutation():
            shared = self.matrix["allocations"][0]
            others = [item for item in shared["package_ids"] if item != package]
            shared["scope_id"] = "SCOPE.OTHERS"
            shared["package_ids"] = others
            self.matrix["applicability_scopes"].extend([
                {"id": "SCOPE.OTHERS", "category": "EXPLICIT_MULTI_PACKAGE",
                 "package_ids": others,
                 "owner_by_package": {item: OWNERS[item] for item in others}},
                {"id": "SCOPE.ONE", "category": "PACKAGE_SPECIFIC",
                 "package_ids": [package], "owner_by_package": {package: OWNERS[package]}},
            ])
            single = dict(shared)
            single["scope_id"] = "SCOPE.ONE"
            single["package_ids"] = [package]
            single["allocation_group_id"] = "AG-R-PACKAGE"
            single["evidence_scope"] = "PACKAGE_SPECIFIC"
            self.matrix["allocations"].append(single)
            self.matrix["requirements"][0]["applicability_scope_ids"] = [
                "SCOPE.OTHERS", "SCOPE.ONE"]

        self.record_change("TEST-ALLOCATION-SPLIT",
                           ["APPLICABILITY_CORRECTED", "ALLOCATION_GROUPS_CHANGED"], mutation)
        return self.matrix["allocations"][-1]

    def test_accepts_complete_structural_inventory_with_unknown_evidence(self):
        self.assertEqual([], self.errors())

    def test_rejects_missing_package(self):
        self.matrix["packages"].pop()
        self.assertTrue(any("missing packages" in error for error in self.errors()))

    def test_rejects_duplicate_requirement_identity(self):
        self.matrix["requirements"].append(dict(self.matrix["requirements"][0]))
        self.assertTrue(any("duplicate requirement identity" in error for error in self.errors()))

    def test_rejects_unknown_allocation(self):
        self.matrix["allocations"][0]["package_ids"] = ["GF-99A"]
        self.assertTrue(any("package set differs from normalized scope" in error for error in self.errors()))

    def test_rejects_missing_structured_field(self):
        del self.matrix["allocations"][0]["migration_refs"]
        self.assertTrue(any("missing migration_refs" in error for error in self.errors()))

    def test_rejects_missing_source_or_test_file(self):
        self.matrix["allocations"][0]["test_source_refs"] = ["tests/missing.php"]
        self.matrix["allocations"][0]["test_source_status"] = "PRESENT"
        self.assertTrue(any("does not exist" in error for error in self.errors()))

    def test_rejects_unsupported_pass_claim_without_revision(self):
        row = self.matrix["allocations"][0]
        row["test_source_refs"] = ["tests/example.php"]
        row["test_source_status"] = "PRESENT"
        row["test_execution_status"] = "PASSED"
        self.assertTrue(any("non-zero full lowercase 40-character revision" in error
                            for error in self.errors()))

    def test_rejects_wrong_allocation_owner(self):
        self.matrix["applicability_scopes"][0]["owner_by_package"][PACKAGES[0]] = "F"
        self.assertTrue(any("owner map does not match" in error for error in self.errors()))


    def test_rejects_unallocated_canonical_requirement(self):
        self.matrix["allocations"] = [a for a in self.matrix["allocations"]
                                       if a["requirement_id"] != "TEST.S001"]
        self.matrix["requirements"][0]["scenario_refs"] = []
        self.matrix["allocations"][0]["scenario_refs"] = []
        self.assertTrue(any("unallocated canonical requirements" in error for error in self.errors()))

    def test_rejects_missing_mandatory_scenario_allocation(self):
        row = next(a for a in self.matrix["allocations"]
                   if a["requirement_id"] == "TEST.R001")
        row["scenario_refs"] = []
        self.assertTrue(any("missing mandatory scenario allocation" in error for error in self.errors()))

    def test_rejects_invalid_legacy_alias(self):
        self.matrix["allocations"][0]["legacy_record_ids"] = ["NO-SUCH-ALIAS"]
        self.assertTrue(any("invalid legacy alias" in error for error in self.errors()))

    def test_rejects_unaccounted_migration(self):
        migrations = self.root / "backend/database/migrations"
        migrations.mkdir(parents=True)
        (migrations / "2026_01_01_000001_new.php").write_text("<?php\n", encoding="utf-8")
        self.assertTrue(any("migration inventory does not exactly match" in error
                            for error in self.errors()))


    def test_normalization_audit_detects_lost_package_applicability(self):
        removed = self.matrix["allocations"][0]["package_ids"].pop()
        remaining = self.matrix["allocations"][0]["package_ids"]
        scope_id = "SCOPE.REDUCED"
        self.matrix["allocations"][0]["scope_id"] = scope_id
        self.matrix["applicability_scopes"].append({
            "id": scope_id, "category": "EXPLICIT_MULTI_PACKAGE", "package_ids": remaining,
            "owner_by_package": {package: OWNERS[package] for package in remaining},
        })
        self.matrix["requirements"][0]["applicability_scope_ids"] = [scope_id]
        self.assertTrue(any("without a maintenance history entry" in error
                            for error in self.errors()))

    def test_shared_evidence_cannot_claim_package_implementation(self):
        row = self.matrix["allocations"][0]
        row["implementation_status"] = "IMPLEMENTED"
        row["application_source_refs"] = ["src/example.php"]
        self.assertTrue(any("shared evidence cannot prove package-specific completion" in error
                            for error in self.errors()))


    def test_shared_test_execution_cannot_inherit_package_pass(self):
        row = self.matrix["allocations"][0]
        row["test_source_refs"] = ["tests/example.php"]
        row["test_source_status"] = "PRESENT"
        row["test_execution_status"] = "PASSED"
        row["test_evidence_revision"] = "a" * 40
        row["evidence_scope"] = "SHARED_REFERENCE_ONLY"
        self.assertTrue(any("shared evidence cannot prove package-specific completion" in error
                            for error in self.errors()))

    def test_shared_acceptance_cannot_inherit_package_acceptance(self):
        row = self.matrix["allocations"][0]
        row["application_source_refs"] = ["src/example.php"]
        row["implementation_status"] = "IMPLEMENTED"
        row["test_source_refs"] = ["tests/example.php"]
        row["test_source_status"] = "PRESENT"
        row["test_execution_status"] = "PASSED"
        row["test_evidence_revision"] = "a" * 40
        row["integration_status"] = "INTEGRATED"
        row["integration_evidence_revision"] = "b" * 40
        row["acceptance_evidence_refs"] = ["tests/example.php"]
        row["independent_acceptance_status"] = "ACCEPTED"
        row["evidence_scope"] = "SHARED_REFERENCE_ONLY"
        self.assertTrue(any("shared evidence cannot prove package-specific completion" in error
                            for error in self.errors()))

    def test_accepts_package_specific_acceptance_with_all_prerequisites(self):
        row = self.make_requirement_package_specific()
        row["application_source_refs"] = ["src/example.php"]
        row["implementation_status"] = "IMPLEMENTED"
        row["test_source_refs"] = ["tests/example.php"]
        row["test_source_status"] = "PRESENT"
        row["test_execution_status"] = "PASSED"
        row["test_evidence_revision"] = "a" * 40
        row["integration_status"] = "INTEGRATED"
        row["integration_evidence_revision"] = "b" * 40
        row["acceptance_evidence_refs"] = ["tests/example.php"]
        row["independent_acceptance_status"] = "ACCEPTED"
        self.assertEqual([], self.errors())

    def test_rejects_accepted_status_without_implementation_test_and_integration(self):
        row = self.make_requirement_package_specific()
        row["acceptance_evidence_refs"] = ["tests/example.php"]
        row["independent_acceptance_status"] = "ACCEPTED"
        self.assertTrue(any("ACCEPTED requires IMPLEMENTED source" in error for error in self.errors()))
        row["application_source_refs"] = ["src/example.php"]
        row["implementation_status"] = "IMPLEMENTED"
        row["test_source_refs"] = ["tests/example.php"]
        row["test_source_status"] = "PRESENT"
        self.assertTrue(any("ACCEPTED requires PASSED test execution" in error
                            for error in self.errors()))
        row["test_execution_status"] = "PASSED"
        row["test_evidence_revision"] = "a" * 40
        self.assertTrue(any("ACCEPTED requires INTEGRATED status" in error
                            for error in self.errors()))

    def test_rejects_passed_test_when_test_source_is_not_present(self):
        row = self.matrix["allocations"][0]
        row["test_source_refs"] = ["tests/example.php"]
        row["test_execution_status"] = "PASSED"
        row["test_evidence_revision"] = "a" * 40
        self.assertTrue(any("PASSED requires test_source_status PRESENT" in error
                            for error in self.errors()))

    def test_rejects_placeholder_or_all_zero_test_evidence_revision(self):
        for revision in ("0" * 40, "TBD"):
            with self.subTest(revision=revision):
                row = self.matrix["allocations"][0]
                row["test_source_refs"] = ["tests/example.php"]
                row["test_source_status"] = "PRESENT"
                row["test_execution_status"] = "PASSED"
                row["test_evidence_revision"] = revision
                self.assertTrue(any("non-zero full lowercase 40-character revision" in error
                                    for error in self.errors()))

    def test_rejects_all_zero_integration_evidence_revision(self):
        row = self.matrix["allocations"][0]
        row["integration_status"] = "INTEGRATED"
        row["integration_evidence_revision"] = "0" * 40
        self.assertTrue(any("INTEGRATED requires a non-zero full lowercase 40-character revision"
                            in error for error in self.errors()))

    def test_accepts_well_formed_protected_runtime_dependency(self):
        self.matrix["allocations"][0]["protected_runtime_dependencies"] = [
            {"name": "PHP runtime", "purpose": "Required to execute the Backend application"}
        ]
        self.assertEqual([], self.errors())

    def test_rejects_malformed_protected_runtime_dependency_records(self):
        cases = ({}, ["PHP runtime"], [{"name": "PHP runtime"}],
                 [{"name": "", "purpose": "Execution"}],
                 [{"name": "PHP runtime", "purpose": 42}])
        for value in cases:
            with self.subTest(value=value):
                self.matrix["allocations"][0]["protected_runtime_dependencies"] = value
                self.assertTrue(any("protected_runtime_dependencies" in error
                                    for error in self.errors()))

    def test_accepts_requirement_addition_with_append_only_maintenance_record(self):
        def mutation():
            package = PACKAGES[0]
            self.matrix["applicability_scopes"].append({
                "id": "SCOPE.NEW", "category": "PACKAGE_SPECIFIC",
                "package_ids": [package], "owner_by_package": {package: OWNERS[package]},
            })
            self.matrix["requirements"].append({
                "id": "TEST.R002", "kind": "requirement",
                "authority": {"document": "src/example.php", "clause": "§2"},
                "title": "Added test requirement", "scenario_refs": [],
                "applicability_scope_ids": ["SCOPE.NEW"],
            })
            self.matrix["allocations"].append(self.allocation(
                "TEST.R002", "SCOPE.NEW", [package], [], "AG-R002"))
            self.matrix["allocations"][-1]["evidence_scope"] = "PACKAGE_SPECIFIC"

        self.record_change("TEST-REQUIREMENT-ADDITION", ["REQUIREMENT_ADDED"], mutation)
        self.assertEqual([], self.errors())

    def test_rejects_unrecorded_allocation_group_change(self):
        self.matrix["allocations"][0]["allocation_group_id"] = "AG-RENAMED"
        self.assertTrue(any("without a maintenance history entry" in error
                            for error in self.errors()))

    def test_rejects_maintenance_change_type_without_matching_state_delta(self):
        def mutation():
            self.matrix["allocations"][0]["allocation_group_id"] = "AG-RENAMED"

        self.record_change("TEST-MISLABELED-CHANGE", ["REQUIREMENT_ADDED"], mutation)
        self.assertTrue(any("REQUIREMENT_ADDED does not match" in error
                            for error in self.errors()))


    def test_rejects_changed_normative_family_count(self):
        self.matrix["normative_expansion"] = {"group13_rules": 379}
        self.assertTrue(any("normative_expansion.group13_rules does not match" in error
                            for error in self.errors()))

    def test_rejects_invalid_status(self):
        self.matrix["allocations"][0]["implementation_status"] = "COMPLETE"
        self.assertTrue(any("invalid implementation status" in error for error in self.errors()))

    def test_group15_support_crosswalk_matches_corrected_matrix(self):
        root = Path(__file__).resolve().parents[4]
        matrix = read_register(root / "Documentation/Development/Backlog/authorization-development-backlog.md")
        normative = (root / "Documentation/Normative/Group-15/15-Support-Service-Desk-and-Ticket-Management.md").read_text(encoding="utf-8")
        self.assertEqual([], validate_support_crosswalk(matrix, normative))

    def test_group15_support_crosswalk_rejects_single_package_fallback(self):
        root = Path(__file__).resolve().parents[4]
        matrix = read_register(root / "Documentation/Development/Backlog/authorization-development-backlog.md")
        normative = (root / "Documentation/Normative/Group-15/15-Support-Service-Desk-and-Ticket-Management.md").read_text(encoding="utf-8")
        allocation = next(item for item in matrix["allocations"] if item["requirement_id"] == "SUP.R039")
        allocation["package_ids"] = ["GF-04D"]
        self.assertTrue(any("SUP.R039" in error for error in validate_support_crosswalk(matrix, normative)))

    def test_group15_support_crosswalk_rejects_scenario_scope_loss(self):
        root = Path(__file__).resolve().parents[4]
        matrix = read_register(root / "Documentation/Development/Backlog/authorization-development-backlog.md")
        normative = (root / "Documentation/Normative/Group-15/15-Support-Service-Desk-and-Ticket-Management.md").read_text(encoding="utf-8")
        allocation = next(item for item in matrix["allocations"] if item["requirement_id"] == "SUP.S060")
        allocation["package_ids"] = ["GF-04D"]
        self.assertTrue(any("SUP.S060" in error for error in validate_support_crosswalk(matrix, normative)))

    def test_rejects_dependency_cycle(self):
        self.matrix["packages"][0]["dependencies"] = ["GF-01B"]
        self.matrix["packages"][1]["dependencies"] = ["GF-01A"]
        self.assertTrue(any("dependency cycle" in error for error in self.errors()))

    def test_rejects_path_escape(self):
        self.matrix["allocations"][0]["application_source_refs"] = ["../secret"]
        self.assertTrue(any("path traversal" in error for error in self.errors()))

    def test_rejects_scenario_not_allocated_to_same_package(self):
        self.matrix["allocations"].pop(1)
        self.assertTrue(any("not allocated to the same package" in error for error in self.errors()))


if __name__ == "__main__":
    unittest.main()
