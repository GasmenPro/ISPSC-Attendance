<?php
// QR scanner, locked to one class and date (?offering_id=&date=). Without them it asks which session to open.
require_once __DIR__ . '/../config/auth.php';
require_role('admin');
require_once __DIR__ . '/../includes/attendance_session.php';

$offerings = $conn->query("SELECT so.offering_id, s.subject_code, s.subject_name, c.course_code, so.year_level, so.section
    FROM subject_offerings so JOIN subjects s ON s.subject_id = so.subject_id JOIN courses c ON c.course_id = so.course_id
    WHERE so.status = 'active' ORDER BY s.subject_code, c.course_code, so.year_level, so.section")->fetch_all(MYSQLI_ASSOC);
$offerings = array_column($offerings, null, 'offering_id');
$name = fn(array $o) => "{$o['subject_code']} — {$o['subject_name']} ({$o['course_code']} {$o['year_level']}-{$o['section']})";

$offering_id = (int)($_GET['offering_id'] ?? 0);
$date = $_GET['date'] ?? '';
$dt = is_string($date) ? DateTime::createFromFormat('!Y-m-d', $date) : false;
$class = $dt && $dt->format('Y-m-d') === $date && $date <= date('Y-m-d') ? ($offerings[$offering_id] ?? null) : null;
$state = $class ? att_state($conn, $offering_id, $date) : null;
if ($class) $counts = att_counts($conn, $date, $offering_id)[$offering_id] ?? ATT_NO_COUNTS;
$unfinished = $class ? [] : $conn->query("SELECT offering_id, date, status FROM attendance_sessions WHERE status <> 'closed' ORDER BY date DESC, offering_id")->fetch_all(MYSQLI_ASSOC);
$unfinished = array_filter($unfinished, fn($u) => isset($offerings[$u['offering_id']]));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php include __DIR__ . '/../includes/ui_assets.php'; ?>
    <title>QR scanner | ISPSC Attendance</title>
    <?php if ($state === 'open'): ?><script src="https://unpkg.com/html5-qrcode@2.3.8/html5-qrcode.min.js"></script><?php endif; ?>
</head>
<body>
<?php include 'includes/navbar.php'; include 'includes/sidebar.php'; ?>

<main id="mainContent">
<div class="page">
    <div class="page-head">
        <div class="page-head-main">
            <h1 class="page-title">QR scanner</h1>
            <p class="page-sub">Scan a student’s QR code, check their photo and details, then confirm. Scanning alone records nothing. Times are recorded in Philippine time (UTC+8).</p>
        </div>
        <div class="page-actions">
            <a href="manage_attendance.php<?php echo $class ? '?date=' . h($date) : ''; ?>" class="btn btn-outline-secondary"><i class="fas fa-list" aria-hidden="true"></i> Attendance list</a>
            <?php if ($class): ?><a href="record_attendance.php?offering_id=<?php echo $offering_id; ?>&amp;date=<?php echo h($date); ?>" class="btn btn-outline-secondary"><i class="fas fa-pen" aria-hidden="true"></i> Record by hand</a><?php endif; ?>
        </div>
    </div>

    <?php echo flash_html(); ?>

    <?php if (!$class): ?>
    <section class="panel mb-3" aria-labelledby="h-open">
        <div class="panel-head"><h2 class="panel-title" id="h-open">Open attendance for a class</h2></div>
        <div class="panel-body">
            <?php if (!$offerings): ?>
                <p class="mb-0">There are no active offerings. <a href="add_offering.php">Add one</a> first.</p>
            <?php else: ?>
            <form method="post" action="attendance_session.php" class="row g-3 align-items-end">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="open">
                <div class="col-md-6">
                    <label for="offeringPick" class="form-label">Subject offering</label>
                    <select id="offeringPick" name="offering_id" class="form-select" required>
                        <option value="">Choose the class you are taking attendance for</option>
                        <?php foreach ($offerings as $id => $o): ?><option value="<?php echo (int)$id; ?>"><?php echo h($name($o)); ?></option><?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3">
                    <label for="datePick" class="form-label">Class date</label>
                    <input type="date" id="datePick" name="date" class="form-control" value="<?php echo date('Y-m-d'); ?>" max="<?php echo date('Y-m-d'); ?>" required>
                </div>
                <div class="col-md-3 d-grid"><button type="submit" class="btn btn-primary"><i class="fas fa-play" aria-hidden="true"></i> Open attendance</button></div>
            </form>
            <p class="help mt-3 mb-0">A paused session resumes where you left it. A closed one cannot be reopened.</p>
            <?php endif; ?>
        </div>
    </section>
    <?php if ($unfinished): ?>
    <section class="panel" aria-labelledby="h-unfinished">
        <div class="panel-head"><h2 class="panel-title" id="h-unfinished">Not yet closed</h2></div>
        <div class="panel-body">
            <ul class="list-unstyled mb-0 d-grid gap-2">
                <?php foreach ($unfinished as $u): $label = $name($offerings[$u['offering_id']]) . ' · ' . date('M j, Y', strtotime($u['date'])); ?>
                    <li class="d-flex flex-wrap align-items-center gap-2"><?php echo att_state_html($u['status']); ?> <a href="scan_qr.php?offering_id=<?php echo (int)$u['offering_id']; ?>&amp;date=<?php echo h($u['date']); ?>"><?php echo h($label); ?></a></li>
                <?php endforeach; ?>
            </ul>
        </div>
    </section>
    <?php endif; ?>

    <?php else: ?>
    <section class="panel mb-3" aria-labelledby="h-class">
        <div class="panel-head"><h2 class="panel-title" id="h-class"><?php echo h($name($class)); ?></h2><?php echo att_state_html($state); ?></div>
        <div class="panel-body">
            <p class="mb-2">Class date: <strong><?php echo h(date('l, F j, Y', strtotime($date))); ?></strong></p>
            <?php echo att_counts_html($counts); ?>
            <div class="d-flex flex-wrap gap-2 mt-3">
            <?php if ($state === 'open'):
                echo att_button('pause', $offering_id, $date, '<i class="fas fa-pause" aria-hidden="true"></i> Pause scanning');
                echo att_close_button($offering_id, $date, "{$class['subject_code']} {$class['course_code']} {$class['year_level']}-{$class['section']}", $counts['missing']);
            elseif ($state === 'paused'):
                echo att_button('open', $offering_id, $date, '<i class="fas fa-play" aria-hidden="true"></i> Resume attendance');
                echo att_close_button($offering_id, $date, "{$class['subject_code']} {$class['course_code']} {$class['year_level']}-{$class['section']}", $counts['missing']);
            elseif ($state === null):
                echo att_button('open', $offering_id, $date, '<i class="fas fa-play" aria-hidden="true"></i> Open attendance');
            endif; ?>
            </div>
            <?php if ($state === 'open'): ?><p class="help mt-2 mb-0">You can leave this page and come back. Nobody is marked absent until you press Close attendance.</p>
            <?php elseif ($state === 'paused'): ?><p class="help mt-3 mb-0">Scanning is paused. Saved records are kept and nobody has been marked absent.</p>
            <?php elseif ($state === 'closed'): ?><p class="mb-0">Attendance is closed and cannot be reopened or scanned. To change a status, <a href="record_attendance.php?offering_id=<?php echo $offering_id; ?>&amp;date=<?php echo h($date); ?>">correct it on the Attendance page</a>.</p>
            <?php else: ?><p class="help mt-3 mb-0">Open attendance to start scanning.</p><?php endif; ?>
        </div>
    </section>
    <?php endif; ?>

    <?php if ($state === 'open'): ?>
    <input type="hidden" id="offeringSel" value="<?php echo $offering_id; ?>" data-label="<?php echo h($name($class)); ?>">
    <input type="hidden" id="dateSel" value="<?php echo h($date); ?>">
    <div class="alert alert-danger" id="stopped" role="alert" hidden>
        <strong>Scanning has stopped.</strong> <span id="stoppedText"></span>
        <a class="alert-link" href="scan_qr.php?offering_id=<?php echo $offering_id; ?>&amp;date=<?php echo h($date); ?>">Reload this page</a>
    </div>

    <div class="scan-grid">
        <div class="stack">
            <section class="panel" aria-labelledby="h-scan">
                <div class="panel-head"><h2 class="panel-title" id="h-scan">Scan the QR code</h2></div>
                <div class="panel-body">
                    <div id="camNotice" class="alert alert-warning d-none" role="alert">
                        <strong>The camera is blocked on this address.</strong>
                        Browsers only allow the camera on <code>https://</code> pages or <code>localhost</code>, and this page is on plain <code id="camHost"></code>.
                        <div class="mt-2"><a class="btn btn-primary btn-sm" id="camHttpsLink" href="#"><i class="fas fa-lock" aria-hidden="true"></i> Open the secure (HTTPS) version</a></div>
                        <div class="small mt-2">Your browser will warn that the certificate is not trusted (it is a local XAMPP certificate). Choose <em>Advanced</em>, then <em>Proceed</em>. Without HTTPS you can still use <strong>Scan an Image File</strong> below (on a phone it can open the camera app) or paste the code.</div>
                    </div>
                    <div id="reader" class="scan-reader"></div>
                    <div class="scan-status">
                        <i class="fas fa-circle-info" aria-hidden="true"></i>
                        <div><div class="label">Status</div><div id="result" role="status" aria-live="polite" tabindex="-1">Waiting for a QR code</div></div>
                    </div>
                </div>
            </section>
        </div>

        <div class="stack">
            <section class="panel" aria-labelledby="h-manual">
                <div class="panel-head"><h2 class="panel-title" id="h-manual">No camera? Paste the code</h2></div>
                <div class="panel-body">
                    <label for="manualQRInput" class="form-label">QR code text</label>
                    <div class="d-flex gap-2">
                        <input type="text" id="manualQRInput" class="form-control" autocomplete="off" spellcheck="false" aria-describedby="manualHelp">
                        <button class="btn btn-primary" type="button" id="manualBtn"><i class="fas fa-magnifying-glass" aria-hidden="true"></i> Look up</button>
                    </div>
                    <div id="manualHelp" class="form-text">Paste the long code shown under the student’s QR, then press Look up.</div>
                </div>
            </section>
            <section class="panel" aria-labelledby="h-how">
                <div class="panel-head"><h2 class="panel-title" id="h-how">How it works</h2></div>
                <div class="panel-body">
                    <ol class="steps">
                        <li>Scan the code. Nothing is recorded yet.</li>
                        <li>Compare the photo and details with the person in front of you.</li>
                        <li>Choose a status and press <strong>Confirm</strong>. Cancel records nothing.</li>
                        <li>Need a break? Press <strong>Pause scanning</strong>. Resume from the Attendance list.</li>
                        <li>When everyone is in, press <strong>Close attendance</strong> to mark the rest absent.</li>
                    </ol>
                </div>
            </section>
        </div>
    </div>
    <?php endif; ?>
</div>
</main>

<?php if ($state === 'open'): ?>
<!-- Rejected scan: stays on screen until dismissed or a good code is scanned. The role="alert" wrapper is always present so it is announced. -->
<div class="qr-alert" role="alert">
    <div class="qr-alert-box" id="qrAlert" hidden>
        <i class="fas fa-triangle-exclamation" aria-hidden="true"></i>
        <div class="minw-0"><strong id="qrAlertTitle"></strong><div id="qrAlertText"></div></div>
        <button type="button" class="btn btn-light btn-sm" id="qrAlertClose">Dismiss</button>
    </div>
</div>

<!-- Verification dialog: filled with textContent only -->
<div class="modal fade" id="verifyModal" tabindex="-1" data-bs-backdrop="static" data-bs-keyboard="false" aria-labelledby="verifyTitle" aria-describedby="verifyDesc">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header"><h2 class="modal-title" id="verifyTitle">Verify student</h2></div>
            <div class="modal-body">
                <div class="verify-top" id="verifyDesc">
                    <img id="vPhoto" class="verify-photo" alt="Student photo" src="data:image/gif;base64,R0lGODlhAQABAAAAACH5BAEKAAEALAAAAAABAAEAAAICTAEAOw==">
                    <div>
                        <div id="vName"></div>
                        <div class="help" id="vNumber"></div>
                        <div id="vCourse"></div>
                        <div id="vYearSec"></div>
                        <div class="help mt-1" id="vSubject"></div>
                    </div>
                </div>
                <div class="alert alert-warning py-2 d-none" id="vExisting" role="alert"></div>
                <label class="form-label" for="vStatus">Attendance status</label>
                <select id="vStatus" class="form-select mb-3">
                    <option value="present">Present</option><option value="late">Late</option>
                    <option value="absent">Absent</option><option value="excused">Excused</option>
                </select>
                <label class="form-label" for="vRemarks">Remarks <span class="help">(optional)</span></label>
                <input type="text" id="vRemarks" class="form-control" maxlength="255">
                <div class="alert alert-danger py-2 mt-3 mb-0 d-none" id="vError" role="alert"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" id="vCancel">Cancel — record nothing</button>
                <button type="button" class="btn btn-primary" id="vConfirm">Confirm attendance</button>
            </div>
        </div>
    </div>
</div>

<?php endif; ?>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="<?php echo h(APP_BASE); ?>/assets/js/ui.js"></script>
<?php if ($state === 'open'): ?>
    <script>
        const CSRF = <?php echo json_encode(csrf_token()); ?>;
        const $ = id => document.getElementById(id);
        const modal = new bootstrap.Modal($('verifyModal'));
        let scanner = null, busy = false, modalOpen = false, uncertain = false;   // uncertain: a confirm was sent and its outcome is unknown
        let shown = false, closing = false;   // dialog fully open / asked to close. modalOpen stays true until it is really gone.
        let ctx = null, opener = null;   // {token, offering, date, label}: exactly what was previewed; confirm uses this, never the live form
        let rejected = null;             // {key, at}: the code the alert is about, so repeated camera frames do not re-send it
        let stopped = false;             // the server said this session is no longer open

        function showAlert(title, text) { $('qrAlertTitle').textContent = title; $('qrAlertText').textContent = text; $('qrAlert').hidden = false; }
        function hideAlert() { $('qrAlert').hidden = true; }
        $('qrAlertClose').addEventListener('click', () => { hideAlert(); $('result').focus(); });

        function say(text, cls) { $('result').textContent = text; $('result').className = cls || ''; }
        function lockControls(on) { $('manualBtn').disabled = on || stopped; $('manualQRInput').disabled = on || stopped; }

        // Paused or closed in another tab or on another device: the server refuses every code, so release the camera.
        function stopScanning(why) {
            stopped = true;
            $('stoppedText').textContent = why;
            $('stopped').hidden = false;
            if (scanner) { try { Promise.resolve(scanner.clear()).catch(() => {}); } catch (e) {} scanner = null; }
        }

        // Keeps the totals, and the number in the Close question, current without a reload.
        function showCounts(c) {
            if (!c) return;
            document.querySelectorAll('[data-count]').forEach(n => { n.textContent = c[n.dataset.count]; });
            const f = $('closeForm');
            f.dataset.confirm = f.dataset.template.replace('{n}', c.missing);
        }

        async function api(action, c, extra) {
            const body = new URLSearchParams({ csrf: CSRF, action, token: c.token, offering_id: c.offering, date: c.date, ...extra });
            try {
                const res = await fetch('attendance_api.php', { method: 'POST', credentials: 'same-origin', body });
                return await res.json();
            } catch (e) {
                return { success: false, network: true, message: 'Could not reach the server. Check your connection and try again.' };
            }
        }

        // Step 1: look the student up. No attendance is written here.
        async function lookup(text, typed) {
            if (busy || modalOpen || stopped) return;
            const key = [text.trim(), $('offeringSel').value, $('dateSel').value].join('|');
            // A camera keeps reporting the code in view; stay quiet until it has been gone for 3 seconds. Typed lookups always run.
            if (!typed && rejected && rejected.key === key && Date.now() - rejected.at < 3000) { if (!rejected.retry) rejected.at = Date.now(); return; }
            ctx = null;   // a new scan always discards whatever was previewed before
            opener = document.activeElement && document.activeElement !== document.body ? document.activeElement : null;
            busy = true; lockControls(true);
            const c = { token: text.trim(), offering: $('offeringSel').value, date: $('dateSel').value,
                        label: $('offeringSel').dataset.label };
            say('Looking up…', '');
            try {
                const r = await api('preview', c);
                if (!r.success) {
                    const why = r.message || 'Lookup failed.';
                    rejected = { key, at: Date.now(), retry: !!r.network };
                    showAlert(r.error === 'invalid_qr' ? 'Invalid QR code. Nothing was recorded.' : r.network ? 'Could not check the code. Nothing was recorded.' : 'Not recorded.', why);
                    if (r.error === 'session') stopScanning(why);
                    say(why, 'error'); lockControls(false); return;
                }
                rejected = null; hideAlert(); showCounts(r.counts);
                ctx = c; uncertain = false; $('vCancel').textContent = 'Cancel — record nothing';
                const s = r.student;
                $('vName').textContent = s.name;
                $('vNumber').textContent = s.student_number;
                $('vCourse').textContent = s.course;
                $('vYearSec').textContent = 'Year ' + s.year_level + ' · Section ' + s.section;
                $('vSubject').textContent = c.label + ' · ' + c.date;
                $('vPhoto').alt = 'Photo of ' + s.name;
                $('vPhoto').src = s.photo || 'data:image/svg+xml,' + encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" width="96" height="96"><rect width="96" height="96" fill="#e5e7eb"/></svg>');
                $('vExisting').textContent = r.existing_status ? 'Already recorded as "' + r.existing_status + '" for this date. Confirming will be refused; correct it on the Attendance page.' : '';
                $('vExisting').classList.toggle('d-none', !r.existing_status);
                $('vError').classList.add('d-none');
                $('vStatus').value = 'present'; $('vRemarks').value = '';
                $('vConfirm').disabled = !!r.existing_status; $('vCancel').disabled = false;
                if (scanner) try { scanner.pause(true); } catch (e) {}
                modalOpen = true;
                modal.show();
                say('Waiting for your confirmation…', '');
            } catch (e) {
                showAlert('Could not check the code. Nothing was recorded.', 'Try again.');
                say('Lookup failed. Try again.', 'error'); lockControls(false);
            } finally {
                busy = false;
            }
        }

        // Bootstrap silently ignores hide() while the dialog is still fading in, so a quick Cancel is finished on 'shown'.
        function closeModal() {
            closing = true; ctx = null; $('vConfirm').disabled = true;   // nothing can be confirmed from this point
            if (shown) modal.hide();
        }
        $('verifyModal').addEventListener('shown.bs.modal', () => { shown = true; if (closing) modal.hide(); });
        // Only once the dialog is gone: unlock, restart the camera, and return focus to whatever started the lookup
        // (the Look up button / paste box), or to the status line after a camera scan.
        $('verifyModal').addEventListener('hidden.bs.modal', () => {
            shown = closing = modalOpen = false; ctx = null; lockControls(false);
            if (scanner) try { scanner.resume(); } catch (e) {}
            const el = opener && document.contains(opener) && opener.offsetParent !== null && !opener.disabled ? opener : $('result');
            el.focus(); opener = null;
        });

        // Step 2: only this writes, for the previewed context. One request at a time; Cancel is locked while it is in flight.
        $('vConfirm').addEventListener('click', async () => {
            if (busy || !ctx) return;
            busy = true; $('vConfirm').disabled = true; $('vCancel').disabled = true;
            let r;
            try {
                r = await api('confirm', ctx, { status: $('vStatus').value, remarks: $('vRemarks').value });
            } catch (e) {
                r = { success: false, network: true, message: 'Unexpected error. Check the Attendance page before retrying.' };
            }
            busy = false;
            if (r.network) { uncertain = true; $('vCancel').textContent = 'Close — check Attendance'; }
            if (r.success) {
                say($('vName').textContent + ' recorded as ' + r.status + '.', 'success');
                showCounts(r.counts);
                closeModal();
            } else {
                // The write may or may not have happened if the network failed; allow a retry (the server refuses duplicates) or Cancel.
                $('vError').textContent = r.network ? r.message + ' If unsure, re-scan: an existing record is reported.' : r.message;
                $('vError').classList.remove('d-none');
                $('vConfirm').disabled = false; $('vCancel').disabled = false;
                if (r.error === 'session') { $('vConfirm').disabled = true; stopScanning(r.message); }
            }
        });
        $('vCancel').addEventListener('click', () => {
            if (busy) return;
            if (closing) return;
            // Only claim "nothing recorded" if no confirm was ever submitted without an answer.
            say(uncertain ? 'Closed. The last confirmation got no reply, so it may have been saved. Check the Attendance page before scanning again.' : 'Cancelled — nothing recorded.', uncertain ? 'error' : '');
            closeModal();
        });

        $('manualBtn').addEventListener('click', () => { if (!$('manualQRInput').value.trim()) { say('Paste the QR code text first.', 'error'); $('manualQRInput').focus(); return; } lookup($('manualQRInput').value, true); $('manualQRInput').value = ''; });
        $('manualQRInput').addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); $('manualBtn').click(); } });

        document.addEventListener('DOMContentLoaded', () => {
            // Camera access needs a secure context. Over http://<LAN address> the browser refuses, so say why and offer the HTTPS address.
            if (!window.isSecureContext) {
                $('camHost').textContent = location.origin;
                $('camHttpsLink').href = 'https://' + location.hostname + location.pathname + location.search;
                $('camNotice').classList.remove('d-none');
            }
            scanner = new Html5QrcodeScanner('reader', { fps: 10, qrbox: (w, h) => { const m = Math.min(w, h, 300); return { width: Math.floor(m * .8), height: Math.floor(m * .8) }; }, rememberLastUsedCamera: true }, false);
            scanner.render(text => lookup(text), () => {});
            // Start the camera straight away. If the browser says no, the scanner's own buttons stay for another try.
            const pressed = {};
            if (window.isSecureContext) new MutationObserver(() => {
                ['html5-qrcode-button-camera-permission', 'html5-qrcode-button-camera-start'].forEach(id => {
                    const b = $(id);
                    if (b && !pressed[id] && !b.disabled && b.offsetParent) { pressed[id] = true; b.click(); }
                });
            }).observe($('reader'), { childList: true, subtree: true, attributes: true });
        });
    </script>
<?php endif; ?>
</body>
</html>
