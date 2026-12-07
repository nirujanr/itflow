<?php

/*
 * NiroGEN - Microsoft 365 people (CIPP): licensed users to contacts, licences to software, Intune
 * devices to their users. Listed in Maintenance > Cron by nirogenCronJobs(); the logic is in
 * nirogen/cipp/sync.php. Run by hand with: php nirogen/cron/cipp_sync.php
 */

chdir(__DIR__ . '/../../cron');

if (php_sapi_name() !== 'cli') {
    die("This script must be run from the command line.\n");
}

$cron_lock_script = __FILE__;
require_once __DIR__ . '/../../cron/includes/cron_lock.php';
require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../includes/inc_set_timezone.php';
require_once __DIR__ . '/../../functions.php';

$cipp_sync_settings = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT config_enable_cron FROM settings WHERE company_id = 1"));
if (intval($cipp_sync_settings['config_enable_cron'] ?? 0) == 0) {
    cronJobStop("Cron: is not enabled\n");
}

$cipp_sync_failed = [];
foreach (nirogenCippSyncAll() as $cipp_sync_name => $cipp_sync_result) {
    if ($cipp_sync_result['ok']) {
        echo "$cipp_sync_name: {$cipp_sync_result['note']}\n";
    } else {
        $cipp_sync_failed[] = "$cipp_sync_name: {$cipp_sync_result['note']}";
    }
}
if ($cipp_sync_failed) {
    logApp('CIPP Sync', 'error', implode("\n", $cipp_sync_failed));
    cronJobStop(implode("\n", $cipp_sync_failed) . "\n", 1);
}
