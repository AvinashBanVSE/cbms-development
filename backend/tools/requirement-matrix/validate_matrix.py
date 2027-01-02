#!/usr/bin/env python3
"""Validate the P03 requirement matrix embedded in the sole Status Register."""
from __future__ import annotations

import argparse
import hashlib
import json
import re
import sys
from collections import Counter
from pathlib import Path
from typing import Any

REPOSITORY = "AvinashBanVSE/cbms-development"
BRANCH = "integration/a16-backend-consolidation"
PACKAGES = [
    f"GF-{stage:02d}{letter}"
    for stage, letters in ((1, "ABCD"), (2, "ABCD"), (3, "ABCDE"),
                           (4, "ABCD"), (5, "ABC"), (6, "ABCDE"),
                           (7, "ABCDEF"), (8, "ABCDE"), (9, "ABCD"),
                           (10, "ABCD"))
    for letter in letters
]
OWNERS = {p: ("D" if int(p[3:5]) <= 5 else
              "C" if p.startswith("GF-06") else
              "A" if p.startswith("GF-07") else
              "E" if p.startswith(("GF-08", "GF-09")) else "F")
          for p in PACKAGES}
IMPLEMENTATION = {"UNASSESSED", "NOT_STARTED", "PARTIAL", "IMPLEMENTED"}
TEST_SOURCE = {"UNASSESSED", "MISSING", "PRESENT"}
EXECUTION = {"UNVERIFIED", "NOT_RUN", "PARTIAL", "PASSED", "FAILED"}
INTEGRATION = {"UNVERIFIED", "NOT_STARTED", "IN_PROGRESS", "INTEGRATED"}
ACCEPTANCE = {"PENDING", "ACCEPTED", "REJECTED"}
KINDS = {"requirement", "scenario", "clause", "gate", "contract"}
SHA = re.compile(r"^[0-9a-f]{40}$")
SHA256 = re.compile(r"^[0-9a-f]{64}$")
ZERO_SHA = "0" * 40
ZERO_SHA256 = "0" * 64
EXPECTED_FAMILIES = {
    "group13_rules": (r"^G13\.13\.\d{2}\.R\d{3}$", 380),
    "group13_scenarios": (r"^G13\.13\.\d{2}\.S\d{3}$", 274),
    "group13_lifecycle_checks": (r"^G13\.L\d{2}\.P\d{2}$", 96),
    "group11_lifecycle_checks": (r"^G11\.L\d{2}\.P\d{2}$", 176),
    "group11_integrated_scenarios": (r"^G11-AC-\d{2}$", 40),
    "group12_approved_scenarios": (r"^G12\.12\.\d{2}\.(?:S\d{3}|L\d{2}|I\d{2})$", 330),
    "group14_atomic_rules": (r"^14\.\d{2}(?:-A|-B)?\.R\d{2,3}$", 532),
    "group14_atomic_scenarios": (r"^14\.\d{2}(?:-A|-B)?\.S\d{2,3}$", 365),
    "group14_stable_locators": (r"^G14\.[ECKDS]\d{3}$", 61),
    "group14_original_gates": (r"^G14\.G\d{3}$", 22),
}
MAINTENANCE_CHANGE_TYPES = {
    "REQUIREMENT_ADDED", "SCENARIO_ADDED", "APPLICABILITY_CORRECTED",
    "ALLOCATION_GROUPS_CHANGED",
}
INVENTORY_STATE_FIELDS = {
    "canonical_requirement_count", "canonical_ids_sha256", "mandatory_scenario_count",
    "scenario_ids_sha256", "expanded_requirement_package_pair_count", "expanded_pair_sha256",
    "package_ids", "legacy_record_count", "allocation_group_count",
    "allocation_groups_sha256", "applicability_scopes_sha256", "normative_family_counts",
}
BEGIN = "<!-- BEGIN CBMS_REQUIREMENT_MATRIX -->"
END = "<!-- END CBMS_REQUIREMENT_MATRIX -->"


class MatrixError(ValueError):
    pass


def _need(condition: bool, message: str) -> None:
    if not condition:
        raise MatrixError(message)


def _valid_revision(value: Any) -> bool:
    """Check revision syntax only; this does not resolve a Git object or prove execution."""
    return isinstance(value, str) and bool(SHA.fullmatch(value)) and value != ZERO_SHA


def _valid_digest(value: Any) -> bool:
    return isinstance(value, str) and bool(SHA256.fullmatch(value)) and value != ZERO_SHA256


def inventory_state(matrix: dict[str, Any]) -> dict[str, Any]:
    """Return normalized inventory counts/digests used by controlled maintenance history."""
    requirements = [item for item in matrix.get("requirements", []) if isinstance(item, dict)]
    allocations = [item for item in matrix.get("allocations", []) if isinstance(item, dict)]
    packages = sorted(item["id"] for item in matrix.get("packages", [])
                      if isinstance(item, dict) and isinstance(item.get("id"), str))
    requirement_ids = sorted(item["id"] for item in requirements
                             if isinstance(item.get("id"), str))
    scenario_ids = sorted(item["id"] for item in requirements
                          if item.get("kind") == "scenario" and isinstance(item.get("id"), str))
    pairs = sorted((item["requirement_id"], package_id) for item in allocations
                   if isinstance(item.get("requirement_id"), str)
                   and isinstance(item.get("package_ids"), list)
                   for package_id in item["package_ids"] if isinstance(package_id, str))
    groups = sorted((item.get("allocation_group_id"), item.get("requirement_id"),
                     item.get("scope_id"), sorted(item.get("package_ids", [])))
                    for item in allocations
                    if isinstance(item.get("allocation_group_id"), str)
                    and isinstance(item.get("requirement_id"), str)
                    and isinstance(item.get("scope_id"), str)
                    and isinstance(item.get("package_ids"), list)
                    and all(isinstance(package_id, str) for package_id in item["package_ids"]))
    scopes = sorted((item.get("id"), item.get("category"), sorted(item.get("package_ids", [])),
                     sorted(item.get("owner_by_package", {}).items()))
                    for item in matrix.get("applicability_scopes", [])
                    if isinstance(item, dict) and isinstance(item.get("id"), str)
                    and isinstance(item.get("category"), str)
                    and isinstance(item.get("package_ids"), list)
                    and all(isinstance(package_id, str) for package_id in item["package_ids"])
                    and isinstance(item.get("owner_by_package"), dict)
                    and all(isinstance(key, str) and isinstance(value, str)
                            for key, value in item["owner_by_package"].items()))
    expansion = matrix.get("normative_expansion")
    family_counts = {}
    if isinstance(expansion, dict):
        for field, (pattern, _) in EXPECTED_FAMILIES.items():
            family_counts[field] = sum(1 for requirement_id in requirement_ids
                                       if re.fullmatch(pattern, requirement_id))

    def digest(values: list[str]) -> str:
        return hashlib.sha256(("\n".join(values) + "\n").encode()).hexdigest()

    return {
        "canonical_requirement_count": len(requirement_ids),
        "canonical_ids_sha256": digest(requirement_ids),
        "mandatory_scenario_count": len(scenario_ids),
        "scenario_ids_sha256": digest(scenario_ids),
        "expanded_requirement_package_pair_count": len(pairs),
        "expanded_pair_sha256": hashlib.sha256(
            "".join(f"{requirement_id}\t{package_id}\n" for requirement_id, package_id in pairs)
            .encode()).hexdigest(),
        "package_ids": packages,
        "legacy_record_count": matrix.get("legacy_record_count"),
        "allocation_group_count": len(allocations),
        "allocation_groups_sha256": hashlib.sha256(
            json.dumps(groups, separators=(",", ":"), ensure_ascii=False).encode()).hexdigest(),
        "applicability_scopes_sha256": hashlib.sha256(
            json.dumps(scopes, separators=(",", ":"), ensure_ascii=False).encode()).hexdigest(),
        "normative_family_counts": family_counts,
    }


def _validate_inventory_state(state: Any, where: str, errors: list[str]) -> None:
    _need(isinstance(state, dict), f"{where}: inventory state must be an object")
    if not isinstance(state, dict):
        return
    _need(set(state) == INVENTORY_STATE_FIELDS,
          f"{where}: inventory state fields are incomplete or unexpected")
    for field in ("canonical_requirement_count", "mandatory_scenario_count",
                  "expanded_requirement_package_pair_count", "legacy_record_count",
                  "allocation_group_count"):
        value = state.get(field)
        _need(type(value) is int and value >= 0, f"{where}.{field}: expected a non-negative integer")
    for field in ("canonical_ids_sha256", "scenario_ids_sha256", "expanded_pair_sha256",
                  "allocation_groups_sha256", "applicability_scopes_sha256"):
        _need(_valid_digest(state.get(field)),
              f"{where}.{field}: expected a non-zero lowercase 64-character SHA-256 digest")
    package_ids = state.get("package_ids")
    package_ids_valid = (isinstance(package_ids, list)
                         and all(isinstance(package_id, str) for package_id in package_ids))
    _need(package_ids_valid and package_ids == sorted(set(package_ids))
          and all(package_id in PACKAGES for package_id in package_ids),
          f"{where}.package_ids: expected sorted unique Backend package IDs")
    family_counts = state.get("normative_family_counts")
    _need(isinstance(family_counts, dict)
          and set(family_counts) in (set(), set(EXPECTED_FAMILIES)),
          f"{where}.normative_family_counts: invalid family inventory")
    if isinstance(family_counts, dict):
        _need(all(type(count) is int and count >= 0 for count in family_counts.values()),
              f"{where}.normative_family_counts: counts must be non-negative integers")


def _path(root: Path, value: Any, where: str, errors: list[str]) -> None:
    if not isinstance(value, str) or not value or value.startswith("/"):
        errors.append(f"{where}: expected a repository-relative file path")
        return
    candidate = Path(value)
    if ".." in candidate.parts:
        errors.append(f"{where}: path traversal is not allowed")
        return
    resolved = (root / candidate).resolve()
    if root.resolve() not in resolved.parents or not resolved.is_file():
        errors.append(f"{where}: referenced file does not exist: {value}")


def validate_matrix(matrix: dict[str, Any], repository_root: Path) -> list[str]:
    """Return deterministic validation errors; empty means structurally valid."""
    errors: list[str] = []
    try:
        _need(matrix.get("version") == 3, "version must be 3")
        _need(matrix.get("repository") == REPOSITORY, "repository identity mismatch")
        baseline = matrix.get("baseline")
        _need(isinstance(baseline, dict), "baseline must be an object")
        if isinstance(baseline, dict):
            _need(baseline.get("branch") == BRANCH, "baseline branch mismatch")
            _need(bool(SHA.fullmatch(str(baseline.get("commit", "")))),
                  "baseline commit must be a full lowercase SHA-1")
        _need(matrix.get("inventory_status") in {"INVENTORIED", "PROVISIONAL"},
              "inventory_status is invalid")
        pending_scope = matrix.get("remaining_normative_reconciliation")
        _need(isinstance(pending_scope, list) and bool(pending_scope),
              "remaining_normative_reconciliation must explicitly record unresolved scope")
        if isinstance(pending_scope, list):
            for item in pending_scope:
                _need(isinstance(item, dict), "unresolved normative scope entry must be an object")
                if isinstance(item, dict):
                    _path(repository_root, item.get("document"),
                          "remaining_normative_reconciliation.document", errors)
                    _need(isinstance(item.get("clause_scope"), str) and bool(item.get("clause_scope", "").strip()),
                          "unresolved normative clause scope is required")
                    _need(isinstance(item.get("gap"), str) and bool(item.get("gap", "").strip()),
                          "unresolved normative gap is required")
        packages = matrix.get("packages")
        _need(isinstance(packages, list), "packages must be an array")
        if not isinstance(packages, list):
            return errors
        package_by_id: dict[str, dict[str, Any]] = {}
        for package in packages:
            _need(isinstance(package, dict), "package entry must be an object")
            if not isinstance(package, dict):
                continue
            package_id = package.get("id")
            _need(package_id in PACKAGES, f"unexpected package: {package_id}")
            if package_id not in PACKAGES:
                continue
            _need(package_id not in package_by_id, f"duplicate package: {package_id}")
            package_by_id[package_id] = package
            _need(package.get("owner") == OWNERS[package_id],
                  f"{package_id}: owner allocation mismatch")
            _need(isinstance(package.get("roadmap_clause"), str)
                  and bool(package["roadmap_clause"].strip()),
                  f"{package_id}: roadmap_clause is required")
            dependencies = package.get("dependencies")
            _need(isinstance(dependencies, list), f"{package_id}: dependencies must be an array")
            if isinstance(dependencies, list):
                for dependency in dependencies:
                    _need(dependency in PACKAGES and dependency != package_id,
                          f"{package_id}: invalid dependency {dependency}")
        missing_packages = sorted(set(PACKAGES) - set(package_by_id))
        _need(not missing_packages, "missing packages: " + ", ".join(missing_packages))
        _validate_package_dag(package_by_id, errors)

        requirements = matrix.get("requirements")
        _need(isinstance(requirements, list) and bool(requirements),
              "requirements must be a non-empty array")
        requirement_by_id: dict[str, dict[str, Any]] = {}
        if isinstance(requirements, list):
            for requirement in requirements:
                _need(isinstance(requirement, dict), "requirement entry must be an object")
                if not isinstance(requirement, dict):
                    continue
                requirement_id = requirement.get("id")
                _need(isinstance(requirement_id, str) and bool(requirement_id),
                      "requirement id must be a non-empty string")
                if not isinstance(requirement_id, str) or not requirement_id:
                    continue
                _need(requirement_id not in requirement_by_id,
                      f"duplicate requirement identity: {requirement_id}")
                requirement_by_id[requirement_id] = requirement
                _need(requirement.get("kind") in KINDS,
                      f"{requirement_id}: invalid kind")
                authority = requirement.get("authority")
                _need(isinstance(authority, dict),
                      f"{requirement_id}: authority must be an object")
                if isinstance(authority, dict):
                    _need(isinstance(authority.get("document"), str)
                          and isinstance(authority.get("clause"), str)
                          and bool(authority.get("clause", "").strip()),
                          f"{requirement_id}: exact authority document and clause required")
                    _path(repository_root, authority.get("document"),
                          f"{requirement_id}.authority.document", errors)
                for field in ("title", "scenario_refs"):
                    _need(field in requirement, f"{requirement_id}: missing {field}")
                _need(isinstance(requirement.get("title"), str)
                      and bool(requirement.get("title", "").strip()),
                      f"{requirement_id}: title is required")
                refs = requirement.get("scenario_refs")
                _need(isinstance(refs, list), f"{requirement_id}: scenario_refs must be an array")
                if isinstance(refs, list):
                    _need(len(refs) == len(set(refs)),
                          f"{requirement_id}: duplicate scenario reference")
        expansion = matrix.get("normative_expansion", {})
        if matrix.get("normative_expansion") is not None:
            _need(isinstance(expansion, dict), "normative_expansion must be an object")
            for field, (pattern, _) in EXPECTED_FAMILIES.items():
                actual_count = sum(1 for rid in requirement_by_id if re.fullmatch(pattern, rid))
                if isinstance(expansion, dict):
                    _need(expansion.get(field) == actual_count,
                          f"normative_expansion.{field} does not match canonical inventory")
        for requirement_id, requirement in requirement_by_id.items():
            for scenario_id in requirement.get("scenario_refs", []):
                _need(scenario_id in requirement_by_id
                      and requirement_by_id[scenario_id].get("kind") == "scenario",
                      f"{requirement_id}: invalid scenario reference {scenario_id}")

        scopes = matrix.get("applicability_scopes")
        _need(isinstance(scopes, list), "applicability_scopes must be an array")
        scope_by_id: dict[str, dict[str, Any]] = {}
        scope_categories = {"BACKEND_WIDE_SHARED_CONTROL", "EXPLICIT_MULTI_PACKAGE",
                            "PACKAGE_SPECIFIC", "CROSS_PACKAGE_INTEGRATION",
                            "CLIENT_ONLY", "FINAL_QUALIFICATION_ACCEPTANCE"}
        if isinstance(scopes, list):
            for scope in scopes:
                _need(isinstance(scope, dict), "applicability scope must be an object")
                if not isinstance(scope, dict):
                    continue
                scope_id = scope.get("id")
                _need(isinstance(scope_id, str) and scope_id and scope_id not in scope_by_id,
                      f"empty or duplicate applicability scope: {scope_id}")
                if not isinstance(scope_id, str) or not scope_id:
                    continue
                scope_by_id[scope_id] = scope
                _need(scope.get("category") in scope_categories,
                      f"{scope_id}: invalid applicability category")
                pids = scope.get("package_ids")
                _need(isinstance(pids, list) and len(pids) == len(set(pids)),
                      f"{scope_id}: package_ids must be a unique array")
                if isinstance(pids, list):
                    _need(all(pid in package_by_id for pid in pids),
                          f"{scope_id}: unknown package in applicability scope")
                    expected_owners = {pid: OWNERS[pid] for pid in pids if pid in OWNERS}
                    _need(scope.get("owner_by_package") == expected_owners,
                          f"{scope_id}: owner map does not match package governance")
                    if scope.get("category") == "CLIENT_ONLY":
                        _need(not pids, f"{scope_id}: Client-only scope cannot allocate Backend packages")
                    elif scope.get("category") == "BACKEND_WIDE_SHARED_CONTROL":
                        _need(set(pids) == set(PACKAGES),
                              f"{scope_id}: Backend-wide scope must contain all 44 Backend packages")
                    elif scope.get("category") == "PACKAGE_SPECIFIC":
                        _need(len(pids) == 1, f"{scope_id}: package-specific scope must contain one package")
                    else:
                        _need(bool(pids), f"{scope_id}: non-Client applicability scope cannot be empty")

        allocations = matrix.get("allocations")
        _need(isinstance(allocations, list) and bool(allocations),
              "allocations must be a non-empty array")
        allocation_keys: set[tuple[str, str]] = set()
        declared_package_pairs = {(a.get("requirement_id"), p)
                                  for a in allocations if isinstance(a, dict)
                                  for p in a.get("package_ids", [])}
        package_allocations: Counter[str] = Counter()
        group_ids: set[str] = set()
        for allocation in allocations if isinstance(allocations, list) else []:
            _need(isinstance(allocation, dict), "allocation group must be an object")
            if not isinstance(allocation, dict):
                continue
            requirement_id = allocation.get("requirement_id")
            package_ids = allocation.get("package_ids")
            scope_id = allocation.get("scope_id")
            group_id = allocation.get("allocation_group_id")
            _need(requirement_id in requirement_by_id,
                  f"allocation references unknown requirement: {requirement_id}")
            _need(scope_id in scope_by_id, f"allocation references unknown scope: {scope_id}")
            _need(isinstance(group_id, str) and group_id and group_id not in group_ids,
                  f"empty or duplicate allocation group identity: {group_id}")
            if isinstance(group_id, str):
                group_ids.add(group_id)
            _need(isinstance(package_ids, list) and bool(package_ids)
                  and len(package_ids) == len(set(package_ids)),
                  f"{requirement_id}: package_ids must be a non-empty unique array")
            if requirement_id not in requirement_by_id or scope_id not in scope_by_id \
                    or not isinstance(package_ids, list):
                continue
            _need(set(package_ids) == set(scope_by_id[scope_id].get("package_ids", [])),
                  f"{group_id}: package set differs from normalized scope")
            for package_id in package_ids:
                _need(package_id in package_by_id,
                      f"{requirement_id}: unknown package {package_id}")
                if package_id not in package_by_id:
                    continue
                key = (requirement_id, package_id)
                _need(key not in allocation_keys,
                      f"duplicate requirement/package allocation: {requirement_id} -> {package_id}")
                allocation_keys.add(key)
                package_allocations[package_id] += 1
            for field in ("applicability", "application_source_refs", "test_source_refs",
                          "migration_refs", "protected_runtime_dependencies", "implementation_status",
                          "scenario_refs", "test_source_status", "test_execution_status",
                          "test_evidence_revision", "integration_status", "integration_evidence_revision",
                          "independent_acceptance_status", "acceptance_evidence_refs", "blocker",
                          "legacy_record_ids", "evidence_scope"):
                _need(field in allocation, f"{requirement_id}@{scope_id}: missing {field}")
            _need(isinstance(allocation.get("applicability"), str)
                  and bool(allocation.get("applicability", "").strip()),
                  f"{requirement_id}@{scope_id}: applicability is required")
            allocation_scenarios = allocation.get("scenario_refs")
            required_scenarios = requirement_by_id[requirement_id].get("scenario_refs", [])
            _need(isinstance(allocation_scenarios, list),
                  f"{requirement_id}@{scope_id}: scenario_refs must be an array")
            if isinstance(required_scenarios, list) and isinstance(allocation_scenarios, list):
                _need(set(required_scenarios).issubset(set(allocation_scenarios)),
                      f"{requirement_id}@{scope_id}: missing mandatory scenario allocation")
            if isinstance(allocation_scenarios, list):
                _need(len(allocation_scenarios) == len(set(allocation_scenarios)),
                      f"{requirement_id}@{scope_id}: duplicate scenario reference")
                for scenario_id in allocation_scenarios:
                    _need(scenario_id in requirement_by_id
                          and requirement_by_id[scenario_id].get("kind") == "scenario",
                          f"{requirement_id}@{scope_id}: invalid scenario reference {scenario_id}")
                    for package_id in package_ids:
                        _need((scenario_id, package_id) in declared_package_pairs,
                              f"{requirement_id}@{package_id}: scenario {scenario_id} is not allocated to the same package")
            for field in ("application_source_refs", "test_source_refs", "migration_refs",
                          "acceptance_evidence_refs"):
                values = allocation.get(field)
                _need(isinstance(values, list), f"{requirement_id}@{scope_id}: {field} must be an array")
                if isinstance(values, list):
                    for value in values:
                        _path(repository_root, value,
                              f"{requirement_id}@{scope_id}.{field}", errors)
            _need(allocation.get("implementation_status") in IMPLEMENTATION,
                  f"{requirement_id}@{scope_id}: invalid implementation status")
            _need(allocation.get("test_source_status") in TEST_SOURCE,
                  f"{requirement_id}@{scope_id}: invalid test source status")
            _need(allocation.get("test_execution_status") in EXECUTION,
                  f"{requirement_id}@{scope_id}: invalid execution status")
            _need(allocation.get("integration_status") in INTEGRATION,
                  f"{requirement_id}@{scope_id}: invalid integration status")
            _need(allocation.get("independent_acceptance_status") in ACCEPTANCE,
                  f"{requirement_id}@{scope_id}: invalid acceptance status")
            if allocation.get("test_source_status") == "PRESENT":
                _need(bool(allocation.get("test_source_refs")),
                      f"{requirement_id}@{scope_id}: PRESENT test source requires file refs")
            if allocation.get("test_source_status") == "MISSING":
                _need(not allocation.get("test_source_refs"),
                      f"{requirement_id}@{scope_id}: MISSING test source cannot have refs")
            if allocation.get("implementation_status") == "IMPLEMENTED":
                _need(bool(allocation.get("application_source_refs")),
                      f"{requirement_id}@{scope_id}: IMPLEMENTED requires source refs")
            if allocation.get("test_execution_status") == "PASSED":
                _need(allocation.get("test_source_status") == "PRESENT",
                      f"{requirement_id}@{scope_id}: PASSED requires test_source_status PRESENT")
                _need(bool(allocation.get("test_source_refs")),
                      f"{requirement_id}@{scope_id}: PASSED requires test source refs")
                _need(_valid_revision(allocation.get("test_evidence_revision")),
                      f"{requirement_id}@{scope_id}: PASSED requires a non-zero full lowercase 40-character revision (format only; commit and execution are not verified)")
            if allocation.get("integration_status") == "INTEGRATED":
                _need(_valid_revision(allocation.get("integration_evidence_revision")),
                      f"{requirement_id}@{scope_id}: INTEGRATED requires a non-zero full lowercase 40-character revision (format only; commit and integration are not verified)")
            if allocation.get("independent_acceptance_status") == "ACCEPTED":
                _need(bool(allocation.get("acceptance_evidence_refs")),
                      f"{requirement_id}@{scope_id}: ACCEPTED requires evidence refs")
                _need(allocation.get("implementation_status") == "IMPLEMENTED",
                      f"{requirement_id}@{scope_id}: ACCEPTED requires IMPLEMENTED source")
                _need(allocation.get("test_source_status") == "PRESENT",
                      f"{requirement_id}@{scope_id}: ACCEPTED requires PRESENT test source")
                _need(allocation.get("test_execution_status") == "PASSED",
                      f"{requirement_id}@{scope_id}: ACCEPTED requires PASSED test execution")
                _need(allocation.get("integration_status") == "INTEGRATED",
                      f"{requirement_id}@{scope_id}: ACCEPTED requires INTEGRATED status")
            dependencies = allocation.get("protected_runtime_dependencies")
            _need(isinstance(dependencies, list),
                  f"{requirement_id}@{scope_id}: protected_runtime_dependencies must be an array")
            if isinstance(dependencies, list):
                dependency_names: set[str] = set()
                for index, dependency in enumerate(dependencies):
                    where = f"{requirement_id}@{scope_id}.protected_runtime_dependencies[{index}]"
                    _need(isinstance(dependency, dict), f"{where}: dependency must be an object")
                    if not isinstance(dependency, dict):
                        continue
                    name = dependency.get("name")
                    purpose = dependency.get("purpose")
                    _need(isinstance(name, str) and bool(name.strip()),
                          f"{where}.name: non-empty string is required")
                    _need(isinstance(purpose, str) and bool(purpose.strip()),
                          f"{where}.purpose: non-empty string is required")
                    if isinstance(name, str) and name:
                        _need(name not in dependency_names,
                              f"{where}.name: duplicate protected runtime dependency")
                        dependency_names.add(name)
            if allocation.get("blocker") is not None:
                blocker = allocation["blocker"]
                _need(isinstance(blocker, dict) and isinstance(blocker.get("type"), str)
                      and isinstance(blocker.get("description"), str)
                      and bool(blocker.get("description", "").strip()),
                      f"{requirement_id}@{scope_id}: blocker needs type and description")
            legacy_ids = allocation.get("legacy_record_ids")
            _need(isinstance(legacy_ids, list) and len(legacy_ids) == len(set(legacy_ids)),
                  f"{requirement_id}@{scope_id}: invalid legacy record IDs")
            if len(package_ids) > 1:
                _need(allocation.get("evidence_scope") in {"NO_EVIDENCE", "SHARED_REFERENCE_ONLY"},
                      f"{requirement_id}@{scope_id}: multi-package evidence scope is invalid")
                _need(allocation.get("implementation_status") not in {"PARTIAL", "IMPLEMENTED"}
                      and allocation.get("test_execution_status") not in {"PARTIAL", "PASSED"}
                      and allocation.get("integration_status") not in {"IN_PROGRESS", "INTEGRATED"}
                      and allocation.get("independent_acceptance_status") != "ACCEPTED",
                      f"{requirement_id}@{scope_id}: shared evidence cannot prove package-specific completion")
            else:
                _need(allocation.get("evidence_scope") == "PACKAGE_SPECIFIC",
                      f"{requirement_id}@{scope_id}: single-package evidence must be package-specific")
        empty = sorted(set(package_by_id) - set(package_allocations))
        _need(not empty, "packages with no requirement allocations: " + ", ".join(empty))
        unallocated = sorted(set(requirement_by_id) - {key[0] for key in allocation_keys})
        allowed_out_of_scope = {rid for rid in unallocated
                                if requirement_by_id[rid].get("applicability_class") == "CLIENT_OR_INTEGRATED_ONLY"
                                and bool(requirement_by_id[rid].get("scope_note"))}
        invalid_unallocated = sorted(set(unallocated) - allowed_out_of_scope)
        _need(not invalid_unallocated,
              "unallocated canonical requirements: " + ", ".join(invalid_unallocated[:20]))
        scope_links = {rid: set() for rid in requirement_by_id}
        for allocation in allocations if isinstance(allocations, list) else []:
            if isinstance(allocation, dict) and allocation.get("requirement_id") in scope_links:
                scope_links[allocation.get("requirement_id")].add(allocation.get("scope_id"))
        for rid, requirement in requirement_by_id.items():
            declared_scopes = requirement.get("applicability_scope_ids", [])
            _need(isinstance(declared_scopes, list), f"{rid}: applicability_scope_ids must be an array")
            if rid in allowed_out_of_scope:
                _need(bool(declared_scopes)
                      and all(scope_id in scope_by_id
                              and scope_by_id[scope_id].get("category") == "CLIENT_ONLY"
                              for scope_id in declared_scopes),
                      f"{rid}: Client-only applicability scope is invalid")
            else:
                _need(set(declared_scopes) == scope_links[rid],
                      f"{rid}: declared applicability scopes do not match allocations")
            for scope_id in declared_scopes:
                _need(scope_id in scope_by_id, f"{rid}: unknown applicability scope {scope_id}")

        audit = matrix.get("normalization_audit")
        _need(isinstance(audit, dict), "normalization_audit is required")
        if isinstance(audit, dict):
            before = audit.get("before")
            after = audit.get("after")
            _need(isinstance(before, dict), "normalization_audit.before is required")
            _need(isinstance(after, dict), "normalization_audit.after is required")
            historical_fields = (
                "canonical_requirement_count", "canonical_ids_sha256", "mandatory_scenario_count",
                "scenario_ids_sha256", "expanded_requirement_package_pair_count",
                "expanded_pair_sha256", "package_ids", "legacy_record_count",
            )
            if isinstance(before, dict) and isinstance(after, dict):
                for field in historical_fields:
                    _need(before.get(field) == after.get(field),
                          f"normalization_audit historical {field} differs before/after")
                _need(type(audit.get("allocation_group_count")) is int
                      and audit.get("allocation_group_count", -1) >= 0,
                      "normalization_audit historical allocation_group_count is invalid")
                _need(type(audit.get("expanded_package_pair_count")) is int
                      and audit.get("expanded_package_pair_count", -1) >= 0,
                      "normalization_audit historical expanded_package_pair_count is invalid")
            _need(audit.get("pair_preservation_verified") is True,
                  "normalization audit does not record pair preservation")

            maintenance_baseline = matrix.get("maintenance_baseline")
            _need(isinstance(maintenance_baseline, dict),
                  "maintenance_baseline is required to preserve the historical inventory anchor")
            initial_state = (maintenance_baseline.get("inventory_state")
                             if isinstance(maintenance_baseline, dict) else None)
            _validate_inventory_state(initial_state, "maintenance_baseline.inventory_state", errors)
            if isinstance(before, dict) and isinstance(after, dict) and isinstance(initial_state, dict):
                for field in historical_fields:
                    _need(initial_state.get(field) == after.get(field),
                          f"maintenance baseline differs from normalization_audit.after for {field}")
                _need(initial_state.get("allocation_group_count") == audit.get("allocation_group_count"),
                      "maintenance baseline differs from historical allocation group count")
                _need(initial_state.get("expanded_requirement_package_pair_count")
                      == audit.get("expanded_package_pair_count"),
                      "maintenance baseline differs from historical expanded pair count")
                historical_family_counts = initial_state.get("normative_family_counts")
                accepted_family_counts = ({field: baseline for field, (_, baseline)
                                           in EXPECTED_FAMILIES.items()}
                                          if historical_family_counts else {})
                _need(historical_family_counts == accepted_family_counts,
                      "maintenance baseline normative family counts differ from accepted starting inventory")

            history = matrix.get("maintenance_history", [])
            _need(isinstance(history, list), "maintenance_history must be an array")
            expected_state = initial_state if isinstance(initial_state, dict) else None
            seen_change_ids: set[str] = set()
            if isinstance(history, list):
                for index, change in enumerate(history):
                    where = f"maintenance_history[{index}]"
                    _need(isinstance(change, dict), f"{where}: change record must be an object")
                    if not isinstance(change, dict):
                        continue
                    _need(set(change) == {"change_id", "reason", "change_types",
                                          "previous_state", "resulting_state"},
                          f"{where}: change record fields are incomplete or unexpected")
                    change_id = change.get("change_id")
                    _need(isinstance(change_id, str) and bool(change_id.strip())
                          and change_id not in seen_change_ids,
                          f"{where}: change_id must be unique and non-empty")
                    if isinstance(change_id, str):
                        seen_change_ids.add(change_id)
                    _need(isinstance(change.get("reason"), str)
                          and bool(change.get("reason", "").strip()),
                          f"{where}: reason is required")
                    change_types = change.get("change_types")
                    change_types_valid = (isinstance(change_types, list) and bool(change_types)
                                          and all(isinstance(value, str) for value in change_types))
                    _need(change_types_valid and len(change_types) == len(set(change_types))
                          and all(value in MAINTENANCE_CHANGE_TYPES for value in change_types),
                          f"{where}: change_types must contain supported unique change kinds")
                    previous_state = change.get("previous_state")
                    resulting_state = change.get("resulting_state")
                    _validate_inventory_state(previous_state, f"{where}.previous_state", errors)
                    _validate_inventory_state(resulting_state, f"{where}.resulting_state", errors)
                    if expected_state is not None and isinstance(previous_state, dict):
                        _need(previous_state == expected_state,
                              f"{where}: previous_state does not continue the maintenance chain")
                    if isinstance(previous_state, dict) and isinstance(resulting_state, dict):
                        _need(previous_state != resulting_state,
                              f"{where}: maintenance entry must record an inventory change")
                        if isinstance(initial_state, dict):
                            _need(resulting_state.get("package_ids") == initial_state.get("package_ids")
                                  and resulting_state.get("legacy_record_count")
                                  == initial_state.get("legacy_record_count"),
                                  f"{where}: package boundaries and legacy count must be preserved")
                        if isinstance(change_types, list) and all(
                                isinstance(value, str) for value in change_types):
                            type_checks = {
                                "REQUIREMENT_ADDED": (
                                    resulting_state.get("canonical_requirement_count", 0)
                                    > previous_state.get("canonical_requirement_count", 0)
                                    and resulting_state.get("canonical_ids_sha256")
                                    != previous_state.get("canonical_ids_sha256")),
                                "SCENARIO_ADDED": (
                                    resulting_state.get("mandatory_scenario_count", 0)
                                    > previous_state.get("mandatory_scenario_count", 0)
                                    and resulting_state.get("scenario_ids_sha256")
                                    != previous_state.get("scenario_ids_sha256")),
                                "APPLICABILITY_CORRECTED": (
                                    resulting_state.get("applicability_scopes_sha256")
                                    != previous_state.get("applicability_scopes_sha256")
                                    or resulting_state.get("expanded_pair_sha256")
                                    != previous_state.get("expanded_pair_sha256")),
                                "ALLOCATION_GROUPS_CHANGED": (
                                    resulting_state.get("allocation_groups_sha256")
                                    != previous_state.get("allocation_groups_sha256")),
                            }
                            for change_type in change_types:
                                if change_type in type_checks:
                                    _need(type_checks[change_type],
                                          f"{where}: {change_type} does not match the recorded state change")
                    if isinstance(resulting_state, dict):
                        expected_state = resulting_state

            current_state = inventory_state(matrix)
            _validate_inventory_state(current_state, "current inventory", errors)
            if isinstance(initial_state, dict):
                if not history:
                    for field, baseline_count in initial_state["normative_family_counts"].items():
                        actual_count = current_state["normative_family_counts"].get(field)
                        _need(actual_count == baseline_count,
                              f"{field}: expected {baseline_count} without a maintenance record, found {actual_count}")
                    _need(current_state == initial_state,
                          "current inventory differs from maintenance baseline without a maintenance history entry")
                elif expected_state is not None:
                    _need(current_state == expected_state,
                          "current inventory does not match the final maintenance history state")

        legacy = matrix.get("legacy_records")
        _need(isinstance(legacy, list), "legacy_records must be an array")
        if isinstance(legacy, list):
            seen_legacy: set[str] = set()
            for record in legacy:
                _need(isinstance(record, dict), "legacy record must be an object")
                if not isinstance(record, dict):
                    continue
                key = record.get("legacy_record_id")
                _need(isinstance(key, str) and key and key not in seen_legacy,
                      f"empty or duplicate legacy record identity: {key}")
                if isinstance(key, str):
                    seen_legacy.add(key)
                _need(record.get("package_id") in package_by_id,
                      f"legacy record references unknown package: {record.get('package_id')}")
                _need(record.get("record_kind") in {"requirement", "package_summary"},
                      f"{key}: invalid legacy record kind")
                _need(isinstance(record.get("maps_to"), list), f"{key}: maps_to must be an array")
                for requirement_id in record.get("maps_to", []):
                    _need(requirement_id in requirement_by_id,
                          f"{key}: maps to unknown requirement {requirement_id}")
        _need(len(legacy) == matrix.get("legacy_record_count"),
              "legacy_record_count does not match preserved records")
        valid_legacy_ids = {entry.get("legacy_record_id") for entry in legacy
                            if isinstance(entry, dict)} if isinstance(legacy, list) else set()
        referenced_legacy_ids = set()
        for allocation in allocations if isinstance(allocations, list) else []:
            for alias in allocation.get("legacy_record_ids", []):
                referenced_legacy_ids.add(alias)
                _need(alias in valid_legacy_ids,
                      f"{allocation.get('requirement_id')}@{allocation.get('scope_id')}: invalid legacy alias {alias}")
        _need(referenced_legacy_ids == valid_legacy_ids,
              "legacy record aliases were lost or are unreferenced")

        migration_inventory = matrix.get("migration_inventory")
        _need(isinstance(migration_inventory, dict), "migration_inventory must be an object")
        if isinstance(migration_inventory, dict):
            records = migration_inventory.get("records")
            _need(isinstance(records, list), "migration_inventory.records must be an array")
            if isinstance(records, list):
                migration_paths = [row.get("path") for row in records if isinstance(row, dict)]
                _need(len(migration_paths) == len(set(migration_paths)),
                      "duplicate migration inventory path")
                actual_paths = sorted(str(path.relative_to(repository_root))
                                      for path in (repository_root / "backend/database/migrations").rglob("*.php"))
                recorded_paths = sorted(path for path in migration_paths if isinstance(path, str))
                _need(recorded_paths == actual_paths,
                      "migration inventory does not exactly match backend/database/migrations")
                _need(migration_inventory.get("baseline_migration_file_count") == len(records),
                      "migration inventory count does not match records")
                for row in records:
                    _need(isinstance(row, dict), "migration record must be an object")
                    if not isinstance(row, dict):
                        continue
                    path = row.get("path")
                    _path(repository_root, path, "migration_inventory.path", errors)
                    for field in ("package_ids", "requirement_refs", "test_refs", "schema_objects"):
                        _need(isinstance(row.get(field), list),
                              f"{path}: {field} must be an array")
                    for package_id in row.get("package_ids", []):
                        _need(package_id in package_by_id, f"{path}: unknown package {package_id}")
                    for requirement_id in row.get("requirement_refs", []):
                        _need(requirement_id in requirement_by_id,
                              f"{path}: unknown requirement {requirement_id}")
                    for test_path in row.get("test_refs", []):
                        _path(repository_root, test_path, f"{path}.test_refs", errors)
                    _need(row.get("ownership_status") in {"INFERRED_FROM_REGISTER_ALLOCATION", "UNASSESSED"},
                          f"{path}: invalid migration ownership status")
                    _need(row.get("requirement_mapping_status") in {"DIRECT_REGISTER_REFERENCE", "UNASSESSED"},
                          f"{path}: invalid requirement mapping status")
                    _need(row.get("test_mapping_status") in {"DIRECT_REGISTER_REFERENCE", "UNASSESSED"},
                          f"{path}: invalid test mapping status")
                    _need(isinstance(row.get("mapping_rationale"), str)
                          and bool(row.get("mapping_rationale", "").strip()),
                          f"{path}: migration mapping rationale is required")
                    _need(row.get("verification_status") in {"NOT_EXECUTED", "EXECUTED"},
                          f"{path}: invalid migration verification status")
                    _need(isinstance(row.get("purpose_from_filename"), str)
                          and isinstance(row.get("schema_objects"), list),
                          f"{path}: migration purpose/schema inventory is incomplete")
    except MatrixError as exc:
        errors.append(str(exc))
    return errors


def _validate_package_dag(packages: dict[str, dict[str, Any]], errors: list[str]) -> None:
    visiting: set[str] = set()
    visited: set[str] = set()

    def visit(package_id: str) -> None:
        if package_id in visiting:
            errors.append(f"package dependency cycle includes {package_id}")
            return
        if package_id in visited:
            return
        visiting.add(package_id)
        package = packages.get(package_id, {})
        for dependency in package.get("dependencies", []):
            if dependency in packages:
                visit(dependency)
        visiting.remove(package_id)
        visited.add(package_id)

    for package_id in sorted(packages):
        visit(package_id)


def read_register(path: Path) -> dict[str, Any]:
    text = path.read_text(encoding="utf-8")
    _need(text.count(BEGIN) == 1 and text.count(END) == 1,
          "matrix markers must occur exactly once")
    start = text.index(BEGIN) + len(BEGIN)
    fence = text.index("```json", start) + len("```json")
    end_fence = text.index("```", fence)
    end = text.index(END, end_fence + 3)
    return json.loads(text[fence:end_fence].strip())


def validate_support_crosswalk(matrix: dict[str, Any], normative_text: str) -> list[str]:
    """Check Group 15 rule and scenario package pairs against its normative crosswalk."""
    errors: list[str] = []
    rule_packages: dict[str, set[str]] = {}
    scenario_rules: dict[str, set[str]] = {}
    for line in normative_text.splitlines():
        rule = re.match(r"^\|\s*(SUP\.R\d{3})\s*\|[^|]*\|\s*([^|]+)\|", line)
        if rule:
            packages = {"GF-" + value for value in re.findall(r"\b\d{2}[A-F]\b", rule.group(2))}
            packages &= set(PACKAGES)
            if packages:
                rule_packages[rule.group(1)] = packages
        scenario = re.match(r"^\|\s*(SUP\.S\d{3})\s*\|.*?\|\s*((?:SUP\.R\d{3})(?:\s*,\s*SUP\.R\d{3})*)\s*\|\s*$", line)
        if scenario:
            scenario_rules[scenario.group(1)] = set(re.findall(r"SUP\.R\d{3}", scenario.group(2)))
    if len(rule_packages) != 58 or len(scenario_rules) != 64:
        return [f"Group 15 crosswalk inventory mismatch: {len(rule_packages)} rules, {len(scenario_rules)} scenarios"]
    allocations = {a.get("requirement_id"): set(a.get("package_ids", []))
                   for a in matrix.get("allocations", []) if isinstance(a, dict)}
    for rule_id, packages in rule_packages.items():
        if allocations.get(rule_id) != packages:
            errors.append(f"{rule_id}: package allocation differs from Group 15 §24")
    for scenario_id, rules in scenario_rules.items():
        expected = set().union(*(rule_packages.get(rule, set()) for rule in rules))
        if allocations.get(scenario_id) != expected:
            errors.append(f"{scenario_id}: package allocation differs from its Group 15 §23 rule relationships")
    return errors


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--register", type=Path, default=Path(__file__).resolve().parents[3] /
                        "Documentation/Development/Backlog/authorization-development-backlog.md")
    parser.add_argument("--json", action="store_true", help="emit machine-readable results")
    args = parser.parse_args(argv)
    root = args.register.resolve().parents[3]
    try:
        matrix = read_register(args.register)
        errors = validate_matrix(matrix, root)
        normative = root / "Documentation/Normative/Group-15/15-Support-Service-Desk-and-Ticket-Management.md"
        errors.extend(validate_support_crosswalk(matrix, normative.read_text(encoding="utf-8")))
    except (OSError, json.JSONDecodeError, MatrixError) as exc:
        errors = [str(exc)]
    if args.json:
        print(json.dumps({"valid": not errors, "errors": errors}, indent=2))
    elif errors:
        print("Requirement matrix validation FAILED:")
        for error in errors:
            print(f"- {error}")
    else:
        print("Requirement matrix structure validated; this does not establish normative completeness, source correctness, executed tests or acceptance.")
    return 1 if errors else 0


if __name__ == "__main__":
    raise SystemExit(main())
