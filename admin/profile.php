<?php
require_once __DIR__ . '/../config/auth.php';
require_role('admin');

$user_id = (int)$_SESSION['user_id'];
$message = '';
$error = '';

function load_admin(mysqli $conn, int $id): array {
    $st = $conn->prepare("SELECT admin_id AS id, full_name AS fullname, email, username, 'admin' AS role, created_at FROM admins WHERE admin_id = ?");
    $st->bind_param('i', $id);
    $st->execute();
    return $st->get_result()->fetch_assoc();
}
$admin = load_admin($conn, $user_id);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_profile') {
    require_csrf();
    $fullname = trim($_POST['fullname'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $st = $conn->prepare("SELECT 1 FROM admins WHERE email = ? AND admin_id <> ?");
    $st->bind_param('si', $email, $user_id);
    $st->execute();
    $taken = $st->get_result()->num_rows > 0;
    if ($fullname === '' || $email === '') {
        $error = "Full name and email are required!";
    } elseif (strlen($fullname) > 100 || strlen($email) > 100 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = "Enter a valid email address and a name up to 100 characters.";
    } elseif ($taken) {
        $error = "Email already exists!";
    } else {
        $st = $conn->prepare("UPDATE admins SET full_name = ?, email = ? WHERE admin_id = ?");
        $st->bind_param('ssi', $fullname, $email, $user_id);
        $st->execute();
        $message = "Profile updated successfully!";
        $_SESSION['fullname'] = $fullname;
        $admin = load_admin($conn, $user_id);
    }
}

$admin_initial = strtoupper(mb_substr($admin['fullname'] ?? 'A', 0, 1));
$students_count = (int)$conn->query("SELECT COUNT(*) FROM students WHERE deleted_at IS NULL")->fetch_row()[0];
$subjects_count = (int)$conn->query("SELECT COUNT(*) FROM subjects")->fetch_row()[0];
$st = $conn->prepare("SELECT sa.date, sa.status, CONCAT(s.first_name, ' ', s.last_name) AS student_name, sub.subject_code
    FROM subject_attendance sa
    JOIN student_subject_enrollments sse ON sse.enrollment_id = sa.enrollment_id
    JOIN students s ON s.student_id = sse.student_id
    JOIN subject_offerings so ON so.offering_id = sse.offering_id
    JOIN subjects sub ON sub.subject_id = so.subject_id
    WHERE sa.recorded_by = ? ORDER BY sa.created_at DESC LIMIT 5");
$st->bind_param('i', $user_id);
$st->execute();
$recent = $st->get_result()->fetch_all(MYSQLI_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php include __DIR__ . '/../includes/ui_assets.php'; ?>
    <title>My profile | ISPSC Attendance</title>
</head>
<body>
<?php include 'includes/navbar.php'; include 'includes/sidebar.php'; ?>

<main id="mainContent">
<div class="page">
    <div class="page-head">
        <div class="page-head-main">
            <h1 class="page-title">My profile</h1>
            <p class="page-sub">Your administrator account details.</p>
        </div>
        <div class="page-actions">
            <a href="change-password.php" class="btn btn-outline-secondary"><i class="fas fa-key" aria-hidden="true"></i> Change password</a>
        </div>
    </div>

    <?php if ($message): ?><div class="alert alert-success" role="status"><i class="fas fa-circle-check me-2" aria-hidden="true"></i><?php echo h($message); ?></div><?php endif; ?>
    <?php if ($error): ?><div class="alert alert-danger" role="alert"><i class="fas fa-circle-exclamation me-2" aria-hidden="true"></i><?php echo h($error); ?></div><?php endif; ?>

    <div class="row g-3 align-items-start">
        <div class="col-lg-5 order-lg-2">
            <section class="panel mb-3" aria-labelledby="h-acct">
                <div class="panel-body">
                    <div class="d-flex align-items-center gap-3 mb-3">
                        <span class="avatar avatar-lg" aria-hidden="true"><?php echo h($admin_initial); ?></span>
                        <div class="minw-0">
                            <h2 class="panel-title text-break-any" id="h-acct"><?php echo h($admin['fullname']); ?></h2>
                            <div class="help text-break-any"><?php echo h($admin['email']); ?></div>
                            <span class="status status-info mt-1">Administrator</span>
                        </div>
                    </div>
                    <dl class="facts">
                        <dt>Username</dt><dd><?php echo h($admin['username']); ?></dd>
                        <dt>Member since</dt><dd><?php echo h(date('F j, Y', strtotime($admin['created_at']))); ?></dd>
                        <dt>Status</dt><dd><span class="status status-active">Active</span></dd>
                        <dt>Students</dt><dd><?php echo $students_count; ?></dd>
                        <dt>Subjects</dt><dd><?php echo $subjects_count; ?></dd>
                    </dl>
                </div>
            </section>
            <section class="panel" aria-labelledby="h-recent">
                <div class="panel-head"><h2 class="panel-title" id="h-recent">Recently recorded by you</h2></div>
                <?php if ($recent): ?>
                    <ul class="list-unstyled mb-0">
                        <?php foreach ($recent as $r): ?>
                            <li class="d-flex justify-content-between align-items-center gap-2 px-3 py-2 border-bottom">
                                <span class="minw-0"><span class="person-name"><?php echo h($r['student_name']); ?></span><span class="person-sub d-block"><?php echo h($r['subject_code']); ?> · <?php echo h($r['date']); ?></span></span>
                                <span class="status status-<?php echo h($r['status']); ?>"><?php echo h(ucfirst($r['status'])); ?></span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php else: ?>
                    <div class="empty"><i class="fas fa-inbox" aria-hidden="true"></i><p class="mb-0">Nothing recorded yet. Attendance you confirm will appear here.</p></div>
                <?php endif; ?>
            </section>
        </div>

        <div class="col-lg-7 order-lg-1">
            <form method="post" class="panel" aria-labelledby="h-edit">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="update_profile">
                <div class="panel-head"><h2 class="panel-title" id="h-edit">Edit profile</h2></div>
                <div class="panel-body">
                    <div class="mb-3">
                        <label for="fullname" class="form-label">Full name <span class="req" aria-hidden="true">*</span></label>
                        <input type="text" id="fullname" name="fullname" class="form-control" maxlength="100" value="<?php echo h($admin['fullname']); ?>" required autocomplete="name">
                    </div>
                    <div class="mb-3">
                        <label for="email" class="form-label">Email address <span class="req" aria-hidden="true">*</span></label>
                        <input type="email" id="email" name="email" class="form-control" maxlength="100" value="<?php echo h($admin['email']); ?>" required autocomplete="email">
                    </div>
                    <div class="mb-1">
                        <label for="role" class="form-label">Role</label>
                        <input type="text" id="role" class="form-control" value="Administrator" readonly aria-describedby="roleHelp">
                        <div id="roleHelp" class="form-text">Roles are set by the system and cannot be changed here.</div>
                    </div>
                    <div class="form-actions">
                        <button type="submit" class="btn btn-primary"><i class="fas fa-save" aria-hidden="true"></i> Save changes</button>
                    </div>
                </div>
            </form>
        </div>
    </div>
</div>
</main>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
