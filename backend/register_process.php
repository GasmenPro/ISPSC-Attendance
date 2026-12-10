<?php
require_once __DIR__ . '/../config/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header("Location: ../register.php"); exit(); }

// A problem sends the person back to the form with a message and what they typed (never the passwords).
function reg_fail(string $message): void {
    $_SESSION['reg_error'] = $message;
    $_SESSION['reg_old'] = array_diff_key($_POST, ['password' => 1, 'confirm_password' => 1]);
    header("Location: ../register.php");
    exit();
}

// Get form data
$student_number = trim($_POST['student_number'] ?? '');
$first_name     = trim($_POST['first_name'] ?? '');
$middle_name    = trim($_POST['middle_name'] ?? '') ?: null;
$last_name      = trim($_POST['last_name'] ?? '');
$email          = trim($_POST['email'] ?? '');
$password       = $_POST['password'] ?? '';
$confirm        = $_POST['confirm_password'] ?? '';
$course_id      = intval($_POST['course_id'] ?? 0);
$year_level     = intval($_POST['year_level'] ?? 0);
$section        = trim($_POST['section'] ?? '');

/* 0. Basic validation */
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) reg_fail("Please enter a valid email address.");
if (strlen($password) < 6) reg_fail("Password must be at least 6 characters.");
if ($year_level < 1 || $year_level > 4 || $student_number === '' || $first_name === '' || $last_name === '' || $section === '') reg_fail("Please fill in all required fields.");

/* 1. Check password match */
if ($password !== $confirm) {
    reg_fail("Passwords do not match");
}

/* 2. Check if student number already exists */
$check = $conn->prepare("SELECT student_id FROM students WHERE student_number = ?");
$check->bind_param("s", $student_number);
$check->execute();
$check->store_result();

if ($check->num_rows > 0) {
    reg_fail("Student number already registered. Please login instead.");
}
$check->close();

/* 3. Check if email is already used */
$email_check = $conn->prepare("SELECT student_id FROM students WHERE email = ?");
$email_check->bind_param("s", $email);
$email_check->execute();
$email_check->store_result();

if ($email_check->num_rows > 0) {
    reg_fail("Email already registered with another account.");
}
$email_check->close();

/* 4. Check if course exists */
$course_check = $conn->prepare("SELECT course_id FROM courses WHERE course_id = ?");
$course_check->bind_param("i", $course_id);
$course_check->execute();
$course_check->store_result();

if ($course_check->num_rows === 0) {
    reg_fail("Invalid course selected.");
}
$course_check->close();

/* 5. Profile picture (validated by content; stored under a random name) */
$profile_picture = save_profile_photo($_FILES['profile_picture'] ?? null, $photo_error);
if ($photo_error) reg_fail($photo_error);
$upload_dir = photo_dir();

/* 6. Hash password */
$hashed_password = password_hash($password, PASSWORD_DEFAULT);
$current_time = date('Y-m-d H:i:s');

/* 7. Insert new student record */
$stmt = $conn->prepare(
    "INSERT INTO students (
        student_number, 
        first_name, 
        middle_name, 
        last_name, 
        email, 
        password, 
        course_id, 
        year_level, 
        section, 
        profile_picture, 
        status, 
        created_at, 
        updated_at
    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'active', ?, ?)"
);

$stmt->bind_param(
    "ssssssisssss",
    $student_number,
    $first_name,
    $middle_name,
    $last_name,
    $email,
    $hashed_password,
    $course_id,
    $year_level,
    $section,
    $profile_picture,
    $current_time,
    $current_time
);

if ($stmt->execute()) {
    // Registration successful
    // Get the inserted user info
    $student_id = $conn->insert_id;
    $user_query = $conn->prepare(
        "SELECT student_id, CONCAT(first_name, ' ', last_name) as fullname, 
                course_id, year_level, section, profile_picture
         FROM students WHERE student_id = ?"
    );
    $user_query->bind_param("i", $student_id);
    $user_query->execute();
    $user_query->bind_result($user_id, $fullname, $course, $year, $sec, $pic);
    $user_query->fetch();
    $user_query->close();
    
    login_session('student', (int)$user_id);
    
    $_SESSION['success'] = 'Your account is ready. Welcome to ISPSC Attendance!';
    header('Location: ../student/dashboard.php');
    exit();
} else {
    // If database insert fails, delete uploaded file
    if ($profile_picture && file_exists($upload_dir . $profile_picture)) {
        unlink($upload_dir . $profile_picture);
    }
    reg_fail("We could not create your account. Please check your details and try again.");
}

$stmt->close();
$conn->close();
?>