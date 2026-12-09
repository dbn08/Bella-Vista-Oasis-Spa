<?php
ob_start(); // buffer output so stray warnings/whitespace from config.php can never corrupt the JSON slot response
require_once 'config.php';
require_once 'slots_lib.php'; // shared availability rules (also used by save_booking.php)
require_once 'customer_lib.php'; // customer accounts (sign up / verified email)

// Live AJAX Slot Availability Check
if (isset($_GET['slots'])) {
    while (ob_get_level() > 0) { ob_end_clean(); }
    @ini_set('display_errors', '0');
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

    $d  = (string)$_GET['slots'];
    $dt = DateTime::createFromFormat('Y-m-d', $d);
    if (!$dt || $dt->format('Y-m-d') !== $d) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'booked' => [], 'error' => 'Invalid date.']);
        exit;
    }

    try {
        bv_slot_release_unpaid($pdo);
        $roomId = isset($_GET['room_id']) ? (int)$_GET['room_id'] : 0;
        echo json_encode(['ok' => true, 'booked' => bv_slot_booked_list($pdo, $d, $roomId)]);
    } catch (Throwable $e) {
        error_log('book.php slots error: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['ok' => false, 'booked' => [], 'error' => 'Could not load availability.']);
    }
    exit;
}

$preview = !empty($_GET['preview']);
// Walk-in mode: only a logged-in admin (opened from the admin dashboard) gets the "Pay at the store" option.
$walkin  = !empty($_GET['walkin']) && !empty($_SESSION['admin_id']);
// Guests must sign in with a verified email before they can book. Staff walk-ins and the admin preview are exempt.
$authRequired = !($walkin || $preview);
$authSignedIn = !$authRequired || is_customer();
$spaInfo = [
    'address' => 'Bella Vista Oasis Spa front desk',
    'hours'   => 'Tuesday to Sunday, 9:00 AM to 6:30 PM',
    'phone'   => '09XX XXX XXXX',
];
$downPayment = ['cash' => 0.00, 'ewallet' => 0.30, 'bank' => 0.30];

// Admin-editable Payment Settings
$defaultPaymentProviders = [
    'ewallet' => [
        'gcash' => ['name' => 'GCash', 'initial' => 'G', 'account_name' => 'Bella Vista Oasis Spa', 'account_number' => '0917 000 0000', 'qr_image' => ''],
        'maya'  => ['name' => 'Maya',  'initial' => 'M', 'account_name' => 'Bella Vista Oasis Spa', 'account_number' => '0918 000 0000', 'qr_image' => ''],
    ],
    'bank' => [
        'bdo'       => ['name' => 'BDO',       'initial' => 'B', 'bank_name' => 'BDO Unibank',                    'account_name' => 'Bella Vista Oasis Spa', 'account_number' => '0000 0000 0000', 'qr_image' => ''],
        'bpi'       => ['name' => 'BPI',       'initial' => 'B', 'bank_name' => 'Bank of the Philippine Islands', 'account_name' => 'Bella Vista Oasis Spa', 'account_number' => '0000 0000 00',   'qr_image' => ''],
        'unionbank' => ['name' => 'UnionBank', 'initial' => 'U', 'bank_name' => 'UnionBank of the Philippines',   'account_name' => 'Bella Vista Oasis Spa', 'account_number' => '0000 0000 0000', 'qr_image' => ''],
    ],
];

try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS payment_settings (
        id INT AUTO_INCREMENT PRIMARY KEY,
        method VARCHAR(30) NOT NULL,
        provider_key VARCHAR(40) NOT NULL UNIQUE,
        provider_name VARCHAR(80) NOT NULL,
        bank_name VARCHAR(120) DEFAULT '',
        account_name VARCHAR(120) NOT NULL,
        account_number VARCHAR(80) NOT NULL,
        qr_image VARCHAR(255) DEFAULT '',
        active TINYINT(1) DEFAULT 1,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    )");
    if ((int)$pdo->query("SELECT COUNT(*) FROM payment_settings")->fetchColumn() === 0) {
        $ins = $pdo->prepare("INSERT INTO payment_settings (method, provider_key, provider_name, bank_name, account_name, account_number, qr_image, active) VALUES (?, ?, ?, ?, ?, ?, ?, 1)");
        foreach ($defaultPaymentProviders as $mKey => $provs) {
            foreach ($provs as $pKey => $pData) {
                $ins->execute([$mKey, $pKey, $pData['name'], $pData['bank_name'] ?? '', $pData['account_name'], $pData['account_number'], '']);
            }
        }
    }
    $dbProviders = $pdo->query("SELECT * FROM payment_settings WHERE active = 1 ORDER BY id ASC")->fetchAll();
    if ($dbProviders) {
        $loaded = ['ewallet' => [], 'bank' => []];
        foreach ($dbProviders as $row) {
            if (!isset($loaded[$row['method']])) continue;
            $loaded[$row['method']][$row['provider_key']] = [
                'name' => $row['provider_name'],
                'initial' => strtoupper(mb_substr($row['provider_name'], 0, 1)),
                'bank_name' => $row['bank_name'] ?? '',
                'account_name' => $row['account_name'],
                'account_number' => $row['account_number'],
                'qr_image' => $row['qr_image'] ?? '',
            ];
        }
        if ($loaded['ewallet']) $defaultPaymentProviders['ewallet'] = $loaded['ewallet'];
        if ($loaded['bank']) $defaultPaymentProviders['bank'] = $loaded['bank'];
    }
} catch (Throwable $e) {}

/* The admin Payments tab saves account details in `payment_accounts`.
   Those values always win over the defaults above, so edits show up here right away. */
try {
    $adminAccounts = [];
    foreach ($pdo->query('SELECT provider, bank_name, account_name, account_number FROM payment_accounts')->fetchAll() as $acRow) {
        $adminAccounts[$acRow['provider']] = $acRow;
    }
    foreach (['ewallet', 'bank'] as $grpKey) {
        foreach ($defaultPaymentProviders[$grpKey] as $pk => &$pvRef) {
            if (!isset($adminAccounts[$pk])) continue;
            $acRow = $adminAccounts[$pk];
            if (trim((string)$acRow['account_name']) !== '')   $pvRef['account_name']   = $acRow['account_name'];
            if (trim((string)$acRow['account_number']) !== '') $pvRef['account_number'] = $acRow['account_number'];
            if ($grpKey === 'bank' && trim((string)$acRow['bank_name']) !== '') $pvRef['bank_name'] = $acRow['bank_name'];
        }
        unset($pvRef);
    }
} catch (Throwable $e) {
    // payment_accounts does not exist yet (admin never opened the Payments tab): keep the defaults.
}

$ewalletProvidersFormatted = [];
foreach ($defaultPaymentProviders['ewallet'] as $pk => $pv) {
    $ewalletProvidersFormatted[$pk] = [
        'name' => $pv['name'], 'initial' => $pv['initial'], 'qr_image' => $pv['qr_image'] ?? '',
        'details' => [['Account name', $pv['account_name'], false], [$pv['name'] . ' number', $pv['account_number'], true]],
    ];
}
$bankProvidersFormatted = [];
foreach ($defaultPaymentProviders['bank'] as $pk => $pv) {
    $details = !empty($pv['bank_name']) ? [['Bank', $pv['bank_name'], false]] : [];
    $details[] = ['Account name', $pv['account_name'], false];
    $details[] = ['Account number', $pv['account_number'], true];
    $bankProvidersFormatted[$pk] = ['name' => $pv['name'], 'initial' => $pv['initial'], 'qr_image' => $pv['qr_image'] ?? '', 'details' => $details];
}

$paymentMethods = [
    'ewallet' => ['label' => 'E-wallet', 'icon' => '◎', 'hint' => implode(', ', array_column($ewalletProvidersFormatted, 'name')) . ' · Downpayment or Full Payment', 'providers' => $ewalletProvidersFormatted],
    'bank'    => ['label' => 'Online banking', 'icon' => '⌂', 'hint' => implode(', ', array_column($bankProvidersFormatted, 'name')) . ' · Downpayment or Full Payment', 'providers' => $bankProvidersFormatted],
];
if ($walkin) {
    $paymentMethods = ['cash' => ['label' => 'Pay at the store', 'icon' => '₱', 'hint' => 'Walk-in · pay on arrival']] + $paymentMethods;
}

$policies = [
    ['Operating Hours', 'Tuesday to Sunday, 9:00 AM to 6:30 PM (Closed on Mondays).'],
    ['Reservation & Confirmation', 'Pending requests are confirmed once verified. Track anytime using your booking code.'],
    ['Cancellation', 'Cancel or reschedule at least 24 hours prior. Late cancellations forfeit reservation fees.'],
    ['Grace Period', 'Slots are held for 15 minutes past your scheduled time.'],
];

/* Adds "Open Treatment Area" to the Rooms table once (capacity 1-10, free) so the admin can manage it.
   If the admin deletes it later it stays deleted. */
function bv_seed_open_area(PDO $pdo): void
{
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS bv_flags (flag_key VARCHAR(60) NOT NULL PRIMARY KEY) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $chk = $pdo->prepare('SELECT COUNT(*) FROM bv_flags WHERE flag_key = ?');
        $chk->execute(['open_area_seeded']);
        if ((int)$chk->fetchColumn() > 0) return;
        if (!$pdo->query("SHOW COLUMNS FROM rooms LIKE 'amenities'")->fetch()) {
            $pdo->exec("ALTER TABLE rooms ADD COLUMN amenities TEXT NULL");
        }
        $has = (int)$pdo->query("SELECT COUNT(*) FROM rooms WHERE LOWER(name) LIKE '%open%'")->fetchColumn();
        if ($has === 0) {
            $pdo->prepare('INSERT INTO rooms (name, description, amenities, min_guests, max_guests, duration_minutes, price, active) VALUES (?,?,?,?,?,?,?,1)')
                ->execute([
                    'Open Treatment Area',
                    'Shared treatment space with dedicated therapist assignment. Individual spa services only.',
                    'Shared Tranquil Treatment Area,Dedicated Certified Therapist,Fresh Towels & Linens,Complimentary Herbal Tea',
                    1, 10, 60, 0,
                ]);
        }
        $pdo->prepare('INSERT IGNORE INTO bv_flags (flag_key) VALUES (?)')->execute(['open_area_seeded']);
    } catch (Throwable $e) {
        error_log('book.php seed open area: ' . $e->getMessage());
    }
}

function room_category(array $r): string
{
    $n = strtolower((string)($r['name'] ?? ''));
    if (str_contains($n, 'open'))   return 'open';
    if (str_contains($n, 'single')) return 'single';
    if (str_contains($n, 'couple')) return 'couples';
    if (str_contains($n, 'family')) return 'family';
    $max = (int)($r['max_guests'] ?? 1);
    return $max <= 1 ? 'single' : ($max === 2 ? 'couples' : 'family');
}

// Accommodations are loaded from the Rooms table (managed in the admin dashboard).
// Room price is PER HOUR; the total is computed from the guests' treatment time.
// Display order (same as the admin dashboard): Open Treatment Area, Single, Couples, Family.
bv_seed_open_area($pdo);
try {
    $dbRooms = $pdo->query("SELECT * FROM rooms WHERE active = 1 ORDER BY
        CASE
            WHEN name LIKE '%Open%'   THEN 0
            WHEN name LIKE '%Single%' THEN 1
            WHEN name LIKE '%Couple%' THEN 2
            WHEN name LIKE '%Family%' THEN 3
            ELSE 4
        END, price ASC, id ASC")->fetchAll();
} catch (Throwable $e) {
    $dbRooms = [];
}

$defaultAmenities = [
    'open'    => ['Shared Tranquil Treatment Area', 'Dedicated Certified Therapist', 'Fresh Towels & Linens', 'Complimentary Herbal Tea'],
    'single'  => ['Private Treatment Bed', 'Aromatherapy Diffuser', 'Ambient Music', 'Fresh Towels & Plush Robe', 'Complimentary Herbal Tea'],
    'couples' => ['Side-by-Side Massage Beds', 'Private En-Suite Shower', 'Warm Ambient Lighting', 'Plush Robes & Slippers', 'Complimentary Herbal Tea'],
    'family'  => ['Private Family Lounge', 'Dedicated Lounge Seating', 'Private Restroom & Shower', 'Plush Robes & Towels', 'Complimentary Refreshments'],
];

if (!$dbRooms) {
    // Safety net only (e.g. the rooms table cannot be read)
    $dbRooms = [
        ['id' => 0, 'name' => 'Open Treatment Area', 'description' => 'Shared treatment space with dedicated therapist assignment. Individual spa services only.', 'min_guests' => 1, 'max_guests' => 10, 'price' => 0,   'image' => '', 'amenities' => ''],
        ['id' => 1, 'name' => 'Single Room',  'description' => 'Private suite designed for solo relaxation.',          'min_guests' => 1, 'max_guests' => 1, 'price' => 300, 'image' => '', 'amenities' => ''],
        ['id' => 2, 'name' => 'Couple Room',  'description' => 'Intimate dual-bed private suite for two guests.',       'min_guests' => 2, 'max_guests' => 2, 'price' => 500, 'image' => '', 'amenities' => ''],
        ['id' => 3, 'name' => 'Family Lounge', 'description' => 'Spacious private wellness lounge for 3 to 6 guests.', 'min_guests' => 3, 'max_guests' => 6, 'price' => 800, 'image' => '', 'amenities' => ''],
    ];
}

$accommodations = [];
foreach ($dbRooms as $r) {
    $cat  = room_category($r);
    $minG = max(1, (int)($r['min_guests'] ?? 1));
    $maxG = max($minG, (int)($r['max_guests'] ?? $minG));
    $am   = !empty($r['amenities'])
        ? array_values(array_filter(array_map('trim', explode(',', (string)$r['amenities'])), 'strlen'))
        : $defaultAmenities[$cat];
    if ($cat === 'open') {
        $badge = 'No Private Room';
    } elseif ($minG === $maxG) {
        $badge = $minG . ' Guest' . ($minG > 1 ? 's' : '');
    } else {
        $badge = 'Up to ' . $maxG . ' Guests';
    }
    $desc = trim((string)($r['description'] ?? ''));
    if ($desc === '') $desc = 'Comfortable private sanctuary tailored for your party size.';
    $accommodations[] = [
        'id'         => (int)$r['id'],
        'cat'        => $cat,
        'name'       => (string)$r['name'],
        'badge'      => $badge,
        'min_guests' => $minG,
        'max_guests' => $maxG,
        'price'      => (float)($r['price'] ?? 0),   // per hour
        'description'=> $desc,
        'amenities'  => $am ?: $defaultAmenities[$cat],
        'image'      => (string)($r['image'] ?? ''),
    ];
}

// Spa Services & Packages Catalog
$serviceCategories = [
    'massage' => 'Massage Services',
    'body'    => 'Body Treatments',
    'facial'  => 'Facial & Skin Care',
    'nail'    => 'Nail Care Services',
    'hair'    => 'Hair Removal Services',
];

$catalogServices = [
    ['id' => 103, 'category' => 'massage', 'name' => 'Aromatherapy Massage', 'duration_minutes' => 60, 'price' => 600, 'description' => 'Combines massage techniques with essential oils.'],
    ['id' => 104, 'category' => 'massage', 'name' => 'Hot Stone Massage', 'duration_minutes' => 75, 'price' => 750, 'description' => 'Uses warmed stones during the massage.'],
    ['id' => 105, 'category' => 'massage', 'name' => 'Foot Reflexology', 'duration_minutes' => 45, 'price' => 350, 'description' => 'Applies pressure to specific areas of the feet.'],
    ['id' => 106, 'category' => 'massage', 'name' => 'Back and Shoulder Massage', 'duration_minutes' => 30, 'price' => 300, 'description' => 'Focuses on the back, neck, and shoulders.'],
    ['id' => 201, 'category' => 'body', 'name' => 'Body Scrub', 'duration_minutes' => 45, 'price' => 500, 'description' => 'Removes dead skin cells using exfoliating products.'],
    ['id' => 202, 'category' => 'body', 'name' => 'Body Exfoliation', 'duration_minutes' => 45, 'price' => 550, 'description' => 'Smoothens the skin through exfoliation.'],
    ['id' => 203, 'category' => 'body', 'name' => 'Body Wrap', 'duration_minutes' => 60, 'price' => 750, 'description' => 'Applies skincare products to the body.'],
    ['id' => 204, 'category' => 'body', 'name' => 'Herbal Body Treatment', 'duration_minutes' => 60, 'price' => 650, 'description' => 'Uses herbal-based products for body care.'],
    ['id' => 205, 'category' => 'body', 'name' => 'Foot Spa', 'duration_minutes' => 45, 'price' => 400, 'description' => 'Includes foot soaking, exfoliation, and basic foot care.'],
    ['id' => 301, 'category' => 'facial', 'name' => 'Basic Facial', 'duration_minutes' => 45, 'price' => 500, 'description' => 'Basic cleansing and moisturizing treatment.'],
    ['id' => 302, 'category' => 'facial', 'name' => 'Deep Cleansing Facial', 'duration_minutes' => 60, 'price' => 700, 'description' => 'Focuses on deep cleansing and removing impurities.'],
    ['id' => 303, 'category' => 'facial', 'name' => 'Hydrating Facial', 'duration_minutes' => 60, 'price' => 650, 'description' => 'Uses moisturizing products to maintain skin hydration.'],
    ['id' => 304, 'category' => 'facial', 'name' => 'Anti-Aging Facial', 'duration_minutes' => 60, 'price' => 850, 'description' => 'Uses skincare products designed for mature skin.'],
    ['id' => 305, 'category' => 'facial', 'name' => 'Acne Facial', 'duration_minutes' => 60, 'price' => 750, 'description' => 'Facial treatment for acne-prone skin.'],
    ['id' => 401, 'category' => 'nail', 'name' => 'Manicure', 'duration_minutes' => 30, 'price' => 200, 'description' => 'Nail trimming, shaping, and basic hand care.'],
    ['id' => 402, 'category' => 'nail', 'name' => 'Pedicure', 'duration_minutes' => 45, 'price' => 250, 'description' => 'Nail trimming, shaping, and basic foot care.'],
    ['id' => 403, 'category' => 'nail', 'name' => 'Gel Polish', 'duration_minutes' => 60, 'price' => 450, 'description' => 'Applies gel-based nail polish.'],
    ['id' => 404, 'category' => 'nail', 'name' => 'Nail Cleaning', 'duration_minutes' => 20, 'price' => 150, 'description' => 'Basic cleaning and grooming of nails.'],
    ['id' => 405, 'category' => 'nail', 'name' => 'Foot Scrub', 'duration_minutes' => 30, 'price' => 250, 'description' => 'Exfoliates the feet to remove dead skin cells.'],
    ['id' => 501, 'category' => 'hair', 'name' => 'Eyebrow Waxing', 'duration_minutes' => 15, 'price' => 150, 'description' => 'Removes unwanted hair around the eyebrows.'],
    ['id' => 502, 'category' => 'hair', 'name' => 'Underarm Waxing', 'duration_minutes' => 20, 'price' => 250, 'description' => 'Removes unwanted hair from the underarm area.'],
    ['id' => 503, 'category' => 'hair', 'name' => 'Arm Waxing', 'duration_minutes' => 30, 'price' => 400, 'description' => 'Removes unwanted hair from the arms.'],
    ['id' => 504, 'category' => 'hair', 'name' => 'Leg Waxing', 'duration_minutes' => 45, 'price' => 600, 'description' => 'Removes unwanted hair from the legs.'],
];

$catalogPackages = [
    ['id' => 1, 'room_type' => 'single',  'name' => 'Relaxation Package',      'duration_minutes' => 90,  'description' => 'Swedish Massage, Foot Spa, Complimentary Tea', 'variants' => [[1, 999]]],
    ['id' => 2, 'room_type' => 'single',  'name' => 'Beauty Care Package',     'duration_minutes' => 120, 'description' => 'Basic Facial, Foot Spa, Manicure', 'variants' => [[1, 1199]]],
    ['id' => 3, 'room_type' => 'single',  'name' => 'Premium Wellness Package','duration_minutes' => 150, 'description' => 'Aromatherapy Massage, Body Scrub, Hydrating Facial', 'variants' => [[1, 1499]]],
    ['id' => 4, 'room_type' => 'couples', 'name' => 'Couple Relaxation Package','duration_minutes' => 90,  'description' => 'Swedish Massage for 2, Foot Spa for 2, Complimentary Tea', 'variants' => [[2, 1899]]],
    ['id' => 5, 'room_type' => 'couples', 'name' => 'Couple Premium Package',  'duration_minutes' => 120, 'description' => 'Hot Stone Massage for 2, Body Scrub for 2, Complimentary Refreshments', 'variants' => [[2, 2499]]],
    ['id' => 6, 'room_type' => 'couples', 'name' => 'Couple Beauty Package',   'duration_minutes' => 120, 'description' => 'Swedish Massage for 2, Basic Facial for 2, Foot Spa for 2', 'variants' => [[2, 2199]]],
    ['id' => 7, 'room_type' => 'family',  'name' => 'Family Bonding Package',  'duration_minutes' => 90,  'description' => 'Swedish Massage, Foot Spa, Complimentary Refreshments', 'variants' => [[4, 2499], [6, 3499]]],
    ['id' => 8, 'room_type' => 'family',  'name' => 'Family Wellness Package', 'duration_minutes' => 120, 'description' => 'Swedish Massage, Body Scrub, Complimentary Tea', 'variants' => [[4, 3199], [6, 4499]]],
    ['id' => 9, 'room_type' => 'family',  'name' => 'Family Premium Package',  'duration_minutes' => 150, 'description' => 'Aromatherapy Massage, Basic Facial, Foot Spa, Complimentary Refreshments', 'variants' => [[4, 3899], [6, 5499]]],
];
// Each package is priced per party size ("variants"): [number of guests, price for the whole party].
foreach ($catalogPackages as &$cpRef) {
    $cpRef['max_guests'] = max(array_column($cpRef['variants'], 0));
    $cpRef['price']      = min(array_column($cpRef['variants'], 1));
}
unset($cpRef);

try {
    $svcCols = $pdo->query("SHOW COLUMNS FROM services")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('category', $svcCols, true)) $pdo->exec("ALTER TABLE services ADD COLUMN category VARCHAR(50) DEFAULT 'massage'");
    // Retire the two catalog copies that duplicated services the spa already has
    // (only rows still carrying the original catalog description are removed).
    $retiredServices = [
        ['Swedish Massage', 'Gentle massage using flowing strokes for relaxation.'],
        ['Deep Tissue Massage', 'Focuses on deeper muscle layers to relieve tension.'],
    ];
    $findOldSvc = $pdo->prepare("SELECT id, image FROM services WHERE LOWER(TRIM(name)) = LOWER(?) AND description = ?");
    foreach ($retiredServices as $rt) {
        $findOldSvc->execute([$rt[0], $rt[1]]);
        foreach ($findOldSvc->fetchAll() as $oldSvc) {
            try {
                $pdo->prepare('UPDATE appointments SET service_id = NULL WHERE service_id = ?')->execute([(int)$oldSvc['id']]);
                $pdo->prepare('DELETE FROM services WHERE id = ?')->execute([(int)$oldSvc['id']]);
                $oi = (string)($oldSvc['image'] ?? '');
                if ($oi !== '' && strpos($oi, 'assets/images/services/') === 0 && strpos($oi, '..') === false) @unlink(__DIR__ . '/' . $oi);
            } catch (Throwable $e) {
                error_log('book.php retire service: ' . $e->getMessage());
            }
        }
    }
    $existingSvcs = [];
    foreach ($pdo->query("SELECT id, name FROM services")->fetchAll() as $r) $existingSvcs[strtolower(trim($r['name']))] = (int)$r['id'];
    $updSvc = $pdo->prepare("UPDATE services SET category = ?, description = ?, duration_minutes = ?, price = ?, active = 1 WHERE id = ?");
    $insSvc = $pdo->prepare("INSERT INTO services (category, name, description, duration_minutes, price, active) VALUES (?, ?, ?, ?, ?, 1)");
    foreach ($catalogServices as $cs) {
        $k = strtolower(trim($cs['name']));
        isset($existingSvcs[$k])
            ? $updSvc->execute([$cs['category'], $cs['description'], $cs['duration_minutes'], $cs['price'], $existingSvcs[$k]])
            : $insSvc->execute([$cs['category'], $cs['name'], $cs['description'], $cs['duration_minutes'], $cs['price']]);
    }
    $services = $pdo->query('SELECT * FROM services WHERE active = 1 ORDER BY id ASC')->fetchAll();
} catch (Throwable $ex) {
    $services = $catalogServices;
}

$servicesByCategory = array_fill_keys(array_keys($serviceCategories), []);
foreach ($services as $s) {
    $cat = strtolower(trim((string)($s['category'] ?? 'massage')));
    if (!isset($servicesByCategory[$cat])) $cat = 'massage';
    $servicesByCategory[$cat][] = $s;
}

try {
    $pkgCols = $pdo->query("SHOW COLUMNS FROM packages")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('room_type', $pkgCols, true)) $pdo->exec("ALTER TABLE packages ADD COLUMN room_type VARCHAR(30) DEFAULT 'all'");
    if (!in_array('max_guests', $pkgCols, true)) $pdo->exec("ALTER TABLE packages ADD COLUMN max_guests INT DEFAULT 1");
    $existingPkgs = [];
    foreach ($pdo->query("SELECT id, name FROM packages")->fetchAll() as $r) $existingPkgs[strtolower(trim($r['name']))] = (int)$r['id'];
    $updPkg = $pdo->prepare("UPDATE packages SET room_type = ?, max_guests = ?, description = ?, duration_minutes = ?, price = ?, active = 1 WHERE id = ?");
    $insPkg = $pdo->prepare("INSERT INTO packages (room_type, max_guests, name, description, duration_minutes, price, active) VALUES (?, ?, ?, ?, ?, ?, 1)");
    foreach ($catalogPackages as $cp) {
        $k = strtolower(trim($cp['name']));
        isset($existingPkgs[$k])
            ? $updPkg->execute([$cp['room_type'], $cp['max_guests'], $cp['description'], $cp['duration_minutes'], $cp['price'], $existingPkgs[$k]])
            : $insPkg->execute([$cp['room_type'], $cp['max_guests'], $cp['name'], $cp['description'], $cp['duration_minutes'], $cp['price']]);
    }
    $packages = $pdo->query('SELECT * FROM packages WHERE active = 1 ORDER BY id ASC')->fetchAll();
} catch (Throwable $ex) {
    $packages = $catalogPackages;
}

// Price per party size for each package. Seeded once per package, so edits made later are kept.
$packageVariants = [];
try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS package_variants (
        id INT AUTO_INCREMENT PRIMARY KEY,
        package_id INT NOT NULL,
        guests INT NOT NULL,
        price DECIMAL(10,2) NOT NULL,
        UNIQUE KEY uq_package_guests (package_id, guests)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pkgIdByName = [];
    foreach ($packages as $pk) $pkgIdByName[strtolower(trim((string)$pk['name']))] = (int)$pk['id'];
    $hasVar = $pdo->prepare('SELECT COUNT(*) FROM package_variants WHERE package_id = ?');
    $insVar = $pdo->prepare('INSERT IGNORE INTO package_variants (package_id, guests, price) VALUES (?, ?, ?)');
    foreach ($catalogPackages as $cp) {
        $pid = $pkgIdByName[strtolower(trim($cp['name']))] ?? 0;
        if (!$pid) continue;
        $hasVar->execute([$pid]);
        if ((int)$hasVar->fetchColumn() > 0) continue;
        foreach ($cp['variants'] as $v) $insVar->execute([$pid, $v[0], $v[1]]);
    }
    foreach ($pdo->query('SELECT package_id, guests, price FROM package_variants ORDER BY package_id, guests')->fetchAll() as $v) {
        $packageVariants[(int)$v['package_id']][] = ['guests' => (int)$v['guests'], 'price' => (float)$v['price']];
    }
} catch (Throwable $ex) {
    error_log('book.php package variants: ' . $ex->getMessage());
}
foreach ($packages as $pk) {
    $pid = (int)$pk['id'];
    if (empty($packageVariants[$pid])) {
        $packageVariants[$pid] = [['guests' => max(1, (int)($pk['max_guests'] ?? 1)), 'price' => (float)$pk['price']]];
    }
}

try {
    $addons = $pdo->query('SELECT * FROM addons WHERE active = 1 ORDER BY name')->fetchAll();
} catch (Throwable $ex) {
    $addons = [];
}

function item_image(array $row, string $kind): string
{
    if (!empty($row['image'])) return preg_match('#^https?://#i', $row['image']) ? $row['image'] : ltrim($row['image'], '/');
    foreach (['jpg', 'jpeg', 'png', 'webp'] as $ext) {
        $path = 'assets/images/' . $kind . '/' . (int)$row['id'] . '.' . $ext;
        if (is_file(__DIR__ . '/' . $path)) return $path;
    }
    return '';
}

function payment_qr_image(array $pv, string $pk): string
{
    if (!empty($pv['qr_image'])) return preg_match('#^https?://#i', $pv['qr_image']) ? $pv['qr_image'] : ltrim($pv['qr_image'], '/');
    foreach (['png', 'jpg', 'jpeg', 'webp'] as $ext) {
        $f = 'assets/images/payments/' . $pk . '.' . $ext;
        if (is_file(__DIR__ . '/' . $f)) return $f;
    }
    return '';
}

$selectedService = isset($_GET['service']) ? (int)$_GET['service'] : 0;
// book.php?category=nail opens the Spa Services tab of that category (used by the homepage treatment menu).
$startCategory = isset($_GET['category']) ? strtolower(trim((string)$_GET['category'])) : '';
if (!isset($serviceCategories[$startCategory])) $startCategory = '';
$error      = $_SESSION['booking_error'] ?? '';
$errorStep  = (int)($_SESSION['booking_error_step'] ?? 1);
$errorField = (string)($_SESSION['booking_error_field'] ?? '');
// Only these fields are sent back to the browser to refill the form after a server-side error.
$oldForm = [];
if ($error && is_array($_SESSION['booking_old'] ?? null)) {
    foreach (['room_id', 'accommodation_type', 'guests', 'guest_items', 'package_id', 'package_guests', 'addon_qty', 'appointment_date', 'appointment_time',
              'customer_name', 'email', 'phone', 'notes', 'payment_method', 'payment_provider', 'payment_plan', 'reference_no'] as $k) {
        if (isset($_SESSION['booking_old'][$k])) $oldForm[$k] = $_SESSION['booking_old'][$k];
    }
}
unset($_SESSION['booking_error'], $_SESSION['booking_error_step'], $_SESSION['booking_error_field'], $_SESSION['booking_old']);

$bookingConfig = [
    'slotsUrl'         => 'book.php?slots=',
    'timeSlots'        => BV_SLOTS,
    'closedWeekday'    => 1,
    'maxYearsAhead'    => 2,
    'downPaymentRates' => $downPayment,
    'initialStep'      => $error ? $errorStep : 1,
    'errorField'       => $error ? $errorField : '',
    'oldForm'          => $oldForm,
    'errorMessage'     => $error,
    'startCategory'    => $startCategory,
    'auth'             => [
        'required' => $authRequired,
        'signedIn' => $authSignedIn,
        'url'      => 'customer_auth.php',
        'csrf'     => bv_customer_csrf(),
        'email'    => is_customer() ? (string)$_SESSION['customer_email'] : '',
        'name'     => is_customer() ? (string)($_SESSION['customer_name'] ?? '') : '',
    ],
];
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#2f4033">
<title>Book an Appointment | Bella Vista Oasis Spa</title>
<link rel="stylesheet" href="assets/style.css">
<style>
:root {
    --bv-ink: #3f2d20; --bv-brown: #5a4030; --bv-brown-dark: #46301f;
    --bv-muted: #6f5f52; --bv-muted-soft: #8a7a6b;
    --bv-green: #648568; --bv-green-soft: #f1f5ef;
    --bv-red: #b83232; --bv-red-soft: #fdf1f1; --bv-gold: #b58a52;
    --bv-card: #fffdf9; --bv-cream: #fbf6ee; --bv-sand: #f1e8dc; --bv-sand-soft: #f6f0e7;
    --bv-line: #e4d9cb; --bv-line-strong: #d9cfc2;
    --bv-font-display: "Cormorant Garamond", Georgia, serif;
    --bv-font-body: "Jost", system-ui, -apple-system, "Segoe UI", sans-serif;
    --bv-radius-card: 20px; --bv-radius-pill: 999px; --bv-btn-height: 42px;
    --hdr-h: 0px;
}

.site-header { min-height: 0 !important; padding: 10px 24px !important; position: sticky !important; top: 0 !important; z-index: 900 !important; background: var(--bv-card) !important; }
.booking-layout { display: grid !important; grid-template-columns: 300px minmax(0, 1fr) !important; align-items: start !important; overflow: visible !important; }

/* Sidebar: photo of the Bella Vista ENTRANCE (assets/images/spa-entrance.jpg). The photo is centered on the glass doors
   and made semi-transparent with a dark green overlay so the white text on top stays easy to read.
   Photo too faint?  Lower the .xx numbers in the gradient.   Text hard to read?  Raise them.
   Want a different part of the photo?  Change the 66% (0% = far left, 100% = far right). */
.booking-aside { padding: 34px 28px !important; position: sticky !important; top: var(--hdr-h) !important; align-self: start !important; height: calc(100vh - var(--hdr-h)) !important; min-height: 0 !important; overflow-y: auto !important;
    background:
        linear-gradient(180deg, rgba(22, 36, 27, .76) 0%, rgba(22, 36, 27, .58) 40%, rgba(22, 36, 27, .60) 70%, rgba(22, 36, 27, .84) 100%),
        url('assets/images/spa-entrance.jpg') 66% center / cover no-repeat,
        #2f4033 !important; }
.booking-aside h1, .booking-aside p, .booking-aside strong, .booking-aside small { text-shadow: 0 1px 10px rgba(8, 16, 11, .65); }

/* Sidebar text: one consistent set of sizes and spacing (headings 36 / 22, body text 15, small label 12) */
.booking-aside .eyebrow { margin: 0 0 16px !important; font-size: 12px !important; line-height: 1.7 !important; letter-spacing: .3em !important; }
.booking-aside h1 { margin: 0 0 20px !important; font-size: 36px !important; line-height: 1.15 !important; }
.booking-aside p:not(.eyebrow) { margin: 0 !important; font-size: 15px !important; line-height: 1.7 !important; color: #f1e6d6 !important; }
.booking-aside .aside-detail { gap: 16px !important; margin-top: 32px !important; align-items: flex-start !important; }
.booking-aside .aside-detail > span { flex: 0 0 26px; font-size: 24px !important; line-height: 1.2 !important; }
.booking-aside .aside-detail strong { margin: 0 0 6px !important; font-size: 22px !important; line-height: 1.2 !important; }
.booking-aside .aside-detail small { margin: 0 !important; font-size: 15px !important; line-height: 1.6 !important; color: #f1e6d6 !important; }
/* Sidebar layout: intro at the top, the two features at the bottom, so the content fills the whole panel
   instead of sitting squeezed together. On short screens the gap shrinks and the panel scrolls. */
.booking-aside { display: flex; flex-direction: column; justify-content: space-between; gap: 40px; }
.booking-aside .aside-intro { padding-top: 12px; }
.booking-aside .aside-details { display: flex; flex-direction: column; gap: 36px; padding-bottom: 12px; }
.booking-aside .aside-details .aside-detail { margin-top: 0 !important; }
.booking-form-wrap { max-width: none !important; padding: 28px clamp(20px, 3vw, 44px) 140px !important; font-family: var(--bv-font-body); line-height: 1.5; }
.booking-form-wrap h3, .booking-form-wrap h4 { font-family: var(--bv-font-display); font-weight: 600; color: var(--bv-ink); }
.booking-head { display: flex; flex-direction: column; align-items: stretch; gap: 16px; margin-bottom: 30px; }
.booking-head h2 { margin: 0; font-size: 32px; line-height: 1.1; }
#stepper { scroll-margin-top: calc(var(--hdr-h) + 16px); }
@media (max-width: 900px) {
    /* minmax(0, 1fr), not 1fr: plain 1fr lets the wide card sliders push the page wider than the screen,
       which is what made phones zoom out. */
    .booking-layout { grid-template-columns: minmax(0, 1fr) !important; }
    .booking-aside { position: static !important; height: auto !important; overflow: visible !important; }
}

.stepper { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 6px 0; margin: 0; padding: 11px 24px; list-style: none; background: var(--bv-sand); border-radius: var(--bv-radius-pill); }
.stepper li { display: flex; align-items: center; gap: 8px; white-space: nowrap; font-size: 13px; color: var(--bv-muted-soft); cursor: pointer; user-select: none; transition: color .15s; }
.stepper li:hover { color: var(--bv-ink); }
.stepper li::before { content: ""; width: 8px; height: 8px; border: 1.5px solid #b8aa9a; border-radius: 50%; }
.stepper li:not(:last-child)::after { content: "›"; margin: 0 10px; color: #b8aa9a; }
.stepper li.active { color: var(--bv-ink); font-weight: 600; }
.stepper li.active::before { background: var(--bv-brown); border-color: var(--bv-brown); }
.stepper li.done { color: var(--bv-green); }
.stepper li.done::before { background: var(--bv-green); border-color: var(--bv-green); }

.step-panel { display: none; }
.step-panel.active { display: block; }
.step-head { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px; margin-bottom: 18px; }
.step-head h3 { margin: 0; font-size: 28px; }
.step-head.is-second { margin-top: 48px; }
.sub-section-title { font-family: var(--bv-font-display); font-size: 24px; font-weight: 600; margin: 24px 0 12px; color: var(--bv-ink); }
.compact-step-wrap { max-width: 660px; }

.bv-btn { display: inline-flex; align-items: center; justify-content: center; gap: 8px; width: 150px; height: var(--bv-btn-height); padding: 0 14px; border: 1px solid var(--bv-brown); border-radius: var(--bv-radius-pill); font: inherit; font-size: 12px; font-weight: 600; letter-spacing: .1em; text-transform: uppercase; cursor: pointer; transition: .15s; line-height: 1; }
.bv-btn--primary { background: var(--bv-brown); color: #fff; }
.bv-btn--primary:hover { background: var(--bv-brown-dark); }
.bv-btn--outline { background: transparent; color: var(--bv-brown); }
.bv-btn--outline:hover { background: var(--bv-sand); }
.step-nav { display: flex; justify-content: flex-end; gap: 10px; margin-top: 24px; }
.step-nav.is-compact { max-width: 660px; }
.step-nav #backBtn { margin-right: auto; }

.alert.error { padding: 13px 18px; margin-bottom: 18px; border-radius: 14px; background: var(--bv-red-soft); border: 1px solid #f0c9c6; color: var(--bv-red); font-size: 14px; font-weight: 500; }

.selected-room-pill { display: inline-flex; align-items: center; gap: 10px; padding: 6px 14px; border-radius: var(--bv-radius-pill); background: var(--bv-green-soft); border: 1px solid #cfe0cc; color: #36593b; font-size: 13px; }
.selected-room-pill[hidden] { display: none !important; }
.selected-room-pill button { padding: 3px 10px; border-radius: var(--bv-radius-pill); border: 1px solid var(--bv-green); background: #fff; color: var(--bv-green); font: inherit; font-size: 11px; font-weight: 600; text-transform: uppercase; cursor: pointer; }

.room-drawer-backdrop { position: fixed; inset: 0; z-index: 1200; background: rgba(32, 20, 12, .42); backdrop-filter: blur(2px); opacity: 0; visibility: hidden; transition: .25s; }
.room-drawer-backdrop.is-open { opacity: 1; visibility: visible; }
.room-drawer { position: fixed; top: 0; right: 0; bottom: 0; z-index: 1201; width: min(390px, 92vw); display: flex; flex-direction: column; justify-content: space-between; padding: 26px 24px; background: var(--bv-card); border-left: 1px solid var(--bv-line); box-shadow: -20px 0 50px rgba(32, 20, 12, .22); transform: translateX(100%); transition: transform .3s ease; overflow-y: auto; }
.room-drawer.is-open { transform: translateX(0); }
.room-drawer-top { display: flex; justify-content: space-between; gap: 12px; }
.room-drawer-eyebrow { font-size: 10.5px; font-weight: 600; letter-spacing: .12em; text-transform: uppercase; color: var(--bv-green); }
.room-drawer-title { margin: 4px 0 0; font-size: 28px; }
.room-drawer-meta { margin: 4px 0 0; font-size: 13px; color: var(--bv-muted); }
.room-drawer-note { margin: 6px 0 0; padding: 8px 12px; border-radius: 10px; background: var(--bv-green-soft); color: #36593b; font-size: 12px; line-height: 1.45; }
.room-drawer-note[hidden] { display: none !important; }
.room-drawer-desc { margin: 10px 0 0; font-size: 13.5px; color: var(--bv-muted); line-height: 1.5; }
.room-drawer-close { width: 34px; height: 34px; border-radius: 50%; border: 1px solid var(--bv-line-strong); background: var(--bv-cream); font-size: 18px; cursor: pointer; display: inline-flex; align-items: center; justify-content: center; }
.room-drawer-section { margin-top: 18px; padding-top: 16px; border-top: 1px dashed var(--bv-line); }

/* ---- Treatment info drawer (opens when a service / package card is clicked) ---- */
.choice-card.treatment-card { cursor: pointer; }
.choice-card.treatment-card:focus-visible { outline: 2px solid var(--bv-green); outline-offset: 3px; }
.svc-drawer-photo { position: relative; height: 200px; margin: 16px 0 0; border-radius: 18px; overflow: hidden; background: linear-gradient(160deg, #6e543e, #362417); display: flex; align-items: center; justify-content: center; color: rgba(247, 239, 228, .5); font-size: 44px; }
.svc-drawer-photo img { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; }
.svc-drawer-facts { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; margin-top: 4px; }
.svc-drawer-fact { padding: 10px 14px; border-radius: 14px; background: var(--bv-green-soft); border: 1px solid #dbe7d8; }
.svc-drawer-fact small { display: block; font-size: 10.5px; font-weight: 600; letter-spacing: .09em; text-transform: uppercase; color: var(--bv-muted); }
.svc-drawer-fact strong { display: block; margin-top: 2px; font-family: var(--bv-font-display); font-size: 21px; font-weight: 600; color: var(--bv-ink); line-height: 1.15; }
.svc-drawer-list { list-style: none; margin: 0; padding: 0; display: grid; gap: 8px; font-size: 13.5px; color: var(--bv-ink); }
.svc-drawer-list li { display: flex; justify-content: space-between; gap: 12px; padding: 8px 12px; border-radius: 12px; background: var(--bv-sand-soft); }
.svc-drawer-list li span:last-child { font-weight: 600; white-space: nowrap; }
.svc-drawer-list.is-includes li { justify-content: flex-start; background: none; padding: 0; }
.svc-drawer-list.is-includes li::before { content: "✓"; color: var(--bv-green); font-weight: 700; }
#svcDrawerBtn.is-added { background: var(--bv-green); border-color: var(--bv-green); }

/* ---- Sign up / log in popup (customers must verify their email before booking) ---- */
#authLogoutLink[hidden] { display: none !important; }
.auth-backdrop { position: fixed; inset: 0; z-index: 1300; background: rgba(32, 20, 12, .5); backdrop-filter: blur(3px); }
.auth-backdrop[hidden], .auth-modal[hidden] { display: none !important; }
.auth-modal { position: fixed; z-index: 1301; left: 50%; top: 50%; transform: translate(-50%, -50%); width: min(430px, calc(100vw - 28px)); max-height: calc(100vh - 28px); max-height: calc(100dvh - 28px); overflow-y: auto; padding: 32px 32px 26px; background: var(--bv-card); border: 1px solid var(--bv-line); border-radius: 26px; box-shadow: 0 30px 70px rgba(32, 20, 12, .35); font-family: var(--bv-font-body); color: var(--bv-ink); }
.auth-close { position: absolute; top: 14px; right: 14px; width: 34px; height: 34px; border-radius: 50%; border: 1px solid var(--bv-line-strong); background: var(--bv-cream); font-size: 18px; line-height: 1; cursor: pointer; display: inline-flex; align-items: center; justify-content: center; color: var(--bv-ink); }
.auth-brand { text-align: center; font-family: var(--bv-font-display); font-size: 19px; letter-spacing: .26em; color: var(--bv-green); }
.auth-modal h3 { margin: 6px 0 18px; text-align: center; font-family: var(--bv-font-display); font-size: 28px; font-weight: 600; }
.auth-sub { margin: 0 0 18px; text-align: center; font-size: 13.5px; color: var(--bv-muted); line-height: 1.5; }
.auth-sub strong { color: var(--bv-ink); word-break: break-all; }
.auth-tabs[hidden] { display: none !important; }
.auth-tabs { display: grid; grid-template-columns: 1fr 1fr; gap: 4px; padding: 4px; margin-bottom: 18px; border-radius: 999px; background: var(--bv-sand); }
.auth-tabs button { height: 36px; border: 0; border-radius: 999px; background: transparent; font: inherit; font-size: 12px; font-weight: 600; letter-spacing: .09em; text-transform: uppercase; color: var(--bv-muted); cursor: pointer; }
.auth-tabs button.active { background: var(--bv-card); color: var(--bv-ink); box-shadow: 0 2px 8px rgba(63, 45, 32, .12); }
.auth-alert { margin-bottom: 14px; padding: 10px 14px; border-radius: 12px; font-size: 13px; line-height: 1.45; background: var(--bv-red-soft); border: 1px solid #f0c9c6; color: var(--bv-red); }
.auth-alert.ok { background: var(--bv-green-soft); border-color: #cfe0cc; color: #36593b; }
.auth-alert[hidden] { display: none !important; }
.auth-form { display: grid; gap: 14px; }
.auth-form[hidden] { display: none !important; }
.auth-form label { display: grid; gap: 5px; font-size: 12.5px; font-weight: 500; }
.auth-modal *, .auth-modal *::before, .auth-modal *::after { box-sizing: border-box; }
.auth-form input { width: 100%; max-width: 100%; height: 42px; padding: 0 16px; border: 1px solid var(--bv-line); border-radius: 999px; background: #fff; font: inherit; font-size: 14px; color: var(--bv-ink); }
.auth-form input:focus { outline: 2px solid rgba(100, 133, 104, .35); border-color: var(--bv-green); }
.auth-form input.has-error { border-color: var(--bv-red); }
.auth-pw { position: relative; }
.auth-pw input { padding-right: 62px; }
.auth-pw button { position: absolute; right: 8px; top: 50%; transform: translateY(-50%); border: 0; background: none; font: inherit; font-size: 12px; font-weight: 600; color: var(--bv-muted-soft); cursor: pointer; padding: 4px 8px; }
.auth-hint { font-size: 11.5px; color: var(--bv-muted-soft); font-weight: 400; }
.auth-form .bv-btn { width: 100%; margin-top: 4px; }
.auth-form .bv-btn[disabled] { opacity: .6; cursor: progress; }
.auth-code { text-align: center; letter-spacing: .5em; font-size: 22px !important; font-weight: 600; padding-left: 26px !important; }
.auth-links { display: flex; justify-content: space-between; gap: 10px; font-size: 12.5px; }
.auth-links button { border: 0; background: none; padding: 0; font: inherit; color: var(--bv-green); font-weight: 600; cursor: pointer; text-decoration: underline; text-underline-offset: 3px; }
.auth-links button[disabled] { color: var(--bv-muted-soft); text-decoration: none; cursor: default; }
.auth-toast { position: fixed; left: 50%; top: 84px; transform: translateX(-50%); z-index: 1400; padding: 10px 18px; border-radius: 999px; background: var(--bv-ink); color: #fff; font-size: 13px; box-shadow: 0 10px 30px rgba(32, 20, 12, .3); }
.auth-toast[hidden] { display: none !important; }
#email[readonly] { background: var(--bv-sand-soft); color: var(--bv-muted); cursor: not-allowed; }
@media (max-width: 760px) { .auth-modal { padding: 28px 22px 22px; } }
.room-drawer-label { display: block; font-size: 11px; font-weight: 600; letter-spacing: .09em; text-transform: uppercase; color: var(--bv-muted); margin-bottom: 10px; }
.guest-fixed-pill { display: flex; align-items: center; justify-content: space-between; padding: 10px 16px; border-radius: var(--bv-radius-pill); background: var(--bv-green-soft); border: 1px solid #cfe0cc; color: #36593b; font-size: 14px; font-weight: 600; }
.guest-fixed-pill[hidden], .guest-family-select[hidden] { display: none !important; }
.guest-family-select { width: 100%; height: 42px; padding: 0 16px; border: 1px solid var(--bv-line-strong); border-radius: var(--bv-radius-pill); background: #fff; font: inherit; font-weight: 600; cursor: pointer; }
.amenities-clean-list { display: grid; gap: 9px; margin: 0; padding: 0; list-style: none; font-size: 13.5px; }
.amenities-clean-list li { display: flex; gap: 9px; }
.amenities-clean-list li::before { content: "✓"; width: 18px; height: 18px; border-radius: 50%; background: var(--bv-green-soft); color: var(--bv-green); display: inline-flex; align-items: center; justify-content: center; font-size: 10.5px; font-weight: 700; flex-shrink: 0; }

.field-error { display: flex; align-items: center; gap: 6px; margin-top: 8px; color: var(--bv-red) !important; font-size: 12px !important; font-weight: 500; }
.field-error:empty, .field-error[hidden] { display: none !important; }
.field-error::before { content: "⚠"; font-size: 12px; }
.field-notice { display: block; margin-top: 8px; color: #8a5a14; font-size: 12.5px; font-weight: 500; }
.field-notice:empty { display: none; }
.invalid-input { border-color: var(--bv-red) !important; background: var(--bv-red-soft) !important; box-shadow: 0 0 0 3px rgba(184, 50, 50, .15) !important; }
.valid-input { border-color: var(--bv-green) !important; }

.choice-tabs { display: flex; flex-wrap: wrap; gap: 6px 4px; margin: 0 0 16px; border-bottom: 1px solid var(--bv-line); }
.choice-tab { margin-bottom: -1px; padding: 9px 14px; border: 0; border-bottom: 2px solid transparent; background: none; color: var(--bv-muted); font: inherit; font-size: 13px; cursor: pointer; }
.choice-tab.active { border-bottom-color: var(--bv-brown); color: var(--bv-brown); font-weight: 600; }
.choice-tab[hidden] { display: none !important; }
.choice-tab .count { display: none; margin-left: 5px; padding: 1px 7px; border-radius: var(--bv-radius-pill); background: var(--bv-green); color: #fff; font-size: 11px; }
.choice-tab .count.show { display: inline-block; }
.choice-panel { display: none; }
.choice-panel.active { display: block; }

.slider { position: relative; }
.choice-list { display: flex; gap: 18px; padding: 8px 4px 14px; overflow-x: auto; scroll-snap-type: x mandatory; scroll-behavior: smooth; scrollbar-width: none; }
.choice-list::-webkit-scrollbar { display: none; }
.slider-btn { position: absolute; top: 44%; z-index: 5; width: 40px; height: 40px; border: 1px solid var(--bv-line-strong); border-radius: 50%; background: var(--bv-card); color: var(--bv-brown); font-size: 20px; cursor: pointer; box-shadow: 0 6px 16px rgba(63, 45, 32, .14); display: inline-flex; align-items: center; justify-content: center; }
.slider-btn.prev { left: -12px; }
.slider-btn.next { right: -12px; }
.slider-btn:disabled { opacity: 0; pointer-events: none; }

.choice-card { position: relative; display: flex; flex: 0 0 clamp(240px, 30%, 285px); flex-direction: column; justify-content: flex-end; height: 405px; padding: 7px; border: 1px solid rgba(90, 64, 48, .55); border-radius: 210px 210px 18px 18px; cursor: pointer; scroll-snap-align: start; transition: transform .22s, border-color .22s, box-shadow .22s; overflow: visible; }
.choice-card input[type="radio"] { position: absolute; opacity: 0; pointer-events: none; }
.choice-card:hover { transform: translateY(-4px); border-color: var(--bv-brown); box-shadow: 0 14px 28px rgba(45, 30, 18, .2); }
.choice-card.selected { border-color: var(--bv-green); box-shadow: 0 0 0 2px var(--bv-green), 0 12px 24px rgba(100, 133, 104, .22); }
.choice-card.is-dd-open { z-index: 40; }
.choice-card[hidden] { display: none !important; }

.choice-thumb { position: absolute; inset: 7px; z-index: 0; display: flex; align-items: center; justify-content: center; overflow: hidden; border-radius: 203px 203px 12px 12px; background: linear-gradient(160deg, #6e543e, #362417); pointer-events: none; }
/* Dark overlay on the photo (ORIGINAL look restored): the whole card is tinted dark, and it gets darker toward the bottom
   where the text sits. The top is kept a little lighter so the picture is still visible.
   Photo too dark?  Lower the .28 / .40 numbers.   Text hard to read?  Raise the .78 / .95 numbers. */
.choice-thumb::after { content: ""; position: absolute; inset: 0; background: linear-gradient(180deg, rgba(32, 20, 12, .08) 0%, rgba(28, 17, 10, .08) 50%, rgba(24, 14, 9, .62) 74%, rgba(22, 13, 8, .94) 100%); }
.choice-thumb img { width: 100%; height: 100%; object-fit: cover; }
.thumb-ph { position: relative; z-index: 1; margin-bottom: 90px; color: rgba(247, 239, 228, .45); font-size: 44px; }

/* Text block (ORIGINAL layout restored, then lowered a little): the description reserves 3 lines so every card's
   name and price line up. Bottom padding and row gap are smaller than before, so the text sits lower
   and more of the picture shows above it.
   Want the text even lower?  Reduce the 8px bottom padding or the 4px row gap.  Higher?  Raise them. */
.choice-body { position: relative; z-index: 1; display: grid; grid-template-columns: auto 1fr; align-items: center; gap: 3px 10px; padding: 0 16px 10px; overflow: visible; }
.choice-facts { display: contents; }

/* Card text: same look as the homepage treatment menu.
   Names = Cormorant Garamond, white. Description = Jost, soft cream (#f1e6d6). Duration = gold (#e3cb9a).
   The long selectors + text-fill-color make sure assets/style.css can never turn them dark again. */
body.booking-page .booking-form-wrap .choice-card .choice-body .choice-facts .fact:not(.price) {
    grid-column: 1 / -1; order: 1;
    font-family: var(--bv-font-body) !important; font-size: 10px; font-weight: 500; letter-spacing: .16em; text-transform: uppercase; line-height: 1.3;
    min-width: 0; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
    color: #e3cb9a !important; -webkit-text-fill-color: #e3cb9a !important;
    text-shadow: 0 1px 8px rgba(0, 0, 0, .55);
}
body.booking-page .booking-form-wrap .choice-card .choice-body .choice-name {
    grid-column: 1 / -1; order: 2;
    font-family: var(--bv-font-display) !important; font-size: 19px; font-weight: 500; line-height: 1.15;
    display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden;
    color: #fff !important; -webkit-text-fill-color: #fff !important;
    text-shadow: 0 2px 14px rgba(0, 0, 0, .5);
}
body.booking-page .booking-form-wrap .choice-card .choice-body .choice-desc {
    /* The full description now opens in the info drawer when the card is clicked, so the card stays compact. */
    display: none !important;
    grid-column: 1 / -1; order: 3;
    font-family: var(--bv-font-body) !important; font-size: 13px; font-weight: 400; line-height: 1.5;
    color: #f1e6d6 !important; -webkit-text-fill-color: #f1e6d6 !important;
    text-shadow: 0 1px 8px rgba(0, 0, 0, .6);
}
body.booking-page .booking-form-wrap .choice-card .choice-body .choice-facts .fact.price {
    grid-column: 1; order: 4;
    font-family: var(--bv-font-display) !important; font-size: 18px; font-weight: 500;
    color: #fff !important; -webkit-text-fill-color: #fff !important;
    text-shadow: 0 1px 8px rgba(0, 0, 0, .5);
}

.choice-card .choice-btn {
    grid-column: 2 !important;
    justify-self: end !important;
    order: 5 !important;
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;
    gap: 5px !important;
    height: 30px !important;
    min-height: 30px !important;
    padding: 0 13px !important;
    margin: 0 !important;
    border: 1px solid rgba(255, 255, 255, .48) !important;
    border-radius: var(--bv-radius-pill) !important;
    background: rgba(26, 16, 10, .48) !important;
    color: #fff !important;
    font-family: var(--bv-font-body) !important;
    font-size: 10.5px !important;
    font-weight: 600 !important;
    letter-spacing: .09em !important;
    text-transform: uppercase !important;
    line-height: 1 !important;
    white-space: nowrap !important;
    vertical-align: middle !important;
    cursor: pointer !important;
}
.choice-card .choice-btn span { display: inline-flex; align-items: center; line-height: 1; }
.choice-card .choice-btn .on { display: none !important; }
.choice-card.selected .choice-btn { border-color: var(--bv-green) !important; background: var(--bv-green) !important; color: #fff !important; }
.choice-card.selected .choice-btn .on { display: inline-flex !important; }
.choice-card.selected .choice-btn .off { display: none !important; }

.guest-assign-wrap { position: relative; grid-column: 1 / -1; order: 6; margin-top: 6px; }
.guest-assign-wrap[hidden] { display: none !important; }
.guest-dd-trigger { display: flex; align-items: center; justify-content: space-between; width: 100%; padding: 6px 12px; border-radius: var(--bv-radius-pill); border: 1px solid rgba(255, 255, 255, .35); background: rgba(255, 255, 255, .96); color: var(--bv-ink); font: inherit; font-size: 12px; cursor: pointer; }
.guest-dd-trigger strong { color: var(--bv-green); }
.guest-dd-trigger strong.is-empty { color: var(--bv-muted); font-weight: 500; }
.guest-dd-menu { position: absolute; left: 0; right: 0; bottom: calc(100% + 6px); z-index: 60; padding: 6px; border-radius: 14px; background: #fff; border: 1px solid var(--bv-line-strong); box-shadow: 0 12px 28px rgba(32, 20, 12, .28); max-height: 165px; overflow-y: auto; }
.guest-dd-menu[hidden] { display: none !important; }
.guest-dd-item { display: flex; align-items: center; gap: 8px; padding: 5px 8px; border-radius: 7px; font-size: 12px; color: var(--bv-ink); cursor: pointer; }
.guest-dd-item:hover { background: var(--bv-sand-soft); }
.guest-dd-item.is-all { border-bottom: 1px dashed var(--bv-line); margin-bottom: 4px; font-weight: 600; }

.addon-dropdown-wrap { margin-top: 30px; max-width: 500px; }
.addon-trigger { display: flex; align-items: center; justify-content: space-between; width: 100%; padding: 12px 18px; border: 1px solid var(--bv-line-strong); border-radius: var(--bv-radius-pill); background: var(--bv-card); font: inherit; font-size: 14px; cursor: pointer; }
.addon-trigger.has-items { border-color: var(--bv-green); font-weight: 600; color: var(--bv-ink); }
.addon-menu { margin-top: 6px; background: var(--bv-card); border: 1px solid var(--bv-line); border-radius: 18px; padding: 8px; box-shadow: 0 10px 24px rgba(63, 45, 32, .1); }
.addon-menu[hidden] { display: none; }
.addon-item { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 10px 12px; border-radius: 12px; font-size: 13.5px; transition: background .15s; }
.addon-item:hover { background: var(--bv-sand-soft); }
.addon-item.is-selected { background: var(--bv-green-soft); }
.addon-info { display: flex; flex-direction: column; gap: 2px; flex: 1; min-width: 0; }
.addon-info strong { color: var(--bv-ink); font-size: 13.5px; }
.addon-info small { color: var(--bv-muted); font-size: 12px; }
.addon-stepper { display: inline-flex; align-items: center; gap: 6px; background: #fff; border: 1px solid var(--bv-line-strong); border-radius: var(--bv-radius-pill); padding: 3px 6px; flex-shrink: 0; }
.addon-item.is-selected .addon-stepper { border-color: var(--bv-green); }
.addon-qty-btn { width: 26px; height: 26px; border: 0; border-radius: 50%; background: var(--bv-sand); color: var(--bv-brown); font: inherit; font-size: 15px; font-weight: 700; line-height: 1; cursor: pointer; display: inline-flex; align-items: center; justify-content: center; transition: .15s; }
.addon-qty-btn:hover:not(:disabled) { background: var(--bv-brown); color: #fff; }
.addon-qty-btn:disabled { opacity: .35; cursor: not-allowed; }
.addon-qty-val { min-width: 22px; text-align: center; font-weight: 700; font-size: 13px; color: var(--bv-ink); user-select: none; }

.datetime-layout { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 290px), 1fr)); max-width: 780px; gap: 20px; }
.datetime-card { display: flex; flex-direction: column; padding: 18px; border: 1px solid var(--bv-line); border-radius: var(--bv-radius-card); background: var(--bv-card); }
.datetime-card-head { display: flex; align-items: center; justify-content: space-between; height: 38px; margin-bottom: 12px; }
.datetime-card-head h4 { margin: 0; font-size: 22px; }
.calendar-nav { width: 32px; height: 32px; border: 1px solid var(--bv-line); border-radius: 50%; background: #fff; cursor: pointer; display: inline-flex; align-items: center; justify-content: center; }
.calendar-select { border: 0; background: transparent; font-family: var(--bv-font-display); font-size: 20px; font-weight: 600; color: var(--bv-ink); cursor: pointer; }
.calendar-weekdays, .calendar-days { display: grid; grid-template-columns: repeat(7, 1fr); gap: 4px; text-align: center; }
.calendar-weekdays span { font-size: 11.5px; color: var(--bv-muted-soft); text-transform: uppercase; padding-bottom: 6px; }
.calendar-days { grid-auto-rows: 36px; }
.calendar-day { border: 0; border-radius: 50%; background: none; font: inherit; font-size: 13.5px; cursor: pointer; }
.calendar-day:hover:not(:disabled) { background: var(--bv-sand); }
.calendar-day:disabled { color: #c3b8aa; cursor: not-allowed; }
.calendar-day.is-selected { background: var(--bv-brown); color: #fff; }
.calendar-note { margin: auto 0 0; padding-top: 10px; font-size: 12px; color: var(--bv-muted-soft); text-align: center; }

.time-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 10px; }
.time-slot input { position: absolute; opacity: 0; }
.time-slot > span { display: flex; flex-direction: column; align-items: center; justify-content: center; min-height: 46px; border: 1px solid var(--bv-line-strong); border-radius: 10px; background: var(--bv-card); font-size: 13.5px; font-weight: 500; cursor: pointer; }
.time-slot input:checked + span { border-color: var(--bv-brown); background: var(--bv-brown); color: #fff; }
.time-slot.is-booked > span, .time-slot.is-passed > span, .time-slot.is-unknown > span { background: #f4efe9; color: var(--bv-muted-soft); cursor: not-allowed; }
.time-slot em { font-size: 10.5px; font-style: normal; }
.time-slot.is-booked em { color: var(--bv-red); }
.time-hint { margin: 12px 0 0; font-size: 13px; color: var(--bv-muted); text-align: center; }
.time-legend { display: flex; justify-content: center; gap: 16px; margin: auto 0 0; padding: 12px 0 0; list-style: none; font-size: 12px; color: var(--bv-muted); }
.time-legend li { display: flex; align-items: center; gap: 6px; }
.legend-swatch { width: 11px; height: 11px; border: 1px solid var(--bv-line-strong); border-radius: 3px; }
.legend-swatch.is-selected { background: var(--bv-brown); border-color: var(--bv-brown); }
.legend-swatch.is-booked { background: #f4efe9; }

.pay-label { display: block; margin-bottom: 8px; font-size: 13px; font-weight: 600; }
.pay-select { position: relative; margin-bottom: 16px; }
.pay-trigger { display: flex; align-items: center; justify-content: space-between; width: 100%; padding: 12px 18px; border: 1px solid var(--bv-line-strong); border-radius: var(--bv-radius-pill); background: var(--bv-card); font: inherit; font-size: 14px; cursor: pointer; }
.pay-trigger.has-value { font-weight: 600; color: var(--bv-ink); }
.pay-options { position: absolute; top: calc(100% + 4px); inset-inline: 0; z-index: 30; margin: 0; padding: 8px; list-style: none; border: 1px solid var(--bv-line); border-radius: var(--bv-radius-card); background: var(--bv-card); box-shadow: 0 14px 30px rgba(63, 45, 32, .16); }
.pay-options[hidden], .pay-box[hidden], .pay-detail[hidden], .prov-panel[hidden], .pay-fields-wrap[hidden], .pay-mode-group[hidden] { display: none !important; }
.pay-option { display: flex; align-items: center; gap: 12px; padding: 10px 14px; border-radius: 12px; cursor: pointer; }
.pay-option:hover { background: var(--bv-sand-soft); }
.pay-icon { width: 36px; height: 36px; border-radius: 50%; background: var(--bv-sand); color: var(--bv-brown); display: flex; align-items: center; justify-content: center; font-weight: 600; }
.pay-box { padding: 18px; border: 1px solid var(--bv-line); border-radius: var(--bv-radius-card); background: var(--bv-card); }

.pay-mode-group { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; margin-bottom: 14px; }
.pay-mode-pill { display: flex; flex-direction: column; gap: 2px; padding: 11px 14px; border: 1px solid var(--bv-line-strong); border-radius: 14px; background: var(--bv-cream); cursor: pointer; transition: .15s; }
.pay-mode-pill input { position: absolute; opacity: 0; }
.pay-mode-pill strong { font-size: 13.5px; color: var(--bv-ink); }
.pay-mode-pill small { font-size: 11.5px; color: var(--bv-muted); }
.pay-mode-pill.selected { border-color: var(--bv-green); background: var(--bv-green-soft); }

.pay-amounts { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
.pay-amounts.is-single { grid-template-columns: 1fr; }
.pay-amounts div { padding: 13px 16px; border-radius: 12px; background: var(--bv-sand-soft); }
.pay-amounts div[hidden] { display: none !important; }
.pay-amounts span { display: block; font-size: 12px; color: var(--bv-muted); }
.pay-amounts strong { font-size: 20px; color: var(--bv-brown); }
.pay-note { margin: 12px 0 0; font-size: 13px; color: var(--bv-muted); }
.pay-detail { margin-top: 16px; padding-top: 16px; border-top: 1px dashed #e0d4c3; }
.pay-where { display: grid; gap: 8px; padding: 14px; border-radius: 12px; background: var(--bv-sand-soft); font-size: 13px; }
.pay-where div { display: flex; justify-content: space-between; align-items: baseline; gap: 18px; }
.prov-list { display: grid; grid-template-columns: repeat(auto-fill, minmax(145px, 1fr)); gap: 10px; }
.prov-row { display: flex; align-items: center; gap: 10px; padding: 10px 12px; border: 1px solid var(--bv-line); border-radius: 14px; background: var(--bv-card); cursor: pointer; }
.prov-row input { position: absolute; opacity: 0; }
.prov-row.selected { border-color: var(--bv-green); background: var(--bv-green-soft); }
.prov-logo { width: 30px; height: 30px; border-radius: 50%; background: var(--bv-sand); display: flex; align-items: center; justify-content: center; font-weight: 700; font-size: 12px; }
.prov-panel { display: grid; grid-template-columns: 140px 1fr; gap: 18px; align-items: center; margin-top: 14px; padding: 16px; border: 1px solid var(--bv-line); border-radius: 16px; background: var(--bv-cream); }
.pay-qr { width: 140px; height: 140px; padding: 6px; border: 1px solid var(--bv-line); border-radius: 12px; background: #fff; object-fit: contain; }
.pay-qr.placeholder { display: flex; align-items: center; justify-content: center; border-style: dashed; color: var(--bv-muted-soft); font-size: 12px; }
.prov-info dl > div { display: flex; justify-content: space-between; align-items: center; gap: 14px; padding: 7px 0; border-bottom: 1px solid #f0e8dc; font-size: 13px; }
.prov-info dd { display: inline-flex; align-items: center; gap: 8px; margin: 0; font-weight: 600; }
.prov-amount { display: flex; justify-content: space-between; margin-top: 10px; padding: 9px 12px; border-radius: 10px; background: #fff; font-size: 13px; }
.copy-btn { height: 26px; padding: 0 10px; border: 1px solid var(--bv-brown); border-radius: var(--bv-radius-pill); background: transparent; cursor: pointer; font-size: 11px; display: inline-flex; align-items: center; justify-content: center; line-height: 1; }
.pay-fields-wrap { margin-top: 18px; padding-top: 18px; border-top: 1px dashed #e0d4c3; }
.file-drop { display: block; padding: 16px; border: 1.5px dashed #cdbfae; border-radius: 14px; background: var(--bv-cream); text-align: center; cursor: pointer; }
.file-drop input { display: none; }
.file-drop.has-file { border-style: solid; border-color: var(--bv-green); background: var(--bv-green-soft); }
.file-illus { display: block; width: 150px; max-width: 70%; height: auto; margin: 0 auto 10px; overflow: visible; }
.file-illus .fi-blob { fill: var(--bv-sand); opacity: .75; }
.file-illus .fi-card { fill: none; stroke: #d3c6b4; stroke-width: 1.5; stroke-dasharray: 4 3.5; opacity: .75; }
.file-illus .fi-front { fill: var(--bv-card); stroke: #c9baa6; opacity: .95; }
.file-illus .fi-disc { fill: var(--bv-sand); }
.file-illus .fi-plus path { fill: none; stroke: var(--bv-muted-soft); stroke-width: 4.5; stroke-linecap: round; opacity: .6; }
.file-illus .fi-check { display: none; fill: none; stroke: var(--bv-green); stroke-width: 4.5; stroke-linecap: round; stroke-linejoin: round; }
.file-illus .fi-dot { fill: #c9baa6; opacity: .8; }
.file-illus .fi-ring { fill: none; stroke: #fff; stroke-width: 1.8; opacity: .9; }
.file-illus .fi-spark { fill: none; stroke: #fff; stroke-width: 1.8; stroke-linecap: round; opacity: .9; }
.file-drop:hover .fi-disc { fill: #e6dccd; }
.file-drop.has-file .fi-disc { fill: #cfe0cc; }
.file-drop.has-file .fi-plus { display: none; }
.file-drop.has-file .fi-check { display: block; }
.file-drop.has-file .fi-front { stroke: var(--bv-green); }

.summary-card { position: fixed; right: 24px; bottom: 24px; z-index: 1000; width: 325px; max-width: calc(100vw - 24px); border: 1px solid #eadfce; border-radius: var(--bv-radius-card); background: var(--bv-cream); box-shadow: 0 18px 40px rgba(63, 45, 32, .22); }
.summary-head { display: flex; align-items: center; gap: 10px; padding: 10px 14px; cursor: grab; user-select: none; }
.summary-title { flex: 1; min-width: 0; }
.summary-title strong { display: block; font-size: 14px; }
.summary-title small { display: block; overflow: hidden; color: var(--bv-muted); font-size: 12px; text-overflow: ellipsis; white-space: nowrap; }
.summary-head-total { color: var(--bv-brown); font-size: 16px; }
.summary-toggle { width: 28px; height: 28px; border: 1px solid var(--bv-line-strong); border-radius: 50%; background: #fff; cursor: pointer; display: inline-flex; align-items: center; justify-content: center; }
.summary-card.is-open .summary-toggle { transform: rotate(180deg); }
.summary-body { max-height: 60vh; padding: 12px 14px 14px; overflow-y: auto; border-top: 1px solid #eadfce; }
.summary-body[hidden] { display: none; }
.apply-all-bar { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-bottom: 12px; padding: 8px 10px; border-radius: 12px; background: var(--bv-green-soft); font-size: 12px; color: #36593b; }
.apply-all-bar[hidden] { display: none; }
.apply-all-btn { padding: 4px 10px; border-radius: var(--bv-radius-pill); border: 0; background: var(--bv-green); color: #fff; font: inherit; font-size: 11px; font-weight: 600; cursor: pointer; }
.summary-box { padding: 10px 12px; border-radius: 12px; background: #efebe6; font-size: 12.5px; }
.breakdown .row { display: flex; justify-content: space-between; gap: 10px; padding: 3px 0; }
.breakdown .row-head { padding: 12px 0 4px; color: var(--bv-muted); font-size: 10.5px; font-weight: 600; letter-spacing: .1em; text-transform: uppercase; }
.breakdown .row-head:first-child { padding-top: 0; }
.breakdown .row.item { align-items: flex-start; padding: 5px 0; }
.breakdown .row-main { display: flex; flex-direction: column; gap: 2px; min-width: 0; }
.breakdown .row-name { color: var(--bv-ink); font-weight: 500; }
.breakdown .row-calc { color: var(--bv-muted); font-size: 11.5px; }
.breakdown .row-amt { font-weight: 600; white-space: nowrap; }
.summary-meta { margin: 10px 0 0; font-size: 12.5px; }
.summary-meta div { display: flex; justify-content: space-between; align-items: baseline; gap: 16px; padding: 6px 0; border-bottom: 1px dashed #e0d4c3; }
.summary-total { display: flex; justify-content: space-between; align-items: baseline; gap: 12px; margin-top: 12px; padding-top: 12px; border-top: 1px solid #e0d4c3; font-size: 14px; font-weight: 600; }
.summary-total strong { color: var(--bv-brown); font-size: 18px; }
.summary-split { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; margin-top: 10px; }
.summary-split.is-single { grid-template-columns: 1fr; }
.summary-split div { display: flex; flex-direction: column; gap: 3px; padding: 10px 12px; border-radius: 10px; background: #efebe6; font-size: 12px; }
.summary-split div[hidden] { display: none !important; }

.review-box { margin-bottom: 18px; border: 1px solid var(--bv-line); border-radius: 16px; background: var(--bv-card); padding: 14px 18px; }
.review-box div { display: flex; justify-content: space-between; gap: 16px; padding: 9px 0; border-bottom: 1px solid #f0e8dc; font-size: 13.5px; }
.review-box div:last-child { border-bottom: 0; }
.review-box dt { color: var(--bv-muted); }
.review-box dd { margin: 0; font-weight: 600; text-align: right; }

.policy-box { margin-bottom: 16px; border: 1px solid var(--bv-line); border-left: 3.5px solid var(--bv-brown); border-radius: 16px; background: var(--bv-card); padding: 18px 20px; }
.policy-box h4 { margin: 0 0 12px; font-size: 22px; display: flex; align-items: center; gap: 8px; }
.policy-box ul { display: grid; gap: 10px; margin: 0; padding: 0; list-style: none; }
.policy-box li { display: grid; grid-template-columns: 14px 1fr; gap: 8px; font-size: 13px; line-height: 1.48; color: var(--bv-muted); padding-bottom: 9px; border-bottom: 1px dashed #efe6d8; }
.policy-box li:last-child { border-bottom: 0; padding-bottom: 0; }
.policy-box li::before { content: "•"; color: var(--bv-gold); font-weight: 700; font-size: 15px; line-height: 1.2; }
.policy-box li .pol-text { min-width: 0; overflow-wrap: break-word; }
.policy-box li strong { color: var(--bv-ink); font-weight: 600; }
.terms-check-row { display: flex; align-items: center; gap: 10px; padding: 12px 16px; border-radius: 14px; background: var(--bv-sand-soft); border: 1px solid var(--bv-line); font-size: 13.5px; font-weight: 500; color: var(--bv-ink); cursor: pointer; }
.terms-check-row input { width: 17px; height: 17px; accent-color: var(--bv-green); cursor: pointer; }

.choice-card .choice-facts .fact.price { white-space: nowrap; line-height: 1.1; }
.choice-card .choice-facts .fact.price small { margin-left: 3px; font-family: var(--bv-font-body); font-size: 11.5px; font-weight: 400; letter-spacing: .02em; opacity: .85; }
.variant-wrap { grid-column: 1 / -1; order: 6; display: block; margin: 6px 0 0; }
.summary-split span { color: var(--bv-muted); font-size: 11.5px; }
.summary-split strong { color: var(--bv-brown); font-size: 15px; }
.summary-meta dt { color: var(--bv-muted); }
.summary-meta dd { margin: 0; font-weight: 600; text-align: right; }
.pay-where strong { text-align: right; }
.prov-info dl { margin: 0; }
.prov-info dt { color: var(--bv-muted); }
.pay-amounts span { margin-bottom: 4px; }
.pay-option small { display: block; margin-top: 2px; color: var(--bv-muted); line-height: 1.4; }
/* Package "Number of guests" dropdown (reuses the guest dropdown look) */
.variant-wrap .guest-dd-item.active { background: var(--bv-green-soft); font-weight: 600; }
.variant-wrap .guest-dd-item.active::after { content: "✓"; margin-left: auto; color: var(--bv-green); }
/* =====================================================================
   RESPONSIVE DESIGN (RWD)
   Breakpoints: 1400+ big desktop | 901-1399 desktop | 761-900 tablet | <=760 phone | <=380 small phone
   ===================================================================== */
html { -webkit-text-size-adjust: 100%; text-size-adjust: 100%; }
/* The closed room drawer is parked off-screen, but its shadow used to leak onto the right edge of the page. */
.room-drawer:not(.is-open) { box-shadow: none; }
body.booking-page { overflow-x: hidden; }

/* A grid/flex child can never be narrower than its content unless min-width is 0.
   This stops the card sliders and the stepper from stretching the page. */
.booking-layout > *, .booking-form-wrap, .booking-head, .step-panel, .slider, .choice-panel,
.datetime-layout > *, .compact-step-wrap, .pay-box, .pay-detail, .prov-panel > * { min-width: 0; }

/* No 300ms tap delay and no accidental double-tap zoom on buttons and controls */
.booking-page :is(button, a, label, select, summary, .calendar-day, .time-slot, .choice-card) { touch-action: manipulation; }
.booking-page :is(button, .choice-tab, .stepper li, .bv-btn, .choice-btn) { -webkit-tap-highlight-color: rgba(100, 133, 104, .18); }

.hide-sm { display: inline; }
.choice-list { overscroll-behavior-x: contain; -webkit-overflow-scrolling: touch; }

/* ---------- Big desktop: keep the form centered instead of stretching edge to edge ---------- */
@media (min-width: 1400px) {
    .booking-form-wrap { padding-inline: max(44px, calc((100% - 1180px) / 2)) !important; }
}

/* ---------- Touch devices: no "stuck" hover state after a tap ---------- */
@media (hover: none) {
    .choice-card:hover:not(.selected) { transform: none; border-color: rgba(90, 64, 48, .55); }
    .booking-page .choice-card:hover:not(.selected) { box-shadow: none !important; }
    .booking-page .choice-card:hover:not(.selected) .choice-btn { background: var(--sage-100, #eaf0e7) !important; color: var(--sage-700, #4f6b55) !important; }
}

/* ---------- Tablet: keep the 5 steps on one line ---------- */
@media (min-width: 761px) and (max-width: 1100px) {
    .stepper { padding: 10px 18px; }
    .stepper li { gap: 6px; font-size: 12.5px; }
    .stepper li:not(:last-child)::after { margin: 0 2px 0 6px; }
}

/* ---------- Tablet and phone: the header nav must stay visible ----------
   assets/style.css hides .nav-links under 760px and expects a hamburger button,
   but this page's header has none, so the links used to disappear on phones. */
@media (max-width: 760px) {
    .site-header { height: auto !important; min-height: 0 !important; padding: 8px 14px !important; gap: 10px; flex-wrap: nowrap; }
    .site-header .brand { gap: 8px; min-width: 0; min-height: 44px; font-size: 15px; letter-spacing: .14em; }
    .site-header .brand small { margin-top: 3px; font-size: 9px; letter-spacing: .3em; }
    .site-header .brand-mark { width: 46px; height: 32px; }
    .site-header .nav-links { display: flex !important; position: static !important; flex-direction: row; align-items: center; gap: 14px; flex-shrink: 0; padding: 0; border: 0; background: none; font-size: 13px; letter-spacing: .02em; }
    .site-header .nav-links a { display: inline-flex; align-items: center; min-height: 44px; padding: 0 4px; }
    .site-header .menu-toggle { display: none !important; }
}
@media (max-width: 520px) { .hide-sm { display: none; } }

/* ---------- Phone ---------- */
@media (max-width: 760px) {
    :root { --bv-gutter: 16px; --bv-btn-height: 48px; }

    /* Intro panel: short banner, so the form starts right away */
    .booking-aside { padding: 30px 22px 32px !important; }
    .booking-aside .eyebrow { margin: 0 0 16px; font-size: 11px; line-height: 1.5; letter-spacing: .26em; }
    .booking-aside h1 { margin: 0 0 18px !important; font-size: 30px !important; line-height: 1.2 !important; }
    .booking-aside p:not(.eyebrow) { margin: 0; max-width: 34ch; font-size: 14.5px; line-height: 1.7; }
    .booking-aside .aside-detail { display: none; }

    html { scroll-padding-bottom: 96px; } /* keeps focused / scrolled-to fields above the floating summary bar */
    .booking-form-wrap { padding: 20px var(--bv-gutter) 120px !important; }
    .booking-head { gap: 12px; margin-bottom: 20px; }
    .booking-head h2 { font-size: 26px; }
    #stepper { scroll-margin-top: calc(var(--hdr-h) + 8px); }

    /* Stepper: current step shows its name, the other steps collapse to dots */
    .stepper { flex-wrap: nowrap; justify-content: space-between; gap: 0; padding: 4px 10px; overflow-x: auto; scrollbar-width: none; }
    .stepper::-webkit-scrollbar { display: none; }
    .stepper li { flex: 0 0 auto; min-height: 40px; padding: 0 8px; }
    .stepper li:not(:last-child)::after { display: none !important; }
    .stepper li:not(.active) { gap: 0; font-size: 0; }
    .stepper li:not(.active)::before { width: 10px; height: 10px; }

    .step-head { align-items: flex-start; margin-bottom: 14px; }
    .step-head h3 { font-size: 24px; }
    .step-head.is-second { margin-top: 36px; }

    /* Category tabs: swipe sideways, each tab is a proper tap target */
    .choice-tabs { position: relative; flex-wrap: nowrap; gap: 0; margin-inline: calc(var(--bv-gutter) * -1); padding-inline: var(--bv-gutter); overflow-x: auto; overflow-y: hidden; scrollbar-width: none; }
    .choice-tabs::-webkit-scrollbar { display: none; }
    .choice-tab { flex: 0 0 auto; min-height: 44px; margin-bottom: 0; padding: 0 14px; font-size: 14px; white-space: nowrap; }

    /* Card sliders: swipe, with a peek of the next card. Arrow buttons are not needed on touch. */
    .slider-btn { display: none; }
    .choice-list { gap: 12px; margin-inline: calc(var(--bv-gutter) * -1); padding: 8px var(--bv-gutter) 14px; scroll-padding-inline: var(--bv-gutter); }
    .choice-card { flex: 0 0 min(78%, 285px); height: 400px; }
    .choice-card .choice-btn { height: 40px !important; min-height: 40px !important; padding: 0 16px !important; font-size: 11px !important; }
    .guest-dd-trigger { min-height: 40px; font-size: 13px; }
    .guest-dd-menu { max-height: 200px; }
    .guest-dd-item { padding: 10px; font-size: 14px; }
    .guest-dd-item input { width: 20px; height: 20px; flex-shrink: 0; }

    .selected-room-pill { width: 100%; justify-content: space-between; padding: 8px 8px 8px 14px; border-radius: 16px; }
    .selected-room-pill button { min-height: 36px; padding: 0 14px; }

    .addon-dropdown-wrap { max-width: none; margin-top: 24px; }
    .addon-trigger { min-height: 48px; }
    .addon-item { padding: 10px 8px; }
    .addon-qty-btn { width: 36px; height: 36px; font-size: 18px; }
    .addon-qty-val { min-width: 26px; font-size: 15px; }

    /* Date and time */
    .datetime-layout { gap: 14px; }
    .datetime-card { padding: 14px; }
    .calendar-nav { width: 40px; height: 40px; }
    .calendar-select { font-size: 18px; }
    .calendar-weekdays, .calendar-days { gap: 2px; }
    .calendar-days { grid-auto-rows: 42px; }
    .calendar-day { width: 100%; max-width: 42px; justify-self: center; font-size: 15px; }
    .time-grid { gap: 8px; }
    .time-slot > span { min-height: 48px; }
    .time-legend { flex-wrap: wrap; gap: 6px 14px; }

    /* Payment */
    .pay-trigger { min-height: 48px; }
    .pay-options { position: static; margin-top: 6px; } /* opens in the page flow, so the floating summary bar can never cover an option */
    .pay-option { padding: 12px 10px; }
    .pay-box { padding: 14px; }
    .pay-mode-group { grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); gap: 8px; }
    .pay-mode-pill { min-height: 56px; padding: 12px; }
    .pay-amounts:not(.is-single) { grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); gap: 8px; }
    .pay-amounts div { padding: 12px; }
    .pay-amounts strong { font-size: 18px; }
    .prov-list { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .prov-row { min-height: 52px; }
    .prov-panel { grid-template-columns: minmax(0, 1fr); gap: 14px; padding: 14px; }
    .prov-panel > div:first-child { display: flex; justify-content: center; }
    .pay-qr { width: 180px; height: 180px; max-width: 100%; }
    .prov-info dl > div { flex-wrap: wrap; gap: 4px 12px; }
    .prov-info dd { flex-wrap: wrap; min-width: 0; overflow-wrap: anywhere; }
    .prov-amount, .pay-where div { flex-wrap: wrap; gap: 4px 12px; }
    .copy-btn { height: 36px; padding: 0 14px; font-size: 12px; }
    .file-drop { padding: 20px 14px; }

    /* Review and policies */
    .review-box { padding: 6px 14px; }
    .review-box div { flex-direction: column; gap: 2px; padding: 10px 0; }
    .review-box dd { min-width: 0; overflow-wrap: anywhere; text-align: left; }
    .policy-box { padding: 16px; }
    .terms-check-row { align-items: flex-start; padding: 14px; }
    .terms-check-row input { flex-shrink: 0; width: 22px; height: 22px; margin-top: 1px; }

    /* Back / Next buttons share the row evenly and are easy to hit */
    .step-nav { gap: 10px; margin-top: 20px; }
    .step-nav .bv-btn { flex: 1 1 0; width: auto; min-width: 0; height: 48px; font-size: 13px; }
    .step-nav #backBtn { margin-right: 0; }

    /* Booking summary becomes a bottom bar (and is not draggable on phones) */
    .summary-card { left: 8px !important; right: 8px !important; top: auto !important; bottom: calc(8px + env(safe-area-inset-bottom, 0px)) !important; width: auto !important; max-width: none !important; }
    .summary-head { min-height: 56px; padding: 8px 10px 8px 14px; cursor: pointer; touch-action: auto !important; }
    .summary-head > span:first-child { display: none; }
    .summary-toggle { width: 40px; height: 40px; }
    .summary-body { max-height: 55vh; max-height: 55dvh; }

    /* Room details: bottom sheet instead of a side panel */
    .room-drawer { top: auto; left: 0; right: 0; bottom: 0; width: 100%; max-height: 88vh; max-height: 88dvh; gap: 16px; padding: 20px 18px calc(18px + env(safe-area-inset-bottom, 0px)); border-left: 0; border-top: 1px solid var(--bv-line); border-radius: 22px 22px 0 0; box-shadow: 0 -16px 40px rgba(32, 20, 12, .25); transform: translateY(100%); }
    .room-drawer.is-open { transform: translateY(0); }
    .room-drawer-close { width: 42px; height: 42px; flex-shrink: 0; }
    .guest-family-select { height: 48px; }
}

/* ---------- Small phones (iPhone SE, 320-380px) ---------- */
@media (max-width: 380px) {
    :root { --bv-gutter: 12px; }
    .site-header .brand { font-size: 14px; letter-spacing: .1em; }
    .site-header .nav-links { gap: 8px; }
    .stepper { padding: 4px 4px; }
    .stepper li { padding: 0 7px; }
    .stepper li.active { gap: 5px; font-size: 11.5px; letter-spacing: -.01em; }
    .pay-amounts:not(.is-single) { grid-template-columns: minmax(0, 1fr); }
    .choice-card { flex-basis: 82%; }
}
/* Room and service cards: text at the same height on every card */
body.booking-page .booking-form-wrap .choice-card .choice-body { padding-bottom: 48px; }
body.booking-page .booking-form-wrap .choice-card .choice-body .choice-name { min-height: 2.3em; align-self: start; margin: 0; }
body.booking-page .choice-card .choice-body .guest-assign-wrap { position: absolute; left: 16px; right: 16px; bottom: 10px; margin: 0; }
@media (max-width: 760px) { body.booking-page .booking-form-wrap .choice-card .choice-body { padding-bottom: 58px; } }
/* Steps: grouped on the right, divided by lines, no circles; the current step has its own color */
body.booking-page .stepper { align-self: flex-end; justify-content: flex-end; width: fit-content; max-width: 100%; gap: 6px 0; }
body.booking-page .stepper li { padding: 0 14px; border-left: 1px solid #b8aa9a; }
body.booking-page .stepper li:first-child { border-left: 0; }
body.booking-page .stepper li::before, body.booking-page .stepper li::after { content: none !important; }
body.booking-page .stepper li.active { color: #b4632a; font-weight: 700; }
@media (max-width: 760px) {
    body.booking-page .stepper { justify-content: flex-start; }
    body.booking-page .stepper li { padding: 0 10px; font-size: 12px; }
}
</style>
</head>

<body class="booking-page">
<?php if (!$preview): ?>
<header class="site-header">
    <a class="brand" href="index.php"><span class="brand-mark">✦</span><span>BELLA VISTA <small>OASIS SPA</small></span></a>
    <?php if ($walkin): ?>
    <nav class="nav-links"><a href="admin_dashboard.php?tab=appointments" aria-label="Back to dashboard">← Back<span class="hide-sm"> to dashboard</span></a></nav>
    <?php else: ?>
    <nav class="nav-links"><a href="track.php" aria-label="Track my booking">Track<span class="hide-sm"> my booking</span></a><a href="#" id="authLogoutLink" <?= is_customer() ? '' : 'hidden' ?> aria-label="Log out">Log<span class="hide-sm"> </span>out</a><a href="index.php" aria-label="Back to website">← Back<span class="hide-sm"> to website</span></a></nav>
    <?php endif; ?>
</header>
<?php endif; ?>

<main class="booking-layout">
<aside class="booking-aside">
    <div class="aside-intro">
        <p class="eyebrow">Your time, your ritual</p>
        <h1>Make space<br>for <em>yourself.</em></h1>
        <p>Choose your accommodation, select your spa services, and pick your preferred schedule.</p>
    </div>
    <div class="aside-details">
        <div class="aside-detail"><span>◷</span><div><strong>Tailored Care</strong><small>Individual services or curated packages.</small></div></div>
        <div class="aside-detail"><span>✦</span><div><strong>Flexible Spaces</strong><small>Open Treatment Area or Private Suites.</small></div></div>
    </div>
</aside>

<section class="booking-form-wrap">
    <?php if ($error): ?><div class="alert error"><?= e($error) ?></div><?php endif; ?>

    <div class="booking-head">
        <h2>Reserve your visit</h2>
        <ol class="stepper" id="stepper">
            <li data-step="1" class="active">Accommodation &amp; Services</li>
            <li data-step="2">Date &amp; Time</li>
            <li data-step="3"><?= $walkin ? 'Guest Details' : 'Your Details' ?></li>
            <li data-step="4">Payment</li>
            <li data-step="5">Confirmation</li>
        </ol>
    </div>

    <form action="save_booking.php" method="post" id="bookingForm" enctype="multipart/form-data" novalidate>
    <?php if ($walkin): ?><input type="hidden" name="walkin" value="1"><?php endif; ?>
    <div id="hiddenGuestInputs"></div>
    <input type="hidden" name="service_id" id="service_id" value="">
    <input type="hidden" name="guests" id="guests" value="1">
    <input type="hidden" name="accommodation_type" id="accommodation_type" value="">
    <input type="hidden" name="package_id" id="package_id" value="">
    <input type="hidden" name="package_guests" id="package_guests" value="">

    <div class="step-panel active" data-step="1">

        <!-- [1] ACCOMMODATION -->
        <div class="step-head">
            <h3>Choose Accommodation</h3>
            <div class="selected-room-pill" id="selectedRoomPill" hidden>
                <span>✓ <strong id="pillRoomName">Open Treatment Area</strong> · <span id="pillGuestCount">1 guest</span></span>
                <button type="button" id="reopenRoomDrawerBtn">Details &amp; Guests</button>
            </div>
        </div>

        <div class="choice-list" id="roomList">
            <?php foreach ($accommodations as $acc):
                $img = $acc['id'] > 0 ? item_image($acc, 'rooms') : '';
                $priceLabel = $acc['price'] > 0 ? '₱' . number_format($acc['price'], 2) . ' / hour' : 'Free / Included';
                $priceHtml  = $acc['price'] > 0 ? e('₱' . number_format($acc['price'], 2)) . '<small> / hour</small>' : 'Free / Included';
                $valAttr = $acc['cat'] === 'open' ? '' : (string)$acc['id'];
            ?>
            <label class="choice-card room-card"
                   data-min="<?= (int)$acc['min_guests'] ?>"
                   data-max="<?= (int)$acc['max_guests'] ?>"
                   data-category="<?= e($acc['cat']) ?>"
                   data-name="<?= e($acc['name']) ?>"
                   data-desc="<?= e($acc['description']) ?>"
                   data-price="<?= e((string)$acc['price']) ?>"
                   data-price-label="<?= e($priceLabel) ?>"
                   data-amenities="<?= e(json_encode($acc['amenities'], JSON_UNESCAPED_UNICODE)) ?>">
                <input type="radio" name="room_id" value="<?= e($valAttr) ?>" data-cat="<?= e($acc['cat']) ?>">
                <span class="choice-thumb">
                    <?php if ($img): ?><img src="<?= e($img) ?>" alt="<?= e($acc['name']) ?>" loading="lazy"><?php else: ?><span class="thumb-ph"><?= $acc['cat'] === 'open' ? '✦' : '⌂' ?></span><?php endif; ?>
                </span>
                <span class="choice-body">
                    <strong class="choice-name"><?= e($acc['name']) ?></strong>
                    <span class="choice-desc"><?= e($acc['description']) ?></span>
                    <span class="choice-facts">
                        <span class="fact"><?= e($acc['badge']) ?></span>
                        <span class="fact price"><?= $priceHtml ?></span>
                    </span>
                    <span class="choice-btn"><span class="off">Select</span><span class="on">✓ Selected</span></span>
                </span>
            </label>
            <?php endforeach; ?>
        </div>
        <small class="field-error" id="roomError"></small>
        <small class="field-notice" id="pkgNotice"></small>

        <!-- [2] SPA SERVICES -->
        <div class="step-head is-second"><h3>Choose Spa Services</h3></div>

        <div class="choice-tabs" role="tablist">
            <?php $first = true; foreach ($serviceCategories as $catKey => $catLabel): ?>
            <button type="button" class="choice-tab <?= $first ? 'active' : '' ?>" data-panel="panel_<?= e($catKey) ?>">
                <?= e($catLabel) ?> <span class="count" data-count-cat="<?= e($catKey) ?>"></span>
            </button>
            <?php $first = false; endforeach; ?>
            <button type="button" class="choice-tab" id="tabPackages" data-panel="panel_packages">
                Spa Packages <span class="count" data-count-cat="package"></span>
            </button>
        </div>

        <?php $first = true; foreach ($serviceCategories as $catKey => $catLabel): ?>
        <div class="choice-panel <?= $first ? 'active' : '' ?>" id="panel_<?= e($catKey) ?>">
            <div class="choice-list">
                <?php foreach ($servicesByCategory[$catKey] as $s):
                    $img = item_image($s, 'services');
                    $key = 'service:' . (int)$s['id'];
                ?>
                <div class="choice-card treatment-card"
                     data-key="<?= $key ?>" data-type="service" data-category="<?= e($catKey) ?>"
                     data-id="<?= (int)$s['id'] ?>" data-name="<?= e($s['name']) ?>" data-cat-label="<?= e($catLabel) ?>"
                     data-price="<?= e((string)$s['price']) ?>" data-duration="<?= (int)$s['duration_minutes'] ?>"
                     data-preselect="<?= $selectedService === (int)$s['id'] ? '1' : '0' ?>">
                    <span class="choice-thumb">
                        <?php if ($img): ?><img src="<?= e($img) ?>" alt="<?= e($s['name']) ?>" loading="lazy"><?php else: ?><span class="thumb-ph">✦</span><?php endif; ?>
                    </span>
                    <span class="choice-body">
                        <strong class="choice-name"><?= e($s['name']) ?></strong>
                        <span class="choice-desc"><?= e($s['description'] ?? '') ?></span>
                        <span class="choice-facts">
                            <span class="fact">◷ <?= (int)$s['duration_minutes'] ?> mins</span>
                            <span class="fact price">₱<?= number_format((float)$s['price'], 2) ?></span>
                        </span>
                        <button type="button" class="choice-btn js-toggle-item"><span class="off">+ Add</span><span class="on">✓ Added</span></button>
                        <div class="guest-assign-wrap js-guest-bar" hidden>
                            <button type="button" class="guest-dd-trigger js-guest-dd-trigger" aria-expanded="false">
                                <span>For guest: <strong class="js-guest-dd-label is-empty">Select guests</strong></span><span>▾</span>
                            </button>
                            <div class="guest-dd-menu js-guest-dd-menu" hidden></div>
                        </div>
                    </span>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php $first = false; endforeach; ?>

        <div class="choice-panel" id="panel_packages">
            <div class="choice-list">
                <?php foreach ($packages as $p):
                    $img = item_image($p, 'packages');
                    $key = 'package:' . (int)$p['id'];
                    $pkgType = strtolower(trim((string)($p['room_type'] ?? 'all')));
                    if ($pkgType === 'couple') $pkgType = 'couples';
                    $pkgBadge = $pkgType === 'single' ? 'Single Room' : ($pkgType === 'couples' ? 'Couple Room' : 'Family Lounge');
                    $vars = $packageVariants[(int)$p['id']];
                    $firstVar = $vars[count($vars) - 1]; // default = largest party size (e.g. 6 guests)
                    $guestNote = count($vars) === 1 ? ($firstVar['guests'] === 1 ? '1 guest' : 'For ' . $firstVar['guests'] . ' guests') : '';
                ?>
                <div class="choice-card treatment-card package-card"
                     data-key="<?= $key ?>" data-type="package" data-category="package"
                     data-id="<?= (int)$p['id'] ?>" data-room-type="<?= e($pkgType) ?>"
                     data-name="<?= e($p['name']) ?>" data-duration="<?= (int)$p['duration_minutes'] ?>" data-cat-label="Spa Package" data-room-label="<?= e($pkgBadge) ?>"
                     data-variants="<?= e(json_encode($vars, JSON_UNESCAPED_UNICODE)) ?>" data-variant="<?= (int)$firstVar['guests'] ?>">
                    <span class="choice-thumb">
                        <?php if ($img): ?><img src="<?= e($img) ?>" alt="<?= e($p['name']) ?>" loading="lazy"><?php else: ?><span class="thumb-ph">❀</span><?php endif; ?>
                    </span>
                    <span class="choice-body">
                        <strong class="choice-name"><?= e($p['name']) ?></strong>
                        <span class="choice-desc"><?= e($p['description'] ?? '') ?></span>
                        <?php if (count($vars) > 1): ?>
                        <span class="variant-wrap guest-assign-wrap" hidden>
                            <button type="button" class="guest-dd-trigger js-variant-trigger" aria-expanded="false">
                                <span>Number of guests: <strong class="js-variant-label"><?= (int)$firstVar['guests'] ?> guests</strong></span><span>▾</span>
                            </button>
                            <div class="guest-dd-menu js-variant-menu" hidden>
                                <?php foreach ($vars as $v): ?>
                                <div class="guest-dd-item js-variant-opt" data-guests="<?= (int)$v['guests'] ?>"><span><?= (int)$v['guests'] ?> guests</span></div>
                                <?php endforeach; ?>
                            </div>
                        </span>
                        <?php endif; ?>
                        <span class="choice-facts">
                            <span class="fact"><?= e($pkgBadge) ?> · ◷ <?= (int)$p['duration_minutes'] ?> mins</span>
                            <span class="fact price js-pkg-price">₱<?= number_format((float)$firstVar['price'], 2) ?></span>
                        </span>
                        <button type="button" class="choice-btn js-toggle-item"><span class="off">+ Add</span><span class="on">✓ Added</span></button>
                    </span>
                </div>
                <?php endforeach; ?>
            </div>
        </div>

        <small class="field-error" id="serviceError"></small>

        <!-- [3] ADD-ONS -->
        <?php if ($addons): ?>
        <div class="addon-dropdown-wrap" id="addonWrap">
            <label class="pay-label">Optional Add-ons</label>
            <button type="button" class="addon-trigger" id="addonTrigger" aria-expanded="false">
                <span id="addonTriggerText">Select add-ons (0 selected)</span><span>▾</span>
            </button>
            <div class="addon-menu" id="addonMenu" hidden>
                <?php foreach ($addons as $ad): $adId = (int)$ad['id']; ?>
                <div class="addon-item" data-id="<?= $adId ?>" data-name="<?= e($ad['name']) ?>" data-price="<?= e((string)$ad['price']) ?>">
                    <input type="hidden" name="addon_qty[<?= $adId ?>]" value="0" class="js-addon-qty-input">
                    <div class="addon-info">
                        <strong><?= e($ad['name']) ?></strong>
                        <small>+₱<?= number_format((float)$ad['price'], 2) ?> each</small>
                    </div>
                    <div class="addon-stepper">
                        <button type="button" class="addon-qty-btn js-addon-minus" aria-label="Decrease quantity" disabled>−</button>
                        <span class="addon-qty-val js-addon-qty-display">0</span>
                        <button type="button" class="addon-qty-btn js-addon-plus" aria-label="Increase quantity">+</button>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>
    </div>

    <div class="step-panel" data-step="2">
        <div class="step-head"><h3>Choose a date &amp; time</h3></div>
        <input type="hidden" name="appointment_date" id="appointment_date">
        <div class="datetime-layout">
            <section class="datetime-card">
                <header class="datetime-card-head">
                    <button type="button" class="calendar-nav" id="calendarPrev">‹</button>
                    <div><select class="calendar-select" id="calendarMonth"></select><select class="calendar-select" id="calendarYear"></select></div>
                    <button type="button" class="calendar-nav" id="calendarNext">›</button>
                </header>
                <div class="calendar-weekdays"><span>Su</span><span>Mo</span><span>Tu</span><span>We</span><span>Th</span><span>Fr</span><span>Sa</span></div>
                <div class="calendar-days" id="calendarDays"></div>
                <p class="calendar-note">Closed on Mondays</p>
            </section>
            <section class="datetime-card">
                <header class="datetime-card-head"><h4 id="selectedDateLabel">Select a date</h4></header>
                <div class="time-grid" id="timeGrid"></div>
                <p class="time-hint" id="timeHint">Pick a date first.</p>
                <ul class="time-legend">
                    <li><i class="legend-swatch"></i>Available</li>
                    <li><i class="legend-swatch is-selected"></i>Selected</li>
                    <li><i class="legend-swatch is-booked"></i>Booked</li>
                </ul>
            </section>
        </div>
        <small class="field-error" id="dateError"></small>
        <small class="field-error" id="timeError"></small>
    </div>

    <div class="step-panel" data-step="3">
        <div class="compact-step-wrap">
            <div class="step-head"><h3><?= $walkin ? 'Guest Details' : 'Your details' ?></h3></div>
            <div class="form-grid" id="detailsGrid">
                <label class="full">Full name<input type="text" name="customer_name" id="customer_name" required maxlength="120" placeholder="First and last name"><small class="field-error" id="nameError"></small></label>
                <label>Email address<input type="email" name="email" id="email" required maxlength="150" placeholder="name@email.com"><small class="field-error" id="emailError"></small></label>
                <label>Phone number<input type="tel" name="phone" id="phone" required maxlength="12" inputmode="numeric" placeholder="09XXXXXXXXX"><small class="field-error" id="phoneError"></small></label>
                <label class="full">Notes (optional)<textarea name="notes" id="notes" rows="3" maxlength="1000" placeholder="Allergies, injuries, or special requests"></textarea></label>
            </div>
        </div>
    </div>

    <div class="step-panel" data-step="4">
        <div class="compact-step-wrap">
            <div class="step-head"><h3>Payment</h3></div>
            <div class="pay-select" id="paySelect">
                <span class="pay-label">Payment method</span>
                <input type="hidden" name="payment_method" id="payment_method" value="">
                <input type="hidden" name="payment_provider" id="payment_provider" value="">
                <input type="hidden" name="payment_plan" id="payment_plan" value="downpayment">
                <button type="button" class="pay-trigger" id="payTrigger"><span id="payTriggerText">Select payment method</span><span>▾</span></button>
                <ul class="pay-options" id="payOptions" hidden>
                    <?php foreach ($paymentMethods as $key => $m): ?>
                        <li class="pay-option" data-value="<?= e($key) ?>" data-label="<?= e($m['label']) ?>">
                            <span class="pay-icon"><?= e($m['icon']) ?></span>
                            <span><strong><?= e($m['label']) ?></strong><br><small><?= e($m['hint']) ?></small></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <small class="field-error" id="methodError"></small>
            </div>

            <div class="pay-box" id="payBox" hidden>
                <div class="pay-mode-group" id="payModeGroup" hidden>
                    <label class="pay-mode-pill selected" id="modeDownpaymentPill">
                        <input type="radio" name="pay_plan_radio" value="downpayment" checked>
                        <strong>Downpayment</strong>
                        <small>30% reservation fee</small>
                    </label>
                    <label class="pay-mode-pill" id="modeFullPill">
                        <input type="radio" name="pay_plan_radio" value="full">
                        <strong>Full Payment</strong>
                        <small>Pay 100% online now</small>
                    </label>
                </div>

                <div class="pay-amounts" id="payAmountsGrid">
                    <div id="payNowBox"><span>30% Reservation Fee</span><strong class="js-due">₱0.00</strong></div>
                    <div id="payStoreBox"><span id="payStoreLabel">Total amount</span><strong class="js-balance">₱0.00</strong></div>
                </div>
                <p class="pay-note" id="payNote"></p>
                <input type="hidden" name="amount_due" id="amount_due" value="0">

                <div class="pay-detail" data-method="cash" hidden>
                    <div class="pay-where">
                        <div><strong style="text-align:left;">Check your email for your booking confirmation.</strong></div>
                    </div>
                </div>

                <?php foreach (['ewallet', 'bank'] as $mk): $mm = $paymentMethods[$mk]; ?>
                <div class="pay-detail" data-method="<?= $mk ?>" hidden>
                    <div class="pay-label"><?= $mk === 'ewallet' ? 'Choose e-wallet' : 'Choose bank' ?></div>
                    <div class="prov-list">
                        <?php foreach ($mm['providers'] as $pk => $pv): ?>
                            <label class="prov-row">
                                <input type="radio" name="prov_<?= $mk ?>" value="<?= e($pk) ?>" data-method="<?= $mk ?>" data-name="<?= e($pv['name']) ?>">
                                <span class="prov-logo"><?= e($pv['initial']) ?></span>
                                <span><?= e($pv['name']) ?></span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                    <small class="field-error" id="provError_<?= $mk ?>"></small>

                    <?php foreach ($mm['providers'] as $pk => $pv): $qr = payment_qr_image($pv, $pk); ?>
                    <div class="prov-panel" data-method="<?= $mk ?>" data-provider="<?= e($pk) ?>" hidden>
                        <div><?= $qr ? '<img class="pay-qr" src="' . e($qr) . '" alt="' . e($pv['name']) . ' QR">' : '<div class="pay-qr placeholder">QR code</div>' ?></div>
                        <div class="prov-info">
                            <dl>
                                <?php foreach ($pv['details'] as $d): ?>
                                <div><dt><?= e($d[0]) ?></dt><dd><span><?= e($d[1]) ?></span><?php if ($d[2]): ?><button type="button" class="copy-btn" data-copy="<?= e($d[1]) ?>">Copy</button><?php endif; ?></dd></div>
                                <?php endforeach; ?>
                            </dl>
                            <div class="prov-amount"><span>Amount to send</span><strong class="js-due">₱0.00</strong></div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php endforeach; ?>

                <div class="pay-fields-wrap" id="payFields" hidden>
                    <div class="form-grid">
                        <div class="full">
                            <label class="file-drop" id="fileDrop" for="proof_image">
                                <svg class="file-illus" viewBox="0 0 160 108" aria-hidden="true" focusable="false">
                                    <rect class="fi-blob" x="8" y="50" width="64" height="38" rx="19"/>
                                    <rect class="fi-blob" x="90" y="24" width="62" height="34" rx="17"/>
                                    <rect class="fi-blob" x="88" y="56" width="66" height="34" rx="17"/>
                                    <rect class="fi-card" x="48" y="12" width="60" height="82" rx="7" transform="rotate(-7 78 53)"/>
                                    <rect class="fi-card" x="52" y="12" width="60" height="82" rx="7" transform="rotate(7 82 53)"/>
                                    <rect class="fi-card fi-front" x="50" y="8" width="60" height="88" rx="8"/>
                                    <circle class="fi-disc" cx="80" cy="52" r="18"/>
                                    <g class="fi-plus"><path d="M71 52h18M80 43v18"/></g>
                                    <path class="fi-check" d="M71 53l6.5 6.5L90 45"/>
                                    <circle class="fi-dot" cx="24" cy="38" r="2"/>
                                    <circle class="fi-ring" cx="28" cy="70" r="3"/>
                                    <path class="fi-spark" d="M136 74h8M140 70v8"/>
                                    <circle class="fi-dot" cx="128" cy="96" r="2.2"/>
                                </svg>
                                <strong id="fileTitle">Upload proof of payment</strong><br>
                                <small>JPG, PNG, WEBP or PDF · max 5 MB</small>
                                <input type="file" name="proof_image" id="proof_image" accept="image/jpeg,image/png,image/webp,application/pdf">
                            </label>
                            <small class="field-error" id="proofError"></small>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="step-panel" data-step="5">
        <div class="compact-step-wrap">
            <div class="step-head"><h3>Confirm your request</h3></div>
            <dl class="review-box" id="reviewBox"></dl>
            <div class="policy-box">
                <h4>Booking policies</h4>
                <ul><?php foreach ($policies as $pol): ?><li><span class="pol-text"><strong><?= e($pol[0]) ?>:</strong> <?= e($pol[1]) ?></span></li><?php endforeach; ?></ul>
            </div>
            <label class="terms-check-row"><input type="checkbox" id="terms" name="agree_terms" value="1"> I agree to the booking policies above.</label>
            <small class="field-error" id="termsError" hidden></small>
        </div>
    </div>

    <div class="step-nav" id="stepNav">
        <button type="button" class="bv-btn bv-btn--outline" id="backBtn" style="display:none;">← Back</button>
        <button type="button" class="bv-btn bv-btn--primary" id="nextBtn">Next →</button>
        <button type="submit" class="bv-btn bv-btn--primary" id="submitBtn" style="display:none;">Submit →</button>
    </div>

    <aside class="summary-card" id="summaryCard">
        <div class="summary-head" id="summaryHandle">
            <span style="color:#8a7a6b;">⋮⋮</span>
            <div class="summary-title"><strong>Booking Summary</strong><small id="summaryCount">No service yet</small></div>
            <strong class="summary-head-total" id="summaryHeadTotal">₱0.00</strong>
            <button type="button" class="summary-toggle" id="summaryToggle">▾</button>
        </div>
        <div class="summary-body" id="summaryBody" hidden>
            <div class="apply-all-bar" id="applyAllBar" hidden>
                <span>Same services for all guests?</span>
                <button type="button" class="apply-all-btn" id="applyAllBtn">Apply to all</button>
            </div>
            <div class="summary-box breakdown" id="breakdown">No service selected yet</div>
            <dl class="summary-meta">
                <div><dt>Accommodation</dt><dd id="sumRoom">—</dd></div>
                <div><dt>Guests</dt><dd id="sumGuests">—</dd></div>
                <div><dt>Date</dt><dd id="sumDate">—</dd></div>
                <div><dt>Time</dt><dd id="sumTime">—</dd></div>
                <div><dt>Payment</dt><dd id="sumPayment">—</dd></div>
            </dl>
            <div class="summary-total"><span>Total</span><strong id="totalPrice">₱0.00</strong></div>
            <div class="summary-split" id="summarySplit">
                <div><span>Pay now</span><strong id="sumDue">₱0.00</strong></div>
                <div id="sumBalanceBox"><span id="sumBalanceLabel">Pay at the store</span><strong id="sumBalance">₱0.00</strong></div>
            </div>
        </div>
    </aside>
    </form>
</section>
</main>

<div class="room-drawer-backdrop" id="roomDrawerBackdrop"></div>
<aside class="room-drawer" id="roomDrawer">
    <div>
        <div class="room-drawer-top">
            <div>
                <span class="room-drawer-eyebrow">✦ Selected Accommodation</span>
                <h4 class="room-drawer-title" id="drawerRoomName">Open Treatment Area</h4>
                <p class="room-drawer-meta" id="drawerRoomMeta">Free / Included</p>
                <p class="room-drawer-note" id="drawerRoomNote" hidden>The room is charged per hour of your visit. The exact amount is shown in your booking summary.</p>
            </div>
            <button type="button" class="room-drawer-close" id="closeRoomDrawerBtn">×</button>
        </div>
        <div class="svc-drawer-photo" id="drawerRoomPhoto"></div>
        <p class="room-drawer-desc" id="drawerRoomDesc"></p>

        <div class="room-drawer-section">
            <span class="room-drawer-label">Number of Guests</span>
            <div id="guestFixedDisplay" class="guest-fixed-pill"><span id="guestFixedText">1 guest</span><small>Fixed</small></div>
            <select id="familyGuestsSelect" class="guest-family-select" hidden></select>
        </div>

        <div class="room-drawer-section">
            <span class="room-drawer-label">Included Features</span>
            <ul class="amenities-clean-list" id="roomAmenitiesList"></ul>
        </div>
    </div>
    <div style="margin-top:20px;"><button type="button" class="bv-btn bv-btn--primary" style="width:100%;" id="confirmRoomDrawerBtn">Confirm →</button></div>
</aside>

<div class="room-drawer-backdrop" id="svcDrawerBackdrop"></div>
<aside class="room-drawer" id="svcDrawer" aria-label="Treatment details">
    <div>
        <div class="room-drawer-top">
            <div>
                <span class="room-drawer-eyebrow" id="svcDrawerEyebrow">✦ Treatment</span>
                <h4 class="room-drawer-title" id="svcDrawerName"></h4>
                <p class="room-drawer-meta" id="svcDrawerMeta"></p>
            </div>
            <button type="button" class="room-drawer-close" id="svcDrawerClose" aria-label="Close">×</button>
        </div>
        <div class="svc-drawer-photo" id="svcDrawerPhoto"></div>
        <p class="room-drawer-desc" id="svcDrawerDesc"></p>

        <div class="room-drawer-section">
            <span class="room-drawer-label">Details</span>
            <div class="svc-drawer-facts">
                <div class="svc-drawer-fact"><small>Duration</small><strong id="svcDrawerDuration"></strong></div>
                <div class="svc-drawer-fact"><small id="svcDrawerPriceLabel">Price</small><strong id="svcDrawerPrice"></strong></div>
            </div>
        </div>

        <div class="room-drawer-section" id="svcDrawerExtra" hidden>
            <span class="room-drawer-label" id="svcDrawerExtraLabel"></span>
            <ul class="svc-drawer-list" id="svcDrawerExtraList"></ul>
        </div>
    </div>
    <div style="margin-top:20px;"><button type="button" class="bv-btn bv-btn--primary" style="width:100%;" id="svcDrawerBtn">+ Add to booking</button></div>
</aside>

<div class="auth-backdrop" id="authBackdrop" hidden></div>
<div class="auth-modal" id="authModal" role="dialog" aria-modal="true" aria-labelledby="authTitle" hidden>
    <button type="button" class="auth-close" id="authClose" aria-label="Close">×</button>
    <h3 id="authTitle">Create your account</h3>
    <p class="auth-sub" id="authSub" hidden></p>

    <div class="auth-tabs" id="authTabs">
        <button type="button" data-mode="signup" class="active">Sign up</button>
        <button type="button" data-mode="login">Log in</button>
    </div>
    <div class="auth-alert" id="authAlert" role="alert" hidden></div>

    <form class="auth-form" id="authSignupForm" novalidate autocomplete="on">
        <label>Full name<input type="text" name="name" id="suName" maxlength="120" placeholder="First and last name" autocomplete="name" required></label>
        <label>Email address<input type="email" name="email" id="suEmail" maxlength="150" placeholder="name@email.com" autocomplete="email" required></label>
        <label>Password
            <span class="auth-pw"><input type="password" name="password" id="suPass" maxlength="72" placeholder="At least 8 characters" autocomplete="new-password" required><button type="button" class="js-auth-show">Show</button></span>
        </label>
        <button type="submit" class="bv-btn bv-btn--primary">Create account</button>
    </form>

    <form class="auth-form" id="authLoginForm" novalidate hidden>
        <label>Email address<input type="email" name="email" id="liEmail" maxlength="150" placeholder="name@email.com" autocomplete="email" required></label>
        <label>Password
            <span class="auth-pw"><input type="password" name="password" id="liPass" maxlength="72" autocomplete="current-password" required><button type="button" class="js-auth-show">Show</button></span>
        </label>
        <button type="submit" class="bv-btn bv-btn--primary">Log in</button>
    </form>

    <form class="auth-form" id="authVerifyForm" novalidate hidden>
        <label>Verification code<input type="text" id="vCode" class="auth-code" inputmode="numeric" pattern="[0-9]*" maxlength="6" autocomplete="one-time-code" placeholder="••••••" required></label>
        <button type="submit" class="bv-btn bv-btn--primary">Verify &amp; continue</button>
        <div class="auth-links">
            <button type="button" id="authResend" disabled>Resend code</button>
            <button type="button" id="authChangeEmail">Use a different email</button>
        </div>
    </form>
</div>
<div class="auth-toast" id="authToast" role="status" hidden></div>

<script>

(function () {
    const header = document.querySelector('.site-header');
    const setH = () => document.documentElement.style.setProperty('--hdr-h', (header ? header.offsetHeight : 0) + 'px');
    setH();
    window.addEventListener('resize', setH);
    window.addEventListener('load', setH);
    if (window.ResizeObserver && header) new ResizeObserver(setH).observe(header);
})();
</script>

<script>
window.BOOKING_CONFIG = <?= json_encode($bookingConfig, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

(function () {
    'use strict';
    const config = window.BOOKING_CONFIG;
    const byId = id => document.getElementById(id);
    const formatPeso = n => '₱' + n.toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const escapeHtml = s => String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const normTime = t => { const m = String(t || '').trim().match(/^(\d{1,2}):(\d{2})/); return m ? m[1].padStart(2, '0') + ':' + m[2] : ''; };
    const fmtMins = m => {
        const h = Math.floor(m / 60), r = m % 60;
        if (h === 0) return `${r} mins`;
        if (r === 0) return `${h} ${h > 1 ? 'hours' : 'hour'}`;
        return `${h} hr ${r} mins`;
    };

    const guestsInput = byId('guests'), familySelect = byId('familyGuestsSelect'), dateInput = byId('appointment_date');
    const nameInput = byId('customer_name'), emailInput = byId('email'), phoneInput = byId('phone');
    const paymentMethodInput = byId('payment_method'), paymentProviderInput = byId('payment_provider'), paymentPlanInput = byId('payment_plan'), proofInput = byId('proof_image');

    let currentStep = 1, currentTotal = 0, currentRoomFee = 0, currentStayMins = 0, currentRoomRate = 0;
    const guestPicks = { 1: new Set() }, activeCards = new Set();
    let pkgState = { key: '', guests: 0 }, currentPkg = null;

    document.querySelectorAll('.treatment-card[data-preselect="1"]').forEach(c => { activeCards.add(c.dataset.key); guestPicks[1].add(c.dataset.key); });

    const ensureGuestSets = n => {
        for (let g = 1; g <= n; g++) if (!guestPicks[g]) guestPicks[g] = new Set();
        Object.keys(guestPicks).forEach(k => { if (+k > n) delete guestPicks[k]; });
    };

    const getSelectedRoomCard = () => document.querySelector('.room-card input[type="radio"]:checked')?.closest('.room-card') || null;
    const openDrawer = () => { byId('roomDrawer').classList.add('is-open'); byId('roomDrawerBackdrop').classList.add('is-open'); };
    const closeDrawer = () => { byId('roomDrawer').classList.remove('is-open'); byId('roomDrawerBackdrop').classList.remove('is-open'); };

    ['closeRoomDrawerBtn', 'confirmRoomDrawerBtn', 'roomDrawerBackdrop'].forEach(id => byId(id).addEventListener('click', closeDrawer));
    byId('reopenRoomDrawerBtn').addEventListener('click', openDrawer);

    /* ---- Treatment info drawer: click a service / package card to see its picture, description, time and price ---- */
    (function initTreatmentDrawer() {
        const drawer = byId('svcDrawer'), backdrop = byId('svcDrawerBackdrop'), addBtn = byId('svcDrawerBtn');
        let activeCard = null;
        const isOn = card => card.classList.contains('selected');
        const refreshBtn = () => {
            if (!activeCard) return;
            const on = isOn(activeCard);
            addBtn.textContent = on ? '✓ Added · Remove' : '+ Add to booking';
            addBtn.classList.toggle('is-added', on);
        };
        const close = () => { drawer.classList.remove('is-open'); backdrop.classList.remove('is-open'); };
        const fill = card => {
            const isPkg = card.classList.contains('package-card');
            const name = card.dataset.name || '', mins = +card.dataset.duration || 0;
            const desc = card.querySelector('.choice-desc')?.textContent.trim() || '';
            const imgSrc = card.querySelector('.choice-thumb img')?.getAttribute('src') || '';

            byId('svcDrawerEyebrow').textContent = '✦ ' + (card.dataset.catLabel || (isPkg ? 'Spa Package' : 'Treatment'));
            byId('svcDrawerName').textContent = name;
            byId('svcDrawerDuration').textContent = fmtMins(mins);
            const photo = byId('svcDrawerPhoto');
            photo.innerHTML = imgSrc ? '<img alt="' + escapeHtml(name) + '" src="' + escapeHtml(imgSrc) + '">' : (isPkg ? '❀' : '✦');

            const extra = byId('svcDrawerExtra'), list = byId('svcDrawerExtraList');
            if (isPkg) {
                let vars = []; try { vars = JSON.parse(card.dataset.variants || '[]'); } catch (e) {}
                const prices = vars.map(v => +v.price).filter(n => n > 0);
                byId('svcDrawerMeta').textContent = [card.dataset.roomLabel || '', vars.length === 1 ? (vars[0].guests === 1 ? '1 guest' : 'For ' + vars[0].guests + ' guests') : '', fmtMins(mins)].filter(Boolean).join(' · ');
                byId('svcDrawerPriceLabel').textContent = vars.length > 1 ? 'Price from' : 'Package price';
                byId('svcDrawerPrice').textContent = prices.length ? formatPeso(Math.min(...prices)) : '—';
                byId('svcDrawerDesc').textContent = 'A curated bundle for your whole party, charged once.';
                // What is included: the package description is a comma-separated list
                const inc = desc.split(',').map(t => t.trim()).filter(Boolean);
                let html = inc.map(t => '<li>' + escapeHtml(t) + '</li>').join('');
                extra.hidden = !html;
                byId('svcDrawerExtraLabel').textContent = 'What is included';
                list.className = 'svc-drawer-list is-includes';
                list.innerHTML = html;
                if (vars.length > 1) {
                    byId('svcDrawerExtra').hidden = false;
                    list.className = 'svc-drawer-list';
                    list.innerHTML = vars.map(v => '<li><span>' + v.guests + ' guests</span><span>' + formatPeso(+v.price) + '</span></li>').join('');
                    byId('svcDrawerExtraLabel').textContent = 'Price by party size';
                    byId('svcDrawerDesc').textContent = desc ? 'Includes ' + desc.replace(/\s*,\s*/g, ', ') + '.' : '';
                }
            } else {
                byId('svcDrawerMeta').textContent = fmtMins(mins) + ' · ' + formatPeso(+card.dataset.price || 0);
                byId('svcDrawerPriceLabel').textContent = 'Price';
                byId('svcDrawerPrice').textContent = formatPeso(+card.dataset.price || 0);
                byId('svcDrawerDesc').textContent = desc || 'A relaxing treatment by our certified therapists.';
                extra.hidden = true;
                list.innerHTML = '';
            }
            refreshBtn();
        };
        const open = card => {
            activeCard = card;
            fill(card);
            drawer.classList.add('is-open'); backdrop.classList.add('is-open');
        };

        document.querySelectorAll('.treatment-card').forEach(card => {
            card.setAttribute('tabindex', '0');
            card.addEventListener('click', e => {
                if (e.target.closest('.choice-btn, .guest-assign-wrap, .guest-dd-menu, .variant-wrap')) return;
                open(card);
            });
            card.addEventListener('keydown', e => {
                if (e.target === card && (e.key === 'Enter' || e.key === ' ')) { e.preventDefault(); open(card); }
            });
        });

        byId('svcDrawerClose').addEventListener('click', close);
        backdrop.addEventListener('click', close);
        document.addEventListener('keydown', e => { if (e.key === 'Escape') close(); });
        addBtn.addEventListener('click', () => {
            const card = activeCard; if (!card) return;
            close();
            // Same as pressing "+ Add" on the card, so every rule (guest picker, package size, sign-in) still applies.
            setTimeout(() => card.querySelector('.js-toggle-item')?.click(), 120);
        });
    })();

    function handleAccommodationChange(preferredGuests = null, showDrawer = false) {
        const selected = getSelectedRoomCard();
        document.querySelectorAll('.room-card').forEach(c => c.classList.toggle('selected', c === selected));

        if (!selected) {
            byId('selectedRoomPill').hidden = true;
            guestsInput.value = '1';
            filterPackagesByAccommodation('all');
            return;
        }

        byId('roomError').textContent = '';
        const min = +selected.dataset.min || 1, max = +selected.dataset.max || 1, cat = selected.dataset.category;
        filterPackagesByAccommodation(cat);
        const pkgLock = pkgState.key ? pkgState.guests : 0;

        byId('accommodation_type').value = cat;
        byId('drawerRoomName').textContent = selected.dataset.name;
        byId('drawerRoomMeta').textContent = selected.dataset.priceLabel;
        byId('drawerRoomNote').hidden = !(+selected.dataset.price > 0);
        byId('drawerRoomDesc').textContent = selected.dataset.desc;
        const roomImg = selected.querySelector('.choice-thumb img');
        byId('drawerRoomPhoto').innerHTML = roomImg ? `<img src="${escapeHtml(roomImg.getAttribute('src'))}" alt="${escapeHtml(selected.dataset.name)}">` : (cat === 'open' ? '✦' : '⌂');

        if (pkgLock) {
            byId('guestFixedDisplay').hidden = false;
            familySelect.hidden = true;
            byId('guestFixedText').textContent = pkgLock === 1 ? '1 guest' : `${pkgLock} guests`;
            guestsInput.value = String(pkgLock);
        } else if (min === max) {
            byId('guestFixedDisplay').hidden = false;
            familySelect.hidden = true;
            byId('guestFixedText').textContent = min === 1 ? '1 guest' : `${min} guests`;
            guestsInput.value = String(min);
        } else {
            byId('guestFixedDisplay').hidden = true;
            familySelect.hidden = false;
            let opts = '';
            for (let i = min; i <= max; i++) opts += `<option value="${i}">${i} guest${i > 1 ? 's' : ''}</option>`;
            familySelect.innerHTML = opts;
            const val = (preferredGuests >= min && preferredGuests <= max) ? preferredGuests : min;
            familySelect.value = String(val);
            guestsInput.value = String(val);
        }

        const gVal = +guestsInput.value || 1;
        byId('selectedRoomPill').hidden = false;
        byId('pillRoomName').textContent = selected.dataset.name;
        byId('pillGuestCount').textContent = gVal === 1 ? '1 guest' : `${gVal} guests`;

        let am = [];
        try { am = JSON.parse(selected.dataset.amenities || '[]'); } catch (e) {}
        byId('roomAmenitiesList').innerHTML = am.map(a => `<li><span>${escapeHtml(a)}</span></li>`).join('');

        if (showDrawer) openDrawer();
    }

    function filterPackagesByAccommodation(cat) {
        const tabPackages = byId('tabPackages'), notice = byId('pkgNotice'), cards = document.querySelectorAll('.package-card');
        let removed = false;
        notice.textContent = '';

        cards.forEach(pkg => {
            const hasRoom = !!document.querySelector(`.room-card[data-category="${pkg.dataset.roomType}"]`);
            const allowed = hasRoom && cat !== 'open' && (cat === 'all' || pkg.dataset.roomType === cat);
            pkg.hidden = !allowed;
            if (!allowed && pkgState.key === pkg.dataset.key) { pkgState = { key: '', guests: 0 }; removed = true; }
        });

        tabPackages.hidden = !Array.from(cards).some(c => !c.hidden);
        if (tabPackages.hidden && tabPackages.classList.contains('active')) {
            document.querySelector('.choice-tab[data-panel="panel_massage"]').click();
        }
        if (removed) notice.textContent = 'Your package was removed because it is not offered for this accommodation.';
        refreshSliders();
    }

    function reloadSlots() {
        if (dateInput.value) loadSlotsForDate(dateInput.value, document.querySelector('input[name="appointment_time"]:checked')?.value || '');
    }

    function choosePackage(card, guests) {
        pkgState = { key: card.dataset.key, guests: guests };
        const rt = card.dataset.roomType, cur = getSelectedRoomCard();
        if (!cur || cur.dataset.category !== rt) {
            const radio = document.querySelector(`.room-card[data-category="${rt}"] input[type="radio"]`);
            if (radio) radio.checked = true;
        }
        handleAccommodationChange(guests, false);
        reloadSlots();
    }

    document.querySelectorAll('.room-card').forEach(card => {
        const radio = card.querySelector('input[type="radio"]');
        radio.addEventListener('change', () => {
            handleAccommodationChange(null, true);
            updateSummary();
            reloadSlots();
        });
        card.addEventListener('click', e => { if (radio.checked && e.target !== radio) openDrawer(); });
    });

    familySelect.addEventListener('change', () => {
        guestsInput.value = familySelect.value;
        byId('pillGuestCount').textContent = `${guestsInput.value} guests`;
        updateSummary();
    });

    function getAssignedGuests(key) {
        const gCount = +guestsInput.value || 1, list = [];
        for (let g = 1; g <= gCount; g++) if (guestPicks[g]?.has(key)) list.push(g);
        return list;
    }

    function closeAllGuestMenus() {
        document.querySelectorAll('.guest-dd-menu').forEach(m => m.hidden = true);
        document.querySelectorAll('.choice-card').forEach(c => c.classList.remove('is-dd-open'));
    }

    function syncPackageCards() {
        const gCount = +guestsInput.value || 1, room = getSelectedRoomCard();
        document.querySelectorAll('.package-card').forEach(card => {
            const variants = JSON.parse(card.dataset.variants || '[]');
            const isSel = pkgState.key === card.dataset.key;
            let g = +card.dataset.variant || (variants[0] ? variants[0].guests : 1);
            if (isSel) g = pkgState.guests;
            else if (room && room.dataset.category === card.dataset.roomType && variants.some(v => v.guests === gCount)) g = gCount;
            if (!variants.some(v => v.guests === g)) g = variants[0] ? variants[0].guests : 1;
            card.dataset.variant = String(g);
            const v = variants.find(v => v.guests === g);
            card.querySelector('.js-pkg-price').textContent = formatPeso(v ? +v.price : 0);
            const vLbl = card.querySelector('.js-variant-label');
            if (vLbl) vLbl.textContent = g + ' guests';
            card.querySelectorAll('.js-variant-opt').forEach(o => o.classList.toggle('active', +o.dataset.guests === g));
            card.classList.toggle('selected', isSel);
            // The "Number of guests" dropdown only shows after the package is added
            const vWrap = card.querySelector('.variant-wrap');
            if (vWrap) {
                vWrap.hidden = !isSel;
                if (!isSel) {
                    const vm = card.querySelector('.js-variant-menu');
                    if (vm) vm.hidden = true;
                    card.classList.remove('is-dd-open');
                }
            }
        });
    }

    function syncTreatmentCardsUI() {
        const gCount = +guestsInput.value || 1;
        ensureGuestSets(gCount);
        byId('applyAllBar').hidden = gCount <= 1;

        document.querySelectorAll('.treatment-card:not(.package-card)').forEach(card => {
            const key = card.dataset.key, assigned = getAssignedGuests(key);
            if (assigned.length > 0) activeCards.add(key);
            if (gCount === 1 && activeCards.has(key)) guestPicks[1].add(key);

            const isSelected = activeCards.has(key);
            card.classList.toggle('selected', isSelected);

            const assignBar = card.querySelector('.js-guest-bar'), ddLabel = card.querySelector('.js-guest-dd-label'), ddMenu = card.querySelector('.js-guest-dd-menu');
            if (gCount > 1 && isSelected) {
                assignBar.hidden = false;
                ddLabel.textContent = assigned.length === 0 ? 'Select guests' : (assigned.length === gCount ? `All guests (${gCount})` : assigned.map(g => 'G' + g).join(', '));
                ddLabel.classList.toggle('is-empty', assigned.length === 0);

                let html = `<label class="guest-dd-item is-all"><input type="checkbox" data-guest="all" ${assigned.length === gCount ? 'checked' : ''}><span>All guests (${gCount})</span></label>`;
                for (let g = 1; g <= gCount; g++) html += `<label class="guest-dd-item"><input type="checkbox" data-guest="${g}" ${assigned.includes(g) ? 'checked' : ''}><span>Guest ${g}</span></label>`;
                ddMenu.innerHTML = html;
            } else {
                assignBar.hidden = true;
                ddMenu.hidden = true;
                card.classList.remove('is-dd-open');
            }
        });

        syncPackageCards();

        const counts = { massage: 0, body: 0, facial: 0, nail: 0, hair: 0, package: pkgState.key ? 1 : 0 };
        Object.values(guestPicks).forEach(set => set.forEach(k => {
            const cat = document.querySelector(`.treatment-card[data-key="${k}"]`)?.dataset.category;
            if (cat && counts[cat] !== undefined) counts[cat]++;
        }));
        Object.entries(counts).forEach(([cat, c]) => {
            const b = document.querySelector(`.choice-tab .count[data-count-cat="${cat}"]`);
            if (b) { b.textContent = c; b.classList.toggle('show', c > 0); }
        });
    }

    document.querySelectorAll('.treatment-card:not(.package-card)').forEach(card => {
        const key = card.dataset.key, ddTrigger = card.querySelector('.js-guest-dd-trigger'), ddMenu = card.querySelector('.js-guest-dd-menu');
        card.querySelector('.js-toggle-item').addEventListener('click', e => {
            e.preventDefault();
            const gCount = +guestsInput.value || 1;
            ensureGuestSets(gCount);
            if (activeCards.has(key)) {
                activeCards.delete(key);
                for (let g = 1; g <= gCount; g++) guestPicks[g].delete(key);
                ddMenu.hidden = true;
                card.classList.remove('is-dd-open');
            } else {
                activeCards.add(key);
                if (gCount === 1) guestPicks[1].add(key);
                else {
                    closeAllGuestMenus();
                    ddMenu.hidden = false;
                    card.classList.add('is-dd-open');
                }
            }
            updateSummary();
        });

        ddTrigger.addEventListener('click', e => {
            e.preventDefault(); e.stopPropagation();
            const open = ddMenu.hidden;
            closeAllGuestMenus();
            if (open) {
                ddMenu.hidden = false;
                card.classList.add('is-dd-open');
            }
        });

        ddMenu.addEventListener('change', e => {
            const cb = e.target; if (!cb || cb.type !== 'checkbox') return;
            const gCount = +guestsInput.value || 1;
            ensureGuestSets(gCount);
            if (cb.dataset.guest === 'all') {
                for (let g = 1; g <= gCount; g++) cb.checked ? guestPicks[g].add(key) : guestPicks[g].delete(key);
            } else {
                const g = +cb.dataset.guest;
                guestPicks[g].has(key) ? guestPicks[g].delete(key) : guestPicks[g].add(key);
            }
            updateSummary();
        });
    });

    document.querySelectorAll('.package-card').forEach(card => {
        card.querySelector('.js-toggle-item').addEventListener('click', e => {
            e.preventDefault();
            if (pkgState.key === card.dataset.key) {
                pkgState = { key: '', guests: 0 };
                handleAccommodationChange(+guestsInput.value || null, false);
            } else {
                choosePackage(card, +card.dataset.variant);
                updateSummary();
                // Open the guest-count dropdown right after "Added" so the customer picks 4 or 6 guests
                const vMenu = card.querySelector('.js-variant-menu');
                if (vMenu) {
                    closeAllGuestMenus();
                    vMenu.hidden = false;
                    card.classList.add('is-dd-open');
                }
                return;
            }
            updateSummary();
        });

        // "Number of guests" dropdown (replaces the old pill buttons)
        const vTrigger = card.querySelector('.js-variant-trigger'), vMenu = card.querySelector('.js-variant-menu');
        if (vTrigger && vMenu) {
            vTrigger.addEventListener('click', e => {
                e.preventDefault(); e.stopPropagation();
                const open = vMenu.hidden;
                closeAllGuestMenus();
                if (open) { vMenu.hidden = false; card.classList.add('is-dd-open'); }
            });
            vMenu.querySelectorAll('.js-variant-opt').forEach(opt => opt.addEventListener('click', e => {
                e.preventDefault(); e.stopPropagation();
                const g = +opt.dataset.guests;
                card.dataset.variant = String(g);
                closeAllGuestMenus();
                if (pkgState.key === card.dataset.key) choosePackage(card, g);
                updateSummary();
            }));
        }
    });

    document.addEventListener('click', e => { if (!e.target.closest('.guest-assign-wrap')) closeAllGuestMenus(); });
    byId('applyAllBtn').addEventListener('click', () => {
        const gCount = +guestsInput.value || 1;
        if (!activeCards.size) return;
        for (let g = 1; g <= gCount; g++) guestPicks[g] = new Set(activeCards);
        updateSummary();
    });

    const addonTrigger = byId('addonTrigger'), addonMenu = byId('addonMenu');
    if (addonTrigger && addonMenu) {
        addonTrigger.addEventListener('click', () => { addonMenu.hidden = !addonMenu.hidden; });
        document.addEventListener('click', e => { if (!byId('addonWrap').contains(e.target)) addonMenu.hidden = true; });

        addonMenu.querySelectorAll('.addon-item').forEach(item => {
            const input   = item.querySelector('.js-addon-qty-input');
            const display = item.querySelector('.js-addon-qty-display');
            const minus   = item.querySelector('.js-addon-minus');
            const plus    = item.querySelector('.js-addon-plus');

            const setQty = next => {
                const qty = Math.max(0, Math.min(20, next));
                input.value = String(qty);
                display.textContent = String(qty);
                minus.disabled = qty === 0;
                item.classList.toggle('is-selected', qty > 0);
                updateSummary();
            };

            minus.addEventListener('click', () => setQty((+input.value || 0) - 1));
            plus.addEventListener('click', () => setQty((+input.value || 0) + 1));
        });
    }

    function getSelectedAddons() {
        return Array.from(document.querySelectorAll('#addonMenu .addon-item'))
            .map(item => ({
                id: +item.dataset.id,
                name: item.dataset.name,
                price: +item.dataset.price,
                qty: +(item.querySelector('.js-addon-qty-input')?.value || 0),
            }))
            .filter(a => a.qty > 0);
    }

    function updateSummary() {
        const gCount = +guestsInput.value || 1;
        syncTreatmentCardsUI();

        const hiddenBox = byId('hiddenGuestInputs');
        hiddenBox.innerHTML = '';
        let firstServiceId = '';
        const addHidden = (g, key) => {
            const inp = document.createElement('input');
            inp.type = 'hidden'; inp.name = `guest_items[${g}][]`; inp.value = key;
            hiddenBox.appendChild(inp);
        };
        for (let g = 1; g <= gCount; g++) {
            (guestPicks[g] || []).forEach(key => {
                addHidden(g, key);
                if (!firstServiceId && key.startsWith('service:')) firstServiceId = key.split(':')[1];
            });
            if (pkgState.key) addHidden(g, pkgState.key);
        }
        byId('service_id').value = firstServiceId;
        byId('package_id').value = pkgState.key ? pkgState.key.split(':')[1] : '';
        byId('package_guests').value = pkgState.key ? String(pkgState.guests) : '';

        const room = getSelectedRoomCard();
        byId('sumRoom').textContent = room ? room.dataset.name : '—';

        currentPkg = null;
        let pkgMins = 0;
        if (pkgState.key) {
            const pc = document.querySelector(`.package-card[data-key="${pkgState.key}"]`);
            const pv = pc ? JSON.parse(pc.dataset.variants || '[]').find(v => v.guests === pkgState.guests) : null;
            if (pc && pv) {
                pkgMins = +pc.dataset.duration || 0;
                currentPkg = { name: pc.dataset.name, guests: pkgState.guests, price: +pv.price };
            }
        }

        let stayMins = 0;
        for (let g = 1; g <= gCount; g++) {
            let mins = pkgMins;
            (guestPicks[g] || []).forEach(k => {
                const c = document.querySelector(`.treatment-card[data-key="${k}"]`);
                if (c) mins += (+c.dataset.duration || 0);
            });
            stayMins = Math.max(stayMins, mins);
        }
        const roomRate = room ? (+room.dataset.price || 0) : 0;
        const roomFee = (roomRate > 0 && stayMins > 0) ? Math.round(roomRate * stayMins / 60 * 100) / 100 : 0;
        currentRoomFee = roomFee; currentStayMins = stayMins; currentRoomRate = roomRate;

        const plural = (n, w) => `${n} ${w}${n > 1 ? 's' : ''}`;
        const head = t => `<div class="row-head">${t}</div>`;
        const line = (name, calc, amt) => `<div class="row item"><div class="row-main"><span class="row-name">${escapeHtml(name)}</span>${calc ? `<small class="row-calc">${escapeHtml(calc)}</small>` : ''}</div><span class="row-amt">${amt}</span></div>`;

        let total = 0, rowsHtml = '', serviceCount = 0, svcRows = '';

        if (currentPkg) {
            total += currentPkg.price;
            rowsHtml += head('Package') + line(currentPkg.name, plural(currentPkg.guests, 'guest'), formatPeso(currentPkg.price));
        }

        document.querySelectorAll('.treatment-card:not(.package-card)').forEach(c => {
            const assigned = getAssignedGuests(c.dataset.key);
            if (!assigned.length) return;
            const price = +c.dataset.price, amt = price * assigned.length;
            total += amt; serviceCount += assigned.length;
            let calc = '';
            if (gCount > 1) {
                calc = `${formatPeso(price)} × ${plural(assigned.length, 'guest')}`;
                if (assigned.length < gCount) calc += ` (${assigned.map(g => 'Guest ' + g).join(', ')})`;
            }
            svcRows += line(c.dataset.name, calc, formatPeso(amt));
        });
        if (svcRows) rowsHtml += head('Spa services') + svcRows;

        if (room && (currentPkg || svcRows) && (roomFee > 0 || roomRate === 0)) {
            total += roomFee;
            rowsHtml += head('Accommodation') + line(room.dataset.name, roomRate > 0 ? `${formatPeso(roomRate)} per hour × ${fmtMins(stayMins)}` : '', roomFee > 0 ? formatPeso(roomFee) : 'Free');
        }

        const addons = getSelectedAddons();
        const totalAddonQty = addons.reduce((sum, a) => sum + a.qty, 0);
        if (addonTrigger) {
            byId('addonTriggerText').textContent = totalAddonQty ? `Select add-ons (${totalAddonQty} selected)` : 'Select add-ons (0 selected)';
            addonTrigger.classList.toggle('has-items', totalAddonQty > 0);
        }
        if (addons.length) {
            rowsHtml += head('Add-ons');
            addons.forEach(a => {
                const lineTotal = a.price * a.qty;
                total += lineTotal;
                rowsHtml += line(a.name, a.qty > 1 ? `${formatPeso(a.price)} × ${a.qty}` : '', formatPeso(lineTotal));
            });
        }

        const totalItems = serviceCount + (currentPkg ? 1 : 0) + totalAddonQty;
        currentTotal = Math.round(total * 100) / 100;
        byId('breakdown').innerHTML = rowsHtml || 'No service selected yet';
        byId('sumGuests').textContent = room ? plural(gCount, 'guest') : '—';
        byId('summaryCount').textContent = totalItems ? `${plural(totalItems, 'item')} · ${plural(gCount, 'guest')}` : 'No service yet';
        byId('totalPrice').textContent = formatPeso(currentTotal);
        byId('summaryHeadTotal').textContent = formatPeso(currentTotal);
        if (serviceCount > 0 || currentPkg) byId('serviceError').textContent = '';

        updatePayment();
    }

    const pad2 = n => String(n).padStart(2, '0');
    const todayISO = () => { const d = new Date(); return `${d.getFullYear()}-${pad2(d.getMonth() + 1)}-${pad2(d.getDate())}`; };
    const formatTime = t => { const [h, m] = normTime(t).split(':').map(Number); return `${(h % 12) || 12}:${pad2(m)} ${h >= 12 ? 'PM' : 'AM'}`; };
    const MONTHS = Array.from({ length: 12 }, (_, m) => new Date(2000, m, 1).toLocaleDateString('en-US', { month: 'long' }));
    const visMonth = new Date(); visMonth.setDate(1);
    const calMonth = byId('calendarMonth'), calYear = byId('calendarYear'), calDays = byId('calendarDays');

    calMonth.innerHTML = MONTHS.map((n, i) => `<option value="${i}">${n}</option>`).join('');
    for (let y = new Date().getFullYear(); y <= new Date().getFullYear() + config.maxYearsAhead; y++) calYear.innerHTML += `<option value="${y}">${y}</option>`;

    function renderCalendar() {
        const y = visMonth.getFullYear(), m = visMonth.getMonth(), first = new Date(y, m, 1).getDay(), days = new Date(y, m + 1, 0).getDate();
        const today = todayISO(), sel = dateInput.value;
        calYear.value = y; calMonth.value = m;
        let html = '<span></span>'.repeat(first);
        for (let d = 1; d <= days; d++) {
            const iso = `${y}-${pad2(m + 1)}-${pad2(d)}`, dis = iso < today || new Date(y, m, d).getDay() === config.closedWeekday;
            html += `<button type="button" class="calendar-day ${iso === sel ? 'is-selected' : ''}" data-date="${iso}" ${dis ? 'disabled' : ''}>${d}</button>`;
        }
        calDays.innerHTML = html;
    }

    let slotRequestId = 0;
    async function loadSlotsForDate(isoDate, preserve = '') {
        const reqId = ++slotRequestId;
        const roomVal = document.querySelector('.room-card input:checked')?.value || '0';
        let booked = [], failed = false;
        try {
            const res = await fetch(`${config.slotsUrl}${encodeURIComponent(isoDate)}&room_id=${encodeURIComponent(roomVal)}&_=${Date.now()}`, { cache: 'no-store' });
            if (!res.ok) throw new Error('HTTP ' + res.status);
            const data = await res.json();
            if (!data || data.ok !== true || !Array.isArray(data.booked)) throw new Error('Unexpected response');
            booked = data.booked.map(normTime);
        } catch (e) {
            failed = true;
        }

        if (reqId !== slotRequestId) return { booked, failed, stale: true };

        const hint = byId('timeHint');
        hint.textContent = '';
        if (failed) {
            hint.innerHTML = 'We could not check availability right now. <button type="button" id="retrySlots" style="background:none;border:0;padding:0;font:inherit;color:inherit;text-decoration:underline;cursor:pointer;">Try again</button>';
            byId('retrySlots').addEventListener('click', () => loadSlotsForDate(isoDate, preserve));
        }

        byId('timeGrid').innerHTML = config.timeSlots.map(raw => {
            const t = normTime(raw);
            let state = failed ? 'unknown' : (booked.includes(t) ? 'booked' : 'available');
            if (state === 'available' && isoDate === todayISO()) {
                const [hh, mm] = t.split(':').map(Number), now = new Date();
                if (hh * 60 + mm <= now.getHours() * 60 + now.getMinutes()) state = 'passed';
            }
            const chk = (state === 'available' && preserve && normTime(preserve) === t) ? 'checked' : '';
            const label = state === 'unknown' ? 'unavailable' : state;
            return `<label class="time-slot is-${state}"><input type="radio" name="appointment_time" value="${t}" ${state !== 'available' ? 'disabled' : ''} ${chk}><span>${formatTime(t)}${state !== 'available' ? `<em>${label}</em>` : ''}</span></label>`;
        }).join('');

        if (!failed && preserve && booked.includes(normTime(preserve))) {
            byId('timeError').textContent = 'That time slot is no longer available. Please select another.';
        }
        const active = document.querySelector('input[name="appointment_time"]:checked');
        byId('sumTime').textContent = active ? formatTime(active.value) : '—';
        return { booked, failed, stale: false };
    }

    calDays.addEventListener('click', async e => {
        const btn = e.target.closest('.calendar-day'); if (!btn || btn.disabled) return;
        dateInput.value = btn.dataset.date; byId('dateError').textContent = ''; byId('timeError').textContent = '';
        renderCalendar();
        const label = new Date(dateInput.value + 'T00:00:00').toLocaleDateString('en-US', { weekday: 'short', month: 'long', day: 'numeric', year: 'numeric' });
        byId('sumDate').textContent = label; byId('selectedDateLabel').textContent = label;
        await loadSlotsForDate(dateInput.value);
    });

    byId('calendarPrev').addEventListener('click', () => { visMonth.setMonth(visMonth.getMonth() - 1); renderCalendar(); });
    byId('calendarNext').addEventListener('click', () => { visMonth.setMonth(visMonth.getMonth() + 1); renderCalendar(); });
    calMonth.addEventListener('change', () => { visMonth.setMonth(+calMonth.value); renderCalendar(); });
    calYear.addEventListener('change', () => { visMonth.setFullYear(+calYear.value); renderCalendar(); });
    byId('timeGrid').addEventListener('change', () => {
        const t = document.querySelector('input[name="appointment_time"]:checked');
        byId('sumTime').textContent = t ? formatTime(t.value) : '—'; byId('timeError').textContent = '';
    });

    const payTrigger = byId('payTrigger'), payOptions = byId('payOptions');
    payTrigger.addEventListener('click', () => { payOptions.hidden = !payOptions.hidden; });
    payOptions.querySelectorAll('.pay-option').forEach(opt => opt.addEventListener('click', () => {
        paymentMethodInput.value = opt.dataset.value;
        byId('payTriggerText').textContent = opt.dataset.label;
        payTrigger.classList.add('has-value'); payOptions.hidden = true; byId('methodError').textContent = '';
        updatePayment();
    }));

    document.querySelectorAll('input[name="pay_plan_radio"]').forEach(r => r.addEventListener('change', () => {
        paymentPlanInput.value = r.value;
        byId('modeDownpaymentPill').classList.toggle('selected', r.value === 'downpayment');
        byId('modeFullPill').classList.toggle('selected', r.value === 'full');
        updatePayment();
    }));

    document.querySelectorAll('.prov-row input').forEach(r => r.addEventListener('change', updatePayment));
    document.querySelectorAll('.copy-btn').forEach(b => b.addEventListener('click', () => {
        navigator.clipboard?.writeText(b.dataset.copy); b.textContent = 'Copied'; setTimeout(() => b.textContent = 'Copy', 1500);
    }));

    function updatePayment() {
        const m = paymentMethodInput.value;
        const plan = paymentPlanInput.value || 'downpayment';
        const online = ['ewallet', 'bank'].includes(m);
        const isFullOnline = online && plan === 'full';
        const rate = !online ? 0 : (plan === 'full' ? 1.0 : (config.downPaymentRates[m] || 0.30));
        const due = Math.round(currentTotal * rate * 100) / 100;
        const bal = Math.max(currentTotal - due, 0);
        const prov = Array.from(document.querySelectorAll('.prov-row input')).find(r => r.checked && r.dataset.method === m);
        const confirmMsg = 'Check your email for your booking confirmation.';

        byId('payModeGroup').hidden = !online;
        byId('payNowBox').hidden = !online;
        byId('payStoreBox').hidden = isFullOnline;
        byId('payAmountsGrid').classList.toggle('is-single', !online || isFullOnline);

        if (online) {
            byId('payNowBox').querySelector('span').textContent = plan === 'full' ? 'Full Payment (100%)' : '30% Reservation Fee';
            byId('payStoreLabel').textContent = 'Remaining balance at store';
        } else {
            byId('payStoreLabel').textContent = 'Total amount';
        }

        document.querySelectorAll('.js-due').forEach(el => el.textContent = formatPeso(due));
        document.querySelectorAll('.js-balance').forEach(el => el.textContent = formatPeso(bal));
        byId('sumDue').textContent = formatPeso(due);
        byId('sumBalance').textContent = formatPeso(bal);
        byId('amount_due').value = due.toFixed(2);
        paymentProviderInput.value = prov ? prov.value : '';

        // Summary card: no "pay at the store" box when the booking is paid in full online
        byId('sumBalanceBox').hidden = isFullOnline;
        byId('summarySplit').classList.toggle('is-single', isFullOnline);

        const methodLabel = m ? payOptions.querySelector(`[data-value="${m}"]`).dataset.label : '';
        const planLabel = online ? (plan === 'full' ? 'Full Payment' : 'Downpayment') : '';
        byId('sumPayment').textContent = m ? [methodLabel, planLabel, prov ? prov.dataset.name : ''].filter(Boolean).join(' · ') : '—';

        byId('payNote').textContent = m === 'cash'
            ? ''
            : (online ? (plan === 'full' ? `Send full amount of ${formatPeso(due)} and upload your receipt. ${confirmMsg}` : `Send ${formatPeso(due)} (30% reservation fee) now; remaining ${formatPeso(bal)} payable at the store.`) : '');

        byId('payBox').hidden = !m;
        document.querySelectorAll('.pay-detail').forEach(d => d.hidden = d.dataset.method !== m);
        document.querySelectorAll('.prov-row').forEach(r => r.classList.toggle('selected', r.querySelector('input').checked));
        document.querySelectorAll('.prov-panel').forEach(p => p.hidden = !(prov && p.dataset.method === m && p.dataset.provider === prov.value));

        byId('payFields').hidden = !online; proofInput.disabled = !online;
    }

    proofInput.addEventListener('change', () => {
        const f = proofInput.files[0];
        byId('fileDrop').classList.toggle('has-file', !!f);
        byId('fileTitle').textContent = f ? f.name : 'Upload proof of payment';
        if (f) byId('proofError').textContent = '';
    });

    document.querySelectorAll('.choice-tab').forEach(tab => tab.addEventListener('click', () => {
        document.querySelectorAll('.choice-tab').forEach(t => t.classList.toggle('active', t === tab));
        document.querySelectorAll('.choice-panel').forEach(p => p.classList.toggle('active', p.id === tab.dataset.panel));
        const bar = tab.parentElement;
        if (bar && bar.scrollWidth > bar.clientWidth) bar.scrollTo({ left: tab.offsetLeft - (bar.clientWidth - tab.offsetWidth) / 2, behavior: 'smooth' });
        refreshSliders();
    }));

    function createSlider(list) {
        const wrap = document.createElement('div'); wrap.className = 'slider';
        list.parentNode.insertBefore(wrap, list); wrap.appendChild(list);
        const prev = document.createElement('button'); prev.type = 'button'; prev.className = 'slider-btn prev'; prev.innerHTML = '&#8249;';
        const next = document.createElement('button'); next.type = 'button'; next.className = 'slider-btn next'; next.innerHTML = '&#8250;';
        wrap.append(prev, next);
        const upd = () => { prev.disabled = list.scrollLeft <= 4; next.disabled = list.scrollLeft + list.clientWidth >= list.scrollWidth - 4; };
        prev.addEventListener('click', () => list.scrollBy({ left: -280, behavior: 'smooth' }));
        next.addEventListener('click', () => list.scrollBy({ left: 280, behavior: 'smooth' }));
        list.addEventListener('scroll', upd, { passive: true });
        list.updateSlider = upd; upd();
    }
    const refreshSliders = () => document.querySelectorAll('.choice-list').forEach(l => l.updateSlider?.());

    byId('summaryToggle').addEventListener('click', () => {
        const body = byId('summaryBody'), open = body.hidden;
        body.hidden = !open; byId('summaryCard').classList.toggle('is-open', open);
    });

    // Booking Summary: drag the header to move the card anywhere on screen
    (function enableSummaryDrag() {
        const card = byId('summaryCard'), handle = byId('summaryHandle');
        if (!card || !handle) return;
        const phoneMq = window.matchMedia('(max-width: 760px)');
        let dragging = false, startX = 0, startY = 0, startLeft = 0, startTop = 0;
        handle.style.touchAction = 'none';

        const clamp = () => {
            if (!card.style.left) return; // never moved: keep default bottom-right position
            const maxLeft = Math.max(0, window.innerWidth - card.offsetWidth);
            const maxTop  = Math.max(0, window.innerHeight - card.offsetHeight);
            card.style.left = Math.min(Math.max(0, parseFloat(card.style.left) || 0), maxLeft) + 'px';
            card.style.top  = Math.min(Math.max(0, parseFloat(card.style.top) || 0), maxTop) + 'px';
        };

        handle.addEventListener('pointerdown', e => {
            if (phoneMq.matches) return; // on phones the summary is a fixed bottom bar, not draggable
            if (e.target.closest('.summary-toggle')) return;
            const r = card.getBoundingClientRect();
            dragging = true;
            startX = e.clientX; startY = e.clientY; startLeft = r.left; startTop = r.top;
            card.style.left = r.left + 'px'; card.style.top = r.top + 'px';
            card.style.right = 'auto'; card.style.bottom = 'auto';
            handle.setPointerCapture(e.pointerId);
            handle.style.cursor = 'grabbing';
        });
        handle.addEventListener('pointermove', e => {
            if (!dragging) return;
            card.style.left = (startLeft + e.clientX - startX) + 'px';
            card.style.top  = (startTop + e.clientY - startY) + 'px';
            clamp();
        });
        const stop = () => { dragging = false; handle.style.cursor = 'grab'; };
        handle.addEventListener('pointerup', stop);
        handle.addEventListener('pointercancel', stop);
        handle.addEventListener('click', e => {
            if (!phoneMq.matches || e.target.closest('.summary-toggle')) return;
            byId('summaryToggle').click(); // phones: tap anywhere on the bar to open / close the summary
        });
        byId('summaryToggle').addEventListener('click', () => setTimeout(clamp, 0));
        window.addEventListener('resize', clamp);
    })();

    function validateName() {
        const val = nameInput.value.trim(), words = val.split(/\s+/).filter(Boolean);
        let msg = '';
        if (!val) msg = 'Please enter your full name.';
        else if (/\d/.test(val)) msg = 'Full name cannot contain numbers.';
        else if (!/^[a-zA-ZÀ-ÿ\s.'-]+$/.test(val) || words.length < 2) msg = 'Please enter your first and last name.';
        byId('nameError').textContent = msg;
        nameInput.classList.toggle('invalid-input', !!msg); nameInput.classList.toggle('valid-input', !msg);
        return !msg;
    }
    function validateEmail() {
        const val = emailInput.value.trim();
        let msg = '';
        if (!val) msg = 'Please enter your email address.';
        else if (!/^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(val)) msg = 'Invalid email format (e.g. name@email.com).';
        byId('emailError').textContent = msg;
        emailInput.classList.toggle('invalid-input', !!msg); emailInput.classList.toggle('valid-input', !msg);
        return !msg;
    }
    function validatePhone() {
        phoneInput.value = phoneInput.value.replace(/\D/g, '').slice(0, 12);
        const val = phoneInput.value.trim();
        let msg = '';
        if (!val) msg = 'Please enter your phone number.';
        else if (!/^(09\d{9}|639\d{9})$/.test(val)) msg = 'Enter a valid PH mobile number (09XXXXXXXXX).';
        byId('phoneError').textContent = msg;
        phoneInput.classList.toggle('invalid-input', !!msg); phoneInput.classList.toggle('valid-input', !msg);
        return !msg;
    }
    nameInput.addEventListener('input', validateName); nameInput.addEventListener('blur', validateName);
    emailInput.addEventListener('input', validateEmail); emailInput.addEventListener('blur', validateEmail);
    phoneInput.addEventListener('input', validatePhone); phoneInput.addEventListener('blur', validatePhone);

    const detailFlow = [
        { el: nameInput, validate: validateName, next: emailInput },
        { el: emailInput, validate: validateEmail, next: phoneInput },
        { el: phoneInput, validate: validatePhone, next: byId('notes') }
    ];
    byId('detailsGrid').addEventListener('keydown', e => {
        if (e.key !== 'Enter' || e.target.tagName === 'TEXTAREA') return;
        e.preventDefault();
        const step = detailFlow.find(f => f.el === e.target);
        if (!step) return;
        if (step.validate()) step.next.focus();
    });

    async function isStepValid(step) {
        if (step === 1) {
            let count = 0;
            for (let g = 1; g <= (+guestsInput.value || 1); g++) count += (guestPicks[g]?.size || 0);
            if (pkgState.key) count++;
            if (!count) { byId('serviceError').textContent = 'Please select at least one spa service or package.'; return false; }
            if (!getSelectedRoomCard()) { byId('roomError').textContent = 'Please select an accommodation type.'; return false; }
            return true;
        }
        if (step === 2) {
            if (!dateInput.value) { byId('dateError').textContent = 'Please choose a date.'; return false; }
            const t = document.querySelector('input[name="appointment_time"]:checked');
            if (!t) { byId('timeError').textContent = 'Please select an available time slot.'; return false; }
            let r = await loadSlotsForDate(dateInput.value, t.value);
            if (r.stale) r = await loadSlotsForDate(dateInput.value, t.value);
            if (r.failed) { byId('timeError').textContent = 'We could not check availability. Please try again.'; return false; }
            if (r.booked.includes(normTime(t.value))) { byId('timeError').textContent = 'That slot was just booked. Please select another.'; return false; }
            return true;
        }
        if (step === 3) return validateName() && validateEmail() && validatePhone();
        if (step === 4) {
            const m = paymentMethodInput.value;
            if (!m) { byId('methodError').textContent = 'Please select a payment method.'; return false; }
            if (['ewallet', 'bank'].includes(m)) {
                const prov = Array.from(document.querySelectorAll('.prov-row input')).find(r => r.checked && r.dataset.method === m);
                if (!prov) { byId('provError_' + m).textContent = 'Please choose a provider.'; return false; }
                byId('provError_' + m).textContent = '';
                if (!proofInput.files.length) { byId('proofError').textContent = 'Please upload proof of payment.'; return false; }
            }
            return true;
        }
        return true;
    }

    function goToStep(step) {
        currentStep = step;
        document.querySelectorAll('.step-panel').forEach(p => p.classList.toggle('active', +p.dataset.step === step));
        document.querySelectorAll('#stepper li').forEach(li => { li.classList.toggle('active', +li.dataset.step === step); li.classList.toggle('done', +li.dataset.step < step); });
        byId('stepNav').classList.toggle('is-compact', step >= 3);
        byId('backBtn').style.display = step > 1 ? '' : 'none';
        byId('nextBtn').style.display = step < 5 ? '' : 'none';
        byId('submitBtn').style.display = step === 5 ? '' : 'none';

        if (step === 1) refreshSliders();

        if (step === 5) {
            byId('termsError').textContent = '';
            byId('termsError').hidden = true;

            const gCount = +guestsInput.value || 1, lines = [];
            for (let g = 1; g <= gCount; g++) {
                const names = Array.from(guestPicks[g] || []).map(k => document.querySelector(`.treatment-card[data-key="${k}"]`)?.dataset.name).filter(Boolean);
                if (names.length) lines.push(gCount > 1 ? `Guest ${g}: ${escapeHtml(names.join(', '))}` : escapeHtml(names.join(', ')));
            }
            const addons = getSelectedAddons().map(a => `+ ${escapeHtml(a.name)}${a.qty > 1 ? ` × ${a.qty}` : ''} (${formatPeso(a.price * a.qty)})`);
            const isCash = paymentMethodInput.value === 'cash';
            const isFullOnline = !isCash && paymentPlanInput.value === 'full';
            const rows = [
                ['Name', escapeHtml(nameInput.value.trim())],
                ['Email', escapeHtml(emailInput.value.trim())],
                ['Phone', escapeHtml(phoneInput.value.trim())],
                ['Accommodation', escapeHtml(byId('sumRoom').textContent)],
                ['Guests', escapeHtml(byId('sumGuests').textContent)],
            ];
            if (currentPkg) rows.push(['Package', escapeHtml(`${currentPkg.name} · ${currentPkg.guests} guests (${formatPeso(currentPkg.price)})`)]);
            if (lines.length || !currentPkg) rows.push(['Spa Services', lines.join('<br>') || '—']);
            if (currentRoomFee > 0) rows.push(['Room Fee', escapeHtml(`${formatPeso(currentRoomFee)} (${fmtMins(currentStayMins)} × ${formatPeso(currentRoomRate)}/hr)`)]);
            if (addons.length) rows.push(['Add-ons', addons.join('<br>')]);
            rows.push(
                ['Date & Time', escapeHtml(`${byId('sumDate').textContent} · ${byId('sumTime').textContent}`)],
                ['Payment', escapeHtml(byId('sumPayment').textContent)],
                ['Total', escapeHtml(byId('totalPrice').textContent)]
            );
            if (!isCash) rows.push(['Pay Now', escapeHtml(byId('sumDue').textContent)]);
            if (!isFullOnline) rows.push(['Pay at Store', escapeHtml(byId('sumBalance').textContent)]);
            if (isCash || isFullOnline) rows.push(['Next Step', 'Check your email for your booking confirmation.']);
            byId('reviewBox').innerHTML = rows.map(([k, v]) => `<div><dt>${k}</dt><dd>${v}</dd></div>`).join('');
        }
        byId('stepper').scrollIntoView({ behavior: 'smooth', block: 'start' });
    }

    document.querySelectorAll('#stepper li').forEach(li => {
        li.addEventListener('click', async () => {
            const target = +li.dataset.step;
            if (target === currentStep) return;
            if (target < currentStep) {
                goToStep(target);
                return;
            }
            for (let s = currentStep; s < target; s++) {
                if (!(await isStepValid(s))) return;
            }
            if (target >= 3 && !(await slotStillFree())) { slotLost(); return; }
            goToStep(target);
        });
    });

    // Re-checks the chosen time against the server. A network hiccup never blocks the guest
    // (save_booking.php still does the final check); only a confirmed "booked" counts as lost.
    async function slotStillFree() {
        const t = document.querySelector('input[name="appointment_time"]:checked');
        if (!dateInput.value || !t) return true;
        let r = await loadSlotsForDate(dateInput.value, t.value);
        if (r.stale) r = await loadSlotsForDate(dateInput.value, t.value);
        if (r.stale || r.failed) return true;
        return !r.booked.includes(normTime(t.value));
    }

    // The chosen time was taken by someone else: show it as booked right away on the Date & Time step.
    function slotLost() {
        document.querySelector('.alert.error')?.remove();
        goToStep(2);
        byId('timeError').textContent = 'That time slot was just booked. Please select another.';
        byId('sumTime').textContent = '—';
    }

    // While the guest is on steps 3-5, keep checking so a taken slot is shown immediately
    setInterval(async () => {
        if (currentStep < 3 || document.hidden) return;
        if (!(await slotStillFree())) slotLost();
    }, 15000);

    byId('nextBtn').addEventListener('click', async () => {
        if (!(await isStepValid(currentStep))) return;
        if (currentStep >= 3 && !(await slotStillFree())) { slotLost(); return; }
        goToStep(currentStep + 1);
    });
    byId('backBtn').addEventListener('click', () => goToStep(currentStep - 1));

    byId('terms').addEventListener('change', () => {
        if (byId('terms').checked) {
            byId('termsError').textContent = '';
            byId('termsError').hidden = true;
        }
    });

    byId('bookingForm').addEventListener('submit', async e => {
        e.preventDefault();
        if (!byId('terms').checked) {
            byId('termsError').textContent = 'Please agree to the booking policies above.';
            byId('termsError').hidden = false;
            return;
        }
        const btn = byId('submitBtn');
        btn.disabled = true;
        if (!(await slotStillFree())) { btn.disabled = false; slotLost(); return; }
        e.target.submit(); // programmatic submit does not fire this handler again
    });

    async function restoreAfterServerError() {
        const old = config.oldForm;
        if (!old || Array.isArray(old) || !Object.keys(old).length) return;
        const val = k => (old[k] === undefined || old[k] === null) ? '' : String(old[k]);

        const oldPicks = (old.guest_items && typeof old.guest_items === 'object') ? old.guest_items : {};
        let oldPkgKey = val('package_id') ? 'package:' + val('package_id') : '';
        if (!oldPkgKey) Object.values(oldPicks).forEach(keys => (Array.isArray(keys) ? keys : []).forEach(k => { if (String(k).startsWith('package:')) oldPkgKey = String(k); }));
        if (oldPkgKey) {
            const pc = document.querySelector(`.package-card[data-key="${CSS.escape(oldPkgKey)}"]`);
            if (pc) {
                let pg = +val('package_guests') || Object.values(oldPicks).filter(keys => Array.isArray(keys) && keys.includes(oldPkgKey)).length;
                if (JSON.parse(pc.dataset.variants || '[]').some(v => v.guests === pg)) {
                    pkgState = { key: oldPkgKey, guests: pg };
                    pc.dataset.variant = String(pg);
                }
            }
        }

        const roomRadio = Array.from(document.querySelectorAll('.room-card input[type="radio"]')).find(r => r.value === val('room_id'));
        if (roomRadio) {
            roomRadio.checked = true;
            handleAccommodationChange(+val('guests') || null, false);
        }
        if (pkgState.key && !getSelectedRoomCard()) {
            const pc = document.querySelector(`.package-card[data-key="${CSS.escape(pkgState.key)}"]`);
            if (pc) choosePackage(pc, pkgState.guests);
        }

        Object.keys(guestPicks).forEach(k => delete guestPicks[k]);
        activeCards.clear();
        const gCount = +guestsInput.value || 1;
        ensureGuestSets(gCount);
        const picks = (old.guest_items && typeof old.guest_items === 'object') ? old.guest_items : {};
        Object.entries(picks).forEach(([g, keys]) => {
            const n = +g;
            if (!(n >= 1) || n > gCount || !Array.isArray(keys)) return;
            keys.forEach(k => {
                if (String(k).startsWith('package:')) return;
                const card = document.querySelector(`.treatment-card[data-key="${CSS.escape(String(k))}"]`);
                if (!card || card.hidden) return;
                guestPicks[n].add(String(k));
                activeCards.add(String(k));
            });
        });

        const addons = (old.addon_qty && typeof old.addon_qty === 'object') ? old.addon_qty : {};
        document.querySelectorAll('#addonMenu .addon-item').forEach(item => {
            const input = item.querySelector('.js-addon-qty-input');
            if (!input) return;
            const qty = Math.max(0, Math.min(20, parseInt(addons[item.dataset.id], 10) || 0));
            input.value = String(qty);
            item.querySelector('.js-addon-qty-display').textContent = String(qty);
            item.querySelector('.js-addon-minus').disabled = qty === 0;
            item.classList.toggle('is-selected', qty > 0);
        });

        nameInput.value = val('customer_name');
        emailInput.value = val('email');
        phoneInput.value = val('phone');
        byId('notes').value = val('notes');

        const method = val('payment_method');
        const opt = method ? payOptions.querySelector(`.pay-option[data-value="${method}"]`) : null;
        if (opt) {
            opt.click();
            const planRadio = document.querySelector(`input[name="pay_plan_radio"][value="${val('payment_plan')}"]`);
            if (planRadio) { planRadio.checked = true; planRadio.dispatchEvent(new Event('change')); }
            const provRadio = Array.from(document.querySelectorAll('.prov-row input')).find(r => r.dataset.method === method && r.value === val('payment_provider'));
            if (provRadio) { provRadio.checked = true; provRadio.dispatchEvent(new Event('change')); }
        }
        updateSummary();

        const dateRejected = config.errorField === 'appointment_date';
        const timeRejected = config.errorField === 'appointment_time';
        const date = val('appointment_date');
        if (!dateRejected && /^\d{4}-\d{2}-\d{2}$/.test(date) && date >= todayISO()) {
            dateInput.value = date;
            const [y, mo] = date.split('-').map(Number);
            visMonth.setFullYear(y); visMonth.setMonth(mo - 1);
            renderCalendar();
            const label = new Date(date + 'T00:00:00').toLocaleDateString('en-US', { weekday: 'short', month: 'long', day: 'numeric', year: 'numeric' });
            byId('sumDate').textContent = label; byId('selectedDateLabel').textContent = label;
            await loadSlotsForDate(date, timeRejected ? '' : val('appointment_time'));
        }

        goToStep(Math.min(5, Math.max(1, +config.initialStep || 1)));
        if (timeRejected) byId('timeError').textContent = config.errorMessage || '';
        if (dateRejected) byId('dateError').textContent = config.errorMessage || '';
    }

    renderCalendar();
    filterPackagesByAccommodation('all');
    document.querySelectorAll('.choice-list').forEach(createSlider);
    updateSummary();
    restoreAfterServerError().catch(() => {});

    (function openStartCategory() {
        if (config.errorMessage) return;
        let cat = String(config.startCategory || '');
        if (!cat) {
            const pre = document.querySelector('.treatment-card[data-preselect="1"]');
            if (pre) cat = pre.dataset.category || '';
        }
        if (!/^[a-z]+$/.test(cat)) return;
        document.querySelector(`.choice-tab[data-panel="panel_${cat}"]`)?.click();
    })();
})();
</script>
<script>
/* Sign-in gate: guests must sign up / log in with a verified email before using the booking tools. */
(function initAuthGate() {
    'use strict';
    const A = (window.BOOKING_CONFIG || {}).auth || {};
    const $ = id => document.getElementById(id);
    let signedIn = !!A.signedIn, csrf = A.csrf || '', user = { email: A.email || '', name: A.name || '' };
    let pending = null, mode = 'signup', pendingEmail = '', resendTimer = null;

    const emailInput = $('email'), nameInput = $('customer_name');
    const applyIdentity = () => {
        if (!A.required || !signedIn || !user.email) return;
        if (emailInput) { emailInput.value = user.email; emailInput.readOnly = true; emailInput.title = 'Verified email'; }
        if (nameInput && !nameInput.value.trim() && user.name) nameInput.value = user.name;
    };
    const syncHeader = () => { const l = $('authLogoutLink'); if (l) l.hidden = !(A.required && signedIn); };
    applyIdentity(); syncHeader();
    document.addEventListener('click', e => { if (e.target.closest('#nextBtn, .stepper li')) setTimeout(applyIdentity, 0); });

    if (!A.required) return;

    /* ----- popup helpers ----- */
    const modal = $('authModal'), backdrop = $('authBackdrop'), alertBox = $('authAlert');
    const forms = { signup: $('authSignupForm'), login: $('authLoginForm'), verify: $('authVerifyForm') };
    const titles = {
        signup: ['Create your account', 'Sign up with a verified email to continue with your reservation.'],
        login:  ['Welcome back', 'Log in to continue with your reservation.'],
        verify: ['Check your email', '']
    };
    const showAlert = (msg, ok) => { alertBox.textContent = msg || ''; alertBox.hidden = !msg; alertBox.classList.toggle('ok', !!ok); };
    const toast = msg => { const t = $('authToast'); t.textContent = msg; t.hidden = false; clearTimeout(toast.t); toast.t = setTimeout(() => { t.hidden = true; }, 3200); };

    function setMode(m) {
        mode = m; showAlert('');
        Object.entries(forms).forEach(([k, f]) => { f.hidden = k !== m; });
        $('authTabs').hidden = m === 'verify';
        $('authTabs').querySelectorAll('button').forEach(b => b.classList.toggle('active', b.dataset.mode === m));
        $('authTitle').textContent = titles[m][0];
        $('authSub').hidden = m !== 'verify';
        if (m === 'verify') {
            $('authSub').innerHTML = 'Code sent to <strong></strong>';
            $('authSub').querySelector('strong').textContent = pendingEmail;
        }
        const first = forms[m].querySelector('input'); if (first) setTimeout(() => first.focus(), 30);
    }
    function openModal(m) { modal.hidden = false; backdrop.hidden = false; setMode(m || 'signup'); document.body.style.overflow = 'hidden'; }
    function closeModal(keepPending) {
        modal.hidden = true; backdrop.hidden = true; document.body.style.overflow = '';
        if (!keepPending) pending = null;
        clearInterval(resendTimer);
    }
    const setBusy = (form, busy) => { const b = form.querySelector('button[type="submit"]'); if (b) b.disabled = busy; };

    async function call(action, data) {
        const body = new URLSearchParams(Object.assign({ action, csrf }, data || {}));
        try {
            const r = await fetch(A.url, { method: 'POST', body, credentials: 'same-origin', headers: { 'Accept': 'application/json' } });
            const j = await r.json();
            if (j && j.csrf) csrf = j.csrf;
            return j || { ok: false, error: 'Something went wrong. Please try again.' };
        } catch (err) {
            return { ok: false, error: 'Could not reach the server. Check your connection and try again.' };
        }
    }

    function startResendTimer(seconds) {
        const btn = $('authResend'); let left = Math.max(0, +seconds || 0);
        clearInterval(resendTimer);
        const tick = () => {
            btn.disabled = left > 0;
            btn.textContent = left > 0 ? `Resend code (${left}s)` : 'Resend code';
            if (left <= 0) clearInterval(resendTimer);
            left--;
        };
        tick(); resendTimer = setInterval(tick, 1000);
    }
    function goVerify(email, wait) {
        pendingEmail = email; setMode('verify'); $('vCode').value = '';
        startResendTimer(wait);
    }

    function authDone(u) {
        signedIn = true; user = u || user;
        applyIdentity(); syncHeader();
        const el = pending; closeModal(true); pending = null;
        toast('Signed in as ' + user.email);
        if (el && document.contains(el)) setTimeout(() => el.click(), 150);   // continue what they were doing
    }

    /* ----- forms ----- */
    forms.signup.addEventListener('submit', async e => {
        e.preventDefault(); showAlert('');
        const f = forms.signup; setBusy(f, true);
        const r = await call('signup', { name: $('suName').value, email: $('suEmail').value, password: $('suPass').value });
        setBusy(f, false);
        if (r.ok && r.step === 'verify') return goVerify(r.email, r.wait);
        showAlert(r.error || 'Could not create your account.');
        if (r.exists) { $('liEmail').value = $('suEmail').value; setTimeout(() => setMode('login'), 900); setTimeout(() => showAlert('This email already has an account. Please log in.'), 950); }
    });

    forms.login.addEventListener('submit', async e => {
        e.preventDefault(); showAlert('');
        const f = forms.login; setBusy(f, true);
        const r = await call('login', { email: $('liEmail').value, password: $('liPass').value });
        setBusy(f, false);
        if (r.ok && r.step === 'verify') return goVerify(r.email, r.wait);
        if (r.ok) return authDone(r.user);
        showAlert(r.error || 'Could not log in.');
    });

    async function submitCode() {
        const code = $('vCode').value.replace(/\D/g, '');
        if (code.length !== 6) { showAlert('Enter the 6-digit code from your email.'); return; }
        const f = forms.verify; setBusy(f, true); showAlert('');
        const r = await call('verify', { email: pendingEmail, code });
        setBusy(f, false);
        if (r.ok) return authDone(r.user);
        showAlert(r.error || 'That code is not valid.');
        $('vCode').select();
    }
    forms.verify.addEventListener('submit', e => { e.preventDefault(); submitCode(); });
    $('vCode').addEventListener('input', e => { e.target.value = e.target.value.replace(/\D/g, '').slice(0, 6); if (e.target.value.length === 6) submitCode(); });

    $('authResend').addEventListener('click', async () => {
        showAlert(''); $('authResend').disabled = true;
        const r = await call('resend', { email: pendingEmail });
        if (r.ok) { startResendTimer(r.wait); showAlert('A new code was sent.', true); }
        else { showAlert(r.error || 'Could not resend the code.'); startResendTimer(r.wait || 5); }
    });
    $('authChangeEmail').addEventListener('click', () => setMode('signup'));
    $('authTabs').addEventListener('click', e => { const b = e.target.closest('button[data-mode]'); if (b) setMode(b.dataset.mode); });
    document.querySelectorAll('.js-auth-show').forEach(b => b.addEventListener('click', () => {
        const inp = b.parentElement.querySelector('input'); const hide = inp.type === 'password';
        inp.type = hide ? 'text' : 'password'; b.textContent = hide ? 'Hide' : 'Show';
    }));
    $('authClose').addEventListener('click', () => closeModal());
    backdrop.addEventListener('click', () => closeModal());
    document.addEventListener('keydown', e => { if (e.key === 'Escape' && !modal.hidden) closeModal(); });

    /* ----- log out ----- */
    $('authLogoutLink')?.addEventListener('click', async e => {
        e.preventDefault();
        await call('logout');
        location.href = 'book.php';
    });

    /* ----- the gate: viewing info is free; Select, Add, Confirm and Next ask a signed-out guest to sign in ----- */
    const GATED = '.js-toggle-item, .room-card .choice-btn, #nextBtn, #submitBtn, #confirmRoomDrawerBtn, .stepper li:not([data-step="1"])';
    document.addEventListener('click', e => {
        if (signedIn) return;
        if (e.target.closest('#authModal, #authBackdrop')) return;
        const el = e.target.closest(GATED);
        if (!el) return;
        e.preventDefault();
        e.stopImmediatePropagation();
        pending = el;
        openModal('signup');
    }, true);
})();
</script>
</body>
</html>
