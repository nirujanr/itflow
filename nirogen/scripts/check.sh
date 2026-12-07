#!/usr/bin/env bash
# Fast checks before any commit or after an upstream merge.
set -euo pipefail
cd "$(git rev-parse --show-toplevel)"
fail=0

echo "PHP lint: nirogen/ and every core file NiroGEN edits"
files=$(find nirogen -name '*.php'; find admin/custom agent/custom client/custom -name 'nirogen*.php' 2>/dev/null; grep -oE '^\| `[^`]+\.php`' CUSTOMIZATIONS.md | tr -d '|` ')
for f in $files; do php -l "$f" >/dev/null || { echo "  syntax error: $f"; fail=1; }; done

echo "Core hooks still in place"
grep -q "nirogen/bootstrap.php" functions.php || { echo "  functions.php no longer loads nirogen/bootstrap.php"; fail=1; }
grep -q "nirogenRmmKinds" functions/rmm.php || { echo "  functions/rmm.php no longer merges nirogenRmmKinds()"; fail=1; }
grep -q "'ram_gb' => \$value('ram_gb'" functions/rmm.php || { echo "  functions/rmm.php no longer syncs RAM (ram_gb)"; fail=1; }
grep -q "nirogenCronJobs" includes/cron_jobs.php || { echo "  includes/cron_jobs.php no longer merges nirogenCronJobs()"; fail=1; }
grep -q "nirogenSettingsPages" functions/settings.php || { echo "  functions/settings.php no longer merges nirogenSettingsPages()"; fail=1; }
grep -q "nirogenSettingsSummaries" admin/settings.php || { echo "  admin/settings.php no longer merges nirogenSettingsSummaries()"; fail=1; }

echo "RMM kind contract (what functions/rmm.php needs from each kind)"
php -r '
define("CURRENT_DATABASE_VERSION","9.9.9");
foreach (["sanitize","format","rmm","rmm_tactical","rmm_unifi","rmm_network"] as $f) require "functions/$f.php";
require "nirogen/bootstrap.php";
$bad = 0;
foreach (nirogenRmmKinds() as $key => $k) {
  foreach (["name","short","icon","about","fields","clients","devices","dashboard","device_urls"] as $need) {
    if (!isset($k[$need])) { echo "  $key is missing $need\n"; $bad = 1; }
  }
  foreach (["clients","devices","dashboard","device_urls","alerts","alert"] as $fn) {
    if (isset($k[$fn]) && !function_exists($k[$fn])) { echo "  $key: $fn points at missing {$k[$fn]}()\n"; $bad = 1; }
  }
}
exit($bad);' || fail=1

echo "No secrets committed"
if git grep -nIE '(hk_[A-Za-z0-9]{20,}|BEGIN (RSA|OPENSSH) PRIVATE KEY|client_secret\s*=\s*["'"'"'][^"'"'"']{8,})' -- nirogen .claude 2>/dev/null; then fail=1; fi

[ $fail -eq 0 ] && echo "All checks passed." || { echo "Checks failed."; exit 1; }
