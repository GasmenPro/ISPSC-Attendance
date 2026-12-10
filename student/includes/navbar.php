<?php
// Student shell data: always from the students table (page already ran require_role('student')).
$nav_st = $conn->prepare("SELECT s.student_number, CONCAT(s.first_name,' ',s.last_name) fullname, s.profile_picture, s.year_level, c.course_code course
    FROM students s JOIN courses c ON c.course_id = s.course_id WHERE s.student_id = ?");
$nav_st->bind_param('i', $_SESSION['user_id']);
$nav_st->execute();
$nav_user = $nav_st->get_result()->fetch_assoc() ?: [];
$stu_page = basename($_SERVER['PHP_SELF'], '.php');
$stu_items = [['dashboard', 'dashboard.php', 'fa-table-columns', 'Attendance'], ['student_qr', 'student_qr.php', 'fa-qrcode', 'My QR'], ['profile', 'profile.php', 'fa-user-circle', 'Profile']];
$nav_name = $nav_user['fullname'] ?? 'Student';
?>
<a class="skip-link" href="#main">Skip to main content</a>
<header class="stu-topbar">
    <div class="stu-topbar-inner">
        <a class="stu-brand" href="dashboard.php">
            <img src="<?php echo h(APP_BASE); ?>/assets/img/logo.png" alt="">
            <span>ISPSC Attendance</span>
        </a>
        <nav class="stu-nav" aria-label="Main">
            <?php foreach ($stu_items as [$key, $href, $icon, $label]): ?>
                <a href="<?php echo $href; ?>" class="<?php echo $stu_page === $key ? 'active' : ''; ?>"<?php echo $stu_page === $key ? ' aria-current="page"' : ''; ?>><i class="fas <?php echo $icon; ?>" aria-hidden="true"></i><?php echo $label; ?></a>
            <?php endforeach; ?>
        </nav>
        <div class="acct" id="stuAcct">
            <button class="acct-btn" type="button" aria-haspopup="true" aria-expanded="false" aria-controls="stuAcctMenu" aria-label="Account menu for <?php echo h($nav_name); ?>">
                <span class="acct-avatar"><?php echo avatar($nav_user['profile_picture'] ?? null, $nav_name, 34); ?></span>
                <span class="acct-name-wrap d-none d-md-inline"><span class="acct-name"><?php echo h($nav_name); ?></span><span class="acct-role"><?php echo h($nav_user['student_number'] ?? ''); ?></span></span>
                <i class="fas fa-chevron-down" aria-hidden="true" style="font-size:.7rem;color:var(--ink-3)"></i>
            </button>
            <div class="acct-menu" id="stuAcctMenu">
                <div class="acct-menu-head">
                    <strong><?php echo h($nav_name); ?></strong>
                    <span><?php echo h($nav_user['student_number'] ?? ''); ?></span>
                    <span><?php echo h(($nav_user['course'] ?? '') . ' · Year ' . ($nav_user['year_level'] ?? '')); ?></span>
                </div>
                <a href="profile.php"><i class="fas fa-user-circle" aria-hidden="true"></i> My profile</a>
                <a href="student_qr.php"><i class="fas fa-qrcode" aria-hidden="true"></i> My QR code</a>
                <a href="../logout.php" class="danger"><i class="fas fa-sign-out-alt" aria-hidden="true"></i> Log out</a>
            </div>
        </div>
    </div>
</header>
