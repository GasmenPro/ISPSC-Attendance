<?php
require_once __DIR__ . '/../config/auth.php';
require_role('admin');
include "../config/db.php";

// Dashboard figures come straight from the database
$one = fn(string $sql) => (int)$conn->query($sql)->fetch_row()[0];
$stats = [
    ['Students', $one("SELECT COUNT(*) FROM students WHERE deleted_at IS NULL AND status = 'active'"), 'fa-user-graduate'],
    ['Subjects', $one("SELECT COUNT(*) FROM subjects"), 'fa-book'],
    ['Active offerings', $one("SELECT COUNT(*) FROM subject_offerings WHERE status = 'active'"), 'fa-clipboard-list'],
    ['Active enrollments', $one("SELECT COUNT(*) FROM student_subject_enrollments WHERE status = 'enrolled'"), 'fa-user-check'],
];
$today = ['present' => 0, 'late' => 0, 'absent' => 0, 'excused' => 0];
foreach ($conn->query("SELECT status, COUNT(*) n FROM subject_attendance WHERE date = CURDATE() GROUP BY status") as $r) $today[$r['status']] = (int)$r['n'];

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php include __DIR__ . '/../includes/ui_assets.php'; ?>
    <title>Dashboard | ISPSC Attendance</title>
</head>
<body>
<?php include 'includes/navbar.php'; include 'includes/sidebar.php'; ?>

<main id="mainContent">
<div class="page">
    <div class="page-head">
        <div class="page-head-main">
            <h1 class="page-title">Dashboard</h1>
            <p class="page-sub">Welcome back, <?php echo h($admin_name); ?>. <?php echo date('l, F j, Y'); ?>.</p>
        </div>
        <div class="page-actions">
            <a href="scan_qr.php" class="btn btn-primary"><i class="fas fa-qrcode" aria-hidden="true"></i> Scan QR</a>
            <a href="manage_attendance.php" class="btn btn-outline-secondary"><i class="fas fa-calendar-check" aria-hidden="true"></i> Attendance</a>
        </div>
    </div>

    <section aria-labelledby="h-totals">
        <h2 id="h-totals" class="visually-hidden">Totals</h2>
        <div class="stat-grid">
            <?php foreach ($stats as [$label, $n, $icon]): ?>
                <div class="stat" data-stat="<?php echo h(strtolower(str_replace(' ', '-', $label))); ?>">
                    <div class="stat-value"><?php echo $n; ?></div>
                    <div class="stat-label"><?php echo h($label); ?></div>
                </div>
            <?php endforeach; ?>
        </div>
    </section>

    <section class="panel" aria-labelledby="h-today">
        <div class="panel-head">
            <h2 class="panel-title" id="h-today">Attendance recorded today</h2>
            <span class="help"><?php echo date('M j, Y'); ?></span>
        </div>
        <div class="panel-body">
            <?php if (array_sum($today) === 0): ?>
                <div class="empty" style="padding:1rem">
                    <i class="fas fa-calendar-day" aria-hidden="true"></i>
                    <h3>Nothing recorded yet today</h3>
                    <p>Open the QR scanner at the start of class, or record attendance by hand.</p>
                    <a href="scan_qr.php" class="btn btn-primary btn-sm"><i class="fas fa-qrcode" aria-hidden="true"></i> Open scanner</a>
                </div>
            <?php else: ?>
                <div class="stat-grid mb-0">
                    <div class="stat is-ok"><div class="stat-value"><?php echo $today['present']; ?></div><div class="stat-label"><span class="status status-present">Present</span></div></div>
                    <div class="stat is-warn"><div class="stat-value"><?php echo $today['late']; ?></div><div class="stat-label"><span class="status status-late">Late</span></div></div>
                    <div class="stat is-bad"><div class="stat-value"><?php echo $today['absent']; ?></div><div class="stat-label"><span class="status status-absent">Absent</span></div></div>
                    <div class="stat is-info"><div class="stat-value"><?php echo $today['excused']; ?></div><div class="stat-label"><span class="status status-excused">Excused</span></div></div>
                </div>
            <?php endif; ?>
        </div>
    </section>
</div>
</main>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
