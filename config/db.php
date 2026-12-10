<?php
// ATT_DB_* env vars let the test suite point at a throwaway database.

// The school runs on Philippine time, whatever php.ini or the MySQL server default says.
date_default_timezone_set('Asia/Manila');
$conn = new mysqli(
    getenv('ATT_DB_HOST') ?: 'localhost',
    getenv('ATT_DB_USER') ?: 'root',
    getenv('ATT_DB_PASS') !== false ? getenv('ATT_DB_PASS') : '',
    getenv('ATT_DB_NAME') ?: 'attendancemain'
);
$conn->set_charset('utf8mb4');
$conn->query("SET time_zone = '+08:00'");   // so NOW()/CURDATE() match PHP; an offset, as XAMPP has no named zones
