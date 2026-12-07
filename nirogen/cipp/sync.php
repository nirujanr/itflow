<?php

/*
 * NiroGEN - Microsoft 365 people and licences from CIPP into ITFlow.
 *
 * For every CIPP provider (nirogen/rmm/cipp.php) and every tenant linked to an ITFlow client:
 *
 *   Contacts   Each LICENSED user - account enabled, not a guest, holding at least one paid licence -
 *              is a contact on the client: matched by email if one is already there, made if not.
 *              Name, title, department, phone and mobile follow Microsoft 365, field by field, until
 *              someone changes that field in ITFlow: nirogen_cipp_users.synced holds what the sync
 *              last wrote, and a field that no longer holds it is left alone from then on. A blank
 *              from Microsoft 365 never blanks a field. Shared mailboxes, rooms and service accounts
 *              have no paid licence, so they never become contacts.
 *
 *              A contact the sync brought in whose user is disabled, unlicensed or deleted is
 *              ARCHIVED (never deleted), with a note - and brought back if they are licensed again.
 *              Contacts the sync didn't bring in are never archived by it. If many go at once (at
 *              least NIROGEN_CIPP_GONE_AT_ONCE and half the tenant's), that is far more often CIPP or
 *              its access than real leavers: nothing is archived and the run says so.
 *
 *   Software   Each paid licence (SKU) is a software record on the client - type SaaS, licence type
 *              Subscription - its seats the tenant's total, its seat holders the contacts assigned it.
 *
 *   Assets     An Intune device's primary user (brought in by the CIPP provider's device sync) becomes
 *              its asset's assigned contact - when the asset has none, or has one this sync manages.
 *
 * Runs from the "Microsoft 365 people (CIPP)" cron job (nirogen/cron/cipp_sync.php), hourly.
 */

const NIROGEN_CIPP_GONE_AT_ONCE = 3;

/** Licences that are free, viral or trials - never seats worth tracking, never make someone "licensed". */
function nirogenCippIsFreeSku(array $sku): bool
{
    $part = strtoupper((string) ($sku['skuPartNumber'] ?? ''));
    $total = intval($sku['TotalLicenses'] ?? ($sku['prepaidUnits']['enabled'] ?? 0));
    return $total <= 0 || $total >= 10000 || preg_match('/FREE|VIRAL|TRIAL|_DEV$|WINDOWS_STORE|CCIBOTS|RIGHTSMANAGEMENT_ADHOC/', $part) === 1;
}

/** Microsoft's names for the common SKUs - skuPartNumber => name; others keep their part number. */
const NIROGEN_CIPP_SKU_NAMES = [
    'SPB' => 'Microsoft 365 Business Premium',
    'O365_BUSINESS_PREMIUM' => 'Microsoft 365 Business Standard',
    'O365_BUSINESS_ESSENTIALS' => 'Microsoft 365 Business Basic',
    'O365_BUSINESS' => 'Microsoft 365 Apps for business',
    'OFFICESUBSCRIPTION' => 'Microsoft 365 Apps for enterprise',
    'SPE_E3' => 'Microsoft 365 E3',
    'SPE_E5' => 'Microsoft 365 E5',
    'SPE_F1' => 'Microsoft 365 F3',
    'ENTERPRISEPACK' => 'Office 365 E3',
    'ENTERPRISEPREMIUM' => 'Office 365 E5',
    'STANDARDPACK' => 'Office 365 E1',
    'EXCHANGESTANDARD' => 'Exchange Online (Plan 1)',
    'EXCHANGEENTERPRISE' => 'Exchange Online (Plan 2)',
    'EXCHANGEDESKLESS' => 'Exchange Online Kiosk',
    'ATP_ENTERPRISE' => 'Microsoft Defender for Office 365 (Plan 1)',
    'AAD_PREMIUM' => 'Microsoft Entra ID P1',
    'AAD_PREMIUM_P2' => 'Microsoft Entra ID P2',
    'EMS' => 'Enterprise Mobility + Security E3',
    'INTUNE_A' => 'Microsoft Intune Plan 1',
    'MCOEV' => 'Microsoft Teams Phone Standard',
    'MCOPSTN1' => 'Microsoft Teams Domestic Calling Plan',
    'PROJECTPROFESSIONAL' => 'Project Plan 3',
    'VISIOCLIENT' => 'Visio Plan 2',
    'POWER_BI_PRO' => 'Power BI Pro',
    'Microsoft_Teams_Premium' => 'Microsoft Teams Premium',
];

/**
 * A tenant's licences (SKUs) - ['ok', 'rows', 'error'], each with skuId, skuPartNumber, License (its
 * name) and TotalLicenses. CIPP's ListLicenses answers from a cache it fills in the background, and
 * newer CIPP answers it empty; then they are read from Microsoft Graph's subscribedSkus through CIPP.
 */
function nirogenCippLicenses(array $provider, string $tenant): array
{
    $listed = nirogenCippList($provider, 'ListLicenses', ['tenantFilter' => $tenant]);
    if ($listed['ok'] && $listed['rows']) {
        return $listed;
    }
    $graph = nirogenCippList($provider, 'ListGraphRequest', ['tenantFilter' => $tenant, 'Endpoint' => 'subscribedSkus']);
    if (!$graph['ok']) {
        return $listed['ok'] ? $graph : $listed;
    }
    $rows = [];
    foreach ($graph['rows'] as $sku) {
        $part = (string) ($sku['skuPartNumber'] ?? '');
        $sku['License'] = NIROGEN_CIPP_SKU_NAMES[$part] ?? $part;
        $sku['TotalLicenses'] = intval($sku['prepaidUnits']['enabled'] ?? 0);
        $sku['CountUsed'] = intval($sku['consumedUnits'] ?? 0);
        $rows[] = $sku;
    }
    return ['ok' => true, 'rows' => $rows, 'error' => ''];
}

/** NiroGEN's own tables, made the first time they are needed - prefixed so they can never meet upstream's. */
function nirogenCippTables(): void
{
    global $mysqli;
    static $done = false;
    if ($done) {
        return;
    }
    mysqli_query($mysqli, "CREATE TABLE IF NOT EXISTS nirogen_cipp_users (
        ncu_id int(11) NOT NULL AUTO_INCREMENT,
        ncu_provider_id int(11) NOT NULL,
        ncu_tenant varchar(255) NOT NULL,
        ncu_user_id varchar(100) NOT NULL,
        ncu_contact_id int(11) NOT NULL,
        ncu_upn varchar(255) NOT NULL DEFAULT '',
        ncu_synced text DEFAULT NULL,
        ncu_archived_by_sync tinyint(1) NOT NULL DEFAULT 0,
        ncu_seen_at datetime DEFAULT NULL,
        PRIMARY KEY (ncu_id),
        UNIQUE KEY ncu_user (ncu_provider_id, ncu_tenant, ncu_user_id),
        KEY ncu_contact (ncu_contact_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    mysqli_query($mysqli, "CREATE TABLE IF NOT EXISTS nirogen_cipp_licenses (
        ncl_id int(11) NOT NULL AUTO_INCREMENT,
        ncl_provider_id int(11) NOT NULL,
        ncl_tenant varchar(255) NOT NULL,
        ncl_sku_id varchar(100) NOT NULL,
        ncl_software_id int(11) NOT NULL,
        PRIMARY KEY (ncl_id),
        UNIQUE KEY ncl_sku (ncl_provider_id, ncl_tenant, ncl_sku_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    $done = true;
}

/** Sync every CIPP provider - name => ['ok', 'note']. */
function nirogenCippSyncAll(): array
{
    global $mysqli;
    nirogenCippTables();
    $results = [];
    $sql = mysqli_query($mysqli, "SELECT * FROM rmm_providers WHERE rmm_provider_kind = 'cipp' AND rmm_provider_active = 1");
    while ($provider = mysqli_fetch_assoc($sql)) {
        $results[rmmProviderName($provider)] = nirogenCippSyncProvider($provider);
    }
    return $results;
}

/** One CIPP provider's linked tenants - ['ok', 'note']. */
function nirogenCippSyncProvider(array $provider): array
{
    global $mysqli;
    $provider_id = intval($provider['rmm_provider_id']);
    $notes = [];
    $ok = true;
    $sql = mysqli_query($mysqli, "SELECT rmm_client_remote_id, rmm_client_client_id, rmm_client_name FROM rmm_clients
        WHERE rmm_client_provider_id = $provider_id AND rmm_client_client_id > 0 AND rmm_client_removed_at IS NULL");
    $tenants = 0;
    while ($link = mysqli_fetch_assoc($sql)) {
        $tenants++;
        $result = nirogenCippSyncTenant($provider, (string) $link['rmm_client_remote_id'], intval($link['rmm_client_client_id']));
        $ok = $ok && $result['ok'];
        $notes[] = $link['rmm_client_name'] . ': ' . $result['note'];
    }
    if ($tenants === 0) {
        return ['ok' => true, 'note' => 'No tenants linked to clients yet.'];
    }
    return ['ok' => $ok, 'note' => implode('; ', $notes)];
}

/** One tenant into one ITFlow client - ['ok', 'note', 'counts']. */
function nirogenCippSyncTenant(array $provider, string $tenant, int $client_id): array
{
    $licenses = nirogenCippLicenses($provider, $tenant);
    if (!$licenses['ok']) {
        return ['ok' => false, 'note' => 'licences: ' . $licenses['error'], 'counts' => []];
    }
    $users = nirogenCippList($provider, 'ListUsers', ['tenantFilter' => $tenant]);
    if (!$users['ok']) {
        return ['ok' => false, 'note' => 'users: ' . $users['error'], 'counts' => []];
    }

    $paid = [];
    foreach ($licenses['rows'] as $sku) {
        $sku_id = strtolower((string) ($sku['skuId'] ?? ''));
        if ($sku_id !== '' && !nirogenCippIsFreeSku($sku)) {
            $paid[$sku_id] = $sku;
        }
    }

    // Licensed people: enabled, members, holding a paid SKU
    $people = [];
    foreach ($users['rows'] as $user) {
        if (($user['accountEnabled'] ?? true) === false || strcasecmp((string) ($user['userType'] ?? 'Member'), 'Guest') === 0) {
            continue;
        }
        $skus = [];
        foreach (($user['assignedLicenses'] ?? []) as $assigned) {
            $sku_id = strtolower((string) ($assigned['skuId'] ?? ''));
            if (isset($paid[$sku_id])) {
                $skus[] = $sku_id;
            }
        }
        if ($skus && !empty($user['id'])) {
            $user['_skus'] = $skus;
            $people[(string) $user['id']] = $user;
        }
    }

    $counts = ['added' => 0, 'matched' => 0, 'updated' => 0, 'archived' => 0, 'restored' => 0, 'software' => 0, 'assets' => 0];
    $contact_by_user = nirogenCippSyncContacts($provider, $tenant, $client_id, $people, $counts, $held);
    // A result held back as suspect leaves seats and device owners as they were, too
    if (!$held) {
        nirogenCippSyncLicenses($provider, $tenant, $client_id, $paid, $people, $contact_by_user, $counts);
        nirogenCippSyncAssetOwners($provider, $client_id, $people, $contact_by_user, $counts);
    }

    $note = count($people) . " licensed users - {$counts['added']} added, {$counts['matched']} matched, {$counts['updated']} updated, "
        . "{$counts['archived']} archived, {$counts['restored']} restored; {$counts['software']} licences; {$counts['assets']} devices given their user";
    if ($held) {
        $note .= ". $held";
    }
    return ['ok' => true, 'note' => $note, 'counts' => $counts];
}

/** The ITFlow fields a Microsoft 365 user fills - column => value. */
function nirogenCippContactFields(array $user): array
{
    $email = strtolower(trim((string) ($user['mail'] ?? '')));
    if ($email === '') {
        $email = strtolower(trim((string) ($user['userPrincipalName'] ?? '')));
    }
    $phones = $user['businessPhones'] ?? [];
    return [
        'contact_name' => mb_substr(trim((string) ($user['displayName'] ?? '')) ?: $email, 0, 200),
        'contact_email' => mb_substr($email, 0, 200),
        'contact_title' => mb_substr(trim((string) ($user['jobTitle'] ?? '')), 0, 200),
        'contact_department' => mb_substr(trim((string) ($user['department'] ?? '')), 0, 200),
        'contact_phone' => mb_substr(trim((string) (is_array($phones) ? ($phones[0] ?? '') : $phones)), 0, 200),
        'contact_mobile' => mb_substr(trim((string) ($user['mobilePhone'] ?? '')), 0, 200),
    ];
}

/**
 * Contacts for the licensed people, and archiving for the ones that went - returns Graph user id =>
 * contact id for everyone licensed. $held says why archiving was held back, '' when it wasn't.
 */
function nirogenCippSyncContacts(array $provider, string $tenant, int $client_id, array $people, array &$counts, &$held): array
{
    global $mysqli;
    $held = '';
    $provider_id = intval($provider['rmm_provider_id']);
    $tenant_sql = escapeSql($tenant);
    $now = date('Y-m-d H:i:s');

    $tracked = [];
    $sql = mysqli_query($mysqli, "SELECT nirogen_cipp_users.*, contact_id, contact_archived_at, contact_client_id FROM nirogen_cipp_users
        LEFT JOIN contacts ON contact_id = ncu_contact_id WHERE ncu_provider_id = $provider_id AND ncu_tenant = '$tenant_sql'");
    while ($row = mysqli_fetch_assoc($sql)) {
        $tracked[$row['ncu_user_id']] = $row;
    }

    $contact_by_user = [];
    foreach ($people as $user_id => $user) {
        $fields = nirogenCippContactFields($user);
        $row = $tracked[$user_id] ?? null;
        $contact_id = 0;

        // The contact this user already has, if it is still there and still this client's
        if ($row && intval($row['contact_id']) > 0 && intval($row['contact_client_id']) === $client_id) {
            $contact_id = intval($row['contact_id']);
            $contact = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT * FROM contacts WHERE contact_id = $contact_id"));
            $synced = json_decode((string) $row['ncu_synced'], true) ?: [];
            $set = [];
            foreach ($fields as $column => $value) {
                // Follows Microsoft 365 until changed by hand; a blank never blanks a field
                if ($value !== '' && (string) $contact[$column] !== $value && (string) $contact[$column] === (string) ($synced[$column] ?? '')) {
                    $set[] = "$column = '" . escapeSql($value) . "'";
                    $synced[$column] = $value;
                }
            }
            if ($contact['contact_archived_at'] !== null && intval($row['ncu_archived_by_sync']) === 1) {
                $set[] = 'contact_archived_at = NULL';
                $counts['restored']++;
                logAudit('Contact', 'Unarchive', 'Microsoft 365 sync restored contact ' . $fields['contact_name'] . ' - licensed again in ' . $tenant, $client_id, $contact_id);
            }
            if ($set) {
                mysqli_query($mysqli, 'UPDATE contacts SET ' . implode(', ', $set) . " WHERE contact_id = $contact_id");
                $counts['updated']++;
                triggerCustomAction('contact_update', $contact_id);
            }
            mysqli_query($mysqli, "UPDATE nirogen_cipp_users SET ncu_synced = '" . escapeSql(json_encode($synced)) . "', ncu_archived_by_sync = 0,
                ncu_upn = '" . escapeSql(strtolower((string) ($user['userPrincipalName'] ?? ''))) . "', ncu_seen_at = '$now' WHERE ncu_id = " . intval($row['ncu_id']));
            $contact_by_user[$user_id] = $contact_id;
            continue;
        }

        // A contact already on the client with this email - taken over, only its empty fields filled
        $email_sql = escapeSql($fields['contact_email']);
        $match = $fields['contact_email'] === '' ? null : mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT * FROM contacts
            WHERE contact_client_id = $client_id AND LOWER(contact_email) = '$email_sql' ORDER BY contact_archived_at IS NULL DESC, contact_id LIMIT 1"));
        $synced = [];
        if ($match) {
            $contact_id = intval($match['contact_id']);
            $set = [];
            foreach ($fields as $column => $value) {
                if ($value !== '' && trim((string) $match[$column]) === '') {
                    $set[] = "$column = '" . escapeSql($value) . "'";
                }
                // What it holds now counts as synced when it agrees with Microsoft 365
                if ($value !== '' && (trim((string) $match[$column]) === '' || (string) $match[$column] === $value)) {
                    $synced[$column] = $value;
                }
            }
            if ($set) {
                mysqli_query($mysqli, 'UPDATE contacts SET ' . implode(', ', $set) . " WHERE contact_id = $contact_id");
            }
            $counts['matched']++;
        } else {
            $columns = [];
            foreach ($fields as $column => $value) {
                $columns[] = "$column = '" . escapeSql($value) . "'";
                if ($value !== '') {
                    $synced[$column] = $value;
                }
            }
            $note = escapeSql('Brought in from Microsoft 365 (' . $tenant . ') by the CIPP sync.');
            mysqli_query($mysqli, 'INSERT INTO contacts SET ' . implode(', ', $columns) . ", contact_notes = '$note', contact_client_id = $client_id");
            $contact_id = intval(mysqli_insert_id($mysqli));
            $counts['added']++;
            logAudit('Contact', 'Create', 'Microsoft 365 sync added contact ' . $fields['contact_name'] . ' from ' . $tenant, $client_id, $contact_id);
            triggerCustomAction('contact_create', $contact_id);
        }

        mysqli_query($mysqli, "INSERT INTO nirogen_cipp_users SET ncu_provider_id = $provider_id, ncu_tenant = '$tenant_sql', ncu_user_id = '" . escapeSql($user_id) . "',
            ncu_contact_id = $contact_id, ncu_upn = '" . escapeSql(strtolower((string) ($user['userPrincipalName'] ?? ''))) . "', ncu_synced = '" . escapeSql(json_encode($synced)) . "', ncu_seen_at = '$now'
            ON DUPLICATE KEY UPDATE ncu_contact_id = $contact_id, ncu_synced = VALUES(ncu_synced), ncu_archived_by_sync = 0, ncu_seen_at = '$now'");
        $contact_by_user[$user_id] = $contact_id;
    }

    // The ones that went: tracked, still this client's and not archived, no longer licensed
    $gone = [];
    $active = 0;
    foreach ($tracked as $user_id => $row) {
        if (intval($row['contact_id']) > 0 && intval($row['contact_client_id']) === $client_id && $row['contact_archived_at'] === null) {
            $active++;
            if (!isset($people[$user_id])) {
                $gone[] = $row;
            }
        }
    }
    // No licensed users at all from a tenant that had some is CIPP or its access, not everyone leaving
    if ($gone && !$people) {
        $held = "CIPP returned no licensed users for this tenant - nothing archived, in case it is CIPP or its access. Check the tenant in CIPP";
        return $contact_by_user;
    }
    if (count($gone) >= NIROGEN_CIPP_GONE_AT_ONCE && count($gone) * 2 >= $active) {
        $held = count($gone) . " of $active synced contacts are no longer licensed at once - not archived, in case it is CIPP or its access rather than leavers. Check the tenant, then archive by hand if they really left";
        return $contact_by_user;
    }
    foreach ($gone as $row) {
        $contact_id = intval($row['contact_id']);
        $name = (string) getFieldById('contacts', $contact_id, 'contact_name');
        $note = escapeSql("\n" . date('Y-m-d') . ': archived by the CIPP sync - their Microsoft 365 account is disabled, unlicensed or deleted.');
        mysqli_query($mysqli, "UPDATE contacts SET contact_archived_at = '$now', contact_notes = CONCAT(IFNULL(contact_notes, ''), '$note') WHERE contact_id = $contact_id");
        mysqli_query($mysqli, 'UPDATE nirogen_cipp_users SET ncu_archived_by_sync = 1 WHERE ncu_id = ' . intval($row['ncu_id']));
        // Their Microsoft 365 licence seats go with them
        mysqli_query($mysqli, "DELETE software_contacts FROM software_contacts JOIN nirogen_cipp_licenses ON ncl_software_id = software_contacts.software_id
            WHERE software_contacts.contact_id = $contact_id AND ncl_provider_id = $provider_id AND ncl_tenant = '$tenant_sql'");
        logAudit('Contact', 'Archive', "Microsoft 365 sync archived contact $name - no longer licensed in $tenant", $client_id, $contact_id);
        $counts['archived']++;
    }
    return $contact_by_user;
}

/** Each paid licence as software on the client, its seats held by the contacts assigned it. */
function nirogenCippSyncLicenses(array $provider, string $tenant, int $client_id, array $paid, array $people, array $contact_by_user, array &$counts): void
{
    global $mysqli;
    $provider_id = intval($provider['rmm_provider_id']);
    $tenant_sql = escapeSql($tenant);

    foreach ($paid as $sku_id => $sku) {
        $name = mb_substr(trim((string) ($sku['License'] ?? '')) ?: (string) ($sku['skuPartNumber'] ?? $sku_id), 0, 200);
        $seats = intval($sku['TotalLicenses'] ?? 0);
        $sku_sql = escapeSql($sku_id);

        $tracked = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT ncl_software_id FROM nirogen_cipp_licenses JOIN software ON software_id = ncl_software_id
            WHERE ncl_provider_id = $provider_id AND ncl_tenant = '$tenant_sql' AND ncl_sku_id = '$sku_sql' AND software_client_id = $client_id"));
        $software_id = intval($tracked['ncl_software_id'] ?? 0);
        if (!$software_id) {
            $same = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT software_id FROM software WHERE software_client_id = $client_id
                AND software_archived_at IS NULL AND software_name = '" . escapeSql($name) . "' LIMIT 1"));
            $software_id = intval($same['software_id'] ?? 0);
        }
        if (!$software_id) {
            mysqli_query($mysqli, "INSERT INTO software SET software_name = '" . escapeSql($name) . "', software_type = 'SaaS', software_license_type = 'Subscription',
                software_description = '" . escapeSql('Microsoft 365 licence ' . ($sku['skuPartNumber'] ?? '')) . "', software_seats = $seats,
                software_notes = '" . escapeSql("Kept up to date from Microsoft 365 ($tenant) by the CIPP sync.") . "', software_client_id = $client_id");
            $software_id = intval(mysqli_insert_id($mysqli));
            logAudit('Software', 'Create', "Microsoft 365 sync added licence $name from $tenant", $client_id, $software_id);
        } else {
            mysqli_query($mysqli, "UPDATE software SET software_seats = $seats WHERE software_id = $software_id");
        }
        mysqli_query($mysqli, "INSERT INTO nirogen_cipp_licenses SET ncl_provider_id = $provider_id, ncl_tenant = '$tenant_sql', ncl_sku_id = '$sku_sql', ncl_software_id = $software_id
            ON DUPLICATE KEY UPDATE ncl_software_id = $software_id");

        // Contact seats follow Microsoft 365; asset seats someone gave it stay as they are
        $holders = [];
        foreach ($people as $user_id => $user) {
            if (in_array($sku_id, $user['_skus'], true) && isset($contact_by_user[$user_id])) {
                $holders[] = $contact_by_user[$user_id];
            }
        }
        $assets = [];
        $sql = mysqli_query($mysqli, "SELECT asset_id FROM software_assets WHERE software_id = $software_id");
        while ($row = mysqli_fetch_row($sql)) {
            $assets[] = intval($row[0]);
        }
        softwareSyncSeats($software_id, $client_id, $assets, $holders);
        $counts['software']++;
    }
}

/** Each Intune device's primary user as its asset's assigned contact. */
function nirogenCippSyncAssetOwners(array $provider, int $client_id, array $people, array $contact_by_user, array &$counts): void
{
    global $mysqli;
    $provider_id = intval($provider['rmm_provider_id']);

    $by_name = [];
    foreach ($people as $user_id => $user) {
        if (!isset($contact_by_user[$user_id])) {
            continue;
        }
        foreach (['userPrincipalName', 'mail'] as $field) {
            $name = strtolower(trim((string) ($user[$field] ?? '')));
            if ($name !== '') {
                $by_name[$name] = $contact_by_user[$user_id];
            }
        }
    }
    // Contacts this sync manages - an asset assigned to one of them may be moved to another
    $managed = [];
    $sql = mysqli_query($mysqli, "SELECT DISTINCT ncu_contact_id FROM nirogen_cipp_users WHERE ncu_provider_id = $provider_id");
    while ($row = mysqli_fetch_row($sql)) {
        $managed[intval($row[0])] = true;
    }

    $sql = mysqli_query($mysqli, "SELECT rmm_device_asset_id, rmm_device_logged_user, asset_contact_id FROM rmm_devices
        JOIN assets ON asset_id = rmm_device_asset_id AND asset_client_id = $client_id
        WHERE rmm_device_provider_id = $provider_id AND rmm_device_client_id = $client_id AND rmm_device_removed_at IS NULL");
    while ($row = mysqli_fetch_assoc($sql)) {
        $contact_id = $by_name[strtolower(trim((string) $row['rmm_device_logged_user']))] ?? 0;
        $current = intval($row['asset_contact_id']);
        if ($contact_id && $current !== $contact_id && ($current === 0 || isset($managed[$current]))) {
            mysqli_query($mysqli, "UPDATE assets SET asset_contact_id = $contact_id WHERE asset_id = " . intval($row['rmm_device_asset_id']));
            $counts['assets']++;
        }
    }
}
