<?php
// Kickoff Turf — XAMPP MySQL & Secure Session Configuration
// Requires PHP 8.2+ with mysqli extension enabled.

declare(strict_types=1);

date_default_timezone_set('Asia/Kolkata');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

const DB_HOST = 'localhost';
const DB_NAME = 'website_admin';
const OPEN_HOUR = 6;
const CLOSE_HOUR = 23;
const PEAK_FROM = 18;
const CANCEL_HOURS = 4;
const OFFER_AMOUNT = 100;
const OFFER_BOOKINGS = 3;
const MAX_LOGIN_ATTEMPTS = 5;
const LOCKOUT_MINUTES = 15;
const SESSION_LIFETIME_SECONDS = 8 * 3600; // 8 hours
const DESIGNATED_ADMIN_EMAIL = 'saibighnajitjena18@gmail.com';

$dbUser = getenv('DB_USER') ?: 'root';
$dbPass = getenv('DB_PASS');
if ($dbPass === false) {
    $dbPass = ''; // XAMPP default empty root password; override via env or php.ini
}

$isHttps = (
    (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
);

if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'httponly' => true,
        'secure' => $isHttps,
        'samesite' => $isHttps ? 'None' : 'Lax',
    ]);
    session_start();
}

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(16));
}

try {
    $conn = mysqli_connect(DB_HOST, $dbUser, $dbPass, DB_NAME);
    mysqli_set_charset($conn, 'utf8mb4');
} catch (mysqli_sql_exception $ex) {
    error_log('[Kickoff Turf DB Connection Error] ' . $ex->getMessage());
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'error' => 'Database connection failed. Please ensure MySQL is running and website_admin is imported.']);
    exit();
}

function fmt_hour(int $h): string {
    return (($h % 12) ?: 12) . ($h >= 12 ? ' pm' : ' am');
}

function slot_price(array $turf, int $h): int {
    return $h >= PEAK_FROM ? (int)$turf['peak_price'] : (int)$turf['base_price'];
}

function can_cancel(string $date, int $hour): bool {
    return strtotime("$date +$hour hours") - time() >= CANCEL_HOURS * 3600;
}

function is_admin_role(?string $role): bool {
    return in_array($role ?? '', ['admin', 'super_admin'], true);
}

function client_ip(): string {
    $fwd = trim(explode(',', (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''))[0]);
    return substr($fwd !== '' ? $fwd : (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown'), 0, 45);
}

function client_ua(): string {
    return substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
}

function verify_origin(): bool {
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($origin === '') {
        return true;
    }
    $originHost = strtolower((string)(parse_url($origin, PHP_URL_HOST) ?? ''));
    $originPort = parse_url($origin, PHP_URL_PORT);
    $originFull = $originPort ? "$originHost:$originPort" : $originHost;
    $reqHost = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    return $originFull === $reqHost || $originHost === $reqHost;
}

function log_admin_activity(
    mysqli $conn,
    ?int $adminId,
    string $emailAttempted,
    string $action,
    string $details = '',
    string $status = 'success'
): void {
    $safeStatus = $status === 'failure' ? 'failure' : 'success';
    try {
        mysqli_execute_query(
            $conn,
            'INSERT INTO admin_activity_logs (admin_id, email_attempted, action, details, ip_address, user_agent, status) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [
                $adminId,
                substr($emailAttempted, 0, 120),
                substr($action, 0, 60),
                substr($details, 0, 255),
                client_ip(),
                client_ua(),
                $safeStatus,
            ]
        );
    } catch (Throwable $e) {
        error_log('[Admin Activity Log Error] ' . $e->getMessage());
    }
}

function verify_admin_session(mysqli $conn): bool {
    if (!is_admin_role($_SESSION['role'] ?? null)) {
        return false;
    }
    // Verify persistent token in admin_sessions for primary admin accounts
    if (!empty($_SESSION['admin_id']) && !empty($_SESSION['admin_session_token'])) {
        $hash = hash('sha256', (string)$_SESSION['admin_session_token']);
        $res = mysqli_execute_query(
            $conn,
            'SELECT s.id, a.is_active FROM admin_sessions s JOIN admins a ON a.id = s.admin_id WHERE s.admin_id = ? AND s.session_token_hash = ? AND s.revoked_at IS NULL AND s.expires_at > NOW()',
            [(int)$_SESSION['admin_id'], $hash]
        );
        $row = mysqli_fetch_assoc($res);
        if (!$row || (int)$row['is_active'] !== 1) {
            return false;
        }
        return true;
    }
    // Or verify promoted user still holds admin role in MySQL
    if (!empty($_SESSION['uid'])) {
        $res = mysqli_execute_query($conn, 'SELECT role FROM users WHERE id = ?', [(int)$_SESSION['uid']]);
        $row = mysqli_fetch_assoc($res);
        return $row && is_admin_role($row['role']);
    }
    return false;
}
