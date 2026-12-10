<?php
// Install/update, safe to re-run:  php config/migrate.php
//  - empty database  -> loads config/schema.sql and creates a first administrator
//                       (or config/attendancemain.sql, a private dump kept out of the repository, if it is there)
//  - existing data   -> only adds missing tables and unique keys; never drops or rewrites rows.
// Back up first (mysqldump) when running against a database you care about.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
mysqli_report(MYSQLI_REPORT_OFF);
$h = getenv('ATT_DB_HOST') ?: 'localhost';
$u = getenv('ATT_DB_USER') ?: 'root';
$p = getenv('ATT_DB_PASS') !== false ? getenv('ATT_DB_PASS') : '';
$n = getenv('ATT_DB_NAME') ?: 'attendancemain';

$c = new mysqli($h, $u, $p);
if ($c->connect_error)
    exit("Cannot connect: {$c->connect_error}\n");
$c->query("CREATE DATABASE IF NOT EXISTS `$n` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$c->select_db($n);

if ($c->query("SHOW TABLES LIKE 'admins'")->num_rows === 0) {
    $file = is_file(__DIR__ . '/attendancemain.sql') ? 'attendancemain.sql' : 'schema.sql';
    echo "Empty database: loading config/$file\n";
    $c->multi_query(file_get_contents(__DIR__ . "/$file"));
    do {
        $c->store_result();
    } while ($c->more_results() && $c->next_result());
    if ($c->errno)
        exit("Import failed: {$c->error}\n");
    // Without an account nobody could sign in, so make one and show its random password this once.
    if (!$c->query("SELECT 1 FROM admins LIMIT 1")->num_rows) {
        $password = bin2hex(random_bytes(6));
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $st = $c->prepare("INSERT INTO admins (username, password, email, full_name) VALUES ('admin', ?, 'admin@example.com', 'Administrator')");
        $st->bind_param('s', $hash);
        if (!$st->execute())
            exit("Could not create the administrator: {$c->error}\n");
        echo "Created the first administrator. Username: admin   Password: $password   (change it after signing in)\n";
    }
}

// Attendance sessions. Starts empty: dates already recorded simply have no session and stay editable.
if ($c->query("SHOW TABLES LIKE 'attendance_sessions'")->num_rows) {
    echo "ok      attendance_sessions\n";
} else {
    $made = $c->query("CREATE TABLE attendance_sessions (
        offering_id int(11) NOT NULL,
        date date NOT NULL,
        status enum('open','paused','closed') NOT NULL DEFAULT 'open',
        opened_at datetime NOT NULL DEFAULT current_timestamp(),
        closed_at datetime DEFAULT NULL,
        PRIMARY KEY (offering_id, date),
        CONSTRAINT attendance_sessions_ibfk_1 FOREIGN KEY (offering_id) REFERENCES subject_offerings (offering_id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    echo $made ? "added   attendance_sessions\n" : "FAILED  attendance_sessions: {$c->error}\n";
}

// [table, key name, columns]
$keys = [
    ['admins', 'uq_admins_email', 'email'],
    ['admins', 'uq_admins_username', 'username'],
    ['students', 'uq_students_number', 'student_number'],
    ['students', 'uq_students_email', 'email'],
    ['student_subject_enrollments', 'unique_enrollment', 'student_id, offering_id'],
    ['subject_attendance', 'unique_attendance', 'enrollment_id, date'],
];
foreach ($keys as [$t, $k, $cols]) {
    // already covered by an existing UNIQUE index on exactly these columns?
    $have = false;
    $want = array_map('trim', explode(',', $cols));
    $idx = [];
    foreach ($c->query("SHOW INDEX FROM `$t` WHERE Non_unique = 0") as $r)
        $idx[$r['Key_name']][(int) $r['Seq_in_index']] = $r['Column_name'];
    foreach ($idx as $existing)
        if (array_values($existing) === $want)
            $have = true;
    if ($have) {
        echo "ok      $t($cols)\n";
        continue;
    }
    $dup = $c->query("SELECT 1 FROM `$t` GROUP BY $cols HAVING COUNT(*) > 1 LIMIT 1")->num_rows;
    if ($dup) {
        echo "SKIPPED $t($cols): duplicate rows exist; resolve them by hand, nothing was deleted\n";
        continue;
    }
    $c->query("ALTER TABLE `$t` ADD UNIQUE KEY `$k` ($cols)") ? print ("added   $t($cols)\n") : print ("FAILED  $t($cols): {$c->error}\n");
}
echo "Done.\n";
