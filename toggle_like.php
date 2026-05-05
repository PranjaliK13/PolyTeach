<?php
/**
 * students/toggle_like.php
 *
 * AJAX endpoint — toggles a like on a lecture.
 * Uses a `lecture_likes` table (CREATE TABLE below if it doesn't exist).
 * On a new like, fires a lecture_like notification to the teacher.
 *
 * POST params:
 *   lecture_id  (int)
 *
 * Returns JSON:
 *   { success: true, liked: true/false, like_count: N }
 *
 * ─── You must run this SQL ONCE if the table doesn't exist yet ─────────────
 *
 *   CREATE TABLE IF NOT EXISTS `lecture_likes` (
 *     `id`         int(11)   NOT NULL AUTO_INCREMENT,
 *     `lecture_id` int(11)   NOT NULL,
 *     `student_id` int(11)   NOT NULL,
 *     `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
 *     PRIMARY KEY (`id`),
 *     UNIQUE KEY `unique_like` (`lecture_id`, `student_id`)
 *   ) ENGINE=InnoDB DEFAULT CHARSET=utf8;
 *
 * ───────────────────────────────────────────────────────────────────────────
 */
session_start();
header('Content-Type: application/json');

if (!isset($_SESSION['student_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not logged in']);
    exit;
}

include "../config.php";

$student_id   = (int)$_SESSION['student_id'];
$student_name = $_SESSION['student_name'] ?? 'A student';

$lecture_id = isset($_POST['lecture_id']) ? (int)$_POST['lecture_id'] : 0;

if ($lecture_id <= 0) {
    echo json_encode(['success' => false, 'error' => 'Invalid lecture_id']);
    exit;
}

// Auto-create the table if it doesn't exist yet (safe to call every time)
$conn->query("
    CREATE TABLE IF NOT EXISTS `lecture_likes` (
        `id`         int(11)   NOT NULL AUTO_INCREMENT,
        `lecture_id` int(11)   NOT NULL,
        `student_id` int(11)   NOT NULL,
        `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        UNIQUE KEY `unique_like` (`lecture_id`, `student_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8
");

// Check if already liked
$chk = $conn->prepare("SELECT id FROM lecture_likes WHERE lecture_id = ? AND student_id = ?");
$chk->bind_param("ii", $lecture_id, $student_id);
$chk->execute();
$existing = $chk->get_result()->fetch_assoc();
$chk->close();

$liked = false;

if ($existing) {
    // Unlike — remove the row
    $del = $conn->prepare("DELETE FROM lecture_likes WHERE lecture_id = ? AND student_id = ?");
    $del->bind_param("ii", $lecture_id, $student_id);
    $del->execute();
    $del->close();
    $liked = false;
} else {
    // Like — insert
    $ins = $conn->prepare("INSERT IGNORE INTO lecture_likes (lecture_id, student_id) VALUES (?, ?)");
    $ins->bind_param("ii", $lecture_id, $student_id);
    $ins->execute();
    $liked = ($conn->affected_rows === 1);
    $ins->close();

    // Notify teacher only on a new like
    if ($liked) {
        // Get lecture title + teacher_id
        $lq = $conn->prepare("SELECT l.title, l.teacher_id FROM lectures l WHERE l.lecture_id = ? AND l.status = 'approved'");
        $lq->bind_param("i", $lecture_id);
        $lq->execute();
        $lec = $lq->get_result()->fetch_assoc();
        $lq->close();

        if ($lec && $lec['teacher_id']) {
            $msg = $student_name . ' liked your lecture "' . $lec['title'] . '"';

            // We reuse notification_type 'new_rating' for likes since it maps to
            // the star icon in the teacher notification page, OR you can add
            // 'lecture_like' to the ENUM if preferred.
            // Here we use a dedicated type string — teacher_notifications.php
            // already handles unknown types gracefully via the 'general' fallback,
            // and the new section added there will explicitly label it "Lecture Like".
            $notif = $conn->prepare(
                "INSERT INTO notifications
                    (user_id, user_role, notification_type, reference_id, message)
                 VALUES (?, 'teacher', 'lecture_like', ?, ?)"
            );
            $notif->bind_param("iis", $lec['teacher_id'], $lecture_id, $msg);
            $notif->execute();
            $notif->close();
        }
    }
}

// Return current like count
$cnt = $conn->prepare("SELECT COUNT(*) AS c FROM lecture_likes WHERE lecture_id = ?");
$cnt->bind_param("i", $lecture_id);
$cnt->execute();
$like_count = (int)$cnt->get_result()->fetch_assoc()['c'];
$cnt->close();

echo json_encode([
    'success'    => true,
    'liked'      => $liked,
    'like_count' => $like_count,
]);