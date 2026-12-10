<?php
require_once __DIR__ . '/../config/auth.php';
$me = require_role('student');
$student_id = (int)$me['id'];
$fullname = $me['fullname'];
$st = $conn->prepare("SELECT student_number FROM students WHERE student_id = ?");
$st->bind_param('i', $student_id);
$st->execute();
$student_number = $st->get_result()->fetch_assoc()['student_number'];

// The student's permanent signed code. The scanner re-verifies it on the server and shows the instructor
// this student's photo and details before anything is recorded.
$token = qr_token_make($student_id);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php include __DIR__ . '/../includes/ui_assets.php'; ?>
    <title>My QR code | ISPSC Attendance</title>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
    <style>
        .qr-card { max-width: 460px; margin: 0 auto; text-align: center; }
        .qr-box { display: inline-block; background: #fff; padding: 16px; border: 1px solid var(--line-strong); border-radius: var(--radius); line-height: 0; max-width: 100%; }
        .qr-box canvas, .qr-box img { width: 220px; max-width: 100%; height: auto; }
        .qr-code-text { display: block; word-break: break-all; text-align: left; background: #faf7f4; border: 1px solid var(--line); border-radius: var(--radius-sm); padding: .6rem .75rem; font-size: .8125rem; margin: .5rem 0; user-select: all; }
    </style>
</head>
<body>
<?php include 'includes/navbar.php'; ?>
<main class="stu-main" id="main">
    <div class="page-head">
        <div class="page-head-main">
            <h1 class="page-title">My QR code</h1>
            <p class="page-sub">This code is yours and does not change. Download it once, then show the saved image in class, even without internet. Your instructor&rsquo;s scanner still needs a connection to record attendance.</p>
        </div>
    </div>

    <section class="panel qr-card" aria-labelledby="h-qr">
        <div class="panel-body">
            <div class="d-flex align-items-center justify-content-center gap-3 mb-3 text-start">
                <?php echo avatar($me['profile_picture'], $fullname, 56); ?>
                <div class="minw-0">
                    <h2 class="panel-title text-break-any" id="h-qr"><?php echo h($fullname); ?></h2>
                    <?php if ($student_number): ?><div class="help">Student number <?php echo h($student_number); ?></div><?php endif; ?>
                </div>
            </div>

            <div class="qr-box"><div id="qrcode" role="img" aria-label="Your attendance QR code"></div></div>

            <p id="qrMsg" class="help my-2" role="status" aria-live="polite"></p>
            <button type="button" class="btn btn-primary w-100" id="downloadBtn"><i class="fas fa-download" aria-hidden="true"></i> Download QR</button>

            <details class="mt-3 text-start">
                <summary>Scanner can&rsquo;t read it? Show the code text</summary>
                <p class="help mt-2 mb-1">Your instructor can paste this text into the scanner instead. Keep the code and the image private: they identify you.</p>
                <code class="qr-code-text" id="qrText"><?php echo h($token); ?></code>
                <button type="button" class="btn btn-outline-secondary btn-sm" id="copyBtn"><i class="fas fa-copy" aria-hidden="true"></i> Copy code text</button>
            </details>
        </div>
    </section>
</main>
<?php include 'includes/sidebar.php'; ?>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
    const $ = id => document.getElementById(id);
    const qrData = <?php echo json_encode($token); ?>;
    const label = <?php echo json_encode([$fullname, $student_number ? "Student number $student_number" : ''], JSON_HEX_TAG | JSON_HEX_AMP); ?>;
    const fileName = <?php echo json_encode('ispsc_qr_' . preg_replace('/[^A-Za-z0-9_-]+/', '_', $student_number ?: (string)$student_id) . '.png'); ?>;
    function say(text) { $('qrMsg').textContent = text; }

    if (window.QRCode) {
        new QRCode($('qrcode'), { text: qrData, width: 480, height: 480, colorDark: '#000000', colorLight: '#ffffff', correctLevel: QRCode.CorrectLevel.M });
    } else {
        say('The QR image could not load. Check your connection and reload, or use the code text below.');
    }

    // The saved image carries a white margin (scanners need it) and the owner's name.
    $('downloadBtn').addEventListener('click', function () {
        const src = $('qrcode').querySelector('canvas') || $('qrcode').querySelector('img');
        if (!src) { say('The QR code is not ready. Reload the page and try again.'); return; }
        const c = document.createElement('canvas'); c.width = 600; c.height = 700;
        const g = c.getContext('2d');
        g.fillStyle = '#ffffff'; g.fillRect(0, 0, c.width, c.height);
        g.imageSmoothingEnabled = false; g.drawImage(src, 60, 60, 480, 480);
        g.fillStyle = '#000000'; g.textAlign = 'center';
        g.font = 'bold 30px sans-serif'; g.fillText(label[0], 300, 600, 540);
        g.font = '24px sans-serif'; g.fillText(label[1], 300, 642, 540);
        const link = document.createElement('a');
        link.download = fileName; link.href = c.toDataURL('image/png');
        document.body.appendChild(link); link.click(); link.remove();
        say('Download requested. Check your Downloads folder or photos. If it is not there, take a screenshot of the code.');
    });
    $('copyBtn').addEventListener('click', function () {
        (navigator.clipboard ? navigator.clipboard.writeText(qrData) : Promise.reject()).then(
            () => say('Code text copied.'),
            () => { const r = document.createRange(); r.selectNodeContents($('qrText')); const sel = getSelection(); sel.removeAllRanges(); sel.addRange(r); say('Code text selected. Copy it with your device\u2019s copy command.'); });
    });
</script>
</body>
</html>
