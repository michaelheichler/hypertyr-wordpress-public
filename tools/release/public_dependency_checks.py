#!/usr/bin/env python3

from __future__ import annotations

import argparse
import hashlib
import json
import os
import shutil
import subprocess
import sys
from collections.abc import Mapping
from dataclasses import dataclass
from pathlib import Path

from public_dependency_inventory import (
    DEFAULT_INVENTORY_PATH,
    DEFAULT_REPO_ROOT,
    DependencyFinding,
    DependencyInventory,
    DependencyInventoryError,
    ExcludedUpstreamFile,
    PinnedDependency,
    PinnedFileRecord,
    load_dependency_inventory,
    load_dependency_inventory_from_bytes,
    prefixed_dependency_path,
    resolve_inventory_path,
    sorted_dependency_findings,
    verify_lock_alignment,
    verify_lock_alignment_from_bytes,
)
from public_source_audit import has_symlink_component, is_contained_in

__all__ = [
    "DEFAULT_INVENTORY_PATH",
    "DEFAULT_REPO_ROOT",
    "DependencyFinding",
    "DependencyInventory",
    "DependencyInventoryError",
    "ExcludedUpstreamFile",
    "PinnedDependency",
    "PinnedFileRecord",
    "audit_dependency_archive_from_path",
    "audit_dependency_tree_from_path",
    "audit_staged_composer_dependencies_from_path",
    "expected_composer_paths",
    "expected_runtime_paths",
    "load_dependency_inventory",
    "load_dependency_inventory_from_bytes",
    "reproduce_pinned_dependencies",
    "resolve_inventory_path",
    "stage_composer_dependencies",
    "verify_dependency_archive",
    "verify_dependency_tree",
    "verify_lock_alignment",
    "verify_lock_alignment_from_bytes",
    "verify_manifest_dependency_alignment",
    "verify_staged_composer_dependencies",
    "verify_vendor_dependency_archive",
]


@dataclass(frozen=True)
class _DirCheckContext:
    root_dir: Path
    expected_files: Mapping[str, PinnedFileRecord]
    report_prefix: str


def _verify_file_record(
    expected: PinnedFileRecord,
    raw_bytes: bytes,
    report_path: str,
) -> DependencyFinding | None:
    actual_digest = hashlib.sha256(raw_bytes).hexdigest()
    actual_size = len(raw_bytes)
    if actual_digest != expected.sha256 or actual_size != expected.byte_size:
        msg = (
            f"SHA-256 or size mismatch: expected {expected.sha256} ({expected.byte_size} bytes), "
            f"got {actual_digest} ({actual_size} bytes)."
        )
        return DependencyFinding("DEPENDENCY_HASH_MISMATCH", report_path, msg)
    return None


def _filter_symlink_subdirs(
    walk_step: tuple[Path, str, list[str]],
    report_prefix: str,
) -> tuple[list[str], list[DependencyFinding]]:
    current, rel_root, dirs = walk_step
    safe_dirs: list[str] = []
    findings: list[DependencyFinding] = []
    for name in sorted(dirs):
        rel_dir = name if rel_root == "." else f"{rel_root}/{name}"
        if (current / name).is_symlink():
            msg = "Symlink directory inside pinned dependency tree is forbidden."
            findings.append(
                DependencyFinding("DEPENDENCY_SYMLINK", prefixed_dependency_path(report_prefix, rel_dir), msg)
            )
            continue
        safe_dirs.append(name)
    return (safe_dirs, findings)


def _check_single_walk_file(
    current: Path,
    rel_file: str,
    ctx: _DirCheckContext,
) -> DependencyFinding | None:
    report_path = prefixed_dependency_path(ctx.report_prefix, rel_file)
    target = current / Path(rel_file).name
    if target.is_symlink():
        return DependencyFinding("DEPENDENCY_SYMLINK", report_path, "Symlink file inside dependency tree is forbidden.")
    if not is_contained_in(ctx.root_dir, target):
        return DependencyFinding("DEPENDENCY_PATH_ESCAPE", report_path, "File escapes pinned dependency directory.")
    expected = ctx.expected_files.get(rel_file)
    if expected is None:
        return DependencyFinding("DEPENDENCY_EXTRA_FILE", report_path, "Unpinned extra file in dependency directory.")
    return _verify_file_record(expected, target.read_bytes(), report_path)


def _audit_walk_files(
    walk_step: tuple[Path, str, list[str]],
    ctx: _DirCheckContext,
) -> tuple[set[str], list[DependencyFinding]]:
    current, rel_root, files = walk_step
    seen: set[str] = set()
    findings: list[DependencyFinding] = []
    for name in sorted(files):
        rel_file = name if rel_root == "." else f"{rel_root}/{name}"
        seen.add(rel_file)
        found = _check_single_walk_file(current, rel_file, ctx)
        if found is not None:
            findings.append(found)
    return (seen, findings)


def _verify_single_dependency_dir(ctx: _DirCheckContext) -> list[DependencyFinding]:
    findings: list[DependencyFinding] = []
    seen_paths: set[str] = set()
    for walk_root, dirs, files in os.walk(ctx.root_dir, followlinks=False):
        current = Path(walk_root)
        rel_root = current.relative_to(ctx.root_dir).as_posix()
        safe_dirs, dir_findings = _filter_symlink_subdirs((current, rel_root, dirs), ctx.report_prefix)
        dirs[:] = safe_dirs
        seen_step, file_findings = _audit_walk_files((current, rel_root, files), ctx)
        seen_paths.update(seen_step)
        findings.extend(dir_findings + file_findings)
    missing_msg = "Pinned upstream dependency file is missing."
    findings.extend(
        DependencyFinding("DEPENDENCY_MISSING_FILE", prefixed_dependency_path(ctx.report_prefix, rel_file), missing_msg)
        for rel_file in sorted(set(ctx.expected_files.keys()) - seen_paths)
    )
    return findings


def verify_dependency_tree(
    inventory: DependencyInventory,
    source_dir: Path,
) -> tuple[DependencyFinding, ...]:
    findings: list[DependencyFinding] = []
    for dep in inventory.dependencies:
        if has_symlink_component(source_dir, dep.runtime_prefix):
            msg = "Symlink component rejected in pinned dependency prefix."
            findings.append(DependencyFinding("DEPENDENCY_SYMLINK", dep.runtime_prefix, msg))
            continue
        dep_root = source_dir / dep.runtime_prefix
        if not dep_root.exists() or not dep_root.is_dir():
            msg = "Pinned dependency runtime directory is missing."
            findings.append(DependencyFinding("DEPENDENCY_DIR_MISSING", dep.runtime_prefix, msg))
            continue
        if not is_contained_in(source_dir, dep_root):
            msg = "Pinned dependency directory escapes source root."
            findings.append(DependencyFinding("DEPENDENCY_PATH_ESCAPE", dep.runtime_prefix, msg))
            continue
        findings.extend(_verify_single_dependency_dir(_DirCheckContext(dep_root, dep.files, dep.runtime_prefix)))
    return sorted_dependency_findings(findings)


def _verify_archive_hashes(
    dep: PinnedDependency,
    actual_map: Mapping[str, bytes],
    dep_prefix: str,
) -> list[DependencyFinding]:
    findings: list[DependencyFinding] = []
    for matched in sorted(set(dep.files.keys()) & set(actual_map.keys())):
        mismatch = _verify_file_record(dep.files[matched], actual_map[matched], f"{dep_prefix}/{matched}")
        if mismatch is not None:
            findings.append(mismatch)
    return findings


def expected_composer_paths(inventory: DependencyInventory) -> frozenset[str]:
    return frozenset(
        f"{dep.vendor_subdir}/{rel_path}"
        for dep in inventory.dependencies
        for rel_path in dep.files
    )


def expected_runtime_paths(inventory: DependencyInventory) -> frozenset[str]:
    return frozenset(
        f"{dep.runtime_prefix}/{rel_path}"
        for dep in inventory.dependencies
        for rel_path in dep.files
    )


def verify_manifest_dependency_alignment(
    inventory: DependencyInventory,
    composer_paths: frozenset[str],
) -> tuple[DependencyFinding, ...]:
    expected = expected_composer_paths(inventory)
    findings = [
        DependencyFinding("DEPENDENCY_MANIFEST_EXTRA", extra, "Manifest lists vendor file absent from pinned inventory.")
        for extra in sorted(composer_paths - expected)
    ]
    findings.extend(
        DependencyFinding("DEPENDENCY_MANIFEST_MISSING", missing, "Pinned inventory vendor file missing from manifest.")
        for missing in sorted(expected - composer_paths)
    )
    return sorted_dependency_findings(findings)


def _verify_single_archive_dependency(
    dep: PinnedDependency,
    archive_files: Mapping[str, bytes],
    dep_prefix: str,
) -> list[DependencyFinding]:
    slash_prefix = f"{dep_prefix}/"
    actual_map = {
        rel[len(slash_prefix) :]: raw
        for rel, raw in archive_files.items()
        if rel.startswith(slash_prefix)
    }
    expected_keys = set(dep.files.keys())
    actual_keys = set(actual_map.keys())
    findings = [
        DependencyFinding("DEPENDENCY_EXTRA_FILE", f"{dep_prefix}/{extra}", "Unpinned extra dependency file in archive.")
        for extra in sorted(actual_keys - expected_keys)
    ]
    findings.extend(
        DependencyFinding("DEPENDENCY_MISSING_FILE", f"{dep_prefix}/{missing}", "Pinned dependency file missing from archive.")
        for missing in sorted(expected_keys - actual_keys)
    )
    findings.extend(_verify_archive_hashes(dep, actual_map, dep_prefix))
    return findings


def verify_dependency_archive(
    inventory: DependencyInventory,
    archive_files: Mapping[str, bytes],
    path_prefix: str = "",
) -> tuple[DependencyFinding, ...]:
    findings: list[DependencyFinding] = []
    for dep in inventory.dependencies:
        dep_prefix = prefixed_dependency_path(path_prefix, dep.runtime_prefix)
        findings.extend(_verify_single_archive_dependency(dep, archive_files, dep_prefix))
    return sorted_dependency_findings(findings)


def _verify_archive_vendor_boundaries(
    inventory: DependencyInventory,
    archive_files: Mapping[str, bytes],
    path_prefix: str,
) -> list[DependencyFinding]:
    vendor_prefix = f"{prefixed_dependency_path(path_prefix, 'vendor')}/"
    allowed_vendor = {prefixed_dependency_path(path_prefix, rel) for rel in expected_composer_paths(inventory)}
    dep_prefixes = tuple(f"{prefixed_dependency_path(path_prefix, dep.vendor_subdir)}/" for dep in inventory.dependencies)
    legacy_prefixes = tuple(f"{prefixed_dependency_path(path_prefix, dep.runtime_prefix)}/" for dep in inventory.dependencies)
    findings: list[DependencyFinding] = []
    for rel in sorted(archive_files):
        in_dep = any(rel.startswith(prefix) for prefix in dep_prefixes)
        if rel.startswith(vendor_prefix) and rel not in allowed_vendor and not in_dep:
            findings.append(DependencyFinding("DEPENDENCY_UNLISTED_VENDOR_FILE", rel, "Unlisted vendor file in public archive."))
        if any(rel.startswith(prefix) for prefix in legacy_prefixes):
            findings.append(DependencyFinding("DEPENDENCY_LEGACY_RUNTIME_PRESENT", rel, "Legacy lib dependency path in Composer archive."))
    return findings


def verify_vendor_dependency_archive(
    inventory: DependencyInventory,
    archive_files: Mapping[str, bytes],
    path_prefix: str = "",
) -> tuple[DependencyFinding, ...]:
    findings = _verify_archive_vendor_boundaries(inventory, archive_files, path_prefix)
    for dep in inventory.dependencies:
        dep_prefix = prefixed_dependency_path(path_prefix, dep.vendor_subdir)
        findings.extend(_verify_single_archive_dependency(dep, archive_files, dep_prefix))
    return sorted_dependency_findings(findings)


def _display_inventory_label(inventory_path: Path) -> str:
    try:
        return inventory_path.resolve().relative_to(DEFAULT_REPO_ROOT.resolve()).as_posix()
    except ValueError:
        return inventory_path.name


def _inventory_dir_label(inventory_path: Path) -> str:
    parent = Path(_display_inventory_label(inventory_path)).parent.as_posix()
    return "" if parent == "." else parent


def _load_inventory_safe(
    inventory_path: Path,
) -> tuple[DependencyInventory | None, tuple[DependencyFinding, ...]]:
    label = _display_inventory_label(inventory_path)
    if inventory_path.is_symlink():
        return (None, (DependencyFinding("DEPENDENCY_SYMLINK", label, "Inventory path must not be a symlink."),))
    if not inventory_path.exists() or not inventory_path.is_file():
        return (None, (DependencyFinding("DEPENDENCY_INVENTORY_MISSING", label, "Dependency inventory file missing."),))
    try:
        return (load_dependency_inventory(inventory_path), ())
    except DependencyInventoryError as exc:
        return (None, (DependencyFinding("DEPENDENCY_INVENTORY_INVALID", label, str(exc)),))


def audit_dependency_tree_from_path(
    inventory_path: Path,
    source_dir: Path,
) -> tuple[DependencyFinding, ...]:
    inventory, load_findings = _load_inventory_safe(inventory_path)
    if inventory is None:
        return load_findings
    findings = list(verify_lock_alignment(inventory, inventory_path, _inventory_dir_label(inventory_path)))
    findings.extend(verify_dependency_tree(inventory, source_dir))
    return sorted_dependency_findings(findings)


def audit_dependency_archive_from_path(
    inventory_path: Path,
    archive_files: Mapping[str, bytes],
    composer_paths: frozenset[str] = frozenset(),
) -> tuple[DependencyFinding, ...]:
    inventory, load_findings = _load_inventory_safe(inventory_path)
    if inventory is None:
        return load_findings
    findings = list(verify_lock_alignment(inventory, inventory_path, _inventory_dir_label(inventory_path)))
    if composer_paths:
        findings.extend(verify_manifest_dependency_alignment(inventory, composer_paths))
        findings.extend(verify_vendor_dependency_archive(inventory, archive_files))
    else:
        findings.extend(verify_dependency_archive(inventory, archive_files))
    return sorted_dependency_findings(findings)


def _expected_upstream_records(dep: PinnedDependency) -> dict[str, PinnedFileRecord]:
    records = dict(dep.files)
    for item in dep.excluded_upstream_files:
        records[item.path] = PinnedFileRecord(item.path, item.sha256, item.byte_size)
    return records


def _validate_reproduce_work_dir(inventory_path: Path, work_dir: Path) -> list[DependencyFinding]:
    if work_dir.is_symlink():
        return [DependencyFinding("DEPENDENCY_REPRO_UNSAFE_WORKDIR", "work_dir", "Work dir must not be a symlink.")]
    resolved_work = work_dir.resolve()
    for forbidden_root in (DEFAULT_REPO_ROOT.resolve(), inventory_path.parent.resolve()):
        if resolved_work == forbidden_root or forbidden_root in resolved_work.parents:
            msg = "Reproduction work_dir must stay outside the repository."
            return [DependencyFinding("DEPENDENCY_REPRO_UNSAFE_WORKDIR", "work_dir", msg)]
    if work_dir.exists() and any(work_dir.iterdir()):
        msg = "Reproduction work_dir must be empty or non-existent."
        return [DependencyFinding("DEPENDENCY_REPRO_NON_EMPTY_WORKDIR", "work_dir", msg)]
    return []


def _run_clean_composer_install(
    inventory: DependencyInventory,
    inventory_path: Path,
    work_dir: Path,
) -> DependencyFinding | None:
    work_dir.mkdir(parents=True, exist_ok=True)
    shutil.copy2(inventory_path.parent / inventory.composer_file, work_dir / "composer.json")
    shutil.copy2(inventory_path.parent / inventory.lock_file, work_dir / "composer.lock")
    cmd = [
        "composer", "install", f"--working-dir={work_dir}",
        "--no-dev", "--no-interaction", "--no-plugins", "--no-scripts",
        "--prefer-dist", "--no-progress",
    ]
    result = subprocess.run(cmd, capture_output=True, text=True, check=False)
    if result.returncode != 0:
        detail = (result.stderr or result.stdout).strip()
        return DependencyFinding("DEPENDENCY_COMPOSER_FAILED", inventory.lock_file, detail)
    return None


def _expected_vendor_layout(inventory: DependencyInventory) -> dict[str, set[str]]:
    layout: dict[str, set[str]] = {}
    for dep in inventory.dependencies:
        parts = dep.vendor_subdir.split("/")
        if len(parts) == 3 and parts[0] == "vendor":
            layout.setdefault(parts[1], set()).add(parts[2])
    return layout


def _check_vendor_org_child(child: Path, expected_pkgs: set[str], org_name: str) -> DependencyFinding | None:
    rel = f"vendor/{org_name}/{child.name}"
    if child.is_symlink():
        return DependencyFinding("DEPENDENCY_SYMLINK", rel, "Symlink inside vendor package directory.")
    if child.name not in expected_pkgs or not child.is_dir():
        return DependencyFinding("DEPENDENCY_UNLISTED_VENDOR_ENTRY", rel, "Unlisted vendor package installed.")
    return None


def _check_vendor_org_dir(org_dir: Path, expected_pkgs: set[str], org_name: str) -> list[DependencyFinding]:
    return [
        found
        for child in sorted(org_dir.iterdir(), key=lambda item: item.name)
        if (found := _check_vendor_org_child(child, expected_pkgs, org_name)) is not None
    ]


def _check_vendor_top_entry(entry: Path, layout: Mapping[str, set[str]]) -> list[DependencyFinding]:
    rel = f"vendor/{entry.name}"
    if entry.is_symlink():
        return [DependencyFinding("DEPENDENCY_SYMLINK", rel, "Symlink inside staged vendor directory.")]
    if entry.name in ("autoload.php", "composer"):
        return []
    if entry.name in layout and entry.is_dir():
        return _check_vendor_org_dir(entry, layout[entry.name], entry.name)
    return [DependencyFinding("DEPENDENCY_UNLISTED_VENDOR_ENTRY", rel, "Unlisted vendor entry installed.")]


def _verify_vendor_dir_boundaries(inventory: DependencyInventory, work_dir: Path) -> list[DependencyFinding]:
    vendor_dir = work_dir / "vendor"
    if vendor_dir.is_symlink():
        return [DependencyFinding("DEPENDENCY_SYMLINK", "vendor", "Staged vendor directory must not be a symlink.")]
    if not vendor_dir.exists() or not vendor_dir.is_dir():
        return [DependencyFinding("DEPENDENCY_DIR_MISSING", "vendor", "Staged vendor directory is missing.")]
    layout = _expected_vendor_layout(inventory)
    findings: list[DependencyFinding] = []
    for entry in sorted(vendor_dir.iterdir(), key=lambda item: item.name):
        findings.extend(_check_vendor_top_entry(entry, layout))
    return findings


def _verify_reproduced_packages(inventory: DependencyInventory, work_dir: Path) -> list[DependencyFinding]:
    findings: list[DependencyFinding] = []
    for dep in inventory.dependencies:
        if has_symlink_component(work_dir, dep.vendor_subdir):
            findings.append(DependencyFinding("DEPENDENCY_SYMLINK", dep.vendor_subdir, "Symlink in vendor package path."))
            continue
        vendor_root = work_dir / dep.vendor_subdir
        if not vendor_root.exists() or not vendor_root.is_dir():
            findings.append(DependencyFinding("DEPENDENCY_DIR_MISSING", dep.vendor_subdir, "Composer did not install package."))
            continue
        ctx = _DirCheckContext(vendor_root, _expected_upstream_records(dep), dep.vendor_subdir)
        findings.extend(_verify_single_dependency_dir(ctx))
    return findings


def verify_staged_composer_dependencies(
    inventory: DependencyInventory,
    work_dir: Path,
) -> tuple[DependencyFinding, ...]:
    if work_dir.is_symlink():
        return (DependencyFinding("DEPENDENCY_SYMLINK", "vendor", "Staged dependency dir must not be a symlink."),)
    if not work_dir.exists() or not work_dir.is_dir():
        return (DependencyFinding("DEPENDENCY_DIR_MISSING", "vendor", "Staged dependency directory does not exist."),)
    findings = _verify_vendor_dir_boundaries(inventory, work_dir)
    findings.extend(_verify_reproduced_packages(inventory, work_dir))
    return sorted_dependency_findings(findings)


def audit_staged_composer_dependencies_from_path(
    inventory_path: Path,
    work_dir: Path,
    composer_paths: frozenset[str],
) -> tuple[DependencyFinding, ...]:
    inventory, load_findings = _load_inventory_safe(inventory_path)
    if inventory is None:
        return load_findings
    findings = list(verify_lock_alignment(inventory, inventory_path, _inventory_dir_label(inventory_path)))
    findings.extend(verify_manifest_dependency_alignment(inventory, composer_paths))
    findings.extend(verify_staged_composer_dependencies(inventory, work_dir))
    return sorted_dependency_findings(findings)


def stage_composer_dependencies(
    inventory_path: Path,
    work_dir: Path,
) -> tuple[DependencyFinding, ...]:
    work_errors = _validate_reproduce_work_dir(inventory_path, work_dir)
    if work_errors:
        return tuple(work_errors)
    inventory, load_findings = _load_inventory_safe(inventory_path)
    if inventory is None:
        return load_findings
    lock_findings = verify_lock_alignment(inventory, inventory_path)
    if lock_findings:
        return lock_findings
    install_error = _run_clean_composer_install(inventory, inventory_path, work_dir)
    if install_error is not None:
        return (install_error,)
    return verify_staged_composer_dependencies(inventory, work_dir)


def reproduce_pinned_dependencies(
    inventory_path: Path,
    work_dir: Path,
    source_dir: Path | None = None,
) -> tuple[DependencyFinding, ...]:
    findings = list(stage_composer_dependencies(inventory_path, work_dir))
    if source_dir is not None:
        inventory, _ = _load_inventory_safe(inventory_path)
        if inventory is not None and not any(item.code.startswith(("DEPENDENCY_REPRO_", "DEPENDENCY_COMPOSER_", "DEPENDENCY_LOCK_")) for item in findings):
            findings.extend(verify_dependency_tree(inventory, source_dir))
    return sorted_dependency_findings(findings)


def _parse_dependency_cli_args(argv: list[str] | None = None) -> argparse.Namespace:
    parser = argparse.ArgumentParser(
        description="Verify bundled PHP dependencies offline or reproduce them from clean Composer."
    )
    parser.add_argument("--inventory", type=Path, default=DEFAULT_INVENTORY_PATH)
    parser.add_argument("--source-dir", type=Path, default=DEFAULT_REPO_ROOT / "plugin")
    parser.add_argument("--reproduce", action="store_true")
    parser.add_argument("--work-dir", type=Path, default=None)
    parser.add_argument("--json", action="store_true", dest="emit_json")
    return parser.parse_args(argv)


def _emit_cli_report(findings: tuple[DependencyFinding, ...], emit_json: bool) -> None:
    ready = len(findings) == 0
    if emit_json:
        payload = {
            "status": "ready" if ready else "blocked",
            "ready": ready,
            "finding_count": len(findings),
            "findings": [{"code": f.code, "path": f.path, "message": f.message} for f in findings],
        }
        sys.stdout.write(json.dumps(payload, indent=2, ensure_ascii=False) + "\n")
        return
    stream = sys.stdout if ready else sys.stderr
    header = "READY" if ready else "BLOCKED"
    stream.write(f"{header}: dependency integrity ({len(findings)} finding(s))\n")
    for item in findings:
        stream.write(f"  [{item.code}] {item.path}: {item.message}\n")


def main(argv: list[str] | None = None) -> int:
    args = _parse_dependency_cli_args(argv)
    if args.reproduce:
        if args.work_dir is None:
            sys.stderr.write("BLOCKED: --reproduce requires --work-dir outside the repository.\n")
            return 2
        findings = reproduce_pinned_dependencies(args.inventory, args.work_dir, args.source_dir)
    else:
        findings = audit_dependency_tree_from_path(args.inventory, args.source_dir)
    _emit_cli_report(findings, args.emit_json)
    return 0 if not findings else 1


if __name__ == "__main__":
    raise SystemExit(main())
