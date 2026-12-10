<?php
require_once __DIR__ . '/../config/auth.php';
require_role('admin');

// Check if user is logged in as admin
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    header("Location: ../index.php");
    exit();
}

require_once '../config/db.php';
require_once __DIR__ . '/../includes/attendance_session.php';

// Get subjects for dropdown
$subjects_query = "SELECT subject_id, subject_code, subject_name FROM subjects ORDER BY subject_code";
$subjects_result = $conn->query($subjects_query);
$subjects = [];
while ($row = $subjects_result->fetch_assoc()) {
    $subjects[] = $row;
}

// Get courses for dropdown
$courses_query = "SELECT course_id, course_code, course_name FROM courses ORDER BY course_code";
$courses_result = $conn->query($courses_query);
$courses = [];
while ($row = $courses_result->fetch_assoc()) {
    $courses[] = $row;
}

$errors = [];
$posting = $_SERVER['REQUEST_METHOD'] === 'POST';

// add_offering.php adds a class; add_offering.php?id=N edits it, keeping offering_id so enrollments and attendance stay attached.
$identity = ['subject_id' => 'Subject', 'course_id' => 'Course', 'year_level' => 'Year level', 'section' => 'Section', 'semester' => 'Semester', 'school_year' => 'School year'];
$editing = isset($_GET['id']);
$id = 0;
$locked = false;   // true once anyone has been enrolled: only schedule, room and status may change
$offering = ['subject_id' => '', 'course_id' => '', 'year_level' => '', 'section' => '', 'semester' => '', 'school_year' => '', 'schedule' => '', 'room' => '', 'status' => 'active'];
if ($editing) {
    $id = filter_var($_GET['id'], FILTER_VALIDATE_INT) ?: 0;
    if ($posting) $conn->begin_transaction();   // holds the row, so nobody can be enrolled between the check and the save
    $st = $conn->prepare("SELECT subject_id, course_id, year_level, section, semester, school_year, schedule, room, status
        FROM subject_offerings WHERE offering_id = ?" . ($posting ? ' FOR UPDATE' : ''));
    $st->bind_param('i', $id);
    $st->execute();
    $offering = $st->get_result()->fetch_assoc();
    if (!$offering) {
        $_SESSION['error'] = "That offering was not found.";
        header("Location: manage_offerings.php");
        exit();
    }
    $offering = array_map('strval', $offering);
    $st = $conn->prepare("SELECT 1 FROM student_subject_enrollments WHERE offering_id = ? LIMIT 1");
    $st->bind_param('i', $id);
    $st->execute();
    $locked = $st->get_result()->num_rows > 0;
}

if ($posting) {
    require_csrf();
    $new = [];
    foreach (array_keys($offering) as $k) $new[$k] = is_string($_POST[$k] ?? null) ? trim($_POST[$k]) : '';

    if ($locked) {
        // The form does not send these. A request that does, with a different value, is refused.
        foreach ($identity as $k => $label) {
            if (isset($_POST[$k]) && $new[$k] !== $offering[$k]) $errors[] = "$label cannot be changed because students have been enrolled in this offering";
            $new[$k] = $offering[$k];
        }
    } else {
        $ids = fn(array $rows, string $k) => array_map('strval', array_column($rows, $k));
        if (!in_array($new['subject_id'], $ids($subjects, 'subject_id'), true)) $errors[] = "Subject is required";
        if (!in_array($new['course_id'], $ids($courses, 'course_id'), true)) $errors[] = "Course is required";
        if (!in_array($new['year_level'], ['1', '2', '3', '4'], true)) $errors[] = "Year level is required";
        if ($new['section'] === '') $errors[] = "Section is required";
        elseif (mb_strlen($new['section']) > 10) $errors[] = "Section must be 10 characters or fewer";
        if (!in_array($new['semester'], ['1st', '2nd', 'Summer'], true)) $errors[] = "Semester is required";
        if (!preg_match('/^(\d{4})-(\d{4})$/', $new['school_year'], $y) || $y[2] - $y[1] !== 1) $errors[] = "School year is required";
    }
    if (mb_strlen($new['schedule']) > 100) $errors[] = "Schedule must be 100 characters or fewer";
    if (mb_strlen($new['room']) > 50) $errors[] = "Room must be 50 characters or fewer";
    if (!in_array($new['status'], ['active', 'inactive', 'completed'], true)) $errors[] = "Choose a status";
    elseif ($editing && $offering['status'] === 'active' && $new['status'] !== 'active') {
        // Closing needs an active offering, so deactivating now would strand an unfinished session.
        $st = $conn->prepare("SELECT date FROM attendance_sessions WHERE offering_id = ? AND status <> 'closed' ORDER BY date");
        $st->bind_param('i', $id);
        $st->execute();
        $dates = array_map(fn($r) => date('M j, Y', strtotime($r[0])), $st->get_result()->fetch_all());
        if ($dates) $errors[] = "Status must stay Active while attendance is open or paused. First close the attendance for " . implode('; ', $dates);
    }
    $offering = $new;   // refill the form on error

    $duplicate = "This offering already exists for the selected subject, course, year, section, semester, and school year.";
    if (!$errors) {
        $check = $conn->prepare("SELECT 1 FROM subject_offerings WHERE subject_id = ? AND course_id = ? AND year_level = ?
            AND section = ? AND semester = ? AND school_year = ? AND offering_id <> ?");
        $check->bind_param("iiisssi", $new['subject_id'], $new['course_id'], $new['year_level'], $new['section'], $new['semester'], $new['school_year'], $id);
        $check->execute();
        if ($check->get_result()->num_rows > 0) $errors[] = $duplicate;
    }

    if (!$errors) {
        $values = [$new['subject_id'], $new['course_id'], $new['year_level'], $new['section'], $new['semester'], $new['school_year'], $new['schedule'], $new['room'], $new['status']];
        if ($editing) {
            $save = $conn->prepare("UPDATE subject_offerings SET subject_id = ?, course_id = ?, year_level = ?, section = ?, semester = ?, school_year = ?, schedule = ?, room = ?, status = ? WHERE offering_id = ?");
            $values[] = $id;
        } else {
            $save = $conn->prepare("INSERT INTO subject_offerings (subject_id, course_id, year_level, section, semester, school_year, schedule, room, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
        }
        try {
            $save->bind_param("iiissssss" . ($editing ? "i" : ""), ...$values);
            $save->execute();
            if ($editing) $conn->commit();
            $_SESSION['success'] = $editing ? "Offering updated." : "Subject offering added successfully!";
            header("Location: manage_offerings.php");
            exit();
        } catch (mysqli_sql_exception $e) {
            if ($e->getCode() !== 1062) throw $e;
            $errors[] = $duplicate;
        }
    }
}

$heading = $editing ? 'Edit offering' : 'Add subject offering';
$years = [];
for ($y = (int)date('Y') - 2; $y <= (int)date('Y') + 1; $y++) $years[] = $y . '-' . ($y + 1);
if ($offering['school_year'] !== '' && !in_array($offering['school_year'], $years, true)) { $years[] = $offering['school_year']; sort($years); }

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php include __DIR__ . '/../includes/ui_assets.php'; ?>
    <title><?php echo $editing ? 'Edit offering' : 'Add offering'; ?> | ISPSC Attendance</title>
</head>
<body>
<?php include 'includes/navbar.php'; include 'includes/sidebar.php';
$val = fn($k) => h($offering[$k]); $sel = fn($k, $v) => $offering[$k] === (string)$v ? 'selected' : ''; $dis = $locked ? ' disabled' : ''; ?>

<main id="mainContent">
<div class="page">
    <div class="page-head">
        <div class="page-head-main">
            <ol class="crumbs"><li><a href="manage_offerings.php">Offerings</a></li><li aria-current="page"><?php echo $editing ? 'Edit offering' : 'Add offering'; ?></li></ol>
            <h1 class="page-title"><?php echo h($heading); ?></h1>
            <p class="page-sub">An offering is one subject taught to one course, year and section in a term. Fields marked <span class="req" aria-hidden="true">*</span><span class="visually-hidden">with an asterisk</span> are required.</p>
        </div>
    </div>

    <?php if (!empty($errors)): ?>
        <div class="alert alert-danger" role="alert" id="formErrors" tabindex="-1">
            <strong>Please fix the following:</strong>
            <ul class="mb-0 mt-1"><?php foreach ($errors as $e): ?><li><?php echo h($e); ?></li><?php endforeach; ?></ul>
        </div>
    <?php endif; ?>

    <?php if ($locked): ?>
        <div class="alert alert-info" role="note" id="lockedNote">Students have been enrolled in this offering, so its subject, course, year, section, semester and school year cannot be changed. You can still change the schedule, room and status. For a different class, <a href="add_offering.php" class="alert-link">add a new offering</a>.</div>
    <?php endif; ?>

    <?php if (!$subjects): ?>
        <div class="alert alert-warning" role="status">There are no subjects yet. <a href="add_subject.php" class="alert-link">Add a subject first</a>, then come back.</div>
    <?php endif; ?>

    <form method="post" class="panel" novalidate>
        <?php echo csrf_field(); ?>
        <div class="panel-body">
            <div class="row g-3">
                <div class="col-md-6">
                    <label for="subject_id" class="form-label">Subject <span class="req" aria-hidden="true">*</span></label>
                    <select id="subject_id" name="subject_id" class="form-select" required<?php echo $dis; ?>>
                        <option value="">Select subject</option>
                        <?php foreach ($subjects as $s): ?>
                            <option value="<?php echo (int)$s['subject_id']; ?>" <?php echo $sel('subject_id', $s['subject_id']); ?>><?php echo h($s['subject_code'] . ' — ' . $s['subject_name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-6">
                    <label for="course_id" class="form-label">Course <span class="req" aria-hidden="true">*</span></label>
                    <select id="course_id" name="course_id" class="form-select" required<?php echo $dis; ?>>
                        <option value="">Select course</option>
                        <?php foreach ($courses as $c): ?>
                            <option value="<?php echo (int)$c['course_id']; ?>" <?php echo $sel('course_id', $c['course_id']); ?>><?php echo h($c['course_code'] . ' — ' . $c['course_name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-6 col-md-3">
                    <label for="year_level" class="form-label">Year level <span class="req" aria-hidden="true">*</span></label>
                    <select id="year_level" name="year_level" class="form-select" required<?php echo $dis; ?>>
                        <option value="">Select year</option>
                        <?php for ($i = 1; $i <= 4; $i++): ?>
                            <option value="<?php echo $i; ?>" <?php echo $sel('year_level', $i); ?>>Year <?php echo $i; ?></option>
                        <?php endfor; ?>
                    </select>
                </div>
                <div class="col-6 col-md-3">
                    <label for="section" class="form-label">Section <span class="req" aria-hidden="true">*</span></label>
                    <input type="text" id="section" name="section" class="form-control" required maxlength="10" placeholder="e.g. A" value="<?php echo $val('section'); ?>"<?php echo $dis; ?>>
                </div>
                <div class="col-6 col-md-3">
                    <label for="semester" class="form-label">Semester <span class="req" aria-hidden="true">*</span></label>
                    <select id="semester" name="semester" class="form-select" required<?php echo $dis; ?>>
                        <option value="">Select semester</option>
                        <?php foreach (['1st' => '1st semester', '2nd' => '2nd semester', 'Summer' => 'Summer'] as $v => $l): ?>
                            <option value="<?php echo $v; ?>" <?php echo $sel('semester', $v); ?>><?php echo $l; ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-6 col-md-3">
                    <label for="school_year" class="form-label">School year <span class="req" aria-hidden="true">*</span></label>
                    <select id="school_year" name="school_year" class="form-select" required<?php echo $dis; ?>>
                        <option value="">Select school year</option>
                        <?php foreach ($years as $sy): ?>
                            <option value="<?php echo h($sy); ?>" <?php echo $sel('school_year', $sy); ?>><?php echo h($sy); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-5">
                    <label for="schedule" class="form-label">Schedule <span class="help">(optional)</span></label>
                    <input type="text" id="schedule" name="schedule" class="form-control" maxlength="100" placeholder="e.g. MWF 8:00–9:00 AM" value="<?php echo $val('schedule'); ?>">
                </div>
                <div class="col-md-4">
                    <label for="room" class="form-label">Room <span class="help">(optional)</span></label>
                    <input type="text" id="room" name="room" class="form-control" maxlength="50" placeholder="e.g. Room 101" value="<?php echo $val('room'); ?>">
                </div>
                <div class="col-md-3">
                    <label for="status" class="form-label">Status</label>
                    <select id="status" name="status" class="form-select">
                        <?php foreach (['active' => 'Active', 'inactive' => 'Inactive', 'completed' => 'Completed'] as $v => $l): ?>
                            <option value="<?php echo $v; ?>" <?php echo $sel('status', $v); ?>><?php echo $l; ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <div class="form-actions">
                <button type="submit" class="btn btn-primary"><i class="fas fa-save" aria-hidden="true"></i> <?php echo $editing ? 'Save changes' : 'Save offering'; ?></button>
                <a href="manage_offerings.php" class="btn btn-outline-secondary">Cancel</a>
            </div>
        </div>
    </form>
</div>
</main>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>var fe = document.getElementById('formErrors'); if (fe) fe.focus();</script>
</body>
</html>
