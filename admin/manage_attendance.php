<?php
require_once __DIR__ . '/../config/auth.php';
require_role('admin');
require_once __DIR__ . '/../includes/attendance_session.php';

// Check if user is logged in as admin
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    header("Location: ../index.php");
    exit();
}

require_once '../config/db.php';

// Get admin info
$admin_name = $_SESSION['fullname'] ?? 'Admin';

// Fetch all subject offerings with enrollment counts
$query = "
    SELECT 
        so.offering_id,
        s.subject_code,
        s.subject_name,
        s.units,
        c.course_code,
        c.course_name,
        so.year_level,
        so.section,
        so.semester,
        so.school_year,
        so.schedule,
        so.room,
        COUNT(DISTINCT sse.student_id) as enrolled_count
    FROM subject_offerings so
    INNER JOIN subjects s ON so.subject_id = s.subject_id
    INNER JOIN courses c ON so.course_id = c.course_id
    LEFT JOIN student_subject_enrollments sse ON so.offering_id = sse.offering_id AND sse.status = 'enrolled'
    WHERE so.status = 'active'
    GROUP BY so.offering_id
    ORDER BY s.subject_code, c.course_code, so.year_level, so.section
";

// Filters: subject / course / year / section. The class date picks which attendance session each card shows.
$raw = $_GET['date'] ?? '';
$dt = is_string($raw) ? DateTime::createFromFormat('!Y-m-d', $raw) : false;
$date = $dt && $dt->format('Y-m-d') === $raw && $raw <= date('Y-m-d') ? $raw : date('Y-m-d');
$states = att_states($conn, $date);
$counts = att_counts($conn, $date);
$day_label = date('M j, Y', strtotime($date));
$f = ['subject_id' => (int)($_GET['subject_id'] ?? 0), 'course_id' => (int)($_GET['course_id'] ?? 0),
      'year_level' => (int)($_GET['year_level'] ?? 0), 'section' => trim($_GET['section'] ?? '')];
$cond = ''; $params = []; $types = '';
foreach (['subject_id' => 'so.subject_id', 'course_id' => 'so.course_id', 'year_level' => 'so.year_level', 'section' => 'so.section'] as $k => $col) {
    if ($f[$k] !== 0 && $f[$k] !== '') { $cond .= " AND $col = ?"; $params[] = $f[$k]; $types .= is_int($f[$k]) ? 'i' : 's'; }
}
$query = str_replace("WHERE so.status = 'active'", "WHERE so.status = 'active'$cond", $query);
$stmt = $conn->prepare($query);
if ($params) $stmt->bind_param($types, ...$params);
$stmt->execute();
$result = $stmt->get_result();
$subject_opts = $conn->query("SELECT subject_id, subject_code FROM subjects ORDER BY subject_code")->fetch_all(MYSQLI_ASSOC);
$course_opts = $conn->query("SELECT course_id, course_code FROM courses ORDER BY course_code")->fetch_all(MYSQLI_ASSOC);
$section_opts = $conn->query("SELECT DISTINCT section FROM subject_offerings ORDER BY section")->fetch_all(MYSQLI_ASSOC);
$offerings = [];

while ($row = $result->fetch_assoc()) {
    $offerings[] = $row;
}

// Get total offerings count
$total_offerings = count($offerings);

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php include __DIR__ . '/../includes/ui_assets.php'; ?>
    <title>Attendance | ISPSC Attendance</title>
</head>
<body>
<?php include 'includes/navbar.php'; include 'includes/sidebar.php'; $filtered = ($f['subject_id'] || $f['course_id'] || $f['year_level'] || $f['section'] !== ''); ?>

<main id="mainContent">
<div class="page">
    <div class="page-head">
        <div class="page-head-main">
            <h1 class="page-title">Attendance</h1>
            <p class="page-sub">Press Open attendance to scan a class’s QR codes. Pause whenever you like and resume later; Close when everyone is in, to mark the rest absent. To use another date, choose it and press Apply.</p>
        </div>
        <div class="page-actions">
            <a href="scan_qr.php" class="btn btn-primary"><i class="fas fa-qrcode" aria-hidden="true"></i> Scan QR</a>
        </div>
    </div>

    <?php echo flash_html(); ?>

    <form method="get" class="panel mb-3" aria-label="Filter classes">
        <div class="panel-body">
            <div class="filter-bar">
                <div><label for="f_subject" class="form-label">Subject</label>
                    <select id="f_subject" name="subject_id" class="form-select"><option value="0">All subjects</option>
                        <?php foreach ($subject_opts as $o): ?><option value="<?php echo (int)$o['subject_id']; ?>" <?php echo $f['subject_id'] == $o['subject_id'] ? 'selected' : ''; ?>><?php echo h($o['subject_code']); ?></option><?php endforeach; ?>
                    </select></div>
                <div><label for="f_course" class="form-label">Course</label>
                    <select id="f_course" name="course_id" class="form-select"><option value="0">All courses</option>
                        <?php foreach ($course_opts as $o): ?><option value="<?php echo (int)$o['course_id']; ?>" <?php echo $f['course_id'] == $o['course_id'] ? 'selected' : ''; ?>><?php echo h($o['course_code']); ?></option><?php endforeach; ?>
                    </select></div>
                <div><label for="f_year" class="form-label">Year</label>
                    <select id="f_year" name="year_level" class="form-select"><option value="0">All years</option>
                        <?php for ($i = 1; $i <= 4; $i++): ?><option value="<?php echo $i; ?>" <?php echo $f['year_level'] == $i ? 'selected' : ''; ?>>Year <?php echo $i; ?></option><?php endfor; ?>
                    </select></div>
                <div><label for="f_section" class="form-label">Section</label>
                    <select id="f_section" name="section" class="form-select"><option value="">All sections</option>
                        <?php foreach ($section_opts as $o): ?><option value="<?php echo h($o['section']); ?>" <?php echo $f['section'] === $o['section'] ? 'selected' : ''; ?>><?php echo h($o['section']); ?></option><?php endforeach; ?>
                    </select></div>
                <div><label for="f_date" class="form-label">Class date</label>
                    <input type="date" id="f_date" name="date" class="form-control" value="<?php echo h($date); ?>" max="<?php echo date('Y-m-d'); ?>"></div>
                <div class="filter-go d-flex gap-2">
                    <button class="btn btn-primary" type="submit"><i class="fas fa-filter" aria-hidden="true"></i> Apply</button>
                    <?php if ($filtered): ?><a href="manage_attendance.php" class="btn btn-outline-secondary">Clear</a><?php endif; ?>
                </div>
            </div>
        </div>
    </form>

    <?php if (!$offerings): ?>
        <div class="panel"><div class="empty">
            <i class="fas fa-book-open" aria-hidden="true"></i>
            <?php if ($filtered): ?>
                <h2>No classes match these filters</h2><p>Try a different subject, course or section.</p>
                <a href="manage_attendance.php" class="btn btn-outline-secondary btn-sm">Clear filters</a>
            <?php else: ?>
                <h2>No active offerings yet</h2><p>Attendance is taken per class. Create a subject offering first.</p>
                <a href="add_offering.php" class="btn btn-primary btn-sm"><i class="fas fa-plus" aria-hidden="true"></i> Add offering</a>
            <?php endif; ?>
        </div></div>
    <?php else: ?>
        <p class="help mb-2" role="status"><?php echo $total_offerings; ?> active class<?php echo $total_offerings === 1 ? '' : 'es'; ?></p>
        <div class="card-grid">
            <?php foreach ($offerings as $o): $cls = $o['subject_code'] . ' ' . $o['course_code'] . ' ' . $o['year_level'] . '-' . $o['section'];
                $id = (int)$o['offering_id']; $state = $states[$id] ?? null; $for = '<span class="visually-hidden"> for ' . h($cls) . '</span>'; ?>
                <article class="item">
                    <h2 class="item-code"><?php echo h($o['subject_code']); ?> <span class="chip"><?php echo (int)$o['units']; ?> units</span></h2>
                    <div class="item-name"><?php echo h($o['subject_name']); ?></div>
                    <ul class="item-meta">
                        <li><i class="fas fa-graduation-cap" aria-hidden="true"></i><span><?php echo h($o['course_code']); ?> · Year <?php echo (int)$o['year_level']; ?> · Section <?php echo h($o['section']); ?></span></li>
                        <li><i class="fas fa-calendar" aria-hidden="true"></i><span><?php echo h($o['semester']); ?> semester, <?php echo h($o['school_year']); ?></span></li>
                        <?php if ($o['schedule']): ?><li><i class="fas fa-clock" aria-hidden="true"></i><span><?php echo h($o['schedule']); ?></span></li><?php endif; ?>
                        <?php if ($o['room']): ?><li><i class="fas fa-door-open" aria-hidden="true"></i><span><?php echo h($o['room']); ?></span></li><?php endif; ?>
                        <li><i class="fas fa-user" aria-hidden="true"></i><span><?php echo (int)$o['enrolled_count']; ?> enrolled student<?php echo $o['enrolled_count'] == 1 ? '' : 's'; ?></span></li>
                    </ul>
                    <div class="mt-2 pt-2 border-top">
                        <div class="d-flex flex-wrap justify-content-between gap-2 mb-2"><span class="help"><?php echo h($day_label); ?></span><?php echo att_state_html($state); ?></div>
                        <?php echo att_counts_html($counts[$id] ?? ATT_NO_COUNTS); ?>
                    </div>
                    <div class="d-grid mt-auto pt-2">
                        <?php if ($state === 'open'): ?>
                            <a class="btn btn-primary btn-sm" href="scan_qr.php?offering_id=<?php echo $id; ?>&amp;date=<?php echo h($date); ?>"><i class="fas fa-qrcode" aria-hidden="true"></i> Continue scanning<?php echo $for; ?></a>
                        <?php elseif ($state !== 'closed'):
                            echo att_button('open', $id, $date, '<i class="fas fa-play" aria-hidden="true"></i> ' . ($state === 'paused' ? 'Resume attendance' : 'Open attendance') . $for, 'btn btn-primary btn-sm w-100');
                        else: ?>
                            <p class="help mb-0">Closed. Use Record to correct a status.</p>
                        <?php endif; ?>
                    </div>
                    <div class="item-actions">
                        <a class="btn btn-outline-secondary btn-sm" href="record_attendance.php?offering_id=<?php echo (int)$o['offering_id']; ?>&amp;date=<?php echo h($date); ?>"><i class="fas fa-pen" aria-hidden="true"></i> Record<span class="visually-hidden"> attendance for <?php echo h($cls); ?></span></a>
                        <a class="btn btn-outline-secondary btn-sm" href="view_attendance.php?offering_id=<?php echo (int)$o['offering_id']; ?>"><i class="fas fa-eye" aria-hidden="true"></i> View<span class="visually-hidden"> attendance for <?php echo h($cls); ?></span></a>
                        <a class="btn btn-outline-secondary btn-sm" href="attendance_report.php?offering_id=<?php echo (int)$o['offering_id']; ?>"><i class="fas fa-chart-column" aria-hidden="true"></i> Report<span class="visually-hidden"> of late and absent students for <?php echo h($cls); ?></span></a>
                        <a class="btn btn-outline-secondary btn-sm" href="view_attendance.php?offering_id=<?php echo (int)$o['offering_id']; ?>&amp;export=1"><i class="fas fa-file-csv" aria-hidden="true"></i> Month CSV<span class="visually-hidden"> calendar for <?php echo h($cls); ?></span></a>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>
</main>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
