<?php
require_once __DIR__ . '/config/auth.php';

// Already logged in (and still an active account)? Go to the right dashboard.
if ($u = current_user()) {
    header("Location: " . $u['role'] . "/dashboard.php");
    exit();
}

$error_param = $_GET['error'] ?? '';
$error_messages = [
    'empty' => ['Missing details', 'Enter your Student ID, username or email, and your password.'],
    'inactive' => ['Account inactive', 'Your account is inactive. Contact your administrator.'],
    'invalid_password' => ['Wrong password', 'That password is not correct. Check it and try again.'],
    'not_found' => ['Account not found', 'No account matches that Student ID, username or email. Check it and try again.'],
];
$err = $error_messages[$error_param] ?? null;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php include __DIR__ . '/includes/ui_assets.php'; ?>
    <title>Sign in | ISPSC Attendance</title>
</head>
<body class="auth-body">
<header class="auth-top">
    <a href="index.php"><img src="assets/img/logo.png" alt=""><span>ISPSC Attendance<small>Student and instructor portal</small></span></a>
</header>
<main class="auth-main" id="main">
    <div class="auth-card">
        <h1>Sign in</h1>
        <p class="lead">Students sign in with their student number. Administrators use their username.</p>

        <?php if ($err): ?>
            <div class="alert alert-danger" role="alert" id="loginError" tabindex="-1"><strong><?php echo h($err[0]); ?>.</strong> <?php echo h($err[1]); ?></div>
        <?php endif; ?>

        <form action="backend/login_process.php" method="post" id="loginForm">
            <div class="mb-3">
                <label for="login_id" class="form-label">Student ID, username or email</label>
                <input type="text" name="login_id" id="login_id" class="form-control" required autocomplete="username" autocapitalize="none" spellcheck="false"<?php echo $err ? ' aria-invalid="true"' : ''; ?>>
            </div>
            <div class="mb-3">
                <label for="passwordInput" class="form-label">Password</label>
                <div class="pw-wrap">
                    <input type="password" name="password" id="passwordInput" class="form-control" required autocomplete="current-password">
                    <button type="button" class="pw-toggle" data-toggle-pw="#passwordInput" aria-label="Show password" aria-pressed="false"><i class="fas fa-eye" aria-hidden="true"></i></button>
                </div>
            </div>
            <button type="submit" class="btn btn-primary w-100"><i class="fas fa-right-to-bracket" aria-hidden="true"></i> Sign in</button>
        </form>

        <p class="auth-foot mb-1"><a href="forgot-password.php">Forgot your password?</a></p>
        <p class="auth-foot mt-0">New student? <a href="register.php">Create an account</a></p>
    </div>
</main>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="assets/js/ui.js"></script>
<script>var le = document.getElementById('loginError'); if (le) le.focus(); else document.getElementById('login_id').focus();</script>
</body>
</html>
