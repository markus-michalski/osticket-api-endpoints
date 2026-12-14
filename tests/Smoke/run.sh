#!/usr/bin/env bash
# Smoke test against a real osTicket.
#
# Builds osTicket 1.18.5 on the given PHP version, mounts the plugin from this
# working tree, installs osTicket and the plugin, runs the tests in
# tests/Smoke inside the container against http://127.0.0.1/api/ and removes
# the stack again.
#
# Usage: tests/Smoke/run.sh [php-version]       (default: 8.3)
#   SMOKE_KEEP=1     keep the stack after the run (remove it with
#                    docker compose -p <project> down -v)
#   SMOKE_PROJECT=x  compose project name (default:
#                    osticket-api-endpoints-smoke-php<version>-<hash of this
#                    directory>, so checkouts and worktrees do not share one)
#
# Needs Docker with Compose v2 and `composer install` in this repository
# (the tests run with its vendor/bin/phpunit).
set -euo pipefail

php_version="${1:-8.3}"
here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
root="$(cd "$here/../.." && pwd)"
path_hash="$(printf '%s' "$root" | cksum | cut -d' ' -f1)"
project="${SMOKE_PROJECT:-osticket-api-endpoints-smoke-php${php_version//./}-${path_hash}}"
plugin_dir="include/plugins/api-endpoints"

if [ ! -x "$root/vendor/bin/phpunit" ]; then
    echo "vendor/bin/phpunit missing: run composer install first" >&2
    exit 1
fi

export SMOKE_PHP_VERSION="$php_version"
compose=(docker compose -p "$project" -f "$here/compose.yml")

finish() {
    local status=$?
    if [ "$status" -ne 0 ]; then
        "${compose[@]}" logs --no-color --tail=200 osticket >&2 || true
    fi
    if [ "${SMOKE_KEEP:-0}" != "1" ]; then
        "${compose[@]}" down -v --remove-orphans >/dev/null 2>&1 || true
    else
        echo "Stack kept: docker compose -p $project -f $here/compose.yml down -v" >&2
    fi
    exit "$status"
}
trap finish EXIT

# A stack kept by SMOKE_KEEP=1 still holds an installed osTicket
"${compose[@]}" down -v --remove-orphans >/dev/null 2>&1 || true
"${compose[@]}" up --build --detach --wait
"${compose[@]}" exec -T -u www-data osticket php "$plugin_dir/tests/Smoke/osticket/install.php"
"${compose[@]}" exec -T -u www-data osticket php "$plugin_dir/tests/Smoke/osticket/plugin.php" install
"${compose[@]}" exec -T -u www-data osticket \
    php "$plugin_dir/vendor/bin/phpunit" -c "$plugin_dir/tests/Smoke/phpunit.xml"
