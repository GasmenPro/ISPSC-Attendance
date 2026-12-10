<?php
// Late and absence report for one class: every recorded day, or a start and end date chosen here.
// The Excel export is built from the same rows as the screen.
require_once __DIR__ . '/../config/auth.php';
require_role('admin');
require_once __DIR__ . '/../includes/report.php';

$offering_id = filter_var($_GET['offering_id'] ?? null, FILTER_VALIDATE_INT) ?: 0;
$st = $conn->prepare("SELECT so.offering_id, so.year_level, so.section, so.semester, so.school_year, s.subject_code, s.subject_name, c.course_code
    FROM subject_offerings so JOIN subjects s ON s.subject_id = so.subject_id JOIN courses c ON c.course_id = so.course_id
    WHERE so.offering_id = ?");
$st->bind_param('i', $offering_id);
$st->execute();
$o = $st->get_result()->fetch_assoc();
if (!$o) { $_SESSION['error'] = 'That class was not found.'; header('Location: manage_attendance.php'); exit; }
$class = $o['course_code'] . ' ' . $o['year_level'] . '-' . $o['section'];

$periods = ['all' => 'All recorded days', 'custom' => 'Custom range'];
$period = $_GET['period'] ?? 'all';
if (!is_string($period) || !isset($periods[$period])) {   // an old or mistyped bookmark: show the plain report
    header("Location: attendance_report.php?offering_id=$offering_id");
    exit;
}

$today = date('Y-m-d');
$from = $to = $range_error = '';
$custom_from = is_string($_GET['from'] ?? null) ? $_GET['from'] : '';
$custom_to = is_string($_GET['to'] ?? null) ? $_GET['to'] : '';
if ($period === 'all') {
    [$from, $to] = ['2000-01-01', $today];
} elseif (isset($_GET['from']) || isset($_GET['to'])) {
    if (!valid_date($custom_from) || !valid_date($custom_to)) $range_error = 'Enter both a valid start date and a valid end date.';
    elseif ($custom_from > $custom_to) $range_error = 'The start date must be on or before the end date.';
    else [$from, $to] = [$custom_from, $custom_to];
}
$ready = $from !== '';
$rows = $ready ? report_rows($conn, $offering_id, $from, $to) : [];

$day = fn(string $d) => date('M j, Y', strtotime($d));
$range_text = !$ready ? '' : ($period === 'all' ? 'All recorded days up to ' . $day($to) : $day($from) . ' to ' . $day($to));
$self = ['offering_id' => $offering_id, 'period' => $period] + ($period === 'custom' ? ['from' => $custom_from, 'to' => $custom_to] : []);

if (($_GET['export'] ?? '') === 'xlsx') {
    if (!$ready) {
        $_SESSION['error'] = $range_error ?: 'Choose a date range before exporting.';
        header('Location: attendance_report.php?' . http_build_query($self));
        exit;
    }
    require_once __DIR__ . '/../includes/xlsx.php';
    $sheet = [
        ['Late and absence report'],
        ['Subject', $o['subject_code'] . ' - ' . $o['subject_name']],
        ['Class', "$class, {$o['semester']} semester {$o['school_year']}"],
        ['Period', $periods[$period]],
        ['Date range', $period === 'all' ? "All recorded days up to $to" : "$from to $to"],
        ['Counting', 'Only saved records, from each enrollment date up to today. A day with no record is not an absence.'],
        [],
        ['Student name', 'Student number', 'Recorded days', 'Late', 'Absent', 'Late dates', 'Absent dates'],
    ];
    foreach ($rows as $r) $sheet[] = [$r['name'], $r['number'], $r['recorded'], count($r['late']), count($r['absent']), implode(', ', $r['late']), implode(', ', $r['absent'])];
    if (!$rows) $sheet[] = ['No students are enrolled in this class.'];
    $bytes = xlsx_build($sheet, [34, 18, 15, 8, 8, 40, 40], [0, 7]);
    $name = preg_replace('/[^A-Za-z0-9_-]+/', '_', "Attendance_{$o['subject_code']}_{$class}_{$period}_" . ($period === 'all' ? $to : "{$from}_{$to}"));
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header("Content-Disposition: attachment; filename=\"$name.xlsx\"");
    header('Content-Length: ' . strlen($bytes));
    echo $bytes;
    exit;
}

$total_late = array_sum(array_map(fn($r) => count($r['late']), $rows));
$total_absent = array_sum(array_map(fn($r) => count($r['absent']), $rows));
$total_recorded = array_sum(array_column($rows, 'recorded'));
$short = fn(array $dates) => implode(', ', array_map(fn($d) => date(substr($from, 0, 4) === substr($to, 0, 4) && $period !== 'all' ? 'M j' : 'M j, Y', strtotime($d)), $dates));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php include __DIR__ . '/../includes/ui_assets.php'; ?>
    <title><?php echo h($o['subject_code']); ?> late and absence report | ISPSC Attendance</title>
</head>
<body>
<?php include 'includes/navbar.php'; include 'includes/sidebar.php'; ?>
<main id="mainContent">
<div class="page">
    <div class="page-head">
        <div class="page-head-main">
            <ol class="crumbs"><li><a href="manage_attendance.php">Attendance</a></li><li><a href="view_attendance.php?offering_id=<?php echo $offering_id; ?>"><?php echo h($o['subject_code'] . ' · ' . $class); ?></a></li><li aria-current="page">Report</li></ol>
            <h1 class="page-title">Late and absence report</h1>
            <p class="page-sub"><?php echo h($o['subject_code'] . ' — ' . $o['subject_name'] . ' · ' . $class . ' · ' . $o['semester'] . ' semester, ' . $o['school_year']); ?></p>
        </div>
        <div class="page-actions">
            <?php if ($ready): ?><a href="<?php echo h('attendance_report.php?' . http_build_query($self + ['export' => 'xlsx'])); ?>" class="btn btn-primary"><i class="fas fa-file-excel" aria-hidden="true"></i> Export to Excel</a><?php endif; ?>
            <a href="view_attendance.php?offering_id=<?php echo $offering_id; ?>" class="btn btn-outline-secondary"><i class="fas fa-calendar-days" aria-hidden="true"></i> Calendar</a>
        </div>
    </div>

    <?php echo flash_html(); ?>

    <nav class="period-tabs" aria-label="Report period">
        <?php foreach ($periods as $key => $label): ?>
            <a class="btn btn-sm <?php echo $key === $period ? 'btn-primary' : 'btn-outline-secondary'; ?>"<?php echo $key === $period ? ' aria-current="page"' : ''; ?> href="attendance_report.php?<?php echo h(http_build_query(['offering_id' => $offering_id, 'period' => $key])); ?>"><?php echo $label; ?></a>
        <?php endforeach; ?>
    </nav>

    <?php if ($period === 'custom'): ?>
        <form method="get" class="panel panel-body filter-bar mb-3">
            <input type="hidden" name="offering_id" value="<?php echo $offering_id; ?>"><input type="hidden" name="period" value="custom">
            <div><label for="from" class="form-label">Start date</label><input type="date" id="from" name="from" class="form-control" required value="<?php echo h($custom_from); ?>"></div>
            <div><label for="to" class="form-label">End date</label><input type="date" id="to" name="to" class="form-control" required value="<?php echo h($custom_to); ?>"></div>
            <div class="filter-go"><button class="btn btn-primary" type="submit">Show report</button></div>
            <p class="help w-100 mb-0">Both days are included. For example, January 1 to April 30.</p>
        </form>
    <?php endif; ?>

    <?php if ($range_error): ?>
        <div class="alert alert-danger" role="alert"><?php echo h($range_error); ?></div>
    <?php elseif (!$ready): ?>
        <section class="panel"><div class="empty">
            <i class="fas fa-calendar-plus" aria-hidden="true"></i>
            <h2 class="h5">Choose a date range</h2><p>Pick a start and end date, then press Show report.</p>
        </div></section>
    <?php else: ?>
        <div class="stat-grid is-compact">
            <div class="stat"><div class="stat-value" data-total-recorded><?php echo $total_recorded; ?></div><div class="stat-label">Records</div></div>
            <div class="stat is-warn"><div class="stat-value" data-total-late><?php echo $total_late; ?></div><div class="stat-label">Late</div></div>
            <div class="stat is-bad"><div class="stat-value" data-total-absent><?php echo $total_absent; ?></div><div class="stat-label">Absent</div></div>
        </div>
        <section class="panel" aria-labelledby="h-report">
            <div class="panel-head">
                <h2 class="panel-title" id="h-report"><?php echo h($periods[$period]); ?></h2>
                <p class="help mb-0" id="rangeText"><?php echo h($range_text); ?>. Only saved records count.</p>
            </div>
            <?php if (!$rows): ?>
                <div class="empty"><i class="fas fa-user-slash" aria-hidden="true"></i><h3>No students are enrolled</h3><p><a href="enroll_student.php?offering_id=<?php echo $offering_id; ?>">Enroll students</a> to build a report.</p></div>
            <?php else: ?>
                <?php if (!$total_recorded): ?><p class="alert alert-info m-3" role="status">No attendance was recorded in this range.</p><?php endif; ?>
                <div class="table-wrap" tabindex="0" role="region" aria-label="Late and absence report per student (scrolls sideways on small screens)">
                    <table class="data-table totals-table report-table" id="reportTable" data-enhance>
                        <thead><tr>
                            <th scope="col" data-sort="text">Student</th>
                            <th scope="col" class="num" data-sort="num">Days<br><small>recorded</small></th>
                            <th scope="col" class="num" data-sort="num">Late</th>
                            <th scope="col" class="num" data-sort="num">Absent</th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($rows as $r): ?>
                            <tr data-enrollment="<?php echo $r['enrollment_id']; ?>">
                                <th scope="row" data-sort="<?php echo h($r['sort']); ?>"><?php echo h($r['name']); ?><span class="sub"><?php echo h($r['number']); ?></span></th>
                                <td class="num" data-recorded="<?php echo $r['recorded']; ?>"><?php echo $r['recorded']; ?></td>
                                <?php foreach (['late', 'absent'] as $k): $n = count($r[$k]); ?>
                                    <td class="num" data-sort="<?php echo $n; ?>" data-<?php echo $k; ?>="<?php echo $n; ?>">
                                        <?php echo $n && $k === 'absent' ? '<strong class="text-bad">' . $n . '</strong>' : $n; ?>
                                        <?php if ($n): ?><span class="date-list" data-<?php echo $k; ?>-dates="<?php echo h(implode(',', $r[$k])); ?>"><?php echo h($short($r[$k])); ?></span><?php endif; ?>
                                    </td>
                                <?php endforeach; ?>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
    <?php endif; ?>
</div>
</main>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="<?php echo h(APP_BASE); ?>/assets/js/ui.js"></script>
</body>
</html>
