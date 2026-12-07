<?php

/*
 * NiroGEN DEV mock - stands in for Microsoft sign-in and CIPP's API, with a made-up tenant.
 * Used only by the local Docker stack (nirogen/deploy/docker-compose.yml). No real data.
 *
 * Scenario (/tmp/nirogen_scenario in this container, set by dev-test.sh):
 *   1  first sync: 2 licensed users; a shared mailbox, guest, disabled user and free-licence user to skip
 *   2  changes: Alice promoted, Bob loses his licence (leaver), Erin hired
 *   3  CIPP returns no users (access problem) - nothing must be archived
 */

header('Content-Type: application/json');
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$scenario = trim((string) @file_get_contents('/tmp/nirogen_scenario')) ?: '1';

// Microsoft sign-in: client credentials
if (preg_match('#^/login/[^/]+/oauth2/v2\.0/token$#', $path)) {
    if (($_POST['client_secret'] ?? '') !== 'dev-secret' || ($_POST['grant_type'] ?? '') !== 'client_credentials') {
        http_response_code(401);
        echo '{"error":"invalid_client"}';
        return;
    }
    echo json_encode(['access_token' => 'DEV-' . ($_POST['client_id'] ?? ''), 'expires_in' => 3600]);
    return;
}
if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer DEV-dev-client') {
    http_response_code(401);
    echo '{}';
    return;
}

$E3 = 'sku-e3';
$BP = 'sku-bp';
$FREE = 'sku-flow-free';
$user = function ($id, $name, $mail, $skus, $title = '', $enabled = true, $type = 'Member', $mobile = '') {
    return ['id' => $id, 'displayName' => $name, 'userPrincipalName' => $mail, 'mail' => $mail, 'jobTitle' => $title,
        'department' => 'Operations', 'mobilePhone' => $mobile, 'businessPhones' => ['905-555-0100'], 'accountEnabled' => $enabled,
        'userType' => $type, 'assignedLicenses' => array_map(fn ($s) => ['skuId' => $s], $skus)];
};
$users = [
    '1' => [
        $user('u-alice', 'Alice Able', 'alice@contoso.example', [$E3], 'Analyst'),
        $user('u-bob', 'Bob Baker', 'bob@contoso.example', [$BP], 'Manager'),
        $user('u-desk', 'Front Desk', 'frontdesk@contoso.example', []),
        $user('u-gary', 'Guest Gary', 'gary@partner.example', [$E3], '', true, 'Guest'),
        $user('u-carol', 'Carol Cole', 'carol@contoso.example', [$E3], '', false),
        $user('u-fred', 'Fred Free', 'fred@contoso.example', [$FREE]),
    ],
    '2' => [
        $user('u-alice', 'Alice Able', 'alice@contoso.example', [$E3], 'Senior Analyst', true, 'Member', '416-555-0199'),
        $user('u-bob', 'Bob Baker', 'bob@contoso.example', []),
        $user('u-erin', 'Erin East', 'erin@contoso.example', [$E3, $BP], 'Technician'),
    ],
    '3' => [],
];
$licenses = [
    ['License' => 'Microsoft 365 E3', 'skuId' => $E3, 'skuPartNumber' => 'SPE_E3', 'TotalLicenses' => 5, 'CountUsed' => 2],
    ['License' => 'Microsoft 365 Business Premium', 'skuId' => $BP, 'skuPartNumber' => 'SPB', 'TotalLicenses' => 3, 'CountUsed' => 1],
    ['License' => 'Power Automate Free', 'skuId' => $FREE, 'skuPartNumber' => 'FLOW_FREE', 'TotalLicenses' => 10000, 'CountUsed' => 1],
];
$devices = [
    ['id' => 'dev-1', 'deviceName' => 'CON-LT-ALICE', 'operatingSystem' => 'Windows', 'osVersion' => '10.0.26100', 'manufacturer' => 'Dell',
        'model' => 'Latitude 5450', 'serialNumber' => 'DEVSN001', 'userPrincipalName' => 'alice@contoso.example',
        'lastSyncDateTime' => gmdate('c'), 'complianceState' => 'compliant', 'managedDeviceOwnerType' => 'company'],
    ['id' => 'dev-2', 'deviceName' => 'CON-LT-BOB', 'operatingSystem' => 'Windows', 'osVersion' => '10.0.22631', 'manufacturer' => 'Lenovo',
        'model' => 'ThinkPad T14', 'serialNumber' => 'DEVSN002', 'userPrincipalName' => 'bob@contoso.example',
        'lastSyncDateTime' => gmdate('c', time() - 3 * 86400), 'complianceState' => 'noncompliant', 'managedDeviceOwnerType' => 'company'],
];

$endpoint = basename($path);
if ($endpoint === 'ListTenants') {
    echo json_encode([['defaultDomainName' => 'AllTenants'], ['defaultDomainName' => 'contoso.onmicrosoft.com', 'displayName' => 'Contoso (DEV mock)']]);
    return;
}
if (($_GET['tenantFilter'] ?? '') !== 'contoso.onmicrosoft.com') {
    http_response_code(400);
    echo '{"error":"unknown tenant"}';
    return;
}
switch ($endpoint) {
    case 'ListUsers':
        echo json_encode(['Results' => $users[$scenario] ?? []]);   // the wrapped form newer CIPP uses
        return;
    case 'ListLicenses':
        echo json_encode($licenses);                                  // the bare-list form
        return;
    case 'ListDevices':
        echo json_encode($devices);
        return;
}
http_response_code(404);
echo '{}';
