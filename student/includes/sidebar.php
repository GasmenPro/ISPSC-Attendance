<?php // Phone tab bar (hidden on wide screens, where the top bar carries the same links). Uses $stu_items/$stu_page from navbar.php. ?>
<nav class="stu-tabbar" aria-label="Main">
    <?php foreach ($stu_items as [$key, $href, $icon, $label]): ?>
        <a href="<?php echo $href; ?>" class="<?php echo $stu_page === $key ? 'active' : ''; ?>"<?php echo $stu_page === $key ? ' aria-current="page"' : ''; ?>><i class="fas <?php echo $icon; ?>" aria-hidden="true"></i><span><?php echo $label; ?></span></a>
    <?php endforeach; ?>
</nav>
<script>
(function () {
    var acct = document.getElementById('stuAcct'); if (!acct) return;
    var ab = acct.querySelector('.acct-btn');
    function set(o) { acct.classList.toggle('open', o); ab.setAttribute('aria-expanded', o ? 'true' : 'false'); }
    ab.addEventListener('click', function (e) { e.stopPropagation(); set(!acct.classList.contains('open')); });
    document.addEventListener('click', function (e) { if (!acct.contains(e.target)) set(false); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && acct.classList.contains('open')) { set(false); ab.focus(); } });
})();
</script>
