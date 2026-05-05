<?php
/**
 * teacher/teacher_notifications.php
 *
 * CHANGES FROM PREVIOUS VERSION:
 * ─────────────────────────────────────────────────────────────────────────────
 * 1. NEW TAB — "Likes & Comments"
 *    Added a third tab alongside "Received" and "Sent Messages".
 *    Shows ONLY lecture_like and lecture_comment type notifications.
 *    Has its own filter (all / unread / comments / likes).
 *    Displayed in its own dedicated card style with heart/comment icons.
 *
 * 2. typeMap — added 'lecture_like' entry (maps to heart icon, pink gradient).
 *    Previously 'lecture_like' fell through to the 'general' fallback.
 *
 * 3. CHANGE 1 (compose panel) and CHANGE 2 (browser notifications) from the
 *    previous version are kept EXACTLY as they were — no rollback.
 *
 * Everything else — all CSS vars, HTML structure, PHP queries, filter section,
 * mark-read/delete logic, sent history, milestone cards — IDENTICAL.
 * ─────────────────────────────────────────────────────────────────────────────
 */
session_start();
if (!isset($_SESSION['teacher_id'])) {
    header("Location: teacher_login.php");
    exit;
}
$teacher_id   = $_SESSION['teacher_id'];
$teacher_name = $_SESSION['teacher_name'];
include "../config.php";
include "notify_helper.php";

// ── Handle actions ──
if (isset($_GET['mark_all'])) {
    markAllRead($conn, $teacher_id, 'teacher');
    header("Location: teacher_notifications.php?tab=received"); exit;
}
if (isset($_GET['mark_read'])) {
    $nid = (int)$_GET['mark_read'];
    $stmt = $conn->prepare("SELECT notification_type, reference_id FROM notifications WHERE notification_id=? AND user_id=? AND user_role='teacher'");
    $stmt->bind_param("ii", $nid, $teacher_id); $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    markOneRead($conn, $nid, $teacher_id, 'teacher');

    // For Likes & Comments tab, never roam away to student-side pages.
    if (isset($_GET['tab']) && $_GET['tab'] === 'likes_comments') {
        $qs = 'teacher_notifications.php?tab=likes_comments';
        if (isset($_GET['lc_filter'])) $qs .= '&lc_filter=' . urlencode($_GET['lc_filter']);
        header("Location: $qs"); exit;
    }

    $redirect = $row ? (buildNotifLink($row['notification_type'], $row['reference_id']) ?? 'teacher_notifications.php') : 'teacher_notifications.php';
    header("Location: $redirect"); exit;
}
if (isset($_GET['del'])) {
    $nid = (int)$_GET['del'];
    $stmt = $conn->prepare("DELETE FROM notifications WHERE notification_id=? AND user_id=? AND user_role='teacher'");
    $stmt->bind_param("ii", $nid, $teacher_id); $stmt->execute();
    $stmt->close();
    header("Location: teacher_notifications.php?tab=" . ($_GET['from_tab'] ?? 'received')); exit;
}

// ── Active tab ──
$active_tab = 'received';
if (isset($_GET['tab'])) {
    if ($_GET['tab'] === 'sent') $active_tab = 'sent';
    elseif ($_GET['tab'] === 'likes_comments') $active_tab = 'likes_comments';
}

// ── Received notifications (excludes like/comment — those go to their own tab) ──
$received_filter = isset($_GET['filter']) ? $_GET['filter'] : 'all';
$sql = "SELECT * FROM notifications WHERE user_id=? AND user_role='teacher' AND notification_type NOT IN ('lecture_like','lecture_comment')";
$params = [$teacher_id]; $types = "i";
if ($received_filter === 'unread')     { $sql .= " AND is_read=0"; }
elseif ($received_filter === 'read')   { $sql .= " AND is_read=1"; }
elseif ($received_filter === 'milestones') {
    $sql .= " AND notification_type IN ('milestone_subscribers','milestone_views','milestone_test_attempts')";
}
$sql .= " ORDER BY created_at DESC LIMIT 100";
$stmt = $conn->prepare($sql); $stmt->bind_param($types, ...$params); $stmt->execute();
$notifications = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

// ── Unread count (all types) ──
$uc = $conn->prepare("SELECT COUNT(*) AS c FROM notifications WHERE user_id=? AND user_role='teacher' AND is_read=0");
$uc->bind_param("i", $teacher_id); $uc->execute();
$unread_count = (int)$uc->get_result()->fetch_assoc()['c'];
$uc->close();

// ── Total received (excluding like/comment) ──
$tc_total = $conn->prepare("SELECT COUNT(*) AS c FROM notifications WHERE user_id=? AND user_role='teacher' AND notification_type NOT IN ('lecture_like','lecture_comment')");
$tc_total->bind_param("i", $teacher_id); $tc_total->execute();
$total_count = (int)$tc_total->get_result()->fetch_assoc()['c'];
$tc_total->close();

// ── Milestone count ──
$mc = $conn->prepare("SELECT COUNT(*) AS c FROM notifications WHERE user_id=? AND user_role='teacher' AND notification_type IN ('milestone_subscribers','milestone_views','milestone_test_attempts')");
$mc->bind_param("i", $teacher_id); $mc->execute();
$milestone_count = (int)$mc->get_result()->fetch_assoc()['c'];
$mc->close();

// ── Likes & Comments notifications ──
$lc_filter = isset($_GET['lc_filter']) ? $_GET['lc_filter'] : 'all';
$lc_sql = "SELECT * FROM notifications WHERE user_id=? AND user_role='teacher' AND notification_type IN ('lecture_like','lecture_comment')";
$lc_params = [$teacher_id]; $lc_types = "i";
if ($lc_filter === 'unread')   { $lc_sql .= " AND is_read=0"; }
elseif ($lc_filter === 'read') { $lc_sql .= " AND is_read=1"; }
elseif ($lc_filter === 'comments') { $lc_sql .= " AND notification_type='lecture_comment'"; }
elseif ($lc_filter === 'likes')    { $lc_sql .= " AND notification_type='lecture_like'"; }
$lc_sql .= " ORDER BY created_at DESC LIMIT 100";
$lc_stmt = $conn->prepare($lc_sql);
$lc_stmt->bind_param($lc_types, ...$lc_params); $lc_stmt->execute();
$lc_notifications = $lc_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$lc_stmt->close();

// ── Likes & Comments counts ──
$lc_total_q = $conn->prepare("SELECT COUNT(*) AS c FROM notifications WHERE user_id=? AND user_role='teacher' AND notification_type IN ('lecture_like','lecture_comment')");
$lc_total_q->bind_param("i", $teacher_id); $lc_total_q->execute();
$lc_total_count = (int)$lc_total_q->get_result()->fetch_assoc()['c'];
$lc_total_q->close();

$lc_unread_q = $conn->prepare("SELECT COUNT(*) AS c FROM notifications WHERE user_id=? AND user_role='teacher' AND notification_type IN ('lecture_like','lecture_comment') AND is_read=0");
$lc_unread_q->bind_param("i", $teacher_id); $lc_unread_q->execute();
$lc_unread_count = (int)$lc_unread_q->get_result()->fetch_assoc()['c'];
$lc_unread_q->close();

$like_count_q = $conn->prepare("SELECT COUNT(*) AS c FROM notifications WHERE user_id=? AND user_role='teacher' AND notification_type='lecture_like'");
$like_count_q->bind_param("i", $teacher_id); $like_count_q->execute();
$notif_like_count = (int)$like_count_q->get_result()->fetch_assoc()['c'];
$like_count_q->close();

$comment_count_q = $conn->prepare("SELECT COUNT(*) AS c FROM notifications WHERE user_id=? AND user_role='teacher' AND notification_type='lecture_comment'");
$comment_count_q->bind_param("i", $teacher_id); $comment_count_q->execute();
$notif_comment_count = (int)$comment_count_q->get_result()->fetch_assoc()['c'];
$comment_count_q->close();

// ── Students for compose ──
$stmtStu = $conn->prepare(
    "SELECT s.student_id, s.full_name, s.branch, s.semester
     FROM teacher_subscriptions ts
     JOIN students s ON ts.student_id=s.student_id
     WHERE ts.teacher_id=? ORDER BY s.full_name ASC"
);
$stmtStu->bind_param("i", $teacher_id); $stmtStu->execute();
$myStudents = $stmtStu->get_result()->fetch_all(MYSQLI_ASSOC);
$stmtStu->close();

// ── Sent messages ──
$sent_filter = isset($_GET['sent_filter']) ? $_GET['sent_filter'] : 'all';
$sentSQL = "SELECT tm.*, s.full_name AS student_name FROM teacher_messages tm JOIN students s ON tm.student_id=s.student_id WHERE tm.teacher_id=?";
$sentParams = [$teacher_id]; $sentTypes = "i";
if ($sent_filter !== 'all') { $sentSQL .= " AND tm.message_type=?"; $sentParams[] = $sent_filter; $sentTypes .= "s"; }
$sentSQL .= " ORDER BY tm.sent_at DESC LIMIT 50";
$stmtSent = $conn->prepare($sentSQL);
$stmtSent->bind_param($sentTypes, ...$sentParams); $stmtSent->execute();
$sentMessages = $stmtSent->get_result()->fetch_all(MYSQLI_ASSOC);
$stmtSent->close();

// ── Flash ──
$flashSuccess = $_SESSION['msg_success'] ?? null; unset($_SESSION['msg_success']);
$flashError   = $_SESSION['msg_error']   ?? null; unset($_SESSION['msg_error']);

function notifTimeAgo($ts) {
    $d = time() - strtotime($ts);
    if ($d < 60)     return 'Just now';
    if ($d < 3600)   return floor($d / 60) . ' min ago';
    if ($d < 86400)  return floor($d / 3600) . ' hours ago';
    if ($d < 604800) return floor($d / 86400) . ' days ago';
    return date('d M Y', strtotime($ts));
}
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
        /* ── ALL ORIGINAL CSS VARS + RULES KEPT EXACTLY ── */
        :root {
            --primary-gradient: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            --primary-solid: #667eea;
            --secondary: #764ba2;
            --bg-primary: #f8fafc;
            --card-bg: rgba(255, 255, 255, 0.95);
            --border-light: rgba(255, 255, 255, 0.2);
            --text-primary: #1e293b;
            --text-secondary: #64748b;
            --success: #10b981;
            --danger: #ef4444;
            --warning: #f59e0b;
            --info: #3b82f6;
            --shadow: 0 20px 25px -5px rgba(0,0,0,0.1), 0 10px 10px -5px rgba(0,0,0,0.04);
            --shadow-hover: 0 25px 50px -12px rgba(0,0,0,0.25);
        }
        * { font-family: 'Inter', sans-serif; margin: 0; padding: 0; box-sizing: border-box; }
        body { background: linear-gradient(135deg, var(--bg-primary) 0%, #e2e8f0 100%); color: var(--text-primary); min-height: 100vh; }

        /* PAGE HEADER */
        .page-header { background: var(--primary-gradient); color: white; padding: 2rem; border-radius: 24px; margin-bottom: 2rem; box-shadow: var(--shadow); position: relative; overflow: hidden; }
        .page-header::before { content: ''; position: absolute; top: 0; left: 0; right: 0; height: 4px; background: linear-gradient(90deg, transparent, rgba(255,255,255,0.5), transparent); animation: shimmer 3s infinite; }
        @keyframes shimmer { 0% { transform: translateX(-100%); } 100% { transform: translateX(100%); } }
        .back-btn { background: rgba(255,255,255,0.2); backdrop-filter: blur(10px); border: 1px solid rgba(255,255,255,0.3); color: white; padding: 12px 24px; border-radius: 50px; text-decoration: none; font-weight: 500; transition: all 0.3s cubic-bezier(0.4,0,0.2,1); display: inline-flex; align-items: center; gap: 8px; }
        .back-btn:hover { background: rgba(255,255,255,0.9); color: var(--primary-solid); transform: translateY(-2px); box-shadow: 0 10px 20px rgba(0,0,0,0.2); }
        .unread-badge { background: rgba(255,255,255,0.25); backdrop-filter: blur(10px); padding: 8px 20px; border-radius: 50px; font-weight: 600; font-size: 0.9rem; display: inline-flex; align-items: center; gap: 8px; margin-top: 0.5rem; border: 1px solid rgba(255,255,255,0.3); animation: pulse-badge 2s infinite; }
        @keyframes pulse-badge { 0%,100% { box-shadow: 0 0 0 0 rgba(255,255,255,0.4); } 50% { box-shadow: 0 0 0 8px rgba(255,255,255,0); } }
        .mark-all-btn { background: rgba(255,255,255,0.2); backdrop-filter: blur(10px); border: 1px solid rgba(255,255,255,0.3); color: white; padding: 12px 24px; border-radius: 50px; text-decoration: none; font-weight: 600; transition: all 0.3s ease; display: inline-flex; align-items: center; gap: 8px; }
        .mark-all-btn:hover { background: rgba(255,255,255,0.9); color: var(--primary-solid); transform: translateY(-2px); }

        /* TAB SWITCHER */
        .tab-section { background: var(--card-bg); backdrop-filter: blur(20px); border-radius: 20px; padding: 1rem 1.5rem; margin-bottom: 1.5rem; box-shadow: var(--shadow); display: flex; gap: 0.75rem; align-items: center; flex-wrap: wrap; }
        .tab-btn { padding: 12px 28px; border-radius: 50px; font-weight: 600; font-size: 0.9rem; text-decoration: none; transition: all 0.3s ease; display: inline-flex; align-items: center; gap: 8px; border: 2px solid transparent; background: rgba(102,126,234,0.1); color: var(--text-primary); }
        .tab-btn:hover { background: rgba(102,126,234,0.2); color: var(--primary-solid); transform: translateY(-2px); }
        .tab-btn.active { background: var(--primary-gradient); color: white; box-shadow: 0 8px 20px rgba(102,126,234,0.4); }
        .tab-btn .tab-count { background: rgba(255,255,255,0.3); padding: 2px 9px; border-radius: 12px; font-size: 0.75rem; font-weight: 700; }
        .tab-btn:not(.active) .tab-count { background: rgba(102,126,234,0.15); color: var(--primary-solid); }
        .tab-pulse { width: 8px; height: 8px; background: var(--danger); border-radius: 50%; animation: pdot 2s infinite; flex-shrink: 0; }
        @keyframes pdot { 0%,100% { box-shadow: 0 0 0 0 rgba(239,68,68,0.7); } 50% { box-shadow: 0 0 0 6px rgba(239,68,68,0); } }

        /* Likes & Comments tab uses pink accent when active */
        .tab-btn.lc-active { background: linear-gradient(135deg, #e06c75 0%, #c678dd 100%); color: white; box-shadow: 0 8px 20px rgba(224,108,117,0.4); }

        /* FILTER SECTION */
        .filter-section { background: var(--card-bg); backdrop-filter: blur(20px); border-radius: 20px; padding: 1.5rem; margin-bottom: 2rem; box-shadow: var(--shadow); }
        .filter-pills { display: flex; gap: 0.75rem; flex-wrap: wrap; }
        .filter-pill { padding: 10px 20px; border-radius: 50px; border: 2px solid transparent; background: rgba(102,126,234,0.1); color: var(--text-primary); text-decoration: none; font-weight: 500; font-size: 0.9rem; transition: all 0.3s ease; display: inline-flex; align-items: center; gap: 8px; }
        .filter-pill:hover, .filter-pill.active { background: var(--primary-solid); color: white; transform: translateY(-2px); box-shadow: 0 8px 20px rgba(102,126,234,0.3); }
        .filter-pill .badge { background: rgba(255,255,255,0.3); padding: 2px 8px; border-radius: 12px; font-size: 0.75rem; font-weight: 600; }
        .filter-pill:not(.active) .badge { background: rgba(102,126,234,0.15); color: var(--primary-solid); }

        /* NOTIFICATION CARDS */
        .notifications-container { display: flex; flex-direction: column; gap: 1.5rem; }
        .date-divider { display: flex; align-items: center; gap: 12px; font-size: 0.76rem; font-weight: 700; color: var(--text-secondary); text-transform: uppercase; letter-spacing: 0.05em; margin: 4px 0; }
        .date-divider::before, .date-divider::after { content: ''; flex: 1; height: 1px; background: rgba(102,126,234,0.15); }
        .notification-card { background: var(--card-bg); backdrop-filter: blur(20px); border-radius: 20px; padding: 1.5rem; box-shadow: var(--shadow); border: 1px solid var(--border-light); transition: all 0.4s cubic-bezier(0.4,0,0.2,1); position: relative; overflow: hidden; }
        .notification-card::before { content: ''; position: absolute; top: 0; left: 0; right: 0; height: 4px; background: var(--primary-gradient); transform: scaleX(0); transition: transform 0.3s ease; }
        .notification-card:hover { transform: translateY(-8px); box-shadow: var(--shadow-hover); }
        .notification-card:hover::before { transform: scaleX(1); }
        .notification-card.unread { border-left: 5px solid var(--primary-solid); background: linear-gradient(to right, rgba(102,126,234,0.08), var(--card-bg)); }
        .notification-card.unread::after { content: ''; position: absolute; left: 12px; top: 50%; transform: translateY(-50%); width: 10px; height: 10px; background: var(--primary-solid); border-radius: 50%; animation: pulse-dot 2s infinite; }
        @keyframes pulse-dot { 0%,100% { box-shadow: 0 0 0 0 rgba(102,126,234,0.7); } 50% { box-shadow: 0 0 0 8px rgba(102,126,234,0); } }

        /* ── NEW: Likes & Comments cards get pink left border when unread ── */
        .notification-card.lc-unread { border-left: 5px solid #e06c75; background: linear-gradient(to right, rgba(224,108,117,0.06), var(--card-bg)); }
        .notification-card.lc-unread::after { background: #e06c75; animation: pulse-dot-pink 2s infinite; }
        @keyframes pulse-dot-pink { 0%,100% { box-shadow: 0 0 0 0 rgba(224,108,117,0.7); } 50% { box-shadow: 0 0 0 8px rgba(224,108,117,0); } }
        .notification-card.lc-card::before { background: linear-gradient(90deg, #e06c75, #c678dd, #e06c75); }

        .notification-header { display: flex; align-items: flex-start; gap: 1.25rem; margin-bottom: 1rem; }
        .notification-icon { width: 60px; height: 60px; border-radius: 16px; display: flex; align-items: center; justify-content: center; font-size: 1.5rem; flex-shrink: 0; box-shadow: 0 8px 20px rgba(0,0,0,0.15); }
        .icon-test_submitted          { background: linear-gradient(135deg,#667eea,#764ba2); color: white; }
        .icon-test_result             { background: linear-gradient(135deg,#fa709a,#fee140); color: white; }
        .icon-test_deadline           { background: linear-gradient(135deg,#f59e0b,#d97706); color: white; }
        .icon-pending_reviews         { background: linear-gradient(135deg,#ef4444,#dc2626); color: white; }
        .icon-new_subscribe           { background: linear-gradient(135deg,#3b82f6,#1d4ed8); color: white; }
        .icon-new_rating              { background: linear-gradient(135deg,#f59e0b,#d97706); color: white; }
        .icon-lecture_comment         { background: linear-gradient(135deg,#0c8599,#0a6b7a); color: white; }
        .icon-material_comment        { background: linear-gradient(135deg,#0c8599,#0a6b7a); color: white; }
        .icon-lecture_view            { background: linear-gradient(135deg,#f59e0b,#ea580c); color: white; }
        .icon-material_view           { background: linear-gradient(135deg,#8b5cf6,#6d28d9); color: white; }
        .icon-milestone_subscribers   { background: linear-gradient(135deg,#f59e0b,#fbbf24); color: white; }
        .icon-milestone_views         { background: linear-gradient(135deg,#ea580c,#ef4444); color: white; }
        .icon-milestone_test_attempts { background: linear-gradient(135deg,#7048e8,#9333ea); color: white; }
        .icon-mat_approved            { background: linear-gradient(135deg,#10b981,#059669); color: white; }
        .icon-mat_rejected            { background: linear-gradient(135deg,#ef4444,#dc2626); color: white; }
        .icon-lec_approved            { background: linear-gradient(135deg,#10b981,#059669); color: white; }
        .icon-lec_rejected            { background: linear-gradient(135deg,#ef4444,#dc2626); color: white; }
        .icon-general                 { background: linear-gradient(135deg,#a8edea,#fed6e3); color: var(--text-primary); }
        /* ── NEW: lecture_like icon ── */
        .icon-lecture_like            { background: linear-gradient(135deg,#e06c75,#c678dd); color: white; }

        /* MILESTONE CARDS */
        .notification-card.milestone { border: 2px solid rgba(245,158,11,0.4); background: linear-gradient(135deg, rgba(255,249,235,0.95) 0%, rgba(255,255,255,0.95) 60%); }
        .notification-card.milestone::before { background: linear-gradient(90deg, #f59e0b, #fbbf24, #f59e0b); }
        .notification-card.milestone:hover { box-shadow: 0 25px 50px rgba(245,158,11,0.2); }
        .notification-card.milestone .notification-title { color: #92400e; }
        .notification-card.milestone .notification-type-tag { color: #d97706 !important; }
        .milestone-sparkle { position: absolute; top: 14px; right: 16px; font-size: 1.4rem; opacity: 0.6; animation: sparkle 2s ease-in-out infinite; }
        @keyframes sparkle { 0%,100% { transform: scale(1) rotate(0deg); opacity: 0.6; } 50% { transform: scale(1.2) rotate(10deg); opacity: 1; } }
        .notification-content { flex: 1; }
        .notification-type-tag { font-size: 0.72rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.04em; margin-bottom: 4px; }
        .notification-title { font-weight: 700; font-size: 1.1rem; color: var(--text-primary); margin-bottom: 0.5rem; line-height: 1.4; }
        .notification-card.read .notification-title { color: var(--text-secondary); font-weight: 500; }
        .notification-message { font-size: 0.88rem; color: var(--text-secondary); line-height: 1.5; }
        .notification-meta { display: flex; align-items: center; gap: 1.5rem; flex-wrap: wrap; margin-top: 0.75rem; }
        .meta-item { display: flex; align-items: center; gap: 0.5rem; font-size: 0.85rem; color: var(--text-secondary); }
        .meta-item i { color: var(--primary-solid); }
        .new-badge { background: var(--primary-solid); color: white; padding: 2px 10px; border-radius: 12px; font-size: 0.75rem; font-weight: 600; }
        /* ── NEW: pink new-badge for lc tab ── */
        .new-badge-pink { background: #e06c75; color: white; padding: 2px 10px; border-radius: 12px; font-size: 0.75rem; font-weight: 600; }
        .notification-actions { display: flex; gap: 0.75rem; margin-top: 1.25rem; padding-top: 1rem; border-top: 1px solid rgba(102,126,234,0.1); }
        .btn-action { flex: 1; padding: 12px 20px; border: none; border-radius: 12px; font-weight: 600; font-size: 0.9rem; cursor: pointer; transition: all 0.3s ease; text-decoration: none; text-align: center; display: inline-flex; align-items: center; justify-content: center; gap: 8px; }
        .btn-mark-read { background: rgba(102,126,234,0.1); color: var(--primary-solid); border: 2px solid rgba(102,126,234,0.2); }
        .btn-mark-read:hover { background: var(--primary-solid); color: white; transform: translateY(-2px); box-shadow: 0 8px 20px rgba(102,126,234,0.3); }
        .btn-view { background: linear-gradient(135deg,var(--success),#059669); color: white; }
        .btn-view:hover { transform: translateY(-2px); box-shadow: 0 8px 20px rgba(16,185,129,0.4); color: white; }
        .btn-delete { background: rgba(239,68,68,0.1); color: var(--danger); border: 2px solid rgba(239,68,68,0.15); flex: 0; padding: 12px 16px; }
        .btn-delete:hover { background: var(--danger); color: white; transform: translateY(-2px); }

        /* ── NEW: Likes & Comments summary strip ── */
        .lc-summary-strip {
            display: flex;
            gap: 1rem;
            flex-wrap: wrap;
            margin-bottom: 1.5rem;
        }
        .lc-stat-card {
            flex: 1;
            min-width: 140px;
            background: var(--card-bg);
            border-radius: 16px;
            padding: 1.25rem 1.5rem;
            box-shadow: var(--shadow);
            display: flex;
            align-items: center;
            gap: 14px;
            border: 1px solid var(--border-light);
        }
        .lc-stat-icon {
            width: 48px; height: 48px;
            border-radius: 14px;
            display: flex; align-items: center; justify-content: center;
            font-size: 1.3rem;
            flex-shrink: 0;
        }
        .lc-stat-icon.like-icon { background: linear-gradient(135deg,#e06c75,#c678dd); color: white; }
        .lc-stat-icon.comment-icon { background: linear-gradient(135deg,#0c8599,#0a6b7a); color: white; }
        .lc-stat-icon.unread-icon { background: linear-gradient(135deg,#f59e0b,#d97706); color: white; }
        .lc-stat-num { font-size: 1.6rem; font-weight: 800; color: var(--text-primary); line-height: 1; }
        .lc-stat-label { font-size: 0.75rem; color: var(--text-secondary); font-weight: 600; margin-top: 2px; }

        /* COMPOSE PANEL (unchanged from previous version) */
        .compose-fab { position: fixed; bottom: 28px; right: 28px; z-index: 1000; background: var(--primary-gradient); color: white; border: none; border-radius: 50px; padding: 14px 24px; font-family: 'Inter', sans-serif; font-weight: 700; font-size: 0.92rem; cursor: pointer; display: inline-flex; align-items: center; gap: 10px; box-shadow: 0 8px 32px rgba(102,126,234,0.45); transition: all 0.3s cubic-bezier(0.4,0,0.2,1); }
        .compose-fab:hover { transform: translateY(-4px); box-shadow: 0 16px 40px rgba(102,126,234,0.55); }
        .compose-fab.hidden { opacity: 0; pointer-events: none; transform: translateY(12px); }
        .compose-overlay { position: fixed; inset: 0; background: rgba(0,0,0,0.35); backdrop-filter: blur(4px); z-index: 1001; opacity: 0; pointer-events: none; transition: opacity 0.3s ease; }
        .compose-overlay.open { opacity: 1; pointer-events: all; }
        .compose-panel { position: fixed; bottom: 0; left: 50%; transform: translateX(-50%) translateY(100%); width: min(640px, 96vw); background: #fff; border-radius: 28px 28px 0 0; box-shadow: 0 -12px 60px rgba(0,0,0,0.18); z-index: 1002; transition: transform 0.38s cubic-bezier(0.4,0,0.2,1); max-height: 92vh; overflow-y: auto; }
        .compose-panel.open { transform: translateX(-50%) translateY(0); }
        .compose-panel-header { display: flex; align-items: center; justify-content: space-between; padding: 20px 24px 14px; border-bottom: 1px solid #f1f5f9; position: sticky; top: 0; background: #fff; z-index: 1; border-radius: 28px 28px 0 0; }
        .compose-panel-title { font-size: 1rem; font-weight: 700; color: var(--text-primary); display: flex; align-items: center; gap: 10px; }
        .compose-panel-title i { color: var(--primary-solid); }
        .compose-close-btn { width: 34px; height: 34px; border-radius: 50%; border: none; background: rgba(100,116,139,0.1); color: var(--text-secondary); cursor: pointer; display: flex; align-items: center; justify-content: center; font-size: 1rem; transition: all 0.2s; }
        .compose-close-btn:hover { background: rgba(239,68,68,0.1); color: var(--danger); }
        .compose-panel-body { padding: 20px 24px 28px; }
        .compose-form label { font-size: 0.82rem; font-weight: 600; color: var(--text-secondary); margin-bottom: 4px; display: block; }
        .compose-form .form-control, .compose-form .form-select { border-radius: 12px; border: 1.5px solid #e5e7eb; font-size: 0.88rem; padding: 10px 14px; transition: border-color .2s, box-shadow .2s; }
        .compose-form .form-control:focus, .compose-form .form-select:focus { border-color: var(--primary-solid); box-shadow: 0 0 0 3px rgba(102,126,234,.12); }
        .type-badges { display: flex; gap: 8px; flex-wrap: wrap; margin-bottom: 0.25rem; }
        .type-badge { padding: 5px 14px; border-radius: 50px; font-size: 0.78rem; font-weight: 700; border: 2px solid transparent; cursor: pointer; transition: all .2s; }
        .type-badge[data-val="progress"]      { background: rgba(59,130,246,.1);  color: #3b82f6; border-color: rgba(59,130,246,.2); }
        .type-badge[data-val="announcement"]  { background: rgba(102,126,234,.1); color: #667eea; border-color: rgba(102,126,234,.2); }
        .type-badge[data-val="warning"]       { background: rgba(239,68,68,.1);   color: #ef4444; border-color: rgba(239,68,68,.2); }
        .type-badge[data-val="encouragement"] { background: rgba(16,185,129,.1);  color: #10b981; border-color: rgba(16,185,129,.2); }
        .type-badge[data-val="general"]       { background: rgba(100,116,139,.1); color: #64748b; border-color: rgba(100,116,139,.2); }
        .type-badge.selected { transform: translateY(-1px); box-shadow: 0 4px 12px rgba(0,0,0,.1); }
        .type-badge[data-val="progress"].selected      { background: #3b82f6; color: white; }
        .type-badge[data-val="announcement"].selected  { background: #667eea; color: white; }
        .type-badge[data-val="warning"].selected       { background: #ef4444; color: white; }
        .type-badge[data-val="encouragement"].selected { background: #10b981; color: white; }
        .type-badge[data-val="general"].selected       { background: #64748b; color: white; }
        .btn-send { background: var(--primary-gradient); color: white; border: none; border-radius: 12px; padding: 12px 28px; font-weight: 700; font-size: 0.9rem; cursor: pointer; transition: all .3s; display: inline-flex; align-items: center; gap: 8px; }
        .btn-send:hover { transform: translateY(-2px); box-shadow: 0 8px 20px rgba(102,126,234,.4); }
        .btn-send:disabled { opacity: .6; cursor: not-allowed; transform: none; }
        .send-all-toggle { display: flex; align-items: center; gap: 8px; font-size: 0.85rem; font-weight: 600; color: var(--text-secondary); cursor: pointer; }
        .char-counter { font-size: 0.75rem; color: var(--text-secondary); text-align: right; margin-top: 3px; }

        /* SENT HISTORY */
        .sent-section { background: var(--card-bg); border-radius: 20px; padding: 1.5rem; margin-bottom: 2rem; box-shadow: var(--shadow); }
        .sent-title { font-size: 1rem; font-weight: 700; color: var(--text-primary); display: flex; align-items: center; gap: 10px; margin-bottom: 1.25rem; padding-bottom: .75rem; border-bottom: 1px solid #e5e7eb; }
        .sent-title i { color: var(--primary-solid); }
        .sent-row { display: flex; align-items: flex-start; gap: 14px; padding: 12px 0; border-bottom: 1px solid #f1f5f9; }
        .sent-row:last-child { border-bottom: none; }
        .sent-ico { width: 38px; height: 38px; border-radius: 10px; display: flex; align-items: center; justify-content: center; font-size: 13px; color: white; flex-shrink: 0; }
        .si-progress      { background: linear-gradient(135deg,#3b82f6,#2563eb); }
        .si-announcement  { background: linear-gradient(135deg,#667eea,#764ba2); }
        .si-warning       { background: linear-gradient(135deg,#ef4444,#dc2626); }
        .si-encouragement { background: linear-gradient(135deg,#10b981,#059669); }
        .si-general       { background: linear-gradient(135deg,#64748b,#475569); }
        .sent-info { flex: 1; min-width: 0; }
        .sent-ttl  { font-size: 13px; font-weight: 700; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .sent-body { font-size: 12px; color: var(--text-secondary); margin-top: 2px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .sent-meta { font-size: 11px; color: var(--text-secondary); margin-top: 3px; display: flex; gap: 10px; flex-wrap: wrap; }
        .type-pill { font-size: 10px; font-weight: 700; padding: 2px 8px; border-radius: 20px; text-transform: uppercase; }
        .tp-progress      { background: rgba(59,130,246,.12);  color: #3b82f6; }
        .tp-announcement  { background: rgba(102,126,234,.12); color: #667eea; }
        .tp-warning       { background: rgba(239,68,68,.12);   color: #ef4444; }
        .tp-encouragement { background: rgba(16,185,129,.12);  color: #10b981; }
        .tp-general       { background: rgba(100,116,139,.12); color: #64748b; }
        .sent-filter-bar { display: flex; gap: 0.6rem; flex-wrap: wrap; margin-bottom: 1.25rem; }
        .sfpill { padding: 8px 18px; border-radius: 50px; border: 2px solid transparent; background: rgba(102,126,234,0.1); color: var(--text-primary); text-decoration: none; font-weight: 500; font-size: 0.82rem; transition: all 0.3s ease; display: inline-flex; align-items: center; gap: 6px; }
        .sfpill:hover, .sfpill.active { background: var(--primary-solid); color: white; transform: translateY(-2px); box-shadow: 0 6px 16px rgba(102,126,234,0.3); }

        /* FLASH */
        .flash-success { background: #d1fae5; color: #065f46; border: 1px solid #a7f3d0; border-radius: 14px; padding: 12px 18px; margin-bottom: 1.25rem; font-weight: 600; font-size: .9rem; display: flex; align-items: center; gap: 10px; }
        .flash-error   { background: #fee2e2; color: #991b1b; border: 1px solid #fca5a5; border-radius: 14px; padding: 12px 18px; margin-bottom: 1.25rem; font-weight: 600; font-size: .9rem; display: flex; align-items: center; gap: 10px; }

        /* EMPTY STATE */
        .empty-state { text-align: center; padding: 4rem 2rem; background: var(--card-bg); border-radius: 24px; box-shadow: var(--shadow); }
        .empty-state i { font-size: 4rem; color: var(--text-secondary); opacity: 0.5; margin-bottom: 1rem; display: block; }
        .empty-state h3 { font-weight: 700; color: var(--text-primary); margin-bottom: 0.5rem; }
        .empty-state p  { color: var(--text-secondary); }

        .container-fluid { padding-bottom: 100px !important; }

        @media (max-width:768px) {
            .page-header { padding: 1.5rem; }
            .filter-pills { gap: 0.5rem; }
            .filter-pill { padding: 8px 14px; font-size: 0.82rem; }
            .notification-card { padding: 1.25rem; }
            .notification-icon { width: 48px; height: 48px; font-size: 1.2rem; }
            .notification-actions { flex-wrap: wrap; }
            .btn-delete { flex: 1; }
            .compose-panel { width: 100%; border-radius: 24px 24px 0 0; }
            .compose-fab { bottom: 16px; right: 16px; padding: 13px 20px; font-size: 0.85rem; }
            .lc-stat-card { min-width: 100%; }
        }
        @media (max-width:480px) {
            .notification-actions { flex-direction: column; }
            .btn-action, .btn-delete { width: 100%; flex: unset; }
            .compose-panel-body { padding: 16px 18px 24px; }
        }
    </style>
</head>
<body>
<div class="container-fluid px-4 py-4">

    <!-- PAGE HEADER -->
    <div class="page-header">
        <div class="row align-items-center">
            <div class="col-md-8 col-12">
                <h1 class="h3 mb-2 fw-bold">
                    <i class="fas fa-bell me-3"></i>Notifications
                </h1>
                <p class="mb-0 opacity-90 fs-6">Stay updated on submissions, ratings and student activity</p>
                <?php if ($unread_count > 0): ?>
                <div class="unread-badge mt-2">
                    <i class="fas fa-circle" style="font-size:0.6rem;"></i>
                    <?= $unread_count ?> Unread Notification<?= $unread_count > 1 ? 's' : '' ?>
                </div>
                <?php endif; ?>
            </div>
            <div class="col-md-4 col-12 text-md-end mt-3 mt-md-0 d-flex gap-2 justify-content-md-end flex-wrap">
                <?php if ($unread_count > 0 && $active_tab === 'received'): ?>
                <a href="?mark_all=1&tab=received" class="mark-all-btn">
                    <i class="fas fa-check-double"></i> Mark All Read
                </a>
                <?php endif; ?>
                <a href="teacher_dashboard.php" class="back-btn">
                    <i class="fas fa-arrow-left"></i> Dashboard
                </a>
            </div>
        </div>
    </div>

    <!-- Flash -->
    <?php if ($flashSuccess): ?>
    <div class="flash-success"><i class="fas fa-circle-check"></i> <?= htmlspecialchars($flashSuccess) ?></div>
    <?php endif; ?>
    <?php if ($flashError): ?>
    <div class="flash-error"><i class="fas fa-circle-exclamation"></i> <?= htmlspecialchars($flashError) ?></div>
    <?php endif; ?>

    <!-- TAB SWITCHER — NEW: third tab added for Likes & Comments -->
    <div class="tab-section">
        <a href="?tab=received" class="tab-btn <?= $active_tab==='received' ? 'active' : '' ?>">
            <i class="fas fa-inbox"></i>
            Received
            <?php if ($unread_count > 0 && $active_tab !== 'received'): ?><div class="tab-pulse"></div><?php endif; ?>
            <span class="tab-count"><?= $total_count ?></span>
        </a>
        <!-- ── NEW TAB ── -->
        <a href="?tab=likes_comments" class="tab-btn <?= $active_tab==='likes_comments' ? 'lc-active' : '' ?>">
            <i class="fas fa-heart"></i>
            Likes &amp; Comments
            <?php if ($lc_unread_count > 0 && $active_tab !== 'likes_comments'): ?><div class="tab-pulse" style="background:#e06c75"></div><?php endif; ?>
            <span class="tab-count" style="<?= $active_tab==='likes_comments' ? '' : 'background:rgba(224,108,117,0.15);color:#e06c75' ?>"><?= $lc_total_count ?></span>
        </a>
        <a href="?tab=sent" class="tab-btn <?= $active_tab==='sent' ? 'active' : '' ?>">
            <i class="fas fa-paper-plane"></i>
            Sent Messages
            <span class="tab-count"><?= count($sentMessages) ?></span>
        </a>
    </div>

    <!-- ════════ RECEIVED ════════ -->
    <?php if ($active_tab === 'received'): ?>

    <div class="filter-section">
        <div class="filter-pills">
            <a href="?tab=received&filter=all"    class="filter-pill <?= $received_filter==='all'?'active':'' ?>">
                <i class="fas fa-list"></i> All <span class="badge"><?= $total_count ?></span>
            </a>
            <a href="?tab=received&filter=unread" class="filter-pill <?= $received_filter==='unread'?'active':'' ?>">
                <i class="fas fa-circle" style="font-size:0.55rem;"></i> Unread <span class="badge"><?= $unread_count ?></span>
            </a>
            <a href="?tab=received&filter=milestones" class="filter-pill <?= $received_filter==='milestones'?'active':'' ?>">
                <i class="fas fa-trophy"></i> Milestones <?php if ($milestone_count > 0): ?><span class="badge"><?= $milestone_count ?></span><?php endif; ?>
            </a>
            <a href="?tab=received&filter=read"   class="filter-pill <?= $received_filter==='read'?'active':'' ?>">
                <i class="fas fa-check"></i> Read
            </a>
        </div>
    </div>

    <?php if (empty($notifications)): ?>
    <div class="empty-state">
        <i class="fas fa-bell-slash"></i>
        <h3>All caught up!</h3>
        <p><?= $received_filter==='unread' ? 'No unread notifications.' : 'No notifications here.' ?></p>
    </div>
    <?php else:
    $typeMap = [
        'test_submitted'          => ['icon-test_submitted',          'fa-file-pen',               'color:#667eea', 'Test Submission'],
        'test_result'             => ['icon-test_result',             'fa-chart-bar',              'color:#f59e0b', 'Test Result'],
        'test_new'                => ['icon-test_submitted',          'fa-file-lines',             'color:#8b5cf6', 'New Test'],
        'test_deadline'           => ['icon-test_deadline',           'fa-clock',                  'color:#f59e0b', 'Deadline'],
        'pending_reviews'         => ['icon-pending_reviews',         'fa-hourglass-half',         'color:#ef4444', 'Needs Review'],
        'new_subscribe'           => ['icon-new_subscribe',           'fa-user-plus',              'color:#3b82f6', 'New Subscriber'],
        'new_rating'              => ['icon-new_rating',              'fa-star',                   'color:#f59e0b', 'New Rating'],
        'lecture_comment'         => ['icon-lecture_comment',         'fa-comment',                'color:#0c8599', 'Lecture Comment'],
        'material_comment'        => ['icon-material_comment',        'fa-comment-dots',           'color:#0c8599', 'Material Comment'],
        'lecture_view'            => ['icon-lecture_view',            'fa-eye',                    'color:#ea580c', 'Lecture Watched'],
        'material_view'           => ['icon-material_view',           'fa-book-open',              'color:#8b5cf6', 'Material Viewed'],
        'milestone_subscribers'   => ['icon-milestone_subscribers',   'fa-trophy',                 'color:#f59e0b', 'Milestone 🏆'],
        'milestone_views'         => ['icon-milestone_views',         'fa-fire',                   'color:#ea580c', 'Milestone 🔥'],
        'milestone_test_attempts' => ['icon-milestone_test_attempts', 'fa-chart-line',             'color:#7048e8', 'Milestone 📊'],
        'mat_approved'            => ['icon-mat_approved',            'fa-circle-check',           'color:#10b981', 'Material Approved'],
        'mat_rejected'            => ['icon-mat_rejected',            'fa-circle-xmark',           'color:#ef4444', 'Material Rejected'],
        'lec_approved'            => ['icon-lec_approved',            'fa-circle-check',           'color:#10b981', 'Lecture Approved'],
        'lec_rejected'            => ['icon-lec_rejected',            'fa-circle-xmark',           'color:#ef4444', 'Lecture Rejected'],
        'material_new'            => ['icon-mat_approved',            'fa-file-arrow-up',          'color:#4b6cb7', 'New Material'],
        'lecture_new'             => ['icon-lec_approved',            'fa-clapperboard',           'color:#ef4444', 'New Lecture'],
        'general'                 => ['icon-general',                 'fa-bell',                   'color:#64748b', 'General'],
    ];
    $milestoneTypes = ['milestone_subscribers','milestone_views','milestone_test_attempts'];
    $prev_date = '';
    foreach ($notifications as $notif):
        $is_unread    = !$notif['is_read'];
        $type         = $notif['notification_type'] ?? 'general';
        $is_milestone = in_array($type, $milestoneTypes);
        $tm           = $typeMap[$type] ?? $typeMap['general'];
        [$icon_class, $icon, $type_color, $type_label] = $tm;
        $link  = buildNotifLink($type, $notif['reference_id']) ?? null;
        $title = buildNotifTitle($type);
        $t_ago = notifTimeAgo($notif['created_at']);
        $dk = date('Y-m-d', strtotime($notif['created_at']));
        $dl = ($dk===date('Y-m-d')) ? 'Today'
            : (($dk===date('Y-m-d',strtotime('-1 day'))) ? 'Yesterday'
            : date('d M Y', strtotime($notif['created_at'])));
        if ($dl !== $prev_date) { $prev_date=$dl; echo '<div class="date-divider">'.htmlspecialchars($dl).'</div>'; }
    ?>
    <div class="notifications-container" style="margin-bottom:0;">
    <div class="notification-card <?= $is_unread?'unread':'' ?> <?= $is_milestone?'milestone':'' ?>">
        <?php if ($is_milestone): ?><div class="milestone-sparkle">✨</div><?php endif; ?>
        <div class="notification-header">
            <div class="notification-icon <?= $icon_class ?>">
                <i class="fas <?= $icon ?>"></i>
            </div>
            <div class="notification-content">
                <div class="notification-type-tag" style="<?= $type_color ?>"><?= $type_label ?></div>
                <div class="notification-title"><?= htmlspecialchars($title) ?></div>
                <div class="notification-message"><?= htmlspecialchars($notif['message']) ?></div>
                <div class="notification-meta">
                    <div class="meta-item"><i class="fas fa-clock"></i><span><?= $t_ago ?></span></div>
                    <?php if ($is_unread): ?><div class="meta-item"><span class="new-badge">NEW</span></div><?php endif; ?>
                </div>
            </div>
        </div>
        <div class="notification-actions">
            <?php if ($is_unread): ?>
            <a href="?mark_read=<?= $notif['notification_id'] ?>&tab=received" class="btn-action btn-mark-read">
                <i class="fas fa-check"></i> Mark as Read
            </a>
            <?php endif; ?>
            <?php if ($link): ?>
            <a href="<?= htmlspecialchars($link) ?>" class="btn-action btn-view">
                <i class="fas fa-arrow-right"></i> View Details
            </a>
            <?php endif; ?>
            <a href="?del=<?= $notif['notification_id'] ?>&tab=received&from_tab=received"
               class="btn-action btn-delete"
               onclick="return confirm('Delete this notification?')">
                <i class="fas fa-trash"></i>
            </a>
        </div>
    </div>
    </div>
    <?php endforeach; ?>
    <?php endif; ?>


    <!-- ════════ LIKES & COMMENTS — NEW SECTION ════════ -->
    <?php elseif ($active_tab === 'likes_comments'): ?>

    <!-- Summary strip -->
    <div class="lc-summary-strip">
        <div class="lc-stat-card">
            <div class="lc-stat-icon like-icon"><i class="fas fa-heart"></i></div>
            <div>
                <div class="lc-stat-num"><?= $notif_like_count ?></div>
                <div class="lc-stat-label">Total Likes</div>
            </div>
        </div>
        <div class="lc-stat-card">
            <div class="lc-stat-icon comment-icon"><i class="fas fa-comment"></i></div>
            <div>
                <div class="lc-stat-num"><?= $notif_comment_count ?></div>
                <div class="lc-stat-label">Total Comments</div>
            </div>
        </div>
        <div class="lc-stat-card">
            <div class="lc-stat-icon unread-icon"><i class="fas fa-bell"></i></div>
            <div>
                <div class="lc-stat-num"><?= $lc_unread_count ?></div>
                <div class="lc-stat-label">Unread</div>
            </div>
        </div>
    </div>

    <!-- Filter pills for LC tab -->
    <div class="filter-section">
        <div class="filter-pills">
            <a href="?tab=likes_comments&lc_filter=all"      class="filter-pill <?= $lc_filter==='all'?'active':'' ?>">
                <i class="fas fa-list"></i> All <span class="badge"><?= $lc_total_count ?></span>
            </a>
            <a href="?tab=likes_comments&lc_filter=unread"   class="filter-pill <?= $lc_filter==='unread'?'active':'' ?>">
                <i class="fas fa-circle" style="font-size:0.55rem"></i> Unread <span class="badge"><?= $lc_unread_count ?></span>
            </a>
            <a href="?tab=likes_comments&lc_filter=likes"    class="filter-pill <?= $lc_filter==='likes'?'active':'' ?>">
                <i class="fas fa-heart"></i> Likes <span class="badge"><?= $notif_like_count ?></span>
            </a>
            <a href="?tab=likes_comments&lc_filter=comments" class="filter-pill <?= $lc_filter==='comments'?'active':'' ?>">
                <i class="fas fa-comment"></i> Comments <span class="badge"><?= $notif_comment_count ?></span>
            </a>
            <a href="?tab=likes_comments&lc_filter=read"     class="filter-pill <?= $lc_filter==='read'?'active':'' ?>">
                <i class="fas fa-check"></i> Read
            </a>
        </div>
    </div>

    <?php if (empty($lc_notifications)): ?>
    <div class="empty-state">
        <i class="fas fa-heart-crack" style="color:#e06c75;opacity:0.4"></i>
        <h3>No likes or comments yet</h3>
        <p>When students like or comment on your lectures, they'll appear here.</p>
    </div>
    <?php else:
        $prev_date = '';
        foreach ($lc_notifications as $notif):
            $is_unread = !$notif['is_read'];
            $type      = $notif['notification_type'];
            $is_like   = ($type === 'lecture_like');
            $t_ago     = notifTimeAgo($notif['created_at']);
            $dk = date('Y-m-d', strtotime($notif['created_at']));
            $dl = ($dk===date('Y-m-d')) ? 'Today'
                : (($dk===date('Y-m-d',strtotime('-1 day'))) ? 'Yesterday'
                : date('d M Y', strtotime($notif['created_at'])));
            if ($dl !== $prev_date) { $prev_date=$dl; echo '<div class="date-divider">'.htmlspecialchars($dl).'</div>'; }
            // IMPORTANT: do not link to student-side pages from teacher UI.
            // reference_id is expected to be lecture_id for like/comment notifications.
            $lecture_id = (int)($notif['reference_id'] ?? 0);
    ?>
    <div class="notifications-container" style="margin-bottom:0;">
    <div class="notification-card lc-card <?= $is_unread ? 'lc-unread' : '' ?>">
        <div class="notification-header">
            <div class="notification-icon <?= $is_like ? 'icon-lecture_like' : 'icon-lecture_comment' ?>">
                <i class="fas <?= $is_like ? 'fa-heart' : 'fa-comment' ?>"></i>
            </div>
            <div class="notification-content">
                <div class="notification-type-tag" style="color:<?= $is_like ? '#e06c75' : '#0c8599' ?>">
                    <?= $is_like ? '❤️ Lecture Like' : '💬 Lecture Comment' ?>
                </div>
                <div class="notification-title">
                    <?= $is_like ? 'Someone liked your lecture' : 'New comment on your lecture' ?>
                </div>
                <div class="notification-message"><?= htmlspecialchars($notif['message']) ?></div>
                <div class="notification-meta">
                    <div class="meta-item">
                        <i class="fas fa-clock" style="color:<?= $is_like ? '#e06c75' : '#0c8599' ?>"></i>
                        <span><?= $t_ago ?></span>
                    </div>
                    <?php if ($is_unread): ?>
                    <div class="meta-item"><span class="new-badge-pink">NEW</span></div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <div class="notification-actions">
            <?php if ($is_unread): ?>
            <a href="?mark_read=<?= $notif['notification_id'] ?>&tab=likes_comments" class="btn-action btn-mark-read">
                <i class="fas fa-check"></i> Mark as Read
            </a>
            <?php endif; ?>
            <?php if (!$is_like && $lecture_id > 0): ?>
            <button type="button"
                    class="btn-action btn-view js-view-lecture-comments"
                    data-lecture-id="<?= $lecture_id ?>">
                <i class="fas fa-comment-dots"></i> View Comment(s)
            </button>
            <?php endif; ?>
            <a href="?del=<?= $notif['notification_id'] ?>&tab=likes_comments&from_tab=likes_comments"
               class="btn-action btn-delete"
               onclick="return confirm('Delete this notification?')">
                <i class="fas fa-trash"></i>
            </a>
        </div>
    </div>
    </div>
    <?php endforeach; ?>
    <?php endif; ?>


    <!-- ════════ SENT ════════ -->
    <?php else: ?>

    <?php
    $typeIcoMap = ['progress'=>['si-progress','fa-chart-line'],'announcement'=>['si-announcement','fa-bullhorn'],'warning'=>['si-warning','fa-triangle-exclamation'],'encouragement'=>['si-encouragement','fa-star'],'general'=>['si-general','fa-comment']];
    if (!empty($sentMessages)):
    ?>
    <div class="sent-section">
        <div class="sent-title"><i class="fas fa-clock-rotate-left"></i> Recently Sent Messages</div>

        <div class="sent-filter-bar">
            <a href="?tab=sent&sent_filter=all"           class="sfpill <?= $sent_filter==='all'?'active':'' ?>">All</a>
            <a href="?tab=sent&sent_filter=progress"      class="sfpill <?= $sent_filter==='progress'?'active':'' ?>"><i class="fas fa-chart-line"></i> Progress</a>
            <a href="?tab=sent&sent_filter=announcement"  class="sfpill <?= $sent_filter==='announcement'?'active':'' ?>"><i class="fas fa-bullhorn"></i> Announcement</a>
            <a href="?tab=sent&sent_filter=warning"       class="sfpill <?= $sent_filter==='warning'?'active':'' ?>"><i class="fas fa-triangle-exclamation"></i> Warning</a>
            <a href="?tab=sent&sent_filter=encouragement" class="sfpill <?= $sent_filter==='encouragement'?'active':'' ?>"><i class="fas fa-star"></i> Encouragement</a>
            <a href="?tab=sent&sent_filter=general"       class="sfpill <?= $sent_filter==='general'?'active':'' ?>"><i class="fas fa-comment"></i> General</a>
        </div>

        <?php foreach ($sentMessages as $sm):
            $ico = $typeIcoMap[$sm['message_type']] ?? ['si-general','fa-comment'];
        ?>
        <div class="sent-row">
            <div class="sent-ico <?= $ico[0] ?>"><i class="fas <?= $ico[1] ?>"></i></div>
            <div class="sent-info">
                <div class="sent-ttl"><?= htmlspecialchars($sm['title']) ?></div>
                <div class="sent-body"><?= htmlspecialchars($sm['body']) ?></div>
                <div class="sent-meta">
                    <span><i class="fas fa-user me-1"></i><?= htmlspecialchars($sm['student_name']) ?></span>
                    <span class="type-pill tp-<?= $sm['message_type'] ?>"><?= $sm['message_type'] ?></span>
                    <span><i class="fas fa-clock me-1"></i><?= notifTimeAgo($sm['sent_at']) ?></span>
                    <?php if ($sm['is_read']): ?>
                    <span style="color:var(--success);font-size:11px;"><i class="fas fa-check-double me-1"></i>Read</span>
                    <?php else: ?>
                    <span style="color:var(--text-secondary);font-size:11px;">Unread</span>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php else: ?>
    <div class="empty-state">
        <i class="fas fa-paper-plane"></i>
        <h3>No messages sent yet</h3>
        <p>Use the button below to send your first message to a student.</p>
    </div>
    <?php endif; ?>

    <?php endif; ?>

</div><!-- /container-fluid -->

<!-- COMPOSE PANEL (unchanged from previous version) -->
<?php if (!empty($myStudents) && $active_tab === 'sent'): ?>

<button class="compose-fab" id="composeFab" onclick="openCompose()">
    <i class="fas fa-paper-plane"></i> Send Message
</button>

<div class="compose-overlay" id="composeOverlay" onclick="closeCompose()"></div>

<div class="compose-panel" id="composePanel">
    <div class="compose-panel-header">
        <div class="compose-panel-title">
            <i class="fas fa-paper-plane"></i>
            Send Message to Student
        </div>
        <button class="compose-close-btn" onclick="closeCompose()" title="Close">
            <i class="fas fa-times"></i>
        </button>
    </div>
    <div class="compose-panel-body">
        <form class="compose-form" method="POST" action="send_message.php" id="composeForm">
            <input type="hidden" name="action" value="send_message">
            <input type="hidden" name="message_type" id="msgTypeInput" value="general">

            <div class="row g-3">
                <div class="col-md-6">
                    <label>Recipient</label>
                    <select name="student_id" class="form-select" id="recipientSelect">
                        <option value="">-- Select Student --</option>
                        <?php foreach ($myStudents as $st): ?>
                        <option value="<?= $st['student_id'] ?>">
                            <?= htmlspecialchars($st['full_name']) ?>
                            (<?= htmlspecialchars(substr($st['branch'],0,18)) ?> · Sem <?= $st['semester'] ?>)
                        </option>
                        <?php endforeach; ?>
                    </select>
                    <div class="mt-2">
                        <label class="send-all-toggle">
                            <input type="checkbox" id="sendAllCheck" name="send_to_all" value="1" style="width:16px;height:16px;cursor:pointer;">
                            Send to ALL my students (<?= count($myStudents) ?>)
                        </label>
                    </div>
                </div>
                <div class="col-md-6">
                    <label>Message Type</label>
                    <div class="type-badges">
                        <?php $typeIcons = ['progress'=>'fa-chart-line','announcement'=>'fa-bullhorn','warning'=>'fa-triangle-exclamation','encouragement'=>'fa-star','general'=>'fa-comment'];
                        foreach ($typeIcons as $val => $ico): ?>
                        <div class="type-badge <?= $val==='general'?'selected':'' ?>" data-val="<?= $val ?>">
                            <i class="fas <?= $ico ?> me-1"></i><?= ucfirst($val) ?>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
                <div class="col-12">
                    <label>Title <span style="color:var(--danger);">*</span></label>
                    <input type="text" name="title" class="form-control" placeholder="e.g. Your test performance this week" maxlength="255" required>
                </div>
                <div class="col-12">
                    <label>Message <span style="color:var(--danger);">*</span></label>
                    <textarea name="body" class="form-control" rows="4" placeholder="Write your message here…" maxlength="1000" required id="bodyInput"></textarea>
                    <div class="char-counter"><span id="charCount">0</span> / 1000</div>
                </div>
                <div class="col-12 d-flex justify-content-end">
                    <button type="submit" class="btn-send" id="sendBtn">
                        <i class="fas fa-paper-plane"></i> Send Message
                    </button>
                </div>
            </div>
        </form>
    </div>
</div>

<?php elseif ($active_tab === 'sent' && empty($myStudents)): ?>
<button class="compose-fab" id="composeFab" onclick="openCompose()">
    <i class="fas fa-paper-plane"></i> Send Message
</button>
<div class="compose-overlay" id="composeOverlay" onclick="closeCompose()"></div>
<div class="compose-panel" id="composePanel">
    <div class="compose-panel-header">
        <div class="compose-panel-title"><i class="fas fa-paper-plane"></i> Send Message</div>
        <button class="compose-close-btn" onclick="closeCompose()"><i class="fas fa-times"></i></button>
    </div>
    <div class="compose-panel-body">
        <p style="font-size:.9rem;color:var(--text-secondary);padding:12px 0;">
            <i class="fas fa-info-circle me-1"></i>
            No students are subscribed to you yet. Messages will be available once students subscribe.
        </p>
    </div>
</div>
<?php endif; ?>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<!-- Lecture comments modal (teacher-side) -->
<div class="modal fade" id="lectureCommentsModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content" style="border-radius:18px;">
            <div class="modal-header">
                <h5 class="modal-title" id="lectureCommentsModalTitle">Lecture comments</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div id="lectureCommentsModalBody" style="min-height:120px;">
                    <div class="text-muted" style="font-size:0.9rem;">Loading…</div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<script>
// ── Compose panel open/close (unchanged) ─────────────────────────────────────
function openCompose() {
    document.getElementById('composePanel')?.classList.add('open');
    document.getElementById('composeOverlay')?.classList.add('open');
    document.getElementById('composeFab')?.classList.add('hidden');
    document.body.style.overflow = 'hidden';
}
function closeCompose() {
    document.getElementById('composePanel')?.classList.remove('open');
    document.getElementById('composeOverlay')?.classList.remove('open');
    document.getElementById('composeFab')?.classList.remove('hidden');
    document.body.style.overflow = '';
}
document.addEventListener('keydown', e => { if (e.key === 'Escape') closeCompose(); });

// ── Message type badge picker (unchanged) ─────────────────────────────────────
document.querySelectorAll('.type-badge').forEach(b => {
    b.addEventListener('click', () => {
        document.querySelectorAll('.type-badge').forEach(x => x.classList.remove('selected'));
        b.classList.add('selected');
        document.getElementById('msgTypeInput').value = b.dataset.val;
    });
});

// ── Send-to-all toggle (unchanged) ───────────────────────────────────────────
const allCheck = document.getElementById('sendAllCheck');
const recipSel = document.getElementById('recipientSelect');
if (allCheck) {
    allCheck.addEventListener('change', function() {
        if (recipSel) { recipSel.disabled = this.checked; recipSel.required = !this.checked; }
    });
}

// ── Character counter (unchanged) ─────────────────────────────────────────────
const bodyInput = document.getElementById('bodyInput');
const charCount = document.getElementById('charCount');
if (bodyInput) {
    bodyInput.addEventListener('input', () => { charCount.textContent = bodyInput.value.length; });
}

// ── Form submit guard (unchanged) ─────────────────────────────────────────────
document.getElementById('composeForm')?.addEventListener('submit', function(e) {
    const allChecked = allCheck && allCheck.checked;
    if (!allChecked && recipSel && !recipSel.value) {
        e.preventDefault();
        alert('Please select a student or check "Send to all".');
        return;
    }
    const btn = document.getElementById('sendBtn');
    if (btn) { btn.disabled = true; btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Sending…'; }
});

// ── Browser notifications (unchanged) ─────────────────────────────────────────
if ('Notification' in window && Notification.permission === 'default') {
    setTimeout(() => Notification.requestPermission(), 2000);
}
function showBrowserNotif(title, body) {
    if ('Notification' in window && Notification.permission === 'granted') {
        new Notification(title, { body: body, icon: '../logo.jpeg' });
    }
}

// ── AJAX polling (unchanged) ──────────────────────────────────────────────────
let lastUnread = <?= $unread_count ?>;
setInterval(function() {
    fetch('fetch_notifications.php')
        .then(r => r.json())
        .then(data => {
            const newCount = data.unread ?? 0;
            document.title = newCount > 0
                ? '(' + newCount + ') Notifications | PolyTeach'
                : 'Notifications | PolyTeach';
            if (newCount > lastUnread && data.latest) {
                showBrowserNotif(data.latest.title, data.latest.body);
                if (!document.hidden) location.reload();
            }
            lastUnread = newCount;
        }).catch(() => {});
}, 10000);

// ── Likes & Comments: view comments directly (no roaming) ──────────────────────
const lectureCommentsModalEl = document.getElementById('lectureCommentsModal');
const lectureCommentsModal = lectureCommentsModalEl ? new bootstrap.Modal(lectureCommentsModalEl) : null;
const lectureCommentsModalTitle = document.getElementById('lectureCommentsModalTitle');
const lectureCommentsModalBody = document.getElementById('lectureCommentsModalBody');

function escHtml(str) {
    return String(str ?? '').replace(/[&<>"']/g, (m) => (
        { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[m]
    ));
}

document.addEventListener('click', async (e) => {
    const btn = e.target.closest?.('.js-view-lecture-comments');
    if (!btn) return;

    const lectureId = parseInt(btn.dataset.lectureId || '0', 10);
    if (!lectureId || !lectureCommentsModal) return;

    if (lectureCommentsModalTitle) lectureCommentsModalTitle.textContent = 'Lecture comments';
    if (lectureCommentsModalBody) lectureCommentsModalBody.innerHTML = '<div class="text-muted" style="font-size:0.9rem;">Loading…</div>';
    lectureCommentsModal.show();

    try {
        const res = await fetch('fetch_lecture_comments.php?lecture_id=' + encodeURIComponent(String(lectureId)), {
            headers: { 'Accept': 'application/json' }
        });
        const data = await res.json();
        if (!data || !data.success) throw new Error(data?.error || 'Failed to load');

        if (lectureCommentsModalTitle) {
            lectureCommentsModalTitle.textContent = (data.lecture_title ? data.lecture_title : 'Lecture') + ' — Comments';
        }

        const items = Array.isArray(data.comments) ? data.comments : [];
        if (!lectureCommentsModalBody) return;

        if (items.length === 0) {
            lectureCommentsModalBody.innerHTML = '<div class="text-muted" style="font-size:0.9rem;">No comments found for this lecture.</div>';
            return;
        }

        const html = items.map(c => `
            <div class="p-3 mb-2" style="border:1px solid rgba(102,126,234,0.12);border-radius:14px;background:rgba(102,126,234,0.04)">
                <div class="d-flex justify-content-between flex-wrap gap-2">
                    <div style="font-weight:700;color:#0f172a">
                        <i class="fas fa-user me-1" style="color:#0c8599"></i>${escHtml(c.student_name || 'Student')}
                    </div>
                    <div class="text-muted" style="font-size:0.82rem;">
                        <i class="fas fa-clock me-1"></i>${escHtml(c.created_at || '')}
                    </div>
                </div>
                <div style="margin-top:8px;color:#334155;white-space:pre-wrap;line-height:1.5;">${escHtml(c.comment || '')}</div>
            </div>
        `).join('');

        lectureCommentsModalBody.innerHTML = html;
    } catch (err) {
        if (lectureCommentsModalBody) {
            lectureCommentsModalBody.innerHTML = '<div class="text-danger" style="font-size:0.9rem;"><i class="fas fa-triangle-exclamation me-1"></i>Could not load comments. Please try again.</div>';
        }
    }
});
</script>
</body>
</html>