<?php
require_once 'config.php';

$methodLabels   = ['cash' => 'Pay at the store', 'ewallet' => 'E-wallet', 'bank' => 'Online banking'];
$providerLabels = ['gcash' => 'GCash', 'maya' => 'Maya', 'bdo' => 'BDO', 'bpi' => 'BPI', 'unionbank' => 'UnionBank'];

if (!function_exists('h')) {<?php
require_once 'config.php';

$methodLabels   = ['cash' => 'Pay at the store', 'ewallet' => 'E-wallet', 'bank' => 'Online banking'];
$providerLabels = ['gcash' => 'GCash', 'maya' => 'Maya', 'bdo' => 'BDO', 'bpi' => 'BPI', 'unionbank' => 'UnionBank'];

if (!function_exists('h')) {
    function h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
}
if (!function_exists('money')) {
    function money($v): string { return '₱' . number_format((float)$v, 2); }
}

$code  = strtoupper(trim($_POST['code'] ?? $_GET['code'] ?? ''));
$email = trim($_POST['email'] ?? '');
$isNew = !empty($_GET['new']);
$b = null;
$error = '';

if ($code !== '') {
    $st = $pdo->prepare('SELECT * FROM appointments WHERE booking_code = ?');
    $st->execute([$code]);
    $row = $st->fetch();
    $fromSession = $row && !empty($_SESSION['last_booking_code']) && hash_equals((string)$_SESSION['last_booking_code'], (string)$row['booking_code']);
    $emailMatches = $row && $email !== '' && strcasecmp($email, $row['email']) === 0;
    if ($row && ($fromSession || $emailMatches)) {
        $b = $row;
    } elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $error = 'No booking found with that code and email.';
    }
}

$items = [];
$timeline = [];
$statusBanner = null;

if ($b) {
    $st = $pdo->prepare('SELECT item_type, item_name, unit_price, line_total, duration_minutes FROM appointment_items WHERE appointment_id = ? ORDER BY id');
    $st->execute([$b['id']]);
    $items = $st->fetchAll();
    if (!$items && !empty($b['service_id'])) {
        $sv = $pdo->prepare('SELECT name, price, duration_minutes FROM services WHERE id = ?');
        $sv->execute([$b['service_id']]);
        if ($r = $sv->fetch()) {
            $items[] = ['item_type' => 'service', 'item_name' => $r['name'], 'unit_price' => $r['price'], 'line_total' => $b['total_price'], 'duration_minutes' => $r['duration_minutes']];
        }
    }

    $status    = $b['status'];
    $method    = $b['payment_method'] ?? 'cash';
    $payState  = $b['payment_status'] ?? 'unpaid';
    $cancelled = $status === 'Cancelled';
    $confirmed = in_array($status, ['Confirmed', 'Completed'], true);
    $completed = $status === 'Completed';
    $payDone   = in_array($payState, ['verified', 'refunded'], true) || $confirmed;
    $total     = (float)$b['total_price'];
    $due       = (float)$b['amount_due'];
    $balance   = max($total - $due, 0);
    $isFull    = ($method !== 'cash' && $balance <= 0.01);

    if ($method === 'cash') {
        $step2Title = 'Check your email';
        $step2Desc  = 'Check your email for your booking confirmation.';
    } else {
        $step2Title = 'Payment verification';
        $step2Desc  = $payDone ? 'Payment verified.' : 'Checking your uploaded receipt.';
    }

    $timeline = [
        ['Request received', 'Booking details logged.', true, false],
        [$step2Title, $step2Desc, $payDone, !$payDone && !$cancelled],
        ['Booking confirmed', 'Your schedule is reserved.', $confirmed, $payDone && !$confirmed && !$cancelled],
    ];

    if ($cancelled) {
        $statusBanner = ['bad', 'Booking cancelled', 'Please contact the spa if you have questions.'];
    } elseif ($completed) {
        $statusBanner = ['good', 'Visit completed', 'Thank you for relaxing with Bella Vista.'];
    } elseif ($confirmed) {
        $statusBanner = ['good', 'Booking confirmed', 'Please arrive 10 minutes before your schedule.'];
    }
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Track Booking | Bella Vista Oasis Spa</title>
<link rel="stylesheet" href="assets/style.css">
<style>
body { background:#f7f1e8; }
.trk { max-width:860px; margin:0 auto; padding:42px 24px 72px; color:#3f2d20; }
.trk .eyebrow { font-size:11px; letter-spacing:.25em; text-transform:uppercase; color:#b58a52; }
.trk h1 { margin:6px 0 6px; font-family:"Cormorant Garamond", Georgia, serif; font-weight:600; font-size:40px; line-height:1.1; }
.trk p.lead { margin:0 0 24px; color:#7a6a5c; font-size:15px; }

.card { background:#fffdf9; border:1px solid #e8dccb; border-radius:22px; padding:24px 28px; margin-bottom:18px; }
.card h2 { margin:0 0 14px; font-family:"Cormorant Garamond", Georgia, serif; font-size:23px; font-weight:600; }

.lookup { display:grid; grid-template-columns:1fr 1fr auto; gap:14px; align-items:end; }
.lookup label { font-size:13px; font-weight:500; display:block; }
.lookup input { width:100%; margin-top:6px; font:inherit; padding:12px 18px; border:1px solid #d9cfc2; border-radius:999px; background:#fff; color:#3f2d20; }
.lookup input:focus { outline:2px solid rgba(100,133,104,.35); border-color:#648568; }

.btn { font:inherit; font-size:12.5px; font-weight:600; letter-spacing:.12em; text-transform:uppercase; padding:13px 26px; border:0; border-radius:999px; background:#5a4030; color:#fff; cursor:pointer; text-decoration:none; display:inline-flex; align-items:center; justify-content:center; gap:8px; transition:background .15s; }
.btn:hover { background:#46301f; }
.btn-outline { background:transparent; border:1px solid #cdbfae; color:#5a4030; }
.btn-outline:hover { background:#f3ebdf; }

.err { background:#fbeceb; color:#b83232; border:1px solid #f0c9c6; border-radius:14px; padding:12px 16px; margin-bottom:16px; font-size:14px; }
.notice { border-radius:18px; padding:16px 22px; margin-bottom:18px; border:1px solid; font-size:14px; }
.notice h3 { margin:0 0 3px; font-size:16px; }
.notice p { margin:0; line-height:1.5; }
.notice.good { background:#eaf1e8; border-color:#cfe0cc; color:#34583a; }
.notice.warn { background:#fbf1dc; border-color:#f0dcae; color:#7d5a17; }
.notice.bad  { background:#fbeceb; border-color:#f0c9c6; color:#8f2a2a; }

.codebox { display:flex; justify-content:space-between; align-items:center; gap:16px; flex-wrap:wrap; }
.code-left small { display:block; color:#8b7a6a; font-size:11px; letter-spacing:.16em; text-transform:uppercase; margin-bottom:2px; }
.code-row { display:flex; align-items:center; gap:10px; flex-wrap:wrap; }
.code-row strong { font-size:26px; letter-spacing:.06em; font-family:"Cormorant Garamond", Georgia, serif; }
.copy-btn { display:inline-flex; align-items:center; gap:5px; padding:6px 14px; font:inherit; font-size:12px; font-weight:500; border-radius:999px; border:1px solid #d9cfc2; background:#f7f1e8; color:#5a4030; cursor:pointer; transition:all .15s; }
.copy-btn:hover { background:#ede3d4; border-color:#bfa98e; }
.copy-btn.copied { background:#648568; border-color:#648568; color:#fff; }

.badge { display:inline-block; padding:5px 15px; border-radius:999px; font-size:12.5px; font-weight:500; }
.s-pending { background:#fbf1dc; color:#b9842b; }
.s-confirmed { background:#eaf1e8; color:#648568; }
.s-completed { background:#e8eff5; color:#4a6a86; }
.s-cancelled { background:#fbeceb; color:#b83232; }

.tl { list-style:none; margin:0; padding:0; display:grid; gap:0; }
.tl li { position:relative; padding:0 0 20px 44px; }
.tl li:last-child { padding-bottom:0; }
.tl li::before { content:""; position:absolute; left:13px; top:28px; bottom:0; width:2px; background:#e8dccb; }
.tl li:last-child::before { display:none; }
.tl .dot { position:absolute; left:0; top:0; width:28px; height:28px; border-radius:50%; border:2px solid #d9cfc2; background:#fffdf9; display:flex; align-items:center; justify-content:center; font-size:12px; color:#a09283; }
.tl li.done .dot { background:#648568; border-color:#648568; color:#fff; }
.tl li.done::before { background:#648568; }
.tl li.now .dot { border-color:#b9842b; color:#b9842b; box-shadow:0 0 0 4px rgba(185,132,43,.15); }
.tl strong { display:block; font-size:14.5px; }
.tl span { color:#8b7a6a; font-size:13px; }

.grid2 { display:grid; grid-template-columns:1fr 1fr; gap:18px; }
.rows { margin:0; }
.rows div { display:flex; justify-content:space-between; gap:16px; padding:10px 0; border-top:1px solid #f0e7da; font-size:14px; }
.rows div:first-child { border-top:0; }
.rows dt { color:#8b7a6a; }
.rows dd { margin:0; font-weight:600; text-align:right; }
.rows .sub dt, .rows .sub dd { font-weight:400; font-size:13px; }
.rows .total dd { font-size:17px; color:#5a4030; }

.actions-bar { display:flex; gap:12px; flex-wrap:wrap; margin-top:22px; }

@media (max-width:760px) {
    .lookup, .grid2 { grid-template-columns:1fr; }
    .trk h1 { font-size:32px; }
    .card { padding:20px; }
}
@media (max-width:480px) {
    input, select, button { font-size:16px; }
}
</style>
</head>
<body>
<header class="site-header">
    <a class="brand" href="index.php">
        <span class="brand-mark">✦</span>
        <span>BELLA VISTA <small>OASIS SPA</small></span>
    </a>
    <nav class="nav-links">
        <a href="book.php">Book an appointment</a>
        <a href="index.php">← Back to website</a>
    </nav>
</header>

<main class="trk">
<?php if (!$b): ?>
    <div class="eyebrow">Booking status</div>
    <h1>Track my booking</h1>
    <p class="lead">Enter your booking code and email to check your reservation.</p>
    <form class="card" method="post">
        <?php if ($error): ?><div class="err"><?= h($error) ?></div><?php endif; ?>
        <div class="lookup">
            <label>Booking code<input type="text" name="code" value="<?= h($code) ?>" placeholder="e.g. BV261120ABC123" required></label>
            <label>Email address<input type="email" name="email" value="<?= h($email) ?>" placeholder="you@email.com" required></label>
            <button class="btn" type="submit">Check status</button>
        </div>
    </form>
<?php else: ?>
    <div class="eyebrow"><?= $isNew ? 'Request received' : 'Booking status' ?></div>
    <h1><?= $isNew ? 'Thank you, ' . h(explode(' ', $b['customer_name'])[0]) . '.' : 'Your booking' ?></h1>
    <p class="lead"><?= $isNew ? 'Save your booking code below to track your appointment.' : 'Current status and details of your reservation.' ?></p>

    <?php $mail = $_SESSION['last_booking_mail'] ?? null; if ($isNew && $mail && ($mail['code'] ?? '') === $b['booking_code']): ?>
        <div class="notice <?= !empty($mail['sent']) ? 'good' : 'warn' ?>">
            <p><?= !empty($mail['sent'])
                ? 'Check your email (<strong>' . h($mail['email']) . '</strong>) for your booking confirmation.'
                : 'Could not send email to ' . h($mail['email']) . '. Please copy your booking code below.' ?></p>
        </div>
    <?php endif; ?>

    <?php if ($statusBanner): ?>
        <div class="notice <?= $statusBanner[0] ?>">
            <h3><?= h($statusBanner[1]) ?></h3>
            <p><?= h($statusBanner[2]) ?></p>
        </div>
    <?php endif; ?>

    <div class="card codebox">
        <div class="code-left">
            <small>Booking code</small>
            <div class="code-row">
                <strong id="bookingCodeText"><?= h($b['booking_code']) ?></strong>
                <button type="button" class="copy-btn" id="copyCodeBtn" onclick="copyBookingCode()">
                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>
                    <span id="copyBtnLabel">Copy</span>
                </button>
            </div>
        </div>
        <span class="badge s-<?= strtolower($b['status']) ?>"><?= h($b['status']) ?></span>
    </div>

    <div class="card">
        <h2>Progress</h2>
        <ol class="tl">
            <?php foreach ($timeline as $i => $t): ?>
                <li class="<?= $t[2] ? 'done' : ($t[3] ? 'now' : '') ?>">
                    <span class="dot"><?= $t[2] ? '✓' : ($i + 1) ?></span>
                    <strong><?= h($t[0]) ?></strong><span><?= h($t[1]) ?></span>
                </li>
            <?php endforeach; ?>
        </ol>
    </div>

    <div class="grid2">
        <div class="card" style="margin:0">
            <h2>Appointment</h2>
            <dl class="rows">
                <div><dt>Date</dt><dd><?= h(date('D, M j, Y', strtotime($b['appointment_date']))) ?></dd></div>
                <div><dt>Time</dt><dd><?= h(date('g:i A', strtotime($b['appointment_time']))) ?></dd></div>
                <div><dt>Guests</dt><dd><?= (int)$b['guests'] ?></dd></div>
                <div><dt>Name</dt><dd><?= h($b['customer_name']) ?></dd></div>
                <div><dt>Contact</dt><dd><?= h($b['phone']) ?></dd></div>
            </dl>
        </div>
        <div class="card" style="margin:0">
            <h2>Payment</h2>
            <dl class="rows">
                <?php foreach ($items as $it): ?>
                    <div><dt><?= h($it['item_name']) ?></dt><dd><?= money($it['line_total']) ?></dd></div>
                <?php endforeach; ?>
                <div class="total"><dt>Total</dt><dd><?= money($total) ?></dd></div>

                <?php if ($method === 'cash'): ?>
                    <div class="sub"><dt>Amount due</dt><dd><?= money($total) ?></dd></div>
                <?php elseif ($isFull): ?>
                    <div class="sub"><dt>Paid in full</dt><dd><?= money($due) ?></dd></div>
                <?php else: ?>
                    <div class="sub"><dt>Down payment (30%)</dt><dd><?= money($due) ?></dd></div>
                    <div class="sub"><dt>Balance at the spa</dt><dd><?= money($balance) ?></dd></div>
                <?php endif; ?>

                <div class="sub"><dt>Method</dt><dd><?= h($methodLabels[$method] ?? $method) ?><?= $b['payment_provider'] ? ' · ' . h($providerLabels[$b['payment_provider']] ?? $b['payment_provider']) : '' ?></dd></div>
                <div class="sub"><dt>Payment status</dt><dd><?= h(ucfirst($payState)) ?></dd></div>
            </dl>
        </div>
    </div>

    <div class="actions-bar">
        <a class="btn" href="track.php">Track another booking</a>
        <a class="btn btn-outline" href="index.php">Back to home</a>
    </div>
<?php endif; ?>
</main>

<script>
function copyBookingCode() {
    const code = document.getElementById('bookingCodeText').textContent.trim();
    const btn = document.getElementById('copyCodeBtn');
    const label = document.getElementById('copyBtnLabel');
    navigator.clipboard.writeText(code).then(() => {
        btn.classList.add('copied');
        label.textContent = 'Copied!';
        setTimeout(() => {
            btn.classList.remove('copied');
            label.textContent = 'Copy';
        }, 2000);
    });
}
</script>
</body>
</html>
    function h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
}
if (!function_exists('money')) {
    function money($v): string { return '₱' . number_format((float)$v, 2); }
}

$code  = strtoupper(trim($_POST['code'] ?? $_GET['code'] ?? ''));
$email = trim($_POST['email'] ?? '');
$isNew = !empty($_GET['new']);
$b = null;
$error = '';

if ($code !== '') {
    $st = $pdo->prepare('SELECT * FROM appointments WHERE booking_code = ?');
    $st->execute([$code]);
    $row = $st->fetch();
    $fromSession = $row && !empty($_SESSION['last_booking_code']) && hash_equals((string)$_SESSION['last_booking_code'], (string)$row['booking_code']);
    $emailMatches = $row && $email !== '' && strcasecmp($email, $row['email']) === 0;
    if ($row && ($fromSession || $emailMatches)) {
        $b = $row;
    } elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $error = 'No booking found with that code and email.';
    }
}

$items = [];
$timeline = [];
$statusBanner = null;

if ($b) {
    $st = $pdo->prepare('SELECT item_type, item_name, unit_price, line_total, duration_minutes FROM appointment_items WHERE appointment_id = ? ORDER BY id');
    $st->execute([$b['id']]);
    $items = $st->fetchAll();
    if (!$items && !empty($b['service_id'])) {
        $sv = $pdo->prepare('SELECT name, price, duration_minutes FROM services WHERE id = ?');
        $sv->execute([$b['service_id']]);
        if ($r = $sv->fetch()) {
            $items[] = ['item_type' => 'service', 'item_name' => $r['name'], 'unit_price' => $r['price'], 'line_total' => $b['total_price'], 'duration_minutes' => $r['duration_minutes']];
        }
    }

    $status    = $b['status'];
    $method    = $b['payment_method'] ?? 'cash';
    $payState  = $b['payment_status'] ?? 'unpaid';
    $cancelled = $status === 'Cancelled';
    $confirmed = in_array($status, ['Confirmed', 'Completed'], true);
    $completed = $status === 'Completed';
    $payDone   = in_array($payState, ['verified', 'refunded'], true) || $confirmed;
    $total     = (float)$b['total_price'];
    $due       = (float)$b['amount_due'];
    $balance   = max($total - $due, 0);
    $isFull    = ($method !== 'cash' && $balance <= 0.01);

    if ($method === 'cash') {
        $step2Title = 'Check your email';
        $step2Desc  = 'Check your email for your booking confirmation.';
    } else {
        $step2Title = 'Payment verification';
        $step2Desc  = $payDone ? 'Payment verified.' : 'Checking your uploaded receipt.';
    }

    $timeline = [
        ['Request received', 'Booking details logged.', true, false],
        [$step2Title, $step2Desc, $payDone, !$payDone && !$cancelled],
        ['Booking confirmed', 'Your schedule is reserved.', $confirmed, $payDone && !$confirmed && !$cancelled],
        ['Completed', 'Session finished.', $completed, $confirmed && !$completed],
    ];

    if ($cancelled) {
        $statusBanner = ['bad', 'Booking cancelled', 'Please contact the spa if you have questions.'];
    } elseif ($completed) {
        $statusBanner = ['good', 'Visit completed', 'Thank you for relaxing with Bella Vista.'];
    } elseif ($confirmed) {
        $statusBanner = ['good', 'Booking confirmed', 'Please arrive 10 minutes before your schedule.'];
    }
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Track Booking | Bella Vista Oasis Spa</title>
<link rel="stylesheet" href="assets/style.css">
<style>
body { background:#f7f1e8; }
.trk { max-width:860px; margin:0 auto; padding:42px 24px 72px; color:#3f2d20; }
.trk .eyebrow { font-size:11px; letter-spacing:.25em; text-transform:uppercase; color:#b58a52; }
.trk h1 { margin:6px 0 6px; font-family:"Cormorant Garamond", Georgia, serif; font-weight:600; font-size:40px; line-height:1.1; }
.trk p.lead { margin:0 0 24px; color:#7a6a5c; font-size:15px; }

.card { background:#fffdf9; border:1px solid #e8dccb; border-radius:22px; padding:24px 28px; margin-bottom:18px; }
.card h2 { margin:0 0 14px; font-family:"Cormorant Garamond", Georgia, serif; font-size:23px; font-weight:600; }

.lookup { display:grid; grid-template-columns:1fr 1fr auto; gap:14px; align-items:end; }
.lookup label { font-size:13px; font-weight:500; display:block; }
.lookup input { width:100%; margin-top:6px; font:inherit; padding:12px 18px; border:1px solid #d9cfc2; border-radius:999px; background:#fff; color:#3f2d20; }
.lookup input:focus { outline:2px solid rgba(100,133,104,.35); border-color:#648568; }

.btn { font:inherit; font-size:12.5px; font-weight:600; letter-spacing:.12em; text-transform:uppercase; padding:13px 26px; border:0; border-radius:999px; background:#5a4030; color:#fff; cursor:pointer; text-decoration:none; display:inline-flex; align-items:center; justify-content:center; gap:8px; transition:background .15s; }
.btn:hover { background:#46301f; }
.btn-outline { background:transparent; border:1px solid #cdbfae; color:#5a4030; }
.btn-outline:hover { background:#f3ebdf; }

.err { background:#fbeceb; color:#b83232; border:1px solid #f0c9c6; border-radius:14px; padding:12px 16px; margin-bottom:16px; font-size:14px; }
.notice { border-radius:18px; padding:16px 22px; margin-bottom:18px; border:1px solid; font-size:14px; }
.notice h3 { margin:0 0 3px; font-size:16px; }
.notice p { margin:0; line-height:1.5; }
.notice.good { background:#eaf1e8; border-color:#cfe0cc; color:#34583a; }
.notice.warn { background:#fbf1dc; border-color:#f0dcae; color:#7d5a17; }
.notice.bad  { background:#fbeceb; border-color:#f0c9c6; color:#8f2a2a; }

.codebox { display:flex; justify-content:space-between; align-items:center; gap:16px; flex-wrap:wrap; }
.code-left small { display:block; color:#8b7a6a; font-size:11px; letter-spacing:.16em; text-transform:uppercase; margin-bottom:2px; }
.code-row { display:flex; align-items:center; gap:10px; flex-wrap:wrap; }
.code-row strong { font-size:26px; letter-spacing:.06em; font-family:"Cormorant Garamond", Georgia, serif; }
.copy-btn { display:inline-flex; align-items:center; gap:5px; padding:6px 14px; font:inherit; font-size:12px; font-weight:500; border-radius:999px; border:1px solid #d9cfc2; background:#f7f1e8; color:#5a4030; cursor:pointer; transition:all .15s; }
.copy-btn:hover { background:#ede3d4; border-color:#bfa98e; }
.copy-btn.copied { background:#648568; border-color:#648568; color:#fff; }

.badge { display:inline-block; padding:5px 15px; border-radius:999px; font-size:12.5px; font-weight:500; }
.s-pending { background:#fbf1dc; color:#b9842b; }
.s-confirmed { background:#eaf1e8; color:#648568; }
.s-completed { background:#e8eff5; color:#4a6a86; }
.s-cancelled { background:#fbeceb; color:#b83232; }

.tl { list-style:none; margin:0; padding:0; display:grid; gap:0; }
.tl li { position:relative; padding:0 0 20px 44px; }
.tl li:last-child { padding-bottom:0; }
.tl li::before { content:""; position:absolute; left:13px; top:28px; bottom:0; width:2px; background:#e8dccb; }
.tl li:last-child::before { display:none; }
.tl .dot { position:absolute; left:0; top:0; width:28px; height:28px; border-radius:50%; border:2px solid #d9cfc2; background:#fffdf9; display:flex; align-items:center; justify-content:center; font-size:12px; color:#a09283; }
.tl li.done .dot { background:#648568; border-color:#648568; color:#fff; }
.tl li.done::before { background:#648568; }
.tl li.now .dot { border-color:#b9842b; color:#b9842b; box-shadow:0 0 0 4px rgba(185,132,43,.15); }
.tl strong { display:block; font-size:14.5px; }
.tl span { color:#8b7a6a; font-size:13px; }

.grid2 { display:grid; grid-template-columns:1fr 1fr; gap:18px; }
.rows { margin:0; }
.rows div { display:flex; justify-content:space-between; gap:16px; padding:10px 0; border-top:1px solid #f0e7da; font-size:14px; }
.rows div:first-child { border-top:0; }
.rows dt { color:#8b7a6a; }
.rows dd { margin:0; font-weight:600; text-align:right; }
.rows .sub dt, .rows .sub dd { font-weight:400; font-size:13px; }
.rows .total dd { font-size:17px; color:#5a4030; }

.actions-bar { display:flex; gap:12px; flex-wrap:wrap; margin-top:22px; }

@media (max-width:760px) {
    .lookup, .grid2 { grid-template-columns:1fr; }
    .trk h1 { font-size:32px; }
    .card { padding:20px; }
}
@media (max-width:480px) {
    input, select, button { font-size:16px; }
}
</style>
</head>
<body>
<header class="site-header">
    <a class="brand" href="index.php">
        <span class="brand-mark">✦</span>
        <span>BELLA VISTA <small>OASIS SPA</small></span>
    </a>
    <nav class="nav-links">
        <a href="book.php">Book an appointment</a>
        <a href="index.php">← Back to website</a>
    </nav>
</header>

<main class="trk">
<?php if (!$b): ?>
    <div class="eyebrow">Booking status</div>
    <h1>Track my booking</h1>
    <p class="lead">Enter your booking code and email to check your reservation.</p>
    <form class="card" method="post">
        <?php if ($error): ?><div class="err"><?= h($error) ?></div><?php endif; ?>
        <div class="lookup">
            <label>Booking code<input type="text" name="code" value="<?= h($code) ?>" placeholder="e.g. BV261120ABC123" required></label>
            <label>Email address<input type="email" name="email" value="<?= h($email) ?>" placeholder="you@email.com" required></label>
            <button class="btn" type="submit">Check status</button>
        </div>
    </form>
<?php else: ?>
    <div class="eyebrow"><?= $isNew ? 'Request received' : 'Booking status' ?></div>
    <h1><?= $isNew ? 'Thank you, ' . h(explode(' ', $b['customer_name'])[0]) . '.' : 'Your booking' ?></h1>
    <p class="lead"><?= $isNew ? 'Save your booking code below to track your appointment.' : 'Current status and details of your reservation.' ?></p>

    <?php $mail = $_SESSION['last_booking_mail'] ?? null; if ($isNew && $mail && ($mail['code'] ?? '') === $b['booking_code']): ?>
        <div class="notice <?= !empty($mail['sent']) ? 'good' : 'warn' ?>">
            <p><?= !empty($mail['sent'])
                ? 'Check your email (<strong>' . h($mail['email']) . '</strong>) for your booking confirmation.'
                : 'Could not send email to ' . h($mail['email']) . '. Please copy your booking code below.' ?></p>
        </div>
    <?php endif; ?>

    <?php if ($statusBanner): ?>
        <div class="notice <?= $statusBanner[0] ?>">
            <h3><?= h($statusBanner[1]) ?></h3>
            <p><?= h($statusBanner[2]) ?></p>
        </div>
    <?php endif; ?>

    <div class="card codebox">
        <div class="code-left">
            <small>Booking code</small>
            <div class="code-row">
                <strong id="bookingCodeText"><?= h($b['booking_code']) ?></strong>
                <button type="button" class="copy-btn" id="copyCodeBtn" onclick="copyBookingCode()">
                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>
                    <span id="copyBtnLabel">Copy</span>
                </button>
            </div>
        </div>
        <span class="badge s-<?= strtolower($b['status']) ?>"><?= h($b['status']) ?></span>
    </div>

    <div class="card">
        <h2>Progress</h2>
        <ol class="tl">
            <?php foreach ($timeline as $i => $t): ?>
                <li class="<?= $t[2] ? 'done' : ($t[3] ? 'now' : '') ?>">
                    <span class="dot"><?= $t[2] ? '✓' : ($i + 1) ?></span>
                    <strong><?= h($t[0]) ?></strong><span><?= h($t[1]) ?></span>
                </li>
            <?php endforeach; ?>
        </ol>
    </div>

    <div class="grid2">
        <div class="card" style="margin:0">
            <h2>Appointment</h2>
            <dl class="rows">
                <div><dt>Date</dt><dd><?= h(date('D, M j, Y', strtotime($b['appointment_date']))) ?></dd></div>
                <div><dt>Time</dt><dd><?= h(date('g:i A', strtotime($b['appointment_time']))) ?></dd></div>
                <div><dt>Guests</dt><dd><?= (int)$b['guests'] ?></dd></div>
                <div><dt>Name</dt><dd><?= h($b['customer_name']) ?></dd></div>
                <div><dt>Contact</dt><dd><?= h($b['phone']) ?></dd></div>
            </dl>
        </div>
        <div class="card" style="margin:0">
            <h2>Payment</h2>
            <dl class="rows">
                <?php foreach ($items as $it): ?>
                    <div><dt><?= h($it['item_name']) ?></dt><dd><?= money($it['line_total']) ?></dd></div>
                <?php endforeach; ?>
                <div class="total"><dt>Total</dt><dd><?= money($total) ?></dd></div>

                <?php if ($method === 'cash'): ?>
                    <div class="sub"><dt>Amount due</dt><dd><?= money($total) ?></dd></div>
                <?php elseif ($isFull): ?>
                    <div class="sub"><dt>Paid in full</dt><dd><?= money($due) ?></dd></div>
                <?php else: ?>
                    <div class="sub"><dt>Down payment (30%)</dt><dd><?= money($due) ?></dd></div>
                    <div class="sub"><dt>Balance at the spa</dt><dd><?= money($balance) ?></dd></div>
                <?php endif; ?>

                <div class="sub"><dt>Method</dt><dd><?= h($methodLabels[$method] ?? $method) ?><?= $b['payment_provider'] ? ' · ' . h($providerLabels[$b['payment_provider']] ?? $b['payment_provider']) : '' ?></dd></div>
                <div class="sub"><dt>Payment status</dt><dd><?= h(ucfirst($payState)) ?></dd></div>
            </dl>
        </div>
    </div>

    <div class="actions-bar">
        <a class="btn" href="track.php">Track another booking</a>
        <a class="btn btn-outline" href="index.php">Back to home</a>
    </div>
<?php endif; ?>
</main>

<script>
function copyBookingCode() {
    const code = document.getElementById('bookingCodeText').textContent.trim();
    const btn = document.getElementById('copyCodeBtn');
    const label = document.getElementById('copyBtnLabel');
    navigator.clipboard.writeText(code).then(() => {
        btn.classList.add('copied');
        label.textContent = 'Copied!';
        setTimeout(() => {
            btn.classList.remove('copied');
            label.textContent = 'Copy';
        }, 2000);
    });
}
</script>
</body>
</html>
