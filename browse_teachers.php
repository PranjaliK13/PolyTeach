<?php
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

// ── AJAX: Subscribe / Unsubscribe ─────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    header('Content-Type: application/json');
    $tid = (int)$_POST['teacher_id'];
    if ($_POST['action'] === 'subscribe') {
        $s = $conn->prepare("INSERT IGNORE INTO teacher_subscriptions (student_id, teacher_id) VALUES (?,?)");
        $s->bind_param("ii", $student_id, $tid);
        echo json_encode(['success' => $s->execute()]);
    } elseif ($_POST['action'] === 'unsubscribe') {
        $s = $conn->prepare("DELETE FROM teacher_subscriptions WHERE student_id=? AND teacher_id=?");
        $s->bind_param("ii", $student_id, $tid);
        echo json_encode(['success' => $s->execute()]);
    }
    exit;
}

// ── STUDENT PROFILE ───────────────────────────────────────────
$stmt = $conn->prepare("SELECT branch, semester FROM students WHERE student_id = ?");
$stmt->bind_param("i", $student_id);
$stmt->execute();
$si             = $stmt->get_result()->fetch_assoc();
$student_branch = $si['branch']   ?? '';
$student_sem    = (int)($si['semester'] ?? 0);

// ── PARAMS ────────────────────────────────────────────────────
$filter = in_array($_GET['filter'] ?? 'for_you', ['for_you','all','subscribed']) ? ($_GET['filter'] ?? 'for_you') : 'for_you';
$search = trim($_GET['search'] ?? '');

// ── GET BRANCH ID ─────────────────────────────────────────────
$branch_id = 0;
if ($student_branch) {
    $b = $conn->prepare("SELECT branch_id FROM branches WHERE branch_name = ?");
    $b->bind_param("s", $student_branch);
    $b->execute();
    $br = $b->get_result()->fetch_assoc();
    $branch_id = $br ? (int)$br['branch_id'] : 0;
}

// ── FETCH TEACHERS ────────────────────────────────────────────
$where  = "WHERE t.teacher_id IS NOT NULL";
$params = [$student_id];
$types  = "i";

if ($filter === 'for_you' && $branch_id) {
    $where .= " AND (
        EXISTS (
            SELECT 1 FROM materials m
            JOIN subjects_master sm ON m.subject_id = sm.subject_id
            JOIN branch_subjects bs ON bs.subject_id = sm.subject_id
            WHERE m.teacher_id = t.teacher_id AND bs.branch_id = ? AND m.status = 'approved'
        )
        OR EXISTS (
            SELECT 1 FROM lectures l
            JOIN subjects_master sm ON l.subject_id = sm.subject_id
            JOIN branch_subjects bs ON bs.subject_id = sm.subject_id
            WHERE l.teacher_id = t.teacher_id AND bs.branch_id = ? AND l.status = 'approved'
        )
    )";
    $params[] = $branch_id;
    $params[] = $branch_id;
    $types   .= "ii";
} elseif ($filter === 'subscribed') {
    $where .= " AND ts.id IS NOT NULL";
}

if ($search !== '') {
    $like    = "%$search%";
    $where  .= " AND (t.full_name LIKE ? OR COALESCE(t.display_name,'') LIKE ? OR t.department LIKE ?)";
    $params[] = $like; $params[] = $like; $params[] = $like;
    $types   .= "sss";
}

$sql = "SELECT t.teacher_id,
               t.full_name,
               COALESCE(t.display_name,'') AS display_name,
               COALESCE(t.profile_picture,'') AS profile_picture,
               COALESCE(t.department,'') AS department,
               COALESCE(t.subject_expertise,'') AS subject_expertise,
               COALESCE(ts.id,0) AS subscribed,
               (SELECT COUNT(*) FROM lectures l WHERE l.teacher_id=t.teacher_id AND l.status='approved') AS lecture_count,
               (SELECT COUNT(*) FROM materials m WHERE m.teacher_id=t.teacher_id AND m.status='approved') AS material_count,
               (SELECT COUNT(*) FROM teacher_subscriptions ts2 WHERE ts2.teacher_id=t.teacher_id) AS sub_count
        FROM teachers t
        LEFT JOIN teacher_subscriptions ts ON ts.teacher_id=t.teacher_id AND ts.student_id=?
        $where
        ORDER BY sub_count DESC, t.full_name ASC";

$stmt = $conn->prepare($sql);
$stmt->bind_param($types, ...$params);
$stmt->execute();
$teachers = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

// ── Counts for stats ──────────────────────────────────────────
$total_all = count($teachers);

// Total subscribed count for the student
$sub_stmt = $conn->prepare("SELECT COUNT(*) AS cnt FROM teacher_subscriptions WHERE student_id = ?");
$sub_stmt->bind_param("i", $student_id);
$sub_stmt->execute();
$sub_count_row = $sub_stmt->get_result()->fetch_assoc();
$total_subscribed = (int)$sub_count_row['cnt'];

// Total "for you" teachers
$for_you_count = 0;
if ($branch_id) {
    $fy = $conn->prepare("SELECT COUNT(DISTINCT t.teacher_id) AS cnt
        FROM teachers t
        WHERE (
            EXISTS (SELECT 1 FROM materials m JOIN subjects_master sm ON m.subject_id=sm.subject_id JOIN branch_subjects bs ON bs.subject_id=sm.subject_id WHERE m.teacher_id=t.teacher_id AND bs.branch_id=? AND m.status='approved')
            OR EXISTS (SELECT 1 FROM lectures l JOIN subjects_master sm ON l.subject_id=sm.subject_id JOIN branch_subjects bs ON bs.subject_id=sm.subject_id WHERE l.teacher_id=t.teacher_id AND bs.branch_id=? AND l.status='approved')
        )");
    $fy->bind_param("ii", $branch_id, $branch_id);
    $fy->execute();
    $for_you_count = (int)$fy->get_result()->fetch_assoc()['cnt'];
}

// ── HELPERS ───────────────────────────────────────────────────
function initials($n) {
    $w = explode(' ', trim($n));
    return strtoupper(substr(implode('', array_map(fn($x)=>$x[0]??'',$w)),0,2));
}
function teacherLabel($r) {
    return !empty($r['display_name']) ? $r['display_name'] : $r['full_name'];
}

$profile_complete = $student_branch && $student_sem;
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Browse Faculty | PolyTeach</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">

<style>
/* ══════════════════════════════════════════
   ROOT & BASE  — mirrors My Content exactly
══════════════════════════════════════════ */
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
    --danger: #ef4444;
    --warning: #f59e0b;
    --info: #3b82f6;
    --shadow: 0 20px 25px -5px rgba(0,0,0,0.10), 0 10px 10px -5px rgba(0,0,0,0.04);
    --shadow-hover: 0 25px 50px -12px rgba(0,0,0,0.25);
}

* { font-family: 'Inter', sans-serif; margin: 0; padding: 0; box-sizing: border-box; }

body {
    background: linear-gradient(135deg, var(--bg-primary) 0%, #e2e8f0 100%);
    color: var(--text-primary);
    min-height: 100vh;
}

/* ── Page Header ── */
.page-header {
    background: var(--primary-gradient);
    color: white;
    padding: 2rem;
    border-radius: 24px;
    margin-bottom: 2rem;
    box-shadow: var(--shadow);
    position: relative;
    overflow: hidden;
}
.page-header::before {
    content: '';
    position: absolute;
    top: 0; left: 0; right: 0;
    height: 4px;
    background: linear-gradient(90deg, transparent, rgba(255,255,255,0.5), transparent);
    animation: shimmer 3s infinite;
}
@keyframes shimmer { 0%{transform:translateX(-100%)} 100%{transform:translateX(100%)} }

.header-btn {
    background: rgba(255,255,255,0.2);
    backdrop-filter: blur(10px);
    border: 1px solid rgba(255,255,255,0.3);
    color: white;
    padding: 11px 22px;
    border-radius: 50px;
    text-decoration: none;
    font-weight: 500;
    font-size: 0.9rem;
    transition: all 0.3s cubic-bezier(0.4,0,0.2,1);
    display: inline-flex;
    align-items: center;
    gap: 8px;
}
.header-btn:hover {
    background: rgba(255,255,255,0.9);
    color: var(--primary-solid);
    transform: translateY(-2px);
    box-shadow: 0 10px 20px rgba(0,0,0,0.2);
    text-decoration: none;
}

/* ── Stats Row ── */
.stats-row {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 1.25rem;
    margin-bottom: 2rem;
}
.stat-card {
    background: var(--card-bg);
    backdrop-filter: blur(20px);
    border-radius: 20px;
    padding: 1.4rem 1.5rem;
    box-shadow: var(--shadow);
    border: 1px solid rgba(255,255,255,0.6);
    display: flex;
    align-items: center;
    gap: 1rem;
    transition: all 0.4s cubic-bezier(0.4,0,0.2,1);
    position: relative;
    overflow: hidden;
}
.stat-card::before {
    content: '';
    position: absolute;
    top: 0; left: 0; right: 0;
    height: 4px;
}
.stat-card.s-all::before        { background: var(--primary-gradient); }
.stat-card.s-for-you::before    { background: linear-gradient(135deg,#f59e0b,#d97706); }
.stat-card.s-subscribed::before { background: linear-gradient(135deg,#10b981,#059669); }
.stat-card:hover { transform: translateY(-6px); box-shadow: var(--shadow-hover); }
.stat-icon {
    width: 52px; height: 52px;
    border-radius: 14px;
    display: flex; align-items: center; justify-content: center;
    font-size: 1.2rem; color: white; flex-shrink: 0;
    box-shadow: 0 8px 20px rgba(0,0,0,0.15);
}
.stat-card.s-all .stat-icon        { background: var(--primary-gradient); }
.stat-card.s-for-you .stat-icon    { background: linear-gradient(135deg,#f59e0b,#d97706); }
.stat-card.s-subscribed .stat-icon { background: linear-gradient(135deg,#10b981,#059669); }
.stat-val { font-size: 1.9rem; font-weight: 700; line-height: 1; color: var(--text-primary); }
.stat-lbl { font-size: 0.78rem; font-weight: 500; color: var(--text-secondary); margin-top: 3px; }

/* ── Filter Bar ── */
.filter-bar {
    background: var(--card-bg);
    backdrop-filter: blur(20px);
    border-radius: 20px;
    padding: 1.4rem 1.5rem;
    margin-bottom: 2rem;
    box-shadow: var(--shadow);
    display: flex;
    align-items: center;
    gap: 1.25rem;
    flex-wrap: wrap;
}
.pill-group { display: flex; gap: 0.6rem; flex-wrap: wrap; }
.filter-pill {
    padding: 9px 18px;
    border-radius: 50px;
    border: 2px solid transparent;
    background: rgba(102,126,234,0.1);
    color: var(--text-primary);
    text-decoration: none;
    font-weight: 500;
    font-size: 0.85rem;
    transition: all 0.3s ease;
    display: inline-flex;
    align-items: center;
    gap: 7px;
    white-space: nowrap;
}
.filter-pill:hover, .filter-pill.active {
    background: var(--primary-solid);
    color: white;
    transform: translateY(-2px);
    box-shadow: 0 8px 20px rgba(102,126,234,0.3);
    text-decoration: none;
}
.filter-pill .count {
    background: rgba(255,255,255,0.3);
    padding: 1px 8px;
    border-radius: 12px;
    font-size: 0.72rem;
    font-weight: 600;
}
.filter-pill:not(.active) .count {
    background: rgba(102,126,234,0.15);
    color: var(--primary-solid);
}
.divider-v { width: 1px; height: 32px; background: #e2e8f0; flex-shrink: 0; }
.search-wrap { flex: 1; min-width: 200px; position: relative; }
.search-wrap i { position: absolute; left: 16px; top: 50%; transform: translateY(-50%); color: var(--text-secondary); font-size: 0.88rem; }
.search-wrap input {
    width: 100%; padding: 11px 16px 11px 42px;
    border: 2px solid #e2e8f0; border-radius: 50px;
    font-family: 'Inter', sans-serif; font-size: 0.88rem;
    background: #fafbff; transition: all 0.3s; outline: none; color: var(--text-primary);
}
.search-wrap input:focus {
    border-color: var(--primary-solid);
    box-shadow: 0 0 0 4px rgba(102,126,234,0.12);
    background: white;
}

/* ── Profile Alert ── */
.profile-alert {
    background: rgba(245,158,11,0.08);
    border: 1.5px solid rgba(245,158,11,0.3);
    border-radius: 16px;
    padding: 14px 18px;
    font-size: 0.86rem;
    color: #92400e;
    display: flex;
    align-items: center;
    gap: 10px;
    margin-bottom: 1.5rem;
    flex-wrap: wrap;
    font-weight: 500;
}
.profile-alert a { color: var(--primary-solid); font-weight: 600; text-decoration: none; }
.profile-alert a:hover { text-decoration: underline; }

/* ── Result Info ── */
.result-info {
    font-size: 0.85rem;
    color: var(--text-secondary);
    margin-bottom: 1.25rem;
    display: flex;
    align-items: center;
    gap: 8px;
    font-weight: 500;
}
.result-info strong { color: var(--primary-solid); font-size: 0.95rem; }

/* ── Teacher Grid ── */
.teacher-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(260px, 1fr));
    gap: 1.5rem;
}

/* ── Teacher Card ── */
.teacher-card {
    background: var(--card-bg);
    backdrop-filter: blur(20px);
    border-radius: 20px;
    overflow: hidden;
    box-shadow: var(--shadow);
    border: 1px solid rgba(255,255,255,0.6);
    transition: all 0.4s cubic-bezier(0.4,0,0.2,1);
    display: flex;
    flex-direction: column;
    position: relative;
    animation: fadeUp 0.4s ease both;
    cursor: pointer;
}
.teacher-card::before {
    content: '';
    position: absolute;
    top: 0; left: 0; right: 0;
    height: 3px;
    background: var(--primary-gradient);
    transform: scaleX(0);
    transition: transform 0.3s ease;
    z-index: 2;
    border-radius: 20px 20px 0 0;
}
.teacher-card:hover { transform: translateY(-8px); box-shadow: var(--shadow-hover); }
.teacher-card:hover::before { transform: scaleX(1); }

@keyframes fadeUp {
    from { opacity: 0; transform: translateY(16px); }
    to   { opacity: 1; transform: translateY(0); }
}

/* Avatar */
.avatar {
    width: 62px; height: 62px;
    border-radius: 50%;
    background: var(--primary-gradient);
    color: white;
    font-weight: 700;
    font-size: 1.15rem;
    display: flex;
    align-items: center;
    justify-content: center;
    overflow: hidden;
    flex-shrink: 0;
    box-shadow: 0 4px 16px rgba(102,126,234,0.35);
}
.avatar img {
    width: 100%; height: 100%;
    object-fit: cover;
    border-radius: 50%;
}

/* Card Body */
.card-body-inner {
    padding: 1.4rem 1.4rem 1rem;
    flex: 1;
    display: flex;
    flex-direction: column;
    gap: 0.75rem;
}

/* Card top row: avatar + name */
.card-top {
    display: flex;
    align-items: center;
    gap: 0.9rem;
}
.card-identity { flex: 1; min-width: 0; }
.teacher-name {
    font-size: 1rem;
    font-weight: 700;
    color: var(--text-primary);
    line-height: 1.3;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
.teacher-dept {
    font-size: 0.78rem;
    font-weight: 500;
    color: var(--text-secondary);
    display: flex;
    align-items: center;
    gap: 5px;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
.dept-chip {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    background: rgba(102,126,234,0.1);
    color: var(--primary-solid);
    padding: 3px 10px;
    border-radius: 10px;
    font-size: 0.72rem;
    font-weight: 600;
    max-width: 100%;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

/* Stats row inside card */
.card-stats {
    display: flex;
    gap: 0.6rem;
    margin-top: 0.4rem;
}
.stat-chip {
    flex: 1;
    background: rgba(102,126,234,0.07);
    border-radius: 12px;
    padding: 8px 6px;
    text-align: center;
    transition: background 0.2s;
}
.teacher-card:hover .stat-chip { background: rgba(102,126,234,0.12); }
.stat-chip .num {
    font-size: 1.05rem;
    font-weight: 700;
    color: var(--primary-solid);
    line-height: 1;
}
.stat-chip .lbl {
    font-size: 0.67rem;
    color: var(--text-secondary);
    margin-top: 3px;
    font-weight: 500;
}

/* Card Actions */
.card-actions {
    display: flex;
    gap: 0.6rem;
    padding: 0.9rem 1.4rem;
    border-top: 1px solid rgba(102,126,234,0.08);
}
.ca-btn {
    flex: 1; padding: 10px 0;
    border-radius: 12px; border: none; cursor: pointer;
    font-family: 'Inter', sans-serif; font-weight: 600; font-size: 0.8rem;
    transition: all 0.25s;
    display: flex; align-items: center; justify-content: center; gap: 6px;
    text-decoration: none;
}
.ca-view {
    background: rgba(102,126,234,0.1);
    color: var(--primary-solid);
}
.ca-view:hover {
    background: var(--primary-solid);
    color: white;
    transform: translateY(-2px);
    box-shadow: 0 8px 20px rgba(102,126,234,0.3);
    text-decoration: none;
}
.ca-sub {
    background: rgba(16,185,129,0.1);
    color: #059669;
}
.ca-sub:hover {
    background: #10b981;
    color: white;
    transform: translateY(-2px);
    box-shadow: 0 8px 20px rgba(16,185,129,0.3);
}
.ca-sub.subbed {
    background: rgba(16,185,129,0.12);
    color: #065f46;
    font-weight: 700;
}
.ca-sub.subbed:hover {
    background: rgba(239,68,68,0.1);
    color: var(--danger);
    box-shadow: 0 8px 20px rgba(239,68,68,0.2);
}

/* ── Empty State ── */
.empty-state {
    grid-column: 1 / -1;
    text-align: center;
    padding: 4rem 2rem;
    background: var(--card-bg);
    border-radius: 24px;
    box-shadow: var(--shadow);
}
.empty-state i { font-size: 4rem; color: var(--text-secondary); opacity: 0.4; margin-bottom: 1rem; display: block; }
.empty-state h3 { font-weight: 700; margin-bottom: 0.5rem; }
.empty-state p { color: var(--text-secondary); font-size: 0.92rem; }
.empty-cta {
    display: inline-flex; align-items: center; gap: 8px;
    padding: 12px 24px; border-radius: 50px;
    background: var(--primary-gradient); color: white;
    text-decoration: none; font-weight: 600; font-size: 0.9rem;
    box-shadow: 0 6px 18px rgba(102,126,234,0.35);
    transition: all 0.3s; margin-top: 1.25rem;
}
.empty-cta:hover {
    transform: translateY(-3px);
    box-shadow: 0 12px 28px rgba(102,126,234,0.45);
    color: white;
    text-decoration: none;
}

/* ── Toast Stack ── */
.toast-stack {
    position: fixed; bottom: 24px; right: 24px;
    z-index: 9999; display: flex; flex-direction: column; gap: 8px;
    pointer-events: none;
}
.toast-item {
    background: #1e293b; color: white;
    padding: 13px 20px; border-radius: 14px;
    font-size: 0.88rem; font-weight: 500;
    display: flex; align-items: center; gap: 8px;
    box-shadow: 0 12px 32px rgba(0,0,0,0.18);
    transform: translateX(110%);
    transition: transform 0.3s cubic-bezier(0.34,1.56,0.64,1);
    pointer-events: auto;
}
.toast-item.show { transform: translateX(0); }

/* ══ RESPONSIVE ══ */
@media (max-width: 768px) {
    .stats-row { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .stat-card { padding: 1.1rem 1rem; }
    .stat-icon { width: 46px; height: 46px; font-size: 1rem; }
    .stat-val { font-size: 1.6rem; }
    .page-header { padding: 1.5rem; border-radius: 20px; }
    .filter-bar { flex-direction: column; align-items: stretch; }
    .divider-v { display: none; }
    .teacher-grid { grid-template-columns: repeat(auto-fill, minmax(240px, 1fr)); }
}
@media (max-width: 480px) {
    .stats-row { grid-template-columns: 1fr; }
    .teacher-grid { grid-template-columns: 1fr 1fr; gap: 1rem; }
}
@media (max-width: 380px) {
    .teacher-grid { grid-template-columns: 1fr; }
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
                    <i class="fas fa-chalkboard-teacher me-3"></i>Browse Faculty
                </h1>
                <p class="mb-0 opacity-90 fs-6">
                    <?php if ($profile_complete): ?>
                        Showing teachers for <strong><?= htmlspecialchars($student_branch) ?></strong> &middot; Semester <?= $student_sem ?>
                    <?php else: ?>
                        Discover and subscribe to your faculty members
                    <?php endif; ?>
                </p>
            </div>
            <div class="col-md-4 col-12 text-md-end mt-3 mt-md-0 d-flex gap-2 justify-content-md-end flex-wrap">
                <a href="dashboard.php" class="header-btn">
                    <i class="fas fa-arrow-left"></i>
                    Dashboard
                </a>
            </div>
        </div>
    </div>

    <!-- STATS ROW -->
    <div class="stats-row">
        <div class="stat-card s-all">
            <div class="stat-icon"><i class="fas fa-users"></i></div>
            <div>
                <div class="stat-val"><?= $total_all ?></div>
                <div class="stat-lbl">Total Faculty</div>
            </div>
        </div>
        <div class="stat-card s-for-you">
            <div class="stat-icon"><i class="fas fa-star"></i></div>
            <div>
                <div class="stat-val"><?= $for_you_count ?></div>
                <div class="stat-lbl">For Your Branch</div>
            </div>
        </div>
        <div class="stat-card s-subscribed">
            <div class="stat-icon"><i class="fas fa-bell"></i></div>
            <div>
                <div class="stat-val"><?= $total_subscribed ?></div>
                <div class="stat-lbl">Subscribed</div>
            </div>
        </div>
    </div>

    <!-- FILTER BAR -->
    <form method="GET" id="filter-form">
        <div class="filter-bar">
            <div class="pill-group">
                <?php
                $allCount = 0;
                $acStmt = $conn->query("SELECT COUNT(*) AS cnt FROM teachers WHERE teacher_id IS NOT NULL");
                $allCount = (int)$acStmt->fetch_assoc()['cnt'];
                ?>
                <a href="?filter=for_you<?= $search ? '&search='.urlencode($search) : '' ?>"
                   class="filter-pill <?= $filter === 'for_you' ? 'active' : '' ?>">
                    <i class="fas fa-star"></i> For You
                    <span class="count"><?= $for_you_count ?></span>
                </a>
                <a href="?filter=all<?= $search ? '&search='.urlencode($search) : '' ?>"
                   class="filter-pill <?= $filter === 'all' ? 'active' : '' ?>">
                    <i class="fas fa-users"></i> All Faculty
                    <span class="count"><?= $allCount ?></span>
                </a>
                <a href="?filter=subscribed<?= $search ? '&search='.urlencode($search) : '' ?>"
                   class="filter-pill <?= $filter === 'subscribed' ? 'active' : '' ?>">
                    <i class="fas fa-bell"></i> Subscribed
                    <span class="count"><?= $total_subscribed ?></span>
                </a>
            </div>

            <div class="divider-v"></div>

            <div class="search-wrap">
                <i class="fas fa-search"></i>
                <input type="text" name="search"
                       placeholder="Search faculty, department…"
                       value="<?= htmlspecialchars($search) ?>"
                       onchange="document.getElementById('filter-form').submit()">
                <input type="hidden" name="filter" value="<?= htmlspecialchars($filter) ?>">
            </div>
        </div>
    </form>

    <!-- PROFILE ALERT -->
    <?php if (!$profile_complete && $filter === 'for_you'): ?>
    <div class="profile-alert">
        <i class="fas fa-exclamation-circle"></i>
        <span>Profile incomplete — <a href="student_profile.php">add your branch &amp; semester</a> to see faculty tailored to your course.</span>
    </div>
    <?php endif; ?>

    <!-- RESULT COUNT -->
    <div class="result-info">
        <i class="fas fa-user-tie" style="color:var(--primary-solid)"></i>
        <strong><?= count($teachers) ?></strong>
        teacher<?= count($teachers) !== 1 ? 's' : '' ?> found
        <?php if ($search): ?> for "<em><?= htmlspecialchars($search) ?></em>"<?php endif; ?>
    </div>

    <!-- TEACHER GRID -->
    <div class="teacher-grid">
        <?php if (empty($teachers)): ?>
        <div class="empty-state">
            <i class="fas fa-user-slash"></i>
            <h3>No Teachers Found</h3>
            <?php if ($filter === 'for_you' && $profile_complete): ?>
                <p>No faculty have uploaded content for your branch yet.</p>
                <a href="?filter=all" class="empty-cta"><i class="fas fa-users"></i> Browse All Faculty</a>
            <?php elseif ($filter === 'subscribed'): ?>
                <p>You haven't subscribed to any teacher yet.</p>
                <a href="?filter=all" class="empty-cta"><i class="fas fa-search"></i> Find Faculty</a>
            <?php else: ?>
                <p><?= $search ? 'Try a different name or department.' : 'No teachers are available yet.' ?></p>
            <?php endif; ?>
        </div>

        <?php else: foreach ($teachers as $i => $t):
            $label  = teacherLabel($t);
            $isSubb = (bool)$t['subscribed'];
        ?>
        <div class="teacher-card" style="animation-delay:<?= min($i * 0.05, 0.5) ?>s"
             onclick="goTeacher(<?= $t['teacher_id'] ?>)">

            <!-- Body -->
            <div class="card-body-inner">
                <!-- Avatar + Name row -->
                <div class="card-top">
                    <div class="avatar">
                        <?php if ($t['profile_picture']): ?>
                            <img src="<?= htmlspecialchars($t['profile_picture']) ?>" alt="">
                        <?php else: ?>
                            <?= initials($label) ?>
                        <?php endif; ?>
                    </div>
                    <div class="card-identity">
                        <div class="teacher-name" title="<?= htmlspecialchars($label) ?>">
                            <?= htmlspecialchars($label) ?>
                        </div>
                        <span class="dept-chip">
                            <i class="fas fa-building"></i>
                            <?= $t['department'] ? htmlspecialchars($t['department']) : 'Faculty' ?>
                        </span>
                    </div>
                </div>

                <!-- Stats chips -->
                <div class="card-stats">
                    <div class="stat-chip">
                        <div class="num"><?= $t['lecture_count'] ?></div>
                        <div class="lbl">Lectures</div>
                    </div>
                    <div class="stat-chip">
                        <div class="num"><?= $t['material_count'] ?></div>
                        <div class="lbl">Notes</div>
                    </div>
                    <div class="stat-chip">
                        <div class="num"><?= $t['sub_count'] ?></div>
                        <div class="lbl">Subscribers</div>
                    </div>
                </div>
            </div>

            <!-- Actions -->
            <div class="card-actions">
                <a href="STteacher_profile.php?id=<?= $t['teacher_id'] ?>"
                   class="ca-btn ca-view"
                   onclick="event.stopPropagation()">
                    <i class="fas fa-user"></i> View Profile
                </a>
                <button class="ca-btn ca-sub <?= $isSubb ? 'subbed' : '' ?>"
                        data-tid="<?= $t['teacher_id'] ?>"
                        data-s="<?= $isSubb ? 1 : 0 ?>"
                        onclick="toggleSub(event, this)">
                    <?php if ($isSubb): ?>
                        <i class="fas fa-check-circle"></i> Subscribed
                    <?php else: ?>
                        <i class="fas fa-plus-circle"></i> Subscribe
                    <?php endif; ?>
                </button>
            </div>
        </div>
        <?php endforeach; endif; ?>
    </div>

</div>

<div class="toast-stack" id="toasts"></div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
function goTeacher(id) {
    window.location.href = 'STteacher_profile.php?id=' + id;
}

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
                document.querySelectorAll(`.ca-sub[data-tid="${tid}"]`).forEach(b => {
                    b.dataset.s = now ? '1' : '0';
                    b.className = 'ca-btn ca-sub' + (now ? ' subbed' : '');
                    b.innerHTML = now
                        ? '<i class="fas fa-check-circle"></i> Subscribed'
                        : '<i class="fas fa-plus-circle"></i> Subscribe';

                    // Update subscriber count chip
                    const card  = b.closest('.teacher-card');
                    const chips = card.querySelectorAll('.stat-chip');
                    if (chips[2]) {
                        const num = parseInt(chips[2].querySelector('.num').textContent) || 0;
                        chips[2].querySelector('.num').textContent = now ? num + 1 : Math.max(0, num - 1);
                    }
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
    setTimeout(() => {
        div.classList.remove('show');
        setTimeout(() => div.remove(), 300);
    }, 2500);
}

// Submit search on Enter
document.querySelector('.search-wrap input').addEventListener('keydown', function(e) {
    if (e.key === 'Enter') { e.preventDefault(); document.getElementById('filter-form').submit(); }
});
</script>
</body>
</html>