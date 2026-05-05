<?php
/**
 * students/faculty_channels.php — FIXED VERSION
 *
 * FIX: In the AJAX subscribe block, we now correctly check $s->affected_rows === 1
 * BEFORE calling $s->close(). Previously the close() wiped affected_rows,
 * so the check always failed and triggerNewSubscribe() never fired.
 *
 * Everything else — UI, CSS, all queries, JS, pagination — IDENTICAL.
 */
ini_set('display_errors', 1);
error_reporting(E_ALL);

session_start();
if (!isset($_SESSION['student_id']) || !isset($_SESSION['student_name'])) {
    header("Location: student_login.php");
    exit;
}

$student_id   = $_SESSION['student_id'];
$student_name = $_SESSION['student_name'];

include "../config.php";
include "../teacher/notify_helper.php";

// ── AJAX ──────────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    header('Content-Type: application/json');
    $tid = (int)$_POST['teacher_id'];

    if ($_POST['action'] === 'subscribe') {
        $s = $conn->prepare("INSERT IGNORE INTO teacher_subscriptions (student_id, teacher_id) VALUES (?,?)");
        $s->bind_param("ii", $student_id, $tid);
        $ok = $s->execute();

        // FIX: capture affected_rows BEFORE close() — close() resets it to 0
        $is_new_sub = ($s->affected_rows === 1);
        $s->close();

        // Only notify on a genuine new subscription, not a duplicate IGNORE
        if ($ok && $is_new_sub) {
            triggerNewSubscribe($conn, $tid, $student_name);
        }

        echo json_encode(['success' => $ok]);

    } elseif ($_POST['action'] === 'unsubscribe') {
        $s = $conn->prepare("DELETE FROM teacher_subscriptions WHERE student_id=? AND teacher_id=?");
        $s->bind_param("ii", $student_id, $tid);
        $ok = $s->execute();
        $s->close();
        echo json_encode(['success' => $ok]);
    }
    exit;
}

// ── STUDENT PROFILE ───────────────────────────────────────────────────────────
$stmt = $conn->prepare("SELECT branch, semester FROM students WHERE student_id = ?");
$stmt->bind_param("i", $student_id);
$stmt->execute();
$si               = $stmt->get_result()->fetch_assoc();
$stmt->close();
$student_branch   = $si['branch']   ?? '';
$student_semester = (int)($si['semester'] ?? 0);

// ── PARAMS ────────────────────────────────────────────────────────────────────
$tab    = in_array($_GET['tab']    ?? 'lectures', ['lectures','notes','papers'])   ? ($_GET['tab']    ?? 'lectures') : 'lectures';
$filter = in_array($_GET['filter'] ?? 'for_you',  ['for_you','all','subscribed']) ? ($_GET['filter'] ?? 'for_you')  : 'for_you';
$search = trim($_GET['search'] ?? '');
$page   = max(1, (int)($_GET['page'] ?? 1));
$limit  = 12;
$offset = ($page - 1) * $limit;

// ── BRANCH → SUBJECTS ─────────────────────────────────────────────────────────
$branch_id        = 0;
$student_subjects = [];
if ($student_branch) {
    $b = $conn->prepare("SELECT branch_id FROM branches WHERE branch_name = ?");
    $b->bind_param("s", $student_branch);
    $b->execute();
    $br = $b->get_result()->fetch_assoc();
    $b->close();
    $branch_id = $br ? (int)$br['branch_id'] : 0;
}
if ($branch_id && $student_semester) {
    $ss = $conn->prepare("SELECT subject_id FROM branch_subjects WHERE branch_id=? AND semester=?");
    $ss->bind_param("ii", $branch_id, $student_semester);
    $ss->execute();
    $sr = $ss->get_result();
    while ($r = $sr->fetch_assoc()) $student_subjects[] = (int)$r['subject_id'];
    $ss->close();
}
$subject_in       = $student_subjects ? implode(',', $student_subjects) : '0';
$profile_complete = $student_branch && $student_semester;

// ── FETCH ─────────────────────────────────────────────────────────────────────
$items = []; $total_items = 0;

if ($tab === 'lectures') {
    $params = [$student_id]; $types = "i";
    $extra  = " AND l.status='approved'";
    if ($filter === 'for_you' && $subject_in !== '0') $extra .= " AND sm.subject_id IN ($subject_in)";
    elseif ($filter === 'subscribed')                 $extra .= " AND ts.id IS NOT NULL";
    if ($search !== '') {
        $like   = "%$search%";
        $extra .= " AND (l.title LIKE ? OR t.full_name LIKE ? OR COALESCE(t.display_name,'') LIKE ?)";
        $params[] = $like; $params[] = $like; $params[] = $like; $types .= "sss";
    }
    $base = "FROM lectures l
             JOIN teachers t ON l.teacher_id=t.teacher_id
             JOIN subjects_master sm ON l.subject_id=sm.subject_id
             LEFT JOIN teacher_subscriptions ts ON t.teacher_id=ts.teacher_id AND ts.student_id=?
             LEFT JOIN (SELECT lecture_id, COUNT(*) AS views FROM lecture_views GROUP BY lecture_id) lv
               ON l.lecture_id=lv.lecture_id
             WHERE 1=1 $extra";

    $cstmt = $conn->prepare("SELECT COUNT(*) AS total $base");
    $cstmt->bind_param($types, ...$params);
    $cstmt->execute();
    $total_items = (int)$cstmt->get_result()->fetch_assoc()['total'];
    $cstmt->close();

    $qp = $params; $qt = $types . "ii"; $qp[] = $limit; $qp[] = $offset;
    $stmt = $conn->prepare("SELECT l.lecture_id AS item_id, l.title AS item_title,
        l.video_url, l.created_at, t.full_name AS teacher_name,
        COALESCE(t.display_name,'') AS display_name, t.teacher_id,
        COALESCE(t.profile_picture,'') AS teacher_pic,
        sm.subject_name, COALESCE(lv.views,0) AS views,
        COALESCE(ts.id,0) AS subscribed
        $base ORDER BY l.created_at DESC LIMIT ? OFFSET ?");
    $stmt->bind_param($qt, ...$qp);
    $stmt->execute();
    $items = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

} else {
    $params = [$student_id]; $types = "i";
    $mat_cond = ($tab === 'notes')
        ? "AND (m.material_type='notes' OR m.material_type IS NULL OR m.material_type='')"
        : "AND m.material_type='sample_paper'";
    $extra = " AND m.status='approved' $mat_cond";
    if ($filter === 'for_you' && $subject_in !== '0') $extra .= " AND sm.subject_id IN ($subject_in)";
    elseif ($filter === 'subscribed')                 $extra .= " AND ts.id IS NOT NULL";
    if ($search !== '') {
        $like   = "%$search%";
        $extra .= " AND (m.title LIKE ? OR t.full_name LIKE ? OR COALESCE(t.display_name,'') LIKE ?)";
        $params[] = $like; $params[] = $like; $params[] = $like; $types .= "sss";
    }
    $base = "FROM materials m
             JOIN teachers t ON m.teacher_id=t.teacher_id
             JOIN subjects_master sm ON m.subject_id=sm.subject_id
             LEFT JOIN teacher_subscriptions ts ON t.teacher_id=ts.teacher_id AND ts.student_id=?
             WHERE 1=1 $extra";

    $cstmt = $conn->prepare("SELECT COUNT(*) AS total $base");
    $cstmt->bind_param($types, ...$params);
    $cstmt->execute();
    $total_items = (int)$cstmt->get_result()->fetch_assoc()['total'];
    $cstmt->close();

    $qp = $params; $qt = $types . "ii"; $qp[] = $limit; $qp[] = $offset;
    $stmt = $conn->prepare("SELECT m.material_id AS item_id, m.title AS item_title,
        m.file_path, m.file_type, m.created_at, t.full_name AS teacher_name,
        COALESCE(t.display_name,'') AS display_name, t.teacher_id,
        COALESCE(t.profile_picture,'') AS teacher_pic,
        sm.subject_name, COALESCE(ts.id,0) AS subscribed
        $base ORDER BY m.created_at DESC LIMIT ? OFFSET ?");
    $stmt->bind_param($qt, ...$qp);
    $stmt->execute();
    $items = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
}

$total_pages = max(1, ceil($total_items / $limit));

// ── HELPERS ───────────────────────────────────────────────────────────────────
function ytThumb($url) {
    preg_match('/(?:v=|youtu\.be\/|embed\/)([a-zA-Z0-9_-]{11})/', $url ?? '', $m);
    return isset($m[1]) ? "https://img.youtube.com/vi/{$m[1]}/mqdefault.jpg" : '';
}
function timeAgo($date) {
    $d = time() - strtotime($date);
    if ($d < 60)     return 'Just now';
    if ($d < 3600)   return floor($d/60).'m ago';
    if ($d < 86400)  return floor($d/3600).'h ago';
    if ($d < 604800) return floor($d/86400).'d ago';
    return floor($d/2592000).'mo ago';
}
function teacherLabel($r) { return !empty($r['display_name']) ? $r['display_name'] : $r['teacher_name']; }
function initials($n) {
    $w = explode(' ', trim($n));
    return strtoupper(substr(implode('', array_map(fn($x) => $x[0] ?? '', $w)), 0, 2));
}
$qs = "?tab=$tab&filter=$filter" . ($search ? '&search='.urlencode($search) : '');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Faculty Channels | PolyTeach</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
<style>
:root {
    --primary-gradient: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
    --primary-solid:    #667eea;
    --bg-primary:       #f8fafc;
    --card-bg:          rgba(255,255,255,0.95);
    --border-light:     rgba(255,255,255,0.2);
    --text-primary:     #1e293b;
    --text-secondary:   #64748b;
    --success:          #10b981;
    --shadow:           0 20px 25px -5px rgba(0,0,0,0.1), 0 10px 10px -5px rgba(0,0,0,0.04);
    --shadow-hover:     0 25px 50px -12px rgba(0,0,0,0.25);
}
*, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
body { font-family: 'Inter', sans-serif; background: linear-gradient(135deg, var(--bg-primary) 0%, #e2e8f0 100%); color: var(--text-primary); min-height: 100vh; }

.page-header {
    background: var(--primary-gradient); color: white;
    padding: 2rem; border-radius: 24px; margin-bottom: 2rem;
    box-shadow: var(--shadow); position: relative; overflow: hidden;
}
.page-header::before {
    content: ''; position: absolute; top: 0; left: 0; right: 0; height: 4px;
    background: linear-gradient(90deg, transparent, rgba(255,255,255,0.5), transparent);
    animation: shimmer 3s infinite;
}
@keyframes shimmer { 0%{transform:translateX(-100%)} 100%{transform:translateX(100%)} }
.back-btn {
    background: rgba(255,255,255,0.2); backdrop-filter: blur(10px);
    border: 1px solid rgba(255,255,255,0.3); color: white;
    padding: 12px 24px; border-radius: 50px; text-decoration: none;
    font-weight: 500; display: inline-flex; align-items: center; gap: 8px;
    transition: all 0.3s;
}
.back-btn:hover { background: rgba(255,255,255,0.9); color: var(--primary-solid); transform: translateY(-2px); box-shadow: 0 10px 20px rgba(0,0,0,0.2); }

.filter-section {
    background: var(--card-bg); backdrop-filter: blur(20px);
    border-radius: 20px; padding: 1.5rem;
    margin-bottom: 2rem; box-shadow: var(--shadow);
}
.filter-pills { display: flex; gap: 0.75rem; flex-wrap: wrap; align-items: center; }
.filter-pill {
    padding: 10px 20px; border-radius: 50px;
    background: rgba(102,126,234,0.1); border: 2px solid transparent;
    color: var(--text-primary); text-decoration: none;
    font-weight: 500; font-size: 0.9rem;
    display: inline-flex; align-items: center; gap: 8px;
    transition: all 0.3s;
}
.filter-pill:hover, .filter-pill.active {
    background: var(--primary-solid); color: white;
    transform: translateY(-2px); box-shadow: 0 8px 20px rgba(102,126,234,0.3);
}

.search-box { position: relative; max-width: 480px; }
.search-box input {
    width: 100%; padding: 12px 20px 12px 44px;
    border: 2px solid rgba(102,126,234,0.2); border-radius: 50px;
    font-size: 0.9rem; background: rgba(255,255,255,0.8);
    outline: none; transition: all 0.3s; font-family: 'Inter', sans-serif;
}
.search-box input:focus { border-color: var(--primary-solid); box-shadow: 0 0 0 4px rgba(102,126,234,0.1); background: white; }
.search-box .si { position: absolute; left: 16px; top: 50%; transform: translateY(-50%); color: var(--text-secondary); font-size: 13px; pointer-events: none; }

.tab-bar { display: flex; gap: 4px; border-bottom: 2px solid rgba(102,126,234,0.1); margin-bottom: 1.5rem; overflow-x: auto; }
.tab-btn {
    padding: 12px 22px; font-size: 0.92rem; font-weight: 600;
    color: var(--text-secondary); text-decoration: none;
    display: inline-flex; align-items: center; gap: 8px;
    border-bottom: 3px solid transparent; margin-bottom: -2px;
    transition: all 0.2s; border-radius: 12px 12px 0 0; white-space: nowrap;
}
.tab-btn:hover { color: var(--text-primary); background: rgba(102,126,234,0.06); }
.tab-btn.active { color: var(--primary-solid); border-bottom-color: var(--primary-solid); }
.tab-count { background: rgba(102,126,234,0.1); color: var(--text-secondary); font-size: 11px; padding: 2px 8px; border-radius: 99px; font-weight: 600; }
.tab-btn.active .tab-count { background: rgba(102,126,234,0.15); color: var(--primary-solid); }

.section-header { display: flex; align-items: center; justify-content: space-between; margin-bottom: 1.5rem; flex-wrap: wrap; gap: 10px; }
.section-header h3 { font-size: 1rem; font-weight: 700; margin: 0; display: flex; align-items: center; gap: 8px; }
.persona-badge { background: rgba(102,126,234,0.1); color: var(--primary-solid); font-size: 0.75rem; font-weight: 600; padding: 3px 10px; border-radius: 99px; }
.result-count { font-size: 0.85rem; color: var(--text-secondary); }

.profile-alert {
    background: #fff7ed; border: 1px solid #fed7aa; border-radius: 14px;
    padding: 12px 16px; font-size: 0.875rem; color: #9a3412;
    display: flex; align-items: center; gap: 10px; margin-bottom: 1.5rem;
}
.profile-alert a { color: var(--primary-solid); font-weight: 600; }

.content-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(300px, 1fr)); gap: 1.5rem; }

.video-card {
    background: var(--card-bg); border-radius: 20px; overflow: hidden;
    box-shadow: var(--shadow); border: 1px solid var(--border-light);
    transition: all 0.4s cubic-bezier(0.4,0,0.2,1);
    cursor: pointer; position: relative; display: flex; flex-direction: column;
    animation: fadeUp 0.35s ease both;
}
.video-card:hover { transform: translateY(-10px) scale(1.02); box-shadow: var(--shadow-hover); border-color: var(--primary-solid); }
@keyframes fadeUp { from{opacity:0;transform:translateY(14px)} to{opacity:1;transform:translateY(0)} }

.video-thumbnail {
    position: relative; height: 175px;
    background: linear-gradient(45deg, #f0f2ff, #e8ecff);
    overflow: hidden; display: flex; align-items: center; justify-content: center;
}
.video-thumbnail img { width: 100%; height: 100%; object-fit: cover; transition: transform 0.4s; }
.video-card:hover .video-thumbnail img { transform: scale(1.05); }
.no-thumb { color: rgba(102,126,234,0.4); font-size: 3rem; }
.play-overlay { position: absolute; inset: 0; background: transparent; transition: background 0.3s; display: flex; align-items: center; justify-content: center; }
.video-card:hover .play-overlay { background: rgba(0,0,0,0.28); }
.play-btn { width: 46px; height: 46px; border-radius: 50%; background: rgba(255,255,255,0.95); display: flex; align-items: center; justify-content: center; font-size: 15px; opacity: 0; transform: scale(0.7); transition: all 0.25s; box-shadow: 0 4px 16px rgba(0,0,0,0.25); }
.video-card:hover .play-btn { opacity: 1; transform: scale(1); }

.subject-tag { position: absolute; bottom: 8px; left: 8px; background: rgba(0,0,0,0.62); color: white; font-size: 10px; font-weight: 600; padding: 3px 9px; border-radius: 99px; max-width: 140px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.sub-btn { position: absolute; top: 8px; right: 8px; padding: 4px 11px; border-radius: 99px; font-size: 11px; font-weight: 700; border: none; cursor: pointer; opacity: 0; transform: translateY(-6px); transition: all 0.2s; background: var(--primary-gradient); color: white; }
.video-card:hover .sub-btn, .material-card:hover .sub-btn { opacity: 1; transform: translateY(0); }
.sub-btn.subscribed { background: rgba(100,116,139,0.8); }

.video-info { padding: 1.2rem 1.25rem 1.25rem; flex: 1; display: flex; flex-direction: column; gap: 10px; }
.video-title { font-weight: 600; font-size: 1rem; line-height: 1.4; overflow: hidden; max-height: 2.8em; text-overflow: ellipsis; }
.teacher-row { display: flex; align-items: center; gap: 0.75rem; }
.teacher-avatar { width: 36px; height: 36px; border-radius: 50%; background: var(--primary-gradient); color: white; font-weight: 600; font-size: 0.8rem; display: flex; align-items: center; justify-content: center; overflow: hidden; flex-shrink: 0; cursor: pointer; }
.teacher-avatar img { width: 36px; height: 36px; object-fit: cover; }
.tname { font-weight: 600; color: var(--text-primary); font-size: 0.88rem; cursor: pointer; transition: color 0.2s; }
.tname:hover { color: var(--primary-solid); }
.tsubject { font-size: 0.78rem; color: var(--text-secondary); }
.card-meta { display: flex; gap: 1.2rem; font-size: 0.8rem; color: var(--text-secondary); flex-wrap: wrap; margin-top: auto; }
.card-meta span { display: flex; align-items: center; gap: 4px; }

.material-card {
    background: var(--card-bg); border-radius: 20px; overflow: hidden;
    box-shadow: var(--shadow); border: 1px solid var(--border-light);
    transition: all 0.4s cubic-bezier(0.4,0,0.2,1);
    cursor: pointer; position: relative; display: flex; flex-direction: column;
    animation: fadeUp 0.35s ease both;
}
.material-card:hover { transform: translateY(-10px) scale(1.02); box-shadow: var(--shadow-hover); border-color: var(--primary-solid); }
.mat-icon-area { height: 120px; display: flex; align-items: center; justify-content: center; position: relative; }
.mat-icon-area .big-icon { font-size: 2.8rem; }
.mat-info { padding: 1rem 1.25rem 1.25rem; flex: 1; display: flex; flex-direction: column; gap: 8px; }
.mat-title { font-weight: 600; font-size: 0.95rem; line-height: 1.4; overflow: hidden; max-height: 2.66em; text-overflow: ellipsis; }
.file-ext { text-transform: uppercase; font-weight: 700; color: var(--primary-solid); font-size: 0.72rem; }

.empty-state { text-align: center; padding: 4rem 2rem; background: var(--card-bg); border-radius: 24px; box-shadow: var(--shadow); }
.empty-state i { font-size: 3.5rem; color: var(--text-secondary); opacity: 0.35; margin-bottom: 1rem; display: block; }
.empty-state h3 { font-weight: 700; margin-bottom: 0.5rem; }
.empty-state p { color: var(--text-secondary); }
.empty-state a { color: var(--primary-solid); font-weight: 600; }

.pagination-container { display: flex; justify-content: center; margin-top: 2.5rem; gap: 0.5rem; flex-wrap: wrap; }
.pag-btn { padding: 10px 16px; border: 1px solid rgba(102,126,234,0.2); background: var(--card-bg); color: var(--text-primary); border-radius: 12px; text-decoration: none; font-weight: 500; font-size: 0.9rem; transition: all 0.3s; display: inline-flex; align-items: center; gap: 5px; }
.pag-btn:hover, .pag-btn.active { background: var(--primary-solid); color: white; border-color: var(--primary-solid); transform: translateY(-2px); }
.pag-btn.disabled { opacity: 0.4; pointer-events: none; }

.toast-stack { position: fixed; bottom: 24px; right: 24px; z-index: 9999; display: flex; flex-direction: column; gap: 8px; pointer-events: none; }
.toast-item { background: #1e293b; color: white; padding: 12px 18px; border-radius: 14px; font-size: 0.88rem; font-weight: 500; display: flex; align-items: center; gap: 8px; box-shadow: 0 8px 24px rgba(0,0,0,0.2); transform: translateX(110%); transition: transform 0.3s cubic-bezier(0.34,1.56,0.64,1); pointer-events: auto; }
.toast-item.show { transform: translateX(0); }

@media (max-width: 768px) {
    .content-grid { grid-template-columns: repeat(auto-fill, minmax(260px, 1fr)); gap: 1rem; }
    .filter-section { padding: 1.2rem; }
    .filter-pills { gap: 0.5rem; }
    .filter-pill { padding: 8px 14px; font-size: 0.82rem; }
    .tab-btn { padding: 10px 14px; font-size: 0.85rem; }
    .search-box { max-width: 100%; }
    .page-header { padding: 1.5rem; }
    .back-btn { padding: 10px 18px; font-size: 0.85rem; }
}
@media (max-width: 480px) {
    .content-grid { grid-template-columns: 1fr; }
    .page-header h1 { font-size: 1.2rem; }
}
</style>
</head>
<body>
<div class="container-fluid px-4 py-4">

    <!-- PAGE HEADER -->
    <div class="page-header">
        <div class="row align-items-center">
            <div class="col-md-8 col-12">
                <h1 class="h3 mb-2 fw-bold"><i class="fas fa-play-circle me-3"></i>Faculty Channels</h1>
                <p class="mb-0 opacity-90 fs-6">
                    <?php if ($profile_complete): ?>
                        Showing content for <strong><?= htmlspecialchars($student_branch) ?></strong> · Semester <?= $student_semester ?>
                    <?php else: ?>
                        Discover lectures, notes &amp; sample papers from your faculty
                    <?php endif; ?>
                </p>
            </div>
            <div class="col-md-4 col-12 text-md-end mt-3 mt-md-0">
                <a href="dashboard.php" class="back-btn"><i class="fas fa-arrow-left"></i> Back to Dashboard</a>
            </div>
        </div>
    </div>

    <!-- FILTER + SEARCH -->
    <div class="filter-section">
        <div class="d-flex align-items-center justify-content-between flex-wrap gap-3">
            <div class="filter-pills">
                <?php foreach ([
                    ['for_you',    'fa-star',   'For You'],
                    ['all',        'fa-list',   'All'],
                    ['subscribed', 'fa-bell',   'Subscribed'],
                ] as [$val, $icon, $label]): ?>
                <a href="?tab=<?= $tab ?>&filter=<?= $val ?><?= $search ? '&search='.urlencode($search) : '' ?>"
                   class="filter-pill <?= $filter === $val ? 'active' : '' ?>">
                    <i class="fas <?= $icon ?>"></i> <?= $label ?>
                </a>
                <?php endforeach; ?>
            </div>
            <form method="GET" class="search-box">
                <input type="hidden" name="tab"    value="<?= htmlspecialchars($tab) ?>">
                <input type="hidden" name="filter" value="<?= htmlspecialchars($filter) ?>">
                <input type="text"   name="search" value="<?= htmlspecialchars($search) ?>"
                       placeholder="Search by title or teacher..." autocomplete="off">
                <i class="fas fa-search si"></i>
            </form>
        </div>
    </div>

    <!-- TABS -->
    <div class="tab-bar">
        <?php foreach ([
            ['lectures', 'fa-play-circle',  'Lectures'],
            ['notes',    'fa-file-alt',     'Notes'],
            ['papers',   'fa-scroll',       'Sample Papers'],
        ] as [$val, $icon, $label]): ?>
        <a href="?tab=<?= $val ?>&filter=<?= $filter ?><?= $search ? '&search='.urlencode($search) : '' ?>"
           class="tab-btn <?= $tab === $val ? 'active' : '' ?>">
            <i class="fas <?= $icon ?>"></i> <?= $label ?>
            <?php if ($tab === $val): ?><span class="tab-count"><?= $total_items ?></span><?php endif; ?>
        </a>
        <?php endforeach; ?>
    </div>

    <!-- PROFILE ALERT -->
    <?php if (!$profile_complete && $filter === 'for_you'): ?>
    <div class="profile-alert">
        <i class="fas fa-exclamation-circle"></i>
        <span>Profile incomplete — <a href="student_profile.php">add your branch &amp; semester</a> to get personalized content.</span>
    </div>
    <?php endif; ?>

    <!-- SECTION HEADER -->
    <div class="section-header">
        <h3>
            <?php if ($filter === 'for_you' && $profile_complete): ?>
                <i class="fas fa-star" style="color:var(--primary-solid)"></i>
                Personalized for You
                <span class="persona-badge"><?= htmlspecialchars($student_branch) ?> · Sem <?= $student_semester ?></span>
            <?php elseif ($filter === 'subscribed'): ?>
                <i class="fas fa-bell" style="color:var(--primary-solid)"></i> From Subscribed Teachers
            <?php else: ?>
                <i class="fas fa-list" style="color:var(--primary-solid)"></i>
                All <?= $tab === 'lectures' ? 'Lectures' : ($tab === 'notes' ? 'Notes' : 'Sample Papers') ?>
            <?php endif; ?>
        </h3>
        <span class="result-count"><?= $total_items ?> result<?= $total_items !== 1 ? 's' : '' ?></span>
    </div>

    <!-- CONTENT -->
    <?php if (empty($items)): ?>
    <div class="empty-state">
        <i class="fas fa-<?= $tab === 'lectures' ? 'video-slash' : 'file-slash' ?>"></i>
        <h3>No <?= $tab === 'lectures' ? 'Lectures' : ($tab === 'notes' ? 'Notes' : 'Sample Papers') ?> Found</h3>
        <?php if ($filter === 'for_you' && $profile_complete): ?>
            <p>No content matches your branch &amp; semester yet.<br>
               Try <a href="?tab=<?= $tab ?>&filter=all">browsing all content</a>.</p>
        <?php elseif ($filter === 'subscribed'): ?>
            <p>Subscribe to teachers to see their content here.</p>
        <?php else: ?>
            <p><?= $search ? 'Try a different search term.' : 'No approved content has been uploaded yet.' ?></p>
        <?php endif; ?>
    </div>

    <?php elseif ($tab === 'lectures'): ?>
    <div class="content-grid">
        <?php foreach ($items as $i => $item):
            $thumb  = ytThumb($item['video_url']);
            $tLabel = teacherLabel($item);
            $isSubb = (bool)$item['subscribed'];
        ?>
        <div class="video-card" style="animation-delay:<?= min($i*0.04,0.4) ?>s"
             onclick="goTo('watch_lecture.php?id=<?= $item['item_id'] ?>')">
            <div class="video-thumbnail">
                <?php if ($thumb): ?>
                    <img src="<?= htmlspecialchars($thumb) ?>" alt="" loading="lazy">
                    <div class="play-overlay"><div class="play-btn"><i class="fas fa-play"></i></div></div>
                <?php else: ?>
                    <div class="no-thumb"><i class="fas fa-play-circle"></i></div>
                    <div class="play-overlay"><div class="play-btn"><i class="fas fa-play"></i></div></div>
                <?php endif; ?>
                <span class="subject-tag"><?= htmlspecialchars($item['subject_name']) ?></span>
                <button class="sub-btn <?= $isSubb ? 'subscribed' : '' ?>"
                        data-tid="<?= $item['teacher_id'] ?>" data-s="<?= $isSubb ? 1 : 0 ?>"
                        onclick="toggleSub(event,this)">
                    <?= $isSubb ? '✓ Subbed' : '+ Sub' ?>
                </button>
            </div>
            <div class="video-info">
                <div class="video-title"><?= htmlspecialchars($item['item_title']) ?></div>
                <div class="teacher-row">
                    <div class="teacher-avatar" onclick="goTeacher(event,<?= $item['teacher_id'] ?>)">
                        <?php if ($item['teacher_pic']): ?>
                            <img src="<?= htmlspecialchars($item['teacher_pic']) ?>" alt="">
                        <?php else: ?>
                            <?= initials($tLabel) ?>
                        <?php endif; ?>
                    </div>
                    <div>
                        <div class="tname" onclick="goTeacher(event,<?= $item['teacher_id'] ?>)"><?= htmlspecialchars($tLabel) ?></div>
                        <div class="tsubject"><?= htmlspecialchars($item['subject_name']) ?></div>
                    </div>
                </div>
                <div class="card-meta">
                    <?php if ($item['views'] > 0): ?>
                    <span><i class="fas fa-eye"></i><?= number_format($item['views']) ?> views</span>
                    <?php endif; ?>
                    <span><i class="fas fa-calendar"></i><?= date('M j, Y', strtotime($item['created_at'])) ?></span>
                    <span><i class="fas fa-clock"></i><?= timeAgo($item['created_at']) ?></span>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
    </div>

    <?php else:
    $palette = ['#667eea','#764ba2','#3b82f6','#059669','#f59e0b','#ef4444','#8b5cf6','#06b6d4'];
    ?>
    <div class="content-grid">
        <?php foreach ($items as $i => $item):
            $tLabel = teacherLabel($item);
            $isSubb = (bool)$item['subscribed'];
            $clr    = $palette[$i % count($palette)];
            $ext    = strtolower(pathinfo($item['file_path'] ?? '', PATHINFO_EXTENSION));
            $ficon  = match($ext) { 'pdf' => 'fa-file-pdf', 'doc','docx' => 'fa-file-word', 'ppt','pptx' => 'fa-file-powerpoint', default => ($tab === 'papers' ? 'fa-scroll' : 'fa-file-alt') };
        ?>
        <div class="material-card" style="animation-delay:<?= min($i*0.04,0.4) ?>s"
             onclick="goTo('view_material.php?id=<?= $item['item_id'] ?>')">
            <div class="mat-icon-area" style="background:<?= $clr ?>18;">
                <i class="fas <?= $ficon ?> big-icon" style="color:<?= $clr ?>"></i>
                <span class="subject-tag"><?= htmlspecialchars($item['subject_name']) ?></span>
                <button class="sub-btn <?= $isSubb ? 'subscribed' : '' ?>"
                        data-tid="<?= $item['teacher_id'] ?>" data-s="<?= $isSubb ? 1 : 0 ?>"
                        onclick="toggleSub(event,this)">
                    <?= $isSubb ? '✓ Subbed' : '+ Sub' ?>
                </button>
            </div>
            <div class="mat-info">
                <div class="mat-title"><?= htmlspecialchars($item['item_title']) ?></div>
                <div class="teacher-row">
                    <div class="teacher-avatar" style="width:30px;height:30px;font-size:11px;"
                         onclick="goTeacher(event,<?= $item['teacher_id'] ?>)">
                        <?= initials($tLabel) ?>
                    </div>
                    <div class="tname" onclick="goTeacher(event,<?= $item['teacher_id'] ?>)"><?= htmlspecialchars($tLabel) ?></div>
                </div>
                <div class="card-meta">
                    <span><i class="fas fa-clock"></i><?= timeAgo($item['created_at']) ?></span>
                    <?php if ($ext): ?><span class="file-ext"><?= strtoupper($ext) ?></span><?php endif; ?>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <!-- PAGINATION -->
    <?php if ($total_pages > 1): ?>
    <div class="pagination-container">
        <a href="<?= $qs ?>&page=<?= max(1,$page-1) ?>" class="pag-btn <?= $page<=1?'disabled':'' ?>">
            <i class="fas fa-chevron-left"></i>
        </a>
        <?php for ($p = max(1,$page-2); $p <= min($total_pages,$page+2); $p++): ?>
        <a href="<?= $qs ?>&page=<?= $p ?>" class="pag-btn <?= $p===$page?'active':'' ?>"><?= $p ?></a>
        <?php endfor; ?>
        <a href="<?= $qs ?>&page=<?= min($total_pages,$page+1) ?>" class="pag-btn <?= $page>=$total_pages?'disabled':'' ?>">
            <i class="fas fa-chevron-right"></i>
        </a>
    </div>
    <?php endif; ?>

</div>

<div class="toast-stack" id="toasts"></div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
function goTo(url)            { window.location.href = url; }
function goTeacher(e, id)     { e.stopPropagation(); window.location.href = 'STteacher_profile.php?id=' + id; }

function toggleSub(e, btn) {
    e.stopPropagation();
    const tid    = btn.dataset.tid;
    const subbed = btn.dataset.s === '1';
    btn.disabled = true;
    const fd = new FormData();
    fd.append('action', subbed ? 'unsubscribe' : 'subscribe');
    fd.append('teacher_id', tid);
    fetch('', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(d => {
            if (d.success) {
                const now = !subbed;
                document.querySelectorAll(`.sub-btn[data-tid="${tid}"]`).forEach(b => {
                    b.dataset.s   = now ? '1' : '0';
                    b.className   = 'sub-btn' + (now ? ' subscribed' : '');
                    b.textContent = now ? '✓ Subbed' : '+ Sub';
                });
                toast(now ? '🔔 Subscribed!' : '🔕 Unsubscribed');
            }
            btn.disabled = false;
        })
        .catch(() => { btn.disabled = false; });
}

function toast(msg) {
    const wrap = document.getElementById('toasts');
    const div  = document.createElement('div');
    div.className = 'toast-item';
    div.innerHTML = `<i class="fas fa-check-circle" style="color:#667eea"></i> ${msg}`;
    wrap.appendChild(div);
    requestAnimationFrame(() => requestAnimationFrame(() => div.classList.add('show')));
    setTimeout(() => { div.classList.remove('show'); setTimeout(() => div.remove(), 300); }, 2500);
}
</script>
</body>
</html>