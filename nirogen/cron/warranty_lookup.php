<?php

/*
 * NiroGEN - warranty lookup: each Lenovo and Dell asset's warranty, by its serial, from its maker.
 * Listed in Maintenance > Cron by nirogenCronJobs(); the logic is in nirogen/warranty/warranty.php.
 * Run by hand with: php nirogen/cron/warranty_lookup.php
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

$warranty_settings = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT config_enable_cron FROM settings WHERE company_id = 1"));
if (intval($warranty_settings['config_enable_cron'] ?? 0) == 0) {
    cronJobStop("Cron: is not enabled\n");
}

$warranty_result = nirogenWarrantyRun(600);
echo $warranty_result['note'] . "\n";
if (!$warranty_result['ok']) {
    logApp('Warranty Lookup', 'error', $warranty_result['note']);
    cronJobStop($warranty_result['note'] . "\n", 1);
}
