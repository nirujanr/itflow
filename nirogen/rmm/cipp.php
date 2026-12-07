<?php

/*
 * NiroGEN - CIPP (CyberDrain Improved Partner Portal) as an RMM Providers kind.
 *
 * CIPP is NiroGEN's multi-tenant Microsoft 365 manager. ITFlow reads it - it never changes a tenant.
 *
 *   tenants          -> ITFlow RMM clients, linked to ITFlow clients on the provider's Clients page
 *   Intune devices   -> devices / assets (GET /api/ListDevices?tenantFilter=)       - this file
 *   licensed users   -> contacts                                                    - nirogen/cipp/sync.php
 *   licences (SKUs)  -> software, with seats held by the contacts using them          - nirogen/cipp/sync.php
 *   device's user    -> the asset's assigned contact                                 - nirogen/cipp/sync.php
 *
 * Sign-in: CIPP > Settings > Integrations/API Clients makes an Entra app registration for
 * API access. ITFlow takes a token for it with the client-credentials flow from
 * login.microsoftonline.com/<partner tenant>/oauth2/v2.0/token, scope api://<client id>/.default,
 * and calls <CIPP API address>/api/<Endpoint> with it.
 *
 * VERIFY ON FIRST CONNECT with `php nirogen/scripts/probe.php cipp`: CIPP's list endpoints answer
 * either with a bare list or with {"Results": [...]} depending on version.
 */

/** What CIPP is, as rmmProviderKinds() describes a kind. */
function nirogenCippKind(): array
{
    return [
        'name' => 'CIPP (Microsoft 365)',
        'short' => 'CIPP',
        'icon' => 'fab fa-microsoft',
        'about' => 'Each Microsoft 365 tenant you link brings in its Intune devices as assets, its licensed users as contacts, and its licences as software with who holds each seat.',
        'docs_url' => 'https://docs.cipp.app/',
        'seal' => true,
        'fields' => [
            'api_url' => [
                'label' => 'CIPP API address', 'icon' => 'fa-server', 'type' => 'url', 'required' => true, 'placeholder' => 'https://cipp-xxxxx.azurewebsites.net',
                'help' => 'The address of CIPP\'s API (its Function App), as shown with the API client in CIPP - without /api on the end.',
                'needed' => 'CIPP\'s API address is needed.',
            ],
            'web_url' => [
                'label' => 'CIPP address', 'icon' => 'fa-desktop', 'type' => 'url', 'required' => false, 'placeholder' => 'https://cipp.example.com',
                'help' => 'Where you open CIPP in a browser, for Open in CIPP.',
                'needed' => '',
            ],
            'api_key' => [
                'label' => 'Partner tenant ID / Client ID', 'icon' => 'fa-id-badge', 'type' => 'text', 'required' => true, 'placeholder' => 'tenant-guid/client-guid',
                'help' => 'Your own (partner) Entra tenant ID, a slash, then the API client\'s Application (client) ID - both GUIDs, from CIPP\'s API client page.',
                'needed' => 'The partner tenant ID and client ID are needed, as tenant-id/client-id.',
            ],
            'api_secret' => [
                'label' => 'Client secret', 'icon' => 'fa-key', 'type' => 'secret', 'required' => true, 'placeholder' => '',
                'help' => 'Shown once when the API client is made. Kept encrypted with this ITFlow\'s own key.',
                'needed' => 'The client secret is needed.',
            ],
        ],
        'hints' => [
            'auth' => 'check the tenant ID, client ID and secret, and that the API client is enabled in CIPP with a read role.',
            'not_found' => 'is that CIPP\'s API (Function App) address, without /api?',
            'not_json' => 'is that CIPP\'s API address rather than its web address?',
        ],
        'links' => ['open' => 'Open in CIPP'],
        'clients' => 'nirogenCippClients',
        'devices' => 'nirogenCippDevices',
        'dashboard' => 'nirogenCippDashboard',
        'device_urls' => 'nirogenCippDeviceUrls',
    ];
}

/** [partner tenant ID, client ID] from the provider's combined field. */
function nirogenCippIds(array $provider): array
{
    $parts = preg_split('#[/:]#', trim(rmmSecret($provider, 'api_key')), 2);
    return [trim($parts[0] ?? ''), trim($parts[1] ?? '')];
}

/** An access token for CIPP's API - ['ok', 'token', 'error'], one per provider per run. */
function nirogenCippToken(array $provider): array
{
    static $tokens = [];
    $key = (string) ($provider['rmm_provider_id'] ?? '') . '|' . ($provider['rmm_provider_api_url'] ?? '');
    if (isset($tokens[$key]) && $tokens[$key]['expires'] > time() + 60) {
        return ['ok' => true, 'token' => $tokens[$key]['token'], 'error' => ''];
    }
    [$tenant, $client] = nirogenCippIds($provider);
    $secret = rmmSecret($provider, 'api_secret');
    if ($tenant === '' || $client === '' || $secret === '') {
        return ['ok' => false, 'token' => '', 'error' => 'The partner tenant ID, client ID and secret aren\'t all set.'];
    }
    // NIROGEN_CIPP_LOGIN points the sign-in at the local mock - honoured only in development mode
    // ($config_dev_mode), so a production ITFlow always signs in at Microsoft - and only for a
    // provider whose API is that mock too, so a real CIPP added to a dev ITFlow signs in at Microsoft
    $mock = (string) getenv('NIROGEN_CIPP_LOGIN');
    $mock_host = $mock !== '' ? strtolower((string) parse_url($mock, PHP_URL_HOST)) : '';
    $api_host = strtolower((string) parse_url((string) ($provider['rmm_provider_api_url'] ?? ''), PHP_URL_HOST));
    $use_mock = $mock_host !== '' && $mock_host === $api_host && function_exists('devModeOn') && devModeOn();
    $login = $use_mock ? $mock : 'https://login.microsoftonline.com';
    $ch = curl_init(rtrim($login, '/') . '/' . rawurlencode($tenant) . '/oauth2/v2.0/token');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query([
            'grant_type' => 'client_credentials', 'client_id' => $client, 'client_secret' => $secret, 'scope' => "api://$client/.default",
        ]),
        CURLOPT_TIMEOUT => 30,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
    ]);
    $body = curl_exec($ch);
    $code = intval(curl_getinfo($ch, CURLINFO_RESPONSE_CODE));
    curl_close($ch);
    $json = is_string($body) ? json_decode($body, true) : null;
    if ($code !== 200 || empty($json['access_token'])) {
        // Microsoft's error code only - never the body, which can echo the request
        $why = is_array($json) && isset($json['error']) ? (string) $json['error'] : "HTTP $code";
        return ['ok' => false, 'token' => '', 'error' => "Microsoft sign-in for CIPP's API client failed ($why) - check the tenant ID, client ID and secret."];
    }
    $tokens[$key] = ['token' => $json['access_token'], 'expires' => time() + intval($json['expires_in'] ?? 3600)];
    return ['ok' => true, 'token' => $json['access_token'], 'error' => ''];
}

/** Call a CIPP endpoint (ListUsers, ListDevices...) - ['ok', 'rows', 'error'] for list endpoints. */
function nirogenCippList(array $provider, string $endpoint, array $query = []): array
{
    $token = nirogenCippToken($provider);
    if (!$token['ok']) {
        return ['ok' => false, 'rows' => [], 'error' => $token['error']];
    }
    $base = rmmUrlClean($provider['rmm_provider_api_url'] ?? '');
    $url = "$base/api/$endpoint" . ($query ? '?' . http_build_query($query) : '');
    $answer = rmmHttp($provider, 'GET', $url, ['Authorization: Bearer ' . $token['token']], null, 120);
    if (!$answer['ok']) {
        return ['ok' => false, 'rows' => [], 'error' => $answer['error']];
    }
    $json = $answer['json'];
    $rows = rmmIsList($json) ? $json : (is_array($json) && rmmIsList($json['Results'] ?? null) ? $json['Results'] : null);
    if ($rows === null) {
        return ['ok' => false, 'rows' => [], 'error' => "CIPP answered $endpoint, but not with a list - nothing was changed"];
    }
    return ['ok' => true, 'rows' => array_values(array_filter($rows, 'is_array')), 'error' => ''];
}

/** CIPP's tenants, as RMM clients. Their remote id is the tenant's default domain - what tenantFilter takes. */
function nirogenCippClients(array $provider): array
{
    $list = nirogenCippList($provider, 'ListTenants');
    if (!$list['ok']) {
        return ['ok' => false, 'clients' => [], 'error' => $list['error']];
    }
    $clients = [];
    foreach ($list['rows'] as $tenant) {
        $domain = strtolower(trim((string) ($tenant['defaultDomainName'] ?? '')));
        if ($domain === '' || $domain === 'alltenants') {
            continue;
        }
        $clients[] = ['id' => $domain, 'name' => rmmText($tenant['displayName'] ?? '') ?: $domain, 'sites' => 0, 'devices' => 0];
    }
    return ['ok' => true, 'clients' => $clients, 'error' => ''];
}

/** A tenant's Intune devices, each as rmmDeviceSave() takes it. */
function nirogenCippDevices(array $provider, string $client_remote_id): array
{
    $list = nirogenCippList($provider, 'ListDevices', ['tenantFilter' => $client_remote_id]);
    if (!$list['ok']) {
        return ['ok' => false, 'devices' => [], 'error' => $list['error']];
    }
    $devices = [];
    foreach ($list['rows'] as $d) {
        $last = rmmTime($d['lastSyncDateTime'] ?? null);
        $os = trim(rmmText($d['operatingSystem'] ?? '') . ' ' . rmmText($d['osVersion'] ?? ''));
        $compliance = strtolower((string) ($d['complianceState'] ?? ''));
        $devices[] = [
            'remote_id' => (string) ($d['id'] ?? ''),
            'hostname' => rmmText($d['deviceName'] ?? ''),
            'site' => '',
            'role' => rmmText($d['managedDeviceOwnerType'] ?? '', 20),
            'platform' => strtolower(rmmText($d['operatingSystem'] ?? '', 20)),
            'os' => $os,
            // Intune has no live online flag; a device that checked in within a day counts as online
            'status' => $last !== null && strtotime($last) > time() - 86400 ? 'online' : 'offline',
            'last_seen_at' => $last,
            'boot_at' => null,
            // The device's primary user - nirogen/cipp/sync.php makes them the asset's contact
            'logged_user' => strtolower(rmmText($d['userPrincipalName'] ?? '')),
            'public_ip' => '',
            'local_ips' => '',
            'needs_reboot' => false,
            'patches_pending' => false,
            'checks_total' => 1,
            'checks_failing' => $compliance === 'noncompliant' ? 1 : 0,
            'maintenance' => false,
            'agent_version' => '',
            'asset' => [
                'make' => rmmText($d['manufacturer'] ?? ''),
                'model' => rmmText($d['model'] ?? ''),
                'serial' => rmmText($d['serialNumber'] ?? ''),
                'os' => $os,
                'ip' => '',
                'cpu' => '',
                'storage' => '',
            ],
        ];
    }
    return ['ok' => true, 'devices' => $devices, 'error' => ''];
}

function nirogenCippDashboard(array $provider): string
{
    return rmmUrlClean($provider['rmm_provider_web_url'] ?? '');
}

function nirogenCippDeviceUrls(array $provider, string $remote_id): array
{
    $web = nirogenCippDashboard($provider);
    return $web === '' ? [] : ['open' => "$web/endpoint/MEM/devices"];
}
