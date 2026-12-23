<?php
declare(strict_types=1);
require_once __DIR__ . '/db.php';

header('Content-Type: text/plain; charset=utf-8');

$requiredTables = [
    'roles', 'admins', 'admin_sessions', 'admin_activity_logs',
    'users', 'turfs', 'bookings', 'partner_requests', 'contact_messages'
];

$result = $conn->query('SELECT DATABASE() AS db_name');
$row = $result->fetch_assoc();
echo "Database connection: OK\n";
echo 'Database: ' . ($row['db_name'] ?? 'unknown') . "\n";
echo 'PHP version: ' . PHP_VERSION . "\n";

$missing = [];
foreach ($requiredTables as $table) {
    $safe = $conn->real_escape_string($table);
    $check = $conn->query("SHOW TABLES LIKE '{$safe}'");
    if (!$check || $check->num_rows === 0) {
        $missing[] = $table;
    }
}

if ($missing) {
    http_response_code(500);
    echo "Schema status: INCOMPLETE\n";
    echo 'Missing tables: ' . implode(', ', $missing) . "\n";
    echo "Next: import xampp/website_admin.sql into phpMyAdmin.\n";
} else {
    echo "Schema status: OK (all required tables found)\n";
    echo "Next: open signup.html, register a new test account, then log in.\n";
}
