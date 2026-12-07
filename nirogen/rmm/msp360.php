<?php

/*
 * NiroGEN - MSP360 Managed Backup as an RMM Providers kind (functions/rmm.php describes a kind).
 *
 * MSP360's MBS API (https://api.mspbackups.com/api) signs in with an API login made in the
 * MSP360 console under Settings > General > API: POST /Provider/Login {UserName, Password}
 * returns an access_token, sent as a Bearer token for the run.
 *
 *   companies              -> ITFlow RMM clients
 *   computers              -> devices / assets
 *   backup plans (monitoring) whose last run failed / warned, or that are overdue
 *                          -> alerts -> tickets, resolved when the next run succeeds
 *
 * Field names follow what MSP360 returns for NiroGEN's own account (checked 2026-12-07):
 * computers carry hid, name, online, company{id,name}, os, ipAddress, lastActivity, apps[];
 * monitoring rows carry hid, computerName, companyName, planId, planName, isOverdue,
 * lastRun{statusName, startedAt, finishedAt, issues[]}.
 * VERIFY the endpoint paths with `php nirogen/scripts/msp360_probe.php` on first connect:
 * MSP360 has moved paths between API versions.
 */

function nirogenMsp360Kind(): array
{
    return [
        'name' => 'MSP360 Managed Backup',
        'short' => 'MSP360',
        'icon' => 'fas fa-cloud-upload-alt',
        'about' => 'Its computers become assets on the clients you link. A backup plan that fails, warns or goes overdue opens a ticket, resolved when the plan next succeeds.',
        'docs_url' => 'https://api.mspbackups.com/',
        'seal' => true,
        'fields' => [
            'api_url' => [
                'label' => 'API address', 'icon' => 'fa-server', 'type' => 'url', 'required' => true, 'placeholder' => 'https://api.mspbackups.com/api',
                'help' => 'https://api.mspbackups.com/api',
                'needed' => 'MSP360\'s API address is needed - https://api.mspbackups.com/api.',
            ],
            'web_url' => [
                'label' => 'Console address', 'icon' => 'fa-desktop', 'type' => 'url', 'required' => false, 'placeholder' => 'https://mspbackups.com',
                'help' => 'Where Open in MSP360 goes.',
                'needed' => '',
            ],
            'api_key' => [
                'label' => 'API login', 'icon' => 'fa-user', 'type' => 'text', 'required' => true, 'placeholder' => '',
                'help' => 'MSP360 console: Settings > General > API - a login just for ITFlow.',
                'needed' => 'The API login is needed.',
            ],
            'api_secret' => [
                'label' => 'API password', 'icon' => 'fa-key', 'type' => 'secret', 'required' => true, 'placeholder' => '', 'spaces' => true,
                'help' => 'Kept encrypted with this ITFlow\'s own key.',
                'needed' => 'The API password is needed.',
            ],
        ],
        'hints' => [
            'auth' => 'check the API login and password under Settings > General > API.',
            'not_found' => 'is the address https://api.mspbackups.com/api?',
            'not_json' => 'is that the API address rather than the console\'s?',
        ],
        'links' => ['open' => 'Open in MSP360'],
        'clients' => 'nirogenMsp360Clients',
        'devices' => 'nirogenMsp360Devices',
        'dashboard' => 'nirogenMsp360Dashboard',
        'device_urls' => 'nirogenMsp360DeviceUrls',
        'alerts' => 'nirogenMsp360Alerts',
        'alert' => 'nirogenMsp360Alert',
        'alerts_help' => 'One alert per backup plan whose last run failed, warned or that is overdue.',
    ];
}

/** Sign in once per run and ask the API. */
function nirogenMsp360Request(array $provider, string $method, string $path, array $query = [], ?array $body = null): array
{
    static $tokens = [];
    $base = rmmUrlClean($provider['rmm_provider_api_url'] ?? '');
    $key = (string) ($provider['rmm_provider_id'] ?? '') . "|$base";
    if (!isset($tokens[$key])) {
        $login = trim(rmmSecret($provider, 'api_key'));
        $password = rmmSecret($provider, 'api_secret');
        if ($base === '' || $login === '' || $password === '') {
            return ['ok' => false, 'code' => 0, 'json' => null, 'error' => 'Its API address, login and password aren\'t all set.'];
        }
        $answer = rmmHttp($provider, 'POST', "$base/Provider/Login", [], ['UserName' => $login, 'Password' => $password]);
        $token = $answer['json']['access_token'] ?? '';
        if (!$answer['ok'] || $token === '') {
            return ['ok' => false, 'code' => $answer['code'], 'json' => null, 'error' => $answer['error'] ?: 'MSP360 didn\'t give a sign-in token.'];
        }
        $tokens[$key] = $token;
    }
    $url = $base . '/' . ltrim($path, '/') . ($query ? '?' . http_build_query($query) : '');
    return rmmHttp($provider, $method, $url, ['Authorization: Bearer ' . $tokens[$key]], $body, 60);
}

/** A list endpoint's rows, whether it answers with a bare list or {total, items}. */
function nirogenMsp360Rows($json, string $key): ?array
{
    if (rmmIsList($json)) {
        return $json;
    }
    return is_array($json) && rmmIsList($json[$key] ?? null) ? $json[$key] : null;
}

function nirogenMsp360Clients(array $provider): array
{
    $answer = nirogenMsp360Request($provider, 'GET', '/Companies');
    $rows = $answer['ok'] ? nirogenMsp360Rows($answer['json'], 'companies') : null;
    if ($rows === null) {
        return ['ok' => false, 'clients' => [], 'error' => $answer['error'] ?: 'MSP360 answered, but not with a list of companies'];
    }
    $clients = [];
    foreach ($rows as $c) {
        $id = (string) ($c['Id'] ?? ($c['id'] ?? ''));
        if ($id !== '') {
            $clients[] = ['id' => $id, 'name' => rmmText($c['Name'] ?? ($c['name'] ?? '')) ?: "Company $id", 'sites' => 0, 'devices' => intval($c['usersCount'] ?? 0)];
        }
    }
    return ['ok' => true, 'clients' => $clients, 'error' => ''];
}

function nirogenMsp360Devices(array $provider, string $client_remote_id): array
{
    $answer = nirogenMsp360Request($provider, 'GET', '/Computers', ['companyIds' => $client_remote_id, 'limit' => 1000]);
    $rows = $answer['ok'] ? nirogenMsp360Rows($answer['json'], 'computers') : null;
    if ($rows === null) {
        return ['ok' => false, 'devices' => [], 'error' => $answer['error'] ?: 'MSP360 answered, but not with a list of computers'];
    }
    $devices = [];
    foreach ($rows as $c) {
        if ((string) ($c['company']['id'] ?? $client_remote_id) !== $client_remote_id) {
            continue;
        }
        $ip = rmmText($c['ipAddress'] ?? '');
        $stats = $c['planStatistic'] ?? [];
        $devices[] = [
            'remote_id' => (string) ($c['hid'] ?? ''),
            'hostname' => rmmText($c['name'] ?? ''),
            'site' => '',
            'role' => 'backup',
            'platform' => strtolower(rmmText($c['os'] ?? '')),
            'os' => rmmText($c['os'] ?? ''),
            'status' => !empty($c['online']) ? 'online' : 'offline',
            'last_seen_at' => rmmTime($c['lastActivity'] ?? null),
            'boot_at' => null,
            'logged_user' => '',
            'public_ip' => $ip,
            'local_ips' => '',
            'needs_reboot' => false,
            'patches_pending' => false,
            'checks_total' => intval($stats['totalPlans'] ?? 0),
            'checks_failing' => intval($stats['totalBackupError'] ?? 0) + intval($stats['totalBackupOverdue'] ?? 0),
            'maintenance' => false,
            'agent_version' => rmmText($c['apps'][0]['version'] ?? ''),
            'asset' => ['make' => '', 'model' => '', 'serial' => '', 'os' => '', 'ip' => '', 'cpu' => '', 'storage' => ''],
        ];
    }
    return ['ok' => true, 'devices' => $devices, 'error' => ''];
}

function nirogenMsp360Alerts(array $provider): array
{
    $answer = nirogenMsp360Request($provider, 'GET', '/Monitoring', ['status' => 1, 'limit' => 1000]);
    $rows = $answer['ok'] ? nirogenMsp360Rows($answer['json'], 'plans') : null;
    if ($rows === null) {
        return ['ok' => false, 'alerts' => [], 'error' => $answer['error'] ?: 'MSP360 answered, but not with backup plans'];
    }
    $alerts = [];
    foreach ($rows as $plan) {
        $shape = nirogenMsp360AlertShape($plan);
        if ($shape['cleared_at'] === null) {
            $alerts[] = $shape;
        }
    }
    return ['ok' => true, 'alerts' => $alerts, 'error' => ''];
}

/** A plan by id - cleared once it is neither failing nor overdue. */
function nirogenMsp360Alert(array $provider, string $remote_id): array
{
    // Every plan, read once per run however many open alerts are checked
    static $cache = [];
    $key = (string) ($provider['rmm_provider_id'] ?? '');
    if (!isset($cache[$key])) {
        $cache[$key] = nirogenMsp360Request($provider, 'GET', '/Monitoring', ['limit' => 5000]);
    }
    $answer = $cache[$key];
    $rows = $answer['ok'] ? nirogenMsp360Rows($answer['json'], 'plans') : null;
    if ($rows === null) {
        return ['ok' => false, 'alert' => null, 'error' => $answer['error'] ?: 'MSP360 answered, but not with backup plans'];
    }
    foreach ($rows as $plan) {
        if ((string) ($plan['planId'] ?? '') . '@' . ($plan['hid'] ?? '') === $remote_id) {
            return ['ok' => true, 'alert' => nirogenMsp360AlertShape($plan), 'error' => ''];
        }
    }
    return ['ok' => true, 'alert' => null, 'error' => ''];
}

function nirogenMsp360AlertShape(array $plan): array
{
    $status = strtolower((string) ($plan['lastRun']['statusName'] ?? ''));
    $overdue = !empty($plan['isOverdue']);
    $failing = in_array($status, ['failed', 'error', 'warning', 'interrupted'], true);
    $issues = [];
    foreach (($plan['lastRun']['issues'] ?? []) as $issue) {
        if (($issue['priority'] ?? '') !== 'Info') {
            $issues[] = rmmText($issue['title'] ?? '', 200);
        }
    }
    $why = $failing ? 'last run ' . $status : 'overdue';
    return [
        'remote_id' => (string) ($plan['planId'] ?? '') . '@' . ($plan['hid'] ?? ''),
        'device_remote_id' => (string) ($plan['hid'] ?? ''),
        'type' => 'backup',
        'about' => 'plan:' . ($plan['planId'] ?? ''),
        'severity' => $status === 'failed' || $status === 'error' ? 'error' : 'warning',
        'message' => rmmText('Backup ' . $why . ': ' . ($plan['planName'] ?? 'plan') . ' on ' . ($plan['computerName'] ?? '') . ($issues ? ' - ' . implode('; ', $issues) : ''), 2000),
        'raised_at' => rmmTime($plan['lastRun']['finishedAt'] ?? ($plan['lastRun']['startedAt'] ?? null)),
        'snoozed' => false,
        'cleared_at' => ($failing || $overdue) ? null : date('Y-m-d H:i:s'),
    ];
}

function nirogenMsp360Dashboard(array $provider): string
{
    $web = rmmUrlClean($provider['rmm_provider_web_url'] ?? '');
    return $web !== '' ? $web : 'https://mspbackups.com';
}

function nirogenMsp360DeviceUrls(array $provider, string $remote_id): array
{
    return ['open' => nirogenMsp360Dashboard($provider) . '/AP/Computers'];
}
