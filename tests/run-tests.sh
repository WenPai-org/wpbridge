#!/usr/bin/env bash
set -uo pipefail
cd "$(dirname "$0")/.."
failures=0
# PHP_BIN: optional PHP binary (default: php). Used e.g. to run the suite on a PHP without ext-sodium.
export PHP_BIN="${PHP_BIN:-php}"
# Test-only libsodium polyfill, prepended to every PHP test script (no-op when ext-sodium is loaded).
SODIUM_PREPEND="-dauto_prepend_file=$PWD/tests/sodium-polyfill.php"

run() {
  local label="$1"
  shift
  echo "=== ${label} ==="
  if "$@"; then
    echo "[PASS] ${label}"
  else
    status=$?
    echo "[FAIL] ${label} (exit ${status})"
    failures=$((failures + 1))
  fi
}

run "PHP syntax (all plugin PHP files)" bash -c 'find . -path ./node_modules -prune -o -path ./vendor -prune -o -path ./.git -prune -o -name "*.php" -print0 | xargs -0 -n1 "$PHP_BIN" -l >/tmp/wpbridge-php-lint.log && cat /tmp/wpbridge-php-lint.log'
run "Security regressions" "$PHP_BIN" "$SODIUM_PREPEND" tests/security-regression-test.php
run "REST repo param (no dot segments)" "$PHP_BIN" "$SODIUM_PREPEND" tests/repo-param-dotdot-test.php
run "Updater regressions" "$PHP_BIN" "$SODIUM_PREPEND" tests/updater-regression-test.php
run "Updater version guard and Site Health" "$PHP_BIN" "$SODIUM_PREPEND" tests/version-guard-contract-test.php
run "Self-update signature policy (dedicated key: strict)" "$PHP_BIN" "$SODIUM_PREPEND" tests/selfupdate-signature-policy-test.php dedicated
run "Self-update signature policy (shared key only)" "$PHP_BIN" "$SODIUM_PREPEND" tests/selfupdate-signature-policy-test.php shared
run "Self-update signature policy (no key)" "$PHP_BIN" "$SODIUM_PREPEND" tests/selfupdate-signature-policy-test.php none
run "Self-update signature policy (dedicated constant: empty array)" "$PHP_BIN" "$SODIUM_PREPEND" tests/selfupdate-signature-policy-test.php empty
run "Self-update signature policy (dedicated constant: string)" "$PHP_BIN" "$SODIUM_PREPEND" tests/selfupdate-signature-policy-test.php string
run "Self-update signature policy (dedicated constant: invalid key)" "$PHP_BIN" "$SODIUM_PREPEND" tests/selfupdate-signature-policy-test.php badkey
run "Self-update integrity logging (admin context)" "$PHP_BIN" "$SODIUM_PREPEND" tests/selfupdate-logger-context-test.php admin
run "Self-update integrity logging (cli context)" "$PHP_BIN" "$SODIUM_PREPEND" tests/selfupdate-logger-context-test.php cli
run "Self-update integrity logging (cron context)" "$PHP_BIN" "$SODIUM_PREPEND" tests/selfupdate-logger-context-test.php cron
run "Self-update integrity logging (switching context)" "$PHP_BIN" "$SODIUM_PREPEND" tests/selfupdate-logger-context-test.php switching
run "Self-update integrity logging (unavailable context)" "$PHP_BIN" "$SODIUM_PREPEND" tests/selfupdate-logger-context-test.php unavailable
run "Update authorization" "$PHP_BIN" "$SODIUM_PREPEND" tests/update-authorization-test.php
run "Artifact signatures" "$PHP_BIN" "$SODIUM_PREPEND" tests/artifact-signature-test.php
run "Sodium safe wrappers" "$PHP_BIN" "$SODIUM_PREPEND" tests/sodium-safe-test.php
run "Site Health sources" "$PHP_BIN" "$SODIUM_PREPEND" tests/site-health-sources-test.php
run "Repository contracts" "$PHP_BIN" "$SODIUM_PREPEND" tests/static-contract-test.php
run "Admin JavaScript syntax" node --check assets/js/admin.js
run "REST route contracts" php tests/rest-contract-test.php
run "Bridge client contracts" php tests/bridge-client-contract-test.php
run "Multisite source options and WP 7.2 headers" "$PHP_BIN" "$SODIUM_PREPEND" tests/unit-multisite-source-options.php
run "Batch 1 backend, link, security, and performance audit" "$PHP_BIN" "$SODIUM_PREPEND" tests/batch1-audit-remediation-test.php
run "WenPai Admin UI 4.0 & ecosystem suite integration" "$PHP_BIN" "$SODIUM_PREPEND" tests/suite-integration-test.php
run "WenPai Admin UI v0.15.0 redesign & decoupled mall contracts" "$PHP_BIN" "$SODIUM_PREPEND" tests/admin-ui-v015-redesign-test.php
run "Wave C5 routine admin_init zero-sync-HTTP & non-Cron zero-retry contracts" "$PHP_BIN" "$SODIUM_PREPEND" tests/wave-c5-async-updater-test.php
run "WP 6.9+ Core Abilities and EcoServiceGuard contracts" "$PHP_BIN" "$SODIUM_PREPEND" tests/abilities-status-test.php
run "Golden Template v0.16.2 Multisite, Telemetry, Demo & Tushuo contracts" "$PHP_BIN" "$SODIUM_PREPEND" tests/unit-golden-template-v0162.php
run "Wave 4A Redis/Memcached cache generation O(1) invalidation & DB SQL fallback" "$PHP_BIN" "$SODIUM_PREPEND" tests/cache-generation-redis-test.php
run "Wave 7 S2 native unlock gate and KPI zero-muting" "$PHP_BIN" "$SODIUM_PREPEND" tests/wave7-s2-unlock-gate-and-kpi-test.php
run "R1 surgical P0/P1 audit remediation contracts" "$PHP_BIN" "$SODIUM_PREPEND" tests/r1-audit-remediation-test.php

if (( failures > 0 )); then
  echo "Test groups failed: ${failures}"
  exit 1
fi

echo "All implemented test groups passed."
