<?php

/*
 * NiroGEN - Pulseway RMM as an RMM Providers kind (functions/rmm.php describes a kind).
 *
 * Pulseway's REST API v3 takes an API token: a Token ID and a Token Secret, made in Pulseway
 * under Server Admin > Settings > Account > REST API (or your instance's equivalent), sent as
 * HTTP Basic auth (ID as user name, secret as password). The base address is
 * https://api.pulseway.com/v3 for the shared cloud, or https://<instance>.pulseway.com/api/v3
 * for a dedicated instance.
 *
 * Lists are OData-paged with $top / $skip and come back as {"Data": [...], "Meta": {...}}.
 * Pulseway's "organizations" are ITFlow's RMM clients; each device carries its
 * OrganizationId / OrganizationName, SiteName and GroupName.
 *
 * Alerts: Pulseway "notifications" (GET /notifications, GET /notifications/{id}). A notification
 * that Pulseway no longer has (deleted / acknowledged there) counts as cleared.
 *
 * Devices: the /devices list groups them by organization; each device's own record (GET /devices/{id})
 * says whether it is online, and GET /assets/{id} its hardware (make, model, BIOS serial, CPU, RAM,
 * disks, OS, last boot) and ExternalUrl - Pulseway's link straight to the device, which "Open in
 * Pulseway" uses. Hardware is read again every NIROGEN_PULSEWAY_HW_HOURS, kept in nirogen_pulseway_devices
 * (only the fields ITFlow shows, never the whole answer).
 *
 * VERIFY ON FIRST CONNECT with `php nirogen/scripts/probe.php pulseway`: it prints the field names
 * each endpoint returns and what ITFlow makes of them.
 */

const NIROGEN_PULSEWAY_PAGE = 100;

/** What Pulseway is, as rmmProviderKinds() describes a kind. */
function nirogenPulsewayKind(): array
{
    return [
        'name' => 'Pulseway RMM',
        'short' => 'Pulseway',
        'icon' => 'fas fa-heartbeat',
        'about' => 'Its devices become assets on the clients you link, with whether each is online, who is signed in and what needs attention. Its notifications can open tickets.',
        'docs_url' => 'https://api.pulseway.com/',
        'seal' => true,
        'fields' => [
            'api_url' => [
                'label' => 'API address', 'icon' => 'fa-server', 'type' => 'url', 'required' => true, 'placeholder' => 'https://api.pulseway.com/v3',
                'help' => 'https://api.pulseway.com/v3 for the shared cloud, or https://<instance>.pulseway.com/api/v3 for your own instance.',
                'needed' => 'Pulseway\'s API address is needed - usually https://api.pulseway.com/v3.',
            ],
            'web_url' => [
                'label' => 'Dashboard address', 'icon' => 'fa-desktop', 'type' => 'url', 'required' => false, 'placeholder' => 'https://my.pulseway.com',
                'help' => 'Where Open in Pulseway goes. Left empty, it is https://my.pulseway.com.',
                'needed' => '',
            ],
            'api_key' => [
                'label' => 'Token ID', 'icon' => 'fa-id-badge', 'type' => 'text', 'required' => true, 'placeholder' => '',
                'help' => 'The Token ID of a Pulseway API token made just for ITFlow.',
                'needed' => 'The Token ID is needed.',
            ],
            'api_secret' => [
                'label' => 'Token Secret', 'icon' => 'fa-key', 'type' => 'secret', 'required' => true, 'placeholder' => '',
                'help' => 'Kept encrypted with this ITFlow\'s own key.',
                'needed' => 'The Token Secret is needed.',
            ],
        ],
        'hints' => [
            'auth' => 'check the Token ID and Secret, and that the token is enabled.',
            'not_found' => 'is that the v3 API address - ending in /v3, or /api/v3 on your own instance?',
            'not_json' => 'is that the API address rather than the dashboard\'s?',
        ],
        'links' => ['open' => 'Open in Pulseway'],
        'clients' => 'nirogenPulsewayClients',
        'devices' => 'nirogenPulsewayDevices',
        'dashboard' => 'nirogenPulsewayDashboard',
        'device_urls' => 'nirogenPulsewayDeviceUrls',
        'alerts' => 'nirogenPulsewayAlerts',
        'alert' => 'nirogenPulsewayAlert',
        'alerts_help' => 'These are Pulseway notifications. Only Critical and Elevated ones open tickets; one deleted in Pulseway counts as cleared.',
    ];
}

/** Ask Pulseway's API. */
function nirogenPulsewayRequest(array $provider, string $method, string $path, array $query = [], ?array $body = null, int $timeout = 30): array
{
    $base = rmmUrlClean($provider['rmm_provider_api_url'] ?? '');
    $id = trim(rmmSecret($provider, 'api_key'));
    $secret = rmmSecret($provider, 'api_secret');
    if ($base === '' || $id === '' || $secret === '') {
        return ['ok' => false, 'code' => 0, 'json' => null, 'error' => 'Its API address, Token ID and Token Secret aren\'t all set' . ($secret === '' && (string) ($provider['rmm_provider_api_secret'] ?? '') !== '' ? ' - the secret can\'t be read, so type it again' : '') . '.'];
    }
    $url = $base . '/' . ltrim($path, '/') . ($query ? '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) : '');
    return rmmHttp($provider, $method, $url, ['Authorization: Basic ' . base64_encode("$id:$secret")], $body, $timeout);
}

/** Every page of a v3 list - ['ok', 'rows', 'error']. */
function nirogenPulsewayList(array $provider, string $path, array $query = [], int $max_pages = 200): array
{
    $rows = [];
    for ($page = 0; $page < $max_pages; $page++) {
        $answer = nirogenPulsewayRequest($provider, 'GET', $path, $query + ['$top' => NIROGEN_PULSEWAY_PAGE, '$skip' => $page * NIROGEN_PULSEWAY_PAGE], null, 60);
        if (!$answer['ok']) {
            return ['ok' => false, 'rows' => [], 'error' => $answer['error']];
        }
        $data = $answer['json']['Data'] ?? null;
        if (!rmmIsList($data)) {
            return ['ok' => false, 'rows' => [], 'error' => rmmProviderName($provider) . ' answered, but not with a list - nothing was changed'];
        }
        foreach ($data as $row) {
            if (is_array($row)) {
                $rows[] = $row;
            }
        }
        if (count($data) < NIROGEN_PULSEWAY_PAGE) {
            break;
        }
    }
    return ['ok' => true, 'rows' => $rows, 'error' => ''];
}

/** All of Pulseway's devices, read once per run and shared by clients() and devices(). */
function nirogenPulsewayAllDevices(array $provider): array
{
    static $cache = [];
    $key = (string) ($provider['rmm_provider_id'] ?? '') . '|' . ($provider['rmm_provider_api_url'] ?? '');
    if (!isset($cache[$key])) {
        $cache[$key] = nirogenPulsewayList($provider, '/devices');
    }
    return $cache[$key];
}

/** Pulseway's organizations, as RMM clients - ['ok', 'clients' => [id, name, sites, devices], 'error']. */
function nirogenPulsewayClients(array $provider): array
{
    $all = nirogenPulsewayAllDevices($provider);
    if (!$all['ok']) {
        return ['ok' => false, 'clients' => [], 'error' => $all['error']];
    }
    $clients = [];
    foreach ($all['rows'] as $device) {
        $id = (string) ($device['OrganizationId'] ?? '');
        if ($id === '') {
            continue;
        }
        if (!isset($clients[$id])) {
            $name = rmmText($device['OrganizationName'] ?? '');
            $clients[$id] = ['id' => $id, 'name' => $name !== '' ? $name : "Organization $id", 'sites' => [], 'devices' => 0];
        }
        $clients[$id]['devices']++;
        $clients[$id]['sites'][(string) ($device['SiteName'] ?? '')] = true;
    }
    foreach ($clients as &$client) {
        $client['sites'] = count($client['sites']);
    }
    unset($client);
    return ['ok' => true, 'clients' => array_values($clients), 'error' => ''];
}

/** Hardware is read again after this long - it rarely changes, and each read is one API call per device. */
const NIROGEN_PULSEWAY_HW_HOURS = 6;

/** Bumped when nirogenPulsewayHardwareShape() changes, so hardware cached the old way is read again at once. */
const NIROGEN_PULSEWAY_HW_SHAPE = 3;

/** NiroGEN's table for what Pulseway's per-device endpoints said - hardware and the device's own web link. */
function nirogenPulsewayTable(): void
{
    global $mysqli;
    static $done = false;
    if ($done || !$mysqli) {
        return;
    }
    mysqli_query($mysqli, "CREATE TABLE IF NOT EXISTS nirogen_pulseway_devices (
        npd_id int(11) NOT NULL AUTO_INCREMENT,
        npd_provider_id int(11) NOT NULL,
        npd_remote_id varchar(100) NOT NULL,
        npd_external_url varchar(500) NOT NULL DEFAULT '',
        npd_hardware text DEFAULT NULL,
        npd_fetched_at datetime DEFAULT NULL,
        PRIMARY KEY (npd_id),
        UNIQUE KEY npd_device (npd_provider_id, npd_remote_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    $done = true;
}

/** An organization's devices - ['ok', 'devices', 'error'], each as rmmDeviceSave() takes it. */
function nirogenPulsewayDevices(array $provider, string $client_remote_id): array
{
    $all = nirogenPulsewayAllDevices($provider);
    if (!$all['ok']) {
        return ['ok' => false, 'devices' => [], 'error' => $all['error']];
    }
    $devices = [];
    foreach ($all['rows'] as $listed) {
        if ((string) ($listed['OrganizationId'] ?? '') !== $client_remote_id || empty($listed['Identifier'])) {
            continue;
        }
        $id = (string) $listed['Identifier'];
        // The list leaves out whether it is online - the device's own record has it
        $detail = $listed;
        if (!array_key_exists('IsOnline', $listed)) {
            $answer = nirogenPulsewayRequest($provider, 'GET', '/devices/' . rawurlencode($id));
            if ($answer['ok'] && is_array($answer['json']['Data'] ?? null)) {
                $detail = $answer['json']['Data'] + $listed;
            }
        }
        $devices[] = nirogenPulsewayDevice($detail, nirogenPulsewayHardware($provider, $id));
    }
    return ['ok' => true, 'devices' => $devices, 'error' => ''];
}

/** A device's hardware from GET /assets/{id} - cached NIROGEN_PULSEWAY_HW_HOURS; [] when Pulseway can't say. */
function nirogenPulsewayHardware(array $provider, string $remote_id): array
{
    global $mysqli;
    nirogenPulsewayTable();
    $provider_id = intval($provider['rmm_provider_id'] ?? 0);
    $id_sql = escapeSql($remote_id);
    $cached = $mysqli ? mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT npd_hardware, npd_fetched_at FROM nirogen_pulseway_devices
        WHERE npd_provider_id = $provider_id AND npd_remote_id = '$id_sql'")) : null;
    $kept = $cached ? (json_decode((string) $cached['npd_hardware'], true) ?: []) : [];
    if ($cached && $cached['npd_fetched_at'] && strtotime($cached['npd_fetched_at']) > time() - NIROGEN_PULSEWAY_HW_HOURS * 3600
        && ($kept['v'] ?? 0) === NIROGEN_PULSEWAY_HW_SHAPE) {
        return $kept;
    }
    $answer = nirogenPulsewayRequest($provider, 'GET', '/assets/' . rawurlencode($remote_id), [], null, 60);
    $data = $answer['ok'] ? ($answer['json']['Data'] ?? null) : null;
    if (!is_array($data)) {
        return $cached ? (json_decode((string) $cached['npd_hardware'], true) ?: []) : [];
    }
    $hw = nirogenPulsewayHardwareShape($data);
    // Only what ITFlow shows is kept - never Pulseway's whole answer
    $url = nirogenPulsewayCleanUrl((string) ($data['ExternalUrl'] ?? ''));
    if ($mysqli) {
        mysqli_query($mysqli, "INSERT INTO nirogen_pulseway_devices SET npd_provider_id = $provider_id, npd_remote_id = '$id_sql',
            npd_external_url = '" . escapeSql($url) . "', npd_hardware = '" . escapeSql(json_encode($hw)) . "', npd_fetched_at = NOW()
            ON DUPLICATE KEY UPDATE npd_external_url = VALUES(npd_external_url), npd_hardware = VALUES(npd_hardware), npd_fetched_at = NOW()");
    }
    return $hw;
}

/** Pulseway's AssetInfo categories as name => [field => value], whichever of its two shapes it comes in. */
function nirogenPulsewayAssetInfo(array $data): array
{
    $info = [];
    foreach (($data['AssetInfo'] ?? []) as $category) {
        if (!is_array($category)) {
            continue;
        }
        $name = strtolower(trim((string) ($category['CategoryName'] ?? '')));
        $fields = [];
        $raw = $category['CategoryData'] ?? [];
        if (is_array($raw) && rmmIsList($raw)) {
            foreach ($raw as $pair) {
                if (is_array($pair)) {
                    $key = (string) ($pair['Name'] ?? ($pair['Key'] ?? ''));
                    if ($key !== '') {
                        $fields[strtolower($key)] = $pair['Value'] ?? '';
                    }
                }
            }
        } elseif (is_array($raw)) {
            foreach ($raw as $key => $value) {
                $fields[strtolower((string) $key)] = $value;
            }
        }
        $info[$name] = $fields;
    }
    return $info;
}

/** What ITFlow keeps of a device's /assets answer. */
function nirogenPulsewayHardwareShape(array $data): array
{
    $info = nirogenPulsewayAssetInfo($data);
    $system = $info['system'] ?? [];
    $bios = $info['bios'] ?? [];
    $os = $info['operating system'] ?? [];
    $text = fn ($v, $max = 255) => rmmText(is_scalar($v) ? (string) $v : '', $max);

    // "Intel(R) Core(TM) i7-8700 CPU @ 3.20GHz" -> "Intel Core i7-8700 CPU @ 3.20GHz (6 cores)"
    $cpu = trim(preg_replace('/\s+/', ' ', str_replace(['(R)', '(TM)', '(r)', '(tm)'], '', $text($system['cpu'] ?? ''))));
    $cores = intval($system['number of cores'] ?? 0);
    if ($cpu !== '' && $cores > 0) {
        $cpu .= " ($cores cores)";
    }

    // MemoryTotal is in bytes: 8589398016 -> 8
    $bytes = (float) ($data['MemoryTotal'] ?? 0);
    $ram = '';
    if ($bytes > 0) {
        $gb = $bytes / 1073741824;
        $ram = (string) ($gb >= 2 ? round($gb) : round($gb, 1));
    }

    // Each disk: "C: 476 GB, 38% free" - the system disk first
    $disks = is_array($data['Disks'] ?? null) ? $data['Disks'] : [];
    usort($disks, fn ($a, $b) => (empty($b['System']) ? 0 : 1) <=> (empty($a['System']) ? 0 : 1));
    $storage = [];
    foreach ($disks as $disk) {
        if (!is_array($disk)) {
            continue;
        }
        // TotalValue is in KB: 999133180 -> "953 GB", as Pulseway's own Storage view shows it
        $size = $disk['TotalValue'] ?? '';
        if (is_numeric($size)) {
            $gb = (float) $size / 1048576;
            $size = $gb >= 1024 ? round($gb / 1024, 1) . ' TB' : ($gb >= 10 ? round($gb) : round($gb, 1)) . ' GB';
        }
        $line = trim(rtrim($text($disk['Name'] ?? ''), '\\') . ' ' . $text($size));
        if (isset($disk['FreePercentage']) && is_numeric($disk['FreePercentage'])) {
            $line .= ', ' . round((float) $disk['FreePercentage']) . '% free';
        }
        if ($line !== '') {
            $storage[] = $line;
        }
    }

    $mac = '';
    foreach (($data['IpAddresses'] ?? []) as $nic) {
        if (is_array($nic) && !empty($nic['MAC'])) {
            $mac = $text($nic['MAC'], 50);
            break;
        }
    }
    $updates = is_array($data['Updates'] ?? null) ? $data['Updates'] : [];

    return [
        'v' => NIROGEN_PULSEWAY_HW_SHAPE,
        'make' => $text($system['manufacturer'] ?? ''),
        'model' => $text($system['model'] ?? ''),
        'serial' => $text($bios['serial number'] ?? ''),
        'cpu' => $cpu,
        'ram_gb' => $ram,
        'storage' => mb_substr(implode('; ', $storage), 0, 255),
        'os' => trim($text($os['name'] ?? '') . ' ' . $text($os['version'] ?? '')),
        'boot_at' => rmmTime($os['last boot up time'] ?? null),
        'last_seen_at' => rmmTime($data['LastSeenOnline'] ?? null),
        'mac' => $mac,
        'patches_pending' => intval($updates['Critical'] ?? 0) + intval($updates['Important'] ?? 0) > 0 || !empty($data['AvailableUpdates']),
        'public_ip' => $text($data['PublicIpAddress'] ?? '', 100),
        // "TTR\jsmith" or "AzureAD\JohnSmith" - who signed in last; rmmUserContact() matches it to a contact
        'logged_user' => $text($os['last logged on user'] ?? '', 200),
    ];
}

/** A Pulseway device (its list entry, with its own record where read) and its hardware, as a device. */
function nirogenPulsewayDevice(array $d, array $hw = []): array
{
    // LocalIpAddresses: objects with IpV4 on the device record, plain strings in some lists
    $ips = [];
    foreach ((array) ($d['LocalIpAddresses'] ?? []) as $ip) {
        $ip = is_array($ip) ? ($ip['IpV4'] ?? '') : $ip;
        if (is_string($ip) && $ip !== '') {
            $ips[] = $ip;
        }
    }
    $ips = rmmText(implode(', ', $ips), 500);
    // v3's device record has no IsOnline: its Uptime says "Online 53m" or "Offline 2d 4h"
    $online = isset($d['IsOnline']) ? (bool) $d['IsOnline'] : null;
    $uptime = strtolower(trim(is_scalar($d['Uptime'] ?? null) ? (string) $d['Uptime'] : ''));
    if ($online === null && $uptime !== '') {
        $online = str_starts_with($uptime, 'online') ? true : (str_starts_with($uptime, 'offline') ? false : null);
    }
    $last_seen = $hw['last_seen_at'] ?? null;
    if ($online) {
        $last_seen = date('Y-m-d H:i:s');   // the cached hardware's LastSeenOnline can be hours old
    }
    $os = ($hw['os'] ?? '') !== '' ? $hw['os'] : rmmText($d['Description'] ?? ($d['OperatingSystem'] ?? ''));
    return [
        'remote_id' => (string) ($d['Identifier'] ?? ''),
        'hostname' => rmmText($d['Name'] ?? ($d['ComputerName'] ?? '')),
        'site' => rmmText($d['SiteName'] ?? ($d['GroupName'] ?? '')),
        'role' => '',
        'platform' => strtolower(rmmText($d['Type'] ?? ($d['ComputerType'] ?? ($d['Platform'] ?? '')), 20)),
        'os' => $os,
        'status' => $online === null ? '' : ($online ? 'online' : 'offline'),
        'last_seen_at' => $last_seen,
        'boot_at' => $hw['boot_at'] ?? null,
        'logged_user' => $hw['logged_user'] ?? '',
        'public_ip' => rmmText($d['ExternalIpAddress'] ?? '') ?: ($hw['public_ip'] ?? ''),
        'local_ips' => rmmIsPlaceholder($ips) ? '' : $ips,
        'needs_reboot' => false,
        'patches_pending' => !empty($hw['patches_pending']),
        'checks_total' => 0,
        'checks_failing' => intval($d['CriticalNotifications'] ?? 0) + intval($d['ElevatedNotifications'] ?? 0),
        'maintenance' => !empty($d['InMaintenance']),
        'agent_version' => rmmText($d['ClientVersion'] ?? ($d['ComputerAgentVersion'] ?? ''), 50),
        'asset' => [
            'make' => $hw['make'] ?? '',
            'model' => $hw['model'] ?? '',
            'serial' => $hw['serial'] ?? '',
            'os' => $os,
            'ip' => rmmIsPlaceholder($ips) ? '' : $ips,
            'mac' => $hw['mac'] ?? '',
            'cpu' => $hw['cpu'] ?? '',
            'ram_gb' => $hw['ram_gb'] ?? '',
            'storage' => $hw['storage'] ?? '',
        ],
    ];
}

/** Pulseway's link to a device, if it is an https address - '' when it isn't. */
function nirogenPulsewayCleanUrl(string $url): string
{
    $url = trim($url);
    return preg_match('#^https://[^\s"<>]+$#i', $url) && mb_strlen($url) <= 500 ? $url : '';
}

/** Pulseway's open Critical / Elevated notifications, as alerts. */
function nirogenPulsewayAlerts(array $provider): array
{
    $list = nirogenPulsewayList($provider, '/notifications', [], 20);
    if (!$list['ok']) {
        return ['ok' => false, 'alerts' => [], 'error' => $list['error']];
    }
    $alerts = [];
    foreach ($list['rows'] as $n) {
        $priority = strtolower((string) ($n['Priority'] ?? ''));
        if (isset($n['Id']) && in_array($priority, ['critical', 'elevated'], true)) {
            $alerts[] = nirogenPulsewayAlertShape($n);
        }
    }
    return ['ok' => true, 'alerts' => $alerts, 'error' => ''];
}

/** One notification by id - null when Pulseway no longer has it (cleared). */
function nirogenPulsewayAlert(array $provider, string $remote_id): array
{
    $answer = nirogenPulsewayRequest($provider, 'GET', '/notifications/' . rawurlencode($remote_id));
    if (!$answer['ok']) {
        return $answer['code'] === 404 ? ['ok' => true, 'alert' => null, 'error' => ''] : ['ok' => false, 'alert' => null, 'error' => $answer['error']];
    }
    $n = $answer['json']['Data'] ?? null;
    return ['ok' => true, 'alert' => is_array($n) ? nirogenPulsewayAlertShape($n) : null, 'error' => ''];
}

/** A Pulseway notification as an alert (functions/rmm.php, Alerts). */
function nirogenPulsewayAlertShape(array $n): array
{
    $message = rmmText($n['Message'] ?? '', 2000);
    $priority = strtolower((string) ($n['Priority'] ?? ''));
    return [
        'remote_id' => (string) ($n['Id'] ?? ''),
        'device_remote_id' => (string) ($n['DeviceIdentifier'] ?? ''),
        'type' => 'notification',
        'about' => 'notification:' . md5($message),
        'severity' => $priority === 'critical' ? 'error' : ($priority === 'elevated' ? 'warning' : 'info'),
        'message' => $message,
        'raised_at' => rmmTime($n['DateTime'] ?? null),
        'snoozed' => false,
        'cleared_at' => null,
    ];
}

function nirogenPulsewayDashboard(array $provider): string
{
    $web = rmmUrlClean($provider['rmm_provider_web_url'] ?? '');
    return $web !== '' ? $web : 'https://my.pulseway.com';
}

function nirogenPulsewayDeviceUrls(array $provider, string $remote_id): array
{
    global $mysqli;
    // Pulseway's own link to the device (ExternalUrl, kept by nirogenPulsewayHardware()) - straight to it
    nirogenPulsewayTable();
    $row = $mysqli ? mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT npd_external_url FROM nirogen_pulseway_devices
        WHERE npd_provider_id = " . intval($provider['rmm_provider_id'] ?? 0) . " AND npd_remote_id = '" . escapeSql($remote_id) . "'")) : null;
    $url = nirogenPulsewayCleanUrl((string) ($row['npd_external_url'] ?? ''));
    return ['open' => $url !== '' ? $url : nirogenPulsewayDashboard($provider)];
}
