<?php
require_once __DIR__ . '/../config/auth.php';
require_role('student');
$student_id = (int)$_SESSION['user_id'];
$success = $error = '';

function load_student(mysqli $conn, int $id): array {
    $st = $conn->prepare("SELECT s.*, CONCAT(s.first_name, ' ', s.last_name) AS fullname, c.course_code, c.course_name
        FROM students s JOIN courses c ON c.course_id = s.course_id WHERE s.student_id = ?");
    $st->bind_param('i', $id);
    $st->execute();
    return $st->get_result()->fetch_assoc();
}
$student = load_student($conn, $student_id);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    if (isset($_POST['update_photo'])) {
        $pic = save_profile_photo($_FILES['photo'] ?? null, $error);
        if ($pic) {
            $st = $conn->prepare("UPDATE students SET profile_picture = ? WHERE student_id = ?");
            $st->bind_param('si', $pic, $student_id);
            $st->execute();
            if ($student['profile_picture'] && is_file(photo_dir() . $student['profile_picture'])) unlink(photo_dir() . $student['profile_picture']);
            $success = 'Profile photo updated.';
        } elseif (!$error) {
            $error = 'Choose a photo first.';
        }
    } elseif (isset($_POST['update_profile'])) {
        $email = trim($_POST['email'] ?? '');
        $st = $conn->prepare("SELECT 1 FROM students WHERE email = ? AND student_id <> ?");
        $st->bind_param('si', $email, $student_id);
        $st->execute();
        $taken = $st->get_result()->num_rows > 0;
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Please enter a valid email address.';
        } elseif ($taken) {
            $error = 'That email is already in use by another account.';
        } else {
            $st = $conn->prepare("UPDATE students SET email = ? WHERE student_id = ?");
            $st->bind_param('si', $email, $student_id);
            $st->execute();
            $success = 'Email updated successfully.';
        }
    } elseif (isset($_POST['change_password'])) {
        $new = $_POST['new_password'] ?? '';
        if (!password_verify($_POST['old_password'] ?? '', $student['password'])) {
            $error = 'Current password is incorrect.';
        } elseif (strlen($new) < 6) {
            $error = 'New password must be at least 6 characters.';
        } elseif ($new !== ($_POST['confirm_password'] ?? '')) {
            $error = 'New passwords do not match.';
        } else {
            $hash = password_hash($new, PASSWORD_DEFAULT);
            $st = $conn->prepare("UPDATE students SET password = ? WHERE student_id = ?");
            $st->bind_param('si', $hash, $student_id);
            $st->execute();
            $success = 'Password changed successfully.';
        }
    }
    $student = load_student($conn, $student_id);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php include __DIR__ . '/../includes/ui_assets.php'; ?>
    <title>My profile | ISPSC Attendance</title>
</head>
<body>
<?php include 'includes/navbar.php'; ?>
<main class="stu-main" id="main">
    <div class="page-head">
        <div class="page-head-main">
            <h1 class="page-title">My profile</h1>
            <p class="page-sub">Update your photo, email and password. Your name, course, year and section can only be changed by an administrator.</p>
        </div>
    </div>

    <?php if ($success): ?><div class="alert alert-success" role="status"><i class="fas fa-circle-check me-2" aria-hidden="true"></i><?php echo h($success); ?></div><?php endif; ?>
    <?php if ($error): ?><div class="alert alert-danger" role="alert"><i class="fas fa-circle-exclamation me-2" aria-hidden="true"></i><?php echo h($error); ?></div><?php endif; ?>

    <div class="row g-3 align-items-start">
        <div class="col-lg-5">
            <section class="panel" aria-labelledby="h-info">
                <div class="panel-body">
                    <div class="d-flex align-items-center gap-3 mb-3">
                        <?php echo avatar($student['profile_picture'], $student['fullname'], 80); ?>
                        <div class="minw-0">
                            <h2 class="panel-title text-break-any" id="h-info"><?php echo h($student['fullname']); ?></h2>
                            <span class="status status-<?php echo h($student['status']); ?> mt-1"><?php echo h(ucfirst($student['status'])); ?></span>
                        </div>
                    </div>
                    <dl class="facts">
                        <dt>Student number</dt><dd><?php echo h($student['student_number']); ?></dd>
                        <dt>Email</dt><dd><?php echo h($student['email']); ?></dd>
                        <dt>Course</dt><dd><?php echo h($student['course_name']); ?></dd>
                        <dt>Year and section</dt><dd>Year <?php echo h($student['year_level']); ?> · Section <?php echo h($student['section']); ?></dd>
                        <dt>Registered</dt><dd><?php echo h(date('M j, Y', strtotime($student['created_at']))); ?></dd>
                    </dl>
                </div>
            </section>
        </div>

        <div class="col-lg-7 stack">
            <form method="post" enctype="multipart/form-data" class="panel" aria-labelledby="h-photo">
                <?php echo csrf_field(); ?>
                <div class="panel-head"><h2 class="panel-title" id="h-photo">Profile photo</h2></div>
                <div class="panel-body">
                    <p class="panel-note">Your instructor compares this photo with you when they take attendance, so use a clear photo of your face.</p>
                    <label for="photo" class="form-label">Choose a photo</label>
                    <input type="file" id="photo" name="photo" class="form-control" accept="image/jpeg,image/png,image/webp" required aria-describedby="photoHelp">
                    <div id="photoHelp" class="form-text">JPG, PNG or WebP, up to 2 MB.</div>
                    <div class="form-actions"><button type="submit" name="update_photo" class="btn btn-primary"><i class="fas fa-upload" aria-hidden="true"></i> Upload photo</button></div>
                </div>
            </form>

            <form method="post" class="panel" aria-labelledby="h-email">
                <?php echo csrf_field(); ?>
                <div class="panel-head"><h2 class="panel-title" id="h-email">Email</h2></div>
                <div class="panel-body">
                    <label for="email" class="form-label">Email address</label>
                    <input type="email" id="email" name="email" class="form-control" value="<?php echo h($student['email']); ?>" required autocomplete="email" aria-describedby="emailHelp">
                    <div id="emailHelp" class="form-text">Used for your account. Sign in with your student number.</div>
                    <div class="form-actions"><button type="submit" name="update_profile" class="btn btn-primary"><i class="fas fa-save" aria-hidden="true"></i> Save email</button></div>
                </div>
            </form>

            <form method="post" class="panel" aria-labelledby="h-pw">
                <?php echo csrf_field(); ?>
                <div class="panel-head"><h2 class="panel-title" id="h-pw">Change password</h2></div>
                <div class="panel-body">
                    <div class="mb-3">
                        <label for="oldPw" class="form-label">Current password</label>
                        <div class="pw-wrap"><input type="password" name="old_password" id="oldPw" class="form-control" required autocomplete="current-password">
                            <button type="button" class="pw-toggle" data-toggle-pw="#oldPw" aria-label="Show password" aria-pressed="false"><i class="fas fa-eye" aria-hidden="true"></i></button></div>
                    </div>
                    <div class="mb-3">
                        <label for="newPw" class="form-label">New password</label>
                        <div class="pw-wrap"><input type="password" name="new_password" id="newPw" class="form-control" required autocomplete="new-password" aria-describedby="pwRules"
                               data-pw-rules="#pwRules" data-pw-meter="#pwMeter" data-pw-confirm="#confPw" data-pw-match="#pwMatch">
                            <button type="button" class="pw-toggle" data-toggle-pw="#newPw" aria-label="Show password" aria-pressed="false"><i class="fas fa-eye" aria-hidden="true"></i></button></div>
                        <div class="pw-meter" id="pwMeter" aria-hidden="true"><span></span></div>
                        <ul class="rules" id="pwRules">
                            <li data-rule="len">At least 6 characters (required)<span class="sr visually-hidden"></span></li>
                            <li data-rule="upper">An uppercase letter (recommended)<span class="sr visually-hidden"></span></li>
                            <li data-rule="lower">A lowercase letter (recommended)<span class="sr visually-hidden"></span></li>
                            <li data-rule="num">A number (recommended)<span class="sr visually-hidden"></span></li>
                        </ul>
                    </div>
                    <div class="mb-1">
                        <label for="confPw" class="form-label">Confirm new password</label>
                        <div class="pw-wrap"><input type="password" name="confirm_password" id="confPw" class="form-control" required autocomplete="new-password" aria-describedby="pwMatch">
                            <button type="button" class="pw-toggle" data-toggle-pw="#confPw" aria-label="Show password" aria-pressed="false"><i class="fas fa-eye" aria-hidden="true"></i></button></div>
                        <div id="pwMatch" class="form-text" role="status" aria-live="polite"></div>
                    </div>
                    <div class="form-actions"><button type="submit" name="change_password" class="btn btn-primary"><i class="fas fa-key" aria-hidden="true"></i> Change password</button></div>
                </div>
            </form>
        </div>
    </div>
</main>
<?php include 'includes/sidebar.php'; ?>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="<?php echo h(APP_BASE); ?>/assets/js/ui.js"></script>
</body>
</html>
