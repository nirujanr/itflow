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
 * VERIFY ON FIRST CONNECT: field names below follow Pulseway's published v3 reference, but run
 * `php nirogen/scripts/pulseway_probe.php` against your tenant once and adjust
 * nirogenPulsewayDevice() if any field comes back under another name.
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

/** An organization's devices - ['ok', 'devices', 'error'], each as rmmDeviceSave() takes it. */
function nirogenPulsewayDevices(array $provider, string $client_remote_id): array
{
    $all = nirogenPulsewayAllDevices($provider);
    if (!$all['ok']) {
        return ['ok' => false, 'devices' => [], 'error' => $all['error']];
    }
    $devices = [];
    foreach ($all['rows'] as $device) {
        if ((string) ($device['OrganizationId'] ?? '') === $client_remote_id) {
            $devices[] = nirogenPulsewayDevice($device);
        }
    }
    return ['ok' => true, 'devices' => $devices, 'error' => ''];
}

/** One Pulseway device as a device. */
function nirogenPulsewayDevice(array $d): array
{
    $ips = $d['LocalIpAddresses'] ?? ($d['IpAddresses'] ?? '');
    $ips = is_array($ips) ? implode(', ', array_filter(array_map('strval', $ips))) : (string) $ips;
    $online = $d['IsOnline'] ?? null;
    $os = rmmText($d['OperatingSystem'] ?? ($d['Platform'] ?? ''));
    return [
        'remote_id' => (string) ($d['Identifier'] ?? ''),
        'hostname' => rmmText($d['Name'] ?? ($d['ComputerName'] ?? '')),
        'site' => rmmText($d['SiteName'] ?? ($d['GroupName'] ?? '')),
        'role' => rmmText($d['Type'] ?? ''),
        'platform' => strtolower(rmmText($d['Platform'] ?? '')),
        'os' => $os,
        'status' => $online === null ? '' : ($online ? 'online' : 'offline'),
        'last_seen_at' => rmmTime($d['LastSeenOnline'] ?? ($d['LastSeen'] ?? null)),
        'boot_at' => null,
        'logged_user' => rmmText($d['CurrentUser'] ?? ($d['LoggedInUser'] ?? '')),
        'public_ip' => rmmText($d['ExternalIpAddress'] ?? ''),
        'local_ips' => rmmIsPlaceholder($ips) ? '' : rmmText($ips, 500),
        'needs_reboot' => !empty($d['RebootRequired']),
        'patches_pending' => !empty($d['PendingUpdates']) || intval($d['PendingUpdatesCount'] ?? 0) > 0,
        'checks_total' => 0,
        'checks_failing' => intval($d['CriticalNotifications'] ?? 0) + intval($d['ElevatedNotifications'] ?? 0),
        'maintenance' => !empty($d['InMaintenance']),
        'agent_version' => rmmText($d['ComputerAgentVersion'] ?? ($d['ClientVersion'] ?? '')),
        'asset' => [
            'make' => rmmText($d['Manufacturer'] ?? ''),
            'model' => rmmText($d['Model'] ?? ''),
            'serial' => rmmText($d['SerialNumber'] ?? ''),
            'os' => $os,
            'ip' => rmmIsPlaceholder($ips) ? '' : rmmText($ips, 500),
            'cpu' => rmmText($d['Processor'] ?? ''),
            'storage' => '',
        ],
    ];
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
    return ['open' => nirogenPulsewayDashboard($provider) . '/#/systems/' . rawurlencode($remote_id)];
}
