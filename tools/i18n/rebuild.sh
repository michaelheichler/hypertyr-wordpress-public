#!/usr/bin/env bash
# Runs wp-cli on the demo host like tools/demo-php-checks.sh, because the owner rules out Docker on the workstation.
set -euo pipefail
repo="$(cd "$(dirname "$0")/../.." && pwd)"
langs="$repo/plugin/languages"
HOST="${WP_DEV_HOST:-root@10.0.0.70}"
KEY="${WP_DEV_KEY:-$HOME/.ssh/id_ed25519_gpu02}"
RUN_ID="$(date +%Y%m%d-%H%M%S)-$$"
if [[ ! "$RUN_ID" =~ ^[0-9-]+$ ]]; then
	echo "Unexpected run id $RUN_ID." >&2
	exit 2
fi
RUN_DIR="/srv/hypertyr-tests/runs/i18n-$RUN_ID"
# Because make-pot names the plugin after its folder in the POT header.
WORK="$RUN_DIR/plugin"
WP_CLI_VERSION="2.12.0"

remote() {
	ssh -i "$KEY" -o BatchMode=yes "$HOST" "$@"
}

cleanup() {
	remote "rm -rf -- '/srv/hypertyr-tests/runs/i18n-$RUN_ID'" || true
}
trap cleanup EXIT

# Because a killed ssh session skips the cleanup trap and leaves its run folder behind.
remote "find /srv/hypertyr-tests/runs -maxdepth 1 -name 'i18n-*' -mtime +0 -exec rm -rf -- {} +"

sync_up() {
	rsync -a --delete -e "ssh -i $KEY -o BatchMode=yes" "$@" "$HOST:$WORK/${dest:-}"
	remote "chown -R hypertyrtests:hypertyrtests '$RUN_DIR'"
}

sync_down() {
	rsync -rt --chmod=D755,F644 -e "ssh -i $KEY -o BatchMode=yes" "$HOST:$WORK/languages/" "$langs/"
}

# Pin WP-CLI 2.12.0 because WP-CLI 3.0 removed the make-json option --no-purge.
wp() {
	remote "cd '$WORK' && sudo -u hypertyrtests wp $(printf '%q ' "$@")"
}

found="$(remote "wp --version --allow-root")"
if [[ "$found" != "WP-CLI $WP_CLI_VERSION" ]]; then
	echo "The demo host runs $found, but the catalogs need WP-CLI $WP_CLI_VERSION." >&2
	exit 3
fi
remote "install -d -o hypertyrtests -g hypertyrtests -m 700 '$RUN_DIR' '$WORK'"
dest="" sync_up --exclude node_modules --exclude vendor --exclude .phpunit.cache "$repo/plugin/"

wp i18n make-pot . languages/hypertyr.pot --domain=hypertyr --file-comment="" \
	--exclude=assets/dist,node_modules,vendor,tests,lib/action-scheduler --skip-audit
sync_down
pot="$langs/hypertyr.pot"
sed -E 's/^#\. translators:[[:space:]]*/#. /; /^"POT-Creation-Date:/d' "$pot" > "$pot.tmp"
mv "$pot.tmp" "$pot"
node "$repo/tools/i18n/build-po.mjs" "$pot" "$repo/tools/i18n/de_DE.json" "$langs/hypertyr-de_DE.po"
dest="languages/" sync_up "$langs/"

wp i18n make-mo languages/hypertyr-de_DE.po languages
remote "find '$WORK/languages' -maxdepth 1 -name 'hypertyr-de_DE-*.json' -delete"
wp i18n make-json languages/hypertyr-de_DE.po languages --no-purge \
	--use-map=languages/js-map.json
find "$langs" -maxdepth 1 -name 'hypertyr-de_DE-*.json' -delete
sync_down
