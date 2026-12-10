<?php
require_once __DIR__ . '/../config/auth.php';
require_role('admin');

$message = '';
$error = '';
$user_id = (int)$_SESSION['user_id'];

$st = $conn->prepare("SELECT full_name AS fullname, email, password FROM admins WHERE admin_id = ?");
$st->bind_param('i', $user_id);
$st->execute();
$admin = $st->get_result()->fetch_assoc();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $current_password = $_POST['current_password'] ?? '';
    $new_password = $_POST['new_password'] ?? '';
    if ($current_password === '' || $new_password === '' || ($_POST['confirm_password'] ?? '') === '') {
        $error = "All fields are required!";
    } elseif (strlen($new_password) < 6) {
        $error = "New password must be at least 6 characters long!";
    } elseif ($new_password !== $_POST['confirm_password']) {
        $error = "New passwords do not match!";
    } elseif (!password_verify($current_password, $admin['password'])) {
        $error = "Current password is incorrect!";
    } else {
        $hash = password_hash($new_password, PASSWORD_DEFAULT);
        $st = $conn->prepare("UPDATE admins SET password = ? WHERE admin_id = ?");
        $st->bind_param('si', $hash, $user_id);
        $st->execute();
        session_regenerate_id(true);
        $message = "Password changed successfully!";
    }
}
unset($admin['password']);   // never rendered

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php include __DIR__ . '/../includes/ui_assets.php'; ?>
    <title>Change password | ISPSC Attendance</title>
</head>
<body>
<?php include 'includes/navbar.php'; include 'includes/sidebar.php'; ?>

<main id="mainContent">
<div class="page">
    <div class="page-head">
        <div class="page-head-main">
            <ol class="crumbs"><li><a href="profile.php">My profile</a></li><li aria-current="page">Change password</li></ol>
            <h1 class="page-title">Change password</h1>
            <p class="page-sub">Signed in as <?php echo h($admin['fullname']); ?> (<?php echo h($admin['email']); ?>).</p>
        </div>
    </div>

    <?php if ($message): ?><div class="alert alert-success" role="status"><i class="fas fa-circle-check me-2" aria-hidden="true"></i><?php echo h($message); ?></div><?php endif; ?>
    <?php if ($error): ?><div class="alert alert-danger" role="alert"><i class="fas fa-circle-exclamation me-2" aria-hidden="true"></i><?php echo h($error); ?></div><?php endif; ?>

    <form method="post" id="passwordForm" class="panel form-narrow" novalidate>
        <?php echo csrf_field(); ?>
        <div class="panel-body">
            <div class="mb-3">
                <label for="current_password" class="form-label">Current password <span class="req" aria-hidden="true">*</span></label>
                <div class="pw-wrap">
                    <input type="password" name="current_password" id="current_password" class="form-control" required autocomplete="current-password">
                    <button type="button" class="pw-toggle" data-toggle-pw="#current_password" aria-label="Show password" aria-pressed="false"><i class="fas fa-eye" aria-hidden="true"></i></button>
                </div>
            </div>
            <div class="mb-3">
                <label for="new_password" class="form-label">New password <span class="req" aria-hidden="true">*</span></label>
                <div class="pw-wrap">
                    <input type="password" name="new_password" id="new_password" class="form-control" required autocomplete="new-password" aria-describedby="pwRules"
                           data-pw-rules="#pwRules" data-pw-meter="#pwMeter" data-pw-confirm="#confirm_password" data-pw-match="#pwMatch">
                    <button type="button" class="pw-toggle" data-toggle-pw="#new_password" aria-label="Show password" aria-pressed="false"><i class="fas fa-eye" aria-hidden="true"></i></button>
                </div>
                <div class="pw-meter" id="pwMeter" aria-hidden="true"><span></span></div>
                <ul class="rules" id="pwRules">
                    <li data-rule="len">At least 6 characters (required)<span class="sr visually-hidden"></span></li>
                    <li data-rule="upper">An uppercase letter (recommended)<span class="sr visually-hidden"></span></li>
                    <li data-rule="lower">A lowercase letter (recommended)<span class="sr visually-hidden"></span></li>
                    <li data-rule="num">A number (recommended)<span class="sr visually-hidden"></span></li>
                </ul>
            </div>
            <div class="mb-1">
                <label for="confirm_password" class="form-label">Confirm new password <span class="req" aria-hidden="true">*</span></label>
                <div class="pw-wrap">
                    <input type="password" name="confirm_password" id="confirm_password" class="form-control" required autocomplete="new-password" aria-describedby="pwMatch">
                    <button type="button" class="pw-toggle" data-toggle-pw="#confirm_password" aria-label="Show password" aria-pressed="false"><i class="fas fa-eye" aria-hidden="true"></i></button>
                </div>
                <div id="pwMatch" class="form-text" role="status" aria-live="polite"></div>
            </div>
            <p class="help mt-3 mb-0">After you change it, use the new password the next time you sign in.</p>
            <div class="form-actions">
                <button type="submit" class="btn btn-primary"><i class="fas fa-save" aria-hidden="true"></i> Update password</button>
                <a href="profile.php" class="btn btn-outline-secondary">Back to profile</a>
            </div>
        </div>
    </form>
</div>
</main>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="<?php echo h(APP_BASE); ?>/assets/js/ui.js"></script>
</body>
</html>
