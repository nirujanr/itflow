<?php

/*
 * NiroGEN customizations - loaded at the end of functions.php (one line, see CUSTOMIZATIONS.md).
 * Everything here only defines functions: nothing runs on load, so a page that never uses it pays
 * nothing, and upstream updates never collide with it.
 */

require_once __DIR__ . '/rmm/pulseway.php';
require_once __DIR__ . '/rmm/huntress.php';
require_once __DIR__ . '/rmm/msp360.php';
require_once __DIR__ . '/rmm/cipp.php';
require_once __DIR__ . '/cipp/sync.php';
require_once __DIR__ . '/warranty/warranty.php';

/** NiroGEN's settings pages - merged into settingsPages() (functions/settings.php), in Admin > Settings. */
function nirogenSettingsPages(): array
{
    return [
        'nirogen_warranty' => ['group' => 'system', 'title' => 'Warranty Lookup', 'icon' => 'fa-calendar-check', 'url' => 'custom/nirogen_warranty.php',
            'about' => 'Asks Lenovo and Dell for each asset\'s warranty by its serial number, and fills in the warranty date - one typed in by hand is left alone.'],
    ];
}

/** Each of those pages' line on the Settings overview - page key => HTML, merged into admin/settings.php's $summaries. */
function nirogenSettingsSummaries(): array
{
    $makers = array_filter(nirogenWarrantyMakers(), fn ($maker) => nirogenWarrantyReady($maker), ARRAY_FILTER_USE_KEY);
    $names = array_column($makers, 'name');
    return [
        'nirogen_warranty' => $names ? escapeHtml(implode(' and ', $names)) . ' set up' : '<span class="text-warning-emphasis">no keys yet</span>',
    ];
}

/** The RMM Providers kinds NiroGEN adds - merged into rmmProviderKinds() (functions/rmm.php). */
function nirogenRmmKinds(): array
{
    return [
        'pulseway' => nirogenPulsewayKind(),
        'huntress' => nirogenHuntressKind(),
        'msp360' => nirogenMsp360Kind(),
        'cipp' => nirogenCippKind(),
    ];
}

/** NiroGEN's cron jobs - merged into cronJobRegistry() (includes/cron_jobs.php), shown in Maintenance > Cron. */
function nirogenCronJobs(): array
{
    return [
        [
            'name' => 'nirogen_cipp_sync',
            'label' => 'Microsoft 365 people (CIPP)',
            'icon' => 'fa-users',
            'script' => '../nirogen/cron/cipp_sync.php',
            'description' => 'From each Microsoft 365 tenant linked in Admin > RMM Providers > CIPP: licensed users become contacts (archived when they leave), licences become software with their seat holders, and Intune devices get their user as the assigned contact.',
            'schedule' => 'Interval',
            'interval_minutes' => 60,
        ],
        [
            'name' => 'nirogen_warranty_lookup',
            'label' => 'Warranty lookup (Lenovo, Dell)',
            'icon' => 'fa-calendar-check',
            'script' => '../nirogen/cron/warranty_lookup.php',
            'description' => 'Asks Lenovo and Dell for the warranty of each of their assets by its serial number, with the keys in Admin > Settings > Warranty Lookup, and fills in the warranty date. A date changed by hand is left. Each asset is asked again every 30 days.',
            'schedule' => 'Daily',
            'daily_at' => '03:30',
        ],
    ];
}
