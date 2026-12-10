<?php
// Account recovery for one student: details, reactivation and password reset. It only ever writes the columns
// named below, so the student keeps their id (and therefore their QR code), photo, class placement,
// enrollments and attendance.
require_once __DIR__ . '/../config/auth.php';
require_role('admin');

$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT) ?: 0;   // only the URL picks the record
$st = $conn->prepare("SELECT s.student_number, s.first_name, s.middle_name, s.last_name, s.email, s.status, s.profile_picture,
        s.course_id, s.year_level, s.section, c.course_code, c.course_name
    FROM students s JOIN courses c ON c.course_id = s.course_id
    WHERE s.student_id = ? AND s.deleted_at IS NULL");
$st->bind_param('i', $id);
$st->execute();
$student = $st->get_result()->fetch_assoc();
if (!$student) {
    $_SESSION['error'] = 'That student was not found.';
    header('Location: manage_students.php');
    exit;
}
$full = trim($student['first_name'] . ' ' . $student['last_name']);
$class = $student['course_code'] . ' ' . $student['year_level'] . '-' . $student['section'];
$back = 'view_students.php?' . http_build_query(['course_id' => $student['course_id'], 'year_level' => $student['year_level'], 'section' => $student['section']]);
$done = function (string $message) use ($back) {
    $_SESSION['success'] = $message;
    header("Location: $back");
    exit;
};

$form = $student;   // what the details form shows
$errors = [];
$failed = 'Not saved.';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'details') {
        // name => [label, longest value the column holds, required]
        $fields = [
            'student_number' => ['Student number', 20, true], 'first_name' => ['First name', 50, true],
            'middle_name' => ['Middle name', 50, false], 'last_name' => ['Last name', 50, true], 'email' => ['Email', 100, true],
        ];
        $v = [];
        foreach ($fields as $name => [$label, $max, $required]) {
            $raw = $_POST[$name] ?? null;
            if (!is_string($raw) || !mb_check_encoding($raw, 'UTF-8')) { $errors[] = "$label is missing or not valid text"; $v[$name] = ''; continue; }
            $v[$name] = trim($raw);
            if ($required && $v[$name] === '') $errors[] = "$label is required";
            elseif (mb_strlen($v[$name]) > $max) $errors[] = "$label must be $max characters or fewer";
        }
        if ($v['email'] !== '' && !filter_var($v['email'], FILTER_VALIDATE_EMAIL)) $errors[] = 'Email is not valid';
        $status = $_POST['status'] ?? null;
        if (!in_array($status, ['active', 'inactive'], true)) $errors[] = 'Choose Active or Inactive';
        $form = array_merge($form, $v, ['status' => is_string($status) ? $status : $student['status']]);

        // Sign-in accepts either a student number or an email, so neither may match anything of another account.
        if (!$errors) {
            $dup = $conn->prepare("SELECT SUM(student_number = ? OR email = ?) AS number_taken, SUM(student_number = ? OR email = ?) AS email_taken
                FROM students WHERE student_id <> ?");
            $dup->bind_param('ssssi', $v['student_number'], $v['student_number'], $v['email'], $v['email'], $id);
            $dup->execute();
            $taken = $dup->get_result()->fetch_assoc();
            if ($taken['number_taken'] > 0) $errors[] = 'That student number is already used by another account';
            if ($taken['email_taken'] > 0) $errors[] = 'That email is already used by another account';

            // Sign-in looks at students before admins, so taking an admin's username or email would lock that admin out.
            // Only changed values are checked; the comparison is the database's own, as at sign-in.
            $clash = $conn->prepare("SELECT 1 FROM admins WHERE username = ? OR email = ?");
            foreach (['student_number' => 'student number', 'email' => 'email'] as $name => $label) {
                if (mb_strtolower($v[$name]) === mb_strtolower($student[$name])) continue;
                $clash->bind_param('ss', $v[$name], $v[$name]);
                $clash->execute();
                if ($clash->get_result()->num_rows) $errors[] = "That $label is already used by an administrator account";
            }
        }
        if (!$errors) {
            $middle = $v['middle_name'] !== '' ? $v['middle_name'] : null;
            try {
                $up = $conn->prepare("UPDATE students SET student_number = ?, first_name = ?, middle_name = ?, last_name = ?, email = ?, status = ?
                    WHERE student_id = ? AND deleted_at IS NULL");
                $up->bind_param('ssssssi', $v['student_number'], $v['first_name'], $middle, $v['last_name'], $v['email'], $status, $id);
                $up->execute();
                $done("Saved changes to {$v['first_name']} {$v['last_name']}.");
            } catch (mysqli_sql_exception $ex) {
                if ($ex->getCode() !== 1062) throw $ex;   // taken a moment ago by someone else
                $errors[] = 'That student number or email is already used by another account';
            }
        }
    } elseif ($action === 'reactivate') {
        $up = $conn->prepare("UPDATE students SET status = 'active' WHERE student_id = ? AND deleted_at IS NULL");
        $up->bind_param('i', $id);
        $up->execute();
        $done("$full's account is active again. They can sign in.");
    } elseif ($action === 'password') {
        $failed = 'Password not changed.';
        $new = $_POST['new_password'] ?? null;
        $again = $_POST['confirm_password'] ?? null;
        if (!is_string($new) || !is_string($again)) $errors[] = 'Enter the new password twice';
        elseif ($new === '') $errors[] = 'Enter a new password to reset it';
        elseif (strlen($new) < 6) $errors[] = 'Password must be at least 6 characters';
        // bcrypt only reads the first 72 bytes; refuse rather than silently ignore the rest.
        elseif (strlen($new) > 72) $errors[] = 'Password is too long: use 72 characters or fewer (accented letters and emoji count as more than one)';
        elseif (str_contains($new, "\0")) $errors[] = 'Password contains a character that cannot be used';
        elseif ($new !== $again) $errors[] = 'The two passwords do not match';
        if (!$errors) {
            $hash = password_hash($new, PASSWORD_DEFAULT);
            $up = $conn->prepare("UPDATE students SET password = ? WHERE student_id = ? AND deleted_at IS NULL");
            $up->bind_param('si', $hash, $id);
            $up->execute();
            $done("Password reset for $full. Their old password no longer works.");
        }
    } else {
        $errors[] = 'Unknown action';
    }
}
$old = fn(string $k) => h((string)($form[$k] ?? ''));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php include __DIR__ . '/../includes/ui_assets.php'; ?>
    <title>Edit student | ISPSC Attendance</title>
</head>
<body>
<?php include 'includes/navbar.php'; include 'includes/sidebar.php'; ?>
<main id="mainContent">
<div class="page">
    <div class="page-head">
        <div class="page-head-main">
            <ol class="crumbs"><li><a href="manage_students.php">Students</a></li><li><a href="<?php echo h($back); ?>"><?php echo h($class); ?></a></li><li aria-current="page">Edit</li></ol>
            <h1 class="page-title">Edit student</h1>
            <p class="page-sub text-break-any"><?php echo h($full . ' · ' . $student['student_number']); ?></p>
        </div>
    </div>

    <?php if ($errors): ?>
        <div class="alert alert-danger form-narrow" role="alert" id="formErrors" tabindex="-1">
            <strong><?php echo $failed; ?></strong>
            <ul class="mb-0 mt-1"><?php foreach ($errors as $e): ?><li><?php echo h($e); ?></li><?php endforeach; ?></ul>
        </div>
    <?php endif; ?>

    <?php if ($student['status'] !== 'active'): ?>
        <form method="post" class="alert alert-warning form-narrow">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action" value="reactivate">
            <p class="mb-2"><strong>This account is inactive.</strong> The student cannot sign in and their QR code is refused.</p>
            <button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-user-check" aria-hidden="true"></i> Reactivate account</button>
        </form>
    <?php endif; ?>

    <form method="post" class="panel form-narrow mb-3" novalidate aria-labelledby="h-details">
        <?php echo csrf_field(); ?>
        <input type="hidden" name="action" value="details">
        <div class="panel-head"><h2 class="panel-title" id="h-details">Account details</h2></div>
        <div class="panel-body">
            <div class="row g-3">
                <div class="col-sm-6">
                    <label for="student_number" class="form-label">Student number <span class="req" aria-hidden="true">*</span></label>
                    <input type="text" id="student_number" name="student_number" class="form-control" required maxlength="20" autocomplete="off" value="<?php echo $old('student_number'); ?>">
                </div>
                <div class="col-sm-6">
                    <label for="email" class="form-label">Email <span class="req" aria-hidden="true">*</span></label>
                    <input type="email" id="email" name="email" class="form-control" required maxlength="100" autocomplete="off" value="<?php echo $old('email'); ?>">
                </div>
                <div class="col-sm-4">
                    <label for="first_name" class="form-label">First name <span class="req" aria-hidden="true">*</span></label>
                    <input type="text" id="first_name" name="first_name" class="form-control" required maxlength="50" autocomplete="off" value="<?php echo $old('first_name'); ?>">
                </div>
                <div class="col-sm-4">
                    <label for="middle_name" class="form-label">Middle name</label>
                    <input type="text" id="middle_name" name="middle_name" class="form-control" maxlength="50" autocomplete="off" value="<?php echo $old('middle_name'); ?>">
                </div>
                <div class="col-sm-4">
                    <label for="last_name" class="form-label">Last name <span class="req" aria-hidden="true">*</span></label>
                    <input type="text" id="last_name" name="last_name" class="form-control" required maxlength="50" autocomplete="off" value="<?php echo $old('last_name'); ?>">
                </div>
                <div class="col-sm-6">
                    <label for="status" class="form-label">Account status</label>
                    <select id="status" name="status" class="form-select">
                        <option value="active" <?php echo $form['status'] === 'active' ? 'selected' : ''; ?>>Active (can sign in)</option>
                        <option value="inactive" <?php echo $form['status'] === 'inactive' ? 'selected' : ''; ?>>Inactive (cannot sign in)</option>
                    </select>
                </div>
            </div>
            <p class="help mt-3 mb-0"><strong>Class:</strong> <?php echo h($student['course_code'] . ' — ' . $student['course_name']); ?>, Year <?php echo (int)$student['year_level']; ?>, Section <?php echo h($student['section']); ?>. Class, enrollments, attendance, photo and QR code stay as they are.</p>
            <div class="form-actions">
                <button type="submit" class="btn btn-primary"><i class="fas fa-save" aria-hidden="true"></i> Save changes</button>
                <a href="<?php echo h($back); ?>" class="btn btn-outline-secondary">Cancel</a>
            </div>
        </div>
    </form>

    <form method="post" class="panel form-narrow" novalidate aria-labelledby="h-password"
          data-confirm="Reset the password for <?php echo h($full); ?>? Their old password will stop working." data-confirm-label="Reset password">
        <?php echo csrf_field(); ?>
        <input type="hidden" name="action" value="password">
        <div class="panel-head"><h2 class="panel-title" id="h-password">Reset password</h2></div>
        <div class="panel-body">
            <p class="help" id="pwHelp">Only if the student forgot it. Use 6 to 72 characters, then tell the student the new password.</p>
            <div class="row g-3">
                <div class="col-sm-6">
                    <label for="new_password" class="form-label">New password</label>
                    <input type="password" id="new_password" name="new_password" class="form-control" autocomplete="new-password" aria-describedby="pwHelp">
                </div>
                <div class="col-sm-6">
                    <label for="confirm_password" class="form-label">Confirm new password</label>
                    <input type="password" id="confirm_password" name="confirm_password" class="form-control" autocomplete="new-password">
                </div>
            </div>
            <div class="form-actions">
                <button type="submit" class="btn btn-outline-danger"><i class="fas fa-key" aria-hidden="true"></i> Reset password</button>
            </div>
        </div>
    </form>
</div>
</main>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="<?php echo h(APP_BASE); ?>/assets/js/ui.js"></script>
<script>var fe = document.getElementById('formErrors'); if (fe) fe.focus();</script>
</body>
</html>
