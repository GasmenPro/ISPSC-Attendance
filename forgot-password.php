<?php
// Self-service reset by email alone would let anyone take over any account, admins included.
// Passwords are reset by an administrator, or changed from the signed-in profile page.
require_once __DIR__ . '/config/auth.php';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php include __DIR__ . '/includes/ui_assets.php'; ?>
    <title>Forgot password | ISPSC Attendance</title>
</head>
<body class="auth-body">
<header class="auth-top">
    <a href="index.php"><img src="assets/img/logo.png" alt=""><span>ISPSC Attendance<small>Student and instructor portal</small></span></a>
</header>
<main class="auth-main" id="main">
    <div class="auth-card">
        <h1>Forgot your password?</h1>
        <p class="lead">Passwords are not reset by email on this system. Your administrator resets them.</p>
        <ol class="steps mb-3">
            <li>Tell your administrator your student number or username.</li>
            <li>They will give you a temporary password.</li>
            <li>Sign in with it, then open <strong>My profile</strong> and choose your own password.</li>
        </ol>
        <a href="index.php" class="btn btn-primary w-100"><i class="fas fa-arrow-left" aria-hidden="true"></i> Back to sign in</a>
    </div>
</main>
</body>
</html>
