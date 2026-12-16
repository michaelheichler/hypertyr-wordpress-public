from __future__ import annotations

import json
import re
from collections.abc import Mapping
from dataclasses import dataclass
from pathlib import Path
from types import MappingProxyType

from public_manifest import PublicManifest, is_hidden_path, is_safe_relative_path
from public_source_audit import has_symlink_component, is_contained_in

INVENTORY_SCHEMA_VERSION = 1
SHA256_PATTERN = re.compile(r"^[0-9a-f]{64}$")
GIT_REF_PATTERN = re.compile(r"^[0-9a-f]{40}$")
DEFAULT_REPO_ROOT = Path(__file__).resolve().parents[2]
DEFAULT_INVENTORY_PATH = Path(__file__).resolve().parent / "dependencies" / "inventory.json"


class DependencyInventoryError(ValueError):
    """Separate invalid dependency inventory payloads from runtime failures."""


@dataclass(frozen=True)
class DependencyFinding:
    code: str
    path: str
    message: str


@dataclass(frozen=True)
class PinnedFileRecord:
    path: str
    sha256: str
    byte_size: int


@dataclass(frozen=True)
class ExcludedUpstreamFile:
    path: str
    sha256: str
    byte_size: int
    reason: str


@dataclass(frozen=True)
class PinnedDependency:
    name: str
    version: str
    license: str
    source_reference: str
    vendor_subdir: str
    runtime_prefix: str
    upstream_file_count: int
    excluded_upstream_files: tuple[ExcludedUpstreamFile, ...]
    files: Mapping[str, PinnedFileRecord]


@dataclass(frozen=True)
class DependencyInventory:
    schema_version: int
    composer_file: str
    lock_file: str
    reproduce_command: str
    dependencies: tuple[PinnedDependency, ...]


def sorted_dependency_findings(findings: list[DependencyFinding]) -> tuple[DependencyFinding, ...]:
    return tuple(sorted(findings, key=lambda item: (item.code, item.path, item.message)))


def prefixed_dependency_path(prefix: str, rel_path: str) -> str:
    return f"{prefix}/{rel_path}" if prefix else rel_path


def _expect_inventory_object(value: object, label: str) -> dict[str, object]:
    if not isinstance(value, dict):
        raise DependencyInventoryError(f"{label} must be a JSON object.")
    return value


def _expect_inventory_text(value: object, label: str) -> str:
    if not isinstance(value, str) or not value.strip():
        raise DependencyInventoryError(f"{label} must be a non-empty string.")
    return value


def _expect_non_negative_int(value: object, label: str) -> int:
    if not isinstance(value, int) or isinstance(value, bool) or value < 0:
        raise DependencyInventoryError(f"{label} must be a non-negative integer.")
    return value


def _expect_safe_rel_path(value: object, label: str) -> str:
    text = _expect_inventory_text(value, label)
    if not is_safe_relative_path(text) or is_hidden_path(text):
        raise DependencyInventoryError(f"Unsafe or hidden path in {label}: {text}")
    return text


def _expect_sibling_name(value: object, label: str) -> str:
    name = _expect_safe_rel_path(value, label)
    if "/" in name:
        raise DependencyInventoryError(f"{label} must name a sibling file without directories.")
    return name


def _expect_sha256(value: object, label: str) -> str:
    digest = _expect_inventory_text(value, label)
    if SHA256_PATTERN.fullmatch(digest) is None:
        raise DependencyInventoryError(f"{label} must be a 64-character lowercase hex SHA-256.")
    return digest


def _parse_pinned_files(raw: object, label: str) -> Mapping[str, PinnedFileRecord]:
    mapping = _expect_inventory_object(raw, label)
    if not mapping:
        raise DependencyInventoryError(f"{label} must not be empty.")
    parsed: dict[str, PinnedFileRecord] = {}
    for rel_key in sorted(mapping):
        rel_path = _expect_safe_rel_path(rel_key, f"{label} key")
        item = _expect_inventory_object(mapping[rel_key], f"{label}.{rel_path}")
        digest = _expect_sha256(item.get("sha256"), f"{label}.{rel_path}.sha256")
        byte_size = _expect_non_negative_int(item.get("bytes"), f"{label}.{rel_path}.bytes")
        parsed[rel_path] = PinnedFileRecord(rel_path, digest, byte_size)
    return MappingProxyType(parsed)


def _parse_excluded_entry(raw: object, label: str) -> ExcludedUpstreamFile:
    item = _expect_inventory_object(raw, label)
    rel_path = _expect_safe_rel_path(item.get("path"), f"{label}.path")
    digest = _expect_sha256(item.get("sha256"), f"{label}.sha256")
    byte_size = _expect_non_negative_int(item.get("bytes"), f"{label}.bytes")
    reason = _expect_inventory_text(item.get("reason"), f"{label}.reason")
    return ExcludedUpstreamFile(rel_path, digest, byte_size, reason)


def _parse_excluded_files(
    raw: object,
    label: str,
    included_paths: frozenset[str],
) -> tuple[ExcludedUpstreamFile, ...]:
    if not isinstance(raw, list):
        raise DependencyInventoryError(f"{label} must be a JSON array.")
    seen: set[str] = set()
    entries: list[ExcludedUpstreamFile] = []
    for index, item in enumerate(raw):
        parsed = _parse_excluded_entry(item, f"{label}[{index}]")
        if parsed.path in seen or parsed.path in included_paths:
            raise DependencyInventoryError(f"Duplicate or overlapping excluded path: {parsed.path}")
        seen.add(parsed.path)
        entries.append(parsed)
    return tuple(sorted(entries, key=lambda entry: entry.path))


def _validate_dependency_counts(
    item: dict[str, object],
    label: str,
    counts: tuple[int, int],
) -> int:
    included_len, excluded_len = counts
    included = _expect_non_negative_int(item.get("included_file_count"), f"{label}.included_file_count")
    upstream = _expect_non_negative_int(item.get("upstream_file_count"), f"{label}.upstream_file_count")
    if included != included_len:
        raise DependencyInventoryError(f"{label}.included_file_count does not match files count.")
    if upstream != included_len + excluded_len:
        raise DependencyInventoryError(f"{label}.upstream_file_count does not match file totals.")
    return upstream


def _parse_dependency_entry(raw: object, index: int) -> PinnedDependency:
    label = f"dependencies[{index}]"
    item = _expect_inventory_object(raw, label)
    source_ref = _expect_inventory_text(item.get("source_reference"), f"{label}.source_reference")
    if GIT_REF_PATTERN.fullmatch(source_ref) is None:
        raise DependencyInventoryError(f"{label}.source_reference must be a 40-char hex git hash.")
    files = _parse_pinned_files(item.get("files"), f"{label}.files")
    excluded = _parse_excluded_files(
        item.get("excluded_upstream_files"),
        f"{label}.excluded_upstream_files",
        frozenset(files.keys()),
    )
    upstream_count = _validate_dependency_counts(item, label, (len(files), len(excluded)))
    return PinnedDependency(
        name=_expect_inventory_text(item.get("name"), f"{label}.name"),
        version=_expect_inventory_text(item.get("version"), f"{label}.version"),
        license=_expect_inventory_text(item.get("license"), f"{label}.license"),
        source_reference=source_ref,
        vendor_subdir=_expect_safe_rel_path(item.get("vendor_subdir"), f"{label}.vendor_subdir"),
        runtime_prefix=_expect_safe_rel_path(item.get("runtime_prefix"), f"{label}.runtime_prefix"),
        upstream_file_count=upstream_count,
        excluded_upstream_files=excluded,
        files=files,
    )


def _parse_dependency_list(raw: object) -> tuple[PinnedDependency, ...]:
    if not isinstance(raw, list) or not raw:
        raise DependencyInventoryError("dependencies must be a non-empty JSON array.")
    seen_names: set[str] = set()
    seen_prefixes: set[str] = set()
    parsed: list[PinnedDependency] = []
    for index, item in enumerate(raw):
        dep = _parse_dependency_entry(item, index)
        if dep.name in seen_names or dep.runtime_prefix in seen_prefixes:
            raise DependencyInventoryError(f"Duplicate dependency name or prefix: {dep.name}")
        seen_names.add(dep.name)
        seen_prefixes.add(dep.runtime_prefix)
        parsed.append(dep)
    return tuple(parsed)


def load_dependency_inventory_from_bytes(
    raw_bytes: bytes,
    label: str = "inventory.json",
) -> DependencyInventory:
    try:
        raw_obj: object = json.loads(raw_bytes.decode("utf-8"))
    except (UnicodeDecodeError, json.JSONDecodeError) as exc:
        raise DependencyInventoryError(f"Failed to parse {label}: {exc}") from exc
    doc = _expect_inventory_object(raw_obj, label)
    if doc.get("schema_version") != INVENTORY_SCHEMA_VERSION:
        raise DependencyInventoryError(f"Unsupported inventory schema_version in {label}.")
    return DependencyInventory(
        schema_version=INVENTORY_SCHEMA_VERSION,
        composer_file=_expect_sibling_name(doc.get("composer_file"), "composer_file"),
        lock_file=_expect_sibling_name(doc.get("lock_file"), "lock_file"),
        reproduce_command=_expect_inventory_text(doc.get("reproduce_command"), "reproduce_command"),
        dependencies=_parse_dependency_list(doc.get("dependencies")),
    )


def load_dependency_inventory(inventory_path: Path) -> DependencyInventory:
    try:
        raw_bytes = inventory_path.read_bytes()
    except OSError as exc:
        raise DependencyInventoryError(f"Failed to read {inventory_path.name}: {exc}") from exc
    return load_dependency_inventory_from_bytes(raw_bytes, inventory_path.name)


def resolve_inventory_path(
    manifest: PublicManifest,
    explicit_path: Path | None = None,
    repo_root: Path | None = None,
) -> Path | None:
    if explicit_path is not None:
        return explicit_path
    if manifest.dependency_inventory is None:
        return None
    if repo_root is not None:
        return repo_root / manifest.dependency_inventory
    root = manifest.manifest_root if manifest.manifest_root is not None else DEFAULT_REPO_ROOT
    return root / manifest.dependency_inventory


def _decode_json_object(
    raw: bytes | None,
    path_label: str,
    missing_code: str,
) -> tuple[dict[str, object] | None, list[DependencyFinding]]:
    if raw is None:
        return (None, [DependencyFinding(missing_code, path_label, "Required Composer metadata file missing.")])
    try:
        parsed: object = json.loads(raw.decode("utf-8"))
    except (UnicodeDecodeError, json.JSONDecodeError) as exc:
        return (None, [DependencyFinding("DEPENDENCY_LOCK_INVALID", path_label, f"Invalid JSON: {exc}")])
    if not isinstance(parsed, dict):
        return (None, [DependencyFinding("DEPENDENCY_LOCK_INVALID", path_label, "Expected JSON object.")])
    return (parsed, [])


def _check_unlisted_composer_requires(
    inventory: DependencyInventory,
    composer_doc: dict[str, object],
    composer_label: str,
) -> list[DependencyFinding]:
    findings: list[DependencyFinding] = []
    require_dev = composer_doc.get("require-dev")
    if isinstance(require_dev, dict) and require_dev:
        msg = "Standalone release composer.json must not declare require-dev dependencies."
        findings.append(DependencyFinding("DEPENDENCY_DEV_PACKAGES_PRESENT", composer_label, msg))
    require = composer_doc.get("require")
    if not isinstance(require, dict):
        return findings
    allowed = {dep.name for dep in inventory.dependencies}
    for pkg_name in sorted(require):
        if pkg_name == "php" or pkg_name.startswith("ext-") or pkg_name in allowed:
            continue
        msg = f"Unlisted package in release composer.json require: {pkg_name}."
        findings.append(DependencyFinding("DEPENDENCY_UNLISTED_COMPOSER_REQUIRE", composer_label, msg))
    return findings


def _check_composer_manifest_alignment(
    inventory: DependencyInventory,
    composer_doc: dict[str, object],
    composer_label: str,
) -> list[DependencyFinding]:
    findings: list[DependencyFinding] = []
    config = composer_doc.get("config")
    if not isinstance(config, dict) or config.get("allow-plugins") is not False:
        msg = "Standalone composer.json must set config.allow-plugins to false."
        findings.append(DependencyFinding("DEPENDENCY_COMPOSER_PLUGINS_ENABLED", composer_label, msg))
    require = composer_doc.get("require")
    if not isinstance(require, dict):
        return findings + [DependencyFinding("DEPENDENCY_LOCK_MISMATCH", composer_label, "Missing require object.")]
    for dep in inventory.dependencies:
        if require.get(dep.name) != dep.version:
            msg = f"composer.json must pin {dep.name} to exact version {dep.version}."
            findings.append(DependencyFinding("DEPENDENCY_LOCK_MISMATCH", composer_label, msg))
    findings.extend(_check_unlisted_composer_requires(inventory, composer_doc, composer_label))
    return findings


def _lock_package_map(lock_doc: dict[str, object]) -> dict[str, dict[str, object]]:
    raw_packages = lock_doc.get("packages")
    if not isinstance(raw_packages, list):
        return {}
    return {
        entry["name"]: entry
        for entry in raw_packages
        if isinstance(entry, dict) and isinstance(entry.get("name"), str)
    }


def _check_lock_alignment(
    inventory: DependencyInventory,
    lock_doc: dict[str, object],
    lock_label: str,
) -> list[DependencyFinding]:
    findings: list[DependencyFinding] = []
    packages = _lock_package_map(lock_doc)
    allowed = {dep.name for dep in inventory.dependencies}
    for extra_name in sorted(set(packages) - allowed):
        msg = f"Unlisted package in release composer.lock: {extra_name}."
        findings.append(DependencyFinding("DEPENDENCY_UNLISTED_LOCK_PACKAGE", lock_label, msg))
    packages_dev = lock_doc.get("packages-dev")
    if not isinstance(packages_dev, list) or packages_dev:
        msg = "Release composer.lock must keep packages-dev empty."
        findings.append(DependencyFinding("DEPENDENCY_DEV_PACKAGES_PRESENT", lock_label, msg))
    for dep in inventory.dependencies:
        findings.extend(_check_single_lock_package(dep, packages.get(dep.name), lock_label))
    return findings


def _check_single_lock_package(
    dep: PinnedDependency,
    pkg: dict[str, object] | None,
    lock_label: str,
) -> list[DependencyFinding]:
    if pkg is None:
        return [DependencyFinding("DEPENDENCY_LOCK_MISMATCH", lock_label, f"Package {dep.name} missing from lock.")]
    findings: list[DependencyFinding] = []
    if pkg.get("version") != dep.version:
        msg = f"Lock version for {dep.name} does not match pinned {dep.version}."
        findings.append(DependencyFinding("DEPENDENCY_LOCK_MISMATCH", lock_label, msg))
    for field in ("source", "dist"):
        section = pkg.get(field)
        ref = section.get("reference") if isinstance(section, dict) else None
        if ref != dep.source_reference:
            msg = f"Lock {field}.reference for {dep.name} does not match pinned {dep.source_reference}."
            findings.append(DependencyFinding("DEPENDENCY_LOCK_MISMATCH", lock_label, msg))
    return findings


def _find_vendor_entries(dependency_files: Mapping[str, bytes], base_prefix: str) -> list[DependencyFinding]:
    msg = "Checked-in vendor tree is forbidden under dependency lock directory."
    return [
        DependencyFinding("DEPENDENCY_VENDOR_DIR_PRESENT", prefixed_dependency_path(base_prefix, rel_path), msg)
        for rel_path in sorted(dependency_files)
        if rel_path == "vendor" or rel_path.startswith("vendor/")
    ]


def verify_lock_alignment_from_bytes(
    inventory: DependencyInventory,
    dependency_files: Mapping[str, bytes],
    base_prefix: str = "",
) -> tuple[DependencyFinding, ...]:
    findings = _find_vendor_entries(dependency_files, base_prefix)
    composer_label = prefixed_dependency_path(base_prefix, inventory.composer_file)
    lock_label = prefixed_dependency_path(base_prefix, inventory.lock_file)
    composer_doc, composer_errs = _decode_json_object(
        dependency_files.get(inventory.composer_file), composer_label, "DEPENDENCY_COMPOSER_MISSING",
    )
    lock_doc, lock_errs = _decode_json_object(
        dependency_files.get(inventory.lock_file), lock_label, "DEPENDENCY_LOCK_MISSING",
    )
    findings.extend(composer_errs + lock_errs)
    if composer_doc is not None:
        findings.extend(_check_composer_manifest_alignment(inventory, composer_doc, composer_label))
    if lock_doc is not None:
        findings.extend(_check_lock_alignment(inventory, lock_doc, lock_label))
    return sorted_dependency_findings(findings)


def _read_sibling_bytes(
    base_dir: Path,
    filename: str,
    prefix: str,
) -> tuple[bytes | None, list[DependencyFinding]]:
    target = base_dir / filename
    label = prefixed_dependency_path(prefix, filename)
    if target.is_symlink() or has_symlink_component(base_dir, filename):
        return (None, [DependencyFinding("DEPENDENCY_SYMLINK", label, "Symlink metadata file rejected.")])
    if not target.exists() or not target.is_file():
        return (None, [])
    if not is_contained_in(base_dir, target):
        return (None, [DependencyFinding("DEPENDENCY_PATH_ESCAPE", label, "Metadata file escapes directory.")])
    return (target.read_bytes(), [])


def verify_lock_alignment(
    inventory: DependencyInventory,
    inventory_path: Path,
    base_prefix: str = "",
) -> tuple[DependencyFinding, ...]:
    base_dir = inventory_path.parent
    findings: list[DependencyFinding] = []
    if (base_dir / "vendor").exists() or (base_dir / "vendor").is_symlink():
        msg = "Checked-in vendor directory is forbidden under dependency lock directory."
        findings.append(
            DependencyFinding("DEPENDENCY_VENDOR_DIR_PRESENT", prefixed_dependency_path(base_prefix, "vendor"), msg)
        )
    dep_files: dict[str, bytes] = {}
    for filename in (inventory.composer_file, inventory.lock_file):
        raw, read_findings = _read_sibling_bytes(base_dir, filename, base_prefix)
        findings.extend(read_findings)
        if raw is not None:
            dep_files[filename] = raw
    if not findings:
        findings.extend(verify_lock_alignment_from_bytes(inventory, dep_files, base_prefix))
    return sorted_dependency_findings(findings)
