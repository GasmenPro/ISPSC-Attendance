<?php
require_once __DIR__ . '/../config/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header("Location: ../index.php"); exit(); }

$login_id = trim($_POST['login_id'] ?? '');
$password = $_POST['password'] ?? '';
if ($login_id === '' || $password === '') { header("Location: ../index.php?error=empty"); exit(); }

function fail(string $e) { header("Location: ../index.php?error=$e"); exit(); }

// Students sign in with student number (e.g. A26-001) or email; admins with username or email.
$accounts = [
    ['student', "SELECT student_id id, password, (status = 'active') ok FROM students
                 WHERE (student_number = ? OR email = ?) AND deleted_at IS NULL", 'students', 'student_id'],
    ['admin',   "SELECT admin_id id, password, (status = 'active') ok FROM admins
                 WHERE username = ? OR email = ?", 'admins', 'admin_id'],
];
// A student account can carry the same identifier as an admin, so a wrong password for the first
// still tries the second: the password decides which account is meant.
$wrong_password = false;
foreach ($accounts as [$role, $sql, $table, $pk]) {
    $st = $conn->prepare($sql);
    $st->bind_param('ss', $login_id, $login_id);
    $st->execute();
    $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    if (count($rows) !== 1) continue;
    $row = $rows[0];
    if (!password_verify($password, $row['password'])) { $wrong_password = true; continue; }
    if (!$row['ok']) fail('inactive');

    $conn->query("UPDATE $table SET last_login = NOW() WHERE $pk = " . (int)$row['id']);
    login_session($role, (int)$row['id']);
    header("Location: ../$role/dashboard.php");
    exit();
}
fail($wrong_password ? 'invalid_password' : 'not_found');
