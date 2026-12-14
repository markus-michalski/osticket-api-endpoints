#!/usr/bin/env bash
# Builds the release ZIP from .releaseinclude and compares its files with the
# files the plugin needs at runtime.
#
# The ZIP is built the way the release build does it: every line of
# .releaseinclude is a path (copied with its contents) or a glob; paths that
# do not exist are skipped. The expected files are all files under version
# control except the development files listed in DEV_ONLY below, so a new
# runtime file that .releaseinclude does not ship fails this check, as does a
# development file it ships.
#
# Usage: tests/Release/check-zip.sh [zip-path]   (default: a temporary file)
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$root"

# Files under version control that are not part of the plugin as installed
DEV_ONLY=(
    '.github/*'
    '.gitignore'
    '.releaseinclude'
    'CONTRIBUTING.md'
    'composer.json'
    'composer.lock'
    'docs/*'
    'openapi.yaml'
    'phpcs.xml.dist'
    'phpstan-baseline.neon'
    'phpstan.neon.dist'
    'phpunit.xml.dist'
    'tests/*'
)

work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
stage="$work/api-endpoints"
mkdir -p "$stage"

while IFS= read -r pattern || [ -n "$pattern" ]; do
    pattern="$(printf '%s' "$pattern" | sed 's/^[[:space:]]*//;s/[[:space:]]*$//')"
    [[ -z "$pattern" || "$pattern" == \#* ]] && continue

    if [[ "$pattern" == *"*"* ]]; then
        base="$(dirname "$pattern")"
        mkdir -p "$stage/$base"
        # shellcheck disable=SC2086
        cp ./$pattern "$stage/$base/" 2>/dev/null || true
    elif [ -e "./$pattern" ]; then
        mkdir -p "$(dirname "$stage/$pattern")"
        cp -r "./$pattern" "$stage/$pattern"
    else
        echo "Warning: .releaseinclude lists '$pattern', which does not exist" >&2
    fi
done < .releaseinclude

zip_path="${1:-$work/api-endpoints.zip}"
(cd "$work" && zip -rq "$zip_path" api-endpoints)

unzip -Z1 "$zip_path" | grep -v '/$' | sed 's#^api-endpoints/##' | sort > "$work/shipped.txt"

git ls-files | while IFS= read -r file; do
    for dev in "${DEV_ONLY[@]}"; do
        # shellcheck disable=SC2053
        [[ "$file" == $dev ]] && continue 2
    done
    printf '%s\n' "$file"
done | sort > "$work/expected.txt"

if ! diff -u --label expected --label release-zip "$work/expected.txt" "$work/shipped.txt"; then
    echo >&2
    echo "Release ZIP and runtime files differ ('-' missing from the ZIP, '+' shipped but not a runtime file)." >&2
    echo "Add runtime files to .releaseinclude, or development files to DEV_ONLY in $0." >&2
    exit 1
fi

echo "Release ZIP ships the $(wc -l < "$work/shipped.txt") runtime files"
