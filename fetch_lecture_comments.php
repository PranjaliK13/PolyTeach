<?php
/**
 * teacher/fetch_lecture_comments.php
 *
 * Returns lecture comments for a given lecture_id to the logged-in teacher.
 *
 * GET params:
 *   lecture_id (int)
 *
 * JSON:
 *   { success: true, lecture_title: string, comments: [{ student_name, comment, created_at }] }
 *   { success: false, error: string }
 */
session_start();
header('Content-Type: application/json');

if (!isset($_SESSION['teacher_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not logged in']);
    exit;
}

$teacher_id = (int)$_SESSION['teacher_id'];
$lecture_id = isset($_GET['lecture_id']) ? (int)$_GET['lecture_id'] : 0;

if ($lecture_id <= 0) {
    echo json_encode(['success' => false, 'error' => 'Invalid lecture id']);
    exit;
}

include "../config.php";

// Verify the lecture belongs to this teacher
$stmt = $conn->prepare("SELECT title FROM lectures WHERE lecture_id=? AND teacher_id=? LIMIT 1");
$stmt->bind_param("ii", $lecture_id, $teacher_id);
$stmt->execute();
$lec = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$lec) {
    echo json_encode(['success' => false, 'error' => 'Lecture not found']);
    exit;
}

$title = $lec['title'] ?? 'Lecture';

// Fetch comments (latest first)
$cstmt = $conn->prepare(
    "SELECT s.full_name AS student_name, lc.comment, lc.created_at
     FROM lecture_comments lc
     JOIN students s ON s.student_id = lc.student_id
     WHERE lc.lecture_id = ?
     ORDER BY lc.created_at DESC
     LIMIT 50"
);
$cstmt->bind_param("i", $lecture_id);
$cstmt->execute();
$comments = $cstmt->get_result()->fetch_all(MYSQLI_ASSOC);
$cstmt->close();

echo json_encode([
    'success' => true,
    'lecture_title' => $title,
    'comments' => $comments,
]);

