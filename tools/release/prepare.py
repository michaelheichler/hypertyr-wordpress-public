"""Prepare the WordPress headers and locked PHP dependencies for local review."""

import json
from pathlib import Path
import shutil
from tempfile import TemporaryDirectory

from public_dependency_checks import (
    DEFAULT_INVENTORY_PATH,
    DEFAULT_REPO_ROOT,
    load_dependency_inventory,
    stage_composer_dependencies,
    verify_dependency_tree,
)
from public_source_audit import has_symlink_component

HERE = Path(__file__).resolve().parent
PLUGIN = DEFAULT_REPO_ROOT / "plugin"


def metadata_files():
    fields = json.loads((HERE / "wordpress.json").read_text(encoding="utf-8"))
    sections = [
        ("Plugin Name", "Description"),
        ("Version", "Requires at least", "Requires PHP"),
        ("Author", "Author URI"),
        ("License", "License URI"),
        ("Text Domain", "Domain Path"),
    ]
    header = ["<?php", "/**"]
    for names in sections:
        if names != sections[0]:
            header.append(" *")
        for key in names:
            header.append(f" * {key + ':':19}{fields[key]}")
    header.append(" */")
    source = (HERE / "entrypoint.php").read_text(encoding="utf-8")
    main = "\n".join(header) + source.removeprefix("<?php")

    fields["Stable tag"] = fields["Version"]
    listing = [f"=== {fields['Plugin Name']} ==="]
    for group in [
        ("Contributors", "Tags"),
        ("Requires at least", "Tested up to", "Requires PHP", "Stable tag"),
        ("License", "License URI"),
    ]:
        listing.extend(f"{key}: {fields[key]}" for key in group)
        listing.append("")
    listing.append((HERE / "description.txt").read_text(encoding="utf-8"))
    return {"hypertyr.php": main, "readme.txt": "\n".join(listing)}


def require_clean(findings):
    if findings:
        raise SystemExit("\n".join(f"{f.code} {f.path} {f.message}" for f in findings))


def restore_libraries():
    inventory = load_dependency_inventory(DEFAULT_INVENTORY_PATH)
    if not verify_dependency_tree(inventory, PLUGIN):
        return
    for package in inventory.dependencies:
        if has_symlink_component(PLUGIN, package.runtime_prefix) or (PLUGIN / package.runtime_prefix).exists():
            raise SystemExit(f"Cannot replace existing files at {package.runtime_prefix}")
    with TemporaryDirectory() as work:
        staging = Path(work)
        require_clean(stage_composer_dependencies(DEFAULT_INVENTORY_PATH, staging))
        for package in inventory.dependencies:
            root = PLUGIN / package.runtime_prefix
            root.mkdir(parents=True)
            for name in package.files:
                target = root / name
                target.parent.mkdir(parents=True, exist_ok=True)
                shutil.copyfile(staging / package.vendor_subdir / name, target)
    require_clean(verify_dependency_tree(inventory, PLUGIN))


def main():
    files = metadata_files()
    for name, content in files.items():
        path = PLUGIN / name
        if path.is_symlink() or (path.exists() and path.read_bytes() != content.encode("utf-8")):
            raise SystemExit(f"Cannot replace existing file {path}")
    restore_libraries()
    for name, content in files.items():
        path = PLUGIN / name
        if not path.exists():
            with path.open("xb") as output:
                output.write(content.encode("utf-8"))
    print("WordPress metadata and PHP dependencies match the source inventory.")


if __name__ == "__main__":
    main()
