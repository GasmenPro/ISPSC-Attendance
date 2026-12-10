<?php
// Bulk student import from CSV. All-or-nothing: any invalid line means nothing is saved.
require_once __DIR__ . '/../config/auth.php';
require_role('admin');

$cols = ['student_number', 'first_name', 'middle_name', 'last_name', 'email', 'password', 'course_code', 'year_level', 'section'];
$required = array_values(array_diff($cols, ['middle_name']));

if (isset($_GET['template'])) {
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="students_import_template.csv"');
    $o = fopen('php://output', 'w');
    fputcsv($o, $cols);
    fputcsv($o, ['A26-100', 'Juan', 'Santos', 'Dela Cruz', 'juan.delacruz@example.com', 'ChangeMe123', 'BSIT', '1', 'A']);
    exit;
}

$errors = []; $done = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $f = $_FILES['csv'] ?? null;
    $offering = null;
    if (!$f || $f['error'] !== UPLOAD_ERR_OK) $errors[] = 'Choose a CSV file to upload.';
    elseif ($f['size'] > 1024 * 1024) $errors[] = 'The file is larger than 1 MB.';
    elseif (strtolower(pathinfo($f['name'], PATHINFO_EXTENSION)) !== 'csv') $errors[] = 'The file must be a .csv file.';

    if (!empty($_POST['offering_id'])) {
        $st = $conn->prepare("SELECT offering_id, course_id, year_level FROM subject_offerings WHERE offering_id = ? AND status = 'active'");
        $st->bind_param('i', $_POST['offering_id']);
        $st->execute();
        $offering = $st->get_result()->fetch_assoc();
        if (!$offering) $errors[] = 'The selected offering is not active.';
    }

    $rows = [];
    if (!$errors) {
        $h = fopen($f['tmp_name'], 'r');
        $head = fgetcsv($h);
        if ($head) $head[0] = preg_replace('/^\xEF\xBB\xBF/', '', $head[0]);
        $head = array_map(fn($x) => strtolower(trim((string)$x)), $head ?: []);
        $missing = array_diff($required, $head);
        if ($missing) {
            $errors[] = 'Missing required column(s): ' . implode(', ', $missing) . '.';
        } else {
            $line = 1;
            while (($r = fgetcsv($h)) !== false) {
                $line++;
                if ($r === [null] || !array_filter($r, fn($x) => trim((string)$x) !== '')) continue;   // blank line
                if (count($r) !== count($head)) { $errors[] = "Line $line: expected " . count($head) . ' columns, found ' . count($r) . '.'; continue; }
                $rows[$line] = array_map('trim', array_combine($head, $r));
            }
        }
        fclose($h);
        if (!$errors && !$rows) $errors[] = 'The file has no student rows.';
        if (count($rows) > 500) $errors[] = 'Import at most 500 students at a time.';
    }

    if (!$errors) {
        $courses = [];
        foreach ($conn->query("SELECT course_id, UPPER(course_code) code FROM courses") as $c) $courses[$c['code']] = (int)$c['course_id'];
        $seenNum = $seenMail = [];
        $exN = $conn->prepare("SELECT 1 FROM students WHERE student_number = ?");
        $exE = $conn->prepare("SELECT 1 FROM students WHERE email = ?");
        foreach ($rows as $line => &$r) {
            $e = [];
            foreach ($required as $k) if (($r[$k] ?? '') === '') $e[] = "$k is required";
            $r['course_id'] = $courses[strtoupper($r['course_code'] ?? '')] ?? 0;
            if ($r['course_code'] !== '' && !$r['course_id']) $e[] = "course_code '{$r['course_code']}' does not exist";
            if (!ctype_digit($r['year_level']) || $r['year_level'] < 1 || $r['year_level'] > 4) $e[] = 'year_level must be 1 to 4';
            if ($r['email'] !== '' && !filter_var($r['email'], FILTER_VALIDATE_EMAIL)) $e[] = 'email is not valid';
            if ($r['password'] !== '' && strlen($r['password']) < 6) $e[] = 'password must be at least 6 characters';
            if (strlen($r['student_number']) > 20 || strlen($r['section']) > 10 || strlen($r['first_name']) > 50 || strlen($r['last_name']) > 50 || strlen($r['middle_name'] ?? '') > 50 || strlen($r['email']) > 100) $e[] = 'a value is too long';
            if ($offering && $r['course_id'] && ($r['course_id'] != $offering['course_id'] || $r['year_level'] != $offering['year_level'])) $e[] = 'course/year do not match the selected offering';
            $n = strtolower($r['student_number']); $m = strtolower($r['email']);
            if ($n !== '') {
                if (isset($seenNum[$n])) $e[] = "student_number repeats line {$seenNum[$n]}";
                $seenNum[$n] ??= $line;
                $exN->bind_param('s', $r['student_number']); $exN->execute();
                if ($exN->get_result()->num_rows) $e[] = 'student_number already exists';
            }
            if ($m !== '') {
                if (isset($seenMail[$m])) $e[] = "email repeats line {$seenMail[$m]}";
                $seenMail[$m] ??= $line;
                $exE->bind_param('s', $r['email']); $exE->execute();
                if ($exE->get_result()->num_rows) $e[] = 'email already exists';
            }
            if ($e) $errors[] = "Line $line: " . implode('; ', $e) . '.';
        }
        unset($r);
    }

    if (!$errors) {
        $conn->begin_transaction();
        try {
            $ins = $conn->prepare("INSERT INTO students (student_number, first_name, middle_name, last_name, email, password, course_id, year_level, section, status)
                VALUES (?, ?, NULLIF(?, ''), ?, ?, ?, ?, ?, ?, 'active')");
            $enr = $conn->prepare("INSERT INTO student_subject_enrollments (student_id, offering_id, enrollment_date, status) VALUES (?, ?, CURDATE(), 'enrolled')");
            foreach ($rows as $r) {
                $hash = password_hash($r['password'], PASSWORD_DEFAULT);
                $yl = (int)$r['year_level'];
                $ins->bind_param('ssssssiis', $r['student_number'], $r['first_name'], $r['middle_name'], $r['last_name'], $r['email'], $hash, $r['course_id'], $yl, $r['section']);
                $ins->execute();
                if ($offering) { $sid = $conn->insert_id; $enr->bind_param('ii', $sid, $offering['offering_id']); $enr->execute(); }
            }
            $conn->commit();
            $done = count($rows);
        } catch (Throwable $t) {
            $conn->rollback();
            $errors[] = 'Nothing was saved because the database rejected a row. Check for duplicates and try again.';
        }
    }
}
$offerings = $conn->query("SELECT so.offering_id, s.subject_code, c.course_code, so.year_level, so.section FROM subject_offerings so
    JOIN subjects s ON s.subject_id = so.subject_id JOIN courses c ON c.course_id = so.course_id WHERE so.status = 'active' ORDER BY s.subject_code")->fetch_all(MYSQLI_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php include __DIR__ . '/../includes/ui_assets.php'; ?>
    <title>Import students | ISPSC Attendance</title>
</head>
<body>
<?php include 'includes/navbar.php'; include 'includes/sidebar.php'; ?>

<main id="mainContent">
<div class="page">
    <div class="page-head">
        <div class="page-head-main">
            <ol class="crumbs"><li><a href="manage_students.php">Students</a></li><li aria-current="page">Import CSV</li></ol>
            <h1 class="page-title">Import students from CSV</h1>
            <p class="page-sub">Add many students at once. They stay in the order of the rows in your file, in every list, report and export. If any line has a problem, nothing is imported and every problem is listed so you can fix the file and try again.</p>
        </div>
    </div>

    <?php if ($done !== null): ?>
        <div class="alert alert-success" role="status"><i class="fas fa-circle-check me-2" aria-hidden="true"></i><?php echo (int)$done; ?> student<?php echo $done == 1 ? '' : 's'; ?> imported<?php echo !empty($offering) ? ' and enrolled' : ''; ?>.
            <a href="manage_students.php" class="alert-link ms-1">View students</a></div>
    <?php endif; ?>
    <?php if ($errors): ?>
        <div class="alert alert-danger" role="alert" id="formErrors" tabindex="-1"><strong>Nothing was imported.</strong> Fix these and upload the file again:
            <ul class="mb-0 mt-1"><?php foreach ($errors as $e): ?><li><?php echo h($e); ?></li><?php endforeach; ?></ul></div>
    <?php endif; ?>

    <div class="row g-3 align-items-start">
        <div class="col-lg-7 order-lg-1 order-2">
            <form method="post" enctype="multipart/form-data" class="panel">
                <?php echo csrf_field(); ?>
                <div class="panel-head"><h2 class="panel-title">Upload</h2></div>
                <div class="panel-body">
                    <div class="mb-3">
                        <label for="csv" class="form-label">CSV file <span class="req" aria-hidden="true">*</span></label>
                        <input type="file" id="csv" name="csv" accept=".csv,text/csv" class="form-control" required aria-describedby="csvHelp">
                        <div id="csvHelp" class="form-text">One .csv file, up to 1 MB and 500 students. The first row must be the header.</div>
                    </div>
                    <div class="mb-1">
                        <label for="offering_id" class="form-label">Also enroll them in a subject offering <span class="help">(optional)</span></label>
                        <select id="offering_id" name="offering_id" class="form-select" aria-describedby="offHelp">
                            <option value="">Do not enroll anyone</option>
                            <?php foreach ($offerings as $o): ?>
                                <option value="<?php echo (int)$o['offering_id']; ?>"><?php echo h("{$o['subject_code']} ({$o['course_code']} {$o['year_level']}-{$o['section']})"); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <div id="offHelp" class="form-text">Every student’s course and year must match the offering.</div>
                    </div>
                    <div class="form-actions">
                        <button class="btn btn-primary" type="submit"><i class="fas fa-upload" aria-hidden="true"></i> Import students</button>
                        <a class="btn btn-outline-secondary" href="manage_students.php">Cancel</a>
                    </div>
                </div>
            </form>
        </div>
        <div class="col-lg-5 order-lg-2 order-1">
            <section class="panel" aria-labelledby="h-cols">
                <div class="panel-head"><h2 class="panel-title" id="h-cols">File format</h2></div>
                <div class="panel-body">
                    <p class="mb-2"><strong>Required columns</strong></p>
                    <p class="text-break-any"><code><?php echo h(implode(', ', $required)); ?></code></p>
                    <p class="mb-2"><strong>Optional</strong></p>
                    <p><code>middle_name</code> — the column must exist; the value may be empty.</p>
                    <ul class="help ps-3 mb-3">
                        <li><code>course_code</code> must match an existing course, such as BSIT.</li>
                        <li><code>year_level</code> is 1 to 4.</li>
                        <li>Passwords are at least 6 characters and are stored hashed.</li>
                    </ul>
                    <a class="btn btn-outline-primary btn-sm" href="?template=1"><i class="fas fa-download" aria-hidden="true"></i> Download header and example</a>
                </div>
            </section>
        </div>
    </div>
</div>
</main>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>var fe = document.getElementById('formErrors'); if (fe) fe.focus();</script>
</body>
</html>
