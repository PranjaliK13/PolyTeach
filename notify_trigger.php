<?php
session_start();
header('Content-Type: application/json');

if (!isset($_SESSION['student_id'])) {
    echo json_encode(['ok' => false, 'error' => 'not logged in']);
    exit;
}

require_once "../config.php";
require_once "../teacher/notify_helper.php";

$student_id   = (int)$_SESSION['student_id'];
$student_name = $_SESSION['student_name'] ?? 'A student';
$action       = $_POST['action']     ?? '';
$teacher_id   = (int)($_POST['teacher_id'] ?? 0);

if ($teacher_id <= 0 || !in_array($action, ['subscribe', 'unsubscribe'])) {
    echo json_encode(['ok' => false, 'error' => 'invalid params']);
    exit;
}

if ($action === 'subscribe') {
    triggerNewSubscribe($conn, $teacher_id, $student_name);
}
// unsubscribe — no notification sent (triggerUnsubscribe is a no-op placeholder)

echo json_encode(['ok' => true]);