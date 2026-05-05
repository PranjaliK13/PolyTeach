<?php
/**
 * teacher/fetch_notifications.php
 * Called every 10s via AJAX to return unread count + latest notification.
 * Returns JSON: { unread: N, latest: { title, body } | null }
 *
 * CHANGES FROM PREVIOUS:
 * - Added 'latest' key in JSON response so teacher_notifications.php JS
 *   can show browser push popup (same pattern as student side already does).
 * - No other logic changed.
 */
session_start();
header('Content-Type: application/json');

if (!isset($_SESSION['teacher_id'])) {
    echo json_encode(['unread' => 0, 'latest' => null]);
    exit;
}

require_once "../config.php";
$teacher_id = (int)$_SESSION['teacher_id'];

// ── Unread count ──────────────────────────────────────────
$stmt = $conn->prepare(
    "SELECT COUNT(*) AS c FROM notifications
     WHERE user_id = ? AND user_role = 'teacher' AND is_read = 0"
);
$stmt->bind_param("i", $teacher_id);
$stmt->execute();
$count = (int)$stmt->get_result()->fetch_assoc()['c'];
$stmt->close();

// ── Latest unread notification (for browser popup) ────────
$latest = null;
if ($count > 0) {
    $stmt2 = $conn->prepare(
        "SELECT notification_type, message, created_at
         FROM notifications
         WHERE user_id = ? AND user_role = 'teacher' AND is_read = 0
         ORDER BY created_at DESC LIMIT 1"
    );
    $stmt2->bind_param("i", $teacher_id);
    $stmt2->execute();
    $row = $stmt2->get_result()->fetch_assoc();
    $stmt2->close();

    if ($row) {
        // Build a human-readable title from notification_type
        $titles = [
            'new_subscribe'           => 'New Subscriber! 🎉',
            'new_rating'              => 'New Rating Received ⭐',
            'lecture_comment'         => 'New Comment on Lecture 💬',
            'material_comment'        => 'New Comment on Material 💬',
            'test_submitted'          => 'Student Submitted Test 📝',
            'pending_reviews'         => 'Pending Reviews ⚠️',
            'milestone_subscribers'   => 'Subscriber Milestone 🏆',
            'milestone_views'         => 'Views Milestone 🔥',
            'milestone_test_attempts' => 'Test Milestone 📊',
            'material_new'            => 'Material Uploaded ✅',
            'lecture_new'             => 'Lecture Uploaded ✅',
            'general'                 => 'Notification 🔔',
        ];
        $latest = [
            'title' => $titles[$row['notification_type']] ?? 'Notification 🔔',
            'body'  => $row['message'],
        ];
    }
}

echo json_encode(['unread' => $count, 'latest' => $latest]);