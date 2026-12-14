#!/usr/bin/env bash
# Downloads osTicket's source for PHPStan (phpstan.neon.dist reads osTicket's
# classes from .osticket/upload). Same release and checksum as the smoke test
# (tests/Smoke/Dockerfile). Does nothing when the source is already there.
#
# Usage: tests/phpstan/osticket-source.sh
set -euo pipefail

version="1.18.5"
sha256="f4babd1a60e83710a3e5b78ac2c53ab48b5d84ff1a0b73722a20269ede89f27b"
root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
target="$root/.osticket"
stamp="$target/.version"

if [ -f "$stamp" ] && [ "$(cat "$stamp")" = "$version" ]; then
    exit 0
fi

tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT

curl -fsSL --retry 3 --retry-connrefused -o "$tmp/osticket.zip" \
    "https://github.com/osTicket/osTicket/releases/download/v${version}/osTicket-v${version}.zip"
echo "${sha256}  $tmp/osticket.zip" | sha256sum -c - >/dev/null
unzip -q "$tmp/osticket.zip" 'upload/*' -d "$tmp/src"

rm -rf "$target"
mkdir -p "$target"
mv "$tmp/src/upload" "$target/upload"
echo "$version" > "$stamp"
