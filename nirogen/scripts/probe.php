<?php

/*
 * First-connect check for a NiroGEN RMM kind: signs in with the credentials in the environment,
 * prints the field names of the first organization/company, device and alert it gets back, and
 * what the kind makes of them. Run it from the command line on the ITFlow server, never the web:
 *
 *   PROBE_URL=https://api.pulseway.com/v3 PROBE_KEY=<id> PROBE_SECRET=<secret> php nirogen/scripts/probe.php pulseway
 *   PROBE_URL=https://api.huntress.io/v1  PROBE_KEY=<pub> PROBE_SECRET=<priv>  php nirogen/scripts/probe.php huntress
 *   PROBE_URL=https://api.mspbackups.com/api PROBE_KEY=<login> PROBE_SECRET=<pw> php nirogen/scripts/probe.php msp360
 *   PROBE_URL=https://cipp-xxxx.azurewebsites.net PROBE_KEY=<partner-tenant-id>/<client-id> PROBE_SECRET=<secret> php nirogen/scripts/probe.php cipp
 *
 * Secrets come from the environment so they never land in shell history files or the repo.
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(404);
    exit;
}

$kind = $argv[1] ?? '';
$root = dirname(__DIR__, 2);
if (!defined('CURRENT_DATABASE_VERSION')) {
    define('CURRENT_DATABASE_VERSION', '9.9.9');   // probe runs without the database
}
foreach (['sanitize', 'format', 'rmm', 'rmm_tactical', 'rmm_unifi', 'rmm_network'] as $file) {
    require_once "$root/functions/$file.php";
}
require_once "$root/nirogen/bootstrap.php";

$fns = [
    'pulseway' => ['nirogenPulsewayClients', 'nirogenPulsewayDevices', 'nirogenPulsewayAlerts', 'nirogenPulsewayList', '/devices'],
    'huntress' => ['nirogenHuntressClients', 'nirogenHuntressDevices', 'nirogenHuntressAlerts', null, null],
    'msp360' => ['nirogenMsp360Clients', 'nirogenMsp360Devices', 'nirogenMsp360Alerts', null, null],
    'cipp' => ['nirogenCippClients', 'nirogenCippDevices', null, null, null],
];
if (!isset($fns[$kind]) || !getenv('PROBE_URL') || !getenv('PROBE_KEY') || !getenv('PROBE_SECRET')) {
    fwrite(STDERR, "Usage: PROBE_URL=... PROBE_KEY=... PROBE_SECRET=... php nirogen/scripts/probe.php pulseway|huntress|msp360|cipp\n");
    exit(1);
}

$provider = [
    'rmm_provider_id' => 0, 'rmm_provider_kind' => $kind, 'rmm_provider_name' => "$kind probe", 'rmm_provider_insecure' => 0,
    'rmm_provider_api_url' => getenv('PROBE_URL'), 'rmm_provider_api_key' => getenv('PROBE_KEY'), 'rmm_provider_api_secret' => getenv('PROBE_SECRET'),
];
[$clients_fn, $devices_fn, $alerts_fn, $list_fn, $raw_path] = $fns[$kind];

if ($list_fn) {
    $raw = $list_fn($provider, $raw_path, [], 1);
    echo "Raw fields of the first device:\n  " . implode(', ', array_keys($raw['rows'][0] ?? [])) . "\n\n";
}
$clients = $clients_fn($provider);
if (!$clients['ok']) {
    echo "Clients failed: {$clients['error']}\n";
    exit(1);
}
echo count($clients['clients']) . " clients, first: " . json_encode($clients['clients'][0] ?? null) . "\n\n";
if ($clients['clients']) {
    $devices = $devices_fn($provider, $clients['clients'][0]['id']);
    echo ($devices['ok'] ? count($devices['devices']) . ' devices, first as ITFlow sees it:' : "Devices failed: {$devices['error']}") . "\n";
    echo json_encode($devices['devices'][0] ?? null, JSON_PRETTY_PRINT) . "\n\n";
    echo "Blank fields above mean the field name in nirogen/rmm/$kind.php needs adjusting.\n\n";
}
if ($kind === 'pulseway' && $clients['clients']) {
    // Field names of each device endpoint - what nirogen/rmm/pulseway.php reads
    $first = nirogenPulsewayList($provider, '/devices', [], 1)['rows'][0]['Identifier'] ?? '';
    if ($first !== '') {
        foreach (['/devices/', '/assets/'] as $path) {
            $answer = nirogenPulsewayRequest($provider, 'GET', $path . rawurlencode($first));
            $data = $answer['json']['Data'] ?? null;
            echo "GET {$path}{id}: " . (is_array($data) ? implode(', ', array_keys($data)) : $answer['error']) . "\n";
            if ($path === '/assets/' && is_array($data)) {
                foreach (nirogenPulsewayAssetInfo($data) as $category => $fields) {
                    echo "   AssetInfo $category: " . implode(', ', array_keys($fields)) . "\n";
                }
                echo "   ExternalUrl present: " . (nirogenPulsewayCleanUrl((string) ($data['ExternalUrl'] ?? '')) !== '' ? 'yes' : 'NO') . "\n";
            }
        }
        echo "\n";
    }
}
if ($kind === 'cipp' && $clients['clients']) {
    // Field names and counts only - no one's personal details on screen
    $tenant = $clients['clients'][0]['id'];
    foreach (['ListUsers', 'ListLicenses'] as $endpoint) {
        $list = nirogenCippList($provider, $endpoint, ['tenantFilter' => $tenant]);
        echo "$endpoint for $tenant: " . ($list['ok'] ? count($list['rows']) . " rows, fields: " . implode(', ', array_keys($list['rows'][0] ?? [])) : $list['error']) . "\n";
    }
    echo "\nThe sync needs: users - id, displayName, mail, userPrincipalName, accountEnabled, userType, assignedLicenses;\n"
        . "licences - skuId, skuPartNumber, License, TotalLicenses. Adjust nirogen/cipp/sync.php if any is missing.\n";
    exit(0);
}
$alerts = $alerts_fn($provider);
echo ($alerts['ok'] ? count($alerts['alerts']) . ' open alerts, first:' : "Alerts failed: {$alerts['error']}") . "\n" . json_encode($alerts['alerts'][0] ?? null, JSON_PRETTY_PRINT) . "\n";
