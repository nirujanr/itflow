<?php

/*
 * NiroGEN - warranty lookup: an asset's serial number asked of its maker, and the warranty's end
 * date written to the asset (asset_warranty_expire), where ITFlow's expiry flags, the renewals
 * report and the client overview already read it.
 *
 * Makers, by their official APIs - each needs a key, set in Admin > Settings > Warranty Lookup
 * (admin/custom/nirogen_warranty.php) and kept encrypted with this install's key (rmmSecretSeal()):
 *   Lenovo - GET https://supportapi.lenovo.com/v2.5/warranty?Serial=..., header ClientID. The
 *            ClientID is asked of Lenovo (its partner / support API programme).
 *   Dell   - OAuth client credentials at https://apigtwb2c.us.dell.com/auth/oauth/v2/token, then
 *            GET /PROD/sbil/eapi/v5/asset-entitlements?servicetags=a,b (up to 100). The client ID
 *            and secret come from Dell TechDirect (Warranty API).
 * Lenovo's public support site turns automated lookups away, and it is not used.
 *
 * The follow rule, as for RMM fields: the end date is written while the asset has none, or still
 * has the one this lookup wrote last (nirogen_warranty.nw_written). A date changed by hand is left.
 * The warranty's end is the latest end of its entitlements (Dell's "Digital Delivery", software
 * rather than cover, left out). Each asset is asked again after NIROGEN_WARRANTY_RECHECK_DAYS when
 * found - extensions get bought - sooner when its maker didn't know it or the lookup failed.
 *
 * Development: with config.php's $config_dev_mode on, NIROGEN_WARRANTY_MOCK (an address, the
 * dev stack's mock) stands in for both makers. A production ITFlow always asks the makers.
 */

const NIROGEN_WARRANTY_RECHECK_DAYS = 30;
const NIROGEN_WARRANTY_NOT_FOUND_DAYS = 7;
const NIROGEN_WARRANTY_ERROR_HOURS = 20;
const NIROGEN_WARRANTY_DELL_BATCH = 100;

/** The makers looked up - key => name, and the settings their keys are kept in. */
function nirogenWarrantyMakers(): array
{
    return [
        'lenovo' => ['name' => 'Lenovo', 'keys' => ['warranty_lenovo_client_id']],
        'dell' => ['name' => 'Dell', 'keys' => ['warranty_dell_client_id', 'warranty_dell_client_secret']],
    ];
}

/** Which maker an asset's make is - lenovo, dell, or '' for one not looked up. */
function nirogenWarrantyMaker(string $make): string
{
    $make = strtolower(trim($make));
    if (str_starts_with($make, 'lenovo') || $make === 'ibm lenovo') {
        return 'lenovo';
    }
    if (str_starts_with($make, 'dell')) {
        return 'dell';
    }
    return '';
}

/** A serial as the makers want it - no spaces, upper case; '' for one that can't be a real one. */
function nirogenWarrantySerial(string $serial): string
{
    $serial = strtoupper(preg_replace('/\s+/', '', $serial));
    if (!preg_match('/^[A-Z0-9-]{4,30}$/', $serial) || preg_match('/^(0+|DEFAULT.*|TOBEFILLED.*|SYSTEMSERIAL.*|NONE|N\/A)$/', $serial)) {
        return '';
    }
    return $serial;
}

/* ------------------------------------------------------------------ Settings */

/** NiroGEN's own settings - key => value, secrets sealed. */
function nirogenSettingsTable(): void
{
    global $mysqli;
    static $done = false;
    if ($done || !$mysqli) {
        return;
    }
    mysqli_query($mysqli, "CREATE TABLE IF NOT EXISTS nirogen_settings (
        nirogen_setting_key varchar(100) NOT NULL,
        nirogen_setting_value text DEFAULT NULL,
        nirogen_setting_updated_at datetime DEFAULT NULL,
        PRIMARY KEY (nirogen_setting_key)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    $done = true;
}

/** A NiroGEN setting as kept - '' when not set. */
function nirogenSetting(string $key): string
{
    global $mysqli;
    nirogenSettingsTable();
    $key_sql = escapeSql($key);
    $row = $mysqli ? mysqli_fetch_row(mysqli_query($mysqli, "SELECT nirogen_setting_value FROM nirogen_settings WHERE nirogen_setting_key = '$key_sql'")) : null;
    return (string) ($row[0] ?? '');
}

function nirogenSettingSet(string $key, string $value): void
{
    global $mysqli;
    nirogenSettingsTable();
    mysqli_query($mysqli, "INSERT INTO nirogen_settings SET nirogen_setting_key = '" . escapeSql($key) . "', nirogen_setting_value = '" . escapeSql($value) . "', nirogen_setting_updated_at = NOW()
        ON DUPLICATE KEY UPDATE nirogen_setting_value = VALUES(nirogen_setting_value), nirogen_setting_updated_at = NOW()");
}

/** A secret setting, as typed - '' when not set or it can't be read (config.php's key changed). */
function nirogenSecret(string $key): string
{
    return trim(rmmSecret(['rmm_provider_x' => nirogenSetting($key)], 'x'));
}

/** Keep a secret setting encrypted - false when this install has no key to seal it with. '' clears it. */
function nirogenSecretSet(string $key, string $plain): bool
{
    $plain = trim($plain);
    if ($plain === '') {
        nirogenSettingSet($key, '');
        return true;
    }
    $sealed = rmmSecretSeal($plain);
    if ($sealed === '') {
        return false;
    }
    nirogenSettingSet($key, $sealed);
    return true;
}

/** Whether a maker's keys are all set. */
function nirogenWarrantyReady(string $maker): bool
{
    foreach (nirogenWarrantyMakers()[$maker]['keys'] ?? ['-'] as $key) {
        if (nirogenSecret($key) === '') {
            return false;
        }
    }
    return true;
}

/* ------------------------------------------------------------------ Asking the makers */

/** Where a maker's API is - the dev mock instead, only in development mode. */
function nirogenWarrantyBase(string $maker): string
{
    $mock = getenv('NIROGEN_WARRANTY_MOCK');
    if ($mock && function_exists('devModeOn') && devModeOn()) {
        return rtrim($mock, '/') . '/' . $maker;
    }
    return $maker === 'dell' ? 'https://apigtwb2c.us.dell.com' : 'https://supportapi.lenovo.com';
}

/** One request - ['ok', 'code', 'json', 'error']. $form is sent form-encoded. Never logs the answer. */
function nirogenWarrantyHttp(string $name, string $method, string $url, array $headers = [], ?array $form = null, int $timeout = 30): array
{
    $ch = curl_init($url);
    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => array_merge(['Accept: application/json'], $headers),
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_USERAGENT => 'ITFlow',
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
    ];
    if ($form !== null) {
        $options[CURLOPT_POSTFIELDS] = http_build_query($form, '', '&');
        $options[CURLOPT_HTTPHEADER][] = 'Content-Type: application/x-www-form-urlencoded';
    }
    curl_setopt_array($ch, $options);
    $raw = curl_exec($ch);
    $transport = curl_error($ch);
    $code = intval(curl_getinfo($ch, CURLINFO_HTTP_CODE));
    curl_close($ch);

    $host = (string) parse_url($url, PHP_URL_HOST);
    if ($raw === false) {
        return ['ok' => false, 'code' => 0, 'json' => null, 'error' => "Couldn't reach $host - $transport"];
    }
    $json = json_decode((string) $raw, true);
    if ($code === 401 || $code === 403) {
        return ['ok' => false, 'code' => $code, 'json' => $json, 'error' => "$name turned the key away (HTTP $code) - check it in Settings > Warranty Lookup."];
    }
    if ($code === 429) {
        return ['ok' => false, 'code' => $code, 'json' => $json, 'error' => "$name asked ITFlow to slow down (HTTP 429) - the rest wait for the next run."];
    }
    if ($code < 200 || $code > 299) {
        $detail = is_array($json) ? rmmText($json['ErrorMessage'] ?? $json['Message'] ?? $json['error_description'] ?? $json['error'] ?? $json['message'] ?? '', 200) : '';
        return ['ok' => false, 'code' => $code, 'json' => $json, 'error' => "$name answered HTTP $code" . ($detail !== '' ? " - $detail" : '')];
    }
    if (!is_array($json)) {
        return ['ok' => false, 'code' => $code, 'json' => null, 'error' => "$host answered, but not as $name's warranty API"];
    }
    return ['ok' => true, 'code' => $code, 'json' => $json, 'error' => ''];
}

/** A date the makers send - "2024-06-09T00:00:00Z" or "2024-06-09" - as Y-m-d; null when it isn't one. */
function nirogenWarrantyDate($value): ?string
{
    $value = is_scalar($value) ? trim((string) $value) : '';
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $value, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1]) || (int) $m[1] < 1990) {
        return null;
    }
    return "$m[1]-$m[2]-$m[3]";
}

/**
 * A warranty from its entitlements - each [start, end, description]: ['status' => found, start
 * (the earliest), end (the latest), description (the one ending last)], or not_found when none
 * has an end.
 */
function nirogenWarrantyFrom(array $entries): array
{
    $best = null;
    $start = null;
    foreach ($entries as $entry) {
        $end = nirogenWarrantyDate($entry['end'] ?? null);
        if ($end === null) {
            continue;
        }
        $from = nirogenWarrantyDate($entry['start'] ?? null);
        if ($from !== null && ($start === null || $from < $start)) {
            $start = $from;
        }
        if ($best === null || $end > $best['end']) {
            $best = ['end' => $end, 'description' => rmmText($entry['description'] ?? '', 255)];
        }
    }
    if ($best === null) {
        return ['status' => 'not_found', 'start' => null, 'end' => null, 'description' => '', 'error' => ''];
    }
    return ['status' => 'found', 'start' => $start, 'end' => $best['end'], 'description' => $best['description'], 'error' => ''];
}

/** Lenovo's answers - serial => result (status found / not_found / error, start, end, description, error). */
function nirogenWarrantyLenovo(array $serials, int $deadline): array
{
    $client_id = nirogenSecret('warranty_lenovo_client_id');
    $results = [];
    foreach ($serials as $serial) {
        if (time() >= $deadline) {
            break;
        }
        $answer = nirogenWarrantyHttp('Lenovo', 'GET', nirogenWarrantyBase('lenovo') . '/v2.5/warranty?Serial=' . rawurlencode($serial), ["ClientID: $client_id"]);
        if (!$answer['ok']) {
            $results[$serial] = ['status' => $answer['code'] === 404 ? 'not_found' : 'error', 'error' => $answer['error']];
            if (in_array($answer['code'], [0, 401, 403, 429], true)) {
                break;   // the key, the network or the rate - the rest would fail the same way
            }
            continue;
        }
        // One serial asked: an object, or a list of one
        $data = rmmIsList($answer['json']) ? ($answer['json'][0] ?? []) : $answer['json'];
        $warranties = is_array($data['Warranty'] ?? null) ? $data['Warranty'] : [];
        if (!$warranties && (isset($data['ErrorCode']) || isset($data['ErrorMessage']))) {
            $results[$serial] = ['status' => 'not_found', 'error' => rmmText($data['ErrorMessage'] ?? 'Lenovo doesn\'t know this serial', 200)];
            continue;
        }
        $results[$serial] = nirogenWarrantyFrom(array_map(fn ($w) => [
            'start' => $w['Start'] ?? null,
            'end' => $w['End'] ?? null,
            'description' => $w['Name'] ?? ($w['Description'] ?? ''),
        ], array_filter($warranties, 'is_array')));
    }
    return $results;
}

/** Dell's answers, up to NIROGEN_WARRANTY_DELL_BATCH service tags at a time - serial => result. */
function nirogenWarrantyDell(array $tags, int $deadline): array
{
    $base = nirogenWarrantyBase('dell');
    $token = nirogenWarrantyHttp('Dell', 'POST', "$base/auth/oauth/v2/token", [], [
        'client_id' => nirogenSecret('warranty_dell_client_id'),
        'client_secret' => nirogenSecret('warranty_dell_client_secret'),
        'grant_type' => 'client_credentials',
    ]);
    $access = (string) ($token['json']['access_token'] ?? '');
    if (!$token['ok'] || $access === '') {
        $error = $token['ok'] ? 'Dell signed ITFlow in, but sent no token.' : $token['error'];
        return array_fill_keys($tags, ['status' => 'error', 'error' => $error]);
    }
    $results = [];
    foreach (array_chunk($tags, NIROGEN_WARRANTY_DELL_BATCH) as $batch) {
        if (time() >= $deadline) {
            break;
        }
        $answer = nirogenWarrantyHttp('Dell', 'GET', "$base/PROD/sbil/eapi/v5/asset-entitlements?servicetags=" . rawurlencode(implode(',', $batch)), ["Authorization: Bearer $access"], null, 60);
        if (!$answer['ok'] || !rmmIsList($answer['json'])) {
            $results += array_fill_keys($batch, ['status' => 'error', 'error' => $answer['ok'] ? 'Dell answered, but not with a list.' : $answer['error']]);
            continue;
        }
        foreach ($answer['json'] as $row) {
            $tag = strtoupper((string) ($row['serviceTag'] ?? ''));
            if (!is_array($row) || !in_array($tag, $batch, true)) {
                continue;
            }
            if (!empty($row['invalid'])) {
                $results[$tag] = ['status' => 'not_found', 'error' => 'Dell doesn\'t know this service tag'];
                continue;
            }
            $entitlements = array_filter(is_array($row['entitlements'] ?? null) ? $row['entitlements'] : [], function ($e) {
                return is_array($e) && stripos((string) ($e['serviceLevelDescription'] ?? ''), 'digital delivery') === false;
            });
            $results[$tag] = nirogenWarrantyFrom(array_map(fn ($e) => [
                'start' => $e['startDate'] ?? null,
                'end' => $e['endDate'] ?? null,
                'description' => $e['serviceLevelDescription'] ?? '',
            ], $entitlements));
        }
        foreach ($batch as $tag) {
            $results[$tag] ??= ['status' => 'not_found', 'error' => 'Dell said nothing of this service tag'];
        }
    }
    return $results;
}

/* ------------------------------------------------------------------ Lookups */

/** What each asset's lookup found - one row per asset. */
function nirogenWarrantyTable(): void
{
    global $mysqli;
    static $done = false;
    if ($done || !$mysqli) {
        return;
    }
    mysqli_query($mysqli, "CREATE TABLE IF NOT EXISTS nirogen_warranty (
        nw_asset_id int(11) NOT NULL,
        nw_maker varchar(20) NOT NULL DEFAULT '',
        nw_serial varchar(200) NOT NULL DEFAULT '',
        nw_status varchar(20) NOT NULL DEFAULT '',
        nw_start date DEFAULT NULL,
        nw_end date DEFAULT NULL,
        nw_description varchar(255) NOT NULL DEFAULT '',
        nw_written date DEFAULT NULL,
        nw_error varchar(500) NOT NULL DEFAULT '',
        nw_checked_at datetime DEFAULT NULL,
        PRIMARY KEY (nw_asset_id),
        KEY nw_status (nw_status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    $done = true;
}

/**
 * The assets to look up now - each with its maker and serial: of a maker whose keys are set, a
 * type that has a warranty, and never asked, asked about another serial, or due again. $asset_id
 * > 0 asks for that one whatever its last answer.
 */
function nirogenWarrantyDue(int $asset_id = 0): array
{
    global $mysqli;
    nirogenWarrantyTable();
    $where = $asset_id > 0 ? "a.asset_id = $asset_id" : "a.asset_archived_at IS NULL";
    $sql = mysqli_query($mysqli, "SELECT a.asset_id, a.asset_name, a.asset_type, a.asset_make, a.asset_serial, a.asset_status, a.asset_warranty_expire,
            w.nw_serial, w.nw_status, w.nw_checked_at, w.nw_written
        FROM assets a LEFT JOIN nirogen_warranty w ON w.nw_asset_id = a.asset_id
        WHERE $where AND a.asset_serial != '' AND (a.asset_make LIKE 'lenovo%' OR a.asset_make LIKE 'dell%')
        ORDER BY w.nw_checked_at IS NOT NULL, w.nw_checked_at, a.asset_id");
    $ready = [];
    $due = [];
    while ($sql && $row = mysqli_fetch_assoc($sql)) {
        $maker = nirogenWarrantyMaker((string) $row['asset_make']);
        $serial = nirogenWarrantySerial((string) $row['asset_serial']);
        if ($maker === '' || $serial === '' || (function_exists('assetTypeHasField') && !assetTypeHasField($row['asset_type'], 'warranty'))) {
            continue;
        }
        $ready[$maker] ??= nirogenWarrantyReady($maker);
        if (!$ready[$maker]) {
            continue;
        }
        if ($asset_id <= 0 && $row['nw_checked_at'] && (string) $row['nw_serial'] === $serial) {
            $hours = ['found' => NIROGEN_WARRANTY_RECHECK_DAYS * 24, 'not_found' => NIROGEN_WARRANTY_NOT_FOUND_DAYS * 24][$row['nw_status']] ?? NIROGEN_WARRANTY_ERROR_HOURS;
            if (strtotime($row['nw_checked_at']) > time() - $hours * 3600) {
                continue;
            }
        }
        $row['maker'] = $maker;
        $row['serial'] = $serial;
        $due[] = $row;
    }
    return $due;
}

/**
 * Look up the assets that are due (or one asset) - ['ok', 'note', 'counts' => asked, found,
 * written, kept (a date set by hand, left), not_found, errors]. Stops starting new requests after
 * $max_seconds; the rest are due on the next run.
 */
function nirogenWarrantyRun(int $max_seconds = 300, int $asset_id = 0): array
{
    global $mysqli;
    $counts = ['asked' => 0, 'found' => 0, 'written' => 0, 'kept' => 0, 'not_found' => 0, 'errors' => 0];
    $configured = array_filter(array_keys(nirogenWarrantyMakers()), 'nirogenWarrantyReady');
    if (!$configured) {
        return ['ok' => true, 'note' => 'No maker\'s keys are set - nothing to look up. Add them in Admin > Settings > Warranty Lookup.', 'counts' => $counts, 'errors' => []];
    }
    $deadline = time() + max(10, $max_seconds);
    $by_maker = [];
    foreach (nirogenWarrantyDue($asset_id) as $row) {
        $by_maker[$row['maker']][$row['serial']][] = $row;
    }
    $errors = [];
    foreach ($by_maker as $maker => $by_serial) {
        $serials = array_map('strval', array_keys($by_serial));
        $results = $maker === 'dell' ? nirogenWarrantyDell($serials, $deadline) : nirogenWarrantyLenovo($serials, $deadline);
        foreach ($results as $serial => $result) {
            foreach ($by_serial[(string) $serial] ?? [] as $row) {
                $counts['asked']++;
                $outcome = nirogenWarrantyKeep($row, $result);
                $counts[$outcome]++;
                if ($outcome === 'written' || $outcome === 'kept') {
                    $counts['found']++;
                }
                if ($result['status'] === 'error' && $result['error'] !== '') {
                    $errors[$result['error']] = true;
                }
            }
        }
    }
    $note = $counts['asked'] === 0 ? 'Nothing due - every asset was looked up recently.'
        : "{$counts['asked']} looked up: {$counts['found']} found, {$counts['written']} dates written"
            . ($counts['kept'] ? ", {$counts['kept']} set by hand kept" : '')
            . ($counts['not_found'] ? ", {$counts['not_found']} not known to their maker" : '')
            . ($counts['errors'] ? ", {$counts['errors']} failed - " . implode(' ', array_keys($errors)) : '');
    return ['ok' => $counts['errors'] === 0 || $counts['errors'] < $counts['asked'], 'note' => $note, 'counts' => $counts, 'errors' => array_keys($errors)];
}

/** Keep one asset's answer, and write its date by the follow rule - written, kept, found, not_found or errors. */
function nirogenWarrantyKeep(array $row, array $result): string
{
    global $mysqli;
    $asset_id = intval($row['asset_id']);
    $status = in_array($result['status'] ?? '', ['found', 'not_found'], true) ? $result['status'] : 'error';
    $end = $status === 'found' ? ($result['end'] ?? null) : null;
    $have = $row['asset_warranty_expire'] ? substr((string) $row['asset_warranty_expire'], 0, 10) : null;
    $written = $row['nw_written'] ? (string) $row['nw_written'] : null;
    $outcome = $status === 'error' ? 'errors' : $status;

    if ($status === 'found' && $end !== null) {
        if ($have === $end) {
            $written = $end;   // already right - from here on it is ours to keep up to date
            $outcome = 'written';
        } elseif ($have === null || $have === $written) {
            mysqli_query($mysqli, "UPDATE assets SET asset_warranty_expire = '" . escapeSql($end) . "' WHERE asset_id = $asset_id");
            $maker = nirogenWarrantyMakers()[$row['maker']]['name'];
            $what = escapeSql("Warranty until $end, from $maker" . ($have !== null ? " (was $have)" : ''));
            mysqli_query($mysqli, "INSERT INTO asset_history SET asset_history_status = '" . escapeSql((string) $row['asset_status']) . "', asset_history_description = '$what', asset_history_asset_id = $asset_id");
            $written = $end;
            $outcome = 'written';
        } else {
            $outcome = 'kept';   // changed by hand - left as it is
        }
    }

    $date = fn ($d) => $d === null ? 'NULL' : "'" . escapeSql($d) . "'";
    mysqli_query($mysqli, "INSERT INTO nirogen_warranty SET nw_asset_id = $asset_id, nw_maker = '" . escapeSql($row['maker']) . "', nw_serial = '" . escapeSql($row['serial']) . "',
            nw_status = '$status', nw_start = " . $date($status === 'found' ? ($result['start'] ?? null) : null) . ", nw_end = " . $date($end) . ",
            nw_description = '" . escapeSql(mb_substr((string) ($result['description'] ?? ''), 0, 255)) . "', nw_written = " . $date($written) . ",
            nw_error = '" . escapeSql(mb_substr((string) ($result['error'] ?? ''), 0, 500)) . "', nw_checked_at = NOW()
        ON DUPLICATE KEY UPDATE nw_maker = VALUES(nw_maker), nw_serial = VALUES(nw_serial), nw_status = VALUES(nw_status), nw_start = VALUES(nw_start),
            nw_end = VALUES(nw_end), nw_description = VALUES(nw_description), nw_written = VALUES(nw_written), nw_error = VALUES(nw_error), nw_checked_at = NOW()");
    return $outcome;
}

/** Try a maker's keys - ['ok', 'text']. Dell: signing in; Lenovo: one asset's serial, or a made-up one. */
function nirogenWarrantyTest(string $maker): array
{
    global $mysqli;
    $name = nirogenWarrantyMakers()[$maker]['name'] ?? '';
    if ($name === '' || !nirogenWarrantyReady($maker)) {
        return ['ok' => false, 'text' => "$name's keys aren't all set."];
    }
    if ($maker === 'dell') {
        $token = nirogenWarrantyHttp('Dell', 'POST', nirogenWarrantyBase('dell') . '/auth/oauth/v2/token', [], [
            'client_id' => nirogenSecret('warranty_dell_client_id'),
            'client_secret' => nirogenSecret('warranty_dell_client_secret'),
            'grant_type' => 'client_credentials',
        ]);
        return !empty($token['json']['access_token']) ? ['ok' => true, 'text' => 'Dell accepted the keys.'] : ['ok' => false, 'text' => $token['error'] ?: 'Dell sent no token.'];
    }
    $row = mysqli_fetch_row(mysqli_query($mysqli, "SELECT asset_serial FROM assets WHERE asset_archived_at IS NULL AND asset_make LIKE 'lenovo%' AND asset_serial != '' LIMIT 1"));
    $serial = nirogenWarrantySerial((string) ($row[0] ?? '')) ?: 'PF000000';
    $answer = nirogenWarrantyHttp('Lenovo', 'GET', nirogenWarrantyBase('lenovo') . '/v2.5/warranty?Serial=' . rawurlencode($serial), ['ClientID: ' . nirogenSecret('warranty_lenovo_client_id')]);
    if (!$answer['ok'] && $answer['code'] !== 404) {
        return ['ok' => false, 'text' => $answer['error']];
    }
    return ['ok' => true, 'text' => 'Lenovo accepted the ClientID.'];
}

/** How the lookups stand - per maker: assets, found, not_found, errors, due; and the last few problems. */
function nirogenWarrantySummary(): array
{
    global $mysqli;
    nirogenWarrantyTable();
    $summary = [];
    foreach (nirogenWarrantyMakers() as $maker => $info) {
        $summary[$maker] = ['name' => $info['name'], 'ready' => nirogenWarrantyReady($maker), 'assets' => 0, 'found' => 0, 'not_found' => 0, 'error' => 0, 'never' => 0, 'active' => 0, 'expired' => 0];
    }
    $sql = mysqli_query($mysqli, "SELECT a.asset_make, a.asset_serial, a.asset_type, w.nw_status, w.nw_end
        FROM assets a LEFT JOIN nirogen_warranty w ON w.nw_asset_id = a.asset_id
        WHERE a.asset_archived_at IS NULL AND (a.asset_make LIKE 'lenovo%' OR a.asset_make LIKE 'dell%')");
    $today = date('Y-m-d');
    while ($sql && $row = mysqli_fetch_assoc($sql)) {
        $maker = nirogenWarrantyMaker((string) $row['asset_make']);
        if ($maker === '' || nirogenWarrantySerial((string) $row['asset_serial']) === '' || (function_exists('assetTypeHasField') && !assetTypeHasField($row['asset_type'], 'warranty'))) {
            continue;
        }
        $s = &$summary[$maker];
        $s['assets']++;
        $status = (string) ($row['nw_status'] ?? '');
        if ($status === '') {
            $s['never']++;
        } else {
            $s[$status === 'found' ? 'found' : ($status === 'not_found' ? 'not_found' : 'error')]++;
        }
        if ($status === 'found' && $row['nw_end']) {
            $s[$row['nw_end'] >= $today ? 'active' : 'expired']++;
        }
        unset($s);
    }
    return $summary;
}

/** The latest lookups - newest first, with their asset and client. */
function nirogenWarrantyRecent(int $limit = 25): array
{
    global $mysqli;
    nirogenWarrantyTable();
    $limit = max(1, min(200, $limit));
    $rows = [];
    $sql = mysqli_query($mysqli, "SELECT w.*, a.asset_name, a.asset_warranty_expire, a.asset_client_id, c.client_name
        FROM nirogen_warranty w JOIN assets a ON a.asset_id = w.nw_asset_id LEFT JOIN clients c ON c.client_id = a.asset_client_id
        ORDER BY w.nw_checked_at DESC LIMIT $limit");
    while ($sql && $row = mysqli_fetch_assoc($sql)) {
        $rows[] = $row;
    }
    return $rows;
}
