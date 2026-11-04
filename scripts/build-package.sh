#!/usr/bin/env bash
set -Eeuo pipefail
ROOT="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)"
VERSION="$(tr -d '[:space:]' < "$ROOT/VERSION")"
OUTPUT="${1:-$(dirname "$ROOT")/printpilot-$VERSION.tar.gz}"

find "$ROOT" -type d -name '__pycache__' -prune -exec rm -rf {} +
find "$ROOT" -type f \( -name '*.pyc' -o -name '*.pyo' -o -name '.DS_Store' \) -delete
rm -f "$ROOT/MANIFEST.sha256"

"$ROOT/tests/validate-package.sh"

(
  cd "$ROOT"
  find . -type f ! -name 'MANIFEST.sha256' -print0 | sort -z | xargs -0 sha256sum > MANIFEST.sha256
  sha256sum --check --quiet MANIFEST.sha256
)

rm -f "$OUTPUT"
tar --owner=0 --group=0 --numeric-owner -C "$(dirname "$ROOT")" -czf "$OUTPUT" "$(basename "$ROOT")"
sha256sum "$OUTPUT" > "$OUTPUT.sha256"
echo "Created $OUTPUT"
