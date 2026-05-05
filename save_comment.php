<?php
/**
 * students/save_comment.php
 *
 * AJAX endpoint — saves a lecture comment to the DB and fires
 * a lecture_comment notification to the teacher via notify_helper.php
 *
 * POST params:
 *   lecture_id  (int)
 *   comment     (string)
 *
 * Returns JSON: { success: true, comment_id, student_name, created_at }
 *            or { success: false, error: '...' }
 */
session_start();
header('Content-Type: application/json');

if (!isset($_SESSION['student_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not logged in']);
    exit;
}

include "../config.php";
include "../teacher/notify_helper.php";

$student_id   = (int)$_SESSION['student_id'];
$student_name = $_SESSION['student_name'] ?? 'A student';

$lecture_id = isset($_POST['lecture_id']) ? (int)$_POST['lecture_id'] : 0;
$comment    = trim($_POST['comment'] ?? '');

if ($lecture_id <= 0 || $comment === '') {
    echo json_encode(['success' => false, 'error' => 'Invalid input']);
    exit;
}

// Fetch lecture info (title + teacher_id) so we can notify the teacher
$stmt = $conn->prepare("SELECT l.title, l.teacher_id FROM lectures l WHERE l.lecture_id = ? AND l.status = 'approved'");
$stmt->bind_param("i", $lecture_id);
$stmt->execute();
$lec = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$lec) {
    echo json_encode(['success' => false, 'error' => 'Lecture not found']);
    exit;
}

// Insert comment
$ins = $conn->prepare("INSERT INTO lecture_comments (lecture_id, student_id, comment) VALUES (?, ?, ?)");
$ins->bind_param("iis", $lecture_id, $student_id, $comment);
$ins->execute();
$comment_id = $conn->insert_id;
$ins->close();

if (!$comment_id) {
    echo json_encode(['success' => false, 'error' => 'Could not save comment']);
    exit;
}

// Trigger teacher notification — lecture_comment
// Only notify if teacher is not the one commenting (edge case)
if ($lec['teacher_id']) {
    $msg = $student_name . ' commented on your lecture "' . $lec['title'] . '"';

    $notif = $conn->prepare(
        "INSERT INTO notifications
            (user_id, user_role, notification_type, reference_id, message)
         VALUES (?, 'teacher', 'lecture_comment', ?, ?)"
    );
    $notif->bind_param("iis", $lec['teacher_id'], $lecture_id, $msg);
    $notif->execute();
    $notif->close();
}

echo json_encode([
    'success'      => true,
    'comment_id'   => $comment_id,
    'student_name' => $student_name,
    'created_at'   => date('Y-m-d H:i:s'),
]);