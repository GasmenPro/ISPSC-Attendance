<?php
// Manual per-class-date attendance: record or correct each enrolled student's status, with absence totals.
require_once __DIR__ . '/../config/auth.php';
$admin = require_role('admin');
require_once __DIR__ . '/../includes/attendance_session.php';

$offering_id = (int)($_GET['offering_id'] ?? $_POST['offering_id'] ?? 0);
$raw_date = $_POST['date'] ?? $_GET['date'] ?? date('Y-m-d');
$dt = is_string($raw_date) ? DateTime::createFromFormat('!Y-m-d', $raw_date) : false;
$date_ok = $dt && $dt->format('Y-m-d') === $raw_date && $raw_date <= date('Y-m-d');
$date = $date_ok ? $raw_date : date('Y-m-d');   // display fallback only; a POST with a bad date is rejected below

$st = $conn->prepare("SELECT so.offering_id, s.subject_code, s.subject_name, c.course_code, so.year_level, so.section
    FROM subject_offerings so JOIN subjects s ON s.subject_id = so.subject_id JOIN courses c ON c.course_id = so.course_id
    WHERE so.offering_id = ? AND so.status = 'active'");
$st->bind_param('i', $offering_id);
$st->execute();
$off = $st->get_result()->fetch_assoc();
if (!$off) { header('Location: manage_attendance.php'); exit; }

function load_roster(mysqli $conn, int $offering_id, string $date): array {
    $st = $conn->prepare("SELECT sse.enrollment_id, sse.enrollment_date, s.student_number, s.first_name, s.last_name, s.profile_picture,
            s.status AS account_status, sa.status, sa.remarks
        FROM student_subject_enrollments sse JOIN students s ON s.student_id = sse.student_id
        LEFT JOIN subject_attendance sa ON sa.enrollment_id = sse.enrollment_id AND sa.date = ?
        WHERE sse.offering_id = ? AND sse.status = 'enrolled' AND s.deleted_at IS NULL
        ORDER BY s.student_id");
    $st->bind_param('si', $date, $offering_id);
    $st->execute();
    return $st->get_result()->fetch_all(MYSQLI_ASSOC);
}

$msg = $err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$date_ok) {
    require_csrf();
    $err = 'Invalid or future class date. Nothing was saved.';
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $valid = ['present', 'late', 'absent', 'excused'];
    $roster = array_column(load_roster($conn, $offering_id, $date), null, 'enrollment_id');
    $ins = $conn->prepare("INSERT INTO subject_attendance (enrollment_id, date, time_in, status, remarks, recorded_by) VALUES (?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE status = VALUES(status), remarks = VALUES(remarks), recorded_by = VALUES(recorded_by),
        time_in = IF(VALUES(status) IN ('present', 'late'), COALESCE(time_in, VALUES(time_in)), NULL)");
    $n = 0;
    foreach ($_POST['status'] ?? [] as $eid => $status) {
        $eid = (int)$eid;
        if (!isset($roster[$eid]) || $date < $roster[$eid]['enrollment_date']) continue;   // only this offering's enrolled students
        if ($status === '') continue;   // blank = leave the record as it is (nothing is ever deleted here)
        if (!in_array($status, $valid, true)) continue;
        $remarks = mb_substr(trim($_POST['remarks'][$eid] ?? ''), 0, 255) ?: null;
        $time_in = in_array($status, ['present', 'late'], true) ? date('H:i:s') : null;
        $ins->bind_param('issssi', $eid, $date, $time_in, $status, $remarks, $admin['id']);
        $ins->execute();
        $n++;
    }
    $msg = "Saved ($n change" . ($n === 1 ? '' : 's') . ' processed).';
}

$roster = load_roster($conn, $offering_id, $date);
$totals = attendance_totals($conn, "sse.offering_id = ? AND sse.status = 'enrolled'", [$offering_id], 'i');
$state = att_state($conn, $offering_id, $date);
// Who "Close attendance" would mark absent (same rules as includes/attendance_session.php).
$missing = array_values(array_filter($roster, fn($r) => $r['status'] === null && $r['account_status'] === 'active' && $r['enrollment_date'] <= $date));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php include __DIR__ . '/../includes/ui_assets.php'; ?>
    <title>Record attendance | ISPSC Attendance</title>
</head>
<body>
<?php include 'includes/navbar.php'; include 'includes/sidebar.php'; $cls = "{$off['course_code']} {$off['year_level']}-{$off['section']}"; ?>

<main id="mainContent">
<div class="page">
    <div class="page-head">
        <div class="page-head-main">
            <ol class="crumbs"><li><a href="manage_attendance.php">Attendance</a></li><li aria-current="page"><?php echo h($off['subject_code'] . ' · ' . $cls); ?></li></ol>
            <h1 class="page-title">Record attendance</h1>
            <p class="page-sub"><?php echo h($off['subject_code'] . ' — ' . $off['subject_name']); ?> · <?php echo h($cls); ?></p>
        </div>
        <div class="page-actions">
            <a class="btn btn-outline-primary" href="scan_qr.php?offering_id=<?php echo (int)$offering_id; ?>&amp;date=<?php echo h($date); ?>"><i class="fas fa-qrcode" aria-hidden="true"></i> QR scanner</a>
            <a class="btn btn-outline-secondary" href="view_attendance.php?offering_id=<?php echo (int)$offering_id; ?>"><i class="fas fa-calendar" aria-hidden="true"></i> Monthly view</a>
        </div>
    </div>

    <?php echo flash_html(); ?>
    <?php if ($msg): ?><div class="alert alert-success" role="status"><i class="fas fa-circle-check me-2" aria-hidden="true"></i><?php echo h($msg); ?></div><?php endif; ?>
    <?php if ($err): ?><div class="alert alert-danger" role="alert"><i class="fas fa-circle-exclamation me-2" aria-hidden="true"></i><?php echo h($err); ?></div><?php endif; ?>

    <form method="get" class="panel mb-3" aria-label="Choose class date">
        <div class="panel-body">
            <div class="filter-bar">
                <div style="max-width:240px"><label for="date" class="form-label">Class date</label>
                    <input type="date" id="date" name="date" class="form-control" value="<?php echo h($date); ?>" max="<?php echo date('Y-m-d'); ?>"></div>
                <input type="hidden" name="offering_id" value="<?php echo (int)$offering_id; ?>">
                <div class="filter-go"><button class="btn btn-primary" type="submit">Show this date</button></div>
            </div>
            <p class="help mt-3 mb-0">Showing a date does not mark anyone absent. Leave “Not recorded” for days without class; only an explicit Absent counts toward absences. Present and Late save the current Philippine time (UTC+8) as the time in.</p>
        </div>
    </form>

    <?php if ($roster || $state): $day_label = date('M j, Y', strtotime($date)); ?>
    <section class="panel mb-3" aria-labelledby="h-session">
        <div class="panel-head"><h2 class="panel-title" id="h-session">Attendance session <?php echo att_state_html($state); ?></h2></div>
        <div class="panel-body">
            <?php echo att_counts_html(att_counts($conn, $date, $offering_id)[$offering_id] ?? ATT_NO_COUNTS); ?>
            <?php if ($state === 'closed'): ?>
                <p class="help mt-3 mb-0">Attendance for <?php echo h($day_label); ?> is closed and cannot be reopened or scanned. To correct someone, change their status in the list below and save.</p>
            <?php elseif ($state === null): ?>
                <p class="help mt-3">Not opened for <?php echo h($day_label); ?>. Open it to scan QR codes. You can also just record by hand below; nobody is marked absent automatically.</p>
                <?php echo att_button('open', $offering_id, $date, '<i class="fas fa-play" aria-hidden="true"></i> Open attendance'); ?>
            <?php else: ?>
                <?php if ($missing): ?>
                    <p class="mt-3">Closing marks these students <strong>Absent</strong>. Saved records are not changed. If someone is excused, set it in the list below and save first.</p>
                    <ul id="missingList" class="mb-3" style="columns:16rem;max-height:14rem;overflow:auto">
                        <?php foreach ($missing as $r): ?><li><?php echo h($r['last_name'] . ', ' . $r['first_name']); ?> <span class="help"><?php echo h($r['student_number']); ?></span></li><?php endforeach; ?>
                    </ul>
                <?php else: ?>
                    <p class="help mt-3">No active student is missing a record for <?php echo h($day_label); ?>.</p>
                <?php endif; ?>
                <div class="d-flex flex-wrap gap-2">
                    <?php if ($state === 'paused'): echo att_button('open', $offering_id, $date, '<i class="fas fa-play" aria-hidden="true"></i> Resume attendance');
                    else: ?><a class="btn btn-primary" href="scan_qr.php?offering_id=<?php echo (int)$offering_id; ?>&amp;date=<?php echo h($date); ?>"><i class="fas fa-qrcode" aria-hidden="true"></i> Continue scanning</a><?php endif; ?>
                    <?php echo att_close_button($offering_id, $date, "{$off['subject_code']} $cls", count($missing), 'record'); ?>
                </div>
                <p id="closeUnsaved" class="text-danger mt-2 mb-0" role="status" hidden>Save your changes in the list below before closing.</p>
            <?php endif; ?>
        </div>
    </section>
    <?php endif; ?>

    <form method="post" class="panel" id="rosterForm" aria-labelledby="h-roster">
        <?php echo csrf_field(); ?>
        <input type="hidden" name="offering_id" value="<?php echo (int)$offering_id; ?>">
        <input type="hidden" name="date" value="<?php echo h($date); ?>">
        <div class="panel-head">
            <h2 class="panel-title" id="h-roster">Students on <?php echo h(date('M j, Y', strtotime($date))); ?> <span class="chip"><?php echo count($roster); ?></span></h2>
            <?php if ($roster): ?><button class="btn btn-primary" type="submit"><i class="fas fa-save" aria-hidden="true"></i> Save attendance</button><?php endif; ?>
        </div>
        <?php if (!$roster): ?>
            <div class="empty">
                <i class="fas fa-user-slash" aria-hidden="true"></i>
                <h3>No students are enrolled</h3>
                <p>Enroll students in this offering before recording attendance.</p>
                <a href="enroll_student.php?offering_id=<?php echo (int)$offering_id; ?>" class="btn btn-primary btn-sm"><i class="fas fa-user-plus" aria-hidden="true"></i> Enroll students</a>
            </div>
        <?php else: ?>
        <div class="table-wrap" tabindex="0" role="region" aria-label="Students and attendance for <?php echo h($date); ?> (scrolls sideways on small screens)">
            <table class="data-table">
                <thead><tr>
                    <th scope="col">Student</th>
                    <th scope="col" style="min-width:170px">Status on <?php echo h($date); ?></th>
                    <th scope="col" style="min-width:200px">Remarks</th>
                    <th scope="col" class="num">Present</th><th scope="col" class="num">Late</th><th scope="col" class="num">Absent</th><th scope="col" class="num">Excused</th>
                </tr></thead>
                <tbody>
                <?php foreach ($roster as $r): $t = $totals[$r['enrollment_id']]; $before = $date < $r['enrollment_date'];
                    $nm = $r['last_name'] . ', ' . $r['first_name']; $eid = (int)$r['enrollment_id']; ?>
                    <tr>
                        <th scope="row" class="wrap"><div class="person"><?php echo avatar($r['profile_picture'], $nm, 36); ?><span><span class="person-name"><?php echo h($nm); ?></span><span class="person-sub d-block"><?php echo h($r['student_number']); ?></span></span></div></th>
                        <td>
                            <?php if ($before): ?><span class="help">Enrolled <?php echo h($r['enrollment_date']); ?></span><?php else: ?>
                            <label class="visually-hidden" for="st<?php echo $eid; ?>">Status for <?php echo h($nm); ?></label>
                            <select id="st<?php echo $eid; ?>" name="status[<?php echo $eid; ?>]" class="form-select">
                                <option value=""><?php echo $r['status'] === null ? 'Not recorded' : 'Keep current'; ?></option>
                                <?php foreach (['present', 'late', 'absent', 'excused'] as $o): ?>
                                    <option value="<?php echo $o; ?>" <?php echo $r['status'] === $o ? 'selected' : ''; ?>><?php echo ucfirst($o); ?></option>
                                <?php endforeach; ?>
                            </select><?php endif; ?>
                        </td>
                        <td><?php if (!$before): ?><label class="visually-hidden" for="rm<?php echo $eid; ?>">Remarks for <?php echo h($nm); ?></label><input type="text" id="rm<?php echo $eid; ?>" maxlength="255" name="remarks[<?php echo $eid; ?>]" value="<?php echo h($r['remarks']); ?>" class="form-control"><?php endif; ?></td>
                        <td class="num" data-total="present"><?php echo (int)$t['present']; ?></td>
                        <td class="num" data-total="late"><?php echo (int)$t['late']; ?></td>
                        <td class="num" data-total="absent"><strong class="<?php echo $t['absent'] ? 'text-danger' : ''; ?>"><?php echo (int)$t['absent']; ?></strong></td>
                        <td class="num" data-total="excused"><?php echo (int)$t['excused']; ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="panel-body"><button class="btn btn-primary" type="submit"><i class="fas fa-save" aria-hidden="true"></i> Save attendance</button></div>
        <?php endif; ?>
    </form>
</div>
</main>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="<?php echo h(APP_BASE); ?>/assets/js/ui.js"></script>
<script>
// An unsaved choice (say, Excused) would be lost by closing, and that student marked Absent.
var closeForm = document.getElementById('closeForm');
if (closeForm) document.getElementById('rosterForm').addEventListener('input', function () {
    closeForm.querySelector('button').disabled = true;
    document.getElementById('closeUnsaved').hidden = false;
});
</script>
</body>
</html>
