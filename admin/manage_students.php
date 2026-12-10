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

// Fetch all unique course-year-section combinations with student counts
$query = "
    SELECT 
        c.course_id,
        c.course_code,
        c.course_name,
        s.year_level,
        s.section,
        COUNT(s.student_id) as student_count
    FROM students s
    INNER JOIN courses c ON s.course_id = c.course_id
    WHERE s.deleted_at IS NULL
    GROUP BY c.course_id, c.course_code, c.course_name, s.year_level, s.section
    ORDER BY c.course_code, s.year_level, s.section
";

$result = $conn->query($query);
$sections = [];

while ($row = $result->fetch_assoc()) {
    $sections[] = $row;
}

// Get total students count
$total_query = "SELECT COUNT(*) as total FROM students WHERE deleted_at IS NULL";
$total_result = $conn->query($total_query);
$total_students = $total_result->fetch_assoc()['total'];

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php include __DIR__ . '/../includes/ui_assets.php'; ?>
    <title>Students | ISPSC Attendance</title>
</head>
<body>
<?php include 'includes/navbar.php'; include 'includes/sidebar.php'; ?>

<main id="mainContent">
<div class="page">
    <div class="page-head">
        <div class="page-head-main">
            <h1 class="page-title">Students</h1>
            <p class="page-sub">Pick a course, year and section to see its students.</p>
        </div>
        <div class="page-actions">
            <a href="add_student.php" class="btn btn-primary"><i class="fas fa-plus" aria-hidden="true"></i> Add student</a>
            <a href="import_students.php" class="btn btn-outline-secondary"><i class="fas fa-file-csv" aria-hidden="true"></i> Import CSV</a>
        </div>
    </div>

    <?php echo flash_html(); ?>

    <div class="stat-grid">
        <div class="stat"><div class="stat-value"><?php echo count($sections); ?></div><div class="stat-label">Sections</div></div>
        <div class="stat"><div class="stat-value"><?php echo (int)$total_students; ?></div><div class="stat-label">Students</div></div>
        <div class="stat"><div class="stat-value"><?php echo count($sections) ? round($total_students / count($sections), 1) : 0; ?></div><div class="stat-label">Average per section</div></div>
    </div>

    <?php if (!$sections): ?>
        <div class="panel"><div class="empty">
            <i class="fas fa-user-graduate" aria-hidden="true"></i>
            <h2>No students yet</h2>
            <p>Add a student one at a time, or import a CSV file to enroll a whole class at once.</p>
            <a href="add_student.php" class="btn btn-primary"><i class="fas fa-plus" aria-hidden="true"></i> Add first student</a>
            <a href="import_students.php" class="btn btn-outline-secondary"><i class="fas fa-file-csv" aria-hidden="true"></i> Import CSV</a>
        </div></div>
    <?php else: ?>
        <div class="card-grid">
            <?php foreach ($sections as $s): ?>
                <article class="item">
                    <h2 class="item-code"><?php echo h($s['course_code']); ?> · Year <?php echo (int)$s['year_level']; ?> · Section <?php echo h($s['section']); ?></h2>
                    <div class="item-name"><?php echo h($s['course_name']); ?></div>
                    <ul class="item-meta">
                        <li><i class="fas fa-user" aria-hidden="true"></i><span><?php echo (int)$s['student_count']; ?> student<?php echo $s['student_count'] == 1 ? '' : 's'; ?></span></li>
                    </ul>
                    <div class="item-actions">
                        <a class="btn btn-outline-primary btn-sm" href="view_students.php?<?php echo h(http_build_query(['course_id' => $s['course_id'], 'course_code' => $s['course_code'], 'year_level' => $s['year_level'], 'section' => $s['section']])); ?>">
                            <i class="fas fa-eye" aria-hidden="true"></i> View students<span class="visually-hidden"> in <?php echo h($s['course_code']); ?> year <?php echo (int)$s['year_level']; ?> section <?php echo h($s['section']); ?></span>
                        </a>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>
</main>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
