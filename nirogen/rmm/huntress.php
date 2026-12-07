<?php

/*
 * NiroGEN - Huntress as an RMM Providers kind (functions/rmm.php describes a kind).
 *
 * Huntress's REST API (https://api.huntress.io/v1) takes an API key pair made in the Huntress
 * portal under the account menu > API Credentials, sent as HTTP Basic auth (public key as user
 * name, private key as password). Lists are cursor-paged: ?limit=&page_token=, the next token
 * coming back in pagination.next_page_token.
 *
 *   organizations     -> ITFlow RMM clients   (GET /organizations)
 *   agents            -> devices / assets      (GET /agents?organization_id=)
 *   incident reports  -> alerts -> tickets     (GET /incident_reports?status=sent, GET /incident_reports/{id})
 *
 * An incident report counts as cleared once its status is closed or dismissed.
 * Huntress fills only the asset fields it knows (hostname, OS, IPs) - a blank never overwrites
 * what Pulseway brought in, so the two providers can share an asset.
 */

const NIROGEN_HUNTRESS_PAGE = 500;

function nirogenHuntressKind(): array
{
    return [
        'name' => 'Huntress',
        'short' => 'Huntress',
        'icon' => 'fas fa-shield-alt',
        'about' => 'Its agents become assets on the clients you link, with whether each is checking in. Its incident reports can open tickets, resolved when Huntress closes them.',
        'docs_url' => 'https://api.huntress.io/docs',
        'seal' => true,
        'fields' => [
            'api_url' => [
                'label' => 'API address', 'icon' => 'fa-server', 'type' => 'url', 'required' => true, 'placeholder' => 'https://api.huntress.io/v1',
                'help' => 'https://api.huntress.io/v1',
                'needed' => 'Huntress\'s API address is needed - https://api.huntress.io/v1.',
            ],
            'web_url' => [
                'label' => 'Portal address', 'icon' => 'fa-desktop', 'type' => 'url', 'required' => false, 'placeholder' => 'https://yourcompany.huntress.io',
                'help' => 'Your Huntress portal, for Open in Huntress.',
                'needed' => '',
            ],
            'api_key' => [
                'label' => 'API public key', 'icon' => 'fa-id-badge', 'type' => 'text', 'required' => true, 'placeholder' => 'hk_...',
                'help' => 'Huntress portal: account menu > API Credentials.',
                'needed' => 'The API public key is needed.',
            ],
            'api_secret' => [
                'label' => 'API private key', 'icon' => 'fa-key', 'type' => 'secret', 'required' => true, 'placeholder' => '',
                'help' => 'Shown once when the key is made. Kept encrypted with this ITFlow\'s own key.',
                'needed' => 'The API private key is needed.',
            ],
        ],
        'hints' => [
            'auth' => 'check the public and private key.',
            'not_found' => 'is the address https://api.huntress.io/v1?',
            'not_json' => 'is the address https://api.huntress.io/v1, not the portal?',
        ],
        'links' => ['open' => 'Open in Huntress'],
        'clients' => 'nirogenHuntressClients',
        'devices' => 'nirogenHuntressDevices',
        'dashboard' => 'nirogenHuntressDashboard',
        'device_urls' => 'nirogenHuntressDeviceUrls',
        'alerts' => 'nirogenHuntressAlerts',
        'alert' => 'nirogenHuntressAlert',
        'alerts_help' => 'These are Huntress incident reports sent to you and not yet closed.',
    ];
}

function nirogenHuntressRequest(array $provider, string $path, array $query = []): array
{
    $base = rmmUrlClean($provider['rmm_provider_api_url'] ?? '');
    $public = trim(rmmSecret($provider, 'api_key'));
    $private = rmmSecret($provider, 'api_secret');
    if ($base === '' || $public === '' || $private === '') {
        return ['ok' => false, 'code' => 0, 'json' => null, 'error' => 'Its API address and both keys aren\'t all set.'];
    }
    $url = $base . '/' . ltrim($path, '/') . ($query ? '?' . http_build_query($query) : '');
    return rmmHttp($provider, 'GET', $url, ['Authorization: Basic ' . base64_encode("$public:$private")], null, 60);
}

/** Every page of a list whose rows come back under $key. */
function nirogenHuntressList(array $provider, string $path, string $key, array $query = []): array
{
    $rows = [];
    $token = null;
    for ($page = 0; $page < 100; $page++) {
        $answer = nirogenHuntressRequest($provider, $path, $query + ['limit' => NIROGEN_HUNTRESS_PAGE] + ($token ? ['page_token' => $token] : []));
        if (!$answer['ok']) {
            return ['ok' => false, 'rows' => [], 'error' => $answer['error']];
        }
        $data = $answer['json'][$key] ?? null;
        if (!rmmIsList($data)) {
            return ['ok' => false, 'rows' => [], 'error' => rmmProviderName($provider) . ' answered, but not with a list - nothing was changed'];
        }
        $rows = array_merge($rows, array_filter($data, 'is_array'));
        $token = $answer['json']['pagination']['next_page_token'] ?? null;
        if (!$token) {
            break;
        }
    }
    return ['ok' => true, 'rows' => $rows, 'error' => ''];
}

function nirogenHuntressClients(array $provider): array
{
    $list = nirogenHuntressList($provider, '/organizations', 'organizations');
    if (!$list['ok']) {
        return ['ok' => false, 'clients' => [], 'error' => $list['error']];
    }
    $clients = [];
    foreach ($list['rows'] as $org) {
        if (!isset($org['id'])) {
            continue;
        }
        $clients[] = [
            'id' => (string) $org['id'],
            'name' => rmmText($org['name'] ?? '') ?: 'Organization ' . $org['id'],
            'sites' => 0,
            'devices' => intval($org['agents_count'] ?? 0),
        ];
    }
    return ['ok' => true, 'clients' => $clients, 'error' => ''];
}

function nirogenHuntressDevices(array $provider, string $client_remote_id): array
{
    $list = nirogenHuntressList($provider, '/agents', 'agents', ['organization_id' => $client_remote_id]);
    if (!$list['ok']) {
        return ['ok' => false, 'devices' => [], 'error' => $list['error']];
    }
    $devices = [];
    foreach ($list['rows'] as $a) {
        $ip = rmmText($a['ipv4_address'] ?? '');
        $last = rmmTime($a['last_callback_at'] ?? null);
        // Huntress has no online flag; an agent that called back within the hour counts as online
        $online = $last !== null && strtotime($last) > time() - 3600;
        $devices[] = [
            'remote_id' => (string) ($a['id'] ?? ''),
            'hostname' => rmmText($a['hostname'] ?? ''),
            'site' => '',
            'role' => '',
            'platform' => strtolower(rmmText($a['platform'] ?? '')),
            'os' => rmmText($a['os'] ?? ''),
            'status' => $online ? 'online' : 'offline',
            'last_seen_at' => $last,
            'boot_at' => null,
            'logged_user' => '',
            'public_ip' => rmmText($a['external_ip'] ?? ''),
            'local_ips' => $ip,
            'needs_reboot' => false,
            'patches_pending' => false,
            'checks_total' => 0,
            'checks_failing' => 0,
            'maintenance' => false,
            'agent_version' => rmmText($a['version'] ?? ''),
            'asset' => ['make' => '', 'model' => '', 'serial' => rmmText($a['serial_number'] ?? ''), 'os' => rmmText($a['os'] ?? ''), 'ip' => $ip, 'cpu' => '', 'storage' => ''],
        ];
    }
    return ['ok' => true, 'devices' => $devices, 'error' => ''];
}

function nirogenHuntressAlerts(array $provider): array
{
    $list = nirogenHuntressList($provider, '/incident_reports', 'incident_reports', ['status' => 'sent']);
    if (!$list['ok']) {
        return ['ok' => false, 'alerts' => [], 'error' => $list['error']];
    }
    return ['ok' => true, 'alerts' => array_map('nirogenHuntressAlertShape', $list['rows']), 'error' => ''];
}

function nirogenHuntressAlert(array $provider, string $remote_id): array
{
    $answer = nirogenHuntressRequest($provider, '/incident_reports/' . rawurlencode($remote_id));
    if (!$answer['ok']) {
        return $answer['code'] === 404 ? ['ok' => true, 'alert' => null, 'error' => ''] : ['ok' => false, 'alert' => null, 'error' => $answer['error']];
    }
    $report = $answer['json']['incident_report'] ?? $answer['json'];
    return ['ok' => true, 'alert' => is_array($report) ? nirogenHuntressAlertShape($report) : null, 'error' => ''];
}

function nirogenHuntressAlertShape(array $r): array
{
    $severity = strtolower((string) ($r['severity'] ?? ''));
    $status = strtolower((string) ($r['status'] ?? ''));
    $subject = rmmText($r['subject'] ?? ($r['summary'] ?? 'Huntress incident report'), 2000);
    return [
        'remote_id' => (string) ($r['id'] ?? ''),
        'device_remote_id' => (string) ($r['agent_id'] ?? ''),
        'type' => 'incident',
        'about' => 'incident:' . ($r['id'] ?? md5($subject)),
        'severity' => in_array($severity, ['critical', 'high'], true) ? 'error' : ($severity === 'low' ? 'info' : 'warning'),
        'message' => 'Huntress: ' . $subject,
        'raised_at' => rmmTime($r['sent_at'] ?? ($r['created_at'] ?? null)),
        'snoozed' => false,
        'cleared_at' => in_array($status, ['closed', 'dismissed', 'auto_remediating_closed'], true) ? (rmmTime($r['closed_at'] ?? ($r['updated_at'] ?? null)) ?? date('Y-m-d H:i:s')) : null,
    ];
}

function nirogenHuntressDashboard(array $provider): string
{
    return rmmUrlClean($provider['rmm_provider_web_url'] ?? '');
}

function nirogenHuntressDeviceUrls(array $provider, string $remote_id): array
{
    $web = nirogenHuntressDashboard($provider);
    return $web === '' ? [] : ['open' => "$web/agents/" . rawurlencode($remote_id)];
}
