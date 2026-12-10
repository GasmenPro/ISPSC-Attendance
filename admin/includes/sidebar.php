<?php
// Admin navigation. $adm_page comes from navbar.php (included first).
$adm_active = $adm_page[0] ?? '';
$adm_items = [
    ['dashboard', 'dashboard.php', 'fa-gauge-high', 'Dashboard'],
    ['scan', 'scan_qr.php', 'fa-qrcode', 'Scan QR'],
    ['attendance', 'manage_attendance.php', 'fa-calendar-check', 'Attendance'],
    ['students', 'manage_students.php', 'fa-user-graduate', 'Students'],
    ['subjects', 'manage_subjects.php', 'fa-book', 'Subjects'],
    ['offerings', 'manage_offerings.php', 'fa-clipboard-list', 'Offerings'],
];
?>
<aside class="adm-sidebar" id="admSidebar" aria-label="Main">
    <a class="adm-sb-brand" href="dashboard.php">
        <img src="<?php echo h(APP_BASE); ?>/assets/img/logo.png" alt="ISPSC logo">
        <span><strong>ISPSC</strong><small>Attendance System</small></span>
    </a>
    <button type="button" class="adm-sb-close" id="admSbClose" aria-label="Close navigation menu"><i class="fas fa-xmark" aria-hidden="true"></i></button>
    <nav class="adm-sb-nav" aria-label="Admin pages">
        <?php foreach ($adm_items as [$key, $href, $icon, $label]): ?>
            <a href="<?php echo $href; ?>" class="adm-nav-link<?php echo $adm_active === $key ? ' active' : ''; ?>"<?php echo $adm_active === $key ? ' aria-current="page"' : ''; ?>>
                <i class="fas <?php echo $icon; ?>" aria-hidden="true"></i><span><?php echo $label; ?></span>
            </a>
        <?php endforeach; ?>
        <div class="adm-sb-label">Account</div>
        <a href="profile.php" class="adm-nav-link<?php echo $adm_active === 'account' ? ' active' : ''; ?>"<?php echo $adm_active === 'account' ? ' aria-current="page"' : ''; ?>>
            <i class="fas fa-user-circle" aria-hidden="true"></i><span>My profile</span>
        </a>
        <a href="../logout.php" class="adm-nav-link"><i class="fas fa-sign-out-alt" aria-hidden="true"></i><span>Log out</span></a>
    </nav>
    <div class="adm-sb-footer">&copy; <?php echo date('Y'); ?> ISPSC</div>
</aside>
<script>
(function () {
    var sb = document.getElementById('admSidebar'), btn = document.getElementById('admHamburger'),
        ov = document.getElementById('admOverlay'), acct = document.getElementById('admProfileChip'),
        closeBtn = document.getElementById('admSbClose');
    if (!sb || !btn) return;
    var mq = window.matchMedia('(max-width: 991.98px)');
    // This script runs before <main> is parsed, so the page areas behind the drawer are looked up each time
    // the drawer opens or closes, never cached at load.
    function behind() {
        return [document.getElementById('admNavbar'), document.getElementById('mainContent'), document.querySelector('.skip-link')];
    }
    function setBehind(inert) { behind().forEach(function (el) { if (el) el.toggleAttribute('inert', inert); }); }
    function focusables() {
        return Array.prototype.filter.call(
            sb.querySelectorAll('a[href], button:not([disabled]), [tabindex]:not([tabindex="-1"])'),
            function (el) { return el.offsetParent !== null || el.getClientRects().length; });
    }

    function openNav() {
        sb.removeAttribute('inert');           // must happen before focusing inside the drawer
        sb.classList.add('open'); ov.classList.add('show'); setBehind(true);
        btn.setAttribute('aria-expanded', 'true'); document.body.style.overflow = 'hidden';
        var f = sb.querySelector('a.active') || sb.querySelector('a'); if (f) f.focus();
    }
    function closeNav(returnFocus) {
        sb.classList.remove('open'); ov.classList.remove('show'); setBehind(false);
        btn.setAttribute('aria-expanded', 'false'); document.body.style.overflow = '';
        if (mq.matches) sb.setAttribute('inert', '');   // closed off-canvas drawer is not reachable by keyboard
        if (returnFocus) btn.focus();
    }
    function sync() {
        if (mq.matches) { if (!sb.classList.contains('open')) sb.setAttribute('inert', ''); }
        else { sb.removeAttribute('inert'); sb.classList.remove('open'); ov.classList.remove('show'); setBehind(false); document.body.style.overflow = ''; btn.setAttribute('aria-expanded', 'false'); }
    }
    btn.addEventListener('click', function () { sb.classList.contains('open') ? closeNav(true) : openNav(); });
    ov.addEventListener('click', function () { closeNav(true); });
    if (closeBtn) closeBtn.addEventListener('click', function () { closeNav(true); });
    mq.addEventListener('change', sync); sync();

    var ab = acct && acct.querySelector('.acct-btn');
    function setAcct(open) { if (!acct) return; acct.classList.toggle('open', open); ab.setAttribute('aria-expanded', open ? 'true' : 'false'); }
    if (ab) {
        ab.addEventListener('click', function (e) { e.stopPropagation(); setAcct(!acct.classList.contains('open')); });
        document.addEventListener('click', function (e) { if (!acct.contains(e.target)) setAcct(false); });
    }
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Tab' && mq.matches && sb.classList.contains('open')) {   // keep Tab inside the open drawer
            var f = focusables(); if (!f.length) return;
            var first = f[0], last = f[f.length - 1], cur = document.activeElement;
            if (!sb.contains(cur)) { e.preventDefault(); first.focus(); }
            else if (e.shiftKey && cur === first) { e.preventDefault(); last.focus(); }
            else if (!e.shiftKey && cur === last) { e.preventDefault(); first.focus(); }
            return;
        }
        if (e.key !== 'Escape') return;
        if (acct && acct.classList.contains('open')) { setAcct(false); ab.focus(); }
        else if (sb.classList.contains('open') && mq.matches) { closeNav(true); }
    });
})();
</script>
