<?php
// DB-free harness for the REAL admin shell (includes/navbar.php + includes/sidebar.php) with a stub $conn.
// Serve:  C:\xampp\php\php.exe -S 127.0.0.1:8213 -t C:\xampp\htdocs\attendancemain
// Open:   http://127.0.0.1:8213/tests/drawer_harness.php?selftest=1   at a width <= 991px (e.g. 360)
// The page runs real-DOM drawer assertions in the browser and prints PASS/FAIL lines (also in #selftest-result).
function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
define('APP_BASE', '');
$_SESSION = ['user_id' => 1, 'role' => 'admin']; $_SERVER['PHP_SELF'] = '/admin/dashboard.php';
$conn = new class { function prepare($q) { return new class { function bind_param(...$a) {} function execute() {} function get_result() { return new class { function fetch_assoc() { return ['full_name' => 'Harness Admin', 'username' => 'harness', 'email' => 'h@test.local']; } }; } }; } };
chdir(__DIR__ . '/../admin');
?>
<!DOCTYPE html>
<html lang="en"><head><?php include __DIR__ . '/../includes/ui_assets.php'; ?><title>Drawer harness</title></head>
<body>
<?php include 'includes/navbar.php'; include 'includes/sidebar.php'; ?>
<main id="mainContent">
    <div class="page">
        <h1 class="page-title">Dashboard</h1>
        <p><a href="#a" id="bg-first">Background link one</a> <a href="#b" id="bg-record">Record by hand</a> <button id="bg-btn" type="button">Background button</button></p>
        <pre id="selftest-result" aria-live="polite"></pre>
    </div>
</main>
<?php if (isset($_GET['selftest'])): ?>
<script>
(function () {
    var out = [], $ = function (i) { return document.getElementById(i); };
    function check(n, ok, d) { out.push((ok ? 'PASS ' : 'FAIL ') + n + (ok ? '' : '  -> ' + d)); }
    function key(k, shift) { var e = new KeyboardEvent('keydown', { key: k, shiftKey: !!shift, bubbles: true, cancelable: true }); document.dispatchEvent(e); return e; }
    var sb = $('admSidebar'), btn = $('admHamburger'), main = $('mainContent'), bar = $('admNavbar'), skip = document.querySelector('.skip-link');
    var mobile = matchMedia('(max-width: 991.98px)').matches;
    check('viewport is mobile (<=991px) for this test', mobile, 'width=' + innerWidth);
    if (!mobile) { $('selftest-result').textContent = out.join('\n'); return; }
    var links = sb.querySelectorAll('a[href]'), first = $('admSbClose'), lastLink = links[links.length - 1];

    check('closed: drawer is inert, page is not', sb.inert && !main.inert && !bar.inert, sb.inert + '/' + main.inert);
    btn.focus(); btn.click();
    check('open: main content is inert (resolved after parsing)', main.inert === true, 'main.inert=' + main.inert);
    check('open: top bar and skip link are inert', bar.inert === true && (!skip || skip.inert === true), '');
    check('open: drawer is not inert and focus is inside it', !sb.inert && sb.contains(document.activeElement), String(document.activeElement.className));
    check('open: aria-expanded=true', btn.getAttribute('aria-expanded') === 'true', '');

    // Tab at the last control wraps to the first; Shift+Tab at the first wraps to the last.
    var f = Array.prototype.filter.call(sb.querySelectorAll('a[href], button:not([disabled])'), function (e) { return e.getClientRects().length; });
    f[f.length - 1].focus(); var e1 = key('Tab'); check('Tab on last drawer control wraps to first', e1.defaultPrevented && document.activeElement === f[0], document.activeElement.textContent.trim());
    f[0].focus(); var e2 = key('Tab', true); check('Shift+Tab on first drawer control wraps to last', e2.defaultPrevented && document.activeElement === f[f.length - 1], document.activeElement.textContent.trim());
    $('bg-record').focus ? 0 : 0;
    document.body.focus(); var e3 = key('Tab'); check('Tab with focus outside the drawer pulls it back in', sb.contains(document.activeElement), String(document.activeElement.tagName));
    check('background control cannot take focus while open', (function () { $('bg-record').focus(); return document.activeElement !== $('bg-record'); })(), 'focused');

    key('Escape'); check('Escape closes and returns focus to the hamburger', !sb.classList.contains('open') && document.activeElement === btn && !main.inert && !bar.inert && sb.inert, 'active=' + document.activeElement.id);
    btn.click(); $('admOverlay').click();
    check('backdrop closes, restores page, returns focus', !sb.classList.contains('open') && !main.inert && document.activeElement === btn, '');
    btn.click(); $('admSbClose').click();
    check('close button closes, restores page, returns focus', !sb.classList.contains('open') && !main.inert && document.activeElement === btn, '');
    check('reopen after close works (inert resolved each time)', (btn.click(), main.inert === true && sb.contains(document.activeElement)), '');
    key('Escape');

    out.push('INFO resize restoration is checked by hand: open the drawer, widen the window to >=992px, expect no inert, no scroll lock, aria-expanded=false.');
    $('selftest-result').textContent = out.join('\n'); window.__drawerResult = out;
})();
</script>
<?php endif; ?>
</body></html>
