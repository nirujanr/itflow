# NiroGEN customizations to ITFlow core

Everything NiroGEN adds lives in `nirogen/`. Upstream never touches that folder, so it merges cleanly forever.
A core file is edited only when there is no hook for what we need, and every such edit is listed here, kept to a
few lines, and marked in the code with a `// NiroGEN:` or `# NiroGEN:` comment.

`nirogen/scripts/sync-upstream.sh` warns when an upstream release changes any file below, and
`nirogen/scripts/check.sh` checks the hooks are still in place after a merge.

| File | What we changed | Why | If upstream conflicts |
|---|---|---|---|
| `functions.php` | One `require_once` of `nirogen/bootstrap.php` after the function files load | Loads all NiroGEN functions | Re-add the line after the last `functions/*.php` require |
| `functions/rmm.php` | `rmmProviderKinds()` merges `nirogenRmmKinds()` | Adds Pulseway, Huntress, MSP360 and CIPP as RMM Providers kinds | Re-add the 4-line `if (function_exists('nirogenRmmKinds'))` block after the `$kinds` array |
| `functions/rmm.php` | `ram_gb` added beside `cpu` and `storage` in `rmmDeviceAssetValues()`, `rmmAssetFieldLabels()`, `rmmAssetCurrent()`, `rmmAssetWrite()` and `rmmAssetFollow()` | RMM sync fills an asset's RAM (Desktop, Laptop, Server have it) - same follow rule as CPU | Re-add `ram_gb` in those five places; worth offering upstream as a PR |
| `includes/cron_jobs.php` | `cronJobRegistry()` merges `nirogenCronJobs()` | Adds the hourly Microsoft 365 people (CIPP) job to Maintenance > Cron | Re-add the 3-line `if (function_exists('nirogenCronJobs'))` block before the `$listed` filter |
| `functions/settings.php` | `settingsPages()` merges `nirogenSettingsPages()` | Adds Warranty Lookup (`admin/custom/nirogen_warranty.php`) to Admin > Settings | Turn the `return [` back into `$pages = [` and re-add the 3-line `if (function_exists('nirogenSettingsPages'))` block before `return $pages;` |
| `admin/settings.php` | `$summaries` merges `nirogenSettingsSummaries()` | The Settings overview's line for Warranty Lookup (it reads a line for every page in `settingsPages()`) | Re-add the 3-line `if (function_exists('nirogenSettingsSummaries'))` block after the `$summaries = [...]` array |
| `.gitignore` | NiroGEN block at the end un-ignores `client/`, `admin/` and `agent/custom/nirogen*` | Upstream ignores the custom folders; ours must be versioned | Keep both blocks |

## Rules for adding to this list

1. Prefer, in order: a new file in `nirogen/`; an existing ITFlow extension point (RMM kinds, AI providers,
   `custom/` folders, `triggerCustomAction()`); and only then a core edit.
2. A core edit calls into `nirogen/` and does nothing else. Logic stays in `nirogen/`.
3. Never edit `db.sql` or `admin/database_updates/`. NiroGEN tables are created by `nirogen/` code with a
   `nirogen_` prefix and `CREATE TABLE IF NOT EXISTS` - today `nirogen_cipp_users` and
   `nirogen_cipp_licenses` (nirogen/cipp/sync.php), `nirogen_pulseway_devices` (nirogen/rmm/pulseway.php),
   and `nirogen_settings` and `nirogen_warranty` (nirogen/warranty/warranty.php).
4. Add a row here in the same commit as the edit.
