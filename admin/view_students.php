<?php
require_once __DIR__ . '/../config/auth.php';
require_role('admin');

// Check if user is logged in as admin
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    header("Location: ../index.php");
    exit();
}

require_once '../config/db.php';

// Get parameters
$course_id = isset($_GET['course_id']) ? intval($_GET['course_id']) : 0;
$course_code = isset($_GET['course_code']) ? $_GET['course_code'] : '';
$year_level = isset($_GET['year_level']) ? intval($_GET['year_level']) : 0;
$section = isset($_GET['section']) ? $_GET['section'] : '';

// Validate parameters
if (!$course_id || !$year_level || !$section) {
    header("Location: manage_students.php");
    exit();
}

// Get course info
$course_query = "SELECT course_id, course_code, course_name FROM courses WHERE course_id = ?";
$course_stmt = $conn->prepare($course_query);
$course_stmt->bind_param("i", $course_id);
$course_stmt->execute();
$course_result = $course_stmt->get_result();
$course_data = $course_result->fetch_assoc();
$course_stmt->close();

if (!$course_data) {
    header("Location: manage_students.php");
    exit();
}

// Get search parameter
$search = isset($_GET['search']) ? $_GET['search'] : '';

// Build query for students
$query = "SELECT 
    s.student_id,
    s.student_number,
    s.first_name,
    s.middle_name,
    s.last_name,
    s.email,
    s.status,
    s.profile_picture,
    s.created_at,
    s.last_login,
    c.course_code,
    c.course_name
FROM students s
INNER JOIN courses c ON s.course_id = c.course_id
WHERE s.course_id = ?
AND s.year_level = ?
AND s.section = ?
AND s.deleted_at IS NULL";

$params = [$course_id, $year_level, $section];
$types = "iis";

// Add search condition
if (!empty($search)) {
    $search_term = "%$search%";
    $query .= " AND (s.first_name LIKE ? OR s.last_name LIKE ? OR s.student_number LIKE ? OR s.email LIKE ?)";
    $params[] = $search_term;
    $params[] = $search_term;
    $params[] = $search_term;
    $params[] = $search_term;
    $types .= "ssss";
}

$query .= " ORDER BY s.student_id";   // roster order: as imported/added, never by editable fields

$stmt = $conn->prepare($query);
$stmt->bind_param($types, ...$params);
$stmt->execute();
$result = $stmt->get_result();

$students = [];
while ($row = $result->fetch_assoc()) {
    $students[] = $row;
}
$stmt->close();

// Section title for breadcrumb
$section_title = $course_data['course_code'] . ' ' . $year_level . '-' . $section;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php include __DIR__ . '/../includes/ui_assets.php'; ?>
    <title><?php echo h($section_title); ?> students | ISPSC Attendance</title>
</head>
<body>
<?php include 'includes/navbar.php'; include 'includes/sidebar.php';
$n_active = count(array_filter($students, fn($s) => $s['status'] === 'active'));
$add_qs = http_build_query(['course_id' => $course_id, 'year_level' => $year_level, 'section' => $section]);
?>

<main id="mainContent">
<div class="page">
    <div class="page-head">
        <div class="page-head-main">
            <ol class="crumbs"><li><a href="manage_students.php">Students</a></li><li aria-current="page"><?php echo h($section_title); ?></li></ol>
            <h1 class="page-title"><?php echo h($section_title); ?></h1>
            <p class="page-sub"><?php echo h($course_data['course_name']); ?> · Year <?php echo (int)$year_level; ?> · Section <?php echo h($section); ?></p>
        </div>
        <div class="page-actions">
            <a href="add_student.php?<?php echo h($add_qs); ?>" class="btn btn-primary"><i class="fas fa-plus" aria-hidden="true"></i> Add student</a>
            <a href="manage_students.php" class="btn btn-outline-secondary"><i class="fas fa-arrow-left" aria-hidden="true"></i> All sections</a>
        </div>
    </div>

    <?php echo flash_html(); ?>

    <div class="stat-grid">
        <div class="stat"><div class="stat-value"><?php echo count($students); ?></div><div class="stat-label"><?php echo $search !== '' ? 'Matching students' : 'Students'; ?></div></div>
        <div class="stat is-ok"><div class="stat-value"><?php echo $n_active; ?></div><div class="stat-label">Active</div></div>
        <div class="stat"><div class="stat-value"><?php echo count($students) - $n_active; ?></div><div class="stat-label">Inactive</div></div>
    </div>

    <section class="panel" aria-labelledby="h-list">
        <div class="panel-head">
            <div><h2 class="panel-title" id="h-list">Student list</h2><p class="help mb-0">In the order they were imported or added.</p></div>
            <form method="get" class="d-flex gap-2" role="search" style="flex:1 1 280px;max-width:420px">
                <input type="hidden" name="course_id" value="<?php echo (int)$course_id; ?>">
                <input type="hidden" name="course_code" value="<?php echo h($course_code); ?>">
                <input type="hidden" name="year_level" value="<?php echo (int)$year_level; ?>">
                <input type="hidden" name="section" value="<?php echo h($section); ?>">
                <label for="search" class="visually-hidden">Search by name, student number or email</label>
                <input type="search" id="search" name="search" class="form-control" placeholder="Search name, number or email" value="<?php echo h($search); ?>">
                <button class="btn btn-primary" type="submit"><i class="fas fa-search" aria-hidden="true"></i><span class="visually-hidden">Search</span></button>
            </form>
        </div>
        <?php if (!$students): ?>
            <div class="empty">
                <i class="fas fa-user-slash" aria-hidden="true"></i>
                <?php if ($search !== ''): ?>
                    <h3>No students match “<?php echo h($search); ?>”</h3>
                    <p>Check the spelling or clear the search to see everyone in this section.</p>
                    <a class="btn btn-outline-secondary btn-sm" href="view_students.php?<?php echo h(http_build_query(['course_id' => $course_id, 'course_code' => $course_code, 'year_level' => $year_level, 'section' => $section])); ?>">Clear search</a>
                <?php else: ?>
                    <h3>This section has no students yet</h3>
                    <p>Add a student, or import a CSV file for the whole class.</p>
                    <a class="btn btn-primary btn-sm" href="add_student.php?<?php echo h($add_qs); ?>"><i class="fas fa-plus" aria-hidden="true"></i> Add student</a>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <div class="table-wrap" tabindex="0" role="region" aria-label="Students in <?php echo h($section_title); ?> (scrolls sideways on small screens)">
                <table class="data-table" id="studentsTable" data-enhance data-page-size="10">
                    <thead>
                        <tr><th scope="col" data-sort="text">Student</th><th scope="col" data-sort="text">Student number</th><th scope="col" data-sort="text">Email</th><th scope="col" data-sort="text">Status</th><th scope="col" class="actions"><span class="visually-hidden">Actions</span></th></tr>
                    </thead>
                    <tbody>
                    <?php foreach ($students as $st):
                        $full = trim($st['first_name'] . ' ' . ($st['middle_name'] ? mb_substr($st['middle_name'], 0, 1) . '. ' : '') . $st['last_name']); ?>
                        <tr>
                            <td data-sort="<?php echo h($st['last_name'] . ' ' . $st['first_name']); ?>"><div class="person"><?php echo avatar($st['profile_picture'], $full, 40); ?><a class="person-name" href="edit_student.php?id=<?php echo (int)$st['student_id']; ?>"><?php echo h($full); ?></a></div></td>
                            <td><?php echo h($st['student_number']); ?></td>
                            <td class="wrap"><?php echo h($st['email']); ?></td>
                            <td><span class="status status-<?php echo h($st['status']); ?>"><?php echo h(ucfirst($st['status'])); ?></span></td>
                            <td class="actions"><a class="btn btn-outline-secondary btn-sm" href="edit_student.php?id=<?php echo (int)$st['student_id']; ?>"><i class="fas fa-pen" aria-hidden="true"></i> Edit<span class="visually-hidden"> <?php echo h($full); ?></span></a></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>
</div>
</main>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="<?php echo h(APP_BASE); ?>/assets/js/ui.js"></script>
</body>
</html>
