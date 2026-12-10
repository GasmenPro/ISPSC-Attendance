<?php
require_once __DIR__ . '/../config/auth.php';
require_role('admin');

// Check if user is logged in as admin
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    header("Location: ../index.php");
    exit();
}

require_once '../config/db.php';

// Get parameters
$offering_id = filter_var($_GET['offering_id'] ?? null, FILTER_VALIDATE_INT) ?: 0;
$export = ($_GET['export'] ?? '') === '1';

// Month and Year selectors; anything out of range or malformed falls back to the current month.
$int_in = fn($v, int $min, int $max, int $default) => filter_var($v, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]) ?: $default;
$month = $int_in($_GET['month'] ?? null, 1, 12, (int)date('n'));
$year = $int_in($_GET['year'] ?? null, 2000, 2100, (int)date('Y'));

// Validate offering_id
if (!$offering_id) {
    header("Location: manage_attendance.php");
    exit();
}

// Get offering details with subject and course info
$offering_query = "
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
        so.room
    FROM subject_offerings so
    INNER JOIN subjects s ON so.subject_id = s.subject_id
    INNER JOIN courses c ON so.course_id = c.course_id
    WHERE so.offering_id = ? AND so.status = 'active'
";

$offering_stmt = $conn->prepare($offering_query);
$offering_stmt->bind_param("i", $offering_id);
$offering_stmt->execute();
$offering_result = $offering_stmt->get_result();
$offering_data = $offering_result->fetch_assoc();
$offering_stmt->close();

if (!$offering_data) {
    header("Location: manage_attendance.php");
    exit();
}

// Get enrolled students for this offering
$students_query = "
    SELECT 
        s.student_id,
        s.student_number,
        s.first_name,
        s.middle_name,
        s.last_name,
        s.email,
        sse.enrollment_id,
        sse.enrollment_date,
        sse.status as enrollment_status
    FROM student_subject_enrollments sse
    INNER JOIN students s ON sse.student_id = s.student_id
    WHERE sse.offering_id = ? AND sse.status = 'enrolled'
    ORDER BY s.student_id
";

$students_stmt = $conn->prepare($students_query);
$students_stmt->bind_param("i", $offering_id);
$students_stmt->execute();
$students_result = $students_stmt->get_result();
$students = [];
while ($row = $students_result->fetch_assoc()) {
    $students[] = $row;
}
$students_stmt->close();

// Get attendance records for this offering and month
$attendance_query = "
    SELECT 
        sa.enrollment_id,
        sa.date,
        sa.status,
        sa.time_in,
        sa.remarks
    FROM subject_attendance sa
    INNER JOIN student_subject_enrollments sse ON sa.enrollment_id = sse.enrollment_id
    WHERE sse.offering_id = ?
    AND MONTH(sa.date) = ?
    AND YEAR(sa.date) = ?
    ORDER BY sa.date, sa.enrollment_id
";

$attendance_stmt = $conn->prepare($attendance_query);
$attendance_stmt->bind_param("iii", $offering_id, $month, $year);
$attendance_stmt->execute();
$attendance_result = $attendance_stmt->get_result();

$attendance_data = [];
while ($row = $attendance_result->fetch_assoc()) {
    $enrollment_id = $row['enrollment_id'];
    $date = date('j', strtotime($row['date']));
    if (!isset($attendance_data[$enrollment_id])) {
        $attendance_data[$enrollment_id] = [];
    }
    $attendance_data[$enrollment_id][$date] = [
        'status' => $row['status'],
        'time_in' => $row['time_in'],
        'remarks' => $row['remarks']
    ];
}
$attendance_stmt->close();

// Per-student totals use the same rules as record_attendance.php and the student dashboard: days before the
// student enrolled and future days never count. "Term" = every counted day for this class; "month" = the month shown.
$term = attendance_totals($conn, "sse.offering_id = ? AND sse.status = 'enrolled'", [$offering_id], 'i');
$today_ymd = date('Y-m-d');
$enr_date = array_column($students, 'enrollment_date', 'enrollment_id');
$tally = function (int $eid, string $status) use ($attendance_data, $term, $enr_date, $today_ymd, $year, $month): array {
    $m = 0;
    foreach ($attendance_data[$eid] ?? [] as $day => $d) {
        $ymd = sprintf('%04d-%02d-%02d', $year, $month, $day);
        if ($d['status'] === $status && $ymd >= ($enr_date[$eid] ?? '0000-00-00') && $ymd <= $today_ymd) $m++;
    }
    return [$m, (int)($term[$eid][$status] ?? 0)];
};
$class_late_m = $class_absent_m = 0;
foreach ($students as $st) {
    $class_late_m += $tally((int)$st['enrollment_id'], 'late')[0];
    $class_absent_m += $tally((int)$st['enrollment_id'], 'absent')[0];
}

// Days in month
$days_in_month = cal_days_in_month(CAL_GREGORIAN, $month, $year);

// Section title for breadcrumb
$section_title = $offering_data['subject_code'] . ' - ' . $offering_data['subject_name'] . ' (' . $offering_data['course_code'] . ' ' . $offering_data['year_level'] . '-' . $offering_data['section'] . ')';

// Previous and Next Month
$prev_month = $month - 1;
$prev_year = $year;
if ($prev_month < 1) {
    $prev_month = 12;
    $prev_year = $year - 1;
}

$next_month = $month + 1;
$next_year = $year;
if ($next_month > 12) {
    $next_month = 1;
    $next_year = $year + 1;
}

// Month names
$month_names = [
    1 => 'January', 2 => 'February', 3 => 'March', 4 => 'April',
    5 => 'May', 6 => 'June', 7 => 'July', 8 => 'August',
    9 => 'September', 10 => 'October', 11 => 'November', 12 => 'December'
];

// If export is requested
if ($export) {
    exportAttendanceCSV($students, $attendance_data, $days_in_month, $month, $year, $section_title, $month_names[$month], $offering_data, $tally);
    exit();
}

function exportAttendanceCSV($students, $attendance_data, $days_in_month, $month, $year, $section_title, $month_name, $offering_data, $tally) {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9_-]+/', '_', 'Calendar_' . $offering_data['subject_code'] . '_' . $offering_data['course_code'] . '_' . $month_name . '_' . $year) . '.csv"');
    
    $output = fopen('php://output', 'w');
    fwrite($output, "\xEF\xBB\xBF");   // so Excel reads accented names correctly
    // Excel runs a cell that starts like a formula; the leading apostrophe keeps it as text.
    $text = fn($v) => preg_match('/^[=+\-@\t\r]/', (string)$v) ? "'" . $v : (string)$v;
    
    // Title row
    fputcsv($output, ['Attendance Report']);
    fputcsv($output, ['Subject:', $text($offering_data['subject_code'] . ' - ' . $offering_data['subject_name'])]);
    fputcsv($output, ['Course:', $text($offering_data['course_code'] . ' - ' . $offering_data['course_name'])]);
    fputcsv($output, ['Year & Section:', $offering_data['year_level'] . '-' . $offering_data['section']]);
    fputcsv($output, ['Semester:', $offering_data['semester'] . ' Semester, ' . $offering_data['school_year']]);
    fputcsv($output, ['Month:', $month_name . ' ' . $year]);
    fputcsv($output, []);
    
    // Headers
    $headers = ['Student Name', 'Student Number'];
    for ($day = 1; $day <= $days_in_month; $day++) {
        $headers[] = $day;
    }
    array_push($headers, 'Late (month)', 'Absent (month)', 'Late (term)', 'Absent (term)');
    fputcsv($output, $headers);
    
    // Data rows
    foreach ($students as $student) {
        $full_name = $student['first_name'];
        if ($student['middle_name']) {
            $full_name .= ' ' . mb_substr($student['middle_name'], 0, 1) . '.';
        }
        $full_name .= ' ' . $student['last_name'];
        
        $row = [$text($full_name), $text($student['student_number'])];
        for ($day = 1; $day <= $days_in_month; $day++) {
            $status = '';
            if (isset($attendance_data[$student['enrollment_id']][$day])) {
                $status = $attendance_data[$student['enrollment_id']][$day]['status'];
            }
            $row[] = $status;
        }
        [$lm, $lt] = $tally((int)$student['enrollment_id'], 'late');
        [$am, $at] = $tally((int)$student['enrollment_id'], 'absent');
        array_push($row, $lm, $am, $lt, $at);
        fputcsv($output, $row);
    }
    
    fclose($output);
    exit();
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php include __DIR__ . '/../includes/ui_assets.php'; ?>
    <title><?php echo h($offering_data['subject_code']); ?> attendance | ISPSC Attendance</title>
</head>
<body>
<?php include 'includes/navbar.php'; include 'includes/sidebar.php';
$total_present = 0;
foreach ($attendance_data as $sa) foreach ($sa as $dd) if ($dd['status'] === 'present' || $dd['status'] === 'late') $total_present++;
$cls = $offering_data['course_code'] . ' ' . $offering_data['year_level'] . '-' . $offering_data['section'];
$q = fn($m, $y) => 'view_attendance.php?' . http_build_query(['offering_id' => $offering_id, 'month' => $m, 'year' => $y]);
?>

<main id="mainContent">
<div class="page">
    <div class="page-head">
        <div class="page-head-main">
            <ol class="crumbs"><li><a href="manage_attendance.php">Attendance</a></li><li aria-current="page"><?php echo h($offering_data['subject_code'] . ' · ' . $cls); ?></li></ol>
            <h1 class="page-title"><?php echo h($offering_data['subject_code']); ?> — <?php echo h($offering_data['subject_name']); ?></h1>
            <p class="page-sub"><?php echo h($offering_data['course_code'] . ' — ' . $offering_data['course_name']); ?> · Year <?php echo (int)$offering_data['year_level']; ?>, Section <?php echo h($offering_data['section']); ?> · <?php echo h($offering_data['semester']); ?> semester, <?php echo h($offering_data['school_year']); ?><?php echo $offering_data['schedule'] ? ' · ' . h($offering_data['schedule']) : ''; ?><?php echo $offering_data['room'] ? ' · ' . h($offering_data['room']) : ''; ?></p>
        </div>
        <div class="page-actions">
            <a href="record_attendance.php?offering_id=<?php echo (int)$offering_id; ?>" class="btn btn-primary"><i class="fas fa-pen" aria-hidden="true"></i> Record attendance</a>
            <a href="attendance_report.php?offering_id=<?php echo (int)$offering_id; ?>" class="btn btn-outline-secondary"><i class="fas fa-chart-column" aria-hidden="true"></i> Late &amp; absence report</a>
            <a href="<?php echo h($q($month, $year) . '&export=1'); ?>" class="btn btn-outline-secondary"><i class="fas fa-file-csv" aria-hidden="true"></i> Month calendar (CSV)</a>
        </div>
    </div>

    <div class="stat-grid att-stats">
        <div class="stat"><div class="stat-value"><?php echo count($students); ?></div><div class="stat-label">Enrolled students</div></div>
        <div class="stat is-ok"><div class="stat-value"><?php echo $total_present; ?></div><div class="stat-label">Present or late in <?php echo h($month_names[$month]); ?></div></div>
        <div class="stat is-warn"><div class="stat-value"><?php echo $class_late_m; ?></div><div class="stat-label">Late in <?php echo h($month_names[$month]); ?></div></div>
        <div class="stat is-bad"><div class="stat-value"><?php echo $class_absent_m; ?></div><div class="stat-label">Absent in <?php echo h($month_names[$month]); ?></div></div>
    </div>

    <section class="panel" aria-labelledby="h-month">
        <div class="panel-head">
            <h2 class="panel-title" id="h-month"><?php echo h($month_names[$month] . ' ' . $year); ?></h2>
            <form method="get" class="month-nav" aria-label="Choose month">
                <input type="hidden" name="offering_id" value="<?php echo (int)$offering_id; ?>">
                <a href="<?php echo h($q($prev_month, $prev_year)); ?>" class="btn btn-outline-secondary" aria-label="Previous month"><i class="fas fa-chevron-left" aria-hidden="true"></i></a>
                <label for="monthSelect" class="visually-hidden">Month</label>
                <select id="monthSelect" name="month" class="form-select">
                    <?php for ($m = 1; $m <= 12; $m++): ?><option value="<?php echo $m; ?>" <?php echo $m == $month ? 'selected' : ''; ?>><?php echo $month_names[$m]; ?></option><?php endfor; ?>
                </select>
                <label for="yearSelect" class="visually-hidden">Year</label>
                <select id="yearSelect" name="year" class="form-select">
                    <?php for ($y = min((int)date('Y') - 5, $year); $y <= max((int)date('Y') + 1, $year); $y++): ?><option value="<?php echo $y; ?>" <?php echo $y == $year ? 'selected' : ''; ?>><?php echo $y; ?></option><?php endfor; ?>
                </select>
                <button class="btn btn-primary" type="submit">Go</button>
                <a href="<?php echo h($q($next_month, $next_year)); ?>" class="btn btn-outline-secondary" aria-label="Next month"><i class="fas fa-chevron-right" aria-hidden="true"></i></a>
            </form>
        </div>

        <?php if (!$students): ?>
            <div class="empty">
                <i class="fas fa-user-slash" aria-hidden="true"></i>
                <h3>No students are enrolled</h3>
                <p>Enroll students in this offering to start taking attendance.</p>
                <a href="enroll_student.php?offering_id=<?php echo (int)$offering_id; ?>" class="btn btn-primary btn-sm"><i class="fas fa-user-plus" aria-hidden="true"></i> Enroll students</a>
            </div>
        <?php else: ?>
            <div class="panel-body pb-2">
                <ul class="legend" aria-label="Legend">
                    <li><span class="att-cell p">P</span> Present</li><li><span class="att-cell l">L</span> Late</li>
                    <li><span class="att-cell a">A</span> Absent</li><li><span class="att-cell e">E</span> Excused</li>
                    <li><span class="att-cell n">–</span> No record</li>
                </ul>
                <p class="help mb-0">Times shown in Philippine time (UTC+8).</p>
            </div>
            <div class="att-wrap" tabindex="0" role="region" aria-label="Attendance for <?php echo h($month_names[$month] . ' ' . $year); ?> (scrolls sideways; student names stay in view)">
                <table class="att-table">
                    <caption class="visually-hidden">Attendance by student and day, <?php echo h($month_names[$month] . ' ' . $year); ?></caption>
                    <thead>
                        <tr>
                            <th scope="col">Student</th>
                            <?php for ($day = 1; $day <= $days_in_month; $day++):
                                $dow = (int)date('w', strtotime("$year-$month-$day"));
                                $cl = trim(($dow === 0 || $dow === 6 ? 'weekend ' : '') . (($day == date('j') && $month == date('n') && $year == date('Y')) ? 'today' : '')); ?>
                                <th scope="col" class="<?php echo $cl; ?>"><?php echo $day; ?><small><?php echo date('D', strtotime("$year-$month-$day")); ?></small></th>
                            <?php endfor; ?>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($students as $st):
                        $nm = trim($st['first_name'] . ' ' . ($st['middle_name'] ? mb_substr($st['middle_name'], 0, 1) . '. ' : '') . $st['last_name']); ?>
                        <tr>
                            <th scope="row"><?php echo h($nm); ?><span class="sub"><?php echo h($st['student_number']); ?></span></th>
                            <?php for ($day = 1; $day <= $days_in_month; $day++):
                                $rec = $attendance_data[$st['enrollment_id']][$day] ?? null;
                                $dow = (int)date('w', strtotime("$year-$month-$day"));
                                $map = ['present' => ['p', 'P', 'Present'], 'late' => ['l', 'L', 'Late'], 'absent' => ['a', 'A', 'Absent'], 'excused' => ['e', 'E', 'Excused']]; ?>
                                <td class="<?php echo ($dow === 0 || $dow === 6) ? 'weekend' : ''; ?>">
                                <?php if ($rec): [$c, $letter, $word] = $map[$rec['status']]; ?>
                                    <span class="att-cell <?php echo $c; ?>" title="<?php echo $word; ?>, <?php echo h($month_names[$month] . ' ' . $day); ?>"><span aria-hidden="true"><?php echo $letter; ?></span><span class="visually-hidden"><?php echo $word; ?></span>
                                        <?php if ($rec['time_in'] && in_array($rec['status'], ['present', 'late'], true)): ?><small><?php echo h(date('g:i A', strtotime($rec['time_in']))); ?></small><?php endif; ?></span>
                                <?php else: ?><span class="att-cell n" title="No record"><span aria-hidden="true">–</span><span class="visually-hidden">No record</span></span><?php endif; ?>
                                </td>
                            <?php endfor; ?>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>

</div>
</main>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="<?php echo h(APP_BASE); ?>/assets/js/ui.js"></script>
</body>
</html>
