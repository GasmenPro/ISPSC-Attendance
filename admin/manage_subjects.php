<?php
require_once __DIR__ . '/../config/auth.php';
require_role('admin');

// Check if user is logged in as admin
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    header("Location: ../index.php");
    exit();
}

require_once '../config/db.php';

// Get admin info
$admin_name = $_SESSION['fullname'] ?? 'Admin';

// Handle Delete (POST + CSRF). Only a subject with no offerings can go: deleting an offering cascades away
// its enrollments and attendance, so a subject in use is kept and the reason is shown.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_id'])) {
    require_csrf();
    $id = filter_var($_POST['delete_id'], FILTER_VALIDATE_INT) ?: 0;
    // The check is part of the DELETE, so an offering added a moment ago still blocks it.
    $d = $conn->prepare("DELETE FROM subjects WHERE subject_id = ? AND NOT EXISTS (SELECT 1 FROM subject_offerings WHERE subject_id = ?)");
    $d->bind_param("ii", $id, $id);
    $d->execute();
    if ($d->affected_rows === 1) {
        $_SESSION['success'] = "Subject deleted.";
    } else {
        $g = $conn->prepare("SELECT s.subject_code, COUNT(DISTINCT so.offering_id) AS offerings, COUNT(DISTINCT sse.enrollment_id) AS enrollments, COUNT(sa.date) AS records
            FROM subjects s
            LEFT JOIN subject_offerings so ON so.subject_id = s.subject_id
            LEFT JOIN student_subject_enrollments sse ON sse.offering_id = so.offering_id
            LEFT JOIN subject_attendance sa ON sa.enrollment_id = sse.enrollment_id
            WHERE s.subject_id = ? GROUP BY s.subject_id");
        $g->bind_param("i", $id);
        $g->execute();
        $u = $g->get_result()->fetch_assoc();
        $_SESSION['error'] = $u
            ? "{$u['subject_code']} was not deleted because it is in use (offerings: {$u['offerings']}, enrollments: {$u['enrollments']}, attendance records: {$u['records']}). Deleting it would erase that history. You can still edit it."
            : "That subject was not found.";
    }
    header("Location: " . basename(__FILE__));
    exit();
}

// Fetch all subjects
$query = "SELECT s.*, (SELECT COUNT(*) FROM subject_offerings so WHERE so.subject_id = s.subject_id) AS offering_count FROM subjects s ORDER BY s.subject_code";
$result = $conn->query($query);
$subjects = [];
while ($row = $result->fetch_assoc()) {
    $subjects[] = $row;
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php include __DIR__ . '/../includes/ui_assets.php'; ?>
    <title>Subjects | ISPSC Attendance</title>
</head>
<body>
<?php include 'includes/navbar.php'; include 'includes/sidebar.php'; ?>

<main id="mainContent">
<div class="page">
    <div class="page-head">
        <div class="page-head-main">
            <h1 class="page-title">Subjects</h1>
            <p class="page-sub">The subject catalogue. To hold a class, add an offering for a course, year and section. Any subject can be edited; only a subject with no offerings can be deleted, so class and attendance history is never lost.</p>
        </div>
        <div class="page-actions">
            <a href="add_subject.php" class="btn btn-primary"><i class="fas fa-plus" aria-hidden="true"></i> Add subject</a>
            <a href="manage_offerings.php" class="btn btn-outline-secondary"><i class="fas fa-clipboard-list" aria-hidden="true"></i> Offerings</a>
        </div>
    </div>

    <?php echo flash_html(); ?>

    <section class="panel" aria-labelledby="h-subjects">
        <div class="panel-head">
            <h2 class="panel-title" id="h-subjects">All subjects <span class="chip"><?php echo count($subjects); ?></span></h2>
            <?php if ($subjects): ?>
            <div style="flex:1 1 260px;max-width:380px">
                <label for="subjFilter" class="visually-hidden">Filter subjects</label>
                <input type="search" id="subjFilter" class="form-control" placeholder="Filter subjects" data-filter-table="#subjectsTable" data-filter-status="subjStatus" data-filter-empty="subjNone">
            </div>
            <?php endif; ?>
        </div>
        <?php if (!$subjects): ?>
            <div class="empty">
                <i class="fas fa-book" aria-hidden="true"></i>
                <h3>No subjects yet</h3>
                <p>Add the subjects you teach, then create an offering for each class.</p>
                <a href="add_subject.php" class="btn btn-primary btn-sm"><i class="fas fa-plus" aria-hidden="true"></i> Add first subject</a>
            </div>
        <?php else: ?>
            <p id="subjStatus" class="visually-hidden" role="status" aria-live="polite"></p>
            <div class="table-wrap" tabindex="0" role="region" aria-label="Subjects (scrolls sideways on small screens)">
                <table class="data-table" id="subjectsTable" data-enhance data-page-size="10">
                    <thead><tr>
                        <th scope="col" data-sort="text">Code</th><th scope="col" data-sort="text">Subject</th><th scope="col">Description</th>
                        <th scope="col" class="num" data-sort="num">Units</th><th scope="col" data-sort="text">Offerings</th><th scope="col" class="actions"><span class="visually-hidden">Actions</span></th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($subjects as $s): ?>
                        <tr>
                            <th scope="row"><?php echo h($s['subject_code']); ?></th>
                            <td class="wrap"><?php echo h($s['subject_name']); ?></td>
                            <td class="wrap"><?php echo $s['description'] !== null && $s['description'] !== '' ? h($s['description']) : '<span class="help">—</span>'; ?></td>
                            <td class="num"><?php echo (int)$s['units']; ?></td>
                            <td><?php echo (int)$s['offering_count']; ?></td>
                            <td class="actions">
                                <a class="btn btn-outline-secondary btn-sm" href="add_subject.php?id=<?php echo (int)$s['subject_id']; ?>"><i class="fas fa-pen" aria-hidden="true"></i> Edit<span class="visually-hidden"> <?php echo h($s['subject_code']); ?></span></a>
                                <?php if ((int)$s['offering_count'] === 0): ?>
                                    <form method="post" class="d-inline" data-confirm="Delete subject <?php echo h($s['subject_code']); ?> — <?php echo h($s['subject_name']); ?>? This cannot be undone." data-confirm-label="Delete subject">
                                        <?php echo csrf_field(); ?>
                                        <input type="hidden" name="delete_id" value="<?php echo (int)$s['subject_id']; ?>">
                                        <button type="submit" class="btn btn-outline-danger btn-sm"><i class="fas fa-trash" aria-hidden="true"></i> Delete<span class="visually-hidden"> <?php echo h($s['subject_code']); ?></span></button>
                                    </form>
                                <?php else: ?>
                                    <span class="help" title="It has offerings, so its class and attendance history is kept.">Can&rsquo;t delete: in use<span class="visually-hidden"> by offerings</span></span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div id="subjNone" class="empty" hidden><h3>No subjects match that filter</h3></div>
        <?php endif; ?>
    </section>
</div>
</main>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="<?php echo h(APP_BASE); ?>/assets/js/ui.js"></script>
</body>
</html>
