# hypertyr WordPress plugin source

This archive contains the plugin code, fonts, translations and dependency checks.
Run the commands below from the root of the extracted source tree.

## Artwork and packaging

The installable plugin includes the original free labels so publishers can make
declarations offline. HyperTYR provides an assessment for paid checks. A valid
certificate for the image permits the corresponding paid badge.

The source archive keeps the original interface code and its embedded graphics
with their rights notices. It excludes standalone artwork files, private artwork
catalogs and the tools that assemble the installable ZIP. The steps below
rebuild the browser code and translations and check the bundled PHP dependencies.

## Licenses

- See `LICENSE.txt` and `plugin/LICENSE.txt` for the plugin code. Preserve the separate rights notices in the interface modules.
- Fira Sans and Fira Mono use SIL OFL-1.1 (`plugin/assets/fonts/OFL.txt`).
- Action Scheduler 3.9.3 uses GPL-3.0-or-later (`plugin/lib/action-scheduler/license.txt`).
- The cron-expression library uses MIT (`plugin/lib/action-scheduler/lib/cron-expression/LICENSE`).

## Rebuild JavaScript and Styles

Use Node.js and npm to build the scripts and stylesheets in `plugin/assets/dist/`.

```sh
(cd plugin && npm ci && npm run build)
```

## Rebuild German Translation Catalog

Generate `plugin/languages/hypertyr-de_DE.po` from `plugin/languages/hypertyr.pot`
and `tools/i18n/de_DE.json` with Node.js.

```sh
node tools/i18n/build-po.mjs plugin/languages/hypertyr.pot tools/i18n/de_DE.json plugin/languages/hypertyr-de_DE.po
```

Use Docker and Node.js to regenerate the translation catalogs and JED JSON with WP-CLI.

```sh
bash tools/i18n/rebuild.sh
```

## Verify or Reproduce Bundled PHP Dependencies

Verify the bundled Action Scheduler 3.9.3 files and pinned Composer metadata offline against
`tools/release/dependencies/inventory.json`.

```sh
python3 tools/release/public_dependency_checks.py --source-dir plugin
```

Requires Composer in `PATH` to reproduce the locked upstream package from
`tools/release/dependencies/composer.json` and `tools/release/dependencies/composer.lock`
into an empty or non-existent directory outside the repository with plugins and scripts disabled.

```sh
python3 tools/release/public_dependency_checks.py --reproduce --work-dir /path/to/empty-composer-work-dir --source-dir plugin
```

