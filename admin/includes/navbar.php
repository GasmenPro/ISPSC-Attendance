<?php
// Admin top bar + account menu. Pages have already run require_role('admin') and opened $conn.
$adm_st = $conn->prepare("SELECT full_name, username, email FROM admins WHERE admin_id = ?");
$adm_st->bind_param('i', $_SESSION['user_id']);
$adm_st->execute();
$adm = $adm_st->get_result()->fetch_assoc() ?: [];
$admin_name = $adm['full_name'] ?: 'Admin';
$admin_username = $adm['username'] ?? 'admin';
$admin_email = $adm['email'] ?? '';
$admin_initial = strtoupper(mb_substr($admin_name, 0, 1));

// One place decides which sidebar item a page belongs to (sub-pages keep their parent highlighted).
$adm_pages = [
    'dashboard' => ['dashboard', 'Dashboard'],
    'scan_qr' => ['scan', 'QR Scanner'],
    'manage_students' => ['students', 'Students'], 'view_students' => ['students', 'Students'],
    'add_student' => ['students', 'Students'], 'edit_student' => ['students', 'Students'], 'import_students' => ['students', 'Students'],
    'manage_subjects' => ['subjects', 'Subjects'], 'add_subject' => ['subjects', 'Subjects'],
    'manage_offerings' => ['offerings', 'Offerings'], 'add_offering' => ['offerings', 'Offerings'],
    'enroll_student' => ['offerings', 'Offerings'],
    'manage_attendance' => ['attendance', 'Attendance'], 'view_attendance' => ['attendance', 'Attendance'],
    'record_attendance' => ['attendance', 'Attendance'], 'attendance_report' => ['attendance', 'Attendance report'],
    'profile' => ['account', 'My profile'], 'change-password' => ['account', 'Change password'],
];
$adm_page = $adm_pages[basename($_SERVER['PHP_SELF'], '.php')] ?? ['', ''];
?>
<a class="skip-link" href="#mainContent">Skip to main content</a>
<header class="adm-topbar" id="admNavbar">
    <div class="adm-topbar-left">
        <button class="adm-hamburger" id="admHamburger" type="button" aria-label="Open navigation menu" aria-controls="admSidebar" aria-expanded="false">
            <i class="fas fa-bars" aria-hidden="true"></i>
        </button>
        <a class="adm-topbar-brand" href="dashboard.php">
            <img src="<?php echo h(APP_BASE); ?>/assets/img/logo.png" alt="">
            <span>ISPSC Attendance</span>
        </a>
        <span class="adm-topbar-ctx"><?php echo h($adm_page[1]); ?></span>
    </div>
    <div class="acct" id="admProfileChip">
        <button class="acct-btn" type="button" aria-haspopup="true" aria-expanded="false" aria-controls="admProfileDropdown" aria-label="Account menu for <?php echo h($admin_name); ?>">
            <span class="acct-avatar" aria-hidden="true"><?php echo h($admin_initial); ?></span>
            <span class="acct-name-wrap">
                <span class="acct-name"><?php echo h($admin_name); ?></span>
                <span class="acct-role">Administrator</span>
            </span>
            <i class="fas fa-chevron-down" aria-hidden="true" style="font-size:.7rem;color:var(--ink-3)"></i>
        </button>
        <div class="acct-menu" id="admProfileDropdown">
            <div class="acct-menu-head">
                <strong><?php echo h($admin_name); ?></strong>
                <span>@<?php echo h($admin_username); ?></span>
                <?php if ($admin_email): ?><span><?php echo h($admin_email); ?></span><?php endif; ?>
            </div>
            <a href="profile.php"><i class="fas fa-user-circle" aria-hidden="true"></i> My profile</a>
            <a href="change-password.php"><i class="fas fa-key" aria-hidden="true"></i> Change password</a>
            <a href="../logout.php" class="danger"><i class="fas fa-sign-out-alt" aria-hidden="true"></i> Log out</a>
        </div>
    </div>
</header>
<div class="adm-overlay" id="admOverlay"></div>
