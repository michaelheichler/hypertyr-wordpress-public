#!/usr/bin/env bash
# Runs wp-cli in Docker, so the host needs neither PHP nor wp-cli.
set -euo pipefail
repo="$(cd "$(dirname "$0")/../.." && pwd)"
wp() {
	docker run --rm --user "$(id -u):$(id -g)" -v "$repo/plugin:/plugin" -w /plugin wordpress:cli-2.12.0 wp --allow-root "$@"
}
wp i18n make-pot . languages/hypertyr.pot --domain=hypertyr --file-comment="" \
	--exclude=assets/dist,node_modules,vendor,tests,lib/action-scheduler --skip-audit
pot="$repo/plugin/languages/hypertyr.pot"
sed -E 's/^#\. translators:[[:space:]]*/#. /; /^"POT-Creation-Date:/d' "$pot" > "$pot.tmp"
mv "$pot.tmp" "$pot"
node "$repo/tools/i18n/build-po.mjs" "$repo/plugin/languages/hypertyr.pot" \
	"$repo/tools/i18n/de_DE.json" "$repo/plugin/languages/hypertyr-de_DE.po"
wp i18n make-mo languages/hypertyr-de_DE.po languages
rm -f "$repo"/plugin/languages/hypertyr-de_DE-*.json
wp i18n make-json languages/hypertyr-de_DE.po languages --no-purge \
	--use-map=languages/js-map.json
