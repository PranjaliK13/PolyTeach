<?php
session_start();
if (!isset($_SESSION['teacher_id'])) {
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}
require_once "../config.php";

$teacher_id = (int)$_SESSION['teacher_id'];

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: teacher_notifications.php");
    exit;
}

$student_id   = isset($_POST['student_id'])   ? (int)$_POST['student_id']              : 0;
$msg_type     = isset($_POST['message_type']) ? trim($_POST['message_type'])            : 'general';
$title        = isset($_POST['title'])        ? trim($_POST['title'])                   : '';
$body         = isset($_POST['body'])         ? trim($_POST['body'])                    : '';
$send_to_all  = isset($_POST['send_to_all'])  ? (bool)$_POST['send_to_all']            : false;

$valid_types = ['progress','announcement','warning','encouragement','general'];
if (!in_array($msg_type, $valid_types)) $msg_type = 'general';

if (empty($title) || empty($body)) {
    $_SESSION['msg_error'] = 'Title and message body are required.';
    header("Location: teacher_notifications.php");
    exit;
}

// Collect target student IDs
$targets = [];

if ($send_to_all) {
    // All students subscribed to this teacher
    $stmt = $conn->prepare("SELECT student_id FROM teacher_subscriptions WHERE teacher_id = ?");
    $stmt->bind_param("i", $teacher_id);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) $targets[] = (int)$row['student_id'];
} elseif ($student_id > 0) {
    // Verify student is subscribed to this teacher
    $stmt = $conn->prepare("SELECT 1 FROM teacher_subscriptions WHERE teacher_id=? AND student_id=?");
    $stmt->bind_param("ii", $teacher_id, $student_id);
    $stmt->execute();
    if ($stmt->get_result()->num_rows > 0) {
        $targets[] = $student_id;
    }
}

if (empty($targets)) {
    $_SESSION['msg_error'] = 'No valid student recipients found.';
    header("Location: teacher_notifications.php");
    exit;
}

$sent = 0;
foreach ($targets as $sid) {
    // Insert into teacher_messages
    $stmt = $conn->prepare(
        "INSERT INTO teacher_messages (teacher_id, student_id, message_type, title, body)
         VALUES (?, ?, ?, ?, ?)"
    );
    $stmt->bind_param("iisss", $teacher_id, $sid, $msg_type, $title, $body);
    $stmt->execute();
    $msg_id = $conn->insert_id;

    // Insert into notifications table so student sees it in notifications.php
    $notif_msg = $title . ': ' . mb_substr($body, 0, 120) . (mb_strlen($body) > 120 ? '…' : '');
    $stmt2 = $conn->prepare(
        "INSERT INTO notifications (user_id, user_role, notification_type, reference_id, message, is_read)
         VALUES (?, 'student', 'teacher_message', ?, ?, 0)"
    );
    $stmt2->bind_param("iis", $sid, $msg_id, $notif_msg);
    $stmt2->execute();

    $sent++;
}

$_SESSION['msg_success'] = "Message sent to $sent student" . ($sent > 1 ? 's' : '') . " successfully!";
header("Location: teacher_notifications.php");
exit;