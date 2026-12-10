<?php
// Attendance session: one per class (offering) and Philippine class date.  open <-> paused -> closed. Closed is final.
// QR scanning needs an open session. A date without one (every date from before sessions) stays viewable and editable by hand.
require_once __DIR__ . '/../config/auth.php';

if (!$conn->query("SHOW TABLES LIKE 'attendance_sessions'")->num_rows) {
    http_response_code(503);
    exit('Attendance needs a one-time database update. Back up the database, then run: php config/migrate.php');
}

const ATT_NO_COUNTS = ['present' => 0, 'late' => 0, 'absent' => 0, 'excused' => 0, 'missing' => 0];

// 'open', 'paused', 'closed' or null. $lock holds the session until the transaction ends, so a scan and a Close never overlap.
function att_state(mysqli $conn, int $offering_id, string $date, bool $lock = false): ?string {
    $st = $conn->prepare("SELECT status FROM attendance_sessions WHERE offering_id = ? AND date = ?" . ($lock ? ' FOR UPDATE' : ''));
    $st->bind_param('is', $offering_id, $date);
    $st->execute();
    return $st->get_result()->fetch_row()[0] ?? null;
}

// [offering_id => state] for one date.
function att_states(mysqli $conn, string $date): array {
    $st = $conn->prepare("SELECT offering_id, status FROM attendance_sessions WHERE date = ?");
    $st->bind_param('s', $date);
    $st->execute();
    return array_column($st->get_result()->fetch_all(MYSQLI_ASSOC), 'status', 'offering_id');
}

// [offering_id => counts] for one date. "missing" is exactly who Close would mark absent.
function att_counts(mysqli $conn, string $date, int $offering_id = 0): array {
    $st = $conn->prepare("SELECT sse.offering_id,
            COALESCE(SUM(sa.status = 'present'), 0) present, COALESCE(SUM(sa.status = 'late'), 0) late,
            COALESCE(SUM(sa.status = 'absent'), 0) absent, COALESCE(SUM(sa.status = 'excused'), 0) excused,
            COALESCE(SUM(sa.attendance_id IS NULL AND s.status = 'active' AND sse.enrollment_date <= ?), 0) missing
        FROM student_subject_enrollments sse JOIN students s ON s.student_id = sse.student_id
        LEFT JOIN subject_attendance sa ON sa.enrollment_id = sse.enrollment_id AND sa.date = ?
        WHERE sse.status = 'enrolled' AND s.deleted_at IS NULL AND (? = 0 OR sse.offering_id = ?)
        GROUP BY sse.offering_id");
    $st->bind_param('ssii', $date, $date, $offering_id, $offering_id);
    $st->execute();
    $out = [];
    foreach ($st->get_result() as $r) $out[$r['offering_id']] = array_map('intval', array_intersect_key($r, ATT_NO_COUNTS));
    return $out;
}

// Why a QR code cannot be taken when the session is not open.
function att_refusal(?string $state): string {
    return match ($state) {
        'paused' => 'Attendance is paused. Resume it before scanning.',
        'closed' => 'Attendance is closed for this class date. To change a status, correct it on the Attendance page.',
        default => 'Attendance is not open for this class date. Open it from the Attendance page first.',
    };
}

// Runs "open" (which also resumes), "pause" or "close". The caller has checked the admin, CSRF, offering and date.
// Returns [succeeded, message].
function att_apply(mysqli $conn, string $action, int $offering_id, string $date, int $admin_id): array {
    $day = date('M j, Y', strtotime($date));
    $run = function (string $sql) use ($conn, $offering_id, $date) {
        $st = $conn->prepare($sql);
        $st->bind_param('is', $offering_id, $date);
        $st->execute();
    };

    if ($action === 'open') {
        // The offering stays locked until the session is saved, so it cannot be deactivated in between.
        $conn->begin_transaction();
        $st = $conn->prepare("SELECT 1 FROM subject_offerings WHERE offering_id = ? AND status = 'active' LOCK IN SHARE MODE");
        $st->bind_param('i', $offering_id);
        $st->execute();
        if (!$st->get_result()->num_rows) {
            $conn->rollback();
            return [false, 'Select an active subject offering first. Nothing was changed.'];
        }
        $run("INSERT INTO attendance_sessions (offering_id, date) VALUES (?, ?)
            ON DUPLICATE KEY UPDATE status = IF(status = 'closed', status, 'open')");
        $conn->commit();
        return att_state($conn, $offering_id, $date) === 'open'
            ? [true, "Attendance is open for $day."]
            : [false, "Attendance for $day is closed and cannot be reopened. You can still correct statuses by hand."];
    }
    if ($action === 'pause') {
        $run("UPDATE attendance_sessions SET status = 'paused' WHERE offering_id = ? AND date = ? AND status = 'open'");
        return att_state($conn, $offering_id, $date) === 'paused'
            ? [true, 'Attendance paused. Nobody was marked absent.']
            : [false, 'Only open attendance can be paused. Nothing changed.'];
    }
    if ($action !== 'close') return [false, 'Unknown action. Nothing changed.'];

    $conn->begin_transaction();
    $state = att_state($conn, $offering_id, $date, true);
    if ($state !== 'open' && $state !== 'paused') {
        $conn->rollback();
        return $state === 'closed' ? [true, "Attendance for $day was already closed. Nothing changed."]
                                   : [false, "Attendance for $day was never opened. Nothing changed."];
    }
    // Anyone who already has a record for the date (scanned, or typed in by hand a moment ago) hits the
    // (enrollment_id, date) unique key and is left exactly as they are.
    $st = $conn->prepare("INSERT INTO subject_attendance (enrollment_id, date, time_in, status, remarks, recorded_by)
        SELECT sse.enrollment_id, ?, NULL, 'absent', NULL, ?
        FROM student_subject_enrollments sse JOIN students s ON s.student_id = sse.student_id
        WHERE sse.offering_id = ? AND sse.status = 'enrolled' AND sse.enrollment_date <= ?
            AND s.status = 'active' AND s.deleted_at IS NULL
        ON DUPLICATE KEY UPDATE enrollment_id = subject_attendance.enrollment_id");
    $st->bind_param('siis', $date, $admin_id, $offering_id, $date);
    $st->execute();
    $n = $st->affected_rows;
    $run("UPDATE attendance_sessions SET status = 'closed', closed_at = NOW() WHERE offering_id = ? AND date = ?");
    $conn->commit();
    return [true, "Attendance closed for $day. $n student" . ($n === 1 ? '' : 's') . ' marked Absent.'];
}

/* ---------- Shared bits of page ---------- */
function att_state_html(?string $state): string {
    [$label, $class] = ['open' => ['Open', 'status-active'], 'paused' => ['Paused', 'status-warning'], 'closed' => ['Closed', 'status-completed']][$state] ?? ['Not opened', 'status-none'];
    return '<span class="status ' . $class . '" data-att-state="' . h($state ?? 'none') . '">' . $label . '</span>';
}

function att_counts_html(array $counts): string {
    $out = '';
    foreach (['present' => 'Present', 'late' => 'Late', 'absent' => 'Absent', 'excused' => 'Excused', 'missing' => 'Not recorded'] as $k => $label) {
        $out .= '<span class="chip">' . $label . ' <strong data-count="' . $k . '">' . (int)$counts[$k] . '</strong></span>';
    }
    return '<div class="d-flex flex-wrap gap-2">' . $out . '</div>';
}

// A one-button form posting a session action. $label and $attrs are HTML written by the caller.
function att_button(string $action, int $offering_id, string $date, string $label, string $class = 'btn btn-primary', string $attrs = '', string $back = ''): string {
    return '<form method="post" action="attendance_session.php"' . $attrs . '>' . csrf_field()
        . '<input type="hidden" name="action" value="' . h($action) . '">'
        . '<input type="hidden" name="offering_id" value="' . $offering_id . '">'
        . '<input type="hidden" name="date" value="' . h($date) . '">'
        . ($back ? '<input type="hidden" name="back" value="' . h($back) . '">' : '')
        . '<button type="submit" class="' . $class . '">' . $label . '</button></form>';
}

// Close always asks first (assets/js/ui.js). {n} is kept in data-template so the scanner can refresh the number.
function att_close_button(int $offering_id, string $date, string $class_name, int $missing, string $back = ''): string {
    $ask = "Close attendance for $class_name on " . date('M j, Y', strtotime($date))
        . '? Students without a record ({n} now) will be marked Absent, so only close if class was held. Closed attendance cannot be reopened or scanned again.';
    return att_button('close', $offering_id, $date, '<i class="fas fa-flag-checkered" aria-hidden="true"></i> Close attendance', 'btn btn-outline-primary',
        ' id="closeForm" data-confirm="' . h(str_replace('{n}', (string)$missing, $ask)) . '" data-template="' . h($ask) . '" data-confirm-label="Close attendance"', $back);
}
