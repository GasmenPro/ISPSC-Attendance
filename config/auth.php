<?php
// Shared session, RBAC, CSRF, QR-token and upload helpers. Every page/endpoint starts here.
require_once __DIR__ . '/db.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS'])]);
    session_start();
}

// URL prefix of the project (e.g. /attendancemain), derived from the filesystem.
$_root = str_replace('\\', '/', realpath($_SERVER['DOCUMENT_ROOT'] ?? '') ?: '');
define('APP_BASE', rtrim(substr(str_replace('\\', '/', realpath(__DIR__ . '/..')), strlen($_root)), '/'));

function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

function json_out(array $data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
}

/* ---------- CSRF ---------- */
function csrf_token(): string { return $_SESSION['csrf'] ??= bin2hex(random_bytes(16)); }
function csrf_field(): string { return '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">'; }
function csrf_ok(): bool {
    $sent = $_POST['csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    return is_string($sent) && hash_equals(csrf_token(), $sent);
}
// Pages: redirect with a flash error. Endpoints ($json): 403 JSON.
function require_csrf(bool $json = false): void {
    if (csrf_ok()) return;
    if ($json) json_out(['success' => false, 'message' => 'Invalid or missing security token. Reload the page.'], 403);
    http_response_code(403);
    exit('Invalid or missing security token. Go back, reload the page and try again.');
}

/* ---------- Identity: always re-checked against the database ---------- */
function current_user(): ?array {
    global $conn;
    $id = (int)($_SESSION['user_id'] ?? 0);
    $role = $_SESSION['role'] ?? '';
    if (!$id) return null;
    if ($role === 'student') {
        $sql = "SELECT student_id AS id, CONCAT(first_name,' ',last_name) AS fullname, profile_picture FROM students
                WHERE student_id = ? AND status = 'active' AND deleted_at IS NULL";
    } elseif ($role === 'admin') {
        $sql = "SELECT admin_id AS id, full_name AS fullname, NULL AS profile_picture FROM admins
                WHERE admin_id = ? AND status = 'active'";
    } else {
        return null;
    }
    $st = $conn->prepare($sql);
    $st->bind_param('i', $id);
    $st->execute();
    $u = $st->get_result()->fetch_assoc();
    if ($u) {
        $u['role'] = $role;
        $_SESSION['fullname'] = $u['fullname'];
        $_SESSION['profile_picture'] = $u['profile_picture'];
    }
    return $u ?: null;
}

function require_role(string $role, bool $json = false): array {
    $u = current_user();
    if ($u && $u['role'] === $role) { header('Cache-Control: no-store'); return $u; }   // signed-in pages are not kept for the Back button after logout
    if ($json) json_out(['success' => false, 'message' => $u ? 'Forbidden' : 'Please log in again.'], $u ? 403 : 401);
    if (!$u) { $_SESSION = []; }
    header('Location: ' . APP_BASE . ($u ? "/{$u['role']}/dashboard.php" : '/index.php'));
    exit;
}

function login_session(string $role, int $id): void {
    session_regenerate_id(true);
    $_SESSION = ['role' => $role, 'user_id' => $id];
    csrf_token();
}

/* ---------- Student QR: one fixed, signed credential per student ----------
   No expiry, so the student can download it once and show it without internet. The signature stops anyone making
   a code for another student; whether the account is still active is read from the database on every scan.
   Changing config/secret.key voids every downloaded code. */
function qr_secret(): string {
    if (getenv('ATT_SECRET')) return getenv('ATT_SECRET');
    $f = __DIR__ . '/secret.key';
    if (!is_file($f)) file_put_contents($f, bin2hex(random_bytes(32)), LOCK_EX);
    return trim(file_get_contents($f));
}
function qr_token_make(int $student_id): string {
    $p = 'ISPSC2.' . $student_id;
    return $p . '.' . hash_hmac('sha256', 'qr-fixed|' . $p, qr_secret());
}
// Returns the student_id, or null. $why is 'old' for a genuine five-minute code from before, otherwise 'invalid'.
function qr_token_read(string $token, &$why = null): ?int {
    $why = 'invalid';
    if (preg_match('/^ISPSC2\.([1-9]\d{0,9})\./', $token, $m) && hash_equals(qr_token_make((int)$m[1]), $token)) return (int)$m[1];
    $parts = explode('.', $token);
    if (count($parts) === 2 && hash_equals(hash_hmac('sha256', $parts[0], qr_secret()), $parts[1])) $why = 'old';   // never accepted
    return null;
}

/* ---------- Profile photos ---------- */
function photo_dir(): string { return rtrim(getenv('ATT_UPLOAD_DIR') ?: dirname(__DIR__) . '/assets/img/uploads', "/\\") . '/'; }
function photo_url(?string $pic): string { return $pic ? APP_BASE . '/assets/img/uploads/' . rawurlencode($pic) : ''; }
// One-shot status messages stored by POST handlers; rendered as accessible alerts, always escaped.
function flash_html(): string {
    $out = '';
    foreach (['success' => ['success', 'status', 'fa-circle-check'], 'error' => ['danger', 'alert', 'fa-circle-exclamation']] as $k => [$cls, $role, $icon]) {
        if (!empty($_SESSION[$k])) {
            $out .= '<div class="alert alert-' . $cls . '" role="' . $role . '"><i class="fas ' . $icon . ' me-2" aria-hidden="true"></i>' . h($_SESSION[$k]) . '</div>';
            unset($_SESSION[$k]);
        }
    }
    return $out;
}

function avatar(?string $pic, string $name, int $size = 40): string {
    $s = "width:{$size}px;height:{$size}px;font-size:" . round($size * .4) . "px";
    if ($pic && is_file(photo_dir() . $pic)) {
        return '<img class="avatar" src="' . h(photo_url($pic)) . '" alt="' . h($name) . '" style="' . $s . '">';
    }
    return '<span class="avatar" style="' . $s . '" aria-hidden="true">' . h(strtoupper(mb_substr(trim($name), 0, 1))) . '</span>';
}
// Validates by content (not the client's name/MIME), stores under a random name. Returns filename or null with $err set.
function save_profile_photo(?array $f, &$err): ?string {
    $err = '';
    if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return null;
    if ($f['error'] !== UPLOAD_ERR_OK) { $err = 'Upload failed (error ' . $f['error'] . ').'; return null; }
    if ($f['size'] > 2 * 1024 * 1024) { $err = 'Photo must be 2 MB or smaller.'; return null; }
    $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
    $info = @getimagesize($f['tmp_name']);
    if (!isset($ext[$mime]) || !$info || $info['mime'] !== $mime || $info[0] > 4000 || $info[1] > 4000) {
        $err = 'Photo must be a real JPG, PNG or WebP image (max 4000x4000).';
        return null;
    }
    $name = time() . '_' . bin2hex(random_bytes(8)) . '.' . $ext[$mime];
    if (!is_dir(photo_dir())) mkdir(photo_dir(), 0755, true);
    if (!move_uploaded_file($f['tmp_name'], photo_dir() . $name)) { $err = 'Could not save the photo.'; return null; }
    return $name;
}

/* ---------- Attendance totals: the single definition used by admin AND student pages ----------
   Only explicit records count; records before the enrollment date or in the future are ignored. */
function attendance_totals(mysqli $conn, string $where, array $params, string $types): array {
    $st = $conn->prepare("SELECT sse.enrollment_id,
            COALESCE(SUM(sa.status='present'),0) present, COALESCE(SUM(sa.status='late'),0) late,
            COALESCE(SUM(sa.status='absent'),0) absent, COALESCE(SUM(sa.status='excused'),0) excused
        FROM student_subject_enrollments sse
        LEFT JOIN subject_attendance sa ON sa.enrollment_id = sse.enrollment_id
             AND sa.date >= sse.enrollment_date AND sa.date <= CURDATE()
        WHERE $where GROUP BY sse.enrollment_id");
    $st->bind_param($types, ...$params);
    $st->execute();
    $out = [];
    foreach ($st->get_result() as $r) $out[$r['enrollment_id']] = $r;
    return $out;
}
