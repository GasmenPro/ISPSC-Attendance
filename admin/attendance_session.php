<?php
// Open (or resume), pause and close a class's attendance session. POST only; always redirects back to a page.
require_once __DIR__ . '/../config/auth.php';
$admin = require_role('admin');
require_once __DIR__ . '/../includes/attendance_session.php';

function back(string $to): void { header("Location: $to"); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') back('manage_attendance.php');
require_csrf();

$action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
$offering_id = (int)($_POST['offering_id'] ?? 0);
$date = $_POST['date'] ?? '';
$dt = is_string($date) ? DateTime::createFromFormat('!Y-m-d', $date) : false;
if (!$dt || $dt->format('Y-m-d') !== $date || $date > date('Y-m-d')) {
    $_SESSION['error'] = 'Invalid or future class date. Nothing was changed.';
    back('manage_attendance.php');
}
$st = $conn->prepare("SELECT 1 FROM subject_offerings WHERE offering_id = ? AND status = 'active'");
$st->bind_param('i', $offering_id);
$st->execute();
if (!$st->get_result()->num_rows) {
    $_SESSION['error'] = 'Select an active subject offering first. Nothing was changed.';
    back('manage_attendance.php');
}

[$ok, $message] = att_apply($conn, $action, $offering_id, $date, $admin['id']);
$_SESSION[$ok ? 'success' : 'error'] = $message;
back((($_POST['back'] ?? '') === 'record' ? 'record_attendance.php' : 'scan_qr.php') . "?offering_id=$offering_id&date=$date");
