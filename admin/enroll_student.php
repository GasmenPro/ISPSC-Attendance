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
$offering_id = isset($_GET['offering_id']) ? intval($_GET['offering_id']) : 0;
$section_filter = isset($_GET['section']) ? $_GET['section'] : '';
$search = isset($_GET['search']) ? $_GET['search'] : '';

if (!$offering_id) {
    header("Location: manage_offerings.php");
    exit();
}

// Get offering details
$offering_query = "
    SELECT 
        so.offering_id,
        s.subject_id,
        s.subject_code,
        s.subject_name,
        c.course_id,
        c.course_code,
        c.course_name,
        so.year_level,
        so.section,
        so.semester,
        so.school_year,
        so.status AS offering_status
    FROM subject_offerings so
    INNER JOIN subjects s ON so.subject_id = s.subject_id
    INNER JOIN courses c ON so.course_id = c.course_id
    WHERE so.offering_id = ?
";
$offering_stmt = $conn->prepare($offering_query);
$offering_stmt->bind_param("i", $offering_id);
$offering_stmt->execute();
$offering_result = $offering_stmt->get_result();
$offering = $offering_result->fetch_assoc();
$offering_stmt->close();

if (!$offering) {
    header("Location: manage_offerings.php");
    exit();
}

// Sections for this course and year (for the section filter), with head counts
$sections_stmt = $conn->prepare("SELECT section, COUNT(*) AS n FROM students WHERE course_id = ? AND year_level = ? AND deleted_at IS NULL GROUP BY section ORDER BY section");
$sections_stmt->bind_param("ii", $offering['course_id'], $offering['year_level']);
$sections_stmt->execute();
$sections = [];   // section => head count
foreach ($sections_stmt->get_result() as $row) $sections[$row['section']] = (int)$row['n'];
$sections_stmt->close();
$year_total = array_sum($sections);

// Get enrolled students
$enrolled_query = "
    SELECT 
        s.student_id,
        s.student_number,
        s.first_name,
        s.middle_name,
        s.last_name,
        s.email,
        s.section,
        sse.enrollment_id,
        sse.enrollment_date
    FROM student_subject_enrollments sse
    INNER JOIN students s ON sse.student_id = s.student_id
    WHERE sse.offering_id = ? AND sse.status = 'enrolled'
    ORDER BY s.student_id
";

$enrolled_stmt = $conn->prepare($enrolled_query);
$enrolled_stmt->bind_param("i", $offering_id);
$enrolled_stmt->execute();
$enrolled_result = $enrolled_stmt->get_result();
$enrolled_students = [];
while ($row = $enrolled_result->fetch_assoc()) {
    $enrolled_students[] = $row;
}
$enrolled_stmt->close();

// Get enrolled student IDs for exclusion
$enrolled_ids = array_column($enrolled_students, 'student_id');

// Build query for available students
$available_query = "
    SELECT 
        s.student_id,
        s.student_number,
        s.first_name,
        s.middle_name,
        s.last_name,
        s.email,
        s.section,
        s.course_id,
        s.year_level
    FROM students s
    WHERE s.deleted_at IS NULL
    AND s.course_id = ?
    AND s.year_level = ?
";

$params = [$offering['course_id'], $offering['year_level']];
$types = "ii";

// Add section filter
if (!empty($section_filter)) {
    $available_query .= " AND s.section = ?";
    $params[] = $section_filter;
    $types .= "s";
}

// Exclude already enrolled students
if (!empty($enrolled_ids)) {
    $placeholders = implode(',', array_fill(0, count($enrolled_ids), '?'));
    $available_query .= " AND s.student_id NOT IN ($placeholders)";
    $params = array_merge($params, $enrolled_ids);
    $types .= str_repeat('i', count($enrolled_ids));
}

// Add search
if (!empty($search)) {
    $search_term = "%$search%";
    $available_query .= " AND (s.first_name LIKE ? OR s.last_name LIKE ? OR s.student_number LIKE ? OR s.email LIKE ?)";
    $params[] = $search_term;
    $params[] = $search_term;
    $params[] = $search_term;
    $params[] = $search_term;
    $types .= "ssss";
}

$available_query .= " ORDER BY s.student_id";

$available_stmt = $conn->prepare($available_query);
$available_stmt->bind_param($types, ...$params);
$available_stmt->execute();
$available_result = $available_stmt->get_result();
$available_students = [];
while ($row = $available_result->fetch_assoc()) {
    $available_students[] = $row;
}
$available_stmt->close();

// Enrollment rules shared by single and batch enroll. History is never deleted: a dropped student is re-activated.
function enroll_student(mysqli $conn, int $student_id, array $offering, &$why): bool {
    if ($offering['offering_status'] !== 'active') { $why = 'This offering is not active.'; return false; }
    $st = $conn->prepare("SELECT course_id, year_level FROM students WHERE student_id = ? AND status = 'active' AND deleted_at IS NULL");
    $st->bind_param('i', $student_id);
    $st->execute();
    $stu = $st->get_result()->fetch_assoc();
    if (!$stu) { $why = 'Student not found or inactive.'; return false; }
    if ($stu['course_id'] != $offering['course_id'] || $stu['year_level'] != $offering['year_level']) {
        $why = 'Student is not in this offering\'s course and year level.'; return false;
    }
    $oid = (int)$offering['offering_id'];
    $st = $conn->prepare("SELECT enrollment_id, status FROM student_subject_enrollments WHERE student_id = ? AND offering_id = ?");
    $st->bind_param('ii', $student_id, $oid);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    if ($row && $row['status'] === 'enrolled') { $why = 'Already enrolled.'; return false; }
    if ($row) {
        $st = $conn->prepare("UPDATE student_subject_enrollments SET status = 'enrolled' WHERE enrollment_id = ?");
        $st->bind_param('i', $row['enrollment_id']);
    } else {
        $st = $conn->prepare("INSERT INTO student_subject_enrollments (student_id, offering_id, enrollment_date, status) VALUES (?, ?, CURDATE(), 'enrolled')");
        $st->bind_param('ii', $student_id, $oid);
    }
    try { $st->execute(); } catch (mysqli_sql_exception $e) { $why = 'Already enrolled.'; return false; }
    return true;
}

$redirect_params = "offering_id=$offering_id";
if (!empty($section_filter)) $redirect_params .= "&section=" . urlencode($section_filter);
if (!empty($search)) $redirect_params .= "&search=" . urlencode($search);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    if (isset($_POST['unenroll_id'])) {
        // Drop, don't delete: attendance history stays attached to the enrollment.
        $eid = (int)$_POST['unenroll_id'];
        $st = $conn->prepare("UPDATE student_subject_enrollments SET status = 'dropped' WHERE enrollment_id = ? AND offering_id = ? AND status = 'enrolled'");
        $st->bind_param('ii', $eid, $offering_id);
        $st->execute();
        $_SESSION[$st->affected_rows ? 'success' : 'error'] = $st->affected_rows ? "Student removed from this subject (attendance history kept)." : "Enrollment not found.";
    } else {
        $ids = isset($_POST['enroll_student_id']) ? [(int)$_POST['enroll_student_id']] : array_map('intval', (array)($_POST['student_ids'] ?? []));
        $ok = 0; $bad = [];
        foreach ($ids as $sid) {
            enroll_student($conn, $sid, $offering, $why) ? $ok++ : $bad[] = $why;
        }
        if ($ok) $_SESSION['success'] = "$ok student(s) enrolled successfully!";
        if ($bad) $_SESSION['error'] = count($bad) . " not enrolled: " . implode(' ', array_unique($bad));
        if (!$ids) $_SESSION['error'] = "Select at least one student.";
    }
    header("Location: enroll_student.php?$redirect_params");
    exit();
}

$page_title = "Enroll Students - " . $offering['subject_code'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php include __DIR__ . '/../includes/ui_assets.php'; ?>
    <title>Enroll students | ISPSC Attendance</title>
</head>
<body>
<?php include 'includes/navbar.php'; include 'includes/sidebar.php';
$full = function ($s) { return trim($s['first_name'] . ' ' . ($s['middle_name'] ? mb_substr($s['middle_name'], 0, 1) . '. ' : '') . $s['last_name']); };
$class_label = $offering['course_code'] . ' ' . $offering['year_level'] . '-' . $offering['section'];
$base = 'enroll_student.php?offering_id=' . $offering_id;
?>

<main id="mainContent">
<div class="page">
    <div class="page-head">
        <div class="page-head-main">
            <ol class="crumbs"><li><a href="manage_offerings.php">Offerings</a></li><li aria-current="page">Enroll students</li></ol>
            <h1 class="page-title">Enroll students</h1>
            <p class="page-sub"><?php echo h($offering['subject_code'] . ' — ' . $offering['subject_name']); ?></p>
        </div>
        <div class="page-actions">
            <a href="manage_offerings.php" class="btn btn-outline-secondary"><i class="fas fa-arrow-left" aria-hidden="true"></i> Offerings</a>
        </div>
    </div>

    <?php echo flash_html(); ?>
    <?php if ($offering['offering_status'] !== 'active'): ?>
        <div class="alert alert-warning" role="status">This offering is <strong><?php echo h($offering['offering_status']); ?></strong>, so new students cannot be enrolled.</div>
    <?php endif; ?>

    <section class="panel mb-3" aria-labelledby="h-offer">
        <div class="panel-body">
            <h2 class="visually-hidden" id="h-offer">Offering details</h2>
            <dl class="facts">
                <dt>Course</dt><dd><?php echo h($offering['course_code'] . ' — ' . $offering['course_name']); ?></dd>
                <dt>Class</dt><dd>Year <?php echo (int)$offering['year_level']; ?>, Section <?php echo h($offering['section']); ?></dd>
                <dt>Term</dt><dd><?php echo h($offering['semester']); ?> semester, <?php echo h($offering['school_year']); ?></dd>
                <dt>Enrolled</dt><dd><?php echo count($enrolled_students); ?> student<?php echo count($enrolled_students) === 1 ? '' : 's'; ?></dd>
            </dl>
        </div>
    </section>

    <?php if ($enrolled_students): ?>
    <section class="panel mb-3" aria-labelledby="h-enrolled">
        <div class="panel-head"><h2 class="panel-title" id="h-enrolled">Enrolled <span class="chip"><?php echo count($enrolled_students); ?></span></h2></div>
        <div class="table-wrap" tabindex="0" role="region" aria-label="Enrolled students (scrolls sideways on small screens)">
            <table class="data-table">
                <thead><tr><th scope="col">Student</th><th scope="col">Student number</th><th scope="col">Section</th><th scope="col">Enrolled on</th><th scope="col" class="actions"><span class="visually-hidden">Actions</span></th></tr></thead>
                <tbody>
                <?php foreach ($enrolled_students as $st): $nm = $full($st); ?>
                    <tr>
                        <td><div class="person"><span class="avatar" aria-hidden="true"><?php echo h(strtoupper(mb_substr($st['first_name'], 0, 1) . mb_substr($st['last_name'], 0, 1))); ?></span><span class="person-name"><?php echo h($nm); ?></span></div></td>
                        <td><?php echo h($st['student_number']); ?></td>
                        <td><?php echo h($st['section']); ?></td>
                        <td><?php echo h(date('M j, Y', strtotime($st['enrollment_date']))); ?></td>
                        <td class="actions">
                            <form method="post" class="d-inline" data-confirm="Remove <?php echo h($nm); ?> from <?php echo h($offering['subject_code']); ?>? Their attendance history is kept, and you can enroll them again later." data-confirm-label="Remove student">
                                <?php echo csrf_field(); ?>
                                <input type="hidden" name="unenroll_id" value="<?php echo (int)$st['enrollment_id']; ?>">
                                <button type="submit" class="btn btn-outline-danger btn-sm"><i class="fas fa-user-minus" aria-hidden="true"></i> Remove<span class="visually-hidden"> <?php echo h($nm); ?></span></button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
    <?php endif; ?>

    <section class="panel" aria-labelledby="h-avail">
        <div class="panel-head">
            <h2 class="panel-title" id="h-avail">Available students <span class="chip"><?php echo count($available_students); ?></span></h2>
            <form method="get" class="d-flex gap-2" role="search" style="flex:1 1 280px;max-width:420px">
                <input type="hidden" name="offering_id" value="<?php echo (int)$offering_id; ?>">
                <?php if ($section_filter !== ''): ?><input type="hidden" name="section" value="<?php echo h($section_filter); ?>"><?php endif; ?>
                <label for="search" class="visually-hidden">Search available students</label>
                <input type="search" id="search" name="search" class="form-control" placeholder="Search name, number or email" value="<?php echo h($search); ?>">
                <button class="btn btn-primary" type="submit"><i class="fas fa-search" aria-hidden="true"></i><span class="visually-hidden">Search</span></button>
            </form>
        </div>
        <div class="panel-body pb-0">
            <nav aria-label="Filter by section" class="d-flex flex-wrap gap-2">
                <a class="btn btn-sm <?php echo $section_filter === '' ? 'btn-primary' : 'btn-outline-secondary'; ?>" href="<?php echo h($base); ?>"<?php echo $section_filter === '' ? ' aria-current="true"' : ''; ?>>All sections <span class="chip"><?php echo $year_total; ?></span></a>
                <?php foreach ($sections as $sec => $cnt): ?>
                    <a class="btn btn-sm <?php echo $section_filter === (string)$sec ? 'btn-primary' : 'btn-outline-secondary'; ?>" href="<?php echo h($base . '&section=' . urlencode($sec)); ?>"<?php echo $section_filter === (string)$sec ? ' aria-current="true"' : ''; ?>>Section <?php echo h($sec); ?> <span class="chip"><?php echo $cnt; ?></span></a>
                <?php endforeach; ?>
            </nav>
        </div>

        <?php if (!$available_students): ?>
            <div class="empty">
                <i class="fas fa-user-check" aria-hidden="true"></i>
                <?php if ($search !== ''): ?>
                    <h3>No available students match “<?php echo h($search); ?>”</h3>
                    <p>Check the spelling, or search across all sections.</p>
                <?php elseif (!$year_total): ?>
                    <h3>No students in this course and year yet</h3>
                    <p>Add or import students for <?php echo h($offering['course_code']); ?> year <?php echo (int)$offering['year_level']; ?> first.</p>
                    <a href="add_student.php" class="btn btn-primary btn-sm">Add student</a>
                <?php else: ?>
                    <h3>Everyone here is already enrolled</h3>
                    <p>All students in <?php echo $section_filter !== '' ? 'section ' . h($section_filter) : 'this year level'; ?> are already enrolled in this subject.</p>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <form method="post" id="enrollForm">
                <?php echo csrf_field(); ?>
                <div class="table-wrap" tabindex="0" role="region" aria-label="Available students (scrolls sideways on small screens)">
                    <table class="data-table">
                        <thead><tr>
                            <th scope="col" style="width:48px"><input type="checkbox" id="selectAll" class="form-check-input" aria-label="Select all listed students"></th>
                            <th scope="col">Student</th><th scope="col">Student number</th><th scope="col">Section</th><th scope="col">Email</th><th scope="col" class="actions"><span class="visually-hidden">Actions</span></th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($available_students as $st): $nm = $full($st); ?>
                            <tr>
                                <td><input type="checkbox" name="student_ids[]" value="<?php echo (int)$st['student_id']; ?>" class="form-check-input student-checkbox" aria-label="Select <?php echo h($nm); ?>"></td>
                                <td><div class="person"><span class="avatar" aria-hidden="true"><?php echo h(strtoupper(mb_substr($st['first_name'], 0, 1) . mb_substr($st['last_name'], 0, 1))); ?></span><span class="person-name"><?php echo h($nm); ?></span></div></td>
                                <td><?php echo h($st['student_number']); ?></td>
                                <td><?php echo h($st['section']); ?></td>
                                <td class="wrap"><?php echo h($st['email']); ?></td>
                                <td class="actions"><button type="submit" name="enroll_student_id" value="<?php echo (int)$st['student_id']; ?>" class="btn btn-outline-primary btn-sm"><i class="fas fa-user-plus" aria-hidden="true"></i> Enroll<span class="visually-hidden"> <?php echo h($nm); ?></span></button></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <div class="panel-body">
                    <button type="submit" class="btn btn-primary" id="enrollSelected" disabled><i class="fas fa-user-plus" aria-hidden="true"></i> Enroll selected (<span id="selCount">0</span>)</button>
                </div>
            </form>
        <?php endif; ?>
    </section>
</div>
</main>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="<?php echo h(APP_BASE); ?>/assets/js/ui.js"></script>
<script>
(function () {
    var all = document.getElementById('selectAll'); if (!all) return;
    var boxes = Array.prototype.slice.call(document.querySelectorAll('.student-checkbox')),
        btn = document.getElementById('enrollSelected'), out = document.getElementById('selCount');
    function sync() {
        var n = boxes.filter(function (b) { return b.checked; }).length;
        out.textContent = n; btn.disabled = n === 0;
        all.checked = n === boxes.length; all.indeterminate = n > 0 && n < boxes.length;
    }
    all.addEventListener('change', function () { boxes.forEach(function (b) { b.checked = all.checked; }); sync(); });
    boxes.forEach(function (b) { b.addEventListener('change', sync); });
})();
</script>
</body>
</html>
