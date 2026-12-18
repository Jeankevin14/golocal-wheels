<?php
/* GoLocal Wheels – online checks through Cashfree Secure ID:
   driving licence (number + date of birth), DigiLocker (rider shares the licence), vehicle RC (number plate).
   Switched off until CASHFREE_CLIENT_ID and CASHFREE_CLIENT_SECRET are set in app/.env.
   Every call costs money, so each one is written to verify_log and limited per rider / bike per day. */
defined('GLW') or exit;

const VERIFY_DAILY_LIMIT = 3;   // paid checks per rider (or per bike) per day

function verify_enabled(): bool {
    return env('CASHFREE_CLIENT_ID', '') !== '' && env('CASHFREE_CLIENT_SECRET', '') !== '';
}

function cf_base(): string {
    if ($u = env('CASHFREE_BASE_URL', '')) return rtrim($u, '/');   // only for automatic tests
    return env('CASHFREE_ENV', 'sandbox') === 'production'
        ? 'https://api.cashfree.com/verification' : 'https://sandbox.cashfree.com/verification';
}

/** Call Cashfree. Returns [HTTP code, answer as array]. Code 0 = could not reach it. */
function cf_call(string $method, string $path, ?array $body = null): array {
    if (!verify_enabled()) return [0, ['message' => 'Online checks are switched off.']];
    $headers = ['x-client-id: ' . env('CASHFREE_CLIENT_ID'), 'x-client-secret: ' . env('CASHFREE_CLIENT_SECRET'), 'Accept: application/json'];
    $ch = curl_init(cf_base() . $path);
    $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_CUSTOMREQUEST => $method];
    if ($body !== null) { $headers[] = 'Content-Type: application/json'; $opts[CURLOPT_POSTFIELDS] = json_encode($body); }
    $opts[CURLOPT_HTTPHEADER] = $headers;
    curl_setopt_array($ch, $opts);
    if ($ca = env('CURL_CA_BUNDLE')) curl_setopt($ch, CURLOPT_CAINFO, $ca);
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($raw === false) { error_log('GLW cashfree ' . $path . ': ' . $err); return [0, ['message' => 'Could not reach the checking service.']]; }
    if ($code >= 400) error_log("GLW cashfree $path: HTTP $code " . mb_substr((string)$raw, 0, 300));
    $j = json_decode((string)$raw, true);
    return [$code, is_array($j) ? $j : []];
}

/** A new request ID for Cashfree (max 50 characters: letters, digits, - . _). */
function cf_id(string $kind, int $id): string { return 'GLW-' . $kind . '-' . $id . '-' . bin2hex(random_bytes(4)); }

function verify_log(PDO $db, string $kind, string $ref, int $target, string $result): void {
    $db->prepare('INSERT INTO verify_log (kind, ref, target_id, result) VALUES (?,?,?,?)')->execute([$kind, $ref, $target, mb_substr($result, 0, 30)]);
}

function verify_used_today(PDO $db, string $kind, int $target): int {
    $q = $db->prepare('SELECT COUNT(*) FROM verify_log WHERE kind=? AND target_id=? AND created_at >= CURDATE()');
    $q->execute([$kind, $target]);
    return (int)$q->fetchColumn();
}

function clean_licence(string $s): string { return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $s)); }
function clean_plate(string $s): string { return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $s)); }

/** True if a date written by the government (2030-05-01, 01-05-2030, 01/05/2030) is already past. Unknown formats count as not past. */
function date_is_past(string $d): bool {
    $d = trim($d);
    if ($d === '') return false;
    if (preg_match('/^(\d{2})[-\/](\d{2})[-\/](\d{4})$/', $d, $m)) $d = "$m[3]-$m[2]-$m[1]";
    $t = strtotime($d);
    return $t !== false && $t < strtotime('today');
}

/** Mark a rider verified by an online check. */
function rider_mark_verified(PDO $db, int $riderId, string $method, string $dl, string $name, string $expiry, ?string $dob): void {
    $db->prepare("UPDATE riders SET status='verified', verify_method=?, licence_no=?, dl_name=?, dl_expiry=?, dob=COALESCE(?, dob), verified_at=NOW(), verified_by=NULL WHERE id=?")
       ->execute([$method, mb_substr($dl, 0, 20), mb_substr($name, 0, 100), mb_substr($expiry, 0, 20), $dob, $riderId]);
}

/** Licence number + date of birth (YYYY-MM-DD). Returns ['ok', 'valid', 'name', 'expiry', 'error']. */
function check_licence(PDO $db, int $riderId, string $dl, string $dob): array {
    if (verify_used_today($db, 'licence', $riderId) >= VERIFY_DAILY_LIMIT) return ['ok' => false, 'valid' => false, 'error' => 'Too many licence checks today for this rider.'];
    $ref = cf_id('dl', $riderId);
    [$code, $j] = cf_call('POST', '/driving-license', ['verification_id' => $ref, 'dl_number' => $dl, 'dob' => $dob]);
    $status = strtoupper((string)($j['status'] ?? ''));
    verify_log($db, 'licence', $ref, $riderId, $code === 200 ? $status : 'ERROR ' . $code);
    if ($code !== 200 || !in_array($status, ['VALID', 'INVALID'], true)) return ['ok' => false, 'valid' => false, 'error' => (string)($j['message'] ?? 'The check did not work. Please try again later.')];
    $expiry = (string)($j['dl_validity']['non_transport']['to'] ?? '');
    $valid = $status === 'VALID' && !date_is_past($expiry);
    return ['ok' => true, 'valid' => $valid, 'name' => (string)($j['details_of_driving_licence']['name'] ?? ''), 'expiry' => $expiry,
            'error' => $valid ? '' : ($status === 'VALID' ? 'This licence has expired.' : 'Licence number and date of birth do not match government records.')];
}

/** Start DigiLocker: returns ['ok', 'url', 'error']. The rider logs in to DigiLocker and agrees to share the licence. */
function digilocker_start(PDO $db, int $riderId, string $redirect): array {
    if (verify_used_today($db, 'digilocker', $riderId) >= VERIFY_DAILY_LIMIT * 2) return ['ok' => false, 'error' => 'Too many tries today. Please try again tomorrow.'];
    $ref = cf_id('dg', $riderId);
    [$code, $j] = cf_call('POST', '/digilocker', ['verification_id' => $ref, 'document_requested' => ['DRIVING_LICENSE'], 'redirect_url' => $redirect, 'user_flow' => 'signup']);
    verify_log($db, 'digilocker', $ref, $riderId, $code === 200 ? 'LINK' : 'ERROR ' . $code);
    if ($code !== 200 || empty($j['url'])) return ['ok' => false, 'error' => 'DigiLocker is not available right now. Please try again later.'];
    $db->prepare('UPDATE riders SET dg_ref=? WHERE id=?')->execute([$ref, $riderId]);
    return ['ok' => true, 'url' => (string)$j['url']];
}

/** After DigiLocker: read the shared licence. Returns ['ok', 'state', 'dl', 'name', 'dob', 'expiry']. */
function digilocker_finish(PDO $db, int $riderId, string $ref): array {
    if ($ref === '') return ['ok' => false, 'state' => 'not_started'];
    [$code, $j] = cf_call('GET', '/digilocker?verification_id=' . rawurlencode($ref));
    $state = strtoupper((string)($j['status'] ?? ''));
    if ($code !== 200 || $state !== 'AUTHENTICATED') return ['ok' => false, 'state' => $state === '' ? 'error' : strtolower($state)];
    [$code, $d] = cf_call('GET', '/digilocker/document/DRIVING_LICENSE?verification_id=' . rawurlencode($ref));
    $dl = clean_licence((string)($d['dl_number'] ?? ''));
    verify_log($db, 'digilocker', $ref, $riderId, $code === 200 && $dl !== '' ? 'LICENCE' : 'NO LICENCE ' . $code);
    if ($code !== 200 || $dl === '') return ['ok' => false, 'state' => 'no_licence'];
    $expiry = (string)($d['expiry_date'] ?? '');
    if (date_is_past($expiry)) return ['ok' => false, 'state' => 'expired'];
    $dob = (string)($d['dob'] ?? '');
    if (preg_match('/^(\d{2})[-\/](\d{2})[-\/](\d{4})$/', $dob, $m)) $dob = "$m[3]-$m[2]-$m[1]";
    return ['ok' => true, 'state' => 'done', 'dl' => $dl, 'name' => (string)($d['name'] ?? ''), 'expiry' => $expiry,
            'dob' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $dob) ? $dob : null];
}

/** Check a number plate (vehicle RC). Saves the result in bike_papers. Returns ['ok', 'result', 'error']. */
function check_plate(PDO $db, int $paperId): array {
    $q = $db->prepare('SELECT * FROM bike_papers WHERE id=?'); $q->execute([$paperId]); $p = $q->fetch();
    if (!$p) return ['ok' => false, 'error' => 'Number plate not found.'];
    if (verify_used_today($db, 'rc', $paperId) >= VERIFY_DAILY_LIMIT) return ['ok' => false, 'error' => 'This plate was already checked 3 times today.'];
    $ref = cf_id('rc', $paperId);
    [$code, $j] = cf_call('POST', '/vehicle-rc', ['verification_id' => $ref, 'vehicle_number' => $p['reg_no']]);
    $status = strtoupper((string)($j['status'] ?? ''));
    verify_log($db, 'rc', $ref, $paperId, $code === 200 ? $status : 'ERROR ' . $code);
    if ($code !== 200 || !in_array($status, ['VALID', 'INVALID'], true)) return ['ok' => false, 'error' => (string)($j['message'] ?? 'The check did not work. Please try again later.')];
    $black = trim((string)($j['blacklist_status'] ?? ''));
    if (!empty($j['blacklist_details'])) $black .= ' ' . (is_string($j['blacklist_details']) ? $j['blacklist_details'] : json_encode($j['blacklist_details']));
    $black = trim($black);
    $isBlack = $black !== '' && !in_array(strtoupper($black), ['NA', 'N/A', 'NONE', 'NO', 'NULL', '-'], true);
    $rcStatus = strtoupper((string)($j['rc_status'] ?? ''));
    $insurance = (string)($j['vehicle_insurance_upto'] ?? '');
    $result = $status !== 'VALID' ? 'not_found'
        : (($isBlack || ($rcStatus !== '' && $rcStatus !== 'ACTIVE') || date_is_past($insurance)) ? 'problem' : 'ok');
    $model = trim(($j['vehicle_manufacturer_name'] ?? '') . ' ' . ($j['model'] ?? ''));
    $db->prepare('UPDATE bike_papers SET result=?, owner=?, model=?, rc_status=?, insurance_upto=?, blacklist=?, checked_at=NOW() WHERE id=?')
       ->execute([$result, mb_substr((string)($j['owner'] ?? ''), 0, 100), mb_substr($model, 0, 120), mb_substr($rcStatus, 0, 30), mb_substr($insurance, 0, 20), $isBlack ? mb_substr($black, 0, 255) : '', $paperId]);
    return ['ok' => true, 'result' => $result];
}
