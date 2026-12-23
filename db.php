<?php
declare(strict_types=1);

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$host = 'localhost';
$username = getenv('DB_USER') ?: 'root';
$password = getenv('DB_PASS');
if ($password === false) {
    $password = ''; // Default XAMPP root password; set DB_PASS if you configured one.
}
$database = 'website_admin';

try {
    $conn = new mysqli($host, $username, $password, $database);
    $conn->set_charset('utf8mb4');
} catch (mysqli_sql_exception $e) {
    error_log('[Turf Booking DB] ' . $e->getMessage());
    http_response_code(500);
    exit('Database connection failed. Check that MySQL is running and website_admin exists.');
}
