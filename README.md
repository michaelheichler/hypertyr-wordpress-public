# hypertyr WordPress plugin source

This repository contains the readable source for **hypertyr AI Act Labels & DETECT 1.0.1**. It supports code review and local builds. Use the installable ZIP to add the plugin to WordPress.

Publishers can label images offline. Free hUp signing records the publisher’s declaration in a C2PA credential. A separate DETECT check gives hypertyr’s assessment of the image.

## Rebuild the browser files

Run these commands from the repository root with Node.js and npm.

```sh
(cd plugin && npm ci && npm run build)
```

The build reads [the browser source](plugin/assets/js) and writes scripts and stylesheets to `plugin/assets/dist/`.

## Prepare the PHP source

Use Python 3.10 or later and Composer 2 on your development machine.

```sh
python3 -B tools/release/prepare.py
```

This command combines the [WordPress metadata](tools/release/wordpress.json) with the [entry point](tools/release/entrypoint.php) and [directory description](tools/release/description.txt). It creates `plugin/hypertyr.php` and `plugin/readme.txt`.

Composer restores [Action Scheduler 4.2.0](https://github.com/woocommerce/action-scheduler/tree/9e2c6b02e89652bade4445ea2ca5fb12e0fa7242) from the lock file. The build disables Composer plugins and scripts. It checks every upstream file against the [inventory](tools/release/dependencies/inventory.json) and copies the 100 runtime files into `plugin/lib/action-scheduler/`. The installable ZIP bundles this library. WordPress needs no Composer installation.

To check the restored files offline, run the following command.

```sh
python3 -B tools/release/public_dependency_checks.py --source-dir plugin
```

## Rebuild the German translation

Node.js can rebuild the German catalog from the template and translation map.

```sh
node tools/i18n/build-po.mjs plugin/languages/hypertyr.pot tools/i18n/de_DE.json plugin/languages/hypertyr-de_DE.po
```

After the PHP preparation step, use Docker and Node.js to regenerate the catalogs and JED JSON with WP-CLI.

```sh
bash tools/i18n/rebuild.sh
```

## Artwork and licenses

The installable plugin includes the free labels. Eligible sites obtain certification artwork through the service. Only an image with a valid certificate can display its certification badge.

This repository preserves the notices on embedded interface graphics. It excludes standalone artwork, private catalogs and the tools that assemble the installable ZIP.

- [Plugin code](LICENSE.txt) uses GPL-2.0-or-later.
- [Fira Sans and Fira Mono](plugin/assets/fonts/OFL.txt) use SIL OFL-1.1.
- Action Scheduler uses GPL-3.0-or-later. See `plugin/lib/action-scheduler/license.txt` after preparation.
- The cron-expression library uses MIT. See `plugin/lib/action-scheduler/lib/cron-expression/LICENSE` after preparation.
