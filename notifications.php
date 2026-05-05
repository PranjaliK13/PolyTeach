<?php
session_start();
if (!isset($_SESSION['student_id']) || !isset($_SESSION['student_name'])) {
    header("Location: student_login.php");
    exit;
}

$student_id   = $_SESSION['student_id'];
$student_name = $_SESSION['student_name'];

include "../config.php";

// ── Mark single notification as read ──
if (isset($_GET['mark_read'])) {
    $notification_id = (int)$_GET['mark_read'];
    $stmt = $conn->prepare("UPDATE notifications SET is_read = 1 WHERE notification_id = ? AND user_id = ? AND user_role = 'student'");
    $stmt->bind_param("ii", $notification_id, $student_id);
    $stmt->execute();
    $stmt->close();
    if (isset($_GET['ajax'])) { echo 'ok'; exit; }  // AJAX call — no redirect
    header("Location: notifications.php");
    exit;
}

// ── Mark all as read ──
if (isset($_GET['mark_all_read'])) {
    $stmt = $conn->prepare("UPDATE notifications SET is_read = 1 WHERE user_id = ? AND user_role = 'student' AND is_read = 0");
    $stmt->bind_param("i", $student_id);
    $stmt->execute();
    $stmt->close();
    header("Location: notifications.php");
    exit;
}

$filter_type   = isset($_GET['filter']) ? $_GET['filter'] : 'all';
$valid_filters = ['test_new','test_deadline','test_result','material_new','lecture_new','teacher_message'];

// ── CHANGE 1: student_subject_preferences block REMOVED ──
// Notifications already sent to correct students at upload time (branch+semester)
// No need to filter here

// ── Build notifications query ──
$notifications_query = "
    SELECT n.*,
           sm.subject_name, sm.subject_code,
           t.full_name AS teacher_name
    FROM notifications n
    LEFT JOIN subjects_master sm ON n.subject_id = sm.subject_id
    LEFT JOIN teacher_messages tm ON n.notification_type = 'teacher_message' AND n.reference_id = tm.message_id
    LEFT JOIN teachers t ON tm.teacher_id = t.teacher_id
    WHERE n.user_id = ? AND n.user_role = 'student'
";

$params = [$student_id];
$types  = "i";

// ── CHANGE 2: subject_id IN (...) filter block REMOVED ──

if ($filter_type !== 'all' && in_array($filter_type, $valid_filters)) {
    $notifications_query .= " AND n.notification_type = ?";
    $params[] = $filter_type;
    $types   .= "s";
}

$notifications_query .= " ORDER BY n.created_at DESC LIMIT 100";

$stmt = $conn->prepare($notifications_query);
$stmt->bind_param($types, ...$params);
$stmt->execute();
$res = $stmt->get_result();
$notifications = $res->fetch_all(MYSQLI_ASSOC);
$res->free();
$stmt->close();  // ← CLOSE before next query

// ── Unread count ──
$stmt = $conn->prepare("SELECT COUNT(*) AS c FROM notifications WHERE user_id = ? AND user_role = 'student' AND is_read = 0");
$stmt->bind_param("i", $student_id);
$stmt->execute();
$res = $stmt->get_result();
$unread_count = (int)$res->fetch_assoc()['c'];
$res->free();
$stmt->close();  // ← CLOSE before next query

// ── Type counts ──
$stmt = $conn->prepare("SELECT notification_type, COUNT(*) AS count FROM notifications WHERE user_id = ? AND user_role = 'student' GROUP BY notification_type");
$stmt->bind_param("i", $student_id);
$stmt->execute();
$res = $stmt->get_result();
$type_counts = [];
while ($row = $res->fetch_assoc()) $type_counts[$row['notification_type']] = $row['count'];
$res->free();
$stmt->close();  // ← CLOSE before rendering

$teacher_msg_count = $type_counts['teacher_message'] ?? 0;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Notifications | PolyTeach</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <style>
        :root {
            --primary-gradient: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            --primary-solid: #667eea;
            --secondary: #764ba2;
            --bg-primary: #f8fafc;
            --card-bg: rgba(255,255,255,0.95);
            --border-light: rgba(255,255,255,0.2);
            --text-primary: #1e293b;
            --text-secondary: #64748b;
            --success: #10b981;
            --shadow: 0 20px 25px -5px rgba(0,0,0,0.1), 0 10px 10px -5px rgba(0,0,0,0.04);
            --shadow-hover: 0 25px 50px -12px rgba(0,0,0,0.25);
        }
        * { font-family: 'Inter', sans-serif; margin: 0; padding: 0; box-sizing: border-box; }
        body { background: linear-gradient(135deg, var(--bg-primary) 0%, #e2e8f0 100%); color: var(--text-primary); min-height: 100vh; overflow-x: hidden; }

        /* PAGE HEADER */
        .page-header { background: var(--primary-gradient); color: white; padding: 2rem; border-radius: 24px; margin-bottom: 2rem; box-shadow: var(--shadow); position: relative; overflow: hidden; }
        .page-header::before { content: ''; position: absolute; top: 0; left: 0; right: 0; height: 4px; background: linear-gradient(90deg, transparent, rgba(255,255,255,0.5), transparent); animation: shimmer 3s infinite; }
        @keyframes shimmer { 0%{transform:translateX(-100%)} 100%{transform:translateX(100%)} }
        .back-btn { background: rgba(255,255,255,0.2); backdrop-filter: blur(10px); border: 1px solid rgba(255,255,255,0.3); color: white; padding: 12px 24px; border-radius: 50px; text-decoration: none; font-weight: 500; transition: all 0.3s ease; display: inline-flex; align-items: center; gap: 8px; }
        .back-btn:hover { background: rgba(255,255,255,0.9); color: var(--primary-solid); transform: translateY(-2px); }
        .unread-badge { background: rgba(255,255,255,0.25); backdrop-filter: blur(10px); padding: 8px 20px; border-radius: 50px; font-weight: 600; font-size: 0.9rem; display: inline-flex; align-items: center; gap: 8px; margin-top: 0.5rem; border: 1px solid rgba(255,255,255,0.3); animation: pulse-badge 2s infinite; }
        @keyframes pulse-badge { 0%,100%{box-shadow:0 0 0 0 rgba(255,255,255,0.4)} 50%{box-shadow:0 0 0 8px rgba(255,255,255,0)} }
        .mark-all-btn { background: rgba(255,255,255,0.2); backdrop-filter: blur(10px); border: 1px solid rgba(255,255,255,0.3); color: white; padding: 12px 24px; border-radius: 50px; text-decoration: none; font-weight: 600; transition: all 0.3s ease; display: inline-flex; align-items: center; gap: 8px; }
        .mark-all-btn:hover { background: rgba(255,255,255,0.9); color: var(--primary-solid); transform: translateY(-2px); }

        /* FILTERS */
        .filter-section { background: var(--card-bg); border-radius: 20px; padding: 1.5rem; margin-bottom: 2rem; box-shadow: var(--shadow); }
        .filter-pills { display: flex; gap: 0.75rem; flex-wrap: wrap; }
        .filter-pill { padding: 10px 20px; border-radius: 50px; border: 2px solid transparent; background: rgba(102,126,234,0.1); color: var(--text-primary); text-decoration: none; font-weight: 500; font-size: 0.9rem; transition: all 0.3s ease; display: inline-flex; align-items: center; gap: 8px; }
        .filter-pill:hover, .filter-pill.active { background: var(--primary-solid); color: white; transform: translateY(-2px); box-shadow: 0 8px 20px rgba(102,126,234,0.3); }
        .filter-pill .badge { background: rgba(255,255,255,0.3); padding: 2px 8px; border-radius: 12px; font-size: 0.75rem; font-weight: 600; }
        .filter-pill:not(.active) .badge { background: rgba(102,126,234,0.15); color: var(--primary-solid); }
        .filter-pill.teacher-pill { background: rgba(16,185,129,0.1); color: #065f46; }
        .filter-pill.teacher-pill:hover, .filter-pill.teacher-pill.active { background: #10b981; color: white; box-shadow: 0 8px 20px rgba(16,185,129,0.3); }
        .filter-pill.teacher-pill:not(.active) .badge { background: rgba(16,185,129,.15); color: #10b981; }

        /* NOTIFICATION CARDS */
        .notifications-container { display: flex; flex-direction: column; gap: 0.75rem; }
        .notification-card { background: var(--card-bg); border-radius: 16px; padding: 1rem 1.25rem; box-shadow: var(--shadow); border: 1px solid var(--border-light); transition: all 0.4s cubic-bezier(0.4,0,0.2,1); position: relative; overflow: hidden; }
        .notification-card::before { content: ''; position: absolute; top: 0; left: 0; right: 0; height: 3px; background: var(--primary-gradient); transform: scaleX(0); transition: transform 0.3s ease; }
        .notification-card:hover { transform: translateY(-4px); box-shadow: var(--shadow-hover); }
        .notification-card:hover::before { transform: scaleX(1); }
        .notification-card.unread { border-left: 4px solid var(--primary-solid); background: linear-gradient(to right, rgba(102,126,234,0.06), var(--card-bg)); }
        .notification-card.unread::after { content: ''; position: absolute; left: 10px; top: 50%; transform: translateY(-50%); width: 8px; height: 8px; background: var(--primary-solid); border-radius: 50%; animation: pulse-dot 2s infinite; }
        .notification-card.teacher-msg { border-left: 4px solid #10b981; }
        .notification-card.teacher-msg.unread { background: linear-gradient(to right, rgba(16,185,129,0.06), var(--card-bg)); }
        .notification-card.teacher-msg.unread::after { background: #10b981; }
        .notification-card.teacher-msg::before { background: linear-gradient(135deg, #10b981, #059669); }
        @keyframes pulse-dot { 0%,100%{box-shadow:0 0 0 0 rgba(102,126,234,0.7)} 50%{box-shadow:0 0 0 6px rgba(102,126,234,0)} }

        .notification-header { display: flex; align-items: center; gap: 1rem; margin-bottom: 0.6rem; }
        .notification-icon { width: 44px; height: 44px; border-radius: 12px; display: flex; align-items: center; justify-content: center; font-size: 1.1rem; flex-shrink: 0; box-shadow: 0 4px 12px rgba(0,0,0,0.12); }
        .icon-test_new        { background: linear-gradient(135deg,#667eea,#764ba2); color:white; }
        .icon-test_deadline   { background: linear-gradient(135deg,#f093fb,#f5576c); color:white; }
        .icon-material_new    { background: linear-gradient(135deg,#4facfe,#00f2fe); color:white; }
        .icon-lecture_new     { background: linear-gradient(135deg,#43e97b,#38f9d7); color:white; }
        .icon-test_result     { background: linear-gradient(135deg,#fa709a,#fee140); color:white; }
        .icon-teacher_message { background: linear-gradient(135deg,#10b981,#059669); color:white; }
        .icon-general         { background: linear-gradient(135deg,#a8edea,#fed6e3); color:var(--text-primary); }

        .notification-content { flex: 1; min-width: 0; }
        .notification-title { font-weight: 700; font-size: 0.95rem; color: var(--text-primary); margin-bottom: 0.3rem; line-height: 1.35; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .notification-meta { display: flex; align-items: center; gap: 0.75rem; flex-wrap: wrap; margin-top: 0.4rem; }
        .meta-item { display: flex; align-items: center; gap: 0.35rem; font-size: 0.78rem; color: var(--text-secondary); }
        .meta-item i { color: var(--primary-solid); font-size: 0.72rem; }
        .subject-badge { display: inline-flex; align-items: center; gap: 0.4rem; padding: 2px 10px; border-radius: 10px; font-size: 0.72rem; font-weight: 600; background: rgba(102,126,234,0.1); color: var(--primary-solid); max-width: 160px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .teacher-badge { display: inline-flex; align-items: center; gap: 5px; padding: 2px 10px; border-radius: 10px; font-size: 0.72rem; font-weight: 700; background: rgba(16,185,129,.12); color: #065f46; max-width: 160px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .tm-body { font-size: 0.82rem; color: var(--text-secondary); line-height: 1.45; background: #f8fafc; border-radius: 8px; padding: 8px 12px; margin-top: 6px; border-left: 3px solid #10b981; overflow: hidden; max-height: 3em; }
        .tm-type-pill { font-size: 0.68rem; font-weight: 700; text-transform: uppercase; padding: 2px 8px; border-radius: 20px; }
        .tmp-progress      { background:rgba(59,130,246,.12);  color:#3b82f6; }
        .tmp-announcement  { background:rgba(102,126,234,.12); color:#667eea; }
        .tmp-warning       { background:rgba(239,68,68,.12);   color:#ef4444; }
        .tmp-encouragement { background:rgba(16,185,129,.12);  color:#10b981; }
        .tmp-general       { background:rgba(100,116,139,.12); color:#64748b; }

        .notification-actions { display: flex; gap: 0.5rem; margin-top: 0.75rem; padding-top: 0.75rem; border-top: 1px solid rgba(102,126,234,0.08); }

        /* ── COLLAPSED (read) card ── */
        .notification-card.collapsed {
            padding: 10px 16px !important;
            border-left: 3px solid #e2e8f0 !important;
            background: #f8fafc !important;
            box-shadow: none !important;
            border-radius: 12px !important;
            opacity: 0.7;
        }
        .notification-card.collapsed:hover {
            transform: none !important;
            opacity: 1;
            background: #f1f5f9 !important;
        }
        .notification-card.collapsed .notification-header { margin-bottom: 0; align-items: center; }
        .notification-card.collapsed .notification-icon { width: 32px; height: 32px; font-size: 0.85rem; border-radius: 8px; box-shadow: none; }
        .notification-card.collapsed .notification-title { font-size: 0.85rem; font-weight: 600; margin-bottom: 0; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 600px; }
        .notification-card.collapsed .notification-meta { display: none !important; }
        .notification-card.collapsed .tm-body { display: none !important; }
        .notification-card.collapsed .notification-actions { display: none !important; }
        .notification-card.collapsed::after { display: none !important; }
        .notification-card.collapsed::before { display: none !important; }
        .notification-card.collapsed .read-time { font-size: 0.75rem; color: var(--text-secondary); margin-left: auto; flex-shrink: 0; padding-left: 10px; }

        /* collapse animation */
        .notification-card { transition: all 0.4s cubic-bezier(0.4,0,0.2,1), padding 0.35s ease, opacity 0.3s ease; }
        .btn-action { flex: 1; padding: 9px 16px; border: none; border-radius: 10px; font-weight: 600; font-size: 0.82rem; cursor: pointer; transition: all 0.3s ease; text-decoration: none; text-align: center; display: inline-flex; align-items: center; justify-content: center; gap: 6px; }
        .btn-mark-read { background: rgba(102,126,234,0.1); color: var(--primary-solid); border: 1.5px solid rgba(102,126,234,0.2); }
        .btn-mark-read:hover { background: var(--primary-solid); color: white; transform: translateY(-2px); box-shadow: 0 6px 16px rgba(102,126,234,0.3); }
        .btn-view { background: linear-gradient(135deg, var(--success), #059669); color: white; }
        .btn-view:hover { transform: translateY(-2px); box-shadow: 0 6px 16px rgba(16,185,129,0.4); color: white; }

        /* EMPTY STATE */
        .empty-state { text-align: center; padding: 4rem 2rem; background: var(--card-bg); border-radius: 24px; box-shadow: var(--shadow); }
        .empty-state i { font-size: 4rem; color: var(--text-secondary); opacity: 0.5; margin-bottom: 1rem; display: block; }
        .empty-state h3 { font-weight: 700; color: var(--text-primary); margin-bottom: 0.5rem; }
        .empty-state p { color: var(--text-secondary); }

        @media (max-width: 768px) {
            .container-fluid { padding-left: 12px !important; padding-right: 12px !important; }
            .page-header { padding: 1.25rem; border-radius: 18px; }
            .filter-section { padding: 1rem; border-radius: 16px; }
            .filter-pills { gap: 0.4rem; }
            .filter-pill { padding: 7px 12px; font-size: 0.78rem; gap: 5px; }
            .notification-card { padding: 0.85rem 1rem; border-radius: 14px; }
            .notification-header { gap: 0.75rem; }
            .notification-icon { width: 38px; height: 38px; font-size: 1rem; border-radius: 10px; }
            .notification-title { font-size: 0.88rem; }
            .notification-actions { flex-direction: row; gap: 0.4rem; }
            .btn-action { padding: 8px 12px; font-size: 0.78rem; }
            .unread-badge { font-size: 0.8rem; padding: 6px 14px; }
            .mark-all-btn, .back-btn { padding: 10px 16px; font-size: 0.82rem; }
        }
    </style>
</head>
<body>
<div class="container-fluid px-4 py-4">

    <!-- Page Header -->
    <div class="page-header">
        <div class="row align-items-center">
            <div class="col-md-8 col-12">
                <h1 class="h3 mb-2 fw-bold"><i class="fas fa-bell me-3"></i>Notifications</h1>
                <p class="mb-0 opacity-90 fs-6">Stay updated with your learning activities</p>
                <?php if ($unread_count > 0): ?>
                <div class="unread-badge mt-2">
                    <i class="fas fa-circle" style="font-size:0.6rem;"></i>
                    <?= $unread_count ?> Unread Notification<?= $unread_count > 1 ? 's' : '' ?>
                </div>
                <?php endif; ?>
            </div>
            <div class="col-md-4 col-12 text-md-end mt-3 mt-md-0 d-flex gap-2 justify-content-md-end flex-wrap">
                <?php if ($unread_count > 0): ?>
                <a href="?mark_all_read=1" class="mark-all-btn">
                    <i class="fas fa-check-double"></i> Mark All Read
                </a>
                <?php endif; ?>
                <a href="dashboard.php" class="back-btn">
                    <i class="fas fa-arrow-left"></i> Dashboard
                </a>
            </div>
        </div>
    </div>

    <!-- Filter Pills -->
    <div class="filter-section">
        <div class="filter-pills">
            <a href="?filter=all" class="filter-pill <?= $filter_type==='all'?'active':'' ?>">
                <i class="fas fa-list"></i> All
                <span class="badge"><?= array_sum($type_counts) ?></span>
            </a>
            <a href="?filter=test_new" class="filter-pill <?= $filter_type==='test_new'?'active':'' ?>">
                <i class="fas fa-file-alt"></i> New Tests
                <?php if (!empty($type_counts['test_new'])): ?><span class="badge"><?= $type_counts['test_new'] ?></span><?php endif; ?>
            </a>
            <a href="?filter=test_deadline" class="filter-pill <?= $filter_type==='test_deadline'?'active':'' ?>">
                <i class="fas fa-clock"></i> Deadlines
                <?php if (!empty($type_counts['test_deadline'])): ?><span class="badge"><?= $type_counts['test_deadline'] ?></span><?php endif; ?>
            </a>
            <a href="?filter=material_new" class="filter-pill <?= $filter_type==='material_new'?'active':'' ?>">
                <i class="fas fa-book"></i> Materials
                <?php if (!empty($type_counts['material_new'])): ?><span class="badge"><?= $type_counts['material_new'] ?></span><?php endif; ?>
            </a>
            <a href="?filter=lecture_new" class="filter-pill <?= $filter_type==='lecture_new'?'active':'' ?>">
                <i class="fas fa-play-circle"></i> Lectures
                <?php if (!empty($type_counts['lecture_new'])): ?><span class="badge"><?= $type_counts['lecture_new'] ?></span><?php endif; ?>
            </a>
            <a href="?filter=test_result" class="filter-pill <?= $filter_type==='test_result'?'active':'' ?>">
                <i class="fas fa-trophy"></i> Results
                <?php if (!empty($type_counts['test_result'])): ?><span class="badge"><?= $type_counts['test_result'] ?></span><?php endif; ?>
            </a>
            <a href="?filter=teacher_message" class="filter-pill teacher-pill <?= $filter_type==='teacher_message'?'active':'' ?>">
                <i class="fas fa-chalkboard-teacher"></i> From Teacher
                <?php if ($teacher_msg_count > 0): ?><span class="badge"><?= $teacher_msg_count ?></span><?php endif; ?>
            </a>
        </div>
    </div>

    <!-- Notifications List -->
    <?php if (empty($notifications)): ?>
    <div class="empty-state">
        <i class="fas fa-bell-slash"></i>
        <h3>No Notifications</h3>
        <p>You're all caught up! Check back later for new updates.</p>
        <!-- CHANGE 3: Removed "Set subject preferences" link — not needed anymore -->
    </div>

    <?php else: ?>
    <div class="notifications-container">
        <?php foreach ($notifications as $notif):
            $isTeacherMsg = $notif['notification_type'] === 'teacher_message';
            $icon_class   = 'icon-' . ($notif['notification_type'] ?? 'general');
            $icon = 'fa-bell';
            $link = null;

            switch ($notif['notification_type']) {
                case 'test_new':
                    $icon = 'fa-file-alt'; $link = 'exams.php'; break;
                case 'test_deadline':
                    $icon = 'fa-clock';
                    $link = $notif['reference_id'] ? 'start_test.php?id='.$notif['reference_id'] : 'exams.php'; break;
                case 'material_new':
                    $icon = 'fa-book'; $link = 'faculty_channels.php'; break;
                case 'lecture_new':
                    $icon = 'fa-play-circle'; $link = 'faculty_channels.php'; break;
                case 'test_result':
                    $icon = 'fa-trophy';
                    $link = $notif['reference_id'] ? 'test_result.php?id='.$notif['reference_id'] : 'exams.php'; break;
                case 'teacher_message':
                    $icon = 'fa-chalkboard-teacher'; $link = null; break;
            }

            $diff = time() - strtotime($notif['created_at']);
            if      ($diff < 60)     $time_ago = 'Just now';
            elseif  ($diff < 3600)   $time_ago = floor($diff/60).' min ago';
            elseif  ($diff < 86400)  $time_ago = floor($diff/3600).' hours ago';
            elseif  ($diff < 604800) $time_ago = floor($diff/86400).' days ago';
            else                     $time_ago = date('d M Y', strtotime($notif['created_at']));

            // Load teacher message details — each stmt properly closed to avoid "commands out of sync"
            $displayMsg  = htmlspecialchars($notif['message']);
            $tmBodyText  = '';
            $tmTypeClass = '';
            $tmTypeName  = '';

            if ($isTeacherMsg && $notif['reference_id']) {
                $stmtTM = $conn->prepare("SELECT * FROM teacher_messages WHERE message_id = ?");
                $stmtTM->bind_param("i", $notif['reference_id']);
                $stmtTM->execute();
                $resTM = $stmtTM->get_result();
                $tmRow = $resTM->fetch_assoc();
                $resTM->free();
                $stmtTM->close();  // ← CLOSE immediately after use

                if ($tmRow) {
                    $displayMsg  = htmlspecialchars($tmRow['title']);
                    $tmBodyText  = htmlspecialchars($tmRow['body']);
                    $tmTypeClass = 'tmp-' . $tmRow['message_type'];
                    $tmTypeName  = ucfirst($tmRow['message_type']);
                }
            }
        ?>
        <div class="notification-card <?= $notif['is_read']==0 ? 'unread' : '' ?> <?= $isTeacherMsg ? 'teacher-msg' : '' ?>">
            <div class="notification-header">
                <div class="notification-icon <?= $icon_class ?>">
                    <i class="fas <?= $icon ?>"></i>
                </div>
                <div class="notification-content">
                    <div class="notification-title"><?= $displayMsg ?></div>
                    <span class="read-time" style="display:none;"><?= $time_ago ?></span>
                    <?php if ($isTeacherMsg && $tmBodyText): ?>
                        <div class="tm-body"><?= $tmBodyText ?></div>
                    <?php endif; ?>
                    <div class="notification-meta">
                        <?php if ($isTeacherMsg && !empty($notif['teacher_name'])): ?>
                        <div class="meta-item">
                            <span class="teacher-badge">
                                <i class="fas fa-chalkboard-teacher"></i>
                                <?= htmlspecialchars($notif['teacher_name']) ?>
                            </span>
                        </div>
                        <?php elseif (!empty($notif['subject_name'])): ?>
                        <div class="meta-item">
                            <i class="fas fa-book"></i>
                            <span class="subject-badge"><?= htmlspecialchars($notif['subject_name']) ?></span>
                        </div>
                        <?php endif; ?>

                        <?php if ($isTeacherMsg && $tmTypeClass): ?>
                        <div class="meta-item">
                            <span class="tm-type-pill <?= $tmTypeClass ?>"><?= $tmTypeName ?></span>
                        </div>
                        <?php endif; ?>

                        <div class="meta-item">
                            <i class="fas fa-clock"></i>
                            <span><?= $time_ago ?></span>
                        </div>

                        <?php if ($notif['is_read'] == 0): ?>
                        <div class="meta-item">
                            <span style="background:var(--primary-solid);color:white;padding:2px 10px;border-radius:12px;font-size:0.75rem;font-weight:600;">NEW</span>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <div class="notification-actions">
                <?php if ($notif['is_read'] == 0): ?>
                <button onclick="markRead(this, <?= $notif['notification_id'] ?>)" class="btn-action btn-mark-read">
                    <i class="fas fa-check"></i> Mark as Read
                </button>
                <?php endif; ?>
                <?php if ($link): ?>
                <a href="<?= htmlspecialchars($link) ?>" class="btn-action btn-view">
                    <i class="fas fa-arrow-right"></i> View Details
                </a>
                <?php endif; ?>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
// Browser notification permission
if ('Notification' in window && Notification.permission === 'default') {
    setTimeout(() => Notification.requestPermission(), 2000);
}

function showBrowserNotif(title, body) {
    if ('Notification' in window && Notification.permission === 'granted') {
        new Notification(title, {
            body: body,
            icon: '../logo.jpeg',
            badge: '../logo.jpeg'
        });
    }
}

// ── MARK AS READ via AJAX → collapse card ──
function markRead(btn, notifId) {
    // Disable button immediately
    btn.disabled = true;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Marking...';

    fetch('?mark_read=' + notifId + '&ajax=1')
        .then(r => r.ok ? r.text() : Promise.reject())
        .then(() => {
            const card = btn.closest('.notification-card');

            // Show the time next to title in collapsed view
            const timeEl = card.querySelector('.read-time');
            if (timeEl) timeEl.style.display = 'block';

            // Remove unread styling & collapse
            card.classList.remove('unread');
            card.classList.add('collapsed');

            // Update unread count badge in header
            const badge = document.querySelector('.unread-badge');
            if (badge) {
                let count = parseInt(badge.textContent.trim()) - 1;
                if (count <= 0) {
                    badge.style.opacity = '0';
                    setTimeout(() => badge.remove(), 400);
                } else {
                    badge.innerHTML = '<i class="fas fa-circle" style="font-size:0.6rem;"></i> ' + count + ' Unread Notification' + (count > 1 ? 's' : '');
                }
            }

            // Update page title count
            const titleMatch = document.title.match(/\((\d+)\)/);
            if (titleMatch) {
                const newCount = parseInt(titleMatch[1]) - 1;
                document.title = newCount > 0
                    ? '(' + newCount + ') Notifications | PolyTeach'
                    : 'Notifications | PolyTeach';
            }
        })
        .catch(() => {
            btn.disabled = false;
            btn.innerHTML = '<i class="fas fa-check"></i> Mark as Read';
            alert('Something went wrong. Please try again.');
        });
}

// AJAX polling every 10 seconds
let lastUnread = <?= $unread_count ?>;
setInterval(function () {
    fetch('fetch_notifications.php')
        .then(r => r.json())
        .then(data => {
            const newCount = data.unread;
            document.title = newCount > 0
                ? '(' + newCount + ') Notifications | PolyTeach'
                : 'Notifications | PolyTeach';
            if (newCount > lastUnread && data.latest) {
                showBrowserNotif(data.latest.title, data.latest.body);
                if (!document.hidden) location.reload();
            }
            lastUnread = newCount;
        })
        .catch(() => {});
}, 10000);
</script>
</body>
</html>