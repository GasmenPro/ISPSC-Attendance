<?php
// Integration self-check. Run:  C:\xampp\php\php.exe tests\run.php
// Builds a uniquely named THROWAWAY database (attendance_test_<random>) and a throwaway PHP server on a free local port.
// It never touches the real `attendancemain` database, real accounts or real uploads.
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$root = dirname(__DIR__);
// A fresh name per run: a database that already exists is never touched, reused or dropped.
define('DB', 'attendance_test_' . bin2hex(random_bytes(5)));
$probe = stream_socket_server('tcp://127.0.0.1:0');
define('PORT', (int)explode(':', stream_socket_get_name($probe, false))[1]);   // a free port, so a running server is never hit
fclose($probe);
define('BASE', 'http://127.0.0.1:' . PORT . '/');
const PW = 'Test#12345';
$secret = 'test-only-secret';
date_default_timezone_set('Asia/Manila');   // the test's own "today" must match the app's
// The app server below starts in a foreign zone that is currently on a different calendar day, so a missed timezone shows up.
$foreign = (int)gmdate('G', time() + 8 * 3600) < 18 ? 'Pacific/Pago_Pago' : 'Pacific/Kiritimati';
$uploads = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'att_test_uploads_' . getmypid();
$log = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'att_test_server_' . getmypid() . '.log';
@mkdir($uploads);

$env = array_merge(getenv(), ['ATT_DB_NAME' => DB, 'ATT_SECRET' => $secret, 'ATT_UPLOAD_DIR' => $uploads]);
foreach (['ATT_DB_NAME' => DB, 'ATT_SECRET' => $secret, 'ATT_UPLOAD_DIR' => $uploads] as $k => $v) putenv("$k=$v");

/* ---------- tiny harness ---------- */
$pass = $fail = 0;
function check(string $name, $ok, string $detail = ''): void {
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? '  PASS ' : '  FAIL ') . $name . (!$ok && $detail !== '' ? "  -> $detail" : '') . "\n";
}
function section(string $t): void { echo "\n== $t\n"; }

class Client {
    public string $jar;
    function __construct() { $this->jar = tempnam(sys_get_temp_dir(), 'cj'); }
    function req(string $method, string $path, $data = null, array $opt = []): array {
        $ch = curl_init(BASE . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar, CURLOPT_TIMEOUT => 20] + $opt);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            $multipart = is_array($data) && array_filter($data, fn($v) => $v instanceof CURLFile);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $multipart ? $data : http_build_query($data ?? []));
        }
        $raw = curl_exec($ch);
        $hs = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        $head = substr((string)$raw, 0, $hs); $body = substr((string)$raw, $hs);
        preg_match('/^Location:\s*(.+)$/mi', $head, $m);
        return ['code' => $code, 'body' => $body, 'loc' => trim($m[1] ?? ''), 'json' => json_decode($body, true), 'head' => $head];
    }
    function get(string $p, array $opt = []): array { return $this->req('GET', $p, null, $opt); }
    function post(string $p, array $d = [], array $opt = []): array { return $this->req('POST', $p, $d, $opt); }
    function csrf(string $page): string {
        $b = $this->get($page)['body'];
        if (preg_match('/name="csrf" value="([^"]+)"/', $b, $m) || preg_match('/const CSRF = "([^"]+)"/', $b, $m)) return $m[1];
        throw new RuntimeException("no csrf token on $page");
    }
    function login(string $id, string $pw = PW): array { return $this->post('backend/login_process.php', ['login_id' => $id, 'password' => $pw]); }
}

function b64u(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
// The fixed student code, and the five-minute format it replaced (which must now be refused).
function make_token(int $sid, string $secret): string {
    $p = "ISPSC2.$sid";
    return $p . '.' . hash_hmac('sha256', "qr-fixed|$p", $secret);
}
function old_token(int $sid, int $exp, string $secret): string {
    $p = b64u(json_encode(['s' => $sid, 'e' => $exp, 'n' => 'x']));
    return $p . '.' . hash_hmac('sha256', $p, $secret);
}
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
function tmpfile_with(string $content, string $ext): string { $f = tempnam(sys_get_temp_dir(), 'up') . $ext; file_put_contents($f, $content); return $f; }

/* ---------- build the throwaway database ---------- */
$srv = new mysqli(getenv('ATT_DB_HOST') ?: 'localhost', getenv('ATT_DB_USER') ?: 'root', getenv('ATT_DB_PASS') ?: '');
if (!preg_match('/^attendance_test_[0-9a-f]{10}$/', DB)) exit("Refusing unexpected test database name
");
try { $srv->query('CREATE DATABASE `' . DB . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'); }   // fails if it already exists
catch (mysqli_sql_exception $e) { exit("Test database " . DB . " already exists; not touching it.
"); }
$created = true;
$php = PHP_BINARY;
$mig = fn() => shell_exec(escapeshellarg($php) . ' ' . escapeshellarg("$root/config/migrate.php") . ' 2>&1');
$m1 = $mig();
$db = new mysqli(getenv('ATT_DB_HOST') ?: 'localhost', getenv('ATT_DB_USER') ?: 'root', getenv('ATT_DB_PASS') ?: '', DB);
$db->query("SET time_zone = '+08:00'");
$db->query('SET FOREIGN_KEY_CHECKS=0');
foreach ($db->query('SHOW TABLES')->fetch_all() as [$t]) $db->query("TRUNCATE `$t`");   // fresh checkout schema, no copied records
$db->query('SET FOREIGN_KEY_CHECKS=1');

$hash = password_hash(PW, PASSWORD_DEFAULT);
$q = fn($sql) => $db->query($sql);
$q("INSERT INTO courses (course_id, course_code, course_name) VALUES (1,'TST','Test Course'),(2,'OTH','Other Course')");
$q("INSERT INTO admins (admin_id, username, password, email, full_name, status) VALUES
    (1,'admintest','$hash','admin@test.local','Admin Test','active'),(2,'admininactive','$hash','adminoff@test.local','Admin Off','inactive')");
$q("INSERT INTO students (student_id, student_number, first_name, last_name, email, password, course_id, year_level, section, status, deleted_at) VALUES
    (1,'T26-001','Ann<script>x</script>','Alpha','a@test.local','$hash',1,1,'A','active',NULL),
    (2,'T26-002','Bob','Beta','b@test.local','$hash',1,1,'A','active',NULL),
    (3,'T26-003','Cy','Gamma','c@test.local','$hash',1,1,'A','inactive',NULL),
    (4,'T26-004','Di','Delta','d@test.local','$hash',1,1,'A','active',NOW()),
    (5,'T26-005','Eve','Epsilon','e@test.local','$hash',1,1,'A','active',NULL),
    (6,'T26-006','Fay','Zeta','f@test.local','$hash',2,1,'A','active',NULL)");
$q("INSERT INTO subjects (subject_id, subject_code, subject_name) VALUES (1,'S1','Subject One'),(2,'S2','Subject Two'),(3,'S3','Subject Three')");
$q("INSERT INTO subject_offerings (offering_id, subject_id, course_id, year_level, section, semester, school_year, status) VALUES
    (1,1,1,1,'A','1st','2026-2027','active'),(2,2,1,1,'A','1st','2026-2027','active'),
    (3,3,1,1,'A','1st','2026-2027','active'),(4,1,1,1,'A','2nd','2026-2027','inactive')");
$q("INSERT INTO student_subject_enrollments (enrollment_id, student_id, offering_id, enrollment_date, status) VALUES
    (1,1,1,'2026-01-10','enrolled'),(2,1,2,'2026-01-10','enrolled'),(3,2,2,'2026-01-10','enrolled')");
$q("INSERT INTO subject_attendance (enrollment_id, date, status) VALUES
    (1,'2026-01-05','absent'),(1,'2026-02-02','present'),(1,'2026-02-03','absent'),(1,'2026-02-04','late'),(1,DATE_ADD(CURDATE(), INTERVAL 5 DAY),'absent'),
    (2,'2026-02-02','absent'),(2,'2026-02-03','absent')");
$count = fn($sql) => (int)$db->query($sql)->fetch_row()[0];
$today = date('Y-m-d');

/* ---------- start the throwaway server ---------- */
$proc = proc_open([$php, '-d', "date.timezone=$foreign", '-S','127.0.0.1:' . PORT, '-t', $root], [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, $root, $env);
$up = false;
for ($i = 0; $i < 40 && !$up; $i++) { usleep(250000); $up = @fsockopen('127.0.0.1', PORT) !== false; }
if (!$up) { echo "Server did not start\n"; exit(2); }

try {
section('Migration (fresh checkout + rerun)');
preg_match_all('/INSERT INTO `?(\w+)/i', file_get_contents("$root/config/schema.sql"), $ins);
check('the published schema.sql carries no data except the courses', $ins[1] === ['courses'], implode(',', $ins[1]));
check('fresh install loaded the schema', $count("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='" . DB . "'") >= 7, $m1);
$m2 = $mig();
check('migrate rerun is safe (no FAILED/SKIPPED)', !str_contains($m2, 'FAILED') && !str_contains($m2, 'SKIPPED') && str_contains($m2, 'Done.'), $m2);
$beforeRows = $count("SELECT COUNT(*) FROM subject_attendance") . ',' . $count("SELECT COUNT(*) FROM student_subject_enrollments");
$db->query('ALTER TABLE subject_attendance ADD INDEX tmp_enr (enrollment_id), DROP INDEX unique_attendance');
$db->query("INSERT INTO subject_attendance (enrollment_id, date, status) VALUES (3,'2026-03-01','present'),(3,'2026-03-01','absent')");
$m3 = $mig();
check('migrate refuses to add the key over duplicate rows and deletes nothing', str_contains($m3, 'SKIPPED subject_attendance') && $count("SELECT COUNT(*) FROM subject_attendance WHERE date='2026-03-01'") === 2, $m3);
$db->query("DELETE FROM subject_attendance WHERE date='2026-03-01' AND status='absent'");
$m4 = $mig();
check('after the duplicate is resolved, migrate adds the key', str_contains($m4, 'added   subject_attendance'), $m4);
$db->query("DELETE FROM subject_attendance WHERE date='2026-03-01'");
check('existing rows preserved', ($count("SELECT COUNT(*) FROM subject_attendance") . ',' . $count("SELECT COUNT(*) FROM student_subject_enrollments")) === $beforeRows);
$hasTerms = fn() => $count("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='" . DB . "' AND table_name='term_settings'") === 1;
$kept = fn() => $count("SELECT COUNT(*) FROM subject_attendance") . ',' . $count("SELECT COUNT(*) FROM student_subject_enrollments");
check('fresh schema does not create the withdrawn term_settings table', !$hasTerms());
$mig();
check('migrate does not create it either', !$hasTerms());
$oldTerms = function () use ($db) {   // what an install that had the midterm/finals feature still holds
    $db->query('CREATE TABLE term_settings (id TINYINT PRIMARY KEY, midterm_start DATE, midterm_end DATE, final_start DATE, final_end DATE)');
    $db->query("INSERT INTO term_settings VALUES (1,'2020-01-01','2020-01-31','2020-02-01','2020-02-29')");
};
$oldTerms();
$m5 = $mig();
check('migrate leaves an existing old table and its row alone', $hasTerms() && $count("SELECT COUNT(*) FROM term_settings") === 1 && !str_contains($m5, 'FAILED') && $kept() === $beforeRows, $m5);
$db->query('DROP TABLE term_settings');   // throwaway test database only
$sessionTable = fn() => $count("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='" . DB . "' AND table_name='attendance_sessions'") === 1;
$schema = fn() => preg_replace('/\s+/', ' ', $db->query('SHOW CREATE TABLE attendance_sessions')->fetch_row()[1]);
check('fresh schema includes attendance_sessions', $sessionTable());
$fromDump = $schema();
$db->query('DROP TABLE attendance_sessions');   // what an install from before sessions looks like
$data = fn() => json_encode([$db->query('SELECT * FROM subject_attendance ORDER BY attendance_id')->fetch_all(), $db->query('SELECT * FROM student_subject_enrollments ORDER BY enrollment_id')->fetch_all()]);
$was = $data();
$m6 = $mig();
check('migrate adds attendance_sessions to an older install', $sessionTable() && str_contains($m6, 'added   attendance_sessions'), $m6);
check('without rewriting attendance, and past dates get no session', $data() === $was && $count('SELECT COUNT(*) FROM attendance_sessions') === 0);
check('the migrated table matches the fresh-install one', $schema() === $fromDump, $schema() . ' | ' . $fromDump);
$m7 = $mig();
check('running it again leaves the table alone', str_contains($m7, 'ok      attendance_sessions') && !str_contains($m7, 'FAILED'), $m7);
// Open sessions the QR checks below scan into.
$q("INSERT INTO attendance_sessions (offering_id, date) VALUES (1,'$today'),(2,'$today'),(3,'$today'),(1,'2026-01-01')");

section('Login');
$s = new Client();
$r = $s->login('T26-001');
check('student logs in with student number', str_contains($r['loc'], 'student/dashboard.php'), $r['loc']);
$d = $s->get('student/dashboard.php');
check('student dashboard loads', $d['code'] === 200 && str_contains($d['body'], 'T26-001'));
check('name is HTML-escaped on the dashboard', !str_contains($d['body'], '<script>x</script>'));
$e = new Client();
check('student logs in with email', str_contains($e->login('b@test.local')['loc'], 'student/dashboard.php'));
$a = new Client();
check('admin logs in with username', str_contains($a->login('admintest')['loc'], 'admin/dashboard.php'));
check('admin logs in with email', str_contains((new Client)->login('admin@test.local')['loc'], 'admin/dashboard.php'));
$x = new Client(); $x->get('index.php'); $sid0 = file_get_contents($x->jar); $x->login('T26-002'); $sid1 = file_get_contents($x->jar);
check('session id is renewed at login', preg_match('/PHPSESSID\s+(\S+)/', $sid0, $m0) && preg_match('/PHPSESSID\s+(\S+)/', $sid1, $m1b) && $m0[1] !== $m1b[1]);
check('wrong password rejected', str_contains((new Client)->login('T26-001', 'nope')['loc'], 'invalid_password'));
check('inactive student rejected', str_contains((new Client)->login('T26-003')['loc'], 'inactive'));
check('deleted student rejected', str_contains((new Client)->login('T26-004')['loc'], 'not_found'));
check('inactive admin rejected', str_contains((new Client)->login('admininactive')['loc'], 'inactive'));
check('unknown account rejected', str_contains((new Client)->login('T99-999')['loc'], 'not_found'));
check('empty fields rejected', str_contains((new Client)->post('backend/login_process.php', ['login_id' => '', 'password' => ''])['loc'], 'empty'));

// A student holding an admin's username or email (possible through registration or import) must not lock the admin out.
$studentPw = 'Student#Only1';
$studentHash = password_hash($studentPw, PASSWORD_DEFAULT);
$q("INSERT INTO students (student_id, student_number, first_name, last_name, email, password, course_id, year_level, section) VALUES (90,'admintest','Clash','Student','admin@test.local','$studentHash',1,1,'Z')");
$go = fn(string $id, string $pw) => (new Client)->login($id, $pw)['loc'];
foreach (['admintest' => 'username', 'admin@test.local' => 'email'] as $id => $kind) {
    check("shared $kind: the admin password signs in the admin", str_contains($go($id, PW), 'admin/dashboard.php'), $go($id, PW));
    check("shared $kind: the student password signs in the student", str_contains($go($id, $studentPw), 'student/dashboard.php'));
    check("shared $kind: any other password is refused", str_contains($go($id, 'neither'), 'invalid_password'));
}
$q("UPDATE students SET status='inactive' WHERE student_id=90");
check('an inactive clashing student does not block the admin, and stays blocked itself', str_contains($go('admintest', PW), 'admin/dashboard.php') && str_contains($go('admintest', $studentPw), 'inactive'));
$q("DELETE FROM students WHERE student_id=90");

section('RBAC');
$anon = new Client();
foreach (['admin/dashboard.php', 'admin/scan_qr.php', 'admin/manage_students.php', 'admin/profile.php', 'admin/import_students.php', 'admin/record_attendance.php?offering_id=1', 'admin/view_attendance.php?offering_id=1', 'admin/attendance_report.php?offering_id=1', 'admin/attendance_report.php?offering_id=1&period=all&export=xlsx', 'admin/edit_student.php?id=2', 'admin/manage_subjects.php', 'admin/add_subject.php?id=1', 'admin/attendance_session.php', 'student/dashboard.php', 'student/profile.php', 'student/student_qr.php'] as $p) {
    $r = $anon->get($p);
    check("anonymous blocked: $p", $r['code'] === 302 && str_contains($r['loc'], 'index.php'), "{$r['code']} {$r['loc']}");
}
check('anonymous API -> 401', $anon->post('admin/attendance_api.php', ['action' => 'preview'])['code'] === 401);
foreach (['admin/dashboard.php', 'admin/manage_students.php', 'admin/profile.php', 'admin/import_students.php', 'admin/enroll_student.php?offering_id=1', 'admin/view_attendance.php?offering_id=1', 'admin/attendance_report.php?offering_id=1', 'admin/attendance_report.php?offering_id=1&period=all&export=xlsx', 'admin/edit_student.php?id=2', 'admin/manage_subjects.php', 'admin/add_subject.php?id=1', 'admin/attendance_session.php'] as $p) {
    $r = $s->get($p);
    check("student blocked from $p", $r['code'] === 302 && str_contains($r['loc'], 'student/dashboard.php'), "{$r['code']} {$r['loc']}");
}
check('student cannot call attendance API (403)', $s->post('admin/attendance_api.php', ['action' => 'preview'])['code'] === 403);
foreach (['student/dashboard.php', 'student/profile.php', 'student/student_qr.php'] as $p) {
    $r = $a->get($p);
    check("admin blocked from $p", $r['code'] === 302 && str_contains($r['loc'], 'admin/dashboard.php'), "{$r['code']} {$r['loc']}");
}
$forged = new Client();
$forged->get('index.php', [CURLOPT_COOKIE => 'gm_role=admin; gm_user_id=1; gm_fullname=Admin']);
$r = $forged->get('admin/dashboard.php', [CURLOPT_COOKIE => 'gm_role=admin; gm_user_id=1; gm_fullname=Admin']);
check('forged gm_role/gm_user_id cookies give no access', $r['code'] === 302 && str_contains($r['loc'], 'index.php'), "{$r['code']}");
$r = $forged->get('index.php', [CURLOPT_COOKIE => 'gm_role=admin; gm_user_id=1']);
check('index.php does not auto-login from cookies', $r['code'] === 200);
$db->query("UPDATE students SET status='inactive' WHERE student_id=2");
check('student deactivated mid-session loses access', $e->get('student/dashboard.php')['code'] === 302);
$db->query("UPDATE students SET status='active' WHERE student_id=2");
$e = new Client(); $e->login('b@test.local');   // the deactivated session was (correctly) destroyed
$old = $db->query("SELECT password FROM students WHERE student_id=1")->fetch_row()[0];
$r = (new Client)->post('forgot-password.php', ['email' => 'a@test.local', 'new_password' => 'Hacked#999', 'confirm_password' => 'Hacked#999']);
check('password reset by email alone no longer works', $db->query("SELECT password FROM students WHERE student_id=1")->fetch_row()[0] === $old && !str_contains($r['body'], 'reset successfully'));
check('add_user_process.php (role injection) is gone', (new Client)->post('add_user_process.php', ['role' => 'admin'])['code'] === 404);

section('Config/private files (Apache)');
$ap = getenv('ATT_APACHE') ?: 'http://localhost/attendancemain/';
$probe = @get_headers($ap . 'index.php');
if (!$probe) { echo "  SKIP Apache not reachable at $ap\n"; }
else foreach (['config/attendancemain.sql', 'config/db.php', 'config/secret.key', '.git/config', '.claude/skills/ponytail/SKILL.md', 'CLAUDE.md', 'CLAUDE_TASK.md', 'AGENTS.md', 'tests/run.php', 'includes/report.php', 'includes/xlsx.php'] as $p) {
    $h = @get_headers($ap . $p);
    $code = $h ? (int)substr($h[0], 9, 3) : 0;
    check("HTTP $p blocked", in_array($code, [403, 404], true), (string)$code);
}

section('Student isolation, totals');
$d = $s->get('student/dashboard.php')['body'];
check("student sees own subjects only", str_contains($d, 'S1 — ') && str_contains($d, 'S2 — ') && !str_contains($d, 'S3 — '));
preg_match('/S1.*?Present (\d+).*?Late (\d+).*?Absent (\d+).*?Excused (\d+)/s', $d, $t1);
preg_match('/S2.*?Present (\d+).*?Late (\d+).*?Absent (\d+).*?Excused (\d+)/s', $d, $t2);
check('S1 totals: 1 present, 1 late, 1 absent (pre-enrollment and future absences ignored)', ($t1[1] ?? '') === '1' && ($t1[2] ?? '') === '1' && ($t1[3] ?? '') === '1', json_encode($t1));
check('S2 totals are per offering (2 absent)', ($t2[3] ?? '') === '2', json_encode($t2));
$bd = $e->get('student/dashboard.php')['body'];
check('student B sees only S2 and not A\'s data', str_contains($bd, 'S2 — ') && !str_contains($bd, 'S1 — ') && !str_contains($bd, 'T26-001'));
$ar = $a->get('admin/record_attendance.php?offering_id=1&date=' . $today)['body'];
check('admin totals match the student dashboard (S1 absent 1)', (bool)preg_match('/T26-001.*?data-total="present">1<\/td>\s*<td class="num" data-total="late">1<\/td>\s*<td class="num" data-total="absent"><strong[^>]*>1<\/strong><\/td>/s', $ar));
$cal = $a->get('admin/view_attendance.php?offering_id=1&month=2&year=2026')['body'];
check('calendar page links to the report and no longer carries the per-student totals table', str_contains($cal, 'attendance_report.php?offering_id=1') && !str_contains($cal, 'totalsTable') && !str_contains($cal, 'Late and absent per student') && str_contains($cal, 'class="att-table"'));
$csv = $a->get('admin/view_attendance.php?offering_id=1&month=2&year=2026&export=1')['body'];
check('month calendar CSV still carries the late/absent columns', str_contains($csv, 'Late (month)') && preg_match('/T26-001.*,1,1,1,1\s*$/m', $csv) === 1, substr($csv, -200));
foreach (['month=13&year=2026', 'month=0&year=0', 'month=abc&year=xyz', 'month[]=1&year[]=2', 'month=2&year=999999999999', 'month=-1&year=-1&export=1', 'offering_id[]=1'] as $bad_q) {
    $r = $a->get("admin/view_attendance.php?offering_id=1&$bad_q");
    check("calendar survives bad query: $bad_q", in_array($r['code'], [200, 302], true) && !preg_match('/Fatal error|Warning:|Uncaught/', $r['body']), (string)$r['code']);
}
check('viewing a date creates no absence', $count("SELECT COUNT(*) FROM subject_attendance WHERE date='$today'") === 0);
check('pages do not show password hashes', !str_contains($s->get('student/profile.php')['body'], '$2y$') && !str_contains($a->get('admin/change-password.php')['body'], '$2y$') && !str_contains($a->get('admin/profile.php')['body'], '$2y$'));
$pd = $e->get('student/profile.php')['body'];
check('profile shows only own identity', str_contains($pd, 'T26-002') && !str_contains($pd, 'T26-001'));

section('Late and absence report');
$report = fn(string $qs, int $off = 1) => $a->get("admin/attendance_report.php?offering_id=$off&$qs");
$row = function (string $body, int $eid): array {   // the numbers one student's row shows
    if (!preg_match('/<tr data-enrollment="' . $eid . '">(.*?)<\/tr>/s', $body, $m)) return [];
    $v = fn($k) => preg_match('/data-' . $k . '="([^"]*)"/', $m[1], $x) ? $x[1] : '';
    return [$v('recorded'), $v('late'), $v('absent'), $v('late-dates'), $v('absent-dates')];
};
$def = $report('')['body'];
preg_match('/<nav class="period-tabs".*?<\/nav>/s', $def, $tabs);
check('report opens on All recorded days', str_contains($def, 'aria-current="page" href="attendance_report.php?offering_id=1&amp;period=all"') && str_contains($def, 'reportTable'));
check('the only choices are All recorded days and Custom range', substr_count($tabs[0] ?? '', '<a ') === 2 && str_contains($tabs[0], 'All recorded days') && str_contains($tabs[0], 'Custom range'), $tabs[0] ?? '');
$ma0 = $a->get('admin/manage_attendance.php')['body'];
check('no midterm/finals wording or setup link is left on the report or attendance list', !preg_match('/midterm|finals|term_dates/i', $def . $ma0));
check('the removed setup page is gone', !is_file("$root/admin/term_dates.php") && $a->get('admin/term_dates.php')['code'] === 404);
check('all days: pre-enrollment and future absences excluded, same as the student dashboard', $row($def, 1) === ['3', '1', '1', '2026-02-04', '2026-02-03'], json_encode($row($def, 1)));
check('report shows the class and student number', str_contains($def, 'S1 — Subject One') && str_contains($def, 'T26-001'));
$all2 = $report('period=all', 2)['body'];
check('a student with no records shows zeros, not absences', $row($all2, 3) === ['0', '0', '0', '', ''], json_encode($row($all2, 3)));
$empty = $report('period=custom')['body'];
check('Custom range asks for dates before showing counts', str_contains($empty, 'Choose a date range') && !str_contains($empty, 'reportTable') && !str_contains($empty, 'export=xlsx') && str_contains($empty, 'name="from"') && str_contains($empty, 'name="to"'));
check('export without dates is refused', $report('period=custom&export=xlsx')['code'] === 302);
check('custom range before enrollment counts nothing', $row($report('period=custom&from=2026-01-01&to=2026-01-09')['body'], 1) === ['0', '0', '0', '', '']);
$fut = $report('period=custom&from=' . date('Y-m-d', strtotime('+1 day')) . '&to=' . date('Y-m-d', strtotime('+30 days')))['body'];
check('custom range in the future counts nothing', $row($fut, 1) === ['0', '0', '0', '', ''] && str_contains($fut, 'No attendance was recorded'));
check('single-day custom range', $row($report('period=custom&from=2026-02-04&to=2026-02-04')['body'], 1) === ['1', '1', '0', '2026-02-04', '']);
foreach (['from=2026-02-05&to=2026-02-01', 'from=2026-02-30&to=2026-03-01', 'from=x&to=y', 'from[]=1&to[]=2', 'from=2026-02-01', 'to=2026-02-01', 'from=&to='] as $qs) {
    $r = $report("period=custom&$qs");
    $x = $report("period=custom&$qs&export=xlsx");
    check("invalid custom range shows an error and exports nothing: $qs", $r['code'] === 200 && str_contains($r['body'], 'alert-danger') && !str_contains($r['body'], 'reportTable') && !preg_match('/Fatal error|Warning:/', $r['body']) && $x['code'] === 302, "{$r['code']} {$x['code']}");
}
check('unknown class redirects', $report('period=all', 999)['code'] === 302 && $a->get('admin/attendance_report.php?offering_id[]=1')['code'] === 302);
$oldLinks = ['period=midterm', 'period=final', 'period=midterm&export=xlsx', 'period=final&from=2026-01-01&to=2026-04-30', 'period=bogus', 'period=', 'period[]=all'];
$redirects = function () use ($report, $oldLinks): string {
    foreach ($oldLinks as $qs) { $r = $report($qs); if ($r['code'] !== 302 || $r['loc'] !== 'attendance_report.php?offering_id=1' || $r['body'] !== '') return "$qs: {$r['code']} {$r['loc']}"; }
    return '';
};
check('old midterm/finals bookmarks redirect to the plain report', $redirects() === '', $redirects());

section('January to April custom range');
$db->query("UPDATE student_subject_enrollments SET enrollment_date='2025-12-01' WHERE enrollment_id=3");
$db->query("INSERT INTO subject_attendance (enrollment_id, date, status) VALUES (3,'2025-12-31','absent'),(3,'2026-01-01','late'),(3,'2026-03-15','present'),(3,'2026-04-30','absent'),(3,'2026-05-01','late')");
$janApr = 'period=custom&from=2026-01-01&to=2026-04-30';
$ja = $report($janApr, 2)['body'];
check('January 1 and April 30 count; December 31 and May 1 do not', $row($ja, 3) === ['3', '1', '1', '2026-01-01', '2026-04-30'], json_encode($row($ja, 3)));
check('the other student is counted from their own records', $row($ja, 2) === ['2', '0', '2', '', '2026-02-02,2026-02-03'], json_encode($row($ja, 2)));
check('the chosen dates are shown', str_contains($ja, 'Jan 1, 2026 to Apr 30, 2026') && str_contains($ja, 'value="2026-01-01"') && str_contains($ja, 'value="2026-04-30"'));
check('an absence before enrollment is still excluded inside the range', $row($report($janApr)['body'], 1) === ['3', '1', '1', '2026-02-04', '2026-02-03']);
check('all days includes the records outside the range', array_slice($row($report('period=all', 2)['body'], 3), 0, 3) === ['5', '2', '2']);
$cells = function (string $bytes): array {
    $f = tempnam(sys_get_temp_dir(), 'xl'); file_put_contents($f, $bytes);
    $z = new ZipArchive(); if ($z->open($f) !== true) { unlink($f); return []; }
    $doc = simplexml_load_string((string)$z->getFromName('xl/worksheets/sheet1.xml')); $z->close(); unlink($f);
    $rows = [];
    foreach ($doc->sheetData->row as $rw) { $line = []; foreach ($rw->c as $c) $line[] = isset($c->is) ? (string)$c->is->t : (string)$c->v; $rows[] = $line; }
    return $rows;
};
$jx = $report("$janApr&export=xlsx", 2);
$jr = $cells($jx['body']);
$line = function (string $first) use (&$jr): array { foreach ($jr as $l) if (($l[0] ?? '') === $first || ($l[1] ?? '') === $first) return $l; return []; };
check('export names the offering and the exact dates', ($line('Subject')[1] ?? '') === 'S2 - Subject Two' && ($line('Date range')[1] ?? '') === '2026-01-01 to 2026-04-30' && ($line('Period')[1] ?? '') === 'Custom range'
    && preg_match('/filename="[^"]+_custom_2026-01-01_2026-04-30\.xlsx"/', $jx['head']) === 1, json_encode($jr));
check('export counts and dates match the screen', array_slice($line('T26-002'), 2) === ['3', '1', '1', '2026-01-01', '2026-04-30'] && array_slice($line('T26-001'), 2) === ['2', '0', '2', '', '2026-02-02, 2026-02-03'], json_encode($jr));
$numbers = fn() => [$row($report($janApr, 2)['body'], 3), $row($report($janApr, 2)['body'], 2), $row($report('period=all')['body'], 1), array_slice($cells($report("$janApr&export=xlsx", 2)['body']), 4)];
$without = $numbers();
$oldTerms();
check('unrelated old saved term dates change nothing, on screen or in the export', $numbers() === $without);
check('old bookmarks still redirect when the old table exists', $redirects() === '');
$db->query('DELETE FROM term_settings');
check('an empty old table changes nothing', $numbers() === $without);
$db->query('DROP TABLE term_settings');
$db->query("DELETE FROM subject_attendance WHERE enrollment_id=3 AND date IN ('2025-12-31','2026-01-01','2026-03-15','2026-04-30','2026-05-01')");
$db->query("UPDATE student_subject_enrollments SET enrollment_date='2026-01-10' WHERE enrollment_id=3");

section('Excel export');
$sheet = function (string $bytes): array {   // rows of the first worksheet, as strings
    $f = tempnam(sys_get_temp_dir(), 'xl'); file_put_contents($f, $bytes);
    $z = new ZipArchive(); if ($z->open($f) !== true) { unlink($f); return ['rows' => [], 'xml' => '', 'complete' => false]; }
    $xml = (string)$z->getFromName('xl/worksheets/sheet1.xml');
    $complete = true;
    foreach (['[Content_Types].xml', '_rels/.rels', 'xl/workbook.xml', 'xl/_rels/workbook.xml.rels', 'xl/styles.xml', 'xl/worksheets/sheet1.xml'] as $part) $complete = $complete && @simplexml_load_string((string)$z->getFromName($part)) !== false;
    $z->close(); unlink($f);
    $rows = [];
    $doc = simplexml_load_string($xml);
    foreach ($doc->sheetData->row as $rw) { $cells = []; foreach ($rw->c as $c) $cells[] = isset($c->is) ? (string)$c->is->t : (string)$c->v; $rows[] = $cells; }
    return ['rows' => $rows, 'xml' => $xml, 'complete' => $complete];
};
$studentRow = function (array $rows, string $number): array { foreach ($rows as $r) if (($r[1] ?? '') === $number) return $r; return []; };
$x = $report('period=custom&from=2026-02-02&to=2026-02-03&export=xlsx');
$sh = $sheet($x['body']);
check('export is a real .xlsx download', $x['code'] === 200 && str_starts_with($x['body'], 'PK') && str_contains($x['head'], 'spreadsheetml.sheet') && preg_match('/filename="[^"]+_custom_2026-02-02_2026-02-03\.xlsx"/', $x['head']) === 1 && $sh['complete'], $x['head']);
$styles = (function (string $bytes): string { $f = tempnam(sys_get_temp_dir(), 'xl'); file_put_contents($f, $bytes); $z = new ZipArchive(); $z->open($f); $xml = (string)$z->getFromName('xl/styles.xml'); $z->close(); unlink($f); return $xml; })($x['body']);
check('workbook declares a named Normal default style', str_contains($styles, '<cellStyle name="Normal" xfId="0" builtinId="0"/>'), $styles);
$flat = json_encode($sh['rows']);
check('export states the class, period and range', str_contains($flat, 'S1 - Subject One') && str_contains($flat, 'Custom range') && str_contains($flat, '2026-02-02 to 2026-02-03'), $flat);
check('export numbers and dates match the screen', array_slice($studentRow($sh['rows'], 'T26-001'), 2) === ['2', '0', '1', '', '2026-02-03'], json_encode($studentRow($sh['rows'], 'T26-001')));
$allX = $sheet($report('period=all&export=xlsx')['body']);
check('"all days" export matches its screen', array_slice($studentRow($allX['rows'], 'T26-001'), 2) === ['3', '1', '1', '2026-02-04', '2026-02-03'], json_encode($studentRow($allX['rows'], 'T26-001')));
$evil = '=HYPERLINK("http://x","y")';
$ln = 'Ñúñez, "Jr" <&> 王';
$st = $db->prepare("UPDATE students SET first_name=?, last_name=? WHERE student_id=2");
$db->set_charset('utf8mb4'); $st->bind_param('ss', $evil, $ln); $st->execute();
$u = $sheet($report('period=all&export=xlsx', 2)['body']);
check('formula-like and Unicode names are exported as plain text, exactly', ($studentRow($u['rows'], 'T26-002')[0] ?? '') === "$evil $ln" && !str_contains($u['xml'], '<f>') && str_contains($u['xml'], 't="inlineStr"'), json_encode($studentRow($u['rows'], 'T26-002'), JSON_UNESCAPED_UNICODE));
$ucsv = $a->get('admin/view_attendance.php?offering_id=2&month=2&year=2026&export=1')['body'];
check('calendar CSV neutralises a formula-like name and keeps Unicode', str_starts_with($ucsv, "\xEF\xBB\xBF") && str_contains($ucsv, "\"'=HYPERLINK") && str_contains($ucsv, '王'), substr($ucsv, -300));
check('report page escapes the same name', !str_contains($report('period=all', 2)['body'], '<&> 王'));
$db->query("UPDATE students SET first_name='Bob', last_name='Beta' WHERE student_id=2");
$z = $report('period=all&export=xlsx', 3);
check('a class with no students still exports a valid file that says so', $z['code'] === 200 && str_contains(json_encode($sheet($z['body'])['rows']), 'No students are enrolled'));
check('student cannot download the export', $s->get('admin/attendance_report.php?offering_id=1&period=all&export=xlsx')['code'] === 302);

section('Student profile: photo, email, password');
$tok = $s->csrf('student/profile.php');
check('photo upload without CSRF rejected', $s->post('student/profile.php', ['update_photo' => 1, 'photo' => new CURLFile(tmpfile_with($png, '.png'), 'image/png', 'a.png')])['code'] === 403);
$r = $s->post('student/profile.php', ['csrf' => $tok, 'update_photo' => 1, 'photo' => new CURLFile(tmpfile_with($png, '.png'), 'image/png', 'me.png')]);
$pic = $db->query("SELECT profile_picture FROM students WHERE student_id=1")->fetch_row()[0];
check('valid PNG accepted, stored under generated name', $pic && preg_match('/^\d+_[0-9a-f]{16}\.png$/', $pic) && is_file("$uploads/$pic"), (string)$pic);
foreach ([['php file named .jpg', "<?php echo 1;", '.jpg', 'image/jpeg'], ['php extension', "<?php echo 1;", '.php', 'image/png'], ['text lying about PNG', 'hello', '.png', 'image/png'],
          ['GIF not allowed', base64_decode('R0lGODlhAQABAAAAACH5BAEKAAEALAAAAAABAAEAAAICTAEAOw=='), '.gif', 'image/gif']] as [$label, $bytes, $ext, $mime]) {
    $r = $s->post('student/profile.php', ['csrf' => $tok, 'update_photo' => 1, 'photo' => new CURLFile(tmpfile_with($bytes, $ext), $mime, "x$ext")]);
    $now = $db->query("SELECT profile_picture FROM students WHERE student_id=1")->fetch_row()[0];
    check("rejected: $label", $now === $pic && str_contains($r['body'], 'alert-danger'), (string)$now);
}
$big = $png . str_repeat('0', 2 * 1024 * 1024 + 10);
$r = $s->post('student/profile.php', ['csrf' => $tok, 'update_photo' => 1, 'photo' => new CURLFile(tmpfile_with($big, '.png'), 'image/png', 'big.png')]);
check('oversized photo rejected', $db->query("SELECT profile_picture FROM students WHERE student_id=1")->fetch_row()[0] === $pic && str_contains($r['body'], '2 MB'));
$r = $s->post('student/profile.php', ['csrf' => $tok, 'update_photo' => 1]);
check('missing file rejected', str_contains($r['body'], 'alert-danger'));
check('no executable file in upload dir', !glob("$uploads/*.php") && count(glob("$uploads/*")) === 1);
check('profile page shows the photo', str_contains($s->get('student/profile.php')['body'], rawurlencode($pic)));
$r = $s->post('student/profile.php', ['csrf' => $tok, 'update_profile' => 1, 'email' => 'a2@test.local']);
check('email update works', $db->query("SELECT email FROM students WHERE student_id=1")->fetch_row()[0] === 'a2@test.local');
$r = $s->post('student/profile.php', ['csrf' => $tok, 'update_profile' => 1, 'email' => 'b@test.local']);
check('duplicate email rejected', $db->query("SELECT email FROM students WHERE student_id=1")->fetch_row()[0] === 'a2@test.local' && str_contains($r['body'], 'already in use'));
$r = $s->post('student/profile.php', ['csrf' => $tok, 'update_profile' => 1, 'email' => 'not-an-email']);
check('invalid email rejected', str_contains($r['body'], 'valid email'), substr(strip_tags($r['body']), 0, 400));
$r = $s->post('student/profile.php', ['csrf' => 'bad', 'update_profile' => 1, 'email' => 'z@test.local']);
check('profile POST with bad CSRF -> 403 and no change', $r['code'] === 403 && $db->query("SELECT email FROM students WHERE student_id=1")->fetch_row()[0] === 'a2@test.local');
$r = $s->post('student/profile.php', ['csrf' => $tok, 'change_password' => 1, 'old_password' => 'wrong', 'new_password' => 'New#12345', 'confirm_password' => 'New#12345']);
check('password change: wrong current rejected', str_contains($r['body'], 'incorrect'));
$r = $s->post('student/profile.php', ['csrf' => $tok, 'change_password' => 1, 'old_password' => PW, 'new_password' => 'New#12345', 'confirm_password' => 'Different']);
check('password change: mismatch rejected', str_contains($r['body'], 'do not match'));
$r = $s->post('student/profile.php', ['csrf' => $tok, 'change_password' => 1, 'old_password' => PW, 'new_password' => '123', 'confirm_password' => '123']);
check('password change: too short rejected', str_contains($r['body'], 'at least 6'));
$r = $s->post('student/profile.php', ['csrf' => $tok, 'change_password' => 1, 'old_password' => PW, 'new_password' => 'New#12345', 'confirm_password' => 'New#12345']);
check('password change succeeds and is hashed', str_contains($r['body'], 'Password changed') && password_verify('New#12345', $db->query("SELECT password FROM students WHERE student_id=1")->fetch_row()[0]));
check('new password logs in, old one does not', str_contains((new Client)->login('T26-001', 'New#12345')['loc'], 'student/dashboard') && str_contains((new Client)->login('T26-001', PW)['loc'], 'invalid_password'));
$db->query("UPDATE students SET password='$hash' WHERE student_id=1");

section('Fixed student QR');
$code = function (Client $c): string { preg_match('/id="qrText">([^<]+)</', $c->get('student/student_qr.php')['body'], $m); return $m[1] ?? ''; };
$qp = $s->get('student/student_qr.php')['body'];
$tokA = $code($s);
check('QR page shows the signed code of the logged-in student', $tokA === make_token(1, $secret), $tokA);
sleep(1);
$again = new Client(); $again->login('T26-001');
check('the code is identical after a reload and a new login', $code($s) === $tokA && $code($again) === $tokA);
check('another student gets a different code', $code($e) === make_token(2, $secret) && $code($e) !== $tokA);
check('no countdown, expiry or Refresh on the page', !preg_match('/Refresh QR|expired|expires|timeLeft|timerDisplay|qr-timer|generate_qr_token|5 minutes/i', $qp));
check('page keeps Download and the code-text fallback, without claiming the download finished', str_contains($qp, 'id="downloadBtn"') && str_contains($qp, 'Copy code text') && str_contains($qp, 'Download requested') && !str_contains($qp, 'QR image saved'));
check('the refresh endpoint and timer script are gone', !is_file("$root/student/ajax/generate_qr_token.php") && !is_file("$root/assets/js/qr-timer.js") && $s->get('student/ajax/generate_qr_token.php')['code'] === 404);

section('Scanner page behaviour (Node)');
$nodeOut = @shell_exec('node ' . escapeshellarg("$root/tests/scan_ui.test.js") . ' 2>&1');
if (!is_string($nodeOut) || !str_contains($nodeOut, '|')) {
    check('scanner script tests (needs Node.js on PATH)', false, 'node did not run: ' . trim((string)$nodeOut));
} else {
    foreach (array_filter(explode("\n", trim($nodeOut))) as $line) { [$n, $ok, $d] = array_pad(explode('|', $line, 3), 3, ''); check("scanner: $n", $ok === '1', $d); }
}

section('QR preview / confirm');
$ct = $a->csrf('admin/scan_qr.php');
$api = fn(array $d, ?Client $c = null) => ($c ?? $a)->post('admin/attendance_api.php', $d + ['csrf' => $ct]);
$rows0 = $count("SELECT COUNT(*) FROM subject_attendance");
$r = $api(['action' => 'preview', 'token' => $tokA, 'offering_id' => 1, 'date' => $today]);
check('preview returns the student details', ($r['json']['success'] ?? false) && $r['json']['student']['student_number'] === 'T26-001' && str_contains($r['json']['student']['course'], 'TST')
    && $r['json']['student']['year_level'] === 1 && $r['json']['student']['section'] === 'A' && str_contains($r['json']['student']['subject'], 'S1') && array_key_exists('photo', $r['json']['student']), $r['body']);
check('preview photo URL is the student\'s photo', str_contains($r['json']['student']['photo'] ?? '', rawurlencode($pic)));
$api(['action' => 'preview', 'token' => $tokA, 'offering_id' => 1, 'date' => $today]);
check('preview (and cancel = never confirming) writes nothing', $count("SELECT COUNT(*) FROM subject_attendance") === $rows0);
check('preview without CSRF -> 403', $a->post('admin/attendance_api.php', ['action' => 'preview', 'token' => $tokA, 'offering_id' => 1, 'date' => $today])['code'] === 403);
check('GET not allowed', $a->get('admin/attendance_api.php')['code'] === 405);
check('unknown action rejected, no write', ($api(['action' => 'zap', 'token' => $tokA, 'offering_id' => 1, 'date' => $today])['json']['success'] ?? true) === false && $count("SELECT COUNT(*) FROM subject_attendance") === $rows0);
$bad = [
    'forged: random string' => ['token' => 'AAAA.BBBB', 'expect' => 'not recognised'],
    'forged: student id edited, old signature' => ['token' => 'ISPSC2.2.' . explode('.', $tokA)[2], 'expect' => 'not recognised'],
    'forged: signed with the wrong secret' => ['token' => make_token(1, 'attacker-secret'), 'expect' => 'not recognised'],
    'altered: last character changed' => ['token' => substr($tokA, 0, -1) . (str_ends_with($tokA, '0') ? '1' : '0'), 'expect' => 'not recognised'],
    'unsigned: prefix and id only' => ['token' => 'ISPSC2.1', 'expect' => 'not recognised'],
    'plain student id' => ['token' => '1', 'expect' => 'not recognised'],
    'plain student number' => ['token' => 'T26-001', 'expect' => 'not recognised'],
    'array instead of text' => ['token' => ['x'], 'expect' => 'not recognised'],
    'old five-minute code, still in its window' => ['token' => old_token(1, time() + 300, $secret), 'expect' => 'old QR code'],
    'old five-minute code, long expired' => ['token' => old_token(1, time() - 86400, $secret), 'expect' => 'old QR code'],
    'legacy JSON payload with chosen student_id/expiry' => ['token' => json_encode(['student_id' => 1, 'token' => 'x', 'expiry' => time() + 9999, 'type' => 'attendance']), 'expect' => 'not recognised'],
    'non-enrolled student (E) in S1' => ['token' => make_token(5, $secret), 'expect' => 'not enrolled'],
    'student B (not in S1)' => ['token' => make_token(2, $secret), 'expect' => 'not enrolled'],
    'inactive student' => ['token' => make_token(3, $secret), 'expect' => 'not active'],
    'deleted student' => ['token' => make_token(4, $secret), 'expect' => 'not active'],
    'unknown student id' => ['token' => make_token(999, $secret), 'expect' => 'not active'],
    'cross-offering (A is not in S3)' => ['token' => $tokA, 'offering_id' => 3, 'expect' => 'not enrolled'],
    'inactive offering' => ['token' => $tokA, 'offering_id' => 4, 'expect' => 'active subject offering'],
    'missing offering' => ['token' => $tokA, 'offering_id' => 0, 'expect' => 'active subject offering'],
    'future date' => ['token' => $tokA, 'date' => date('Y-m-d', strtotime('+2 days')), 'expect' => 'future'],
    'date before enrollment' => ['token' => $tokA, 'date' => '2026-01-01', 'expect' => 'before'],
    'malformed date' => ['token' => $tokA, 'date' => '2026-13-45'],
];
foreach ($bad as $label => $o) {
    foreach (['preview', 'confirm'] as $act) {
        $d = ['action' => $act, 'offering_id' => 1, 'date' => $today, 'status' => 'present'];
        $r = $api(array_diff_key($o, ['expect' => 1]) + $d);
        $okk = ($r['json']['success'] ?? true) === false && (!isset($o['expect']) || stripos($r['json']['message'] ?? '', $o['expect']) !== false);
        check("$act rejects $label", $okk, $r['body']);
    }
}
check('no attendance written by any rejected request', $count("SELECT COUNT(*) FROM subject_attendance") === $rows0);
check('only a bad code is flagged invalid_qr (drives the scanner alert)', ($api(['action' => 'preview', 'token' => 'junk', 'offering_id' => 1, 'date' => $today])['json']['error'] ?? '') === 'invalid_qr'
    && ($api(['action' => 'preview', 'token' => make_token(5, $secret), 'offering_id' => 1, 'date' => $today])['json']['error'] ?? 'x') === '');
check('scanner page has a persistent alert region', str_contains($a->get("admin/scan_qr.php?offering_id=1&date=$today")['body'], 'class="qr-alert" role="alert"'));
$r = $api(['action' => 'confirm', 'token' => $tokA, 'offering_id' => 1, 'date' => $today, 'status' => 'bogus']);
check('invalid status rejected', ($r['json']['success'] ?? true) === false && $count("SELECT COUNT(*) FROM subject_attendance") === $rows0);
$noCsrf = $a->post('admin/attendance_api.php', ['action' => 'confirm', 'token' => $tokA, 'offering_id' => 1, 'date' => $today, 'status' => 'present']);
check('confirm without CSRF -> 403, no write', $noCsrf['code'] === 403 && $count("SELECT COUNT(*) FROM subject_attendance") === $rows0);
check('student cannot confirm (403), no write', $api(['action' => 'confirm', 'token' => $tokA, 'offering_id' => 1, 'date' => $today, 'status' => 'present'], $s)['code'] === 403 && $count("SELECT COUNT(*) FROM subject_attendance") === $rows0);
$r = $api(['action' => 'confirm', 'token' => $tokA, 'offering_id' => 1, 'date' => $today, 'status' => 'late', 'remarks' => 'manual check']);
$row = $db->query("SELECT sa.status, sa.remarks, sa.recorded_by, sse.offering_id, sse.student_id FROM subject_attendance sa JOIN student_subject_enrollments sse USING (enrollment_id) WHERE sa.date='$today'")->fetch_all(MYSQLI_ASSOC);
check('confirm writes exactly one row, through the matching enrollment, with the chosen status', ($r['json']['success'] ?? false) && count($row) === 1 && $row[0]['status'] === 'late' && $row[0]['offering_id'] == 1 && $row[0]['student_id'] == 1 && $row[0]['recorded_by'] == 1 && $row[0]['remarks'] === 'manual check', $r['body']);
$r = $api(['action' => 'confirm', 'token' => $tokA, 'offering_id' => 1, 'date' => $today, 'status' => 'present']);
check('double confirm refused (409), original kept', ($r['json']['success'] ?? true) === false && $r['code'] === 409 && $count("SELECT COUNT(*) FROM subject_attendance WHERE date='$today'") === 1 && $db->query("SELECT status FROM subject_attendance WHERE date='$today'")->fetch_row()[0] === 'late');
$r = $api(['action' => 'preview', 'token' => $tokA, 'offering_id' => 1, 'date' => $today]);
check('preview reports the existing record', ($r['json']['existing_status'] ?? '') === 'late');
$r = $api(['action' => 'confirm', 'token' => $tokA, 'offering_id' => 2, 'date' => $today, 'status' => 'absent']);
check('same student, other offering is independent', ($r['json']['success'] ?? false) && $count("SELECT COUNT(*) FROM subject_attendance WHERE date='$today'") === 2);
try { $db->query("INSERT INTO subject_attendance (enrollment_id, date, status) VALUES (1, '$today', 'present')"); $dup = false; } catch (mysqli_sql_exception $ex) { $dup = $ex->getCode() === 1062; }
check('database itself refuses a second record for the same enrollment/date (concurrency guard)', $dup);
$late = $api(['action' => 'confirm', 'token' => make_token(2, $secret), 'offering_id' => 2, 'date' => $today, 'status' => 'present']);
check('no hardcoded 08:00 late rule: "present" stays present at any time', ($late['json']['success'] ?? false) && $db->query("SELECT status FROM subject_attendance WHERE enrollment_id=3 AND date='$today'")->fetch_row()[0] === 'present');
$src = file_get_contents("$root/admin/scan_qr.php");
check('scanner modal fills student data with textContent (no innerHTML)', !str_contains($src, 'innerHTML') && str_contains($src, "textContent = s.name") && str_contains($src, 'scanner.pause') && str_contains($src, 'scanner.resume'));
check('old unverified endpoints are gone', !is_file("$root/admin/process_attendance.php") && !str_contains(file_get_contents("$root/admin/scan_qr2.php"), 'process_attendance'));

section('Manual attendance page');
$rt = $a->csrf('admin/record_attendance.php?offering_id=1');
$post = fn(array $d, ?Client $c = null) => ($c ?? $a)->post('admin/record_attendance.php', $d);
$before = $count("SELECT COUNT(*) FROM subject_attendance");
check('record without CSRF -> 403', $post(['offering_id' => 1, 'date' => '2026-02-10', 'status' => [1 => 'absent']])['code'] === 403 && $count("SELECT COUNT(*) FROM subject_attendance") === $before);
$post(['csrf' => $rt, 'offering_id' => 1, 'date' => '2026-02-10', 'status' => [1 => 'absent', 3 => 'present'], 'remarks' => [1 => 'no show']]);
check('records status for this offering\'s enrollment; ignores another offering\'s enrollment', $count("SELECT COUNT(*) FROM subject_attendance WHERE enrollment_id=1 AND date='2026-02-10' AND status='absent'") === 1 && $count("SELECT COUNT(*) FROM subject_attendance WHERE enrollment_id=3 AND date='2026-02-10'") === 0);
$post(['csrf' => $rt, 'offering_id' => 1, 'date' => '2026-02-10', 'status' => [1 => 'excused']]);
check('correction updates in place (still one row)', $count("SELECT COUNT(*) FROM subject_attendance WHERE enrollment_id=1 AND date='2026-02-10'") === 1 && $db->query("SELECT status FROM subject_attendance WHERE enrollment_id=1 AND date='2026-02-10'")->fetch_row()[0] === 'excused');
$post(['csrf' => $rt, 'offering_id' => 1, 'date' => '2026-01-01', 'status' => [1 => 'absent']]);
check('no record before the enrollment date', $count("SELECT COUNT(*) FROM subject_attendance WHERE enrollment_id=1 AND date='2026-01-01'") === 0);
$post(['csrf' => $rt, 'offering_id' => 1, 'date' => '2026-02-11', 'status' => [1 => '']]);
check('"Not recorded" creates no absence', $count("SELECT COUNT(*) FROM subject_attendance WHERE date='2026-02-11'") === 0);
$post(['csrf' => $rt, 'offering_id' => 1, 'date' => date('Y-m-d', strtotime('+3 days')), 'status' => [1 => 'absent']]);
check('future dates are not recordable (falls back to today, nothing future written)', $count("SELECT COUNT(*) FROM subject_attendance WHERE date > CURDATE() AND date <> DATE_ADD(CURDATE(), INTERVAL 5 DAY)") === 0);
$rowsBefore = $count("SELECT COUNT(*) FROM subject_attendance");
$tomorrow = date('Y-m-d', strtotime('+1 day'));
$r = $post(['csrf' => $rt, 'offering_id' => 1, 'date' => $tomorrow, 'status' => [1 => 'absent']]);
check('POST with a future date is rejected and writes nothing (not turned into today)', $count("SELECT COUNT(*) FROM subject_attendance") === $rowsBefore && str_contains($r['body'], 'Invalid or future class date') && !str_contains($r['body'], 'Saved'));
foreach (['2026-02-30', 'abc', '', '2026-2-3'] as $bd) {
    $post(['csrf' => $rt, 'offering_id' => 1, 'date' => $bd, 'status' => [1 => 'absent']]);
    check("POST with malformed date '$bd' writes nothing", $count("SELECT COUNT(*) FROM subject_attendance") === $rowsBefore);
}
$r = $a->post('admin/record_attendance.php', ['csrf' => $rt, 'offering_id' => 1, 'date' => ['x'], 'status' => [1 => 'absent']]);
check('array date input: no PHP fatal, nothing written', $r['code'] === 200 && $count("SELECT COUNT(*) FROM subject_attendance") === $rowsBefore);
check('GET with array/garbage date does not crash', $a->get('admin/record_attendance.php?offering_id=1&date[]=x')['code'] === 200 && $a->get('admin/record_attendance.php?offering_id=1&date=zzz')['code'] === 200);
$d2 = '2026-02-12';
$post(['csrf' => $rt, 'offering_id' => 1, 'date' => $d2, 'status' => [1 => 'absent']]);
$ti = fn() => $db->query("SELECT time_in FROM subject_attendance WHERE enrollment_id=1 AND date='$d2'")->fetch_row()[0];
check('absent has no time_in', $ti() === null);
$post(['csrf' => $rt, 'offering_id' => 1, 'date' => $d2, 'status' => [1 => 'present']]);
$t1 = $ti();
check('correcting absent -> present supplies a time_in', $t1 !== null);
$db->query("UPDATE subject_attendance SET time_in='07:15:00' WHERE enrollment_id=1 AND date='$d2'");
$post(['csrf' => $rt, 'offering_id' => 1, 'date' => $d2, 'status' => [1 => 'late']]);
check('present -> late preserves the existing time_in', $ti() === '07:15:00');
$post(['csrf' => $rt, 'offering_id' => 1, 'date' => $d2, 'status' => [1 => 'excused']]);
check('late -> excused clears time_in', $ti() === null);
$db->query("DELETE FROM subject_attendance WHERE enrollment_id=1 AND date='$d2'");
$sq = file_get_contents("$root/admin/scan_qr.php");
check('scanner: network failures are caught and controls restored', substr_count($sq, 'catch (e)') >= 3 && str_contains($sq, 'finally') && str_contains($sq, 'network: true'));
check('scanner: Cancel is disabled while confirm is in flight', str_contains($sq, "\$('vCancel').disabled = true") && (bool)preg_match('/vCancel\'\)\.addEventListener\(\'click\', \(\) => \{\s*if \(busy\) return;/', $sq));
check('scanner: Cancel after an unknown-outcome confirm does not claim "nothing recorded"', str_contains($sq, 'uncertain = true') && str_contains($sq, "uncertain ? 'Closed.") && str_contains($sq, 'Close — check Attendance') && substr_count($sq, 'Cancelled — nothing recorded.') >= 1);
check('scanner: confirm uses the previewed offering/date, and selectors are locked', str_contains($sq, "api('confirm', ctx") && str_contains($sq, 'lockControls(true)') && !str_contains($sq, "api('confirm', {"));
check('student cannot use the record page', $s->get('admin/record_attendance.php?offering_id=1')['code'] === 302);
$ma = $a->get('admin/manage_attendance.php?course_id=1&year_level=1&section=A&subject_id=1&date=' . $today);
check('attendance page filters by subject/course/year/section/date', $ma['code'] === 200 && str_contains($ma['body'], 'S1') && !str_contains($ma['body'], 'Subject Two') && str_contains($ma['body'], "date=$today"));
$db->query("DELETE FROM subject_attendance WHERE date IN ('2026-02-10') OR date = '$today'");

section('Enrollment');
$et = $a->csrf('admin/enroll_student.php?offering_id=3');
$enr = fn(array $d) => $a->post('admin/enroll_student.php?offering_id=3', $d + ['csrf' => $et]);
check('enroll without CSRF -> 403', $a->post('admin/enroll_student.php?offering_id=3', ['enroll_student_id' => 5])['code'] === 403 && $count("SELECT COUNT(*) FROM student_subject_enrollments WHERE offering_id=3") === 0);
$rr = $enr(['enroll_student_id' => 5]);
check('manual enroll works', $count("SELECT COUNT(*) FROM student_subject_enrollments WHERE offering_id=3 AND student_id=5 AND status='enrolled'") === 1, "{$rr['code']} {$rr['loc']} " . substr($rr['body'], 0, 300) . ' ' . json_encode($db->query('SELECT * FROM student_subject_enrollments')->fetch_all(MYSQLI_ASSOC)));
$enr(['enroll_student_id' => 5]);
check('duplicate enrollment prevented', $count("SELECT COUNT(*) FROM student_subject_enrollments WHERE offering_id=3 AND student_id=5") === 1);
$enr(['enroll_student_id' => 6]);
check('wrong course/year refused', $count("SELECT COUNT(*) FROM student_subject_enrollments WHERE student_id=6") === 0);
$enr(['enroll_student_id' => 3]); $enr(['enroll_student_id' => 4]);
check('inactive and deleted students refused', $count("SELECT COUNT(*) FROM student_subject_enrollments WHERE student_id IN (3,4)") === 0);
$a->post('admin/enroll_student.php?offering_id=4', ['enroll_student_id' => 2, 'csrf' => $et]);
check('inactive offering refused', $count("SELECT COUNT(*) FROM student_subject_enrollments WHERE offering_id=4") === 0);
$a->post('admin/enroll_student.php?offering_id=3', ['enroll_section' => 1, 'student_ids' => [2, 5, 6], 'csrf' => $et]);
check('batch enroll: valid added once, invalid skipped', $count("SELECT COUNT(*) FROM student_subject_enrollments WHERE offering_id=3") === 2);
$a->get('admin/enroll_student.php?offering_id=3&unenroll=1&enrollment_id=1');
check('GET unenroll link does nothing', $count("SELECT COUNT(*) FROM student_subject_enrollments WHERE status='dropped'") === 0);
$eid5 = (int)$db->query("SELECT enrollment_id FROM student_subject_enrollments WHERE offering_id=3 AND student_id=5")->fetch_row()[0];
$db->query("INSERT INTO subject_attendance (enrollment_id, date, status) VALUES ($eid5, '2026-02-20', 'present')");
$enr(['unenroll_id' => $eid5]);
check('unenroll drops but keeps the enrollment and its attendance history', $db->query("SELECT status FROM student_subject_enrollments WHERE enrollment_id=$eid5")->fetch_row()[0] === 'dropped' && $count("SELECT COUNT(*) FROM subject_attendance WHERE enrollment_id=$eid5") === 1);
$enr(['unenroll_id' => 1]);
check('cannot unenroll through another offering\'s page', $db->query("SELECT status FROM student_subject_enrollments WHERE enrollment_id=1")->fetch_row()[0] === 'enrolled');
$enr(['enroll_student_id' => 5]);
check('re-enroll re-activates the same row (history intact)', $count("SELECT COUNT(*) FROM student_subject_enrollments WHERE offering_id=3 AND student_id=5") === 1 && $db->query("SELECT status FROM student_subject_enrollments WHERE enrollment_id=$eid5")->fetch_row()[0] === 'enrolled' && $count("SELECT COUNT(*) FROM subject_attendance WHERE enrollment_id=$eid5") === 1);
$db->query("DELETE FROM student_subject_enrollments WHERE offering_id=3");
$mo = $a->csrf('admin/manage_offerings.php');
$a->post('manage_offerings.php', []);
$a->post('admin/manage_offerings.php', ['delete_id' => 1, 'csrf' => $mo]);
check('offering with enrollments cannot be deleted', $count("SELECT COUNT(*) FROM subject_offerings WHERE offering_id=1") === 1 && $count("SELECT COUNT(*) FROM student_subject_enrollments WHERE offering_id=1") === 1);
$a->get('admin/manage_offerings.php?delete=1&offering_id=3');
check('GET delete link no longer deletes', $count("SELECT COUNT(*) FROM subject_offerings WHERE offering_id=3") === 1);

section('CSV import');
$t = $a->get('admin/import_students.php?template=1');
check('template downloads with the header row', $t['code'] === 200 && str_contains($t['head'], 'text/csv') && str_starts_with($t['body'], 'student_number,first_name,middle_name,last_name,email,password,course_code,year_level,section'));
$page = $a->get('admin/import_students.php')['body'];
check('required columns are labelled', str_contains($page, 'required') && str_contains($page, 'student_number, first_name, last_name, email, password, course_code, year_level, section'));
$it = $a->csrf('admin/import_students.php');
$H = "student_number,first_name,middle_name,last_name,email,password,course_code,year_level,section\n";
$imp = fn(string $csv, array $x = [], string $ext = '.csv', ?string $tok = null) => $a->post('admin/import_students.php', ['csrf' => $tok ?? $it, 'csv' => new CURLFile(tmpfile_with($csv, $ext), 'text/csv', "i$ext")] + $x);
$n0 = $count("SELECT COUNT(*) FROM students");
check('import without CSRF -> 403', $imp($H . "I-1,A,,B,i1@test.local,secret1,TST,1,A\n", [], '.csv', 'bad')['code'] === 403 && $count("SELECT COUNT(*) FROM students") === $n0);
check('student cannot import', $s->post('admin/import_students.php', [])['code'] === 302);
$r = $imp($H . "I-1,A,,B,i1@test.local,secret1,TST,1,A\nI-2,C,M,D,i2@test.local,secret2,tst,2,B\n\n");
check('valid import adds all rows, hashed passwords, no enrollment', preg_match('/\b2 students imported\b/', $r['body']) && $count("SELECT COUNT(*) FROM students") === $n0 + 2
    && password_verify('secret1', $db->query("SELECT password FROM students WHERE student_number='I-1'")->fetch_row()[0]) && $count("SELECT COUNT(*) FROM student_subject_enrollments WHERE student_id > 6") === 0);
check('imported student can log in with student number', str_contains((new Client)->login('I-1', 'secret1')['loc'], 'student/dashboard'));
$n1 = $count("SELECT COUNT(*) FROM students");
$r = $imp($H . "I-3,A,,B,i3@test.local,secret3,TST,1,A\nI-1,A,,B,i4@test.local,secret3,TST,1,A\nI-5,A,,B,a2@test.local,secret3,TST,1,A\nI-6,A,,B,bad-mail,abc,NOPE,9,\nI-3,A,,B,i3@test.local,secret3,TST,1,A\n");
check('errors: nothing saved when any line is bad (no silent partial success)', $count("SELECT COUNT(*) FROM students") === $n1 && str_contains($r['body'], 'Nothing was imported'));
foreach (['Line 3: ' => 'student_number already exists', 'Line 4: ' => 'email already exists', 'Line 5: ' => 'course_code', 'Line 6: ' => 'repeats line 2'] as $ln => $why) {
    check("error is line-specific: $ln$why", str_contains($r['body'], $ln) && str_contains($r['body'], $why));
}
check('year/email/password/section errors reported on the bad line', str_contains($r['body'], 'year_level must be 1 to 4') && str_contains($r['body'], 'email is not valid') && str_contains($r['body'], 'at least 6 characters') && str_contains($r['body'], 'section is required'));
$r = $imp("student_number,first_name\nX,Y\n");
check('missing required columns reported', str_contains($r['body'], 'Missing required column') && str_contains($r['body'], 'email'));
check('wrong column count reported', str_contains($imp($H . "I-7,A,B\n")['body'], 'expected 9 columns, found 3'));
check('non-CSV extension rejected', str_contains($imp($H . "I-8,A,,B,i8@test.local,secret8,TST,1,A\n", [], '.txt')['body'], '.csv'));
check('header-only file rejected', str_contains($imp($H)['body'], 'no student rows'));
check('BOM + CRLF file accepted', (bool)preg_match('/\b1 student imported\b/', $imp("\xEF\xBB\xBF" . str_replace("\n", "\r\n", $H . "I-9,A,,B,i9@test.local,secret9,TST,1,A\n"))['body']));
$n2 = $count("SELECT COUNT(*) FROM students");
$r = $imp($H . "I-10,A,,B,i10@test.local,secret10,TST,1,A\nI-11,A,,B,i11@test.local,secret11,OTH,1,A\n", ['offering_id' => 3]);
check('selected offering must match each row\'s course/year (nothing saved otherwise)', $count("SELECT COUNT(*) FROM students") === $n2 && str_contains($r['body'], 'do not match the selected offering'));
$r = $imp($H . "I-10,A,,B,i10@test.local,secret10,TST,1,A\n", ['offering_id' => 3]);
check('explicit offering enrolls the imported students', str_contains($r['body'], 'imported and enrolled') && $count("SELECT COUNT(*) FROM student_subject_enrollments e JOIN students s USING (student_id) WHERE s.student_number='I-10' AND e.offering_id=3") === 1);
check('inactive offering refused for import', str_contains($imp($H . "I-12,A,,B,i12@test.local,secret12,TST,1,A\n", ['offering_id' => 4])['body'], 'not active'));

section('Manual student creation & drill-down');
$at = $a->csrf('admin/add_student.php');
$n3 = $count("SELECT COUNT(*) FROM students");
$a->post('admin/add_student.php', ['student_number' => 'M-1', 'first_name' => 'M', 'middle_name' => '', 'last_name' => 'N', 'email' => 'm1@test.local', 'password' => 'secret1', 'confirm_password' => 'secret1', 'course_id' => 1, 'year_level' => 1, 'section' => 'A', 'status' => 'active']);
check('add student without CSRF -> 403', $count("SELECT COUNT(*) FROM students") === $n3);
$r = $a->post('admin/add_student.php', ['csrf' => $at, 'student_number' => 'M-1', 'first_name' => 'M', 'middle_name' => '', 'last_name' => 'N', 'email' => 'm1@test.local', 'password' => 'secret1', 'confirm_password' => 'secret1', 'course_id' => 1, 'year_level' => 1, 'section' => 'A', 'status' => 'active']);
check('manual student creation still works', $count("SELECT COUNT(*) FROM students WHERE student_number='M-1'") === 1 && str_contains($r['loc'], 'view_students.php?course_id=1&year_level=1&section=A'));
$r = $a->post('admin/add_student.php', ['csrf' => $at, 'student_number' => 'M-2', 'first_name' => 'M', 'last_name' => 'N', 'email' => 'bad', 'password' => 'secret1', 'course_id' => 1, 'year_level' => 9, 'section' => 'A', 'status' => 'hacker']);
$r = $a->post('admin/add_student.php', ['csrf' => $at, 'student_number' => 'M-3', 'first_name' => 'M', 'last_name' => 'N', 'email' => 'm3@test.local', 'password' => 'secret1', 'confirm_password' => 'different', 'course_id' => 1, 'year_level' => 1, 'section' => 'A', 'status' => 'active']);
check('manual creation rejects a password confirmation mismatch', $count("SELECT COUNT(*) FROM students WHERE student_number='M-3'") === 0 && str_contains($r['body'], 'Passwords do not match'));
check('manual creation validates email/year', $count("SELECT COUNT(*) FROM students WHERE student_number='M-2'") === 0);
check('course/year/section drill-down lists students', str_contains($a->get('admin/view_students.php?course_id=1&year_level=1&section=A')['body'], 'T26-002'));
check('manage students page loads', $a->get('admin/manage_students.php')['code'] === 200);

section('Admin dashboard, account settings');
$dash = $a->get('admin/dashboard.php')['body'];
$expect = $count("SELECT COUNT(*) FROM students WHERE deleted_at IS NULL AND status='active'");
$stat = fn($k) => preg_match('/data-stat="' . $k . '">\s*<div class="stat-value">(\d+)<\/div>/', $dash, $m) ? (int)$m[1] : -1;
check('dashboard student figure matches the database', $stat('students') === $expect, "expected $expect, got " . $stat('students'));
check('dashboard subjects/offerings figures match', $stat('subjects') === 3 && $stat('active-offerings') === 3);
$pt = $a->csrf('admin/profile.php');
check('admin profile loads from admins', ($p = $a->get('admin/profile.php'))['code'] === 200 && str_contains($p['body'], 'Admin Test') && str_contains($p['body'], 'admin@test.local'));
$a->post('admin/profile.php', ['action' => 'update_profile', 'fullname' => 'X', 'email' => 'x@test.local']);
check('profile update without CSRF -> 403', $db->query("SELECT full_name FROM admins WHERE admin_id=1")->fetch_row()[0] === 'Admin Test');
$a->post('admin/profile.php', ['csrf' => $pt, 'action' => 'update_profile', 'fullname' => 'Admin Renamed', 'email' => 'adminnew@test.local']);
check('profile update saves name/email', $db->query("SELECT CONCAT(full_name,'|',email) FROM admins WHERE admin_id=1")->fetch_row()[0] === 'Admin Renamed|adminnew@test.local');
check('navbar/session shows the new name', str_contains($a->get('admin/dashboard.php')['body'], 'Admin Renamed'));
$r = $a->post('admin/profile.php', ['csrf' => $pt, 'action' => 'update_profile', 'fullname' => 'Dup', 'email' => 'adminoff@test.local']);
check('duplicate admin email rejected', str_contains($r['body'], 'already exists') && $db->query("SELECT email FROM admins WHERE admin_id=1")->fetch_row()[0] === 'adminnew@test.local');
check('invalid admin email / empty name rejected', str_contains($a->post('admin/profile.php', ['csrf' => $pt, 'action' => 'update_profile', 'fullname' => '', 'email' => 'q'])['body'], 'required'));
$ct2 = $a->csrf('admin/change-password.php');
$cp = fn($cur, $new, $conf, $tk = null) => $a->post('admin/change-password.php', ['csrf' => $tk ?? $ct2, 'current_password' => $cur, 'new_password' => $new, 'confirm_password' => $conf]);
check('password change without CSRF -> 403', $cp(PW, 'Adm#99999', 'Adm#99999', 'bad')['code'] === 403);
check('wrong current password rejected', str_contains($cp('nope', 'Adm#99999', 'Adm#99999')['body'], 'incorrect'));
check('confirmation mismatch rejected', str_contains($cp(PW, 'Adm#99999', 'other')['body'], 'do not match'));
check('short password rejected', str_contains($cp(PW, '123', '123')['body'], 'at least 6'));
check('empty fields rejected', str_contains($cp('', '', '')['body'], 'required'));
$r = $cp(PW, 'Adm#99999', 'Adm#99999');
check('admin password change succeeds, hashed, old no longer works', str_contains($r['body'], 'changed successfully') && password_verify('Adm#99999', $db->query("SELECT password FROM admins WHERE admin_id=1")->fetch_row()[0]) && str_contains((new Client)->login('admintest', PW)['loc'], 'invalid_password') && str_contains((new Client)->login('admintest', 'Adm#99999')['loc'], 'admin/dashboard'));
check('change-password back link goes to profile.php', str_contains($a->get('admin/change-password.php')['body'], 'href="profile.php"'));
check('no page still queries the missing users/attendance tables', !preg_grep('/\b(FROM|UPDATE|JOIN|INTO)\s+(users|attendance)\b/i', array_map('file_get_contents', array_merge(glob("$root/admin/*.php"), glob("$root/student/*.php"), glob("$root/backend/*.php"), glob("$root/admin/includes/sidebar.php")))));

section('Subjects: edit and delete');
$subj = fn(int $id) => implode('|', $db->query("SELECT subject_code, subject_name, IFNULL(description,''), units FROM subjects WHERE subject_id=$id")->fetch_row() ?: []);
$history = fn() => $count("SELECT COUNT(*) FROM subject_offerings") . ',' . $count("SELECT COUNT(*) FROM student_subject_enrollments") . ',' . $count("SELECT COUNT(*) FROM subject_attendance");
$h0 = $history(); $orig = $subj(1);
$used = $count("SELECT COUNT(*) FROM subject_offerings WHERE subject_id=1");
$st1 = $a->csrf('admin/add_subject.php?id=1');
$edit = fn(array $d, string $id = '1', ?Client $c = null) => ($c ?? $a)->post("admin/add_subject.php?id=$id", $d);
$new = ['subject_code' => 'S1X', 'subject_name' => 'Subject One Edited', 'description' => 'Now with a description', 'units' => 4];
$list = $a->get('admin/manage_subjects.php')['body'];
check('every subject has Edit; a used one explains why it cannot be deleted', str_contains($list, 'add_subject.php?id=1') && str_contains($list, 'Can&rsquo;t delete: in use') && str_contains($list, 'only a subject with no offerings can be deleted'));
check('edit form is pre-filled', str_contains($a->get('admin/add_subject.php?id=1')['body'], 'value="Subject One"'));
check('edit without CSRF -> 403, unchanged', $edit($new)['code'] === 403 && $subj(1) === $orig);
check('student cannot edit', $edit($new + ['csrf' => $st1], '1', $s)['code'] === 302 && $subj(1) === $orig);
foreach (['empty code' => ['subject_code' => ''], 'empty name' => ['subject_name' => '  '], 'zero units' => ['units' => 0], 'seven units' => ['units' => 7], 'long code' => ['subject_code' => str_repeat('A', 21)], 'long name' => ['subject_name' => str_repeat('n', 101)], 'another subject\'s code' => ['subject_code' => 'S2'], 'array input' => ['subject_code' => ['x']]] as $label => $change) {
    $r = $edit($change + $new + ['csrf' => $st1]);
    check("edit rejects $label", $r['code'] === 200 && str_contains($r['body'], 'Please fix') && $subj(1) === $orig, (string)$r['code']);
}
$r = $edit($new + ['csrf' => $st1]);
check('a subject already in use can be edited', $r['code'] === 302 && $subj(1) === 'S1X|Subject One Edited|Now with a description|4', $subj(1));
check('its offerings, enrollments and attendance stay attached', $used > 0 && $history() === $h0 && $count("SELECT COUNT(*) FROM subject_offerings WHERE subject_id=1") === $used);
check('saving without changing the code is allowed', $edit($new + ['csrf' => $st1])['code'] === 302);
foreach (['999', 'abc', '0'] as $bid) {
    $r = $edit($new + ['csrf' => $st1], $bid);
    check("editing nonexistent id '$bid' changes nothing", $r['code'] === 302 && str_contains($r['loc'], 'manage_subjects.php') && $count("SELECT COUNT(*) FROM subjects") === 3);
}
$del = fn($id, ?string $tk = null, ?Client $c = null) => ($c ?? $a)->post('admin/manage_subjects.php', ['delete_id' => $id] + ($tk === null ? [] : ['csrf' => $tk]));
$a->get('admin/manage_subjects.php');   // clear any pending message
$del(1, $st1);
$flash = $a->get('admin/manage_subjects.php')['body'];
check('deleting a used subject is blocked with the reason, history kept', $count("SELECT COUNT(*) FROM subjects WHERE subject_id=1") === 1 && $history() === $h0 && str_contains($flash, 'was not deleted because it is in use') && str_contains($flash, "offerings: $used"));
$a->post('admin/add_subject.php', ['csrf' => $st1, 'subject_code' => 'NEW1', 'subject_name' => 'Unused', 'description' => '', 'units' => 3]);
$nid = (int)($db->query("SELECT subject_id FROM subjects WHERE subject_code='NEW1'")->fetch_row()[0] ?? 0);
check('adding a subject still works', $nid > 0);
check('delete needs an explicit confirmation in the page', str_contains($a->get('admin/manage_subjects.php')['body'], 'data-confirm="Delete subject NEW1'));
check('delete without CSRF -> 403', $del($nid)['code'] === 403 && $count("SELECT COUNT(*) FROM subjects WHERE subject_id=$nid") === 1);
$del($nid, $st1, $s);
$a->get("admin/manage_subjects.php?delete_id=$nid");
check('a student or a plain link cannot delete', $count("SELECT COUNT(*) FROM subjects WHERE subject_id=$nid") === 1);
$del($nid, $st1);
check('an unused subject is deleted', $count("SELECT COUNT(*) FROM subjects WHERE subject_id=$nid") === 0 && $count("SELECT COUNT(*) FROM subjects") === 3);
$del(999, $st1);
check('deleting a nonexistent subject says so', str_contains($a->get('admin/manage_subjects.php')['body'], 'That subject was not found'));

section('Admin edits a student account');
$cols = 'student_id, student_number, first_name, middle_name, last_name, email, password, course_id, year_level, section, profile_picture, status, deleted_at';
$everyone = fn() => json_encode([$db->query("SELECT $cols FROM students ORDER BY student_id")->fetch_all(MYSQLI_ASSOC), $count("SELECT COUNT(*) FROM admins")]);
$one = fn(int $id) => $db->query("SELECT $cols FROM students WHERE student_id=$id")->fetch_assoc();
$academic = fn() => json_encode([$db->query("SELECT * FROM student_subject_enrollments ORDER BY enrollment_id")->fetch_all(), $db->query("SELECT * FROM subject_attendance ORDER BY enrollment_id, date")->fetch_all()]);
$section_a = 'view_students.php?course_id=1&year_level=1&section=A';
$signin = fn(string $id, string $pw = PW) => (new Client)->login($id, $pw)['loc'];
$ad = $a->csrf('admin/edit_student.php?id=1');
$save = fn(string $id, array $d, ?Client $c = null) => ($c ?? $a)->post("admin/edit_student.php?id=$id", $d);
$details = function (int $id, array $change = []) use ($one, $ad): array {
    $r = $one($id);
    return $change + ['csrf' => $ad, 'action' => 'details', 'student_number' => $r['student_number'], 'first_name' => $r['first_name'], 'middle_name' => (string)$r['middle_name'], 'last_name' => $r['last_name'], 'email' => $r['email'], 'status' => $r['status']];
};
$list = $a->get("admin/$section_a")['body'];
check('every student row has an Edit link, search and paging are kept', str_contains($list, 'edit_student.php?id=1') && str_contains($list, 'edit_student.php?id=3') && str_contains($list, 'data-page-size="10"') && str_contains($list, 'name="search"'));
check('search results also link to Edit', str_contains($a->get("admin/$section_a&search=T26-003")['body'], 'edit_student.php?id=3'));
$form = $a->get('admin/edit_student.php?id=1')['body'];
check('edit form is pre-filled and shows the class', str_contains($form, 'value="T26-001"') && str_contains($form, 'Year 1, Section A'));
check('no password or hash is ever put in the page', !str_contains($form, '$2y$') && !preg_match('/type="password"[^>]*value=/', $form));
check('password reset is a separate, confirmed action', str_contains($form, 'name="action" value="password"') && str_contains($form, 'data-confirm="Reset the password for'));

// Reactivation
check('inactive student cannot sign in', str_contains($signin('T26-003'), 'inactive'));
check('the inactive account offers Reactivate', str_contains($a->get('admin/edit_student.php?id=3')['body'], 'Reactivate account'));
$hash3 = $one(3)['password'];
$r = $save('3', ['csrf' => $ad, 'action' => 'reactivate']);
check('Reactivate returns to the section with a message', $r['code'] === 302 && $r['loc'] === $section_a && str_contains($a->get("admin/$section_a")['body'], 'account is active again'), "{$r['code']} {$r['loc']}");
check('the student can now sign in with the same password', str_contains($signin('T26-003'), 'student/dashboard') && $one(3)['password'] === $hash3);
$save('3', $details(3, ['status' => 'inactive']));
check('setting Inactive in the form blocks sign-in again', $one(3)['status'] === 'inactive' && str_contains($signin('T26-003'), 'inactive'));
$save('3', $details(3, ['status' => 'active']));
check('setting Active in the form restores it', str_contains($signin('T26-003'), 'student/dashboard'));

// Editing keeps identity, history, photo and QR
$was = $one(1); $hist = $academic();
$r = $save('1', $details(1, ['student_number' => 'T26-901', 'first_name' => 'Anna', 'middle_name' => 'Marie', 'last_name' => 'Alpha-Cruz', 'email' => 'anna@test.local']));
$now = $one(1);
check('edited details are saved', $r['loc'] === $section_a && [$now['student_number'], $now['first_name'], $now['middle_name'], $now['last_name'], $now['email']] === ['T26-901', 'Anna', 'Marie', 'Alpha-Cruz', 'anna@test.local'], json_encode($now));
check('success message appears on the section list', str_contains($a->get("admin/$section_a")['body'], 'Saved changes to Anna Alpha-Cruz'));
$same = fn(array $keys) => !array_filter($keys, fn($k) => $now[$k] !== $was[$k]);
check('id, password, class, photo and archive flag are untouched', $same(['student_id', 'password', 'course_id', 'year_level', 'section', 'profile_picture', 'deleted_at']) && $was['profile_picture'] !== null);
check('enrollments and attendance are untouched', $academic() === $hist);
$nu = new Client(); $loc = $nu->login('T26-901')['loc'];
check('sign-in works with the new number and email, not the old number', str_contains($loc, 'student/dashboard') && str_contains($signin('anna@test.local'), 'student/dashboard') && str_contains($signin('T26-001'), 'not_found'));
check('the QR code is unchanged', $code($nu) === $tokA);
$pv = $a->post('admin/attendance_api.php', ['csrf' => $ad, 'action' => 'preview', 'token' => $tokA, 'offering_id' => 1, 'date' => $today]);
check('the already-downloaded QR still scans and shows the new details', ($pv['json']['success'] ?? false) && $pv['json']['student']['student_number'] === 'T26-901', $pv['body']);
$snap = $everyone();
check('saving with the same number and email is allowed', $save('1', $details(1))['code'] === 302 && $everyone() === $snap);
$save('1', $details(1, ['student_id' => 2, 'course_id' => 2, 'year_level' => 4, 'section' => 'Z', 'deleted_at' => '2026-01-01', 'role' => 'admin', 'profile_picture' => 'x.png', 'password' => 'Crafted#1', 'new_password' => 'Crafted#1', 'confirm_password' => 'Crafted#1']));
check('extra crafted fields change nothing: no other record, class, photo, role, archive or password', $everyone() === $snap);
$r = $save('6', $details(6, ['first_name' => 'Faye']));
check('returns to the edited student\'s own section', $r['loc'] === 'view_students.php?course_id=2&year_level=1&section=A', $r['loc']);

// Invalid input never changes anything
$snap = $everyone();
$cases = [
    'blank student number' => ['student_number' => '  '], 'blank first name' => ['first_name' => ''], 'blank last name' => ['last_name' => ''], 'blank email' => ['email' => ''],
    'bad email' => ['email' => 'not-an-email'], 'long number' => ['student_number' => str_repeat('9', 21)], 'long first name' => ['first_name' => str_repeat('a', 51)],
    'long middle name' => ['middle_name' => str_repeat('a', 51)], 'long last name' => ['last_name' => str_repeat('a', 51)], 'long email' => ['email' => str_repeat('a', 60) . '@' . str_repeat('b', 40) . '.local'],
    'another student\'s number' => ['student_number' => 'T26-002'], 'same number in other case' => ['student_number' => 't26-002'], 'another student\'s email' => ['email' => 'b@test.local'],
    'an archived student\'s number' => ['student_number' => 'T26-004'], 'an archived student\'s email' => ['email' => 'd@test.local'],
    'valid name with a taken email (no partial save)' => ['first_name' => 'Changed', 'email' => 'b@test.local'],
    'unknown status' => ['status' => 'hacker'], 'empty status' => ['status' => ''], 'array status' => ['status' => ['active']],
    'array first name' => ['first_name' => ['x']], 'array middle name' => ['middle_name' => ['x']], 'broken text' => ['last_name' => "\xC3\x28"],
];
foreach ($cases as $label => $change) {
    $r = $save('1', $details(1, $change));
    check("rejects $label", $r['code'] === 200 && str_contains($r['body'], 'Not saved.') && str_contains($r['body'], 'id="formErrors"') && $everyone() === $snap, (string)$r['code']);
}
foreach (['status', 'middle_name', 'email'] as $missing) {
    $d = $details(1, ['first_name' => 'Changed']); unset($d[$missing]);
    check("rejects a request with no $missing field", str_contains($save('1', $d)['body'], 'Not saved.') && $everyone() === $snap);
}
$save('1', ['csrf' => $ad, 'action' => 'delete']);
check('an unknown action changes nothing', $everyone() === $snap);

// A student must not take an admin's sign-in name: students are looked up first, so the admin would be locked out.
$db->query("INSERT INTO admins (admin_id, username, password, email, full_name, status) VALUES (3,'head@test.local','$hash','office@test.local','Head Admin','active')");
$snap = $everyone(); $hist = $academic();
$adminMail = $db->query("SELECT email FROM admins WHERE admin_id=1")->fetch_row()[0];
foreach ([
    'student number = admin username' => ['student_number' => 'admintest'],
    'student number = admin username in other case' => ['student_number' => 'AdminTest'],
    'student number = admin email' => ['student_number' => $adminMail],
    'student number = admin email in other case' => ['student_number' => strtoupper($adminMail)],
    'student number = inactive admin username' => ['student_number' => 'admininactive'],
    'email = admin email' => ['email' => $adminMail],
    'email = admin email in other case' => ['email' => strtoupper($adminMail)],
    'email = an email-style admin username' => ['email' => 'Head@Test.Local'],
    'a valid name change sent with an admin username' => ['first_name' => 'Changed', 'student_number' => 'admintest'],
] as $label => $change) {
    $r = $save('1', $details(1, $change));
    check("rejects $label; student, password and history unchanged", $r['code'] === 200 && str_contains($r['body'], 'used by an administrator account') && $everyone() === $snap && $academic() === $hist, "{$r['code']} {$r['loc']}");
}
check('those admins still sign in by username and by email', str_contains($signin('admintest', 'Adm#99999'), 'admin/dashboard') && str_contains($signin($adminMail, 'Adm#99999'), 'admin/dashboard')
    && str_contains($signin('head@test.local'), 'admin/dashboard') && str_contains($signin('office@test.local'), 'admin/dashboard'));
check('the student still signs in', str_contains($signin('T26-901'), 'student/dashboard'));
check('unchanged identifiers still save', $save('1', $details(1))['code'] === 302 && $everyone() === $snap);
$db->query("DELETE FROM admins WHERE admin_id=3");
$snap = $everyone();

// Authorization and ids
$reset = ['action' => 'password', 'new_password' => 'Intruder#1', 'confirm_password' => 'Intruder#1'];
$attempts = [$details(1, ['first_name' => 'Intruder']), $reset + ['csrf' => $ad], ['csrf' => $ad, 'action' => 'reactivate']];
foreach ($attempts as $d) {
    $kind = $d['action'];
    check("$kind without CSRF -> 403", $save('1', array_diff_key($d, ['csrf' => 1]))['code'] === 403 && $everyone() === $snap);
    check("$kind by a student is refused", $save('1', $d, $e)['code'] === 302 && $everyone() === $snap);
    check("$kind while signed out is refused", $save('1', $d, new Client)['code'] === 302 && $everyone() === $snap);
}
$a->get('admin/edit_student.php?id=1&action=details&first_name=Get&status=inactive');
check('a plain link changes nothing', $everyone() === $snap);
foreach (['999', 'abc', '0', '-1', '1abc', '4'] as $bid) {
    $g = $a->get("admin/edit_student.php?id=$bid");
    $p1 = $save($bid, ['csrf' => $ad, 'action' => 'reactivate']);
    $p2 = $save($bid, $reset + ['csrf' => $ad]);
    check("id '$bid' (missing, malformed or archived) is refused and nothing changes", $g['loc'] === 'manage_students.php' && $p1['loc'] === 'manage_students.php' && $p2['loc'] === 'manage_students.php' && $everyone() === $snap, "{$g['code']} {$g['loc']}");
}
check('array id is refused', $a->get('admin/edit_student.php?id[]=1')['loc'] === 'manage_students.php');
check('the not-found message is shown', str_contains($a->get('admin/manage_students.php')['body'], 'That student was not found'));
check('the archived student was not unarchived', $one(4)['deleted_at'] !== null);

// Password reset
$pw = fn($new, $again) => $save('2', ['csrf' => $ad, 'action' => 'password', 'new_password' => $new, 'confirm_password' => $again]);
$long = str_repeat('Long#7', 12);   // exactly 72 bytes
foreach (['blank' => ['', ''], 'mismatch' => ['Mismatch#One', 'Mismatch#Two'], 'five characters' => ['Zq9!x', 'Zq9!x'], '73 bytes' => [$long . 'z', $long . 'z'],
          'multi-byte over 72 bytes' => [str_repeat('€', 25), str_repeat('€', 25)], 'null byte' => ["abc\0defgh", "abc\0defgh"], 'array' => [['x'], ['x']]] as $label => [$n1x, $n2x]) {
    $r = $pw($n1x, $n2x);
    $echoed = is_string($n1x) && $n1x !== '' && str_contains($r['body'], $n1x);
    check("password reset rejects $label, hash unchanged, nothing echoed back", $r['code'] === 200 && str_contains($r['body'], 'Password not changed.') && $everyone() === $snap && !$echoed, (string)$r['code']);
}
$others = fn() => $db->query("SELECT CONCAT_WS('|', GROUP_CONCAT(password ORDER BY student_id)) FROM students WHERE student_id <> 2")->fetch_row()[0];
$o0 = $others(); $b0 = $one(2); $hist = $academic();
$r = $pw('Fresh#Pass77', 'Fresh#Pass77');
$b1 = $one(2);
check('admin resets a forgotten password without the old one', $r['loc'] === $section_a && $b1['password'] !== $b0['password'] && password_verify('Fresh#Pass77', $b1['password']), "{$r['code']} {$r['loc']}");
check('new password signs in, old one does not', str_contains($signin('T26-002', 'Fresh#Pass77'), 'student/dashboard') && str_contains($signin('T26-002'), 'invalid_password'));
check('only that student\'s password changed', array_diff_assoc($b1, $b0) === ['password' => $b1['password']] && $others() === $o0 && $academic() === $hist);
$done = $a->get("admin/$section_a")['body'];
check('success message does not include the password', str_contains($done, 'Password reset for') && !str_contains($done, 'Fresh#Pass77'));
$save('2', $details(2, ['first_name' => 'Robert']));
check('ordinary saving leaves the password alone', $one(2)['password'] === $b1['password'] && $one(2)['first_name'] === 'Robert');
check('a blank reset afterwards leaves it alone', str_contains($pw('', '')['body'], 'Enter a new password') && $one(2)['password'] === $b1['password']);
$pw($long, $long);
check('a 72-byte password is accepted and works in full', str_contains($signin('T26-002', $long), 'student/dashboard') && str_contains($signin('T26-002', substr($long, 0, 71)), 'invalid_password'));

section('Roster order follows the import file');
$q("INSERT INTO courses (course_id, course_code, course_name) VALUES (3,'ORD','Order Course')");
$q("INSERT INTO subject_offerings (offering_id, subject_id, course_id, year_level, section, semester, school_year, status) VALUES
    (20,1,3,1,'A','1st','2026-2027','active'),(21,2,3,1,'A','1st','2026-2027','active'),(22,3,3,1,'B','1st','2026-2027','active')");
$ot = $a->csrf('admin/add_student.php');
$mail = fn(string $num) => strtolower(str_replace('-', '', $num)) . '@order.local';
$manual = fn(string $num, string $first, string $last) => $a->post('admin/add_student.php', ['csrf' => $ot, 'student_number' => $num, 'first_name' => $first, 'middle_name' => '', 'last_name' => $last,
    'email' => $mail($num), 'password' => 'secret1', 'confirm_password' => 'secret1', 'course_id' => 3, 'year_level' => 1, 'section' => 'A', 'status' => 'active']);
$csvOf = function (array $rows) use ($H, $mail): string {
    $out = $H;
    foreach ($rows as [$num, $first, $last, $sec]) $out .= "$num,$first,,$last," . $mail($num) . ",secret1,ORD,1,$sec\n";
    return $out;
};
// File order: neither alphabetical nor by student number, with the two sections interleaved.
$file = [
    ['ORD-410', 'Kim', 'Zulu', 'A'], ['ORD-640', 'Sam', 'Victor', 'B'], ['ORD-120', 'Sam', 'Alpha', 'A'], ['ORD-730', 'Sam', 'Mike', 'A'], ['ORD-150', 'Sam', 'Echo', 'B'],
    ['ORD-050', 'Kim', 'Yankee', 'A'], ['ORD-660', 'Sam', 'Bravo', 'A'], ['ORD-310', 'Sam', 'November', 'A'], ['ORD-900', 'Kim', 'Xray', 'A'], ['ORD-770', 'Sam', 'Tango', 'B'],
    ['ORD-210', 'Sam', 'Charlie', 'A'], ['ORD-540', 'Sam', 'Oscar', 'A'], ['ORD-080', 'Kim', 'Whiskey', 'A'], ['ORD-030', 'Sam', 'Foxtrot', 'B'], ['ORD-820', 'Sam', 'Delta', 'A'], ['ORD-270', 'Sam', 'Papa', 'A'],
];
$inSection = fn(string $s) => array_values(array_column(array_filter($file, fn($r) => $r[3] === $s), 0));

$nums = function (string $text): array { preg_match_all('/\bORD-\d{3}\b/', $text, $m); return array_values(array_unique($m[0])); };
$tableAt = function (string $html, string $marker) use ($nums): array {   // student numbers, in the order the table after $marker shows them
    $i = strpos($html, $marker);
    return $i !== false && preg_match('/<tbody[^>]*>(.*?)<\/tbody>/s', substr($html, $i), $m) ? $nums($m[1]) : [];
};
$page = fn(string $url) => $a->get("admin/$url")['body'];
$listed = fn(string $sec, string $extra = '') => $tableAt($page("view_students.php?course_id=3&year_level=1&section=$sec$extra"), 'id="studentsTable"');

$manual('ORD-500', 'Quin', 'Young');                       // existed before the import
$r = $imp($csvOf($file), [], '.csv', $a->csrf('admin/import_students.php'));
check('the roster file imports', str_contains($r['body'], '16 students imported'), substr(strip_tags($r['body']), 0, 200));
$A = array_merge(['ORD-500'], $inSection('A')); $B = $inSection('B');
check('section A lists in file order, after the student who was already there', $listed('A') === $A, implode(' ', $listed('A')));
check('section B lists in file order', $listed('B') === $B, implode(' ', $listed('B')));

$manual('ORD-001', 'Aaron', 'Aardvark');                   // would be first by name and by number
$imp($csvOf([['ORD-950', 'Sam', 'Quebec', 'A'], ['ORD-002', 'Sam', 'Abbott', 'A']]), [], '.csv', $a->csrf('admin/import_students.php'));
array_push($A, 'ORD-001', 'ORD-950', 'ORD-002');
check('later manual additions and imports are appended', $listed('A') === $A, implode(' ', $listed('A')));
$byNumber = $A; sort($byNumber);
$byName = array_column($db->query("SELECT student_number FROM students WHERE course_id=3 AND section='A' ORDER BY last_name, first_name")->fetch_all(MYSQLI_ASSOC), 'student_number');
check('this roster really differs from name order and number order, and exceeds one page', $A !== $byName && $A !== $byNumber && count($A) > 10);
check('search keeps the relative order', $listed('A', '&search=Kim') === ['ORD-410', 'ORD-050', 'ORD-900', 'ORD-080'], implode(' ', $listed('A', '&search=Kim')));
check('reload gives the same order', $listed('A') === $A);

$expectedAll = array_merge(['ORD-500'], array_column($file, 0), ['ORD-001', 'ORD-950', 'ORD-002']);
$avail = fn(int $off, string $extra = '') => $tableAt($page("enroll_student.php?offering_id=$off$extra"), 'id="h-avail"');
$enrolled = fn(int $off) => $tableAt($page("enroll_student.php?offering_id=$off"), 'id="h-enrolled"');
check('available-to-enroll (all sections) is in creation/file order', $avail(20) === $expectedAll, implode(' ', $avail(20)));
check('available-to-enroll filtered to a section is in order', $avail(20, '&section=A') === $A);
check('available-to-enroll search keeps the order', $avail(20, '&search=Kim') === ['ORD-410', 'ORD-050', 'ORD-900', 'ORD-080']);

$sid = fn(string $num) => (int)$db->query("SELECT student_id FROM students WHERE student_number='$num'")->fetch_row()[0];
$enrol = function (int $off, array $numbers) use ($a, $sid): void {
    $tk = $a->csrf("admin/enroll_student.php?offering_id=$off");
    foreach ($numbers as $num) $a->post("admin/enroll_student.php?offering_id=$off", ['csrf' => $tk, 'enroll_student_id' => $sid($num)]);
};
$subset = array_values(array_intersect($A, ['ORD-002', 'ORD-900', 'ORD-050', 'ORD-120', 'ORD-001', 'ORD-500']));
$enrol(20, array_reverse($A));
$enrol(21, array_reverse($subset));
$enrol(22, array_reverse($B));
$byEnrollment = array_column($db->query("SELECT s.student_number FROM student_subject_enrollments e JOIN students s USING (student_id) WHERE e.offering_id=20 ORDER BY e.enrollment_id")->fetch_all(MYSQLI_ASSOC), 'student_number');
check('students were enrolled in reverse order', $byEnrollment === array_reverse($A));
check('available list of a partly enrolled class keeps the order', $avail(21, '&section=A') === array_values(array_diff($A, $subset)));

// Attendance that differs by month, so counts change between views while the order must not.
$q("UPDATE student_subject_enrollments SET enrollment_date='2026-01-01' WHERE offering_id IN (20,21,22)");
foreach ($db->query("SELECT enrollment_id FROM student_subject_enrollments WHERE offering_id IN (20,21,22) ORDER BY enrollment_id")->fetch_all() as $i => [$eid]) {
    $q("INSERT INTO subject_attendance (enrollment_id, date, status) VALUES ($eid,'2026-02-02','" . ($i % 2 ? 'late' : 'absent') . "')");
    if ($i % 3 === 0) $q("INSERT INTO subject_attendance (enrollment_id, date, status) VALUES ($eid,'2026-03-03','absent'),($eid,'2026-03-04','late')");
}
$views = function (int $off) use ($page, $tableAt, $nums, $enrolled, $report, $cells): array {
    $numbersIn = fn(string $bytes) => array_values(array_filter(array_map(fn($row) => $row[1] ?? '', $cells($bytes)), fn($v) => str_starts_with($v, 'ORD-')));
    $v = [
        'enrolled list' => $enrolled($off),
        'record attendance (today)' => $tableAt($page("record_attendance.php?offering_id=$off"), 'class="data-table"'),
        'record attendance (past date)' => $tableAt($page("record_attendance.php?offering_id=$off&date=2026-02-02"), 'class="data-table"'),
    ];
    foreach ([2, 3] as $month) {
        $v["calendar month $month"] = $tableAt($page("view_attendance.php?offering_id=$off&month=$month&year=2026"), 'class="att-table"');
        $v["calendar CSV month $month"] = $nums($page("view_attendance.php?offering_id=$off&month=$month&year=2026&export=1"));
    }
    foreach (['all days' => 'period=all', 'February' => 'period=custom&from=2026-02-01&to=2026-02-28', 'March' => 'period=custom&from=2026-03-01&to=2026-03-31', 'an empty range' => 'period=custom&from=2025-06-01&to=2025-06-30'] as $label => $qs) {
        $v["report, $label"] = $tableAt($report($qs, $off)['body'], 'id="reportTable"');
        $v["Excel, $label"] = $numbersIn($report("$qs&export=xlsx", $off)['body']);
    }
    return $v;
};
$allViews = function (array $expected, string $when) use ($views): void {
    foreach ($expected as $off => $want) {
        foreach ($views($off) as $name => $got) check("$when, class $off: $name keeps roster order", $got === $want, implode(' ', $got));
    }
};
$allViews([20 => $A, 21 => $subset, 22 => $B], 'imported roster');
$feb = $report('period=custom&from=2026-02-01&to=2026-02-28', 20)['body'];
$mar = $report('period=custom&from=2026-03-01&to=2026-03-31', 20)['body'];
preg_match('/data-total-recorded>(\d+)</', $feb, $fc); preg_match('/data-total-recorded>(\d+)</', $mar, $mc);
check('the two ranges really have different counts', ($fc[1] ?? null) !== ($mc[1] ?? null), json_encode([$fc[1] ?? null, $mc[1] ?? null]));

// Editing, reactivating and re-enrolling must not move anyone.
$mid = $sid('ORD-730');
$et2 = $a->csrf("admin/edit_student.php?id=$mid");
$a->post("admin/edit_student.php?id=$mid", ['csrf' => $et2, 'action' => 'details', 'student_number' => 'ORD-000', 'first_name' => 'Aaa', 'middle_name' => '', 'last_name' => 'Aaa', 'email' => 'aaa@order.local', 'status' => 'inactive']);
$a->post("admin/edit_student.php?id=$mid", ['csrf' => $et2, 'action' => 'reactivate']);
$A2 = array_map(fn($n) => $n === 'ORD-730' ? 'ORD-000' : $n, $A);
$gone = $db->query("SELECT enrollment_id FROM student_subject_enrollments WHERE offering_id=20 AND student_id=" . $sid('ORD-120'))->fetch_row()[0];
$tk20 = $a->csrf('admin/enroll_student.php?offering_id=20');
$a->post('admin/enroll_student.php?offering_id=20', ['csrf' => $tk20, 'unenroll_id' => $gone]);
$enrol(20, ['ORD-120']);
check('the edited student kept their place after rename, renumber and reactivation', $listed('A') === $A2, implode(' ', $listed('A')));
$allViews([20 => $A2], 'after edits');

$before = $listed('A'); $n = $count("SELECT COUNT(*) FROM students");
$r = $imp($csvOf([['ORD-111', 'Sam', 'Able', 'A'], ['ORD-222', 'Sam', 'Baker', 'A'], ['ORD-410', 'Dup', 'Row', 'A']]), [], '.csv', $a->csrf('admin/import_students.php'));
check('a rejected file saves nothing and leaves the order alone', str_contains($r['body'], 'Nothing was imported') && $count("SELECT COUNT(*) FROM students") === $n && $listed('A') === $before);
check('the import page and student list explain the order', str_contains($page('import_students.php'), 'order of the rows in your file') && str_contains($page('view_students.php?course_id=3&year_level=1&section=A'), 'order they were imported or added'));

section('Philippine time');
// An independent Manila clock: system UTC plus eight hours, using no timezone setting at all.
$mnl = fn(string $format, ?int $t = null) => gmdate($format, ($t ?? time()) + 8 * 3600);
$within = fn(string $manila, int $from, int $to) => ($s = strtotime("$manila +08:00")) >= $from - 1 && $s <= $to + 1;
check("the app server runs with a foreign default ($foreign) that is on another date", (new DateTime('now', new DateTimeZone($foreign)))->format('Y-m-d') !== $mnl('Y-m-d'));

// A fresh PHP process that starts on Berlin time (XAMPP's default) and loads only the shared database file.
$boot = function (string $code) use ($php, $root): array {
    $script = tmpfile_with('<?php require ' . var_export("$root/config/db.php", true) . '; ' . $code, '.php');
    $out = shell_exec(escapeshellarg($php) . ' -d date.timezone=Europe/Berlin ' . escapeshellarg($script));
    unlink($script);
    return json_decode((string)$out, true) ?? [];
};
$t0 = time();
$now = $boot('$r = $conn->query("SELECT NOW() now, CURRENT_TIMESTAMP stamp, CURDATE() day, @@session.time_zone zone")->fetch_assoc(); echo json_encode($r + ["ini" => ini_get("date.timezone"), "php" => date("c")]);');
$t1 = time();
echo "  observed: PHP " . ($now['php'] ?? '?') . " | database " . ($now['now'] ?? '?') . ' (' . ($now['zone'] ?? '?') . ') | independent ' . $mnl('Y-m-d H:i:s', $t1) . " +08:00\n";
check('PHP that starts on Berlin time reports the current Philippine time', ($now['ini'] ?? '') === 'Europe/Berlin' && str_ends_with($now['php'] ?? '', '+08:00') && strtotime($now['php']) >= $t0 - 1 && strtotime($now['php']) <= $t1 + 1, json_encode($now));
check('database NOW, CURRENT_TIMESTAMP and CURDATE agree with it', ($now['zone'] ?? '') === '+08:00' && $within($now['now'], $t0, $t1) && $within($now['stamp'], $t0, $t1) && in_array($now['day'], [$mnl('Y-m-d', $t0), $mnl('Y-m-d', $t1)], true), json_encode($now));

// Known instants either side of Manila midnight. SET timestamp freezes the clock for that one throwaway session only.
$instants = ['2025-12-31 15:59:59' => '2025-12-31 23:59:59', '2025-12-31 16:00:00' => '2026-01-01 00:00:00', '2026-02-28 15:59:59' => '2026-02-28 23:59:59', '2026-02-28 16:00:00' => '2026-03-01 00:00:00'];
$seen = $boot('$o = []; foreach (' . var_export(array_keys($instants), true) . ' as $utc) { $u = strtotime("$utc UTC"); $conn->query("SET timestamp = $u"); $o[$utc] = $conn->query("SELECT NOW() n, CURDATE() d")->fetch_assoc() + ["php" => date("Y-m-d H:i:s", $u)]; } echo json_encode($o);');
foreach ($instants as $utc => $manila) {
    $s = $seen[$utc] ?? ['n' => '', 'd' => '', 'php' => ''];
    check("$utc UTC is $manila in PHP, NOW and CURDATE", $s['php'] === $manila && $s['n'] === $manila && $s['d'] === substr($manila, 0, 10), json_encode($s));
}

$q("INSERT INTO courses (course_id, course_code, course_name) VALUES (4,'PHT','Time Course')");
$q("INSERT INTO subject_offerings (offering_id, subject_id, course_id, year_level, section, semester, school_year, status) VALUES (30,1,4,1,'A','1st','2026-2027','active')");
$q("INSERT INTO students (student_id, student_number, first_name, last_name, email, password, course_id, year_level, section) VALUES
    (301,'PHT-301','Quick','Scan','pht301@test.local','$hash',4,1,'A'),(302,'PHT-302','By','Hand','pht302@test.local','$hash',4,1,'A'),(303,'PHT-303','Not','Here','pht303@test.local','$hash',4,1,'A')");
$day = $mnl('Y-m-d');
$q("INSERT INTO attendance_sessions (offering_id, date) VALUES (30,'$day')");
$tk = $a->csrf('admin/enroll_student.php?offering_id=30');
foreach ([301, 302, 303] as $s) $a->post('admin/enroll_student.php?offering_id=30', ['csrf' => $tk, 'enroll_student_id' => $s]);
check('enrollment is dated today in the Philippines', $count("SELECT COUNT(*) FROM student_subject_enrollments WHERE offering_id=30 AND enrollment_date='$day'") === 3);
$eid = fn(int $s) => $count("SELECT enrollment_id FROM student_subject_enrollments WHERE offering_id=30 AND student_id=$s");
$row = fn(int $s) => $db->query("SELECT a.date, a.time_in, a.status, UNIX_TIMESTAMP(a.created_at) created FROM subject_attendance a JOIN student_subject_enrollments e USING (enrollment_id) WHERE e.offering_id=30 AND e.student_id=$s")->fetch_assoc();

// QR
$qr = ['csrf' => $a->csrf('admin/scan_qr.php'), 'token' => make_token(301, $secret), 'offering_id' => 30, 'date' => $day, 'status' => 'present', 'time_in' => '01:02:03'];
$pre = $a->post('admin/attendance_api.php', ['action' => 'preview'] + $qr);
check('QR preview writes nothing', ($pre['json']['success'] ?? false) === true && $row(301) === null, $pre['body']);
$t0 = time(); $a->post('admin/attendance_api.php', ['action' => 'confirm'] + $qr); $t1 = time();
$scanned = $row(301);
echo '  observed: QR saved ' . ($scanned['date'] ?? '?') . ' ' . ($scanned['time_in'] ?? '?') . ' | independent ' . $mnl('Y-m-d H:i:s', $t0) . ' to ' . $mnl('H:i:s', $t1) . " +08:00\n";
check('QR confirm saves the current Philippine time, ignoring a time sent by the browser', $scanned && $scanned['date'] === $day && $within("$day {$scanned['time_in']}", $t0, $t1), json_encode($scanned));
check('the record creation stamp is the same moment', $scanned && $scanned['created'] >= $t0 - 1 && $scanned['created'] <= $t1 + 1, json_encode($scanned));
sleep(1);
check('a second confirm is refused and the time stays', $a->post('admin/attendance_api.php', ['action' => 'confirm'] + $qr)['code'] === 409 && $row(301) === $scanned);

// By hand
$rt30 = $a->csrf('admin/record_attendance.php?offering_id=30');
$hand = fn(array $status, string $on) => $a->post('admin/record_attendance.php', ['csrf' => $rt30, 'offering_id' => 30, 'date' => $on, 'status' => $status, 'time_in' => '01:02:03']);
$t0 = time(); $hand([$eid(302) => 'late', $eid(303) => 'absent'], $day); $t1 = time();
$byHand = $row(302);
echo '  observed: manual saved ' . ($byHand['date'] ?? '?') . ' ' . ($byHand['time_in'] ?? '?') . ' | independent ' . $mnl('Y-m-d H:i:s', $t0) . ' to ' . $mnl('H:i:s', $t1) . " +08:00\n";
check('manual Late saves the current Philippine time', $byHand && $byHand['status'] === 'late' && $within("$day {$byHand['time_in']}", $t0, $t1), json_encode($byHand));
check('manual Absent has no time', $row(303)['status'] === 'absent' && $row(303)['time_in'] === null);
sleep(1);
$hand([$eid(301) => 'late', $eid(303) => 'excused'], $day);
check('correcting Present to Late keeps the arrival time', $row(301)['status'] === 'late' && $row(301)['time_in'] === $scanned['time_in'], json_encode($row(301)));
check('Excused has no time', $row(303)['status'] === 'excused' && $row(303)['time_in'] === null);

// Shown as stored, never converted a second time
[$hh, $mm] = explode(':', $scanned['time_in'] ?? '00:00');
$h12 = (int)$hh % 12 ?: 12; $ap = (int)$hh < 12 ? 'AM' : 'PM';
$sc = new Client; $sc->login('PHT-301');
$mine = $sc->get('student/dashboard.php')['body'];
check('student history shows the stored time', str_contains($mine, sprintf('%02d:%s %s', $h12, $mm, $ap)));
$cal = $a->get('admin/view_attendance.php?offering_id=30')['body'];
check('calendar shows the same time', str_contains($cal, "<small>$h12:$mm $ap</small>"));
check('calendar opens on this month and highlights today', (bool)preg_match('/<th scope="col" class="(?:weekend )?today">' . $mnl('j') . '<small>/', $cal));
check('calendar CSV defaults to this month', str_contains($a->get('admin/view_attendance.php?offering_id=30&export=1')['body'], $mnl('F Y')));

// "Today" everywhere
$recPage = $a->get('admin/record_attendance.php?offering_id=30')['body'];
$scanPage = $a->get('admin/scan_qr.php')['body'];
check('record and scan pages default to, and stop at, today', str_contains($recPage, "value=\"$day\" max=\"$day\"") && str_contains($scanPage, "value=\"$day\" max=\"$day\""));
check('attendance list stops at today', str_contains($a->get('admin/manage_attendance.php')['body'], "max=\"$day\""));
check('dashboard names today', str_contains($a->get('admin/dashboard.php')['body'], $mnl('l, F j, Y')));
$tomorrow = $mnl('Y-m-d', time() + 86400);
$f = $a->post('admin/attendance_api.php', ['action' => 'confirm', 'date' => $tomorrow] + $qr);
$g = $hand([$eid(302) => 'present'], $tomorrow);
check('tomorrow is refused by QR and by hand', $f['code'] === 422 && str_contains($f['body'], 'future date') && str_contains($g['body'], 'Invalid or future class date') && $count("SELECT COUNT(*) FROM subject_attendance WHERE date='$tomorrow' AND enrollment_id IN (SELECT enrollment_id FROM student_subject_enrollments WHERE offering_id=30)") === 0);
preg_match('/data-total-recorded>(\d+)</', $report('period=all', 30)['body'], $tot);
check("the report counts today's records", ($tot[1] ?? null) === '3', json_encode($tot));
check('each attendance screen says the times are Philippine time', count(array_filter([$recPage, $scanPage, $cal, $mine], fn($b) => str_contains($b, 'Philippine time (UTC+8)'))) === 4);

section('Attendance sessions');
$q("INSERT INTO courses (course_id, course_code, course_name) VALUES (5,'FIN','Finish Course')");
$q("INSERT INTO subject_offerings (offering_id, subject_id, course_id, year_level, section, semester, school_year, status) VALUES
    (40,1,5,1,'A','1st','2026-2027','active'),(41,2,5,1,'A','1st','2026-2027','active'),(42,3,5,1,'A','1st','2026-2027','inactive')");
$people = [401 => 'Scanned', 402 => 'Excused', 403 => 'Afterbreak', 404 => 'Missing', 405 => 'Inactive', 406 => 'Latejoiner', 407 => 'Dropped', 408 => 'Absentee'];
foreach ($people as $i => $last) $q("INSERT INTO students (student_id, student_number, first_name, last_name, email, password, course_id, year_level, section, status)
    VALUES ($i,'FIN-$i','Fin','$last','fin$i@test.local','$hash',5,1,'A','" . ($i === 405 ? 'inactive' : 'active') . "')");
$D = '2026-03-10'; $D2 = '2026-03-04'; $D3 = '2026-03-02';
foreach ([40, 41, 42] as $off) foreach (array_keys($people) as $i) $q("INSERT INTO student_subject_enrollments (student_id, offering_id, enrollment_date, status)
    VALUES ($i,$off,'" . ($i === 406 ? '2026-03-11' : '2026-01-01') . "','" . ($i === 407 ? 'dropped' : 'enrolled') . "')");
$fe = fn(int $s) => $count("SELECT enrollment_id FROM student_subject_enrollments WHERE offering_id=40 AND student_id=$s");
$rows = fn(string $where = '1') => $db->query("SELECT e.offering_id, e.student_id, a.attendance_id, a.date, a.status, a.time_in, a.remarks, a.recorded_by
    FROM subject_attendance a JOIN student_subject_enrollments e USING (enrollment_id)
    WHERE e.offering_id IN (40,41,42) AND $where ORDER BY e.offering_id, a.date, e.student_id")->fetch_all(MYSQLI_ASSOC);
$of = fn(int $s, string $on) => $rows("e.offering_id=40 AND e.student_id=$s AND a.date='$on'")[0] ?? null;
$sessions = fn() => $db->query('SELECT * FROM attendance_sessions WHERE offering_id IN (40,41,42) ORDER BY offering_id, date')->fetch_all(MYSQLI_ASSOC);
$stateOf = fn(string $on, int $off = 40) => $db->query("SELECT status FROM attendance_sessions WHERE offering_id=$off AND date='$on'")->fetch_row()[0] ?? null;
$ft = $a->csrf('admin/scan_qr.php');
$body = fn(string $action, string $on, int $off = 40) => ['csrf' => $ft, 'action' => $action, 'offering_id' => $off, 'date' => $on];
$send = fn(array $b, ?Client $c = null) => ($c ?? $a)->post('admin/attendance_session.php', $b);
// Posts a session action and returns the message the admin is shown on the page it redirects to.
$act = function (string $action, string $on, int $off = 40) use ($send, $body, $a) {
    $r = $send($body($action, $on, $off));
    return html_entity_decode(strip_tags(preg_match('/<div class="alert alert-(?:success|danger)"[^>]*>.*?<\/div>/s', $a->get('admin/' . $r['loc'])['body'], $m) ? $m[0] : ''));
};
$scan = fn(int $s, string $action, string $on = '2026-03-10', int $off = 40, string $status = 'present') => $a->post('admin/attendance_api.php',
    ['csrf' => $ft, 'action' => $action, 'token' => make_token($s, $secret), 'offering_id' => $off, 'date' => $on, 'status' => $status]);
$refused = fn(array $r, string $why) => $r['code'] === 409 && ($r['json']['success'] ?? true) === false && ($r['json']['error'] ?? '') === 'session' && stripos($r['json']['message'], $why) !== false;
$page = fn(string $p) => $a->get("admin/$p")['body'];
$card = function (string $on) use ($page) {   // the card for offering 40 on the Attendance list
    preg_match_all('/<article class="item">.*?<\/article>/s', $page("manage_attendance.php?course_id=5&date=$on"), $m);
    return array_values(array_filter($m[0], fn($c) => str_contains($c, 'record_attendance.php?offering_id=40&')))[0] ?? '';
};
$shown = function (string $html) { preg_match_all('/data-count="(\w+)">(\d+)</', $html, $m); return array_map('intval', array_combine($m[1], $m[2])); };
$counts = fn(int $p, int $l, int $ab, int $ex, int $mi) => ['present' => $p, 'late' => $l, 'absent' => $ab, 'excused' => $ex, 'missing' => $mi];
$stuF = new Client; $stuF->login('FIN-401');

// Nothing happens just by looking
$c = $card($D);
check('a new class date shows Not opened, with an Open attendance button', str_contains($c, 'data-att-state="none"') && str_contains($c, 'Open attendance') && $shown($c) === $counts(0, 0, 0, 0, 5), json_encode($shown($c)));
$page("record_attendance.php?offering_id=40&date=$D"); $page("scan_qr.php?offering_id=40&date=$D"); $a->get('admin/attendance_session.php?action=open&offering_id=40&date=' . $D);
check('viewing pages (or a GET link) opens nothing and marks nobody', $sessions() === [] && $rows() === []);
check('QR is refused before attendance is opened', $refused($scan(401, 'preview'), 'not open') && $refused($scan(401, 'confirm'), 'not open') && $rows() === []);
check('closing or pausing a date never opened does nothing', str_contains($act('close', $D), 'never opened') && str_contains($act('pause', $D), 'Only open attendance') && $sessions() === [] && $rows() === []);

$noDate = $body('open', $D); unset($noDate['date']);
$invalid = fn(string $action) => [
    'by someone signed out' => fn() => $send($body($action, $D), new Client),
    'by a student' => fn() => $send($body($action, $D), $stuF),
    'without a CSRF token' => fn() => $send(['csrf' => ''] + $body($action, $D)),
    'with a wrong CSRF token' => fn() => $send(['csrf' => 'nope'] + $body($action, $D)),
    'for tomorrow' => fn() => $send($body($action, $mnl('Y-m-d', time() + 86400))),
    'for a date that does not exist' => fn() => $send($body($action, '2026-02-30')),
    'with a garbled date' => fn() => $send($body($action, 'zzz')),
    'with a list as the date' => fn() => $send(['date' => ['x']] + $body($action, $D)),
    'with no date' => fn() => $send(array_diff_key($body($action, $D), ['date' => 1])),
    'for an inactive offering' => fn() => $send($body($action, $D, 42)),
    'for an unknown offering' => fn() => $send($body($action, $D, 999)),
    'with an unknown action' => fn() => $send($body('reopen', $D)),
];
foreach ($invalid('open') as $label => $try) {
    $try();
    check("opening $label does nothing", $sessions() === [] && $rows() === []);
}

// Open
$r = $send($body('open', $D));
check('Open goes to the scanner for that class and date', $r['code'] === 302 && $r['loc'] === "scan_qr.php?offering_id=40&date=$D", $r['loc']);
check('and creates one open session without touching attendance', $stateOf($D) === 'open' && count($sessions()) === 1 && $rows() === []);
$send($body('open', $D));
check('opening twice is harmless', count($sessions()) === 1 && $stateOf($D) === 'open');
$sc40 = $page("scan_qr.php?offering_id=40&date=$D");
check('the scanner is locked to the class and date', str_contains($sc40, 'id="offeringSel" value="40"') && str_contains($sc40, 'id="dateSel" value="' . $D . '"') && !str_contains($sc40, 'id="offeringPick"')
    && str_contains($sc40, 'id="reader"') && str_contains($sc40, 'data-att-state="open"') && str_contains($sc40, 'Pause scanning') && str_contains($sc40, 'id="closeForm"'));
check('the scanner shows the counts and starts the camera by itself', $shown($sc40) === $counts(0, 0, 0, 0, 5) && str_contains($sc40, 'html5-qrcode-button-camera-permission'), json_encode($shown($sc40)));
$r = $scan(401, 'confirm');
check('a scan is saved while open, and returns fresh counts', ($r['json']['success'] ?? false) && ($r['json']['counts'] ?? []) === $counts(1, 0, 0, 0, 4), $r['body']);
$rt40 = $a->csrf('admin/record_attendance.php?offering_id=40');
$set = fn(array $status, string $on = '2026-03-10', array $remarks = []) => $a->post('admin/record_attendance.php', ['csrf' => $rt40, 'offering_id' => 40, 'date' => $on, 'status' => $status, 'remarks' => $remarks]);
$set([$fe(402) => 'excused'], $D, [$fe(402) => 'Clinic visit']);
$first = $of(401, $D); $excused = $of(402, $D);

// Pause, leave, come back
$msg = $act('pause', $D);
check('Pause marks nobody absent', $stateOf($D) === 'paused' && count($rows()) === 2 && str_contains($msg, 'Nobody was marked absent'), $msg);
check('while paused, preview and confirm are refused (so a stale tab cannot write)', $refused($scan(403, 'preview'), 'paused') && $refused($scan(403, 'confirm'), 'paused') && count($rows()) === 2);
$later = new Client; $later->login('admintest', 'Adm#99999');   // closed the browser, signed in again later (password changed above)
preg_match_all('/<article class="item">.*?<\/article>/s', $later->get("admin/manage_attendance.php?course_id=5&date=$D")['body'], $m);
$c = implode('', array_filter($m[0], fn($x) => str_contains($x, 'record_attendance.php?offering_id=40&')));
check('after signing in again the list shows Paused with Resume', str_contains($c, 'data-att-state="paused"') && str_contains($c, 'Resume attendance') && $shown($c) === $counts(1, 0, 0, 1, 3), json_encode($shown($c)));
$p = $later->get("admin/scan_qr.php?offering_id=40&date=$D")['body'];
check('the paused scanner offers Resume and Close, with no camera or dialog', str_contains($p, 'Resume attendance') && str_contains($p, 'id="closeForm"') && !str_contains($p, 'id="reader"') && !str_contains($p, 'id="verifyModal"'));
check('the scanner start page lists it as not yet closed', str_contains($later->get('admin/scan_qr.php')['body'], "scan_qr.php?offering_id=40&amp;date=$D"));
check('leaving and reloading changes nothing', $stateOf($D) === 'paused' && $of(401, $D) === $first && $of(402, $D) === $excused && count($rows()) === 2);

// Resume
$later->post('admin/attendance_session.php', ['csrf' => $later->csrf('admin/scan_qr.php'), 'action' => 'open', 'offering_id' => 40, 'date' => $D]);
check('Resume reopens the same session with records intact', $stateOf($D) === 'open' && count($sessions()) === 1 && $of(401, $D) === $first && $of(402, $D) === $excused);
$r = $scan(403, 'confirm', $D, 40, 'late');
check('scanning works again after Resume', ($r['json']['success'] ?? false) && $of(403, $D)['status'] === 'late', $r['body']);
$third = $of(403, $D);

// Other classes and dates are separate
check('opening one class and date opens no other', $refused($scan(401, 'confirm', $D, 41), 'not open') && $refused($scan(401, 'confirm', $D2), 'not open') && count($rows()) === 3);
$send($body('open', $D, 41)); $send($body('open', $D2));

$rec = $page("record_attendance.php?offering_id=40&date=$D");
preg_match('/<ul id="missingList"[^>]*>(.*?)<\/ul>/s', $rec, $ml); preg_match_all('/FIN-\d+/', $ml[1] ?? '', $named);
check('the record page names exactly who Close would mark absent', $named[0] === ['FIN-404', 'FIN-408'], implode(' ', $named[0]));
check('and Close asks for confirmation with the count', str_contains($rec, '(2 now) will be marked Absent') && str_contains($rec, 'data-confirm-label="Close attendance"') && str_contains($rec, 'assets/js/ui.js'));
check('the old Finish action is gone', !str_contains($rec, 'value="finish"') && !str_contains($rec, 'Finish attendance'));
$snap = [$rows(), $sessions()];
$a->post('admin/record_attendance.php', ['csrf' => $rt40, 'action' => 'finish', 'offering_id' => 40, 'date' => $D]);
check('posting the old Finish request writes nothing', [$rows(), $sessions()] === $snap);
foreach ($invalid('close') as $label => $try) {
    if ($label === 'by someone signed out' || $label === 'by a student') $try();
    else {   // the same bad request, sent by the signed-in admin with the current token
        $bad = ['without a CSRF token' => ['csrf' => ''], 'with a wrong CSRF token' => ['csrf' => 'nope'], 'for tomorrow' => ['date' => $mnl('Y-m-d', time() + 86400)],
            'for a date that does not exist' => ['date' => '2026-02-30'], 'with a garbled date' => ['date' => 'zzz'], 'with a list as the date' => ['date' => ['x']], 'with no date' => ['date' => null],
            'for an inactive offering' => ['offering_id' => 42], 'for an unknown offering' => ['offering_id' => 999], 'with an unknown action' => ['action' => 'finish']][$label];
        $send($bad + $body('close', $D));
    }
    check("closing $label does nothing", [$rows(), $sessions()] === $snap);
}

// Close
$msg = $act('close', $D);
check('Close marks exactly the two unrecorded students', str_contains($msg, '2 students marked Absent') && $stateOf($D) === 'closed', $msg);
foreach ([404, 408] as $s) { $x = $of($s, $D); check("student $s is Absent with no arrival time or remarks", $x && $x['status'] === 'absent' && $x['time_in'] === null && $x['remarks'] === null && (int)$x['recorded_by'] === 1, json_encode($x)); }
check('Present, Excused and Late records are exactly as before', $of(401, $D) === $first && $of(402, $D) === $excused && $of(403, $D) === $third && $excused['remarks'] === 'Clinic visit');
check('inactive, later-enrolled and dropped students get no record', $rows('e.student_id IN (405,406,407)') === []);
check('no other class or date is touched', count($rows()) === 5 && $stateOf($D, 41) === 'open' && $stateOf($D2) === 'open');
$done = [$rows(), $sessions()];
sleep(1);
$msg = $act('close', $D);
check('closing again changes nothing, not even the closing time', [$rows(), $sessions()] === $done && str_contains($msg, 'already closed'), $msg);
$msg = $act('open', $D);
check('a closed session cannot be reopened', [$rows(), $sessions()] === $done && str_contains($msg, 'cannot be reopened'), $msg);
$act('pause', $D);
check('or paused', $sessions() === $done[1]);
$pre = $scan(404, 'preview'); $con = $scan(404, 'confirm');
check('QR is refused after Close and says where to correct it', $refused($pre, 'closed') && $refused($con, 'correct it on the Attendance page') && $rows() === $done[0], $con['body']);
$p = $page("scan_qr.php?offering_id=40&date=$D"); $c = $card($D);
check('closed screens offer no Open, Resume, Close or camera', str_contains($p, 'data-att-state="closed"') && str_contains($c, 'data-att-state="closed"') && !str_contains($p, 'id="reader"') && !str_contains($p, 'id="closeForm"')
    && !preg_match('/value="(open|close|pause)"/', $p . $c));
check('and show the final counts', $shown($p) === $counts(1, 1, 2, 1, 0) && $shown($c) === $counts(1, 1, 2, 1, 0), json_encode([$shown($p), $shown($c)]));
$rep = $report("period=custom&from=$D&to=$D", 40)['body'];
preg_match('/data-total-recorded>(\d+)</', $rep, $t1r); preg_match('/data-total-absent>(\d+)</', $rep, $t1a);
check('the report counts the closed day', ($t1r[1] ?? '') === '5' && ($t1a[1] ?? '') === '2', json_encode([$t1r, $t1a]));

$set([$fe(404) => 'excused', $fe(408) => 'late']);
check('after Close an absence can be corrected to Excused', $of(404, $D)['status'] === 'excused' && $of(404, $D)['time_in'] === null);
check('or to Late, which records a time', $of(408, $D)['status'] === 'late' && $of(408, $D)['time_in'] !== null);
$set([$fe(404) => 'present']);
check('or to Present, and the session stays closed', $of(404, $D)['status'] === 'present' && $of(404, $D)['time_in'] !== null && $stateOf($D) === 'closed');
$fixed = $rows();
$act('close', $D);
check('closing after corrections leaves them alone', $rows() === $fixed);

// A paused session can be closed directly
$send($body('pause', $D, 41));
$msg = $act('close', $D, 41);
check('a paused session can be closed', $stateOf($D, 41) === 'closed' && str_contains($msg, '5 students marked Absent'), $msg);

// Dates from before sessions
$set([$fe(401) => 'present'], $D3);
$set([$fe(401) => 'late'], $D3);
$p = $page("record_attendance.php?offering_id=40&date=$D3");
check('a date without a session is still viewable and editable, with no automatic absences', $of(401, $D3)['status'] === 'late' && count($rows("e.offering_id=40 AND a.date='$D3'")) === 1
    && $stateOf($D3) === null && str_contains($p, 'data-att-state="none"') && !str_contains($p, 'id="closeForm"'));

// Close against a scan, in both orders. A second connection plays the request that got there first.
$race = function (callable $first, string $path, array $post) use (&$a) {
    $other = new mysqli(getenv('ATT_DB_HOST') ?: 'localhost', getenv('ATT_DB_USER') ?: 'root', getenv('ATT_DB_PASS') ?: '', DB);
    $other->begin_transaction();
    $first($other);
    $ch = curl_init(BASE . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => $a->jar, CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post), CURLOPT_TIMEOUT => 20]);
    $mh = curl_multi_init(); curl_multi_add_handle($mh, $ch);
    $until = microtime(true) + 1.5;
    do { curl_multi_exec($mh, $running); curl_multi_select($mh, 0.1); } while ($running && microtime(true) < $until);
    $waited = (bool)$running;
    $other->commit();
    do { curl_multi_exec($mh, $running); curl_multi_select($mh, 0.1); } while ($running);
    $out = ['waited' => $waited, 'code' => curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'body' => (string)curl_multi_getcontent($ch)];
    curl_multi_remove_handle($mh, $ch); curl_multi_close($mh); curl_close($ch); $other->close();
    return $out;
};
$lockSql = "SELECT status FROM attendance_sessions WHERE offering_id=40 AND date='$D2' FOR UPDATE";
$r = $race(function (mysqli $o) use ($lockSql, $fe, $D2) {
    $o->query($lockSql);
    $o->query("INSERT INTO subject_attendance (enrollment_id, date, time_in, status, remarks) VALUES (" . $fe(403) . ",'$D2','07:00:00','late','in progress')");
}, 'admin/attendance_session.php', $body('close', $D2));
$kept = $of(403, $D2);
check('Close waits for a scan that is being saved', $r['waited']);
check('keeps that scan, and marks only the others', $stateOf($D2) === 'closed' && $kept && $kept['status'] === 'late' && $kept['time_in'] === '07:00:00' && $kept['remarks'] === 'in progress'
    && count($rows("e.offering_id=40 AND a.date='$D2'")) === 5 && count($rows("e.offering_id=40 AND a.date='$D2' AND a.status='absent'")) === 4, json_encode($kept));
$D4 = '2026-02-24';
$send($body('open', $D4));
$lockSql = "SELECT status FROM attendance_sessions WHERE offering_id=40 AND date='$D4' FOR UPDATE";
$r = $race(function (mysqli $o) use ($lockSql, $D4) {
    $o->query($lockSql);
    $o->query("UPDATE attendance_sessions SET status='closed', closed_at=NOW() WHERE offering_id=40 AND date='$D4'");
}, 'admin/attendance_api.php', ['csrf' => $ft, 'action' => 'confirm', 'token' => make_token(401, $secret), 'offering_id' => 40, 'date' => $D4, 'status' => 'present']);
check('a scan arriving during Close waits for it', $r['waited']);
check('and is then refused, writing nothing', $r['code'] === 409 && str_contains($r['body'], 'closed') && $rows("a.date='$D4'") === [], $r['body']);

// Code updated but migration not yet run
$db->query('RENAME TABLE attendance_sessions TO attendance_sessions_aside');
$r = $a->get('admin/manage_attendance.php');
$db->query('RENAME TABLE attendance_sessions_aside TO attendance_sessions');
check('without the new table the page says how to update, instead of crashing', $r['code'] === 503 && str_contains($r['body'], 'config/migrate.php'), (string)$r['code']);

section('Edit offering');
$q("INSERT INTO subject_offerings (offering_id, subject_id, course_id, year_level, section, semester, school_year, schedule, room, status) VALUES
    (43,3,5,2,'B','2nd','2023-2024','Old time','Old room','active'),(44,3,5,3,'B','2nd','2026-2027',NULL,NULL,'active')");
$q("INSERT INTO student_subject_enrollments (student_id, offering_id, enrollment_date, status) VALUES (407,44,'2026-01-01','dropped')");
$cols = 'offering_id, subject_id, course_id, year_level, section, semester, school_year, schedule, room, status';
$offRow = fn(int $id) => array_map('strval', $db->query("SELECT $cols FROM subject_offerings WHERE offering_id=$id")->fetch_assoc());
$allOff = fn() => json_encode($db->query("SELECT $cols FROM subject_offerings ORDER BY offering_id")->fetch_all(MYSQLI_ASSOC));
$history = fn() => json_encode([$db->query('SELECT * FROM student_subject_enrollments ORDER BY enrollment_id')->fetch_all(), $db->query('SELECT * FROM subject_attendance ORDER BY attendance_id')->fetch_all()]);
$ot = $a->csrf('admin/add_offering.php?id=43');
$full = fn(int $id, array $change = []) => $change + ['csrf' => $ot] + array_diff_key($offRow($id), ['offering_id' => 1]);
$save = fn($id, array $body, ?Client $c = null) => ($c ?? $a)->post("admin/add_offering.php?id=$id", $body);
$had = $history();

$list = $a->get('admin/manage_offerings.php')['body'];
check('every offering, inactive ones too, has an Edit link', count(array_filter([40, 41, 42, 43, 44], fn($i) => str_contains($list, "add_offering.php?id=$i\""))) === 5);
$form = $a->get('admin/add_offering.php?id=43')['body'];
check('the edit form shows current values, all editable', str_contains($form, 'Edit offering') && str_contains($form, 'value="B"') && str_contains($form, 'value="Old room"')
    && preg_match('/value="2023-2024"\s+selected/', $form) && !str_contains($form, 'id="lockedNote"') && !preg_match('/<(select|input)[^>]*disabled/', $form));
$form = $a->get('admin/add_offering.php?id=40')['body'];
check('with enrollments, the six identity fields are disabled and explained', str_contains($form, 'id="lockedNote"') && preg_match_all('/<(?:select|input)[^>]*id="(?:subject_id|course_id|year_level|section|semester|school_year)"[^>]*disabled/', $form) === 6);

$new = ['subject_id' => '2', 'course_id' => '1', 'year_level' => '4', 'section' => 'C', 'semester' => 'Summer', 'school_year' => '2026-2027', 'schedule' => 'TTh 1-2', 'room' => 'Lab 2', 'status' => 'inactive'];
$r = $save(43, $full(43, $new));
check('with no enrollment every field can change, under the same id', $r['code'] === 302 && $offRow(43) == ['offering_id' => '43'] + $new, json_encode($offRow(43)));
check('an inactive offering stays listed and can be reactivated', str_contains($a->get('admin/manage_offerings.php')['body'], 'add_offering.php?id=43"') && $save(43, $full(43, ['status' => 'active']))['code'] === 302 && $offRow(43)['status'] === 'active');
check('saving an offering without changes is not a duplicate of itself', $save(43, $full(43))['code'] === 302);

$before = $allOff();
$twin = ['subject_id' => '2', 'course_id' => '5', 'year_level' => '1', 'section' => 'A', 'semester' => '1st', 'school_year' => '2026-2027'];   // offering 41
foreach (['the same class as another offering' => $twin, 'that class with the section in lower case' => ['section' => 'a'] + $twin] as $label => $change) {
    $r = $save(43, $full(43, $change));
    check("refuses $label", $r['code'] === 200 && str_contains($r['body'], 'already exists') && $allOff() === $before);
}
foreach ([
    'an unknown subject' => ['subject_id' => '999'], 'an unknown course' => ['course_id' => '999'], 'year 5' => ['year_level' => '5'],
    'a blank section' => ['section' => '   '], 'a long section' => ['section' => str_repeat('x', 11)], 'an unknown semester' => ['semester' => '3rd'],
    'a bad school year' => ['school_year' => '2026-2030'], 'an unknown status' => ['status' => 'deleted'],
    'a long schedule' => ['schedule' => str_repeat('s', 101)], 'a long room' => ['room' => str_repeat('r', 51)], 'a list as a value' => ['section' => ['x']],
] as $label => $change) {
    $r = $save(43, $full(43, $change));
    check("refuses $label", $r['code'] === 200 && str_contains($r['body'], 'id="formErrors"') && $allOff() === $before, (string)$r['code']);
}
foreach (['subject_id' => '3', 'course_id' => '1', 'year_level' => '2', 'section' => 'Z', 'semester' => '2nd', 'school_year' => '2025-2026'] as $field => $value) {
    $r = $save(40, $full(40, [$field => $value, 'room' => 'Sneaky']));
    check("an enrolled offering refuses a new $field, saving nothing", $r['code'] === 200 && str_contains($r['body'], 'cannot be changed') && $allOff() === $before);
}
$r = $save(44, $full(44, ['section' => 'Z']));
check('even a dropped enrollment locks the class', str_contains($r['body'], 'cannot be changed') && $allOff() === $before);

$was = $offRow(40);
$r = $save(40, ['csrf' => $ot, 'schedule' => 'Fri 3-5', 'room' => 'Hall', 'status' => 'inactive']);   // what a browser sends with fields disabled
check('an enrolled offering accepts schedule, room and status', $r['code'] === 302 && $offRow(40) == ['schedule' => 'Fri 3-5', 'room' => 'Hall', 'status' => 'inactive'] + $was, json_encode($offRow(40)));
check('and can be reactivated', $save(40, $full(40, ['status' => 'active']))['code'] === 302 && $offRow(40)['status'] === 'active');
check('enrollments and attendance are untouched by any edit', $history() === $had);

$before = $allOff();
foreach ([
    'without a CSRF token' => fn() => $save(43, ['csrf' => ''] + $full(43, ['room' => 'X'])),
    'by a student' => fn() => $save(43, $full(43, ['room' => 'X']), $stuF),
    'by someone signed out' => fn() => $save(43, $full(43, ['room' => 'X']), new Client),
    'of an unknown offering' => fn() => $save(9999, $full(43, ['room' => 'X'])),
    'of a non-number id' => fn() => $save('abc', $full(43, ['room' => 'X'])),
] as $label => $try) {
    $r = $try();
    check("editing $label changes nothing", in_array($r['code'], [302, 403], true) && $allOff() === $before, (string)$r['code']);
}
check('an unknown offering goes back to the list', str_contains($a->get('admin/add_offering.php?id=9999')['loc'], 'manage_offerings.php'));

$add = ['csrf' => $ot, 'subject_id' => '1', 'course_id' => '5', 'year_level' => '4', 'section' => 'D', 'semester' => '1st', 'school_year' => '2026-2027', 'schedule' => '', 'room' => '', 'status' => 'active'];
$n = $count('SELECT COUNT(*) FROM subject_offerings');
check('adding an offering still works', $a->post('admin/add_offering.php', $add)['code'] === 302 && $count('SELECT COUNT(*) FROM subject_offerings') === $n + 1);
check('adding it twice is still refused', str_contains($a->post('admin/add_offering.php', $add)['body'], 'already exists') && $count('SELECT COUNT(*) FROM subject_offerings') === $n + 1);
$a->post('admin/manage_offerings.php', ['csrf' => $ot, 'delete_id' => 40]);
check('an offering with enrollments still cannot be deleted', $count('SELECT COUNT(*) FROM subject_offerings WHERE offering_id=40') === 1 && $history() === $had);

// An unfinished attendance session keeps its offering Active, because only an active offering can be closed.
$leave = fn(string $status) => $save(40, ['csrf' => $ot, 'schedule' => 'Changed', 'room' => 'Changed', 'status' => $status]);
foreach (['open', 'paused'] as $unfinished) {
    $q("REPLACE INTO attendance_sessions (offering_id, date, status) VALUES (40,'2026-04-01','$unfinished')");
    $before = $allOff();
    foreach (['inactive', 'completed'] as $to) {
        $r = $leave($to);
        check("cannot set an offering $to while attendance is $unfinished, and nothing is saved", $r['code'] === 200 && str_contains($r['body'], 'id="formErrors"')
            && str_contains($r['body'], 'First close the attendance for Apr 1, 2026') && $allOff() === $before, (string)$r['code']);
    }
    check("schedule and room can still change while attendance is $unfinished", $leave('active')['code'] === 302 && $offRow(40)['room'] === 'Changed' && $offRow(40)['status'] === 'active');
    $save(40, $full(40, ['schedule' => 'Fri 3-5', 'room' => 'Hall']));
}
$a->post('admin/attendance_session.php', ['csrf' => $ot, 'action' => 'close', 'offering_id' => 40, 'date' => '2026-04-01']);
check('once closed, the offering can be set inactive', $stateOf('2026-04-01') === 'closed' && $leave('inactive')['code'] === 302 && $offRow(40)['status'] === 'inactive');
check('and completed after that', $leave('completed')['code'] === 302 && $offRow(40)['status'] === 'completed');
$leave('active');

// Open and deactivate at the same moment, in both orders.
$r = $race(function (mysqli $o) {
    $o->query("SELECT 1 FROM subject_offerings WHERE offering_id=40 AND status='active' LOCK IN SHARE MODE");
    $o->query("INSERT INTO attendance_sessions (offering_id, date) VALUES (40,'2026-04-02')");
}, 'admin/add_offering.php?id=40', ['csrf' => $ot, 'schedule' => '', 'room' => '', 'status' => 'inactive']);
check('deactivating waits for attendance being opened, then is refused', $r['waited'] && str_contains($r['body'], 'First close the attendance for Apr 2, 2026') && $offRow(40)['status'] === 'active' && $stateOf('2026-04-02') === 'open', (string)$r['code']);
$q("DELETE FROM attendance_sessions WHERE offering_id=40 AND date='2026-04-02'");
$r = $race(function (mysqli $o) {
    $o->query("UPDATE subject_offerings SET status='inactive' WHERE offering_id=40");
}, 'admin/attendance_session.php', ['csrf' => $ot, 'action' => 'open', 'offering_id' => 40, 'date' => '2026-04-03']);
check('opening waits for a deactivation being saved, then creates no session', $r['waited'] && $offRow(40)['status'] === 'inactive' && $stateOf('2026-04-03') === null, (string)$stateOf('2026-04-03'));
$leave('active');
check('enrollments are unchanged by all of this', $count('SELECT COUNT(*) FROM student_subject_enrollments WHERE offering_id=40') === 8);

section('Server log');
$logTxt = (string)@file_get_contents($log);
$bad = array_filter(explode("
", $logTxt), fn($l) => preg_match('/PHP (Warning|Notice|Deprecated|Fatal error|Parse error)|Uncaught/', $l));
$badLines = array_filter(explode("\n", $logTxt), fn($l) => preg_match('/PHP (Warning|Notice|Deprecated|Fatal error|Parse error)|Uncaught/', $l));
check('no PHP warnings/notices/fatals during the run', !$badLines, implode(' | ', array_slice($badLines, 0, 5)));
} finally {
    proc_terminate($proc);
    if (!empty($created)) $srv->query('DROP DATABASE IF EXISTS `' . DB . '`');   // only the database this run created
    foreach (glob("$uploads/*") ?: [] as $f) @unlink($f);
    @rmdir($uploads);
    @unlink($log);
}
echo "\nResult: $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
