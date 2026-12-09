<?php
/**
 * Bella Vista Oasis Spa - customer sign up / verify / log in / log out.
 * JSON endpoint called by the sign-in popup on book.php (no page reload, so the guest keeps everything they picked).
 *
 * POST fields: action = signup | verify | resend | login | logout, csrf = token from book.php
 */
ob_start();
require_once 'config.php';
require_once 'mailer.php';
require_once 'customer_lib.php';

while (ob_get_level() > 0) { ob_end_clean(); }
@ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function reply(array $data, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    reply(['ok' => false, 'error' => 'Invalid request.'], 405);
}
if (!hash_equals(bv_customer_csrf(), (string)($_POST['csrf'] ?? ''))) {
    reply(['ok' => false, 'error' => 'Your session expired. Please refresh the page and try again.'], 403);
}

try {
    bv_customer_ensure_table($pdo);
} catch (Throwable $e) {
    error_log('customer table: ' . $e->getMessage());
    reply(['ok' => false, 'error' => 'Accounts are unavailable right now. Please try again later.'], 500);
}

$action = (string)($_POST['action'] ?? '');
$email  = strtolower(trim((string)($_POST['email'] ?? '')));

function load_customer(PDO $pdo, string $email): ?array
{
    $st = $pdo->prepare('SELECT * FROM customers WHERE email = ? LIMIT 1');
    $st->execute([$email]);
    $row = $st->fetch();
    return $row ?: null;
}

function valid_email(string $email): bool
{
    return $email !== '' && mb_strlen($email) <= 150 && filter_var($email, FILTER_VALIDATE_EMAIL);
}

/** Seconds left before another code email is allowed (0 = allowed now). */
function resend_wait(PDO $pdo, int $id): int
{
    $st = $pdo->prepare('SELECT GREATEST(0, ? - TIMESTAMPDIFF(SECOND, verify_sent_at, NOW())) FROM customers WHERE id = ? AND verify_sent_at IS NOT NULL');
    $st->execute([BV_RESEND_SECONDS, $id]);
    $v = $st->fetchColumn();
    return $v === false || $v === null ? 0 : (int)$v;
}

function public_user(array $c): array
{
    return ['email' => $c['email'], 'name' => $c['name']];
}

switch ($action) {

    /* ---------- Create account, email a code ---------- */
    case 'signup':
        $name = trim(preg_replace('/\s+/', ' ', (string)($_POST['name'] ?? '')));
        $pass = (string)($_POST['password'] ?? '');

        if ($name === '' || mb_strlen($name) > 120 || !preg_match("/^\p{L}[\p{L}\s.'-]*$/u", $name) || count(explode(' ', $name)) < 2) {
            reply(['ok' => false, 'field' => 'name', 'error' => 'Please enter your first and last name.'], 422);
        }
        if (!valid_email($email)) {
            reply(['ok' => false, 'field' => 'email', 'error' => 'Please enter a valid email address.'], 422);
        }
        // The email's domain must really exist (catches fake addresses before anything is saved or sent).
        if (!bv_email_domain_exists($email)) {
            reply(['ok' => false, 'field' => 'email', 'error' => BV_EMAIL_MUST_EXIST], 422);
        }
        // The mailbox itself must exist (asks the recipient's mail server; only a clear "no such user" rejects).
        if (bv_email_mailbox_exists($email) === false) {
            reply(['ok' => false, 'field' => 'email', 'error' => BV_EMAIL_MUST_EXIST], 422);
        }
        if (strlen($pass) < 8 || strlen($pass) > 72) {
            reply(['ok' => false, 'field' => 'password', 'error' => 'Password must be 8 to 72 characters.'], 422);
        }

        $existing = load_customer($pdo, $email);
        if ($existing && $existing['email_verified_at']) {
            reply(['ok' => false, 'field' => 'email', 'exists' => true, 'error' => 'This email already has an account. Please log in instead.'], 409);
        }

        $hash = password_hash($pass, PASSWORD_DEFAULT);
        $isNewRow = false;
        if ($existing) {
            // Unverified earlier attempt: let the person start over with the new details.
            $wait = resend_wait($pdo, (int)$existing['id']);
            if ($wait > 0) {
                reply(['ok' => false, 'error' => "Please wait {$wait} seconds before requesting another code.", 'wait' => $wait], 429);
            }
            $pdo->prepare('UPDATE customers SET name = ?, password_hash = ? WHERE id = ?')->execute([$name, $hash, (int)$existing['id']]);
            $customer = load_customer($pdo, $email);
        } else {
            $pdo->prepare('INSERT INTO customers (name, email, password_hash) VALUES (?, ?, ?)')->execute([$name, $email, $hash]);
            $customer = load_customer($pdo, $email);
            $isNewRow = true;
        }

        [$sent, $why] = bv_customer_send_code($pdo, $customer);
        if (!$sent) {
            // The code could not be delivered, so the address is not usable. Do not keep a brand new, never-verified row.
            if ($isNewRow) {
                $pdo->prepare('DELETE FROM customers WHERE id = ? AND email_verified_at IS NULL')->execute([(int)$customer['id']]);
            }
            reply(['ok' => false, 'field' => 'email', 'error' => BV_EMAIL_MUST_EXIST . ' We could not send the verification code to that address.'], 502);
        }
        reply(['ok' => true, 'step' => 'verify', 'email' => $email, 'wait' => BV_RESEND_SECONDS]);

    /* ---------- Check the 6-digit code, then sign in ---------- */
    case 'verify':
        $code = preg_replace('/\D/', '', (string)($_POST['code'] ?? ''));
        $customer = valid_email($email) ? load_customer($pdo, $email) : null;
        if (!$customer || $customer['email_verified_at']) {
            reply(['ok' => false, 'error' => 'Invalid or expired code. Please request a new one.'], 422);
        }
        if (strlen($code) !== 6) {
            reply(['ok' => false, 'field' => 'code', 'error' => 'Enter the 6-digit code from your email.'], 422);
        }

        $st = $pdo->prepare('SELECT (verify_expires_at IS NOT NULL AND verify_expires_at > NOW()) FROM customers WHERE id = ?');
        $st->execute([(int)$customer['id']]);
        $notExpired = (bool)$st->fetchColumn();

        if (!$customer['verify_code_hash'] || !$notExpired || (int)$customer['verify_attempts'] >= BV_CODE_MAX_TRIES) {
            reply(['ok' => false, 'expired' => true, 'error' => 'That code has expired or was tried too many times. Please request a new one.'], 422);
        }
        if (!hash_equals((string)$customer['verify_code_hash'], bv_code_hash($code))) {
            $pdo->prepare('UPDATE customers SET verify_attempts = verify_attempts + 1 WHERE id = ?')->execute([(int)$customer['id']]);
            usleep(400000);
            $left = max(0, BV_CODE_MAX_TRIES - 1 - (int)$customer['verify_attempts']);
            reply(['ok' => false, 'field' => 'code', 'error' => $left > 0 ? "Incorrect code. {$left} " . ($left === 1 ? 'try' : 'tries') . ' left.' : 'Incorrect code. Please request a new one.'], 422);
        }

        $pdo->prepare('UPDATE customers SET email_verified_at = NOW(), verify_code_hash = NULL, verify_expires_at = NULL, verify_attempts = 0, login_fails = 0 WHERE id = ?')
            ->execute([(int)$customer['id']]);
        bv_customer_login_session($customer);
        reply(['ok' => true, 'user' => public_user($customer), 'csrf' => bv_customer_csrf()]);

    /* ---------- Send a new code ---------- */
    case 'resend':
        $customer = valid_email($email) ? load_customer($pdo, $email) : null;
        if (!$customer || $customer['email_verified_at']) {
            reply(['ok' => false, 'error' => 'Please sign up again.'], 422);
        }
        $wait = resend_wait($pdo, (int)$customer['id']);
        if ($wait > 0) {
            reply(['ok' => false, 'error' => "Please wait {$wait} seconds before requesting another code.", 'wait' => $wait], 429);
        }
        [$sent] = bv_customer_send_code($pdo, $customer);
        if (!$sent) {
            reply(['ok' => false, 'error' => BV_EMAIL_MUST_EXIST . ' We could not send the email. Please try again.'], 502);
        }
        reply(['ok' => true, 'wait' => BV_RESEND_SECONDS]);

    /* ---------- Log in ---------- */
    case 'login':
        $pass = (string)($_POST['password'] ?? '');
        if (!valid_email($email) || $pass === '') {
            reply(['ok' => false, 'error' => 'Please enter your email and password.'], 422);
        }
        $customer = load_customer($pdo, $email);

        if ($customer && !empty($customer['locked_until'])) {
            $st = $pdo->prepare('SELECT locked_until > NOW() FROM customers WHERE id = ?');
            $st->execute([(int)$customer['id']]);
            if ((bool)$st->fetchColumn()) {
                reply(['ok' => false, 'error' => 'Too many attempts. Please try again in a few minutes.'], 429);
            }
        }

        if (!$customer || !password_verify($pass, (string)$customer['password_hash'])) {
            if ($customer) {
                $pdo->prepare('UPDATE customers SET login_fails = login_fails + 1,
                               locked_until = IF(login_fails + 1 >= ' . BV_LOGIN_MAX_FAILS . ', DATE_ADD(NOW(), INTERVAL ' . BV_LOGIN_LOCK_MIN . ' MINUTE), locked_until)
                               WHERE id = ?')->execute([(int)$customer['id']]);
            }
            usleep(400000);
            reply(['ok' => false, 'error' => 'Incorrect email or password.'], 401);
        }

        if (!$customer['email_verified_at']) {
            // Account exists but the email was never confirmed: send a code and continue in the popup.
            $wait = resend_wait($pdo, (int)$customer['id']);
            if ($wait === 0) {
                [$sent] = bv_customer_send_code($pdo, $customer);
                if (!$sent) {
                    reply(['ok' => false, 'error' => BV_EMAIL_MUST_EXIST . ' We could not send the verification email. Please try again.'], 502);
                }
                $wait = BV_RESEND_SECONDS;
            }
            reply(['ok' => true, 'step' => 'verify', 'email' => $email, 'wait' => $wait]);
        }

        $pdo->prepare('UPDATE customers SET login_fails = 0, locked_until = NULL WHERE id = ?')->execute([(int)$customer['id']]);
        bv_customer_login_session($customer);
        reply(['ok' => true, 'user' => public_user($customer), 'csrf' => bv_customer_csrf()]);

    /* ---------- Log out ---------- */
    case 'logout':
        bv_customer_logout_session();
        reply(['ok' => true, 'csrf' => bv_customer_csrf()]);

    default:
        reply(['ok' => false, 'error' => 'Unknown action.'], 400);
}
