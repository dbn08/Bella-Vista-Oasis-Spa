<?php
/**
 * Bella Vista Oasis Spa - customer accounts (shared helpers).
 *
 * Used by:
 *   customer_auth.php  -> sign up / verify email / log in / log out (JSON, called from book.php)
 *   book.php           -> knows if the guest is signed in
 *   save_booking.php   -> refuses bookings that do not come from a verified, signed-in customer
 *
 * Needs config.php (session + $pdo) and mailer.php to be loaded first.
 */

const BV_CODE_MINUTES   = 10;   // how long an emailed verification code works
const BV_CODE_MAX_TRIES = 5;    // wrong codes allowed before a new code is needed
const BV_RESEND_SECONDS = 60;   // wait time between code emails
const BV_LOGIN_MAX_FAILS = 8;   // wrong passwords before a short lock
const BV_LOGIN_LOCK_MIN  = 10;

if (!function_exists('is_customer')) {
    function is_customer(): bool
    {
        return !empty($_SESSION['customer_id']) && !empty($_SESSION['customer_email']);
    }
}

function bv_customer_ensure_table(PDO $pdo): void
{
    static $done = false;
    if ($done) return;
    $pdo->exec("CREATE TABLE IF NOT EXISTS customers (
        id INT AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(120) NOT NULL,
        email VARCHAR(150) NOT NULL,
        password_hash VARCHAR(255) NOT NULL,
        email_verified_at DATETIME NULL,
        verify_code_hash VARCHAR(64) NULL,
        verify_expires_at DATETIME NULL,
        verify_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
        verify_sent_at DATETIME NULL,
        login_fails TINYINT UNSIGNED NOT NULL DEFAULT 0,
        locked_until DATETIME NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_customer_email (email)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $done = true;
}

/** CSRF token for the sign-in popup (kept in the session, sent back by book.php's script). */
function bv_customer_csrf(): string
{
    if (empty($_SESSION['csrf_customer'])) {
        $_SESSION['csrf_customer'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['csrf_customer'];
}

function bv_customer_login_session(array $c): void
{
    session_regenerate_id(true);
    $_SESSION['customer_id']    = (int)$c['id'];
    $_SESSION['customer_email'] = (string)$c['email'];
    $_SESSION['customer_name']  = (string)$c['name'];
}

function bv_customer_logout_session(): void
{
    unset($_SESSION['customer_id'], $_SESSION['customer_email'], $_SESSION['customer_name']);
    session_regenerate_id(true);
}

function bv_code_hash(string $code): string
{
    return hash_hmac('sha256', $code, 'bv-customer-verify');
}

/**
 * Makes a fresh 6-digit code for this customer, stores only its hash, and emails the plain code.
 * Returns [true, ''] or [false, 'reason'].
 */
function bv_customer_send_code(PDO $pdo, array $customer): array
{
    $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $pdo->prepare('UPDATE customers
                   SET verify_code_hash = ?, verify_expires_at = DATE_ADD(NOW(), INTERVAL ' . BV_CODE_MINUTES . ' MINUTE),
                       verify_attempts = 0, verify_sent_at = NOW()
                   WHERE id = ?')
        ->execute([bv_code_hash($code), (int)$customer['id']]);

    [$subject, $html, $text] = bv_email_verify_code((string)$customer['name'], $code);
    $res = bv_send_mail((string)$customer['email'], (string)$customer['name'], $subject, $html, $text);
    $ok  = is_array($res) ? (bool)($res[0] ?? false) : (bool)$res;
    if (!$ok) {
        error_log('customer verify mail failed (' . $customer['email'] . '): ' . (is_array($res) ? ($res[1] ?? '') : ''));
        return [false, is_array($res) ? (string)($res[1] ?? '') : 'Mail failed'];
    }
    return [true, ''];
}

/** Email with the 6-digit verification code. Returns [subject, html, text]. */
function bv_email_verify_code(string $name, string $code): array
{
    $first = explode(' ', trim($name))[0] ?: 'there';
    $box = '<div style="margin:0 0 22px;padding:16px;border:1px dashed #b08d57;border-radius:12px;background:#f4f7f2;text-align:center;">'
         . '<div style="font-size:12px;letter-spacing:3px;color:#86652f;">VERIFICATION CODE</div>'
         . '<div style="font-size:32px;font-weight:bold;letter-spacing:8px;margin-top:6px;color:#2f4033;">' . bv_mail_h($code) . '</div></div>';
    $note = bv_email_notice_box('', 'This code works for ' . BV_CODE_MINUTES . ' minutes. If you did not try to sign up at Bella Vista Oasis Spa, you can ignore this email.');

    $html = bv_email_layout(
        'Verify your email, ' . $first . '.',
        'Enter this code on the booking page to finish creating your account and continue with your reservation.',
        $box . $note
    );
    $text = "Verify your email, $first.\n\nYour verification code: $code\n\nThis code works for " . BV_CODE_MINUTES . " minutes. If you did not try to sign up at Bella Vista Oasis Spa, ignore this email.\n";
    return ['Your Bella Vista verification code: ' . $code, $html, $text];
}
