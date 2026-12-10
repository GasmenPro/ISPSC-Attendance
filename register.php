<?php
require_once __DIR__ . '/config/auth.php';
if ($u = current_user()) { header("Location: " . $u['role'] . "/dashboard.php"); exit(); }

$reg_error = $_SESSION['reg_error'] ?? ''; $old = $_SESSION['reg_old'] ?? [];
unset($_SESSION['reg_error'], $_SESSION['reg_old']);
$o = fn($k) => h($old[$k] ?? '');
$courses = $conn->query("SELECT course_id, course_code, course_name FROM courses ORDER BY course_code")->fetch_all(MYSQLI_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php include __DIR__ . '/includes/ui_assets.php'; ?>
    <title>Create account | ISPSC Attendance</title>
</head>
<body class="auth-body">
<header class="auth-top">
    <a href="index.php"><img src="assets/img/logo.png" alt=""><span>ISPSC Attendance<small>Student and instructor portal</small></span></a>
</header>
<main class="auth-main" id="main">
    <div class="auth-card wide">
        <h1>Create your student account</h1>
        <p class="lead">Fields marked <span class="req" aria-hidden="true">*</span><span class="visually-hidden">with an asterisk</span> are required. Use your real student number: you sign in with it.</p>

        <?php if ($reg_error): ?>
            <div class="alert alert-danger" role="alert" id="regError" tabindex="-1"><strong>We could not create your account.</strong> <?php echo h($reg_error); ?></div>
        <?php endif; ?>

        <form action="backend/register_process.php" method="post" enctype="multipart/form-data" id="registerForm">
            <fieldset class="mb-4">
                <legend class="panel-title mb-3">About you</legend>
                <div class="row g-3">
                    <div class="col-md-6">
                        <label for="student_number" class="form-label">Student number <span class="req" aria-hidden="true">*</span></label>
                        <input type="text" id="student_number" name="student_number" class="form-control" required maxlength="20" placeholder="e.g. 2023-001" autocomplete="off" value="<?php echo $o('student_number'); ?>">
                    </div>
                    <div class="col-md-6">
                        <label for="email" class="form-label">Email address <span class="req" aria-hidden="true">*</span></label>
                        <input type="email" id="email" name="email" class="form-control" required maxlength="100" autocomplete="email" value="<?php echo $o('email'); ?>">
                    </div>
                    <div class="col-md-4">
                        <label for="first_name" class="form-label">First name <span class="req" aria-hidden="true">*</span></label>
                        <input type="text" id="first_name" name="first_name" class="form-control" required maxlength="50" autocomplete="given-name" value="<?php echo $o('first_name'); ?>">
                    </div>
                    <div class="col-md-4">
                        <label for="middle_name" class="form-label">Middle name <span class="help">(optional)</span></label>
                        <input type="text" id="middle_name" name="middle_name" class="form-control" maxlength="50" autocomplete="additional-name" value="<?php echo $o('middle_name'); ?>">
                    </div>
                    <div class="col-md-4">
                        <label for="last_name" class="form-label">Last name <span class="req" aria-hidden="true">*</span></label>
                        <input type="text" id="last_name" name="last_name" class="form-control" required maxlength="50" autocomplete="family-name" value="<?php echo $o('last_name'); ?>">
                    </div>
                </div>
            </fieldset>

            <fieldset class="mb-4">
                <legend class="panel-title mb-3">Your class</legend>
                <div class="row g-3">
                    <div class="col-md-6">
                        <label for="course_id" class="form-label">Course <span class="req" aria-hidden="true">*</span></label>
                        <select id="course_id" name="course_id" class="form-select" required>
                            <option value="">Select course</option>
                            <?php foreach ($courses as $c): ?>
                                <option value="<?php echo (int)$c['course_id']; ?>" <?php echo ($old['course_id'] ?? '') == $c['course_id'] ? 'selected' : ''; ?>><?php echo h($c['course_code'] . ' — ' . $c['course_name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-6 col-md-3">
                        <label for="year_level" class="form-label">Year level <span class="req" aria-hidden="true">*</span></label>
                        <select id="year_level" name="year_level" class="form-select" required>
                            <option value="">Select year</option>
                            <?php foreach ([1 => '1st year', 2 => '2nd year', 3 => '3rd year', 4 => '4th year'] as $v => $l): ?>
                                <option value="<?php echo $v; ?>" <?php echo ($old['year_level'] ?? '') == $v ? 'selected' : ''; ?>><?php echo $l; ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-6 col-md-3">
                        <label for="section" class="form-label">Section <span class="req" aria-hidden="true">*</span></label>
                        <input type="text" id="section" name="section" class="form-control" required maxlength="10" placeholder="e.g. A" value="<?php echo $o('section'); ?>">
                    </div>
                </div>
            </fieldset>

            <fieldset class="mb-4">
                <legend class="panel-title mb-3">Photo</legend>
                <label for="profilePicture" class="form-label">Profile photo <span class="help">(optional now, you can add it later)</span></label>
                <input type="file" name="profile_picture" id="profilePicture" class="form-control" accept="image/jpeg,image/png,image/webp" aria-describedby="photoHelp">
                <div id="photoHelp" class="form-text">A clear photo of your face. Your instructor compares it with you at attendance. JPG, PNG or WebP, up to 2 MB.</div>
                <div id="imagePreview" class="mt-2 d-none">
                    <img id="previewImg" src="data:image/gif;base64,R0lGODlhAQABAAAAACH5BAEKAAEALAAAAAABAAEAAAICTAEAOw==" alt="Preview of your chosen photo" class="avatar avatar-lg">
                    <button type="button" class="btn btn-outline-secondary btn-sm ms-2" id="removeImg">Remove photo</button>
                </div>
            </fieldset>

            <fieldset class="mb-4">
                <legend class="panel-title mb-3">Password</legend>
                <div class="row g-3">
                    <div class="col-md-6">
                        <label for="password" class="form-label">Password <span class="req" aria-hidden="true">*</span></label>
                        <div class="pw-wrap">
                            <input type="password" name="password" id="password" class="form-control" required autocomplete="new-password" aria-describedby="pwRules"
                                   data-pw-rules="#pwRules" data-pw-meter="#pwMeter" data-pw-confirm="#confirmPassword" data-pw-match="#pwMatch">
                            <button type="button" class="pw-toggle" data-toggle-pw="#password" aria-label="Show password" aria-pressed="false"><i class="fas fa-eye" aria-hidden="true"></i></button>
                        </div>
                        <div class="pw-meter" id="pwMeter" aria-hidden="true"><span></span></div>
                        <ul class="rules" id="pwRules">
                            <li data-rule="len">At least 6 characters (required)<span class="sr visually-hidden"></span></li>
                            <li data-rule="upper">An uppercase letter (recommended)<span class="sr visually-hidden"></span></li>
                            <li data-rule="lower">A lowercase letter (recommended)<span class="sr visually-hidden"></span></li>
                            <li data-rule="num">A number (recommended)<span class="sr visually-hidden"></span></li>
                        </ul>
                    </div>
                    <div class="col-md-6">
                        <label for="confirmPassword" class="form-label">Confirm password <span class="req" aria-hidden="true">*</span></label>
                        <div class="pw-wrap">
                            <input type="password" name="confirm_password" id="confirmPassword" class="form-control" required autocomplete="new-password" aria-describedby="pwMatch">
                            <button type="button" class="pw-toggle" data-toggle-pw="#confirmPassword" aria-label="Show password" aria-pressed="false"><i class="fas fa-eye" aria-hidden="true"></i></button>
                        </div>
                        <div id="pwMatch" class="form-text" role="status" aria-live="polite"></div>
                    </div>
                </div>
            </fieldset>

            <button type="submit" class="btn btn-primary w-100"><i class="fas fa-user-plus" aria-hidden="true"></i> Create account</button>
        </form>
        <p class="auth-foot">Already have an account? <a href="index.php">Sign in</a></p>
    </div>
</main>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="assets/js/ui.js"></script>
<script>
    (function () {
        var f = document.getElementById('profilePicture'), box = document.getElementById('imagePreview'), img = document.getElementById('previewImg');
        f.addEventListener('change', function () {
            if (f.files && f.files[0]) { var r = new FileReader(); r.onload = function (e) { img.src = e.target.result; box.classList.remove('d-none'); }; r.readAsDataURL(f.files[0]); }
            else box.classList.add('d-none');
        });
        document.getElementById('removeImg').addEventListener('click', function () { f.value = ''; box.classList.add('d-none'); img.src = 'data:image/gif;base64,R0lGODlhAQABAAAAACH5BAEKAAEALAAAAAABAAEAAAICTAEAOw=='; f.focus(); });
        var e = document.getElementById('regError'); if (e) e.focus();
    })();
</script>
</body>
</html>
