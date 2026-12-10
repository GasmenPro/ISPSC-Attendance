<?php
require_once __DIR__ . '/../config/auth.php';
require_role('admin');

// Check if user is logged in as admin
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    header("Location: ../index.php");
    exit();
}

require_once '../config/db.php';

// Get pre-selected values from URL
$pre_course_id = isset($_GET['course_id']) ? intval($_GET['course_id']) : 0;
$pre_year_level = isset($_GET['year_level']) ? intval($_GET['year_level']) : 0;
$pre_section = isset($_GET['section']) ? $_GET['section'] : '';

// Get all courses for dropdown
$courses_query = "SELECT course_id, course_code, course_name FROM courses ORDER BY course_code";
$courses_result = $conn->query($courses_query);
$courses = [];
while ($row = $courses_result->fetch_assoc()) {
    $courses[] = $row;
}

// Process form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $student_number = trim($_POST['student_number'] ?? '');
    $first_name = trim($_POST['first_name'] ?? '');
    $middle_name = trim($_POST['middle_name'] ?? '');
    $last_name = trim($_POST['last_name'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $password = password_hash($_POST['password'] ?? '', PASSWORD_DEFAULT);
    $course_id = intval($_POST['course_id'] ?? 0);
    $year_level = intval($_POST['year_level'] ?? 0);
    $section = trim($_POST['section'] ?? '');
    $status = in_array($_POST['status'] ?? '', ['active', 'inactive'], true) ? $_POST['status'] : 'active';
    
    // Validate
    $errors = [];
    
    if (empty($student_number)) $errors[] = "Student number is required";
    if (empty($first_name)) $errors[] = "First name is required";
    if (empty($last_name)) $errors[] = "Last name is required";
    if (empty($email)) $errors[] = "Email is required";
    if (empty($_POST['password'])) $errors[] = "Password is required";
    if (empty($course_id)) $errors[] = "Course is required";
    if (empty($year_level)) $errors[] = "Year level is required";
    if (empty($section)) $errors[] = "Section is required";
    if (($_POST['password'] ?? '') !== ($_POST['confirm_password'] ?? '')) $errors[] = "Passwords do not match";
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = "Email is not valid";
    if ($year_level < 1 || $year_level > 4) $errors[] = "Year level must be 1 to 4";
    if (strlen($_POST['password'] ?? '') > 0 && strlen($_POST['password'] ?? '') < 6) $errors[] = "Password must be at least 6 characters";
    $c = $conn->prepare("SELECT 1 FROM courses WHERE course_id = ?"); $c->bind_param("i", $course_id); $c->execute();
    if ($course_id && !$c->get_result()->num_rows) $errors[] = "Course not found";
    
    // Check if student number exists
    if (empty($errors)) {
        $check_query = "SELECT student_id FROM students WHERE student_number = ? OR email = ?";
        $check_stmt = $conn->prepare($check_query);
        $check_stmt->bind_param("ss", $student_number, $email);
        $check_stmt->execute();
        $check_result = $check_stmt->get_result();
        
        if ($check_result->num_rows > 0) {
            $errors[] = "Student number or email already exists";
        }
        $check_stmt->close();
    }
    
    // If no errors, insert
    if (empty($errors)) {
        $insert_query = "INSERT INTO students (
            student_number, first_name, middle_name, last_name, email, password,
            course_id, year_level, section, status, created_at
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())";
        
        $insert_stmt = $conn->prepare($insert_query);
        $insert_stmt->bind_param(
            "ssssssiiss",
            $student_number, $first_name, $middle_name, $last_name, $email, $password,
            $course_id, $year_level, $section, $status
        );
        
        if ($insert_stmt->execute()) {
            $_SESSION['success'] = "Student added successfully!";
            header("Location: view_students.php?course_id=$course_id&year_level=$year_level&section=" . urlencode($section));
            exit();
        } else {
            $errors[] = "Failed to add student: " . $conn->error;
        }
        $insert_stmt->close();
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php include __DIR__ . '/../includes/ui_assets.php'; ?>
    <title>Add student | ISPSC Attendance</title>
</head>
<body>
<?php include 'includes/navbar.php'; include 'includes/sidebar.php';
$back_qs = http_build_query(['course_id' => $pre_course_id, 'year_level' => $pre_year_level, 'section' => $pre_section]);
$back = $pre_course_id ? "view_students.php?$back_qs" : 'manage_students.php';
$old = fn($k) => h($_POST[$k] ?? '');
?>

<main id="mainContent">
<div class="page">
    <div class="page-head">
        <div class="page-head-main">
            <ol class="crumbs"><li><a href="manage_students.php">Students</a></li><li aria-current="page">Add student</li></ol>
            <h1 class="page-title">Add student</h1>
            <p class="page-sub">Fields marked <span class="req" aria-hidden="true">*</span><span class="visually-hidden">with an asterisk</span> are required. The student signs in with their student number and this password.</p>
        </div>
    </div>

    <?php if (!empty($errors)): ?>
        <div class="alert alert-danger" role="alert" id="formErrors" tabindex="-1">
            <strong>Please fix the following:</strong>
            <ul class="mb-0 mt-1"><?php foreach ($errors as $e): ?><li><?php echo h($e); ?></li><?php endforeach; ?></ul>
        </div>
    <?php endif; ?>

    <form method="post" class="panel" novalidate>
        <?php echo csrf_field(); ?>
        <div class="panel-body">
            <div class="row g-3">
                <div class="col-md-6">
                    <label for="student_number" class="form-label">Student number <span class="req" aria-hidden="true">*</span></label>
                    <input type="text" id="student_number" name="student_number" class="form-control" required autocomplete="off" value="<?php echo $old('student_number'); ?>">
                </div>
                <div class="col-md-6">
                    <label for="email" class="form-label">Email <span class="req" aria-hidden="true">*</span></label>
                    <input type="email" id="email" name="email" class="form-control" required autocomplete="off" value="<?php echo $old('email'); ?>">
                </div>
                <div class="col-md-4">
                    <label for="first_name" class="form-label">First name <span class="req" aria-hidden="true">*</span></label>
                    <input type="text" id="first_name" name="first_name" class="form-control" required value="<?php echo $old('first_name'); ?>">
                </div>
                <div class="col-md-4">
                    <label for="middle_name" class="form-label">Middle name</label>
                    <input type="text" id="middle_name" name="middle_name" class="form-control" value="<?php echo $old('middle_name'); ?>">
                </div>
                <div class="col-md-4">
                    <label for="last_name" class="form-label">Last name <span class="req" aria-hidden="true">*</span></label>
                    <input type="text" id="last_name" name="last_name" class="form-control" required value="<?php echo $old('last_name'); ?>">
                </div>
                <div class="col-md-6">
                    <label for="password" class="form-label">Password <span class="req" aria-hidden="true">*</span></label>
                    <input type="password" id="password" name="password" class="form-control" required autocomplete="new-password" aria-describedby="pwHelp">
                    <div id="pwHelp" class="form-text">At least 6 characters.</div>
                </div>
                <div class="col-md-6">
                    <label for="confirm_password" class="form-label">Confirm password <span class="req" aria-hidden="true">*</span></label>
                    <input type="password" id="confirm_password" name="confirm_password" class="form-control" required autocomplete="new-password">
                </div>
                <div class="col-md-4">
                    <label for="course_id" class="form-label">Course <span class="req" aria-hidden="true">*</span></label>
                    <select id="course_id" name="course_id" class="form-select" required>
                        <option value="">Select course</option>
                        <?php foreach ($courses as $c): ?>
                            <option value="<?php echo (int)$c['course_id']; ?>" <?php echo ($pre_course_id == $c['course_id'] || (($_POST['course_id'] ?? '') == $c['course_id'])) ? 'selected' : ''; ?>><?php echo h($c['course_code'] . ' — ' . $c['course_name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-4 col-6">
                    <label for="year_level" class="form-label">Year level <span class="req" aria-hidden="true">*</span></label>
                    <select id="year_level" name="year_level" class="form-select" required>
                        <option value="">Select year</option>
                        <?php for ($i = 1; $i <= 4; $i++): ?>
                            <option value="<?php echo $i; ?>" <?php echo ($pre_year_level == $i || (($_POST['year_level'] ?? '') == $i)) ? 'selected' : ''; ?>>Year <?php echo $i; ?></option>
                        <?php endfor; ?>
                    </select>
                </div>
                <div class="col-md-4 col-6">
                    <label for="section" class="form-label">Section <span class="req" aria-hidden="true">*</span></label>
                    <input type="text" id="section" name="section" class="form-control" required maxlength="10" placeholder="e.g. A" value="<?php echo isset($_POST['section']) ? $old('section') : h($pre_section); ?>">
                </div>
                <div class="col-md-4">
                    <label for="status" class="form-label">Status</label>
                    <select id="status" name="status" class="form-select">
                        <option value="active" <?php echo (($_POST['status'] ?? 'active') === 'active') ? 'selected' : ''; ?>>Active</option>
                        <option value="inactive" <?php echo (($_POST['status'] ?? '') === 'inactive') ? 'selected' : ''; ?>>Inactive (cannot sign in)</option>
                    </select>
                </div>
            </div>
            <div class="form-actions">
                <button type="submit" class="btn btn-primary"><i class="fas fa-save" aria-hidden="true"></i> Add student</button>
                <a href="<?php echo h($back); ?>" class="btn btn-outline-secondary">Cancel</a>
            </div>
        </div>
    </form>
</div>
</main>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>var fe = document.getElementById('formErrors'); if (fe) fe.focus();</script>
</body>
</html>
