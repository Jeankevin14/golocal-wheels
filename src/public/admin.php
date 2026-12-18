<?php
/* GoLocal Wheels – ADMIN PANEL (golocalwheels.com/admin.php) */
define('GLW', 1);
$glwApp = require __DIR__ . '/_app_path.php';
require $glwApp . '/lib/db.php';
require $glwApp . '/lib/booking.php';
require $glwApp . '/lib/messages.php';
require $glwApp . '/lib/verify.php';

header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-LiteSpeed-Cache-Control: no-cache');
// keep admin sessions in a private folder next to public_html (more reliable on shared hosting)
$sp = GLW_APP . '/sessions';
if (!is_dir($sp)) @mkdir($sp, 0700, true);
if (is_dir($sp) && is_writable($sp)) session_save_path($sp);

session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => !empty($_SERVER['HTTPS']), 'httponly' => true, 'samesite' => 'Lax']);
session_name('glw_admin');
session_start();

if (!config_ready()) { exit('Setup is not finished. Create app/.env (see .env.example) and run the migrations first.'); }
$db = db();

if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
$CSRF = $_SESSION['csrf'];
function check_csrf(): void { if (!hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'] ?? '')) { $_SESSION['flash'] = '!Your session expired. Please try again.'; header('Location: admin.php'); exit; } }
const PG_STATUSES = ['to_contact' => 'To contact', 'interested' => 'Interested', 'partner' => 'Partner ✓', 'not_interested' => 'Not interested'];
function go(string $q = '', string $flash = ''): void { if ($flash) $_SESSION['flash'] = $flash; header('Location: admin.php' . ($q ? '?' . $q : '')); exit; }

/* ---------------- login / logout ---------------- */
$view = $_GET['view'] ?? 'dashboard';
if (($_GET['do'] ?? '') === 'logout') { $_SESSION = []; session_destroy(); go(); }

if (empty($_SESSION['admin_id'])) {
    $err = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        check_csrf();
        $_SESSION['tries'] = ($_SESSION['tries'] ?? 0) + 1;
        if ($_SESSION['tries'] > 8) { sleep(3); }
        $q = $db->prepare('SELECT id, pass_hash FROM admins WHERE username=?');
        $q->execute([trim($_POST['username'] ?? '')]);
        $a = $q->fetch();
        if ($a && password_verify($_POST['password'] ?? '', $a['pass_hash'])) {
            session_regenerate_id(true);
            $_SESSION['admin_id'] = (int)$a['id']; $_SESSION['tries'] = 0;
            $_SESSION['csrf'] = bin2hex(random_bytes(16));
            go();
        }
        usleep(700000);
        $err = 'Wrong username or password.';
    }
    $flash = $_SESSION['flash'] ?? ''; unset($_SESSION['flash']);
    if (!$err && $flash) $err = ltrim($flash, '!');
    page_head('Admin login'); ?>
    <div class="login"><div class="login-brand"><img src="/icons/apple-touch-icon.png" alt="" width="64" height="64"><div><h1><span class="go">GoLocal</span> <span class="wh">Wheels</span></h1><p class="muted">Admin Dashboard</p></div></div>
    <p class="login-hint">Log in to manage bookings, shops and WhatsApp messages.</p>
    <?php if ($err): ?><div class="flash bad"><?= h($err) ?></div><?php endif; ?>
    <form method="post"><input type="hidden" name="csrf" value="<?= h($CSRF) ?>">
    <label>Username</label><input name="username" required autocomplete="username">
    <label>Password</label><input type="password" name="password" required autocomplete="current-password">
    <button class="btn">Log in</button></form></div>
    <?php page_foot(); exit;
}

/* ---------------- actions (POST) ---------------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $act = $_POST['act'] ?? '';
    $id = (int)($_POST['id'] ?? 0);

    if ($act === 'booking_status' && isset(BOOKING_STATUSES[$_POST['status'] ?? ''])) {
        $q = $db->prepare('SELECT b.status, b.bike_id, b.pickup_date, b.days, k.qty FROM bookings b LEFT JOIN bikes k ON k.id=b.bike_id WHERE b.id=?');
        $q->execute([$id]); $old = $q->fetch();
        // bringing back a cancelled or refused booking must not double-book the bike
        if ($old && $old['qty'] !== null && in_array($_POST['status'], HOLDING_STATUSES, true) && !in_array($old['status'], HOLDING_STATUSES, true)
            && bike_free_units($db, (int)$old['bike_id'], (int)$old['qty'], $old['pickup_date'], (int)$old['days'], $id) < 1) {
            go('view=bookings&f=' . urlencode($_GET['f'] ?? ''), '!This bike is already booked on those days, so this booking cannot be made active again.');
        }
        $db->prepare('UPDATE bookings SET status=?, admin_note=? WHERE id=?')->execute([$_POST['status'], mb_substr(trim($_POST['note'] ?? ''), 0, 255), $id]);
        go('view=bookings&f=' . urlencode($_GET['f'] ?? ''), 'Booking updated.');
    }
    if ($act === 'shop_status' && in_array($_POST['status'] ?? '', ['approved', 'hidden', 'pending'], true)) {
        if ($_POST['status'] === 'approved') {
            $q = $db->prepare('SELECT verified_at, is_sample FROM shops WHERE id=?'); $q->execute([$id]); $s = $q->fetch();
            if (!$s || (!$s['verified_at'] && !$s['is_sample'])) go('view=shop&id=' . $id . '#calls', '!Contact the shop first (call or WhatsApp), then write a note below and tick “Approve”.');
        }
        $db->prepare('UPDATE shops SET status=? WHERE id=?')->execute([$_POST['status'], $id]);
        go('view=shops', 'Shop updated.');
    }
    if ($act === 'comment') {
        $note = mb_substr(trim($_POST['note'] ?? ''), 0, 2000);
        $approve = !empty($_POST['approve']);
        if (mb_strlen($note) < 3) go('view=shop&id=' . $id . '#calls', '!Please write a note about what the shop said.');
        if ($approve) {
            $q = $db->prepare('SELECT COUNT(*) FROM bikes WHERE shop_id=?'); $q->execute([$id]);
            if ((int)$q->fetchColumn() === 0) { $_SESSION['note_draft'] = $note; go('view=shop&id=' . $id . '#calls', '!Add at least one bike with its price (below) and click Save shop, then approve.'); }
            $q = $db->prepare('SELECT lat FROM shops WHERE id=?'); $q->execute([$id]);
            if ((float)$q->fetchColumn() == 0.0) { $_SESSION['note_draft'] = $note; go('view=shop&id=' . $id . '#calls', '!Add the shop location (latitude, longitude) below and click Save shop, then approve.'); }
        }
        $db->prepare('INSERT INTO shop_comments (shop_id, note, approved) VALUES (?,?,?)')->execute([$id, $note, $approve ? 1 : 0]);
        if ($approve) {
            $db->prepare("UPDATE shops SET status='approved', verified_at=NOW(), is_sample=0 WHERE id=?")->execute([$id]);
            go('view=shops&f=approved', 'Approved ✓ The shop is now on the website.');
        }
        go('view=shop&id=' . $id . '#calls', 'Comment saved.');
    }
    if ($act === 'shops_delete_all') {
        if (trim($_POST['confirm'] ?? '') !== 'DELETE') go('view=shops&f=all', '!Nothing deleted. Type DELETE in capital letters to confirm.');
        $n = $db->exec('DELETE FROM shops');   // bikes, notes and bookings of these shops go with them
        go('view=shops&f=all', "$n shops deleted.");
    }
    if ($act === 'wa_shop') {
        if (!$id) {   // "Message next shop": first shop to call with a mobile number that has not been messaged yet
            $q = $db->prepare("SELECT s.id, s.phone, s.whatsapp FROM shops s WHERE s.status='pending'
                               AND NOT EXISTS (SELECT 1 FROM shop_comments c WHERE c.shop_id=s.id AND c.note=?) ORDER BY s.city DESC, s.name");
            $q->execute([WA_INTRO_NOTE]);
            foreach ($q->fetchAll() as $c) if (wa_number($c['whatsapp'] ?: $c['phone']) !== '') { $id = (int)$c['id']; break; }
            if (!$id) go('view=shops&f=pending', 'Every shop with a mobile number has been messaged ✓');
        }
        $q = $db->prepare('SELECT phone, whatsapp FROM shops WHERE id=?'); $q->execute([$id]); $s = $q->fetch();
        $num = $s ? wa_number($s['whatsapp'] ?: $s['phone']) : '';
        if ($num === '') go('view=shop&id=' . $id . '#calls', '!This number looks like a landline, which has no WhatsApp. Please call instead.');
        $db->prepare('INSERT INTO shop_comments (shop_id, note, approved) VALUES (?,?,0)')->execute([$id, WA_INTRO_NOTE]);
        // WhatsApp turns emojis in pre-typed link text into "�", so the chat opens empty
        // and the page has already copied the message: the user just pastes it.
        $_SESSION['flash'] = '📋 Message copied. In the WhatsApp chat, paste it (Cmd + V) and press Send.';
        header('Location: https://api.whatsapp.com/send?phone=' . $num);
        exit;
    }
    if ($act === 'shop_delete') {
        $db->prepare('DELETE FROM shops WHERE id=?')->execute([$id]);
        go('view=shops', 'Shop deleted (with its bikes and bookings).');
    }
    if ($act === 'delete_samples') {
        $n = $db->exec('DELETE FROM shops WHERE is_sample=1');
        go('view=shops', "$n sample shops deleted.");
    }
    if ($act === 'shop_save') {
        $f = fn($k, $m) => mb_substr(trim($_POST[$k] ?? ''), 0, $m);
        $city = $_POST['city'] ?? ''; $err = '';
        $loc = preg_match('/(-?\d+(?:\.\d+)?)\s*,\s*(-?\d+(?:\.\d+)?)/', $_POST['loc'] ?? '', $m) ? [(float)$m[1], (float)$m[2]] : null;
        if (!isset(CITY_KEYS[$city])) $err = 'Choose a city.';
        elseif (mb_strlen($f('name', 120)) < 2) $err = 'Enter the shop name.';
        elseif (trim($_POST['loc'] ?? '') === '') $loc = [0.0, 0.0];   // location can be added later, before approving
        elseif (!$loc || $loc[0] < 6 || $loc[0] > 37 || $loc[1] < 68 || $loc[1] > 98) $err = 'Location must look like: 11.93452, 79.82851';
        elseif (!preg_match('/^\d{2}:\d{2}$/', $_POST['open'] ?? '') || !preg_match('/^\d{2}:\d{2}$/', $_POST['close'] ?? '')) $err = 'Enter opening and closing time.';
        $bikes = [];
        foreach ((array)($_POST['bike_model'] ?? []) as $i => $model) {
            $model = mb_substr(trim($model), 0, 80); if ($model === '') continue;
            $type = $_POST['bike_type'][$i] ?? ''; $day = (int)($_POST['bike_day'][$i] ?? 0);
            if (!in_array($type, BIKE_TYPES, true) || $day < 1) { $err = "Check bike \"$model\": type and price per day are needed."; break; }
            $bikes[] = [(int)($_POST['bike_id'][$i] ?? 0), $type, $model, $day, max(0, (int)($_POST['bike_hr'][$i] ?? 0)), max(0, (int)($_POST['bike_dep'][$i] ?? 0)), max(1, (int)($_POST['bike_qty'][$i] ?? 1))];
        }
        $status = in_array($_POST['status'] ?? '', ['approved', 'hidden', 'pending'], true) ? $_POST['status'] : 'pending';
        $verified = false;
        if ($id) { $q = $db->prepare('SELECT verified_at FROM shops WHERE id=?'); $q->execute([$id]); $verified = (bool)$q->fetchColumn(); }
        $notice = '';
        if ($status === 'approved' && !$verified) { $status = 'pending'; $notice = ' It stays off the website until you call and approve it.'; }
        if (!$err && !$bikes && $status === 'approved') $err = 'An approved shop needs at least one bike.';
        if (!$err && $loc[0] == 0.0 && $status === 'approved') $err = 'A shop on the website needs its location (latitude, longitude).';
        if ($err) { $_SESSION['form'] = $_POST; go('view=shop&id=' . $id, '!' . $err); }
        $rating = ($_POST['rating'] ?? '') === '' ? null : max(0, min(5, round((float)$_POST['rating'], 1)));
        $vals = [$city, $f('name', 120), $f('area', 120), $loc[0], $loc[1], $f('phone', 20), $f('whatsapp', 20), $f('owner_name', 80), $_POST['open'], $_POST['close'], $rating, $status, $f('notes', 2000)];
        $db->beginTransaction();
        if ($id) {
            $db->prepare('UPDATE shops SET city=?,name=?,area=?,lat=?,lng=?,phone=?,whatsapp=?,owner_name=?,open_time=?,close_time=?,rating=?,status=?,notes=?,is_sample=0 WHERE id=?')->execute([...$vals, $id]);
        } else {
            $db->prepare('INSERT INTO shops (city,name,area,lat,lng,phone,whatsapp,owner_name,open_time,close_time,rating,status,notes) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute($vals);
            $id = (int)$db->lastInsertId();
        }
        $keep = [];
        foreach ($bikes as [$bid, $type, $model, $day, $hr, $dep, $qty]) {
            if ($bid) {
                $db->prepare('UPDATE bikes SET type=?,model=?,price_day=?,price_hour=?,deposit=?,qty=? WHERE id=? AND shop_id=?')->execute([$type, $model, $day, $hr, $dep, $qty, $bid, $id]);
                $keep[] = $bid;
            } else {
                $db->prepare('INSERT INTO bikes (shop_id,type,model,price_day,price_hour,deposit,qty) VALUES (?,?,?,?,?,?,?)')->execute([$id, $type, $model, $day, $hr, $dep, $qty]);
                $keep[] = (int)$db->lastInsertId();
            }
        }
        if ($keep) {
            $ph = implode(',', array_fill(0, count($keep), '?'));
            $db->prepare("DELETE FROM bikes WHERE shop_id=? AND id NOT IN ($ph)")->execute([$id, ...$keep]);
        } else {
            $db->prepare('DELETE FROM bikes WHERE shop_id=?')->execute([$id]);
        }
        $db->commit();
        go('view=shop&id=' . $id . '#calls', 'Shop saved.' . $notice);
    }
    /* ---- riders: mark verified after checking the driving licence ---- */
    if ($act === 'rider_verify' || $act === 'rider_unverify') {
        $back = ($_POST['back'] ?? '') === 'bookings' ? 'view=bookings' : 'view=riders&f=' . (($_POST['f'] ?? '') === 'verified' ? 'verified' : 'unverified');
        if ($act === 'rider_unverify') {
            $db->prepare("UPDATE riders SET status='unverified', verify_method=NULL, verified_at=NULL, verified_by=NULL WHERE id=?")->execute([$id]);
            go($back, 'Rider set back to not verified.');
        }
        $lic = clean_licence($_POST['licence_no'] ?? '');
        if (strlen($lic) < 8 || strlen($lic) > 20) go($back, '!Please type the driving licence number (for example TN0120201234567).');
        if (($_POST['mode'] ?? '') === 'online') {
            $dob = $_POST['dob'] ?? '';
            $d = DateTime::createFromFormat('Y-m-d', $dob);
            if (!$d || $d->format('Y-m-d') !== $dob) go($back, '!For the online check, also enter the date of birth from the licence.');
            if (!verify_enabled()) go($back, '!Online checks are switched off (Cashfree keys are not set).');
            $c = check_licence($db, $id, $lic, $dob);
            if (!$c['valid']) go($back, '!Not verified: ' . $c['error']);
            rider_mark_verified($db, $id, 'licence', $lic, $c['name'], $c['expiry'], $dob);
            go($back, 'Licence is valid – rider verified ✓' . ($c['name'] !== '' ? ' (name on licence: ' . $c['name'] . ')' : ''));
        }
        $db->prepare("UPDATE riders SET status='verified', verify_method='manual', licence_no=?, verified_at=NOW(), verified_by=? WHERE id=?")->execute([$lic, $_SESSION['admin_id'], $id]);
        go($back, 'Rider verified ✓');
    }
    /* ---- bike number plates: add, check online (owner, insurance, blacklist), remove ---- */
    if ($act === 'paper_add') {
        $bikeId = (int)($_POST['bike_id'] ?? 0);
        $q = $db->prepare('SELECT 1 FROM bikes WHERE id=? AND shop_id=?'); $q->execute([$bikeId, $id]);
        if (!$q->fetch()) go('view=shop&id=' . $id . '#papers', '!Choose a bike.');
        $reg = clean_plate($_POST['reg_no'] ?? '');
        if (!preg_match('/^[A-Z0-9]{6,12}$/', $reg)) go('view=shop&id=' . $id . '#papers', '!Please type the number plate, for example PY01AB1234.');
        $q = $db->prepare('SELECT bike_id FROM bike_papers WHERE reg_no=?'); $q->execute([$reg]);
        if ($q->fetch()) go('view=shop&id=' . $id . '#papers', '!This number plate is already added.');
        $db->prepare('INSERT INTO bike_papers (bike_id, reg_no) VALUES (?,?)')->execute([$bikeId, $reg]);
        $pid = (int)$db->lastInsertId();
        if (!empty($_POST['check']) && verify_enabled()) {
            $c = check_plate($db, $pid);
            go('view=shop&id=' . $id . '#papers', $c['ok'] ? 'Number plate added and checked.' : '!Added, but the check did not work: ' . $c['error']);
        }
        go('view=shop&id=' . $id . '#papers', 'Number plate added.');
    }
    if ($act === 'paper_check' || $act === 'paper_delete') {
        $pid = (int)($_POST['paper_id'] ?? 0);
        $q = $db->prepare('SELECT p.id FROM bike_papers p JOIN bikes b ON b.id=p.bike_id WHERE p.id=? AND b.shop_id=?'); $q->execute([$pid, $id]);
        if (!$q->fetch()) go('view=shop&id=' . $id . '#papers', '!Number plate not found.');
        if ($act === 'paper_delete') { $db->prepare('DELETE FROM bike_papers WHERE id=?')->execute([$pid]); go('view=shop&id=' . $id . '#papers', 'Number plate removed.'); }
        if (!verify_enabled()) go('view=shop&id=' . $id . '#papers', '!Online checks are switched off (Cashfree keys are not set).');
        $c = check_plate($db, $pid);
        go('view=shop&id=' . $id . '#papers', $c['ok'] ? 'Papers checked.' : '!The check did not work: ' . $c['error']);
    }
    /* ---- PG owners (admin only, never on the website) ---- */
    if ($act === 'pg_save') {
        $f = fn($k, $m) => mb_substr(trim($_POST[$k] ?? ''), 0, $m);
        $city = $_POST['city'] ?? '';
        $status = isset(PG_STATUSES[$_POST['status'] ?? '']) ? $_POST['status'] : 'to_contact';
        $err = !isset(CITY_KEYS[$city]) ? 'Choose a city.' : (mb_strlen($f('name', 120)) < 2 ? 'Enter the PG name.' : '');
        if ($err) { $_SESSION['form'] = $_POST; go('view=pg&id=' . $id, '!' . $err); }
        $vals = [$city, $f('name', 120), $f('area', 120), $f('phone', 20), $f('whatsapp', 20), $f('owner_name', 80), $status, $f('notes', 2000)];
        if ($id) {
            $db->prepare('UPDATE pgs SET city=?,name=?,area=?,phone=?,whatsapp=?,owner_name=?,status=?,notes=? WHERE id=?')->execute([...$vals, $id]);
        } else {
            $db->prepare('INSERT INTO pgs (city,name,area,phone,whatsapp,owner_name,status,notes) VALUES (?,?,?,?,?,?,?,?)')->execute($vals);
            $id = (int)$db->lastInsertId();
        }
        go('view=pg&id=' . $id . '#calls', 'PG saved.');
    }
    if ($act === 'pg_comment') {
        $note = mb_substr(trim($_POST['note'] ?? ''), 0, 2000);
        if (mb_strlen($note) < 3) go('view=pg&id=' . $id . '#calls', '!Please write a note about what the owner said.');
        $db->prepare('INSERT INTO pg_comments (pg_id, note) VALUES (?,?)')->execute([$id, $note]);
        if (isset(PG_STATUSES[$_POST['status'] ?? ''])) $db->prepare('UPDATE pgs SET status=? WHERE id=?')->execute([$_POST['status'], $id]);
        go('view=pg&id=' . $id . '#calls', 'Note saved.');
    }
    if ($act === 'wa_pg') {
        $q = $db->prepare('SELECT phone, whatsapp FROM pgs WHERE id=?'); $q->execute([$id]); $p = $q->fetch();
        $num = $p ? wa_number($p['whatsapp'] ?: $p['phone']) : '';
        if ($num === '') go('view=pg&id=' . $id . '#calls', '!This number looks like a landline, which has no WhatsApp. Please call instead.');
        $db->prepare('INSERT INTO pg_comments (pg_id, note) VALUES (?,?)')->execute([$id, WA_INTRO_NOTE]);
        $_SESSION['flash'] = '📋 Message copied. In the WhatsApp chat, paste it (Cmd + V) and press Send.';
        header('Location: https://api.whatsapp.com/send?phone=' . $num);
        exit;
    }
    if ($act === 'pg_delete') {
        $db->prepare('DELETE FROM pgs WHERE id=?')->execute([$id]);
        go('view=pgs', 'PG deleted (with its notes).');
    }
    if ($act === 'password') {
        $q = $db->prepare('SELECT pass_hash FROM admins WHERE id=?'); $q->execute([$_SESSION['admin_id']]);
        if (!password_verify($_POST['old'] ?? '', $q->fetchColumn())) go('view=account', '!Current password is wrong.');
        if (strlen($_POST['new'] ?? '') < 10 || ($_POST['new'] ?? '') !== ($_POST['new2'] ?? '')) go('view=account', '!New password: at least 10 characters, typed the same twice.');
        $db->prepare('UPDATE admins SET pass_hash=? WHERE id=?')->execute([password_hash($_POST['new'], PASSWORD_DEFAULT), $_SESSION['admin_id']]);
        go('view=account', 'Password changed.');
    }
    go();
}

/* ---------------- pages ---------------- */
$flash = $_SESSION['flash'] ?? ''; unset($_SESSION['flash']);
$counts = $db->query("SELECT (SELECT COUNT(*) FROM bookings WHERE status='new') nb, (SELECT COUNT(*) FROM shops WHERE status='pending') ps, (SELECT COUNT(*) FROM pgs WHERE status='to_contact') pg,
    (SELECT COUNT(DISTINCT r.id) FROM riders r JOIN bookings b ON b.rider_id=r.id WHERE r.status='unverified' AND b.status IN ('new','confirmed')) rv")->fetch();
page_head('Admin');
?>
<header><div class="logo"><img src="logo-icon.png" alt=""> <span class="go">GoLocal</span><span class="wh">Wheels</span> <small>Admin</small></div>
<nav>
  <a class="<?= $view === 'dashboard' ? 'on' : '' ?>" href="?view=dashboard">Dashboard</a>
  <a class="<?= $view === 'bookings' ? 'on' : '' ?>" href="?view=bookings">Bookings<?= $counts['nb'] ? ' <b class="badge">' . (int)$counts['nb'] . '</b>' : '' ?></a>
  <a class="<?= in_array($view, ['shops', 'shop']) ? 'on' : '' ?>" href="?view=shops">Shops<?= $counts['ps'] ? ' <b class="badge">' . (int)$counts['ps'] . '</b>' : '' ?></a>
  <a class="<?= $view === 'riders' ? 'on' : '' ?>" href="?view=riders">Riders<?= $counts['rv'] ? ' <b class="badge">' . (int)$counts['rv'] . '</b>' : '' ?></a>
  <a class="<?= in_array($view, ['pgs', 'pg']) ? 'on' : '' ?>" href="?view=pgs">PG<?= $counts['pg'] ? ' <b class="badge">' . (int)$counts['pg'] . '</b>' : '' ?></a>
  <a class="<?= $view === 'account' ? 'on' : '' ?>" href="?view=account">Account</a>
  <a href="index.html" target="_blank">View site ↗</a>
  <a href="?do=logout">Log out</a>
</nav></header>
<main>
<?php if ($flash): ?><div class="flash <?= $flash[0] === '!' ? 'bad' : 'good' ?>"><?= h(ltrim($flash, '!')) ?></div><?php endif; ?>

<?php if ($view === 'dashboard'):
    $today = date('Y-m-d');
    $st = $db->query("SELECT
        (SELECT COUNT(*) FROM bookings WHERE status='new') waiting,
        (SELECT COUNT(*) FROM bookings WHERE status IN ('new','confirmed') AND pickup_date=CURDATE()) today,
        (SELECT COUNT(*) FROM bookings WHERE status IN ('new','confirmed') AND pickup_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 7 DAY)) week,
        (SELECT COALESCE(SUM(total),0) FROM bookings WHERE status NOT IN ('cancelled','refused') AND created_at >= DATE_FORMAT(CURDATE(),'%Y-%m-01')) month_value,
        (SELECT COUNT(*) FROM shops WHERE status='pending') to_call,
        (SELECT COUNT(*) FROM shops WHERE status='approved') live,
        (SELECT COUNT(DISTINCT shop_id) FROM shop_comments WHERE note=" . $db->quote(WA_INTRO_NOTE) . ") messaged,
        (SELECT COUNT(*) FROM pgs WHERE status='to_contact') pg_to_contact,
        (SELECT COUNT(*) FROM pgs WHERE status IN ('interested','partner')) pg_interested")->fetch();
    $upcoming = $db->query("SELECT b.code, b.customer_name, b.bike_model, b.pickup_date, b.days, b.status, s.name shop_name FROM bookings b JOIN shops s ON s.id=b.shop_id
                            WHERE b.status IN ('new','confirmed') AND b.pickup_date >= CURDATE() ORDER BY b.pickup_date, b.id LIMIT 6")->fetchAll();
    $notes = $db->query("SELECT c.note, c.created_at, c.approved, s.id, s.name FROM shop_comments c JOIN shops s ON s.id=c.shop_id ORDER BY c.id DESC LIMIT 6")->fetchAll();
    $hour = (int)date('G'); ?>
  <div class="page-head"><div><h2><?= $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening') ?> 👋</h2><p class="muted" style="margin:4px 0 0"><?= h(date('l, d F Y')) ?></p></div>
    <div class="btns"><a class="btn ghost" href="?view=shop">+ Add shop</a><a class="btn" href="?view=shops&f=pending">💬 Contact shops</a></div></div>

  <div class="stats">
    <a class="stat<?= $st['waiting'] ? ' hot' : '' ?>" href="?view=bookings&f=new"><span class="n"><?= (int)$st['waiting'] ?></span><span class="l">Bookings waiting for shop</span></a>
    <a class="stat" href="?view=bookings"><span class="n"><?= (int)$st['today'] ?></span><span class="l">Pickups today</span><span class="s"><?= (int)$st['week'] ?> in the next 7 days</span></a>
    <a class="stat" href="?view=bookings"><span class="n">₹<?= number_format((float)$st['month_value']) ?></span><span class="l">Bookings this month</span><span class="s">not counting cancelled</span></a>
    <a class="stat" href="?view=shops&f=pending"><span class="n"><?= (int)$st['to_call'] ?></span><span class="l">Shops to contact</span><span class="s"><?= (int)$st['messaged'] ?> messaged on WhatsApp</span></a>
    <a class="stat good-stat" href="?view=shops&f=approved"><span class="n"><?= (int)$st['live'] ?></span><span class="l">Shops on the website</span></a>
    <a class="stat<?= $counts['rv'] ? ' hot' : '' ?>" href="?view=riders"><span class="n"><?= (int)$counts['rv'] ?></span><span class="l">Riders to verify</span><span class="s">with an upcoming booking</span></a>
    <a class="stat" href="?view=pgs"><span class="n"><?= (int)$st['pg_to_contact'] ?></span><span class="l">PGs to contact</span><span class="s"><?= (int)$st['pg_interested'] ?> interested or partner</span></a>
  </div>

  <div class="dash-cols">
    <div class="card"><div class="row card-head"><h3>Upcoming pickups</h3><a class="muted" href="?view=bookings">All bookings →</a></div>
      <?php if (!$upcoming): ?><p class="muted">No upcoming pickups yet.</p><?php endif; ?>
      <?php foreach ($upcoming as $b): ?>
      <div class="li"><div><b><?= h($b['customer_name']) ?></b> · <?= h($b['bike_model']) ?><div class="muted"><?= h($b['shop_name']) ?> · <?= h($b['code']) ?></div></div>
        <div class="r"><b><?= h($b['pickup_date'] === $today ? 'Today' : date('D d M', strtotime($b['pickup_date']))) ?></b><div><span class="st st-<?= h($b['status']) ?>"><?= h(BOOKING_STATUSES[$b['status']]) ?></span></div></div></div>
      <?php endforeach; ?>
    </div>
    <div class="card"><div class="row card-head"><h3>Latest shop notes</h3><a class="muted" href="?view=shops&f=all">All shops →</a></div>
      <?php if (!$notes): ?><p class="muted">No notes yet. Message or call a shop to get started.</p><?php endif; ?>
      <?php foreach ($notes as $n): ?>
      <a class="li" href="?view=shop&id=<?= (int)$n['id'] ?>#calls"><div><b><?= h($n['name']) ?></b><?= $n['approved'] ? ' <span class="st st-approved">Approved</span>' : '' ?><div class="muted"><?= h(mb_strimwidth($n['note'], 0, 80, '…')) ?></div></div>
        <div class="r muted"><?= h(date('d M, g:i A', strtotime($n['created_at']))) ?></div></a>
      <?php endforeach; ?>
    </div>
  </div>

<?php elseif ($view === 'bookings'):
    $f = $_GET['f'] ?? '';
    $sql = 'SELECT b.*, s.name shop_name, s.area, s.phone shop_phone, s.whatsapp shop_wa, r.status rider_status, r.licence_no FROM bookings b JOIN shops s ON s.id=b.shop_id LEFT JOIN riders r ON r.id=b.rider_id';
    $args = [];
    if (isset(BOOKING_STATUSES[$f])) { $sql .= ' WHERE b.status=?'; $args[] = $f; }
    $q = $db->prepare($sql . ' ORDER BY b.created_at DESC LIMIT 300'); $q->execute($args);
    $rows = $q->fetchAll(); ?>
  <div class="page-head"><h2>Bookings</h2></div>
  <div class="tabs"><a class="<?= $f === '' ? 'on' : '' ?>" href="?view=bookings">All</a>
  <?php foreach (BOOKING_STATUSES as $k => $v): ?><a class="<?= $f === $k ? 'on' : '' ?>" href="?view=bookings&f=<?= $k ?>"><?= $v ?></a><?php endforeach; ?></div>
  <?php if (!$rows): ?><p class="empty">No bookings yet.</p><?php endif; ?>
  <?php foreach ($rows as $b):
      $msgShop = "Hello from GoLocal Wheels! New booking {$b['code']}: {$b['bike_model']}, pickup {$b['pickup_date']} for {$b['days']} day(s). Customer: {$b['customer_name']}, {$b['customer_phone']}. Total Rs. {$b['total']}. Please confirm. Questions? Call GoLocal Wheels: " . GLW_PHONE;
      $msgCust = "Hello {$b['customer_name']}, your GoLocal Wheels booking {$b['code']} ({$b['bike_model']} at {$b['shop_name']}, {$b['area']}) on {$b['pickup_date']} is confirmed. Total Rs. {$b['total']}. Please bring your driving licence and ID. Need help? Call or WhatsApp GoLocal Wheels: " . GLW_PHONE;
  ?>
  <div class="card">
    <div class="row"><div><b class="code"><?= h($b['code']) ?></b> <span class="st st-<?= h($b['status']) ?>"><?= h(BOOKING_STATUSES[$b['status']]) ?></span>
      <div class="muted">Booked <?= h(date('d M Y, g:i A', strtotime($b['created_at']))) ?></div></div>
      <div class="total">₹<?= number_format($b['total']) ?></div></div>
    <div class="grid">
      <div><span class="muted">Customer</span><br><b><?= h($b['customer_name']) ?></b><br><?= h($b['customer_phone']) ?><br>
        <?php if (($b['rider_status'] ?? '') === 'verified'): ?><span class="st st-verified">✓ Verified</span><?php else: ?><a class="st st-unverified" href="?view=riders&f=unverified">Not verified – check licence</a><?php endif; ?></div>
      <div><span class="muted">Bike</span><br><b><?= h($b['bike_model']) ?></b><br><?= h($b['shop_name']) ?>, <?= h($b['area']) ?></div>
      <div><span class="muted">Pickup</span><br><b><?= h(date('D d M Y', strtotime($b['pickup_date']))) ?></b><br><?= (int)$b['days'] ?> day(s)<?= $b['helmet'] ? ' · extra helmet' : '' ?></div>
    </div>
    <div class="actions">
      <a class="btn sm" target="_blank" rel="noopener" href="<?= h(wa_link($b['shop_wa'] ?: $b['shop_phone'], $msgShop)) ?>">💬 Send to shop</a>
      <a class="btn sm ghost" target="_blank" rel="noopener" href="<?= h(wa_link($b['customer_phone'], $msgCust)) ?>">💬 Confirm to customer</a>
      <a class="btn sm ghost" href="tel:<?= h(digits($b['customer_phone'])) ?>">📞 Call customer</a>
      <form method="post" action="?view=bookings&f=<?= h($f) ?>" class="inline status-form">
        <input type="hidden" name="csrf" value="<?= h($CSRF) ?>"><input type="hidden" name="act" value="booking_status"><input type="hidden" name="id" value="<?= (int)$b['id'] ?>">
        <select name="status"><?php foreach (BOOKING_STATUSES as $k => $v): ?><option value="<?= $k ?>" <?= $b['status'] === $k ? 'selected' : '' ?>><?= $v ?></option><?php endforeach; ?></select>
        <input name="note" placeholder="Note (optional)" value="<?= h($b['admin_note']) ?>">
        <button class="btn sm dark">Save</button>
      </form>
    </div>
  </div>
  <?php endforeach; ?>

<?php elseif ($view === 'shops'):
    $f = $_GET['f'] ?? 'pending';
    $FILTERS = ['pending' => 'To call', 'approved' => 'On website', 'hidden' => 'Hidden', 'all' => 'All'];
    if (!isset($FILTERS[$f])) $f = 'pending';
    $counts = $db->query("SELECT status, COUNT(*) n FROM shops GROUP BY status")->fetchAll(PDO::FETCH_KEY_PAIR);
    $sql = "SELECT s.*, (SELECT COUNT(*) FROM bikes WHERE shop_id=s.id) nbikes, (SELECT MIN(price_day) FROM bikes WHERE shop_id=s.id) minp,
                   (SELECT note FROM shop_comments WHERE shop_id=s.id ORDER BY id DESC LIMIT 1) last_note,
                   (SELECT created_at FROM shop_comments WHERE shop_id=s.id ORDER BY id DESC LIMIT 1) last_at,
                   (SELECT COUNT(*) FROM shop_comments WHERE shop_id=s.id) ncomments
            FROM shops s" . ($f === 'all' ? '' : ' WHERE s.status=' . $db->quote($f)) . " ORDER BY s.city DESC, s.name";
    $rows = $db->query($sql)->fetchAll();
    $nSample = (int)$db->query('SELECT COUNT(*) FROM shops WHERE is_sample=1')->fetchColumn();
    ?>
  <div class="page-head"><h2>Shops</h2><div class="btns"><a class="btn" href="?view=shop">+ Add shop</a></div></div>
  <?php if ($nSample): ?>
  <div class="flash warn"><?= $nSample ?> sample shops are on the site.
    <form method="post" class="inline" onsubmit="return confirm('Delete all <?= $nSample ?> sample shops? This cannot be undone.')"><input type="hidden" name="csrf" value="<?= h($CSRF) ?>"><input type="hidden" name="act" value="delete_samples"><button class="btn sm dark">Delete sample shops</button></form></div>
  <?php endif; ?>
  <p class="help">A shop appears on the website only after you contact it (WhatsApp or call), write a note and tick “Approve”.</p>
  <?php if ($f === 'pending'):
      $q = $db->prepare("SELECT s.phone, s.whatsapp FROM shops s WHERE s.status='pending' AND NOT EXISTS (SELECT 1 FROM shop_comments c WHERE c.shop_id=s.id AND c.note=?)");
      $q->execute([WA_INTRO_NOTE]);
      $toMsg = count(array_filter($q->fetchAll(), fn($c) => wa_number($c['whatsapp'] ?: $c['phone']) !== ''));
      if ($toMsg): ?>
  <div class="flash good"><span class="grow">💬 <b><?= $toMsg ?></b> shop(s) with a mobile number have not got the WhatsApp message yet.</span>
    <form method="post" class="inline" target="_blank" onsubmit="waCopy()"><input type="hidden" name="csrf" value="<?= h($CSRF) ?>"><input type="hidden" name="act" value="wa_shop"><input type="hidden" name="id" value="0"><button class="btn sm dark">💬 Message next shop</button></form>
    <button type="button" class="btn sm ghost" onclick="waCopy(this)">📋 Copy message</button></div>
  <?php endif; endif; ?>
  <div class="tabs"><?php foreach ($FILTERS as $k => $v): $n = $k === 'all' ? array_sum($counts) : ($counts[$k] ?? 0); ?><a class="<?= $f === $k ? 'on' : '' ?>" href="?view=shops&f=<?= $k ?>"><?= $v ?> (<?= (int)$n ?>)</a><?php endforeach; ?></div>
  <?php if (!$rows): ?><p class="empty">No shops here.</p><?php else: ?>
  <table class="shops"><thead><tr><th>Shop</th><th>City</th><th>Bikes</th><th>Last note</th><?php if ($f === 'all'): ?><th>Status</th><?php endif; ?><th>Contact</th><th class="r">Manage</th></tr></thead><tbody>
  <?php foreach ($rows as $s): ?>
    <tr><td class="shop"><b><?= h($s['name']) ?></b><?= $s['is_sample'] ? ' <span class="tag">sample</span>' : '' ?><br><span class="muted"><?= h($s['area']) ?></span><br>
      <?php if ($s['phone']): ?><?= h($s['phone']) ?><?= wa_number($s['whatsapp'] ?: $s['phone']) === '' ? ' <span class="tag">landline – call</span>' : '' ?><?php else: ?><span class="muted">No phone yet</span><?php endif; ?></td>
    <td data-label="City"><?= h(CITY_KEYS[$s['city']] ?? $s['city']) ?></td>
    <td data-label="Bikes"><?= (int)$s['nbikes'] ?><?= $s['minp'] ? '<br><span class="muted">from ₹' . (int)$s['minp'] . '</span>' : '' ?></td>
    <td class="note" data-label="Last note"><?php if ($s['last_note']): ?><?= h(mb_strimwidth($s['last_note'], 0, 90, '…')) ?><br><span class="muted"><?= h(date('d M, g:i A', strtotime($s['last_at']))) ?> · <?= (int)$s['ncomments'] ?> note(s)</span><?php else: ?><span class="muted">Not contacted yet</span><?php endif; ?></td>
    <?php if ($f === 'all'): ?><td data-label="Status"><span class="st st-<?= h($s['status']) ?>"><?= h($s['status'] === 'pending' ? 'To call' : ($s['status'] === 'approved' ? 'On website' : 'Hidden')) ?></span></td><?php endif; ?>
    <td class="contact"><div class="btns"><?= contact_buttons($s, $CSRF) ?: '<span class="muted">Add a phone number</span>' ?></div></td>
    <td class="manage"><div class="btns">
      <a class="btn sm ghost" href="?view=shop&id=<?= (int)$s['id'] ?>#calls">📝 Notes &amp; approve</a>
      <a class="btn sm ghost" href="?view=shop&id=<?= (int)$s['id'] ?>">Edit</a>
      <form method="post" class="inline"><input type="hidden" name="csrf" value="<?= h($CSRF) ?>"><input type="hidden" name="act" value="shop_status"><input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
      <?php if ($s['status'] === 'approved'): ?><button class="btn sm ghost" name="status" value="hidden">Hide</button>
      <?php elseif ($s['status'] === 'hidden' && ($s['verified_at'] || $s['is_sample'])): ?><button class="btn sm ghost" name="status" value="approved">Show again</button><?php endif; ?></form>
      <form method="post" class="inline" onsubmit="return confirm('Delete this shop, its bikes, comments and bookings?')"><input type="hidden" name="csrf" value="<?= h($CSRF) ?>"><input type="hidden" name="act" value="shop_delete"><input type="hidden" name="id" value="<?= (int)$s['id'] ?>"><button class="btn sm ghost danger">Delete</button></form></div></td></tr>
  <?php endforeach; ?></tbody></table>
  <?php endif; ?>
  <?php if ($f === 'all' && $rows): ?>
  <details class="card danger-zone"><summary>🗑️ Delete all shops</summary>
    <p>This deletes <b>all <?= count($rows) ?> shops</b> with their bikes, notes and bookings. It cannot be undone. PG owners are not touched.</p>
    <form method="post" class="inline" onsubmit="return confirm('Really delete ALL shops?')"><input type="hidden" name="csrf" value="<?= h($CSRF) ?>"><input type="hidden" name="act" value="shops_delete_all">
      <input name="confirm" placeholder="Type DELETE" autocomplete="off" required> <button class="btn sm danger-solid">Delete all shops</button></form>
  </details>
  <?php endif; ?>

<?php elseif ($view === 'shop'):
    $id = (int)($_GET['id'] ?? 0);
    $s = ['city' => 'pondy', 'name' => '', 'area' => '', 'lat' => '', 'lng' => '', 'phone' => '', 'whatsapp' => '', 'owner_name' => '', 'open_time' => '08:00', 'close_time' => '20:00', 'rating' => '', 'status' => 'pending', 'notes' => '', 'verified_at' => null];
    $bikes = []; $comments = [];
    if ($id) {
        $q = $db->prepare('SELECT * FROM shops WHERE id=?'); $q->execute([$id]); $s = $q->fetch() ?: $s;
        $q = $db->prepare('SELECT * FROM bikes WHERE shop_id=? ORDER BY id'); $q->execute([$id]); $bikes = $q->fetchAll();
        $q = $db->prepare('SELECT * FROM shop_comments WHERE shop_id=? ORDER BY id DESC'); $q->execute([$id]); $comments = $q->fetchAll();
    }
    $loc = $s['lat'] !== '' && (float)$s['lat'] != 0.0 ? rtrim(rtrim($s['lat'], '0'), '.') . ', ' . rtrim(rtrim($s['lng'], '0'), '.') : '';
    if (!empty($_SESSION['form'])) { $F = $_SESSION['form']; unset($_SESSION['form']);
        foreach (['city', 'name', 'area', 'phone', 'whatsapp', 'owner_name', 'rating', 'status', 'notes'] as $k) $s[$k] = $F[$k] ?? $s[$k];
        $s['open_time'] = $F['open'] ?? $s['open_time']; $s['close_time'] = $F['close'] ?? $s['close_time']; $loc = $F['loc'] ?? $loc;
        $bikes = []; foreach ((array)($F['bike_model'] ?? []) as $i => $m) $bikes[] = ['id' => $F['bike_id'][$i] ?? 0, 'type' => $F['bike_type'][$i] ?? '', 'model' => $m, 'price_day' => $F['bike_day'][$i] ?? '', 'price_hour' => $F['bike_hr'][$i] ?? '', 'deposit' => $F['bike_dep'][$i] ?? '', 'qty' => $F['bike_qty'][$i] ?? 1]; }
    $nb = count($bikes);
    if (!$bikes) $bikes[] = ['id' => 0, 'type' => 'Scooter', 'model' => '', 'price_day' => '', 'price_hour' => '', 'deposit' => '', 'qty' => 1];
    $draft = $_SESSION['note_draft'] ?? ''; unset($_SESSION['note_draft']); ?>
  <div class="row"><h2><?= $id ? h($s['name']) : 'Add shop' ?></h2><a class="btn sm ghost" href="?view=shops">← All shops</a></div>
  <?php if ($id): ?>
  <div class="card" id="calls">
    <div class="row"><h3 style="margin:0">💬 Contact &amp; notes</h3>
      <span class="st st-<?= h($s['status']) ?>"><?= $s['status'] === 'approved' ? 'On website' : ($s['status'] === 'hidden' ? 'Hidden' : 'Not on website yet') ?></span></div>
    <?php if ($s['phone']): ?><div class="actions" style="margin:8px 0 4px"><?= contact_buttons($s + ['id' => $id], $CSRF) ?> <button type="button" class="btn sm ghost" onclick="waCopy(this)">📋 Copy message</button></div><?php endif; ?>
    <p class="muted" style="margin:6px 0 10px"><?php if ($s['phone']): ?>Phone: <b><?= h($s['phone']) ?></b> · After they reply, write what they said below.<?php else: ?>No phone number yet – find it on Google Maps and add it below.<?php endif; ?>
      <?= $s['verified_at'] ? ' · Approved after call on ' . h(date('d M Y', strtotime($s['verified_at']))) : '' ?></p>
    <form method="post" class="form"><input type="hidden" name="csrf" value="<?= h($CSRF) ?>"><input type="hidden" name="act" value="comment"><input type="hidden" name="id" value="<?= $id ?>">
      <textarea name="note" rows="3" required placeholder="What did they say? e.g. “Approved by calling – spoke to owner Ravi, 12 scooters, ₹350/day, OK to list.” or “No answer, call again tomorrow.”"><?= h($draft) ?></textarea>
      <?php if ($s['status'] !== 'approved'): ?>
      <label class="approve"><input type="checkbox" name="approve" value="1"><span>✅ <b>I contacted this shop (call or WhatsApp) and they agreed to be listed.</b> Approve it and show it on the website.</span></label>
      <?php if (!$nb): ?><div class="muted">⚠️ To approve, first add at least one bike with its price below and click <b>Save shop</b>.</div><?php endif; ?>
      <?php endif; ?>
      <div class="actions"><button class="btn dark">Save comment</button></div>
    </form>
    <?php if ($comments): ?><div class="history"><?php foreach ($comments as $c): ?>
      <div class="cm<?= $c['approved'] ? ' ok' : '' ?>"><div class="muted"><?= h(date('d M Y, g:i A', strtotime($c['created_at']))) ?><?= $c['approved'] ? ' · ✅ Approved' : '' ?></div><?= nl2br(h($c['note'])) ?></div>
    <?php endforeach; ?></div><?php endif; ?>
  </div>
  <?php endif; ?>
  <form method="post" class="card form"><input type="hidden" name="csrf" value="<?= h($CSRF) ?>"><input type="hidden" name="act" value="shop_save"><input type="hidden" name="id" value="<?= $id ?>">
    <h3 style="margin-top:0">Shop details</h3>
    <div class="g2">
      <div><label>Shop name</label><input name="name" required value="<?= h($s['name']) ?>"></div>
      <div><label>City</label><select name="city"><?php foreach (CITY_KEYS as $k => $v): ?><option value="<?= $k ?>" <?= $s['city'] === $k ? 'selected' : '' ?>><?= $v ?></option><?php endforeach; ?></select></div>
      <div><label>Area / street</label><input name="area" required value="<?= h($s['area']) ?>"></div>
      <div><label>Location (latitude, longitude) – needed before it goes on the website</label><input name="loc" placeholder="11.93452, 79.82851" value="<?= h($loc) ?>"><small class="muted">Google Maps → right-click the shop → copy the numbers. <?php if ($loc): ?><a target="_blank" rel="noopener" href="https://www.google.com/maps?q=<?= h(rawurlencode($loc)) ?>">Check this pin ↗</a><?php endif; ?></small></div>
      <div><label>Phone</label><input name="phone" value="<?= h($s['phone']) ?>"></div>
      <div><label>WhatsApp (if different)</label><input name="whatsapp" value="<?= h($s['whatsapp']) ?>"></div>
      <div><label>Owner name</label><input name="owner_name" value="<?= h($s['owner_name']) ?>"></div>
      <div class="g2"><div><label>Opens</label><input type="time" name="open" required value="<?= h($s['open_time']) ?>"></div><div><label>Closes</label><input type="time" name="close" required value="<?= h($s['close_time']) ?>"></div></div>
      <div><label>Rating (0–5, optional)</label><input type="number" name="rating" min="0" max="5" step="0.1" value="<?= h($s['rating']) ?>"></div>
      <div><label>Status</label><select name="status">
        <?php foreach (['pending' => 'To call (not on website)', 'approved' => 'On website', 'hidden' => 'Hidden'] as $k => $v): if ($k === 'approved' && !$s['verified_at'] && $s['status'] !== 'approved') continue; ?>
        <option value="<?= $k ?>" <?= $s['status'] === $k ? 'selected' : '' ?>><?= $v ?></option><?php endforeach; ?></select>
        <?php if (!$s['verified_at'] && $s['status'] !== 'approved'): ?><small class="muted">To put it on the website, use the Contact &amp; notes box above.</small><?php endif; ?></div>
    </div>
    <label>Notes (address, sources – only you see these)</label><textarea name="notes" rows="4"><?= h($s['notes'] ?? '') ?></textarea>
    <h3>Bikes</h3>
    <div class="bikes" id="bikes">
      <div class="bh"><span>Type</span><span>Model</span><span>₹/day</span><span>₹/hour</span><span>Deposit ₹</span><span>Qty</span><span></span></div>
      <?php foreach ($bikes as $b): ?>
      <div class="br"><input type="hidden" name="bike_id[]" value="<?= (int)$b['id'] ?>">
        <select name="bike_type[]"><?php foreach (BIKE_TYPES as $t): ?><option <?= $b['type'] === $t ? 'selected' : '' ?>><?= $t ?></option><?php endforeach; ?></select>
        <input name="bike_model[]" placeholder="e.g. Honda Activa 6G" value="<?= h($b['model']) ?>">
        <input type="number" name="bike_day[]" min="1" value="<?= h($b['price_day']) ?>">
        <input type="number" name="bike_hr[]" min="0" value="<?= h($b['price_hour']) ?>">
        <input type="number" name="bike_dep[]" min="0" value="<?= h($b['deposit']) ?>">
        <input type="number" name="bike_qty[]" min="1" value="<?= h($b['qty']) ?>">
        <button type="button" class="btn sm ghost" onclick="rm(this)">✕</button></div>
      <?php endforeach; ?>
    </div>
    <button type="button" class="btn sm ghost" onclick="addBike()">+ Add bike</button>
    <div class="actions"><button class="btn">Save shop</button> <a class="btn ghost" href="?view=shops">Cancel</a></div>
  </form>
  <script>
  function addBike(){const r=document.querySelector('.br').cloneNode(true);r.querySelectorAll('input').forEach(i=>i.value=i.name==='bike_qty[]'?1:(i.name==='bike_id[]'?0:''));document.getElementById('bikes').appendChild(r);}
  function rm(b){const rows=document.querySelectorAll('.br');if(rows.length>1)b.parentNode.remove();else b.parentNode.querySelectorAll('input:not([type=hidden])').forEach(i=>i.value='');}
  </script>
  <?php if ($id && $nb):
      $q = $db->prepare('SELECT p.*, b.model bike_model FROM bike_papers p JOIN bikes b ON b.id=p.bike_id WHERE b.shop_id=? ORDER BY b.id, p.id'); $q->execute([$id]); $papers = $q->fetchAll();
      $RES = ['not_checked' => ['Not checked', 'pending'], 'ok' => ['✓ Papers OK', 'approved'], 'problem' => ['⚠️ Problem', 'refused'], 'not_found' => ['Not found', 'refused']]; ?>
  <div class="card" id="papers">
    <h3 style="margin-top:0">🛡️ Bike papers (number plates)</h3>
    <p class="muted" style="margin-top:0">Add each bike's number plate. <?= verify_enabled() ? 'Check online shows the owner, insurance date and any blacklist (stolen / police case) on government records.' : 'Online checks are off until the Cashfree keys are added on the server.' ?></p>
    <?php if ($papers): ?><table class="shops"><thead><tr><th>Number plate</th><th>Bike</th><th>Result</th><th>Details</th><th class="r">Manage</th></tr></thead><tbody>
    <?php foreach ($papers as $p): [$label, $cls] = $RES[$p['result']]; ?>
      <tr><td class="shop"><b><?= h($p['reg_no']) ?></b></td><td data-label="Bike"><?= h($p['bike_model']) ?></td>
      <td data-label="Result"><span class="st st-<?= $cls ?>"><?= $label ?></span></td>
      <td class="note" data-label="Details"><?php if ($p['checked_at']): ?>
        <?= $p['owner'] !== '' ? 'Owner: <b>' . h($p['owner']) . '</b><br>' : '' ?><?= $p['model'] !== '' ? h($p['model']) . '<br>' : '' ?>
        <?= $p['rc_status'] !== '' ? 'RC: ' . h($p['rc_status']) . ' · ' : '' ?><?= $p['insurance_upto'] !== '' ? 'Insurance till ' . h($p['insurance_upto']) : 'No insurance date' ?>
        <?= $p['blacklist'] !== '' ? '<br><b style="color:#8a1c12">Blacklist: ' . h($p['blacklist']) . '</b>' : '' ?>
        <br><span class="muted">Checked <?= h(date('d M Y', strtotime($p['checked_at']))) ?></span><?php else: ?><span class="muted">–</span><?php endif; ?></td>
      <td class="manage"><div class="btns">
        <?php if (verify_enabled()): ?><form method="post" class="inline"><input type="hidden" name="csrf" value="<?= h($CSRF) ?>"><input type="hidden" name="act" value="paper_check"><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="paper_id" value="<?= (int)$p['id'] ?>"><button class="btn sm ghost">🔎 Check online</button></form><?php endif; ?>
        <form method="post" class="inline" onsubmit="return confirm('Remove this number plate?')"><input type="hidden" name="csrf" value="<?= h($CSRF) ?>"><input type="hidden" name="act" value="paper_delete"><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="paper_id" value="<?= (int)$p['id'] ?>"><button class="btn sm ghost danger">Remove</button></form></div></td></tr>
    <?php endforeach; ?></tbody></table><?php endif; ?>
    <form method="post" class="inline btns" style="margin-top:12px"><input type="hidden" name="csrf" value="<?= h($CSRF) ?>"><input type="hidden" name="act" value="paper_add"><input type="hidden" name="id" value="<?= $id ?>">
      <select name="bike_id"><?php foreach ($bikes as $b): ?><option value="<?= (int)$b['id'] ?>"><?= h($b['model']) ?></option><?php endforeach; ?></select>
      <input name="reg_no" placeholder="Number plate, e.g. PY01AB1234" required maxlength="15" style="width:220px">
      <?php if (verify_enabled()): ?><button class="btn sm" name="check" value="1">Add &amp; check</button><?php endif; ?>
      <button class="btn sm<?= verify_enabled() ? ' ghost' : '' ?>">Add</button></form>
  </div>
  <?php endif; ?>

<?php elseif ($view === 'riders'):
    $f = $_GET['f'] ?? 'unverified';
    if (!in_array($f, ['unverified', 'verified', 'all'], true)) $f = 'unverified';
    $rc = $db->query('SELECT status, COUNT(*) n FROM riders GROUP BY status')->fetchAll(PDO::FETCH_KEY_PAIR);
    $rows = $db->query("SELECT * FROM (SELECT r.*, COUNT(b.id) nbook,
                               MIN(CASE WHEN b.status IN ('new','confirmed') AND b.pickup_date >= CURDATE() THEN b.pickup_date END) next_pickup
                        FROM riders r LEFT JOIN bookings b ON b.rider_id=r.id" . ($f === 'all' ? '' : ' WHERE r.status=' . $db->quote($f)) . "
                        GROUP BY r.id) x ORDER BY next_pickup IS NULL, next_pickup, created_at DESC LIMIT 500")->fetchAll(); ?>
  <div class="page-head"><h2>Riders</h2></div>
  <p class="help">Everyone who books is saved here as <b>not verified</b>. Call or WhatsApp them, check their driving licence, type the licence number and press Verify. Not verified riders can still book.
  <?php if (verify_enabled()): $used = (int)$db->query("SELECT COUNT(*) FROM verify_log WHERE created_at >= DATE_FORMAT(CURDATE(),'%Y-%m-01') AND result NOT LIKE 'ERROR%' AND result <> 'LINK'")->fetchColumn(); ?>
  <br>🟢 <b>Online checks are on.</b> Riders who type their licence while booking, or use DigiLocker, are verified automatically. You can also type licence + date of birth and press <b>Check online</b>. Paid checks this month: <b><?= $used ?></b>.
  <?php else: ?><br><span class="muted">Online checks (licence, DigiLocker) are off until the Cashfree keys are added on the server.</span><?php endif; ?></p>
  <div class="tabs"><?php foreach (['unverified' => 'Not verified', 'verified' => 'Verified', 'all' => 'All'] as $k => $v): $n = $k === 'all' ? array_sum($rc) : ($rc[$k] ?? 0); ?><a class="<?= $f === $k ? 'on' : '' ?>" href="?view=riders&f=<?= $k ?>"><?= $v ?> (<?= (int)$n ?>)</a><?php endforeach; ?></div>
  <?php if (!$rows): ?><p class="empty"><?= $f === 'unverified' ? 'No riders waiting to be verified.' : 'No riders here yet.' ?></p><?php else: ?>
  <table class="shops"><thead><tr><th>Rider</th><th>Bookings</th><th>Next pickup</th><?php if ($f === 'all'): ?><th>Status</th><?php endif; ?><th>Contact</th><th class="r">Driving licence</th></tr></thead><tbody>
  <?php foreach ($rows as $r): ?>
    <tr><td class="shop"><b><?= h($r['name']) ?></b><br><?= h($r['phone']) ?><br><span class="muted">First booked <?= h(date('d M Y', strtotime($r['created_at']))) ?></span></td>
    <td data-label="Bookings"><?= (int)$r['nbook'] ?></td>
    <td data-label="Next pickup"><?= $r['next_pickup'] ? '<b>' . h(date('D d M', strtotime($r['next_pickup']))) . '</b>' : '<span class="muted">None</span>' ?></td>
    <?php if ($f === 'all'): ?><td data-label="Status"><span class="st st-<?= h($r['status']) ?>"><?= $r['status'] === 'verified' ? '✓ Verified' : 'Not verified' ?></span></td><?php endif; ?>
    <td class="contact"><div class="btns"><a class="btn sm ghost" href="tel:<?= h($r['phone']) ?>">📞 Call</a><a class="btn sm ghost" target="_blank" rel="noopener" href="<?= h(wa_link($r['phone'], 'Hello ' . $r['name'] . ', this is GoLocal Wheels. To confirm your bike booking, please send a photo of your driving licence. Thank you! ' . GLW_PHONE)) ?>">💬 Ask for licence</a></div></td>
    <td class="manage"><form method="post" class="inline btns"><input type="hidden" name="csrf" value="<?= h($CSRF) ?>"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="f" value="<?= h($f) ?>">
      <?php if ($r['status'] === 'verified'): ?>
        <span><b><?= h($r['licence_no']) ?></b><br><span class="muted"><?= ['licence' => 'Checked online', 'digilocker' => 'DigiLocker', 'manual' => 'Checked by team'][$r['verify_method'] ?? ''] ?? 'Verified' ?> · <?= h(date('d M Y', strtotime($r['verified_at']))) ?></span>
        <?php if ($r['dl_name'] !== ''): ?><br><span class="muted">Name on licence: <?= h($r['dl_name']) ?><?= $r['dl_expiry'] ? ' · valid till ' . h($r['dl_expiry']) : '' ?></span><?php endif; ?></span>
        <input type="hidden" name="act" value="rider_unverify"><button class="btn sm ghost" onclick="return confirm('Set this rider back to not verified?')">Undo</button>
      <?php else: ?>
        <input type="hidden" name="act" value="rider_verify"><input name="licence_no" placeholder="Licence number" required minlength="8" maxlength="24" style="width:170px">
        <?php if (verify_enabled()): ?><input type="date" name="dob" title="Date of birth (for the online check)" style="width:150px"><button class="btn sm" name="mode" value="online">🔎 Check online</button><?php endif; ?>
        <button class="btn sm<?= verify_enabled() ? ' ghost' : '' ?>" name="mode" value="manual">✓ Verify</button>
      <?php endif; ?></form></td></tr>
  <?php endforeach; ?></tbody></table>
  <?php endif; ?>

<?php elseif ($view === 'pgs'):
    $f = $_GET['f'] ?? 'to_contact';
    if ($f !== 'all' && !isset(PG_STATUSES[$f])) $f = 'to_contact';
    $pc = $db->query('SELECT status, COUNT(*) n FROM pgs GROUP BY status')->fetchAll(PDO::FETCH_KEY_PAIR);
    $rows = $db->query("SELECT p.*, (SELECT note FROM pg_comments WHERE pg_id=p.id ORDER BY id DESC LIMIT 1) last_note,
                               (SELECT created_at FROM pg_comments WHERE pg_id=p.id ORDER BY id DESC LIMIT 1) last_at,
                               (SELECT COUNT(*) FROM pg_comments WHERE pg_id=p.id) ncomments
                        FROM pgs p" . ($f === 'all' ? '' : ' WHERE p.status=' . $db->quote($f)) . " ORDER BY p.city DESC, p.name")->fetchAll(); ?>
  <div class="page-head"><h2>PG owners</h2><div class="btns"><a class="btn" href="?view=pg">+ Add PG</a></div></div>
  <p class="help">PG owners you want as partners. Only you see this list – it never shows on the website.</p>
  <div class="tabs"><?php foreach (PG_STATUSES + ['all' => 'All'] as $k => $v): $n = $k === 'all' ? array_sum($pc) : ($pc[$k] ?? 0); ?><a class="<?= $f === $k ? 'on' : '' ?>" href="?view=pgs&f=<?= $k ?>"><?= h($v) ?> (<?= (int)$n ?>)</a><?php endforeach; ?></div>
  <?php if (!$rows): ?><p class="empty">No PGs here yet. Click “+ Add PG” to add one.</p><?php else: ?>
  <table class="shops"><thead><tr><th>PG</th><th>City</th><th>Last note</th><?php if ($f === 'all'): ?><th>Status</th><?php endif; ?><th>Contact</th><th class="r">Manage</th></tr></thead><tbody>
  <?php foreach ($rows as $p): ?>
    <tr><td class="shop"><b><?= h($p['name']) ?></b><?= $p['owner_name'] ? ' <span class="muted">· ' . h($p['owner_name']) . '</span>' : '' ?><br><span class="muted"><?= h($p['area']) ?></span><br>
      <?php if ($p['phone']): ?><?= h($p['phone']) ?><?= wa_number($p['whatsapp'] ?: $p['phone']) === '' ? ' <span class="tag">landline – call</span>' : '' ?><?php else: ?><span class="muted">No phone yet</span><?php endif; ?></td>
    <td data-label="City"><?= h(CITY_KEYS[$p['city']] ?? $p['city']) ?></td>
    <td class="note" data-label="Last note"><?php if ($p['last_note']): ?><?= h(mb_strimwidth($p['last_note'], 0, 90, '…')) ?><br><span class="muted"><?= h(date('d M, g:i A', strtotime($p['last_at']))) ?> · <?= (int)$p['ncomments'] ?> note(s)</span><?php else: ?><span class="muted">Not contacted yet</span><?php endif; ?></td>
    <?php if ($f === 'all'): ?><td data-label="Status"><span class="st st-pg-<?= h($p['status']) ?>"><?= h(PG_STATUSES[$p['status']]) ?></span></td><?php endif; ?>
    <td class="contact"><div class="btns"><?= contact_buttons($p, $CSRF, 'wa_pg') ?: '<span class="muted">Add a phone number</span>' ?></div></td>
    <td class="manage"><div class="btns">
      <a class="btn sm ghost" href="?view=pg&id=<?= (int)$p['id'] ?>#calls">📝 Notes</a>
      <a class="btn sm ghost" href="?view=pg&id=<?= (int)$p['id'] ?>">Edit</a>
      <form method="post" class="inline" onsubmit="return confirm('Delete this PG and all its notes?')"><input type="hidden" name="csrf" value="<?= h($CSRF) ?>"><input type="hidden" name="act" value="pg_delete"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>"><button class="btn sm ghost danger">Delete</button></form></div></td></tr>
  <?php endforeach; ?></tbody></table>
  <?php endif; ?>

<?php elseif ($view === 'pg'):
    $id = (int)($_GET['id'] ?? 0);
    $p = ['city' => 'pondy', 'name' => '', 'area' => '', 'phone' => '', 'whatsapp' => '', 'owner_name' => '', 'status' => 'to_contact', 'notes' => ''];
    $comments = [];
    if ($id) {
        $q = $db->prepare('SELECT * FROM pgs WHERE id=?'); $q->execute([$id]); $p = $q->fetch() ?: $p;
        $q = $db->prepare('SELECT * FROM pg_comments WHERE pg_id=? ORDER BY id DESC'); $q->execute([$id]); $comments = $q->fetchAll();
    }
    if (!empty($_SESSION['form'])) { $F = $_SESSION['form']; unset($_SESSION['form']);
        foreach (['city', 'name', 'area', 'phone', 'whatsapp', 'owner_name', 'status', 'notes'] as $k) $p[$k] = $F[$k] ?? $p[$k]; } ?>
  <div class="row"><h2><?= $id ? h($p['name']) : 'Add PG' ?></h2><a class="btn sm ghost" href="?view=pgs">← All PGs</a></div>
  <?php if ($id): ?>
  <div class="card" id="calls">
    <div class="row"><h3 style="margin:0">💬 Contact &amp; notes</h3><span class="st st-pg-<?= h($p['status']) ?>"><?= h(PG_STATUSES[$p['status']] ?? '') ?></span></div>
    <?php if ($p['phone']): ?><div class="actions" style="margin:8px 0 4px"><?= contact_buttons($p + ['id' => $id], $CSRF, 'wa_pg') ?> <button type="button" class="btn sm ghost" onclick="waCopy(this)">📋 Copy message</button></div><?php endif; ?>
    <p class="muted" style="margin:6px 0 10px"><?= $p['phone'] ? 'Phone: <b>' . h($p['phone']) . '</b> · After they reply, write what they said below.' : 'No phone number yet – add it below.' ?></p>
    <form method="post" class="form"><input type="hidden" name="csrf" value="<?= h($CSRF) ?>"><input type="hidden" name="act" value="pg_comment"><input type="hidden" name="id" value="<?= $id ?>">
      <textarea name="note" rows="3" required placeholder="What did they say? e.g. “Spoke to owner Ravi – 40 students, interested in the rental partnership, call back Monday.”"></textarea>
      <div class="g2"><div><label>Status after this call</label><select name="status"><?php foreach (PG_STATUSES as $k => $v): ?><option value="<?= $k ?>" <?= $p['status'] === $k ? 'selected' : '' ?>><?= h($v) ?></option><?php endforeach; ?></select></div></div>
      <div class="actions"><button class="btn dark">Save note</button></div>
    </form>
    <?php if ($comments): ?><div class="history"><?php foreach ($comments as $c): ?>
      <div class="cm"><div class="muted"><?= h(date('d M Y, g:i A', strtotime($c['created_at']))) ?></div><?= nl2br(h($c['note'])) ?></div>
    <?php endforeach; ?></div><?php endif; ?>
  </div>
  <?php endif; ?>
  <form method="post" class="card form"><input type="hidden" name="csrf" value="<?= h($CSRF) ?>"><input type="hidden" name="act" value="pg_save"><input type="hidden" name="id" value="<?= $id ?>">
    <h3 style="margin-top:0">PG details</h3>
    <div class="g2">
      <div><label>PG name</label><input name="name" required value="<?= h($p['name']) ?>"></div>
      <div><label>City</label><select name="city"><?php foreach (CITY_KEYS as $k => $v): ?><option value="<?= $k ?>" <?= $p['city'] === $k ? 'selected' : '' ?>><?= $v ?></option><?php endforeach; ?></select></div>
      <div><label>Area / street</label><input name="area" value="<?= h($p['area']) ?>"></div>
      <div><label>Owner name</label><input name="owner_name" value="<?= h($p['owner_name']) ?>"></div>
      <div><label>Phone</label><input name="phone" value="<?= h($p['phone']) ?>"></div>
      <div><label>WhatsApp (if different)</label><input name="whatsapp" value="<?= h($p['whatsapp']) ?>"></div>
      <div><label>Status</label><select name="status"><?php foreach (PG_STATUSES as $k => $v): ?><option value="<?= $k ?>" <?= $p['status'] === $k ? 'selected' : '' ?>><?= h($v) ?></option><?php endforeach; ?></select></div>
    </div>
    <label>Notes (address, number of rooms – only you see these)</label><textarea name="notes" rows="4"><?= h($p['notes'] ?? '') ?></textarea>
    <div class="actions"><button class="btn">Save PG</button> <a class="btn ghost" href="?view=pgs">Cancel</a></div>
  </form>

<?php elseif ($view === 'account'): ?>
  <h2>Change password</h2>
  <form method="post" class="card form narrow"><input type="hidden" name="csrf" value="<?= h($CSRF) ?>"><input type="hidden" name="act" value="password">
    <label>Current password</label><input type="password" name="old" required autocomplete="current-password">
    <label>New password (at least 10 characters)</label><input type="password" name="new" required minlength="10" autocomplete="new-password">
    <label>New password again</label><input type="password" name="new2" required minlength="10" autocomplete="new-password">
    <div class="actions"><button class="btn">Change password</button></div></form>
<?php endif; ?>
</main>
<?php page_foot();

/* ---------------- contact buttons for a shop: WhatsApp (mobiles only) + Call ---------------- */
function contact_buttons(array $s, string $csrf, string $act = 'wa_shop'): string {
    if (empty($s['phone'])) return '';
    $out = '';
    if (wa_number($s['whatsapp'] ?: $s['phone']) !== '') {
        $out .= '<form method="post" action="admin.php" class="inline" target="_blank" onsubmit="waCopy()">'
              . '<input type="hidden" name="csrf" value="' . h($csrf) . '"><input type="hidden" name="act" value="' . h($act) . '">'
              . '<input type="hidden" name="id" value="' . (int)$s['id'] . '"><button class="btn sm">💬 WhatsApp</button></form> ';
    }
    return $out . '<a class="btn sm ghost" href="tel:' . h(digits($s['phone'])) . '">📞 Call</a>';
}

/* ---------------- layout ---------------- */
function page_head(string $title): void { ?><!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex">
<title><?= h($title) ?> – GoLocal Wheels</title><link rel="icon" href="/favicon.ico" sizes="any"><link rel="icon" type="image/png" sizes="32x32" href="/icons/favicon-32.png"><link rel="apple-touch-icon" href="/icons/apple-touch-icon.png">
<style>
:root{--ink:#14100c;--orange:#d2461f;--mustard:#e8a21e;--muted:#667085;--line:#e6e1d6;--bg:#fbf8f1;--soft:#f6f2e9;--r:12px;--h:36px}
*{box-sizing:border-box}
body{margin:0;font-family:system-ui,-apple-system,"Segoe UI",sans-serif;background:var(--bg);color:var(--ink);font-size:15px;line-height:1.45}
a{color:inherit}
/* header */
header{position:sticky;top:0;z-index:10;background:var(--ink);color:#fff;padding:10px 24px;display:flex;justify-content:space-between;align-items:center;gap:16px;border-bottom:3px solid var(--orange)}
.logo{font-weight:800;font-size:20px;display:flex;align-items:center;gap:8px;white-space:nowrap}.logo img{height:34px}.logo small{font-weight:500;color:#aaa;font-size:13px}
.go{color:var(--orange)}.wh{color:var(--mustard)}
nav{display:flex;gap:4px;overflow-x:auto;scrollbar-width:none}nav::-webkit-scrollbar{display:none}
nav a{color:#fff;text-decoration:none;padding:8px 12px;border-radius:10px;white-space:nowrap;display:inline-flex;align-items:center;gap:6px}nav a.on,nav a:hover{background:#ffffff1f}
.badge{background:var(--orange);color:#fff;border-radius:999px;padding:1px 7px;font-size:12px;line-height:1.4}
/* page */
main{max-width:1160px;margin:0 auto;padding:28px 24px 48px}
h2{margin:0;font-size:24px;letter-spacing:-.2px}h3{margin:0;font-size:18px}.form h3{margin:28px 0 4px}
[id]{scroll-margin-top:84px}
.page-head{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:20px}
main > .row:first-child{margin-bottom:20px}.row h2{margin:0}
.help{color:var(--muted);font-size:13px;margin:0 0 16px}
.card{background:#fff;border:1px solid var(--line);border-radius:14px;padding:20px;margin-bottom:16px}
.row{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap}
.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:12px 20px;margin:16px 0;font-size:14px}
.muted{color:var(--muted);font-size:13px}.code{font-size:17px}.total{font-size:22px;font-weight:800}
.st{display:inline-block;font-size:12px;padding:2px 10px;border-radius:999px;font-weight:600;background:#eee;white-space:nowrap}
.st-new{background:#fde7b0}.st-confirmed,.st-approved{background:#d6f0e0;color:#1d6b45}.st-completed,.st-picked_up{background:#dde7fb;color:#1a56b8}.st-cancelled,.st-hidden,.st-refused{background:#f3d6d2;color:#8a1c12}.st-pending{background:#fde7b0}
.danger-zone{margin-top:28px;border-color:#f3d6d2}.danger-zone summary{cursor:pointer;font-weight:600;color:#8a1c12}.danger-zone input{max-width:160px}
.btn.danger-solid{background:#b42318;color:#fff;border-color:#b42318}
.st-verified{background:#d6f0e0;color:#1d6b45}.st-unverified{background:#fde7b0;color:#7a4b00;text-decoration:none;display:inline-block;margin-top:4px}
.st-pg-to_contact{background:#fde7b0}.st-pg-interested{background:#dde7fb;color:#1a56b8}.st-pg-partner{background:#d6f0e0;color:#1d6b45}.st-pg-not_interested{background:#eee;color:#555}
.tag{display:inline-block;font-size:11px;background:#eee;border-radius:6px;padding:1px 6px;color:var(--muted);white-space:nowrap}
/* buttons & fields: one height everywhere */
.actions,.btns{display:flex;gap:8px;flex-wrap:wrap;align-items:center}.actions{margin-top:12px}
.btn{display:inline-flex;align-items:center;justify-content:center;gap:6px;min-height:40px;padding:0 16px;border-radius:10px;border:1px solid transparent;background:var(--mustard);color:var(--ink);font:inherit;font-weight:600;text-decoration:none;cursor:pointer;white-space:nowrap;transition:filter .15s,background .15s}
.btn:hover{filter:brightness(.96)}
.btn.sm{min-height:var(--h);padding:0 12px;font-size:13.5px}.btn.ghost{background:#fff;border-color:var(--line)}.btn.ghost:hover{background:var(--soft);filter:none}
.btn.dark{background:var(--ink);color:#fff}.btn.danger{color:#b42318}.btn.danger:hover{background:#fdecea}
form.inline{display:inline-flex;gap:8px;align-items:center;flex-wrap:wrap;margin:0}
input,select,textarea{padding:8px 10px;border:1px solid var(--line);border-radius:10px;font:inherit;background:#fff;max-width:100%;color:var(--ink)}
input,select{min-height:var(--h)}
input:focus,select:focus,textarea:focus{outline:2px solid #e8a21e55;border-color:var(--mustard)}
.form label{display:block;font-size:13px;color:var(--muted);margin:14px 0 6px}.form input,.form select,.form textarea{width:100%}.form input,.form select{min-height:40px}
.g2{display:grid;grid-template-columns:1fr 1fr;gap:0 16px}
.bikes{display:flex;flex-direction:column;gap:8px;margin:10px 0}.bh,.br{display:grid;grid-template-columns:130px 1fr 80px 80px 90px 60px 40px;gap:8px;align-items:center}
.bh{font-size:12px;color:var(--muted)}.br input,.br select{width:100%}
/* tables */
table{width:100%;border-collapse:separate;border-spacing:0;background:#fff;border:1px solid var(--line);border-radius:14px;overflow:hidden}
th,td{text-align:left;padding:14px 16px;border-bottom:1px solid var(--line);vertical-align:middle;font-size:14px}
tbody tr:last-child td{border-bottom:none}tbody tr:hover td{background:#fffdf8}
th{background:var(--soft);font-size:12px;font-weight:700;color:var(--muted);text-transform:uppercase;letter-spacing:.4px;padding-top:11px;padding-bottom:11px}
th.r{text-align:right}td.manage .btns{justify-content:flex-end;flex-wrap:nowrap}td.contact .btns{flex-wrap:nowrap}
td.shop b{font-size:15px}td.shop{line-height:1.5}
td.contact{white-space:nowrap}td.manage{white-space:nowrap;width:1%}
.nowrap{white-space:nowrap}
/* filters */
.tabs{display:flex;gap:8px;margin-bottom:16px;overflow-x:auto;scrollbar-width:none;padding-bottom:2px}.tabs::-webkit-scrollbar{display:none}
.tabs a{padding:7px 14px;border-radius:999px;border:1px solid var(--line);text-decoration:none;color:var(--ink);background:#fff;font-size:14px;white-space:nowrap}.tabs a:hover{background:var(--soft)}.tabs a.on{background:var(--ink);color:#fff;border-color:var(--ink)}
/* messages */
.flash{display:flex;gap:12px;align-items:center;flex-wrap:wrap;padding:12px 16px;border-radius:var(--r);margin-bottom:16px}.flash .grow{flex:1 1 260px}
.good{background:#e8f7ef;color:#1d6b45}.bad{background:#fdecea;color:#8a1c12}.warn{background:#fff4d6;color:#7a5600}
.empty{color:var(--muted);padding:32px;text-align:center;background:#fff;border:1px dashed var(--line);border-radius:14px}
.login{max-width:380px;margin:12vh auto;background:#fff;border:1px solid var(--line);border-radius:16px;padding:28px}.login h1{margin:0}.login label{display:block;font-size:13px;color:var(--muted);margin:14px 0 6px}.login input{width:100%;min-height:40px}.login .btn{width:100%;margin-top:18px}
.narrow{max-width:440px}
.note{max-width:260px;font-size:13px}
.approve{display:flex!important;gap:10px;align-items:flex-start;color:var(--ink)!important;font-size:14px!important;background:#e8f7ef;padding:12px 14px;border-radius:10px;margin:12px 0}.approve input{width:auto!important;min-height:0;margin-top:3px}
.history{margin-top:16px;display:flex;flex-direction:column;gap:8px}.cm{border-left:3px solid var(--line);padding:8px 12px;background:#faf8f3;border-radius:6px;font-size:14px}.cm.ok{border-left-color:#2e9e6a;background:#eef8f2}
/* dashboard */
.stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:16px;margin-bottom:24px}
.stat{display:flex;flex-direction:column;gap:4px;background:#fff;border:1px solid var(--line);border-radius:14px;padding:18px 20px;text-decoration:none;color:var(--ink);transition:border-color .15s,box-shadow .15s,transform .15s}
.stat:hover{border-color:var(--mustard);box-shadow:0 6px 18px #14100c12;transform:translateY(-1px)}
.stat .n{font-size:30px;font-weight:800;letter-spacing:-.5px;line-height:1.1}.stat .l{font-weight:600;font-size:14px}.stat .s{color:var(--muted);font-size:12.5px}
.stat.hot{border-color:#f3b54a;background:#fffaf0}.stat.hot .n{color:var(--orange)}.stat.good-stat .n{color:#1d6b45}
.dash-cols{display:grid;grid-template-columns:1fr 1fr;gap:16px}.dash-cols .card{margin:0}
.card-head{margin-bottom:8px}.card-head a{text-decoration:none}.card-head a:hover{color:var(--ink)}
.li{display:flex;justify-content:space-between;gap:12px;padding:12px 0;border-top:1px solid var(--line);text-decoration:none;color:var(--ink);font-size:14px}
.li:first-of-type{border-top:none}a.li:hover b{text-decoration:underline}.li .r{text-align:right;white-space:nowrap;flex-shrink:0}.li .r .st{margin-top:4px}
.login-brand{display:flex;align-items:center;gap:14px}.login-brand img{border-radius:14px}.login-brand h1{font-size:24px}.login-brand p{margin:2px 0 0}
.login-hint{color:var(--muted);font-size:14px;margin:18px 0 4px}
#navbar-progress{position:fixed;top:0;left:0;height:3px;width:0;background:var(--mustard);z-index:100;opacity:0;transition:width .2s,opacity .2s}#navbar-progress.on{opacity:1;width:80%;transition:width 4s cubic-bezier(.1,.6,.2,1)}
/* phones */
@media(max-width:760px){
  header{padding:10px 16px 6px;flex-wrap:wrap;gap:6px}.logo small{display:none}nav{width:100%;margin:0 -6px}
  main{padding:20px 16px 40px}h2{font-size:22px}
  .g2{grid-template-columns:1fr}
  .bh{display:none}.br{grid-template-columns:1fr 1fr;border:1px solid var(--line);padding:10px;border-radius:10px}
  .card{padding:16px}
  table.shops,table.shops tbody,table.shops tr,table.shops td{display:block;width:auto}
  table.shops{border:none;background:none;border-radius:0}
  table.shops thead{display:none}
  table.shops tr{background:#fff;border:1px solid var(--line);border-radius:14px;padding:14px 16px;margin-bottom:12px}
  table.shops tbody tr:hover td{background:none}
  table.shops td{border:none;padding:4px 0;max-width:none}
  table.shops td[data-label]{display:flex;gap:12px;font-size:14px}
  table.shops td[data-label]::before{content:attr(data-label);color:var(--muted);font-size:13px;min-width:78px}
  table.shops td.shop{padding-bottom:8px}
  table.shops td.contact,table.shops td.manage{padding-top:10px;white-space:normal;width:auto}
  table.shops td.manage .btns,table.shops td.contact .btns{justify-content:flex-start;flex-wrap:wrap}
  table.shops td.manage{border-top:1px solid var(--line);margin-top:10px}
  .status-form{width:100%}.status-form select,.status-form input{flex:1 1 140px}
  .flash{align-items:flex-start}
  [id]{scroll-margin-top:118px}
  .stats{grid-template-columns:1fr 1fr;gap:12px}.stat{padding:14px 16px}.stat .n{font-size:24px}.stat:last-child:nth-child(odd){grid-column:1 / -1}
  .dash-cols{grid-template-columns:1fr}
}
</style></head><body>
<?php }
function page_foot(): void {
    if (!empty($_SESSION['admin_id'])) { ?>
<textarea id="wa-msg" hidden><?= h(shop_intro_message()) ?></textarea>
<script>
/* Copy the WhatsApp message (pasting keeps the emojis). With a button: just copy. From a WhatsApp form: copy, then reload to show the note. */
function waCopy(btn){
  const t=document.getElementById('wa-msg').value;
  const done=()=>{ if(btn){ const o=btn.textContent; btn.textContent='✓ Copied – paste in WhatsApp'; setTimeout(()=>btn.textContent=o,2500); } };
  try{ navigator.clipboard.writeText(t).then(done,()=>{}); }catch(e){}
  if(!btn) setTimeout(()=>location.reload(),1500);
}
/* Fast page switching: start loading a page when the pointer is on its link, then swap it in without a full reload. */
(function(){
  if(window.__fastNav) return; window.__fastNav=1;
  const cache=new Map(), TTL=15000;
  const bar=document.createElement('div'); bar.id='navbar-progress'; document.documentElement.appendChild(bar);
  function target(a){
    if(!a||!a.href||a.target||a.hasAttribute('download')||a.hasAttribute('data-full')) return null;
    const u=new URL(a.href,location.href);
    if(u.origin!==location.origin||u.pathname!==location.pathname||u.searchParams.has('do')) return null;
    if(u.hash&&u.search===location.search) return null;      // jump inside this page
    return u;
  }
  function load(url){
    const c=cache.get(url); if(c&&Date.now()-c.t<TTL) return c.p;
    const p=fetch(url,{credentials:'same-origin'}).then(r=>r.text().then(t=>({t,url:r.url,ok:r.ok&&(r.headers.get('content-type')||'').includes('text/html')})));
    cache.set(url,{p,t:Date.now()}); p.catch(()=>cache.delete(url)); return p;
  }
  let hov;
  document.addEventListener('mouseover',e=>{const u=target(e.target.closest&&e.target.closest('a')); if(!u) return; clearTimeout(hov); hov=setTimeout(()=>load(u.href),60);},{passive:true});
  document.addEventListener('touchstart',e=>{const u=target(e.target.closest&&e.target.closest('a')); if(u) load(u.href);},{passive:true});
  async function show(href,push){
    bar.className='on';
    try{
      const r=await load(href); cache.delete(href);
      if(!r.ok){ location.href=href; return; }
      const doc=new DOMParser().parseFromString(r.t,'text/html');
      document.title=doc.title; document.body.innerHTML=doc.body.innerHTML;
      document.body.querySelectorAll('script').forEach(o=>{const n=document.createElement('script'); for(const at of o.attributes) n.setAttribute(at.name,at.value); n.text=o.text; o.replaceWith(n);});
      if(push) history.pushState({fast:1},'',r.url);
      const h=new URL(r.url).hash, el=h&&document.getElementById(h.slice(1));
      el?el.scrollIntoView():window.scrollTo(0,0);
      cache.clear();
    }catch(err){ location.href=href; return; }
    bar.className='';
  }
  document.addEventListener('click',e=>{
    if(e.defaultPrevented||e.button||e.metaKey||e.ctrlKey||e.shiftKey||e.altKey) return;
    const u=target(e.target.closest&&e.target.closest('a')); if(!u) return;
    e.preventDefault(); show(u.href,true);
  });
  history.replaceState({fast:1},'',location.href);
  window.addEventListener('popstate',()=>show(location.href,false));
})();
</script>
<?php }
    echo '</body></html>';
}
