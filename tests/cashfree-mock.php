<?php
/* Pretend Cashfree Secure ID for automatic tests only (never used on the real site).
   Run: php -S 127.0.0.1:8001 tests/cashfree-mock.php  and set CASHFREE_BASE_URL=http://127.0.0.1:8001
   Answers have the same fields as the real Cashfree API. */
header('Content-Type: application/json');
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$in = json_decode(file_get_contents('php://input'), true) ?: [];
$say = function (int $code, array $body) { http_response_code($code); echo json_encode($body); exit; };
if (($_SERVER['HTTP_X_CLIENT_ID'] ?? '') === '' || ($_SERVER['HTTP_X_CLIENT_SECRET'] ?? '') === '') $say(401, ['message' => 'x-client-id is missing in the request.']);
$vid = $in['verification_id'] ?? ($_GET['verification_id'] ?? '');

if ($path === '/driving-license') {
    $good = ($in['dl_number'] ?? '') === 'TN0120201234567' && ($in['dob'] ?? '') === '1995-05-15';
    $say(200, $good
        ? ['verification_id' => $vid, 'reference_id' => 1, 'status' => 'VALID', 'dl_number' => $in['dl_number'], 'dob' => $in['dob'],
           'dl_validity' => ['non_transport' => ['from' => '2015-05-15', 'to' => '2040-05-14'], 'transport' => ['from' => null, 'to' => null]],
           'details_of_driving_licence' => ['name' => 'SMOKE TEST RIDER', 'status' => 'ACTIVE']]
        : ['verification_id' => $vid, 'reference_id' => 2, 'status' => 'INVALID', 'dl_number' => null, 'dob' => null]);
}
if ($path === '/vehicle-rc') {
    $n = $in['vehicle_number'] ?? '';
    if ($n === 'PY01AB1234') $say(200, ['verification_id' => $vid, 'status' => 'VALID', 'reg_no' => $n, 'owner' => 'SMOKE OWNER', 'rc_status' => 'ACTIVE',
        'vehicle_manufacturer_name' => 'HONDA', 'model' => 'ACTIVA 6G', 'vehicle_insurance_upto' => '14/12/2035', 'blacklist_status' => 'NA', 'blacklist_details' => null]);
    if ($n === 'PY01ZZ9999') $say(200, ['verification_id' => $vid, 'status' => 'VALID', 'reg_no' => $n, 'owner' => 'SOMEONE ELSE', 'rc_status' => 'ACTIVE',
        'vehicle_manufacturer_name' => 'TVS', 'model' => 'JUPITER', 'vehicle_insurance_upto' => '01/01/2035', 'blacklist_status' => 'BLACKLISTED', 'blacklist_details' => 'Theft case FIR 12/2026']);
    $say(200, ['verification_id' => $vid, 'status' => 'INVALID', 'reg_no' => null]);
}
if ($path === '/digilocker' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $say(200, ['verification_id' => $vid, 'reference_id' => 3, 'url' => 'https://verification-test.cashfree.com/dgl/smoke', 'status' => 'PENDING',
        'document_requested' => $in['document_requested'] ?? [], 'redirect_url' => $in['redirect_url'] ?? '']);
}
if ($path === '/digilocker') $say(200, ['verification_id' => $vid, 'reference_id' => 3, 'status' => 'AUTHENTICATED', 'document_requested' => ['DRIVING_LICENSE'], 'user_details' => ['mobile' => '9999999999']]);
if ($path === '/digilocker/document/DRIVING_LICENSE') $say(200, ['verification_id' => $vid, 'reference_id' => 3, 'status' => 'SUCCESS',
    'dl_number' => 'KA01 20200000001', 'name' => 'DIGI LOCKER RIDER', 'dob' => '01-01-1990', 'issue_date' => '2020-01-01', 'expiry_date' => '2041-01-01']);
$say(404, ['message' => 'Not found']);
