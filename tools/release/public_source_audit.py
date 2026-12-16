from __future__ import annotations

import os
import re
from dataclasses import dataclass
from pathlib import Path

from public_manifest import PublicManifest, is_covered_by_exclusions

PROPRIETARY_BUILD_INPUT_PATTERN = re.compile(
    r"LICENSE-PROPRIETARY|Proprietary,\s*all\s+rights\s+reserved|not\s+under\s+the\s+GPL",
    re.IGNORECASE,
)
BUILD_LICENSE_CHECK_FILES = ("package.json", "webpack.config.js")


@dataclass(frozen=True)
class SourceAuditFinding:
    code: str
    path: str
    message: str


@dataclass(frozen=True)
class RequiredInputSpec:
    rel_path: str
    missing_code: str
    symlink_code: str


@dataclass(frozen=True)
class WalkContext:
    source_dir: Path
    known_files: frozenset[str]
    excluded_all: tuple[str, ...]
    skip_dirs: frozenset[str]


def has_symlink_component(base_dir: Path, rel_path: str) -> bool:
    current = base_dir
    for part in rel_path.split("/"):
        current = current / part
        if current.is_symlink():
            return True
    return False


def is_contained_in(base_dir: Path, target: Path) -> bool:
    resolved_base = base_dir.resolve()
    resolved_target = target.resolve()
    return resolved_target == resolved_base or resolved_base in resolved_target.parents


def _audit_required_file(source_dir: Path, spec: RequiredInputSpec) -> SourceAuditFinding | None:
    target = source_dir / spec.rel_path
    if has_symlink_component(source_dir, spec.rel_path):
        return SourceAuditFinding(spec.symlink_code, spec.rel_path, "Symlink component rejected.")
    if not target.exists() or not target.is_file():
        return SourceAuditFinding(spec.missing_code, spec.rel_path, "Required input is missing.")
    if not is_contained_in(source_dir, target):
        return SourceAuditFinding("OUTSIDE_SOURCE_TREE", spec.rel_path, "Path escapes plugin root.")
    return None


def _symlink_findings_in_entries(
    root_path: Path,
    rel_root: str,
    names: list[str],
) -> tuple[list[str], list[SourceAuditFinding]]:
    safe_names: list[str] = []
    findings: list[SourceAuditFinding] = []
    for name in sorted(names):
        if (root_path / name).is_symlink():
            findings.append(
                SourceAuditFinding(
                    "SYMLINK_IN_BUILD_INPUT",
                    f"{rel_root}/{name}",
                    "Symlink entry is forbidden inside readable source inputs.",
                )
            )
            continue
        safe_names.append(name)
    return (safe_names, findings)


def _scan_dir_for_symlinks(source_dir: Path, target_dir: Path) -> list[SourceAuditFinding]:
    findings: list[SourceAuditFinding] = []
    for root, dirs, files in os.walk(target_dir, followlinks=False):
        root_path = Path(root)
        rel_root = root_path.relative_to(source_dir).as_posix()
        safe_dirs, dir_findings = _symlink_findings_in_entries(root_path, rel_root, dirs)
        _, file_findings = _symlink_findings_in_entries(root_path, rel_root, files)
        dirs[:] = safe_dirs
        findings.extend(dir_findings)
        findings.extend(file_findings)
    return findings


def _audit_single_readable_dir(source_dir: Path, rel_dir: str) -> list[SourceAuditFinding]:
    target = source_dir / rel_dir
    if has_symlink_component(source_dir, rel_dir):
        msg = "Readable source dir contains a symlink."
        return [SourceAuditFinding("SYMLINK_IN_BUILD_INPUT", rel_dir, msg)]
    if not target.exists() or not target.is_dir():
        msg = "Required readable source dir is missing."
        return [SourceAuditFinding("MISSING_BUILD_INPUT_DIR", rel_dir, msg)]
    return _scan_dir_for_symlinks(source_dir, target)


def _audit_readable_source_dirs(
    manifest: PublicManifest,
    source_dir: Path,
) -> list[SourceAuditFinding]:
    findings: list[SourceAuditFinding] = []
    for rel_dir in manifest.readable_source_dirs:
        findings.extend(_audit_single_readable_dir(source_dir, rel_dir))
    return findings


def _filter_walk_dirs(
    root_path: Path,
    dirs: list[str],
    context: WalkContext,
) -> tuple[list[str], list[SourceAuditFinding]]:
    rel_root = root_path.relative_to(context.source_dir).as_posix()
    next_dirs: list[str] = []
    findings: list[SourceAuditFinding] = []
    for name in sorted(dirs):
        rel_dir = name if rel_root == "." else f"{rel_root}/{name}"
        if rel_dir in context.skip_dirs:
            continue
        if (root_path / name).is_symlink():
            findings.append(
                SourceAuditFinding("SYMLINK_IN_SOURCE", rel_dir, "Symlink dir rejected.")
            )
            continue
        next_dirs.append(name)
    return (next_dirs, findings)


def _find_unknown_files(
    root_path: Path,
    files: list[str],
    context: WalkContext,
) -> list[SourceAuditFinding]:
    rel_root = root_path.relative_to(context.source_dir).as_posix()
    findings: list[SourceAuditFinding] = []
    for name in sorted(files):
        rel_file = name if rel_root == "." else f"{rel_root}/{name}"
        is_excluded = is_covered_by_exclusions(rel_file, context.excluded_all)
        if rel_file in context.known_files or is_excluded:
            continue
        findings.append(
            SourceAuditFinding(
                "UNKNOWN_SOURCE_FILE",
                rel_file,
                "File is neither listed in runtime_files nor explicitly excluded.",
            )
        )
    return findings


def _audit_unclassified_files(
    manifest: PublicManifest,
    source_dir: Path,
) -> list[SourceAuditFinding]:
    excluded_all = manifest.all_excluded_paths()
    runtime_set = frozenset(entry.path for entry in manifest.runtime_files)
    known = runtime_set | frozenset(manifest.required_build_inputs)
    context = WalkContext(
        source_dir=source_dir,
        known_files=known,
        excluded_all=excluded_all,
        skip_dirs=frozenset(excluded_all) | frozenset(manifest.readable_source_dirs),
    )
    findings: list[SourceAuditFinding] = []
    for root, dirs, files in os.walk(source_dir, followlinks=False):
        root_path = Path(root)
        next_dirs, dir_findings = _filter_walk_dirs(root_path, dirs, context)
        dirs[:] = next_dirs
        findings.extend(dir_findings)
        findings.extend(_find_unknown_files(root_path, files, context))
    return findings


def _audit_build_input_licensing(source_dir: Path) -> list[SourceAuditFinding]:
    findings: list[SourceAuditFinding] = []
    for rel_path in BUILD_LICENSE_CHECK_FILES:
        target = source_dir / rel_path
        if not target.exists() or not target.is_file() or target.is_symlink():
            continue
        text = target.read_text(encoding="utf-8", errors="replace")
        if PROPRIETARY_BUILD_INPUT_PATTERN.search(text) is not None:
            msg = "Build input retains a proprietary license notice or banner."
            findings.append(SourceAuditFinding("PROPRIETARY_BUILD_INPUT", rel_path, msg))
    return findings


def audit_source_tree(manifest: PublicManifest, source_dir: Path) -> tuple[SourceAuditFinding, ...]:
    if not source_dir.exists() or not source_dir.is_dir():
        msg = "Plugin source directory does not exist."
        return (SourceAuditFinding("MISSING_SOURCE_DIR", str(source_dir), msg),)
    specs = [
        RequiredInputSpec(entry.path, "MISSING_RUNTIME_INPUT", "SYMLINK_IN_SOURCE")
        for entry in manifest.runtime_files
    ] + [
        RequiredInputSpec(req_path, "MISSING_BUILD_INPUT", "SYMLINK_IN_BUILD_INPUT")
        for req_path in manifest.required_build_inputs
    ]
    findings = [found for spec in specs if (found := _audit_required_file(source_dir, spec))]
    findings.extend(_audit_readable_source_dirs(manifest, source_dir))
    findings.extend(_audit_unclassified_files(manifest, source_dir))
    findings.extend(_audit_build_input_licensing(source_dir))
    return tuple(sorted(findings, key=lambda item: (item.code, item.path)))


def audit_generated_tree(
    manifest: PublicManifest,
    artwork_dir: Path,
) -> tuple[SourceAuditFinding, ...]:
    if not manifest.generated_files:
        return ()
    if not artwork_dir.exists() or not artwork_dir.is_dir():
        msg = "Generated artwork staging directory does not exist."
        return (SourceAuditFinding("MISSING_GENERATED_ARTWORK_DIR", str(artwork_dir), msg),)
    specs = [
        RequiredInputSpec(
            entry.path,
            "MISSING_GENERATED_ARTWORK",
            "SYMLINK_IN_GENERATED_ARTWORK",
        )
        for entry in manifest.generated_files
    ]
    findings = [found for spec in specs if (found := _audit_required_file(artwork_dir, spec))]
    return tuple(sorted(findings, key=lambda item: (item.code, item.path)))
