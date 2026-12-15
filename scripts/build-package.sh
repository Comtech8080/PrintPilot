#!/usr/bin/env bash
set -Eeuo pipefail
ROOT="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)"

# Build first so MANIFEST.sha256 is regenerated from the exact release source.
# Validation runs before anything is published, and will stop the workflow on failure.
python3 "$ROOT/scripts/build-release.py" "$@"
"$ROOT/tests/validate-package.sh"
