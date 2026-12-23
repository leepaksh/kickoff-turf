<?php
// One-time Admin Account Setup for XAMPP / MySQL (website_admin)
// Creates saibighnajitjena18@gmail.com with a password_hash() digest.
// DELETE this file from htdocs immediately after setup is complete.

declare(strict_types=1);

require_once __DIR__ . '/admin-config.php';

$existing = mysqli_fetch_assoc(
    mysqli_execute_query($conn, 'SELECT COUNT(*) AS cnt FROM admins WHERE email = ?', [DESIGNATED_ADMIN_EMAIL])
);
$alreadyExists = ((int)($existing['cnt'] ?? 0)) > 0;

if (PHP_SAPI === 'cli') {
    if ($alreadyExists) {
        fwrite(STDOUT, "Admin account already exists for " . DESIGNATED_ADMIN_EMAIL . ".\n");
        exit(0);
    }
    $password = getenv('ADMIN_PASSWORD');
    if ($password === false || $password === '') {
        fwrite(STDOUT, "Enter password for " . DESIGNATED_ADMIN_EMAIL . " (min 8 chars): ");
        $password = trim((string)fgets(STDIN));
    }
    if (strlen($password) < 8) {
        fwrite(STDERR, "Password must be at least 8 characters.\n");
        exit(1);
    }
    $roleRow = mysqli_fetch_assoc(mysqli_execute_query($conn, 'SELECT id FROM roles WHERE name = ?', ['super_admin']));
    $roleId = (int)$roleRow['id'];
    $hash = password_hash($password, PASSWORD_DEFAULT);

    mysqli_execute_query(
        $conn,
        'INSERT INTO admins (name, email, password_hash, role_id, is_active) VALUES (?, ?, ?, ?, 1)',
        ['Site Administrator', DESIGNATED_ADMIN_EMAIL, $hash, $roleId]
    );
    fwrite(STDOUT, "Admin account created securely. You can now delete admin-setup.php.\n");
    exit(0);
}

$msg = '';
$err = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$alreadyExists) {
    $token = $_POST['csrf'] ?? '';
    if (!hash_equals($_SESSION['csrf'], $token)) {
        $err = 'Invalid request token. Reload and try again.';
    } else {
        $name = trim((string)($_POST['name'] ?? 'Site Administrator'));
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        $password = (string)($_POST['password'] ?? '');
        $cpassword = (string)($_POST['cpassword'] ?? '');

        if ($email !== DESIGNATED_ADMIN_EMAIL) {
            $err = 'Setup email must match ' . DESIGNATED_ADMIN_EMAIL . '.';
        } elseif (strlen($password) < 8) {
            $err = 'Password must be at least 8 characters.';
        } elseif ($password !== $cpassword) {
            $err = 'Passwords do not match.';
        } else {
            $roleRow = mysqli_fetch_assoc(mysqli_execute_query($conn, 'SELECT id FROM roles WHERE name = ?', ['super_admin']));
            $roleId = (int)$roleRow['id'];
            $hash = password_hash($password, PASSWORD_DEFAULT);

            mysqli_execute_query(
                $conn,
                'INSERT INTO admins (name, email, password_hash, role_id, is_active) VALUES (?, ?, ?, ?, 1)',
                [$name !== '' ? $name : 'Site Administrator', DESIGNATED_ADMIN_EMAIL, $hash, $roleId]
            );
            $adminId = (int)mysqli_insert_id($conn);
            log_admin_activity($conn, $adminId, DESIGNATED_ADMIN_EMAIL, 'admin_setup_completed', 'Created initial super_admin account', 'success');
            $alreadyExists = true;
            $msg = 'Admin account created successfully with password_hash(). Delete admin-setup.php now and sign in at admin-login.html.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Setup | Kickoff Turf</title>
    <link rel="stylesheet" href="css/style.css">
</head>
<body>
    <main class="admin-login-shell">
        <div class="admin-login-card">
            <div class="admin-login-head">
                <span class="role-badge">One-Time Setup</span>
                <h2>Initialize Admin Account</h2>
                <p>Creates the administrator account in MySQL database <code>website_admin</code> using <code>password_hash()</code>.</p>
            </div>
            <?php if ($msg): ?>
                <p class="msg"><?= htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') ?></p>
                <p><a class="btn green admin-submit-btn" href="admin-login.html" style="text-align:center;">Go to Admin Login</a></p>
            <?php elseif ($alreadyExists): ?>
                <p class="err">Setup is locked because the admin account already exists. Please delete <code>admin-setup.php</code> and sign in at <a href="admin-login.html">admin-login.html</a>.</p>
            <?php else: ?>
                <?php if ($err): ?><p class="err"><?= htmlspecialchars($err, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
                <form method="post" autocomplete="off">
                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf'], ENT_QUOTES, 'UTF-8') ?>">
                    <label for="name">Administrator Name</label>
                    <input type="text" id="name" name="name" value="Site Administrator" required>
                    <label for="email">Admin Email</label>
                    <input type="email" id="email" name="email" value="<?= htmlspecialchars(DESIGNATED_ADMIN_EMAIL, ENT_QUOTES, 'UTF-8') ?>" readonly required>
                    <label for="password">Password (min 8 characters)</label>
                    <input type="password" id="password" name="password" minlength="8" required>
                    <label for="cpassword">Confirm Password</label>
                    <input type="password" id="cpassword" name="cpassword" minlength="8" required>
                    <button type="submit" class="btn green admin-submit-btn">Create Admin Account</button>
                </form>
            <?php endif; ?>
        </div>
    </main>
</body>
</html>
