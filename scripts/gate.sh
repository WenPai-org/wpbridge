#!/usr/bin/env bash
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT"

cmd="${1:-verify-all}"

verify_vendor_manifest() {
  if [ -f lib/wenpai-admin-ui/VENDOR_MANIFEST.sha256 ]; then
    if command -v sha256sum >/dev/null 2>&1; then
      (cd lib/wenpai-admin-ui && grep -v '^#' VENDOR_MANIFEST.sha256 | sha256sum -c - >/dev/null)
    else
      (cd lib/wenpai-admin-ui && grep -v '^#' VENDOR_MANIFEST.sha256 | shasum -a 256 -c - >/dev/null)
    fi
  fi
}

run_lint() {
  find . \( -path ./vendor -o -path ./node_modules -o -path ./.git -o -path ./dist -o -path ./build \) -prune -o -name '*.php' -print0 | xargs -0 -n1 -P 8 php -l >/dev/null
  if command -v node >/dev/null 2>&1 && [ -f assets/js/admin.js ]; then
    node --check assets/js/admin.js
  fi
  verify_vendor_manifest
  if [ -f scripts/public-docs-gate.py ]; then
    python3 scripts/public-docs-gate.py >/dev/null
  fi
  if [ -x vendor/bin/phpcs ]; then
    vendor/bin/phpcs --standard=phpcs.release.xml.dist .
  fi
  echo "LINT PASS (wpbridge)"
}

run_test() {
  bash tests/run-tests.sh
  echo "TEST PASS (wpbridge)"
}

run_package() {
  local tmp_dir
  tmp_dir="$(mktemp -d)"
  trap 'rm -rf "$tmp_dir"' RETURN
  python3 scripts/build-candidate.py -o "$tmp_dir/wpbridge-candidate.zip" >/dev/null
  unzip -tq "$tmp_dir/wpbridge-candidate.zip" >/dev/null
  echo "PACKAGE PASS (wpbridge)"
}

case "$cmd" in
  lint) run_lint ;;
  test) run_test ;;
  package) run_package ;;
  verify-all)
    run_lint
    run_test
    run_package
    ;;
  *) echo "Usage: $0 {lint|test|package|verify-all}" >&2; exit 2 ;;
esac
