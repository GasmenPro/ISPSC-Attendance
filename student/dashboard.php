<?php
require_once __DIR__ . '/../config/auth.php';
require_role('student');
$sid = (int)$_SESSION['user_id'];

// Only this student's own enrollments (id comes from the session, never from the request).
$st = $conn->prepare("SELECT sse.enrollment_id, sse.enrollment_date, s.subject_code, s.subject_name,
        so.schedule, so.room, so.semester, so.school_year
    FROM student_subject_enrollments sse
    JOIN subject_offerings so ON so.offering_id = sse.offering_id
    JOIN subjects s ON s.subject_id = so.subject_id
    WHERE sse.student_id = ? AND sse.status = 'enrolled'
    ORDER BY s.subject_code");
$st->bind_param('i', $sid);
$st->execute();
$subjects = $st->get_result()->fetch_all(MYSQLI_ASSOC);

$totals = attendance_totals($conn, "sse.student_id = ? AND sse.status = 'enrolled'", [$sid], 'i');

$hist = $conn->prepare("SELECT sa.date, sa.status, sa.time_in, sa.remarks
    FROM subject_attendance sa JOIN student_subject_enrollments sse ON sse.enrollment_id = sa.enrollment_id
    WHERE sa.enrollment_id = ? AND sa.date >= sse.enrollment_date AND sa.date <= CURDATE() ORDER BY sa.date DESC");

$sum = ['present' => 0, 'late' => 0, 'absent' => 0, 'excused' => 0];
foreach ($totals as $t) foreach ($sum as $k => $_) $sum[$k] += $t[$k];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php include __DIR__ . '/../includes/ui_assets.php'; ?>
    <title>My attendance | ISPSC Attendance</title>
</head>
<body>
<?php include 'includes/navbar.php'; ?>
<main class="stu-main" id="main">
    <div class="page-head">
        <div class="page-head-main">
            <h1 class="page-title">My attendance</h1>
            <p class="page-sub"><?php echo h($nav_user['fullname'] ?? ''); ?> · <?php echo h($nav_user['student_number'] ?? ''); ?></p>
            <p class="help mb-0">Times shown in Philippine time (UTC+8).</p>
        </div>
        <div class="page-actions">
            <a href="student_qr.php" class="btn btn-primary"><i class="fas fa-qrcode" aria-hidden="true"></i> Show my QR</a>
        </div>
    </div>

    <?php echo flash_html(); ?>

    <section aria-labelledby="h-sum">
        <h2 id="h-sum" class="visually-hidden">Totals across all subjects</h2>
        <div class="stat-grid">
            <div class="stat"><div class="stat-value"><?php echo count($subjects); ?></div><div class="stat-label">Subjects</div></div>
            <div class="stat is-ok"><div class="stat-value"><?php echo $sum['present']; ?></div><div class="stat-label">Present</div></div>
            <div class="stat is-warn"><div class="stat-value"><?php echo $sum['late']; ?></div><div class="stat-label">Late</div></div>
            <div class="stat is-bad"><div class="stat-value"><?php echo $sum['absent']; ?></div><div class="stat-label">Absent</div></div>
            <div class="stat is-info"><div class="stat-value"><?php echo $sum['excused']; ?></div><div class="stat-label">Excused</div></div>
        </div>
    </section>

    <?php if (!$subjects): ?>
        <div class="panel"><div class="empty">
            <i class="fas fa-book-open" aria-hidden="true"></i>
            <h2>You are not enrolled in any subject yet</h2>
            <p>Ask your administrator to enroll you. Your attendance will appear here once you are.</p>
        </div></div>
    <?php endif; ?>

    <?php foreach ($subjects as $sub):
        $t = $totals[$sub['enrollment_id']];
        $hist->bind_param('i', $sub['enrollment_id']);
        $hist->execute();
        $rows = $hist->get_result()->fetch_all(MYSQLI_ASSOC); ?>
        <section class="panel subject-block" aria-labelledby="sub<?php echo (int)$sub['enrollment_id']; ?>">
            <div class="panel-head">
                <div class="minw-0">
                    <h2 class="panel-title text-break-any" id="sub<?php echo (int)$sub['enrollment_id']; ?>"><?php echo h($sub['subject_code']); ?> — <?php echo h($sub['subject_name']); ?></h2>
                    <?php if ($sub['schedule'] || $sub['room']): ?><div class="help"><?php echo h($sub['schedule']); ?><?php echo $sub['schedule'] && $sub['room'] ? ' · ' : ''; ?><?php echo h($sub['room']); ?></div><?php endif; ?>
                </div>
                <div class="subject-totals" aria-label="Totals for this subject">
                    <span class="status status-present">Present <?php echo (int)$t['present']; ?></span>
                    <span class="status status-late">Late <?php echo (int)$t['late']; ?></span>
                    <span class="status status-absent">Absent <?php echo (int)$t['absent']; ?></span>
                    <span class="status status-excused">Excused <?php echo (int)$t['excused']; ?></span>
                </div>
            </div>
            <?php if ($rows): ?>
                <div class="table-wrap" tabindex="0" role="region" aria-label="Attendance history for <?php echo h($sub['subject_code']); ?> (scrolls sideways on small screens)">
                    <table class="data-table">
                        <thead><tr><th scope="col">Date</th><th scope="col">Status</th><th scope="col">Time in</th><th scope="col">Remarks</th></tr></thead>
                        <tbody>
                        <?php foreach ($rows as $r): ?>
                            <tr>
                                <td><?php echo h(date('M d, Y', strtotime($r['date']))); ?></td>
                                <td><span class="status status-<?php echo h($r['status']); ?>"><?php echo h(ucfirst($r['status'])); ?></span></td>
                                <td><?php echo $r['time_in'] ? h(date('h:i A', strtotime($r['time_in']))) : '—'; ?></td>
                                <td class="wrap"><?php echo h($r['remarks']); ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <div class="panel-body help">No attendance has been recorded for this subject yet.</div>
            <?php endif; ?>
        </section>
    <?php endforeach; ?>
</main>
<?php include 'includes/sidebar.php'; ?>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
