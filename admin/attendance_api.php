<?php
// Two-step QR attendance. "preview" only reads; "confirm" is the only action that writes.
// Both work only while the class's attendance session is open, however the code was read (camera, image or typed).
require_once __DIR__ . '/../config/auth.php';
$admin = require_role('admin', true);
require_once __DIR__ . '/../includes/attendance_session.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['success' => false, 'message' => 'POST only'], 405);
require_csrf(true);

function fail(string $m, int $code = 422, string $error = ''): void { json_out(['success' => false, 'message' => $m, 'error' => $error], $code); }
// error "session" tells the scanner page to stop: the session was paused or closed somewhere else.
function require_open(?string $state): void { if ($state !== 'open') fail(att_refusal($state), 409, 'session'); }

$action = $_POST['action'] ?? '';
$offering_id = (int)($_POST['offering_id'] ?? 0);
$date = $_POST['date'] ?? '';
$d = DateTime::createFromFormat('Y-m-d', $date);
if (!$d || $d->format('Y-m-d') !== $date) fail('Choose a valid class date.');
if ($date > date('Y-m-d')) fail('Attendance cannot be recorded for a future date.');

// Offering must exist and be active.
$st = $conn->prepare("SELECT so.offering_id, s.subject_code, s.subject_name FROM subject_offerings so
    JOIN subjects s ON s.subject_id = so.subject_id WHERE so.offering_id = ? AND so.status = 'active'");
$st->bind_param('i', $offering_id);
$st->execute();
$offering = $st->get_result()->fetch_assoc();
if (!$offering) fail('Select an active subject offering first.');
require_open(att_state($conn, $offering_id, $date));

// The signature is checked here, on every call. Nothing the browser sends is trusted.
$token = $_POST['token'] ?? '';
$student_id = qr_token_read(is_string($token) ? $token : '', $why);
if (!$student_id) fail($why === 'old'
    ? 'This is an old QR code that no longer works. Ask the student to open My QR and download their new code.'
    : 'This QR code is not recognised. It may be altered, damaged, or not an ISPSC attendance code.', 422, 'invalid_qr');

// Student must be active, and enrolled in THIS offering (and the date must not precede enrollment).
$st = $conn->prepare("SELECT s.student_id, s.student_number, s.first_name, s.middle_name, s.last_name, s.year_level, s.section,
        s.profile_picture, c.course_code, c.course_name, sse.enrollment_id, sse.enrollment_date
    FROM students s JOIN courses c ON c.course_id = s.course_id
    LEFT JOIN student_subject_enrollments sse ON sse.student_id = s.student_id AND sse.offering_id = ? AND sse.status = 'enrolled'
    WHERE s.student_id = ? AND s.status = 'active' AND s.deleted_at IS NULL");
$st->bind_param('ii', $offering_id, $student_id);
$st->execute();
$stu = $st->get_result()->fetch_assoc();
if (!$stu) fail('This student account is not active.');
if (!$stu['enrollment_id']) fail('This student is not enrolled in ' . $offering['subject_code'] . '.');
if ($date < $stu['enrollment_date']) fail('The selected date is before this student enrolled.');

$st = $conn->prepare("SELECT status FROM subject_attendance WHERE enrollment_id = ? AND date = ?");
$st->bind_param('is', $stu['enrollment_id'], $date);
$st->execute();
$existing = $st->get_result()->fetch_assoc()['status'] ?? null;

if ($action === 'preview') {
    json_out(['success' => true, 'student' => [
        'student_number' => $stu['student_number'],
        'name' => preg_replace('/\s+/', ' ', trim("{$stu['first_name']} {$stu['middle_name']} {$stu['last_name']}")),
        'course' => $stu['course_code'] . ' — ' . $stu['course_name'],
        'year_level' => (int)$stu['year_level'],
        'section' => $stu['section'],
        'photo' => photo_url($stu['profile_picture']),
        'subject' => $offering['subject_code'] . ' — ' . $offering['subject_name'],
    ], 'existing_status' => $existing, 'counts' => att_counts($conn, $date, $offering_id)[$offering_id] ?? ATT_NO_COUNTS]);
}

if ($action !== 'confirm') fail('Unknown action.', 400);

$status = $_POST['status'] ?? '';
if (!in_array($status, ['present', 'late', 'absent', 'excused'], true)) fail('Choose a status.');
if ($existing) fail("Attendance for this date is already recorded as '$existing'. Correct it on the Attendance page.", 409);

$remarks = mb_substr(trim($_POST['remarks'] ?? ''), 0, 255) ?: null;
$time_in = in_array($status, ['present', 'late'], true) ? date('H:i:s') : null;
// Check again with the session locked: a Close or Pause arriving now either waits for this record or wins first.
$conn->begin_transaction();
require_open(att_state($conn, $offering_id, $date, true));   // exiting here rolls the transaction back
try {
    // The unique key (enrollment_id, date) makes double-clicks and concurrent requests safe: only one INSERT wins.
    $st = $conn->prepare("INSERT INTO subject_attendance (enrollment_id, date, time_in, status, remarks, recorded_by) VALUES (?, ?, ?, ?, ?, ?)");
    $st->bind_param('issssi', $stu['enrollment_id'], $date, $time_in, $status, $remarks, $admin['id']);
    $st->execute();
} catch (mysqli_sql_exception $e) {
    if ($e->getCode() === 1062) fail('Attendance for this date was just recorded. If it is wrong, correct it on the Attendance page.', 409);
    throw $e;
}
$conn->commit();
json_out(['success' => true, 'status' => $status, 'message' => 'Attendance recorded.', 'counts' => att_counts($conn, $date, $offering_id)[$offering_id] ?? ATT_NO_COUNTS]);
