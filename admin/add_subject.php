<?php
require_once __DIR__ . '/../config/auth.php';
require_role('admin');

// Check if user is logged in as admin
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    header("Location: ../index.php");
    exit();
}

require_once '../config/db.php';

$errors = [];

// add_subject.php adds a subject; add_subject.php?id=N edits it. Editing keeps the same subject_id,
// so its offerings, enrollments and attendance stay attached.
$editing = isset($_GET['id']);
$id = 0;
$subject = ['subject_code' => '', 'subject_name' => '', 'description' => '', 'units' => 3];
if ($editing) {
    $id = filter_var($_GET['id'], FILTER_VALIDATE_INT) ?: 0;
    $st = $conn->prepare("SELECT subject_code, subject_name, description, units FROM subjects WHERE subject_id = ?");
    $st->bind_param("i", $id);
    $st->execute();
    $subject = $st->get_result()->fetch_assoc();
    if (!$subject) {
        $_SESSION['error'] = "That subject was not found.";
        header("Location: manage_subjects.php");
        exit();
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $in = fn(string $k) => is_string($_POST[$k] ?? null) ? trim($_POST[$k]) : '';
    $subject_code = $in('subject_code');
    $subject_name = $in('subject_name');
    $description = $in('description');
    $units = filter_var($_POST['units'] ?? null, FILTER_VALIDATE_INT) ?: 0;
    $subject = compact('subject_code', 'subject_name', 'description', 'units');   // refill the form on error

    // Validate
    if ($subject_code === '') $errors[] = "Subject code is required";
    elseif (mb_strlen($subject_code) > 20) $errors[] = "Subject code must be 20 characters or fewer";
    if ($subject_name === '') $errors[] = "Subject name is required";
    elseif (mb_strlen($subject_name) > 100) $errors[] = "Subject name must be 100 characters or fewer";
    if (strlen($description) > 60000) $errors[] = "Description is too long";
    if ($units < 1 || $units > 6) $errors[] = "Units must be between 1 and 6";

    // Check if another subject already uses this code
    if (empty($errors)) {
        $check_stmt = $conn->prepare("SELECT subject_id FROM subjects WHERE subject_code = ? AND subject_id <> ?");
        $check_stmt->bind_param("si", $subject_code, $id);
        $check_stmt->execute();
        if ($check_stmt->get_result()->num_rows > 0) $errors[] = "Subject code already exists";
        $check_stmt->close();
    }

    if (empty($errors)) {
        if ($editing) {
            $save = $conn->prepare("UPDATE subjects SET subject_code = ?, subject_name = ?, description = ?, units = ? WHERE subject_id = ?");
            $save->bind_param("sssii", $subject_code, $subject_name, $description, $units, $id);
        } else {
            $save = $conn->prepare("INSERT INTO subjects (subject_code, subject_name, description, units) VALUES (?, ?, ?, ?)");
            $save->bind_param("sssi", $subject_code, $subject_name, $description, $units);
        }
        $save->execute();
        $save->close();
        $_SESSION['success'] = $editing ? "Subject updated." : "Subject added successfully!";
        header("Location: manage_subjects.php");
        exit();
    }
}
$heading = $editing ? 'Edit subject' : 'Add subject';

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php include __DIR__ . '/../includes/ui_assets.php'; ?>
    <title><?php echo $heading; ?> | ISPSC Attendance</title>
</head>
<body>
<?php include 'includes/navbar.php'; include 'includes/sidebar.php'; $old = fn($k) => h((string)($subject[$k] ?? '')); ?>

<main id="mainContent">
<div class="page">
    <div class="page-head">
        <div class="page-head-main">
            <ol class="crumbs"><li><a href="manage_subjects.php">Subjects</a></li><li aria-current="page"><?php echo $heading; ?></li></ol>
            <h1 class="page-title"><?php echo $heading; ?></h1>
            <p class="page-sub">Fields marked <span class="req" aria-hidden="true">*</span><span class="visually-hidden">with an asterisk</span> are required.</p>
        </div>
    </div>

    <?php if (!empty($errors)): ?>
        <div class="alert alert-danger" role="alert" id="formErrors" tabindex="-1">
            <strong>Please fix the following:</strong>
            <ul class="mb-0 mt-1"><?php foreach ($errors as $e): ?><li><?php echo h($e); ?></li><?php endforeach; ?></ul>
        </div>
    <?php endif; ?>

    <form method="post" class="panel form-narrow" novalidate>
        <?php echo csrf_field(); ?>
        <div class="panel-body">
            <div class="mb-3">
                <label for="subject_code" class="form-label">Subject code <span class="req" aria-hidden="true">*</span></label>
                <input type="text" id="subject_code" name="subject_code" class="form-control" required maxlength="20" placeholder="e.g. IT 101" value="<?php echo $old('subject_code'); ?>">
            </div>
            <div class="mb-3">
                <label for="subject_name" class="form-label">Subject name <span class="req" aria-hidden="true">*</span></label>
                <input type="text" id="subject_name" name="subject_name" class="form-control" required maxlength="100" placeholder="e.g. Introduction to Computing" value="<?php echo $old('subject_name'); ?>">
            </div>
            <div class="mb-3">
                <label for="description" class="form-label">Description <span class="help">(optional)</span></label>
                <textarea id="description" name="description" class="form-control" rows="3"><?php echo $old('description'); ?></textarea>
            </div>
            <div class="mb-1">
                <label for="units" class="form-label">Units <span class="req" aria-hidden="true">*</span></label>
                <select id="units" name="units" class="form-select" required>
                    <option value="">Select units</option>
                    <?php for ($i = 1; $i <= 6; $i++): ?>
                        <option value="<?php echo $i; ?>" <?php echo (int)$subject['units'] === $i ? 'selected' : ''; ?>><?php echo $i; ?> unit<?php echo $i > 1 ? 's' : ''; ?></option>
                    <?php endfor; ?>
                </select>
            </div>
            <div class="form-actions">
                <button type="submit" class="btn btn-primary"><i class="fas fa-save" aria-hidden="true"></i> <?php echo $editing ? 'Save changes' : 'Save subject'; ?></button>
                <a href="manage_subjects.php" class="btn btn-outline-secondary">Cancel</a>
            </div>
        </div>
    </form>
</div>
</main>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>var fe = document.getElementById('formErrors'); if (fe) fe.focus();</script>
</body>
</html>
