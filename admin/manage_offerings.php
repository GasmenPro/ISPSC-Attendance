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

// Handle Delete (POST + CSRF; refused while it would cascade away enrollments/attendance)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_id'])) {
    require_csrf();
    $id = (int)$_POST['delete_id'];
    $g = $conn->prepare("SELECT COUNT(*) FROM student_subject_enrollments WHERE offering_id = ?");
    $g->bind_param("i", $id);
    $g->execute();
    if ($g->get_result()->fetch_row()[0] > 0) {
        $_SESSION['error'] = "This offering has enrollments and attendance history, so it was not deleted. Set it to inactive instead.";
    } else {
        $d = $conn->prepare("DELETE FROM subject_offerings WHERE offering_id = ?");
        $d->bind_param("i", $id);
        $d->execute();
        $_SESSION['success'] = "Deleted successfully!";
    }
    header("Location: " . basename(__FILE__));
    exit();
}

// Fetch all offerings with details
$query = "
    SELECT 
        so.offering_id,
        s.subject_code,
        s.subject_name,
        c.course_code,
        c.course_name,
        so.year_level,
        so.section,
        so.semester,
        so.school_year,
        so.schedule,
        so.room,
        so.status,
        COUNT(DISTINCT sse.student_id) as enrolled_count
    FROM subject_offerings so
    INNER JOIN subjects s ON so.subject_id = s.subject_id
    INNER JOIN courses c ON so.course_id = c.course_id
    LEFT JOIN student_subject_enrollments sse ON so.offering_id = sse.offering_id AND sse.status = 'enrolled'
    GROUP BY so.offering_id
    ORDER BY s.subject_code, c.course_code, so.year_level, so.section
";

$result = $conn->query($query);
$offerings = [];
while ($row = $result->fetch_assoc()) {
    $offerings[] = $row;
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php include __DIR__ . '/../includes/ui_assets.php'; ?>
    <title>Offerings | ISPSC Attendance</title>
</head>
<body>
<?php include 'includes/navbar.php'; include 'includes/sidebar.php'; ?>

<main id="mainContent">
<div class="page">
    <div class="page-head">
        <div class="page-head-main">
            <h1 class="page-title">Subject offerings</h1>
            <p class="page-sub">A class is a subject offered to one course, year and section. Enroll students here, then take attendance.</p>
        </div>
        <div class="page-actions">
            <a href="add_offering.php" class="btn btn-primary"><i class="fas fa-plus" aria-hidden="true"></i> Add offering</a>
        </div>
    </div>

    <?php echo flash_html(); ?>

    <section class="panel" aria-labelledby="h-off">
        <div class="panel-head">
            <h2 class="panel-title" id="h-off">All offerings <span class="chip"><?php echo count($offerings); ?></span></h2>
            <?php if ($offerings): ?>
            <div style="flex:1 1 260px;max-width:380px">
                <label for="offFilter" class="visually-hidden">Filter offerings</label>
                <input type="search" id="offFilter" class="form-control" placeholder="Filter offerings" data-filter-table="#offeringsTable" data-filter-status="offStatus" data-filter-empty="offNone">
            </div>
            <?php endif; ?>
        </div>
        <?php if (!$offerings): ?>
            <div class="empty">
                <i class="fas fa-clipboard-list" aria-hidden="true"></i>
                <h3>No offerings yet</h3>
                <p>Pick a subject and the course, year and section that takes it.</p>
                <a href="add_offering.php" class="btn btn-primary btn-sm"><i class="fas fa-plus" aria-hidden="true"></i> Add first offering</a>
            </div>
        <?php else: ?>
            <p id="offStatus" class="visually-hidden" role="status" aria-live="polite"></p>
            <div class="table-wrap" tabindex="0" role="region" aria-label="Offerings (scrolls sideways on small screens)">
                <table class="data-table" id="offeringsTable" data-enhance data-page-size="10">
                    <thead><tr>
                        <th scope="col" data-sort="text">Subject</th><th scope="col" data-sort="text">Class</th><th scope="col" data-sort="text">Term</th>
                        <th scope="col" class="num" data-sort="num">Enrolled</th><th scope="col" data-sort="text">Status</th><th scope="col" class="actions"><span class="visually-hidden">Actions</span></th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($offerings as $o): ?>
                        <tr>
                            <td class="wrap"><div class="person-name"><?php echo h($o['subject_code']); ?></div><div class="person-sub"><?php echo h($o['subject_name']); ?></div></td>
                            <td class="wrap" data-sort="<?php echo h($o['course_code'] . ' ' . $o['year_level'] . ' ' . $o['section']); ?>"><div class="person-name"><?php echo h($o['course_code']); ?> · Year <?php echo (int)$o['year_level']; ?> · Section <?php echo h($o['section']); ?></div>
                                <?php if ($o['schedule'] || $o['room']): ?><div class="person-sub"><?php echo h(trim(($o['schedule'] ?? '') . ($o['schedule'] && $o['room'] ? ' · ' : '') . ($o['room'] ?? ''))); ?></div><?php endif; ?></td>
                            <td data-sort="<?php echo h($o['school_year'] . ' ' . $o['semester']); ?>"><?php echo h($o['semester']); ?> sem · <?php echo h($o['school_year']); ?></td>
                            <td class="num"><?php echo (int)$o['enrolled_count']; ?></td>
                            <td><span class="status status-<?php echo h($o['status']); ?>"><?php echo h(ucfirst($o['status'])); ?></span></td>
                            <td class="actions">
                                <a href="add_offering.php?id=<?php echo (int)$o['offering_id']; ?>" class="btn btn-outline-secondary btn-sm"><i class="fas fa-pen" aria-hidden="true"></i> Edit<span class="visually-hidden"> <?php echo h($o['subject_code'] . ' ' . $o['course_code'] . ' ' . $o['year_level'] . '-' . $o['section']); ?></span></a>
                                <a href="enroll_student.php?offering_id=<?php echo (int)$o['offering_id']; ?>" class="btn btn-outline-primary btn-sm"><i class="fas fa-user-plus" aria-hidden="true"></i> Enroll<span class="visually-hidden"> students in <?php echo h($o['subject_code'] . ' ' . $o['course_code'] . ' ' . $o['year_level'] . '-' . $o['section']); ?></span></a>
                                <form method="post" class="d-inline" data-confirm="Delete the <?php echo h($o['subject_code']); ?> offering for <?php echo h($o['course_code'] . ' ' . $o['year_level'] . '-' . $o['section']); ?>? Offerings that already have enrollments or attendance cannot be deleted." data-confirm-label="Delete offering">
                                    <?php echo csrf_field(); ?>
                                    <input type="hidden" name="delete_id" value="<?php echo (int)$o['offering_id']; ?>">
                                    <button type="submit" class="btn btn-outline-danger btn-sm"><i class="fas fa-trash" aria-hidden="true"></i> Delete<span class="visually-hidden"> <?php echo h($o['subject_code']); ?> offering</span></button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div id="offNone" class="empty" hidden><h3>No offerings match that filter</h3></div>
        <?php endif; ?>
    </section>
</div>
</main>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="<?php echo h(APP_BASE); ?>/assets/js/ui.js"></script>
</body>
</html>
