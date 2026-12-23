<?php
// Kickoff Turf — Complete PHP + MySQL (website_admin) API
// Place in C:\xampp\htdocs\turf-booking\api.php (or point js/script.js to admin-api.php)

declare(strict_types=1);

require_once __DIR__ . '/admin-config.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');

$action = (string)($_GET['action'] ?? $_POST['action'] ?? '');

function json_out(array $data, int $code = 200): never {
    http_response_code($code);
    echo json_encode($data);
    exit();
}

function check_csrf(): void {
    if (!verify_origin()) {
        json_out(['ok' => false, 'error' => 'Cross-origin request blocked.'], 403);
    }
    $token = (string)($_POST['csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if ($token === '' || !hash_equals($_SESSION['csrf'], $token)) {
        json_out(['ok' => false, 'error' => 'Invalid request. Reload the page and try again.'], 403);
    }
}

function need_login(): void {
    if (empty($_SESSION['uid']) && empty($_SESSION['admin_id'])) {
        json_out(['ok' => false, 'error' => 'Please log in first.', 'redirect' => 'login.html'], 401);
    }
}

function need_admin(mysqli $conn): void {
    if (empty($_SESSION['uid']) && empty($_SESSION['admin_id'])) {
        json_out(['ok' => false, 'error' => 'Admin login required.', 'redirect' => 'admin-login.html'], 401);
    }
    if (!verify_admin_session($conn)) {
        log_admin_activity(
            $conn,
            isset($_SESSION['admin_id']) ? (int)$_SESSION['admin_id'] : null,
            (string)($_SESSION['admin_email'] ?? $_SESSION['fname'] ?? ''),
            'unauthorized_admin_access',
            'Blocked access to action: ' . (string)($_GET['action'] ?? $_POST['action'] ?? ''),
            'failure'
        );
        json_out(['ok' => false, 'error' => 'Authorized administrator access required.', 'redirect' => 'admin-login.html'], 403);
    }
}

function revoke_current_admin_session(mysqli $conn): void {
    if (!empty($_SESSION['admin_session_token'])) {
        $hash = hash('sha256', (string)$_SESSION['admin_session_token']);
        mysqli_execute_query(
            $conn,
            'UPDATE admin_sessions SET revoked_at = NOW() WHERE session_token_hash = ?',
            [$hash]
        );
    }
}

switch ($action) {
    case 'me':
        $uid = isset($_SESSION['uid']) ? (int)$_SESSION['uid'] : null;
        $adminActive = verify_admin_session($conn);
        $offer = false;
        if ($uid) {
            $r = mysqli_fetch_assoc(mysqli_execute_query($conn, 'SELECT bookings_made FROM users WHERE id = ?', [$uid]));
            $offer = $r && (int)$r['bookings_made'] < OFFER_BOOKINGS;
        }
        json_out([
            'ok' => true,
            'logged_in' => ($uid !== null || !empty($_SESSION['admin_id'])),
            'uid' => $uid,
            'fname' => (string)($_SESSION['fname'] ?? $_SESSION['admin_name'] ?? ''),
            'is_admin' => $adminActive,
            'admin_email' => $adminActive ? (string)($_SESSION['admin_email'] ?? '') : '',
            'role' => $adminActive ? (string)($_SESSION['role'] ?? 'admin') : ($uid ? (string)($_SESSION['role'] ?? 'customer') : 'guest'),
            'csrf' => $_SESSION['csrf'],
            'offer_eligible' => $offer,
            'offer_amount' => OFFER_AMOUNT,
            'offer_bookings' => OFFER_BOOKINGS,
            'cancel_hours' => CANCEL_HOURS,
        ]);

    case 'admin_status':
        $row = mysqli_fetch_assoc(
            mysqli_execute_query($conn, 'SELECT COUNT(*) AS cnt FROM admins WHERE email = ?', [DESIGNATED_ADMIN_EMAIL])
        );
        $configured = ((int)($row['cnt'] ?? 0)) > 0;
        $adminActive = verify_admin_session($conn);
        json_out([
            'ok' => true,
            'configured' => $configured,
            'admin_email' => DESIGNATED_ADMIN_EMAIL,
            'logged_in_admin' => $adminActive,
            'csrf' => $_SESSION['csrf'],
            'admin' => $adminActive ? [
                'name' => (string)($_SESSION['admin_name'] ?? $_SESSION['fname'] ?? ''),
                'email' => (string)($_SESSION['admin_email'] ?? ''),
                'role' => (string)($_SESSION['role'] ?? 'admin'),
            ] : null,
        ]);

    case 'admin_setup':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['ok' => false, 'error' => 'Method not allowed'], 405);
        check_csrf();
        $exists = mysqli_fetch_assoc(
            mysqli_execute_query($conn, 'SELECT COUNT(*) AS cnt FROM admins WHERE email = ?', [DESIGNATED_ADMIN_EMAIL])
        );
        if ((int)($exists['cnt'] ?? 0) > 0) {
            json_out(['ok' => false, 'error' => 'Admin password is already configured. Please use the login form.'], 403);
        }
        $name = trim((string)($_POST['name'] ?? 'Site Administrator'));
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        $password = (string)($_POST['password'] ?? '');
        $cpassword = (string)($_POST['cpassword'] ?? '');
        if ($email !== DESIGNATED_ADMIN_EMAIL) {
            json_out(['ok' => false, 'error' => 'Setup must use ' . DESIGNATED_ADMIN_EMAIL . '.'], 400);
        }
        if (strlen($password) < 8) {
            json_out(['ok' => false, 'error' => 'Password must be at least 8 characters long.'], 400);
        }
        if ($password !== $cpassword) {
            json_out(['ok' => false, 'error' => 'Passwords do not match.'], 400);
        }
        $roleRow = mysqli_fetch_assoc(mysqli_execute_query($conn, 'SELECT id FROM roles WHERE name = ?', ['super_admin']));
        $roleId = (int)$roleRow['id'];
        $hash = password_hash($password, PASSWORD_DEFAULT);

        mysqli_execute_query(
            $conn,
            'INSERT INTO admins (name, email, password_hash, role_id, is_active) VALUES (?, ?, ?, ?, 1)',
            [$name !== '' ? $name : 'Site Administrator', DESIGNATED_ADMIN_EMAIL, $hash, $roleId]
        );
        $adminId = (int)mysqli_insert_id($conn);

        session_regenerate_id(true);
        $token = bin2hex(random_bytes(32));
        mysqli_execute_query(
            $conn,
            'INSERT INTO admin_sessions (admin_id, session_token_hash, ip_address, user_agent, expires_at) VALUES (?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL ? SECOND))',
            [$adminId, hash('sha256', $token), client_ip(), client_ua(), SESSION_LIFETIME_SECONDS]
        );
        $_SESSION = [
            'admin_id' => $adminId,
            'admin_email' => DESIGNATED_ADMIN_EMAIL,
            'admin_name' => $name !== '' ? $name : 'Site Administrator',
            'fname' => $name !== '' ? $name : 'Site Administrator',
            'role' => 'super_admin',
            'admin_session_token' => $token,
            'csrf' => bin2hex(random_bytes(16)),
        ];
        log_admin_activity($conn, $adminId, DESIGNATED_ADMIN_EMAIL, 'admin_setup_completed', 'Initialized super_admin account', 'success');
        json_out(['ok' => true, 'redirect' => 'admin.html']);

    case 'admin_login':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['ok' => false, 'error' => 'Method not allowed'], 405);
        check_csrf();

        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        $password = (string)($_POST['password'] ?? '');
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || $password === '') {
            json_out(['ok' => false, 'error' => 'Please enter a valid admin email and password.'], 400);
        }

        // Check primary admins table first
        $adminRow = mysqli_fetch_assoc(
            mysqli_execute_query(
                $conn,
                'SELECT a.id, a.name, a.email, a.password_hash, a.is_active, a.failed_attempts, a.locked_until, r.name AS role_name
                 FROM admins a
                 JOIN roles r ON r.id = a.role_id
                 WHERE a.email = ?',
                [$email]
            )
        );

        if ($adminRow) {
            if (!empty($adminRow['locked_until']) && strtotime((string)$adminRow['locked_until']) > time()) {
                log_admin_activity($conn, (int)$adminRow['id'], $email, 'admin_login_blocked', 'Account temporarily locked', 'failure');
                json_out(['ok' => false, 'error' => 'Too many failed login attempts. Please try again later.'], 429);
            }
            if ((int)$adminRow['is_active'] === 1 && password_verify($password, (string)$adminRow['password_hash'])) {
                mysqli_execute_query(
                    $conn,
                    'UPDATE admins SET failed_attempts = 0, locked_until = NULL, last_login_at = NOW() WHERE id = ?',
                    [(int)$adminRow['id']]
                );
                session_regenerate_id(true);
                $token = bin2hex(random_bytes(32));
                mysqli_execute_query(
                    $conn,
                    'INSERT INTO admin_sessions (admin_id, session_token_hash, ip_address, user_agent, expires_at) VALUES (?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL ? SECOND))',
                    [(int)$adminRow['id'], hash('sha256', $token), client_ip(), client_ua(), SESSION_LIFETIME_SECONDS]
                );
                $_SESSION = [
                    'admin_id' => (int)$adminRow['id'],
                    'admin_email' => (string)$adminRow['email'],
                    'admin_name' => (string)$adminRow['name'],
                    'fname' => (string)$adminRow['name'],
                    'role' => (string)$adminRow['role_name'],
                    'admin_session_token' => $token,
                    'csrf' => bin2hex(random_bytes(16)),
                ];
                log_admin_activity($conn, (int)$adminRow['id'], $email, 'admin_login_success', 'Signed in as ' . $adminRow['role_name'], 'success');
                json_out(['ok' => true, 'redirect' => 'admin.html']);
            }

            // Record failed attempt & lock after threshold
            $attempts = (int)$adminRow['failed_attempts'] + 1;
            if ($attempts >= MAX_LOGIN_ATTEMPTS) {
                mysqli_execute_query(
                    $conn,
                    'UPDATE admins SET failed_attempts = ?, locked_until = DATE_ADD(NOW(), INTERVAL ? MINUTE) WHERE id = ?',
                    [$attempts, LOCKOUT_MINUTES, (int)$adminRow['id']]
                );
            } else {
                mysqli_execute_query(
                    $conn,
                    'UPDATE admins SET failed_attempts = ? WHERE id = ?',
                    [$attempts, (int)$adminRow['id']]
                );
            }
            log_admin_activity($conn, (int)$adminRow['id'], $email, 'admin_login_failed', "Attempt $attempts/" . MAX_LOGIN_ATTEMPTS, 'failure');
            json_out(['ok' => false, 'error' => 'Invalid admin email or password.'], 401);
        }

        // Fallback: check promoted admin user in users table
        $userRow = mysqli_fetch_assoc(
            mysqli_execute_query(
                $conn,
                'SELECT id, fname, lname, email, password, role FROM users WHERE email = ? AND role = ?',
                [$email, 'admin']
            )
        );
        if ($userRow && password_verify($password, (string)$userRow['password'])) {
            session_regenerate_id(true);
            $fullName = trim($userRow['fname'] . ' ' . $userRow['lname']);
            $_SESSION = [
                'uid' => (int)$userRow['id'],
                'admin_email' => (string)$userRow['email'],
                'admin_name' => $fullName,
                'fname' => $fullName,
                'role' => 'admin',
                'csrf' => bin2hex(random_bytes(16)),
            ];
            log_admin_activity($conn, null, $email, 'admin_login_success', 'Signed in as promoted user admin', 'success');
            json_out(['ok' => true, 'redirect' => 'admin.html']);
        }

        log_admin_activity($conn, null, $email, 'admin_login_failed', 'Unknown email or invalid credentials', 'failure');
        json_out(['ok' => false, 'error' => 'Invalid admin email or password.'], 401);

    case 'admin_logout':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['ok' => false, 'error' => 'Method not allowed'], 405);
        check_csrf();
        if (verify_admin_session($conn)) {
            log_admin_activity(
                $conn,
                isset($_SESSION['admin_id']) ? (int)$_SESSION['admin_id'] : null,
                (string)($_SESSION['admin_email'] ?? ''),
                'admin_logout',
                'Administrator signed out',
                'success'
            );
        }
        revoke_current_admin_session($conn);
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
        }
        session_destroy();
        json_out(['ok' => true, 'redirect' => 'admin-login.html']);

    case 'turfs':
        $turfs = mysqli_fetch_all(mysqli_query($conn, 'SELECT * FROM turfs ORDER BY id'), MYSQLI_ASSOC);
        json_out(['ok' => true, 'turfs' => $turfs]);

    case 'slots':
        $turfs = mysqli_fetch_all(mysqli_query($conn, 'SELECT * FROM turfs ORDER BY id'), MYSQLI_ASSOC);
        $tid = (int)($_GET['turf'] ?? $turfs[0]['id']);
        $turf = $turfs[0];
        foreach ($turfs as $t) if ((int)$t['id'] === $tid) $turf = $t;
        $tid = (int)$turf['id'];

        $today = date('Y-m-d');
        $date = (string)($_GET['date'] ?? $today);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $date < $today || $date > date('Y-m-d', strtotime('+6 days'))) {
            $date = $today;
        }

        $me = $_SESSION['uid'] ?? null;
        $taken = [];
        $res = mysqli_execute_query(
            $conn,
            'SELECT b.start_hour, b.user_id, u.fname FROM bookings b JOIN users u ON u.id = b.user_id WHERE b.turf_id = ? AND b.play_date = ?',
            [$tid, $date]
        );
        while ($r = mysqli_fetch_assoc($res)) $taken[(int)$r['start_hour']] = $r;

        $days = [];
        for ($i = 0; $i < 7; $i++) {
            $d = date('Y-m-d', strtotime("+$i days"));
            $days[] = ['date' => $d, 'label' => date('D j M', strtotime($d))];
        }

        $adminActive = verify_admin_session($conn);
        $slots = [];
        for ($h = OPEN_HOUR; $h < CLOSE_HOUR; $h++) {
            $past = strtotime("$date +" . ($h + 1) . ' hours') <= time();
            $isTaken = isset($taken[$h]);
            $mine = $isTaken && (($me && (int)$taken[$h]['user_id'] === (int)$me) || $adminActive);
            $slots[] = [
                'hour' => $h,
                'label' => fmt_hour($h) . ' - ' . fmt_hour($h + 1),
                'short_label' => fmt_hour($h),
                'peak' => $h >= PEAK_FROM,
                'price' => slot_price($turf, $h),
                'status' => $isTaken ? 'taken' : ($past ? 'past' : 'free'),
                'booked_by' => $mine ? $taken[$h]['fname'] : '',
            ];
        }
        json_out([
            'ok' => true,
            'turfs' => $turfs,
            'turf' => $turf,
            'date' => $date,
            'date_label' => date('l, j F', strtotime($date)),
            'days' => $days,
            'slots' => $slots,
        ]);

    case 'book':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['ok' => false, 'error' => 'Method not allowed'], 405);
        need_login();
        check_csrf();
        if (empty($_SESSION['uid'])) {
            json_out(['ok' => false, 'error' => 'Please use a player account to book slots.'], 400);
        }

        $tid = (int)($_POST['turf_id'] ?? 0);
        $date = (string)($_POST['date'] ?? '');
        $hour = (int)($_POST['hour'] ?? -1);
        $dur = (int)($_POST['duration'] ?? 1);
        $sport = (string)($_POST['sport'] ?? '');
        $today = date('Y-m-d');
        $allowedSports = ['Football', 'Cricket', 'Box cricket', 'Other'];

        $turf = mysqli_fetch_assoc(mysqli_execute_query($conn, 'SELECT * FROM turfs WHERE id = ?', [$tid]));
        if (
            !$turf || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $date < $today || $date > date('Y-m-d', strtotime('+6 days'))
            || !in_array($sport, $allowedSports, true) || !in_array($dur, [1, 2], true)
            || $hour < OPEN_HOUR || $hour + $dur > CLOSE_HOUR || strtotime("$date +" . ($hour + 1) . ' hours') <= time()
        ) {
            json_out(['ok' => false, 'error' => 'That booking is not valid.'], 400);
        }

        $me = (int)$_SESSION['uid'];
        $r = mysqli_fetch_assoc(mysqli_execute_query($conn, 'SELECT bookings_made FROM users WHERE id = ?', [$me]));
        $offer = $r && (int)$r['bookings_made'] < OFFER_BOOKINGS;
        $disc = $offer ? OFFER_AMOUNT : 0;

        mysqli_begin_transaction($conn);
        try {
            for ($i = 0; $i < $dur; $i++) {
                mysqli_execute_query(
                    $conn,
                    'INSERT INTO bookings (user_id, turf_id, play_date, start_hour, sport, amount, discount) VALUES (?, ?, ?, ?, ?, ?, ?)',
                    [$me, $tid, $date, $hour + $i, $sport, slot_price($turf, $hour + $i), $i === 0 ? $disc : 0]
                );
            }
            mysqli_execute_query($conn, 'UPDATE users SET bookings_made = bookings_made + 1 WHERE id = ?', [$me]);
            mysqli_commit($conn);
            json_out(['ok' => true, 'message' => $turf['name'] . ' booked for ' . $sport . ' on ' . $date . ' at ' . fmt_hour($hour) . '. Pay at the counter. See My Bookings for the amount.']);
        } catch (mysqli_sql_exception $ex) {
            mysqli_rollback($conn);
            json_out(['ok' => false, 'error' => 'Sorry, one of those hours was just booked. Please pick another.'], 409);
        }

    case 'login':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['ok' => false, 'error' => 'Method not allowed'], 405);
        check_csrf();
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        $row = mysqli_fetch_assoc(mysqli_execute_query($conn, 'SELECT id, fname, lname, email, password, role FROM users WHERE email = ?', [$email]));
        if ($row && password_verify((string)($_POST['password'] ?? ''), (string)$row['password'])) {
            session_regenerate_id(true);
            $_SESSION = [
                'uid' => (int)$row['id'],
                'fname' => (string)$row['fname'],
                'role' => (string)$row['role'],
                'admin_email' => $row['role'] === 'admin' ? (string)$row['email'] : '',
                'admin_name' => $row['role'] === 'admin' ? trim($row['fname'] . ' ' . $row['lname']) : '',
                'csrf' => bin2hex(random_bytes(16)),
            ];
            json_out(['ok' => true, 'redirect' => 'book.html']);
        }
        json_out(['ok' => false, 'error' => 'Login Failed: Incorrect Email or Password'], 401);

    case 'signup':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['ok' => false, 'error' => 'Method not allowed'], 405);
        check_csrf();
        $fname = trim((string)($_POST['fname'] ?? ''));
        $lname = trim((string)($_POST['lname'] ?? ''));
        $phone = trim((string)($_POST['phone'] ?? ''));
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        $pwd = (string)($_POST['password'] ?? '');
        $cpwd = (string)($_POST['cpassword'] ?? '');

        if ($fname === '' || $lname === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            json_out(['ok' => false, 'error' => 'Please fill in all fields with a valid email.'], 400);
        } elseif (!preg_match('/^[0-9]{10}$/', $phone)) {
            json_out(['ok' => false, 'error' => 'Enter a 10-digit phone number.'], 400);
        } elseif (strlen($pwd) < 6) {
            json_out(['ok' => false, 'error' => 'Password must be at least 6 characters.'], 400);
        } elseif ($pwd !== $cpwd) {
            json_out(['ok' => false, 'error' => 'Password mismatch.'], 400);
        }
        try {
            mysqli_execute_query(
                $conn,
                'INSERT INTO users (fname, lname, phone, email, password) VALUES (?, ?, ?, ?, ?)',
                [$fname, $lname, $phone, $email, password_hash($pwd, PASSWORD_DEFAULT)]
            );
            json_out(['ok' => true, 'message' => 'Account created. Please log in.', 'redirect' => 'login.html']);
        } catch (mysqli_sql_exception $ex) {
            json_out(['ok' => false, 'error' => 'This email or phone number already has an account.'], 409);
        }

    case 'logout':
        revoke_current_admin_session($conn);
        $_SESSION = [];
        session_destroy();
        json_out(['ok' => true, 'redirect' => 'login.html']);

    case 'my_bookings':
        need_login();
        $rows = mysqli_fetch_all(
            mysqli_execute_query(
                $conn,
                'SELECT b.*, t.name AS turf_name FROM bookings b JOIN turfs t ON t.id = b.turf_id WHERE b.user_id = ? ORDER BY b.play_date DESC, b.start_hour DESC',
                [(int)($_SESSION['uid'] ?? 0)]
            ),
            MYSQLI_ASSOC
        );
        foreach ($rows as &$b) {
            $b['time_label'] = fmt_hour((int)$b['start_hour']);
            $b['to_pay'] = max(0, (int)$b['amount'] - (int)$b['discount']);
            $b['can_cancel'] = can_cancel((string)$b['play_date'], (int)$b['start_hour']);
        }
        json_out(['ok' => true, 'bookings' => $rows]);

    case 'cancel':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['ok' => false, 'error' => 'Method not allowed'], 405);
        need_login();
        check_csrf();
        $id = (int)($_POST['id'] ?? 0);
        $b = mysqli_fetch_assoc(mysqli_execute_query($conn, 'SELECT * FROM bookings WHERE id = ?', [$id]));
        $adminActive = verify_admin_session($conn);
        if ($b && ((int)$b['user_id'] === (int)($_SESSION['uid'] ?? 0) || $adminActive) && ($adminActive || can_cancel((string)$b['play_date'], (int)$b['start_hour']))) {
            mysqli_execute_query($conn, 'DELETE FROM bookings WHERE id = ?', [$id]);
            if ($adminActive) {
                log_admin_activity(
                    $conn,
                    isset($_SESSION['admin_id']) ? (int)$_SESSION['admin_id'] : null,
                    (string)($_SESSION['admin_email'] ?? ''),
                    'booking_cancelled',
                    "Cancelled booking #$id ({$b['play_date']} " . fmt_hour((int)$b['start_hour']) . ')',
                    'success'
                );
            }
            json_out(['ok' => true, 'message' => 'Booking cancelled.']);
        }
        json_out(['ok' => false, 'error' => 'Free cancellation closes ' . CANCEL_HOURS . ' hours before the slot. Please call us.'], 400);

    case 'contact':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['ok' => false, 'error' => 'Method not allowed'], 405);
        check_csrf();
        $name = trim((string)($_POST['name'] ?? ''));
        $email = trim((string)($_POST['email'] ?? ''));
        $phone = trim((string)($_POST['phone'] ?? ''));
        $subject = trim((string)($_POST['subject'] ?? ''));
        $message = trim((string)($_POST['message'] ?? ''));
        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || $subject === '' || $message === '') {
            json_out(['ok' => false, 'error' => 'Please fill in your name, a valid email, subject, and message.'], 400);
        } elseif ($phone !== '' && !preg_match('/^[0-9]{10}$/', $phone)) {
            json_out(['ok' => false, 'error' => 'Phone number must be 10 digits (or leave it blank).'], 400);
        }
        mysqli_execute_query(
            $conn,
            'INSERT INTO contact_messages (name, email, phone, subject, message) VALUES (?, ?, ?, ?, ?)',
            [$name, $email, $phone, $subject, $message]
        );
        json_out(['ok' => true, 'message' => 'Message sent! Our turf desk will get back to you shortly.']);

    case 'partner':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['ok' => false, 'error' => 'Method not allowed'], 405);
        check_csrf();
        $name = trim((string)($_POST['name'] ?? ''));
        $tn = trim((string)($_POST['turf_name'] ?? ''));
        $city = trim((string)($_POST['city'] ?? ''));
        $phone = trim((string)($_POST['phone'] ?? ''));
        if ($name === '' || $tn === '' || $city === '' || !preg_match('/^[0-9]{10}$/', $phone)) {
            json_out(['ok' => false, 'error' => 'Fill in every field and enter a 10-digit phone number.'], 400);
        }
        mysqli_execute_query(
            $conn,
            'INSERT INTO partner_requests (name, turf_name, city, phone) VALUES (?, ?, ?, ?)',
            [$name, $tn, $city, $phone]
        );
        json_out(['ok' => true, 'message' => 'Request received. We will get in touch.']);

    case 'admin':
        need_admin($conn);
        $turfs = mysqli_fetch_all(mysqli_query($conn, 'SELECT * FROM turfs ORDER BY id'), MYSQLI_ASSOC);
        $users = mysqli_fetch_all(
            mysqli_query($conn, 'SELECT id, fname, lname, email, phone, role, bookings_made, created_at FROM users ORDER BY id DESC'),
            MYSQLI_ASSOC
        );
        $stat = mysqli_fetch_assoc(
            mysqli_query($conn, 'SELECT COUNT(*) AS hrs, COALESCE(SUM(amount - discount), 0) AS inc FROM bookings WHERE play_date >= CURDATE()')
        );
        $rows = mysqli_fetch_all(
            mysqli_query(
                $conn,
                'SELECT b.*, t.name AS turf, u.fname, u.lname, u.phone
                 FROM bookings b
                 JOIN turfs t ON t.id = b.turf_id
                 JOIN users u ON u.id = b.user_id
                 WHERE b.play_date >= CURDATE()
                 ORDER BY b.play_date, b.start_hour'
            ),
            MYSQLI_ASSOC
        );
        foreach ($rows as &$b) {
            $b['time_label'] = fmt_hour((int)$b['start_hour']);
            $b['to_pay'] = max(0, (int)$b['amount'] - (int)$b['discount']);
        }
        $leads = mysqli_fetch_all(mysqli_query($conn, 'SELECT * FROM partner_requests ORDER BY id DESC'), MYSQLI_ASSOC);
        $messages = mysqli_fetch_all(mysqli_query($conn, 'SELECT * FROM contact_messages ORDER BY id DESC'), MYSQLI_ASSOC);
        $logs = mysqli_fetch_all(
            mysqli_query($conn, 'SELECT id, email_attempted, action, details, status, created_at FROM admin_activity_logs ORDER BY id DESC LIMIT 50'),
            MYSQLI_ASSOC
        );
        json_out([
            'ok' => true,
            'admin_profile' => [
                'name' => (string)($_SESSION['admin_name'] ?? $_SESSION['fname'] ?? ''),
                'email' => (string)($_SESSION['admin_email'] ?? ''),
                'role' => (string)($_SESSION['role'] ?? 'admin'),
            ],
            'stat' => [
                'hrs' => (int)($stat['hrs'] ?? 0),
                'inc' => (int)($stat['inc'] ?? 0),
                'users' => count($users),
                'leads' => count($leads),
                'messages' => count($messages),
            ],
            'turfs' => $turfs,
            'users' => $users,
            'bookings' => $rows,
            'leads' => $leads,
            'messages' => $messages,
            'activity_logs' => $logs,
        ]);

    case 'admin_update_turf':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['ok' => false, 'error' => 'Method not allowed'], 405);
        need_admin($conn);
        check_csrf();
        $id = (int)($_POST['id'] ?? 0);
        $name = trim((string)($_POST['name'] ?? ''));
        $description = trim((string)($_POST['description'] ?? ''));
        $basePrice = (int)($_POST['base_price'] ?? 0);
        $peakPrice = (int)($_POST['peak_price'] ?? 0);
        if ($id <= 0 || $name === '' || $description === '' || $basePrice <= 0 || $peakPrice <= 0) {
            json_out(['ok' => false, 'error' => 'Please provide valid turf details and positive prices.'], 400);
        }
        mysqli_execute_query(
            $conn,
            'UPDATE turfs SET name = ?, description = ?, base_price = ?, peak_price = ? WHERE id = ?',
            [substr($name, 0, 50), substr($description, 0, 255), $basePrice, $peakPrice, $id]
        );
        log_admin_activity(
            $conn,
            isset($_SESSION['admin_id']) ? (int)$_SESSION['admin_id'] : null,
            (string)($_SESSION['admin_email'] ?? ''),
            'turf_updated',
            "Updated $name ($basePrice/$peakPrice)",
            'success'
        );
        json_out(['ok' => true, 'message' => "$name updated successfully."]);

    case 'admin_update_role':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['ok' => false, 'error' => 'Method not allowed'], 405);
        need_admin($conn);
        check_csrf();
        $userId = (int)($_POST['user_id'] ?? 0);
        $role = (string)($_POST['role'] ?? '');
        if ($userId <= 0 || !in_array($role, ['customer', 'admin'], true)) {
            json_out(['ok' => false, 'error' => 'Invalid user or role.'], 400);
        }
        mysqli_execute_query($conn, 'UPDATE users SET role = ? WHERE id = ?', [$role, $userId]);
        log_admin_activity(
            $conn,
            isset($_SESSION['admin_id']) ? (int)$_SESSION['admin_id'] : null,
            (string)($_SESSION['admin_email'] ?? ''),
            'user_role_updated',
            "Set user #$userId role to $role",
            'success'
        );
        json_out(['ok' => true, 'message' => "User role updated to $role."]);

    case 'admin_delete_lead':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['ok' => false, 'error' => 'Method not allowed'], 405);
        need_admin($conn);
        check_csrf();
        $id = (int)($_POST['id'] ?? 0);
        mysqli_execute_query($conn, 'DELETE FROM partner_requests WHERE id = ?', [$id]);
        log_admin_activity(
            $conn,
            isset($_SESSION['admin_id']) ? (int)$_SESSION['admin_id'] : null,
            (string)($_SESSION['admin_email'] ?? ''),
            'lead_deleted',
            "Removed partner request #$id",
            'success'
        );
        json_out(['ok' => true, 'message' => 'Partner request removed.']);

    case 'admin_delete_message':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['ok' => false, 'error' => 'Method not allowed'], 405);
        need_admin($conn);
        check_csrf();
        $id = (int)($_POST['id'] ?? 0);
        mysqli_execute_query($conn, 'DELETE FROM contact_messages WHERE id = ?', [$id]);
        log_admin_activity(
            $conn,
            isset($_SESSION['admin_id']) ? (int)$_SESSION['admin_id'] : null,
            (string)($_SESSION['admin_email'] ?? ''),
            'message_deleted',
            "Removed contact message #$id",
            'success'
        );
        json_out(['ok' => true, 'message' => 'Contact message removed.']);

    default:
        json_out(['ok' => false, 'error' => 'Unknown action'], 400);
}
