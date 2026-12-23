from __future__ import annotations

import json
import re
from collections.abc import Mapping
from dataclasses import dataclass, field
from pathlib import Path
from types import MappingProxyType

SCHEMA_VERSION = 1
EXPECTED_CHANNEL = "wordpress-org-public"
SLUG_PATTERN = re.compile(r"^[a-z0-9][a-z0-9-]*$")
HTTPS_REPO_URL_PATTERN = re.compile(r"^https://[A-Za-z0-9.-]+/[A-Za-z0-9._/-]+$")
ZIP_TIMESTAMP_PARTS = 6
ZIP_MIN_YEAR = 1980
MAX_MONTH = 12
MAX_DAY = 31
MAX_HOUR = 23
MAX_MINUTE_OR_SECOND = 59
FORBIDDEN_PROTECT_FILES = frozenset(
    {
        "src/Protect/CompleteImage.php",
        "src/Protect/CrossSectionRoots.php",
        "src/Protect/Dct.php",
        "src/Protect/GdSampler.php",
        "src/Protect/GridHasher.php",
        "src/Protect/LinesMatcher.php",
        "src/Protect/PayloadCodec.php",
        "src/Protect/Pixels.php",
        "src/Protect/Pyramid.php",
        "src/Protect/RegionHasher.php",
        "src/Protect/RegionMatcher.php",
        "src/Protect/SpectralLines.php",
    }
)
FORBIDDEN_PROTECT_PATTERN = re.compile(
    r"^src/Protect/.*(Hasher|Matcher|Spectral|CrossSection|Pyramid|GdSampler|PayloadCodec|CompleteImage)",
    re.IGNORECASE,
)
FORBIDDEN_EXACT_PATHS = frozenset(
    {
        "LICENSE-PROPRIETARY",
        "assets/fonts/fira-sans-400-latin.woff2",
        "assets/fonts/fira-sans-900-latin.woff2",
        "assets/labels/qr-cell.json",
        "composer.json",
        "composer.lock",
        "eslint.config.cjs",
        "languages/js-map.json",
        "package-lock.json",
        "package.json",
        "phpcs.xml.dist",
        "phpstan.neon.dist",
        "phpunit-host.xml.dist",
        "phpunit-unit.xml.dist",
        "webpack.config.js",
    }
)
GENERATED_PREFIXES = ("assets/brand/", "assets/preview/", "assets/labels/")
COMPOSER_VENDOR_PATTERN = re.compile(r"^vendor/[a-z0-9][a-z0-9._-]*/[a-z0-9][a-z0-9._-]*/.+$")
FORBIDDEN_PREFIXES = (
    "src/Update/",
    "assets/brand/",
    "assets/preview/",
    "assets/labels/",
    "assets/js/",
    "node_modules/",
    "vendor/",
    "tests/",
)
FORBIDDEN_GENERATED_PATTERNS = (
    re.compile(r"@\d+\.png$", re.IGNORECASE),
    re.compile(r"^assets/labels/eu(/|$)", re.IGNORECASE),
    re.compile(r"^assets/labels/(raster|svg)/badge-", re.IGNORECASE),
    re.compile(r"-50(?:-[^/]*)?\.(png|svg)$", re.IGNORECASE),
    re.compile(r"^assets/labels/svg/.*-qr\.svg$", re.IGNORECASE),
    re.compile(r"\.(php|js|css|map|pem|key)$", re.IGNORECASE),
)
FORBIDDEN_PATTERNS = (
    re.compile(r"(^|/)vendor(/|$)", re.IGNORECASE),
    re.compile(r"(^|/)node_modules(/|$)", re.IGNORECASE),
    re.compile(r"(^|/)__tests__(/|$)", re.IGNORECASE),
    re.compile(r"\.(test|spec)\.[cm]?[jt]sx?$", re.IGNORECASE),
    re.compile(r"\.map$", re.IGNORECASE),
    re.compile(r"(phpstan|phpcs|phpunit|brain-monkey|baseline)", re.IGNORECASE),
    re.compile(r"^languages/.*\.(po|pot)$", re.IGNORECASE),
    re.compile(r"\.(pem|key|p12|pfx|jks|kdbx)$", re.IGNORECASE),
    re.compile(r"(^|/)(id_rsa|id_ed25519)(\.pub)?$", re.IGNORECASE),
    re.compile(r"(^|/)secrets\.(json|ya?ml|php|env|txt)$", re.IGNORECASE),
)
FORBIDDEN_COMPOSER_PATTERNS = (
    re.compile(r"^vendor/(composer|bin)(/|$)", re.IGNORECASE),
    re.compile(r"^vendor/autoload\.php$", re.IGNORECASE),
    re.compile(r"^vendor/.+/vendor(/|$)", re.IGNORECASE),
    re.compile(r"(^|/)node_modules(/|$)", re.IGNORECASE),
    re.compile(r"(^|/)__tests__(/|$)", re.IGNORECASE),
    re.compile(r"\.(test|spec)\.[cm]?[jt]sx?$", re.IGNORECASE),
    re.compile(r"\.map$", re.IGNORECASE),
    re.compile(r"(phpstan|phpcs|phpunit|brain-monkey|baseline)", re.IGNORECASE),
    re.compile(r"\.(pem|key|p12|pfx|jks|kdbx)$", re.IGNORECASE),
    re.compile(r"(^|/)(id_rsa|id_ed25519)(\.pub)?$", re.IGNORECASE),
    re.compile(r"(^|/)secrets\.(json|ya?ml|php|env|txt)$", re.IGNORECASE),
)
GLOB_CHARS = frozenset({"*", "?", "[", "]"})


class ManifestError(ValueError):
    """Separate manifest errors from value errors because release scripts return exit code 2 for invalid manifests."""


@dataclass(frozen=True)
class RightsGroup:
    name: str
    license: str
    origin: str
    status: str
    notice: str


@dataclass(frozen=True)
class PublicSourceSpec:
    repository_url: str | None
    status: str
    build_command: str
    notice: str


@dataclass(frozen=True)
class RuntimeFileEntry:
    path: str
    rights_group: str


@dataclass(frozen=True)
class ManifestHeader:
    channel: str
    plugin_slug: str
    source_root: str
    max_zip_mb: float
    zip_timestamp: tuple[int, int, int, int, int, int]
    file_mode: int


@dataclass(frozen=True)
class _ManifestSections:
    rights_groups: Mapping[str, RightsGroup]
    required_build_inputs: tuple[str, ...]
    readable_source_dirs: tuple[str, ...]
    excluded_paths: Mapping[str, tuple[str, ...]]
    runtime_files: tuple[RuntimeFileEntry, ...]
    generated_files: tuple[RuntimeFileEntry, ...]
    artwork_generator: str | None
    public_source: PublicSourceSpec | None
    dependency_inventory: str | None = None
    composer_files: tuple[RuntimeFileEntry, ...] = ()


@dataclass(frozen=True)
class PublicManifest:
    schema_version: int
    channel: str
    plugin_slug: str
    source_root: str
    max_zip_mb: float
    zip_timestamp: tuple[int, int, int, int, int, int]
    file_mode: int
    rights_groups: Mapping[str, RightsGroup]
    required_build_inputs: tuple[str, ...]
    readable_source_dirs: tuple[str, ...]
    excluded_paths: Mapping[str, tuple[str, ...]]
    runtime_files: tuple[RuntimeFileEntry, ...]
    generated_files: tuple[RuntimeFileEntry, ...] = ()
    artwork_generator: str | None = None
    public_source: PublicSourceSpec | None = None
    dependency_inventory: str | None = None
    manifest_root: Path | None = field(default=None, compare=False, repr=False)
    composer_files: tuple[RuntimeFileEntry, ...] = ()
    artwork_profile: str | None = None

    def runtime_map(self) -> dict[str, RuntimeFileEntry]:
        return {entry.path: entry for entry in self.runtime_files}

    def composer_paths(self) -> frozenset[str]:
        return frozenset(entry.path for entry in self.composer_files)

    def all_archive_files(self) -> tuple[RuntimeFileEntry, ...]:
        combined = (*self.runtime_files, *self.generated_files, *self.composer_files)
        return tuple(sorted(combined, key=lambda item: item.path))

    def all_excluded_paths(self) -> tuple[str, ...]:
        collected: list[str] = []
        for paths in self.excluded_paths.values():
            collected.extend(paths)
        return tuple(sorted(set(collected)))


def is_safe_relative_path(raw: str) -> bool:
    if not raw or "\x00" in raw or "\\" in raw or raw.startswith("/") or raw.endswith("/"):
        return False
    if any(char in GLOB_CHARS for char in raw):
        return False
    parts = raw.split("/")
    return all(part not in ("", ".", "..") for part in parts)


def is_hidden_path(rel_path: str) -> bool:
    return any(part.startswith(".") for part in rel_path.split("/"))


def is_forbidden_runtime_path(rel_path: str) -> bool:
    if not is_safe_relative_path(rel_path) or is_hidden_path(rel_path):
        return True
    if rel_path in FORBIDDEN_EXACT_PATHS:
        return True
    if rel_path == "src/Update" or any(rel_path.startswith(pfx) for pfx in FORBIDDEN_PREFIXES):
        return True
    if rel_path in FORBIDDEN_PROTECT_FILES:
        return True
    if FORBIDDEN_PROTECT_PATTERN.search(rel_path) is not None:
        return True
    return any(pattern.search(rel_path) is not None for pattern in FORBIDDEN_PATTERNS)


def is_forbidden_generated_path(rel_path: str) -> bool:
    if not is_safe_relative_path(rel_path) or is_hidden_path(rel_path):
        return True
    if not any(rel_path.startswith(prefix) for prefix in GENERATED_PREFIXES):
        return True
    if any(pattern.search(rel_path) is not None for pattern in FORBIDDEN_GENERATED_PATTERNS):
        return True
    return any(pattern.search(rel_path) is not None for pattern in FORBIDDEN_PATTERNS)


def is_forbidden_composer_path(rel_path: str) -> bool:
    if not is_safe_relative_path(rel_path) or is_hidden_path(rel_path):
        return True
    if COMPOSER_VENDOR_PATTERN.fullmatch(rel_path) is None:
        return True
    return any(pattern.search(rel_path) is not None for pattern in FORBIDDEN_COMPOSER_PATTERNS)


def is_forbidden_archive_path(
    rel_path: str,
    allowed_composer_paths: frozenset[str] = frozenset(),
) -> bool:
    if rel_path.startswith("vendor/"):
        return rel_path not in allowed_composer_paths or is_forbidden_composer_path(rel_path)
    if any(rel_path.startswith(prefix) for prefix in GENERATED_PREFIXES):
        return is_forbidden_generated_path(rel_path)
    return is_forbidden_runtime_path(rel_path)


def is_covered_by_exclusions(rel_path: str, excluded: tuple[str, ...]) -> bool:
    return any(rel_path == item or rel_path.startswith(f"{item}/") for item in excluded)


def _require_mapping(value: object, label: str) -> dict[str, object]:
    if not isinstance(value, dict):
        raise ManifestError(f"{label} must be a JSON object.")
    return value


def _require_non_empty_str(value: object, label: str) -> str:
    if not isinstance(value, str) or not value.strip():
        raise ManifestError(f"{label} must be a non-empty string.")
    return value


def _require_path_list(value: object, label: str) -> tuple[str, ...]:
    if not isinstance(value, list):
        raise ManifestError(f"{label} must be a JSON array.")
    seen: set[str] = set()
    parsed: list[str] = []
    for item in value:
        path = _require_non_empty_str(item, f"{label} entry")
        if not is_safe_relative_path(path):
            raise ManifestError(f"Unsafe path in {label}: {path}")
        if path in seen:
            raise ManifestError(f"Duplicate path in {label}: {path}")
        seen.add(path)
        parsed.append(path)
    return tuple(parsed)


def _parse_timestamp(raw: object) -> tuple[int, int, int, int, int, int]:
    is_valid_list = (
        isinstance(raw, list)
        and len(raw) == ZIP_TIMESTAMP_PARTS
        and all(isinstance(part, int) for part in raw)
    )
    if not is_valid_list:
        raise ManifestError("reproducibility.zip_timestamp must be a 6-integer list.")
    year, month, day, hour, minute, second = raw
    if year < ZIP_MIN_YEAR or not (1 <= month <= MAX_MONTH) or not (1 <= day <= MAX_DAY):
        raise ManifestError(f"Invalid zip_timestamp date: {raw}")
    if not (0 <= hour <= MAX_HOUR and 0 <= minute <= MAX_MINUTE_OR_SECOND):
        raise ManifestError(f"Invalid zip_timestamp time: {raw}")
    if not (0 <= second <= MAX_MINUTE_OR_SECOND):
        raise ManifestError(f"Invalid zip_timestamp second: {raw}")
    return (year, month, day, hour, minute, second)


def _parse_file_mode(raw: object) -> int:
    text = _require_non_empty_str(raw, "reproducibility.file_mode")
    if not re.fullmatch(r"0?[0-7]{3}", text):
        raise ManifestError(f"Invalid octal file_mode: {text}")
    return int(text, 8)


def _parse_rights_groups(raw: object) -> Mapping[str, RightsGroup]:
    mapping = _require_mapping(raw, "rights_groups")
    if not mapping:
        raise ManifestError("rights_groups must not be empty.")
    groups: dict[str, RightsGroup] = {}
    for name, item in mapping.items():
        details = _require_mapping(item, f"rights_groups.{name}")
        groups[name] = RightsGroup(
            name=name,
            license=_require_non_empty_str(details.get("license"), f"rights_groups.{name}.license"),
            origin=_require_non_empty_str(details.get("origin"), f"rights_groups.{name}.origin"),
            status=_require_non_empty_str(details.get("status"), f"rights_groups.{name}.status"),
            notice=_require_non_empty_str(details.get("notice"), f"rights_groups.{name}.notice"),
        )
    return MappingProxyType(groups)


def _parse_public_source(raw: object) -> PublicSourceSpec | None:
    if raw is None:
        return None
    section = _require_mapping(raw, "public_source")
    raw_url = section.get("repository_url")
    repo_url: str | None = None
    if raw_url is not None:
        repo_url = _require_non_empty_str(raw_url, "public_source.repository_url")
        if not HTTPS_REPO_URL_PATTERN.fullmatch(repo_url):
            raise ManifestError(f"public_source.repository_url must use HTTPS: {repo_url}")
    return PublicSourceSpec(
        repository_url=repo_url,
        status=_require_non_empty_str(section.get("status"), "public_source.status"),
        build_command=_require_non_empty_str(
            section.get("build_command"),
            "public_source.build_command",
        ),
        notice=_require_non_empty_str(section.get("notice"), "public_source.notice"),
    )


def _parse_excluded_paths(raw: object) -> Mapping[str, tuple[str, ...]]:
    mapping = _require_mapping(raw, "excluded_paths")
    parsed: dict[str, tuple[str, ...]] = {}
    for category, items in mapping.items():
        parsed[category] = _require_path_list(items, f"excluded_paths.{category}")
    return MappingProxyType(parsed)


def _validate_runtime_entry(
    record: dict[str, object],
    rights_groups: Mapping[str, RightsGroup],
    excluded_all: tuple[str, ...],
) -> RuntimeFileEntry:
    rel_path = _require_non_empty_str(record.get("path"), "runtime_files[].path")
    group = _require_non_empty_str(record.get("rights_group"), "runtime_files[].rights_group")
    if not is_safe_relative_path(rel_path):
        raise ManifestError(f"Unsafe runtime file path: {rel_path}")
    if group not in rights_groups:
        raise ManifestError(f"Unknown rights_group {group} for {rel_path}")
    if is_covered_by_exclusions(rel_path, excluded_all):
        raise ManifestError(f"Runtime file overlaps excluded_paths: {rel_path}")
    if is_forbidden_runtime_path(rel_path):
        raise ManifestError(f"Forbidden path listed in runtime_files: {rel_path}")
    return RuntimeFileEntry(path=rel_path, rights_group=group)


def _parse_runtime_files(
    raw: object,
    rights_groups: Mapping[str, RightsGroup],
    excluded_all: tuple[str, ...],
) -> tuple[RuntimeFileEntry, ...]:
    if not isinstance(raw, list) or not raw:
        raise ManifestError("runtime_files must be a non-empty JSON array.")
    seen: set[str] = set()
    entries: list[RuntimeFileEntry] = []
    for item in raw:
        record = _require_mapping(item, "runtime_files entry")
        entry = _validate_runtime_entry(record, rights_groups, excluded_all)
        if entry.path in seen:
            raise ManifestError(f"Duplicate runtime file path: {entry.path}")
        seen.add(entry.path)
        entries.append(entry)
    return tuple(sorted(entries, key=lambda entry: entry.path))


def _validate_generated_entry(
    record: dict[str, object],
    rights_groups: Mapping[str, RightsGroup],
    runtime_paths: frozenset[str],
) -> RuntimeFileEntry:
    rel_path = _require_non_empty_str(record.get("path"), "generated_artwork.files[].path")
    group = _require_non_empty_str(
        record.get("rights_group"),
        "generated_artwork.files[].rights_group",
    )
    if group not in rights_groups:
        raise ManifestError(f"Unknown rights_group {group} for generated {rel_path}")
    if rel_path in runtime_paths:
        raise ManifestError(f"Generated file duplicates runtime_files path: {rel_path}")
    if is_forbidden_generated_path(rel_path):
        raise ManifestError(f"Forbidden path listed in generated_artwork.files: {rel_path}")
    return RuntimeFileEntry(path=rel_path, rights_group=group)


def _parse_generated_entries(
    files_raw: object,
    rights_groups: Mapping[str, RightsGroup],
    runtime_paths: frozenset[str],
) -> tuple[RuntimeFileEntry, ...]:
    if not isinstance(files_raw, list) or not files_raw:
        raise ManifestError("generated_artwork.files must be a non-empty JSON array.")
    seen: set[str] = set()
    entries: list[RuntimeFileEntry] = []
    for item in files_raw:
        record = _require_mapping(item, "generated_artwork.files entry")
        entry = _validate_generated_entry(record, rights_groups, runtime_paths)
        if entry.path in seen:
            raise ManifestError(f"Duplicate generated file path: {entry.path}")
        seen.add(entry.path)
        entries.append(entry)
    return tuple(sorted(entries, key=lambda item: item.path))


def _parse_generated_artwork(
    raw: object,
    rights_groups: Mapping[str, RightsGroup],
    runtime_paths: frozenset[str],
) -> tuple[str | None, tuple[RuntimeFileEntry, ...]]:
    if raw is None:
        return (None, ())
    section = _require_mapping(raw, "generated_artwork")
    generator = _require_non_empty_str(section.get("generator"), "generated_artwork.generator")
    if not is_safe_relative_path(generator):
        raise ManifestError(f"Unsafe generated_artwork.generator path: {generator}")
    entries = _parse_generated_entries(section.get("files"), rights_groups, runtime_paths)
    return (generator, entries)


def _parse_header(doc: dict[str, object]) -> ManifestHeader:
    if doc.get("schema_version") != SCHEMA_VERSION:
        raise ManifestError(f"Unsupported schema_version: {doc.get('schema_version')}")
    channel = _require_non_empty_str(doc.get("channel"), "channel")
    if channel != EXPECTED_CHANNEL:
        raise ManifestError(f"Unexpected manifest channel: {channel}")
    slug = _require_non_empty_str(doc.get("plugin_slug"), "plugin_slug")
    if not SLUG_PATTERN.fullmatch(slug):
        raise ManifestError(f"Invalid plugin_slug: {slug}")
    source_root = _require_non_empty_str(doc.get("source_root"), "source_root")
    if not is_safe_relative_path(source_root):
        raise ManifestError(f"Invalid source_root: {source_root}")
    max_zip_mb = doc.get("max_zip_mb")
    is_number = isinstance(max_zip_mb, (int, float)) and not isinstance(max_zip_mb, bool)
    if not is_number or max_zip_mb <= 0:
        raise ManifestError("max_zip_mb must be a positive number.")
    repro = _require_mapping(doc.get("reproducibility"), "reproducibility")
    return ManifestHeader(
        channel=channel,
        plugin_slug=slug,
        source_root=source_root,
        max_zip_mb=float(max_zip_mb),
        zip_timestamp=_parse_timestamp(repro.get("zip_timestamp")),
        file_mode=_parse_file_mode(repro.get("file_mode")),
    )


def _read_manifest_json(manifest_path: Path) -> dict[str, object]:
    try:
        raw_obj: object = json.loads(manifest_path.read_text(encoding="utf-8"))
    except (OSError, json.JSONDecodeError) as exc:
        raise ManifestError(f"Failed to read manifest {manifest_path}: {exc}") from exc
    return _require_mapping(raw_obj, "manifest")


def _parse_build_inputs(raw: object) -> tuple[tuple[str, ...], tuple[str, ...]]:
    build_inputs = _require_mapping(raw, "build_inputs")
    required = _require_path_list(build_inputs.get("required_files"), "build_inputs.required_files")
    readable = _require_path_list(
        build_inputs.get("readable_source_dirs"),
        "build_inputs.readable_source_dirs",
    )
    return (required, readable)


def _parse_dependency_inventory(raw: object) -> str | None:
    if raw is None:
        return None
    rel_path = _require_non_empty_str(raw, "dependency_inventory")
    if not is_safe_relative_path(rel_path) or is_hidden_path(rel_path):
        raise ManifestError(f"Unsafe dependency_inventory path: {rel_path}")
    return rel_path


def _validate_composer_entry(
    record: dict[str, object],
    rights_groups: Mapping[str, RightsGroup],
    occupied_paths: frozenset[str],
) -> RuntimeFileEntry:
    rel_path = _require_non_empty_str(record.get("path"), "composer_dependencies.files[].path")
    group = _require_non_empty_str(record.get("rights_group"), "composer_dependencies.files[].rights_group")
    if group not in rights_groups:
        raise ManifestError(f"Unknown rights_group {group} for composer {rel_path}")
    if rel_path in occupied_paths:
        raise ManifestError(f"Composer file duplicates manifest path: {rel_path}")
    if is_forbidden_composer_path(rel_path):
        raise ManifestError(f"Forbidden path listed in composer_dependencies.files: {rel_path}")
    return RuntimeFileEntry(path=rel_path, rights_group=group)


def _parse_composer_entries(
    files_raw: object,
    rights_groups: Mapping[str, RightsGroup],
    occupied_paths: frozenset[str],
) -> tuple[RuntimeFileEntry, ...]:
    if not isinstance(files_raw, list) or not files_raw:
        raise ManifestError("composer_dependencies.files must be a non-empty JSON array.")
    seen: set[str] = set()
    entries: list[RuntimeFileEntry] = []
    for item in files_raw:
        record = _require_mapping(item, "composer_dependencies.files entry")
        entry = _validate_composer_entry(record, rights_groups, occupied_paths)
        if entry.path in seen:
            raise ManifestError(f"Duplicate composer file path: {entry.path}")
        seen.add(entry.path)
        entries.append(entry)
    return tuple(sorted(entries, key=lambda item: item.path))


def _parse_composer_dependencies(
    raw: object,
    rights_groups: Mapping[str, RightsGroup],
    occupied_paths: frozenset[str],
) -> tuple[RuntimeFileEntry, ...]:
    if raw is None:
        return ()
    section = _require_mapping(raw, "composer_dependencies")
    return _parse_composer_entries(section.get("files"), rights_groups, occupied_paths)


def _parse_sections(doc: dict[str, object]) -> _ManifestSections:
    rights_groups = _parse_rights_groups(doc.get("rights_groups"))
    required_files, readable_dirs = _parse_build_inputs(doc.get("build_inputs"))
    excluded_paths = _parse_excluded_paths(doc.get("excluded_paths"))
    excluded_all = tuple(sorted({path for items in excluded_paths.values() for path in items}))
    runtime_files = _parse_runtime_files(doc.get("runtime_files"), rights_groups, excluded_all)
    runtime_paths = frozenset(entry.path for entry in runtime_files)
    generator, generated_files = _parse_generated_artwork(doc.get("generated_artwork"), rights_groups, runtime_paths)
    dep_inv = _parse_dependency_inventory(doc.get("dependency_inventory"))
    composer_raw = doc.get("composer_dependencies")
    if composer_raw is not None and dep_inv is None:
        raise ManifestError("composer_dependencies requires dependency_inventory.")
    occupied = runtime_paths | frozenset(entry.path for entry in generated_files)
    composer_files = _parse_composer_dependencies(composer_raw, rights_groups, occupied)
    return _ManifestSections(
        rights_groups, required_files, readable_dirs, excluded_paths,
        runtime_files, generated_files, generator,
        _parse_public_source(doc.get("public_source")), dep_inv, composer_files,
    )


def _resolve_manifest_root(manifest_path: Path) -> Path:
    resolved = manifest_path.resolve()
    if resolved.parent.name == "release" and len(resolved.parents) >= 3 and resolved.parents[1].name == "tools":
        return resolved.parents[2]
    return resolved.parent


def load_manifest(manifest_path: Path) -> PublicManifest:
    doc = _read_manifest_json(manifest_path)
    header = _parse_header(doc)
    sections = _parse_sections(doc)
    profile = doc.get("artwork_profile")
    if profile is not None and profile != "hypertyr-originals":
        raise ManifestError("Unknown artwork profile.")
    return PublicManifest(
        SCHEMA_VERSION, header.channel, header.plugin_slug, header.source_root,
        header.max_zip_mb, header.zip_timestamp, header.file_mode,
        sections.rights_groups, sections.required_build_inputs, sections.readable_source_dirs,
        sections.excluded_paths, sections.runtime_files, sections.generated_files,
        sections.artwork_generator, sections.public_source, sections.dependency_inventory,
        _resolve_manifest_root(manifest_path), sections.composer_files, profile,
    )
