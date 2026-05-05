<?php
/**
 * teacher/my_content.php
 *
 * CHANGES FROM PREVIOUS VERSION:
 * ─────────────────────────────────────────────────────────────────────────────
 * 1. Views count fetched for each lecture (from lecture_views table) and
 *    each material (from student_activity_log table — unique students only).
 *
 * 2. "👁 X views" chip added on every card — clickable.
 *    Click opens a slide-up modal showing WHO viewed it and WHEN.
 *    (Instagram "Liked by" style — student name + avatar + time)
 *
 * 3. AJAX endpoint added at top: ?ajax=viewers&type=lecture|material&id=N
 *    Returns JSON list of students who viewed the item.
 *
 * 4. Stats row now shows total views across all lectures as a 4th stat card.
 *
 * Everything else — delete, search, filter, delete modal, toast — IDENTICAL.
 * ─────────────────────────────────────────────────────────────────────────────
 */
session_start();
if (!isset($_SESSION['teacher_id']) || !isset($_SESSION['teacher_name'])) {
    header("Location: teacher_login.php");
    exit;
}

$teacher_id   = $_SESSION['teacher_id'];
$teacher_name = $_SESSION['teacher_name'];

include "../config.php";

// ─── CHANGE 3: AJAX — who viewed this lecture/material ────────────
if (isset($_GET['ajax']) && $_GET['ajax'] === 'viewers') {
    header('Content-Type: application/json');
    $type = $_GET['type'] ?? '';
    $id   = (int)($_GET['id'] ?? 0);

    if ($type === 'lecture') {
        // lecture_views has unique constraint (lecture_id, student_id)
        $stmt = $conn->prepare("
            SELECT s.full_name, s.profile_picture, s.branch, s.semester,
                   lv.viewed_at AS viewed_at
            FROM lecture_views lv
            JOIN students s ON lv.student_id = s.student_id
            JOIN lectures l ON lv.lecture_id = l.lecture_id
            WHERE lv.lecture_id = ? AND l.teacher_id = ?
            ORDER BY lv.viewed_at DESC
        ");
        $stmt->bind_param("ii", $id, $teacher_id);
        $stmt->execute();
        $viewers = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

    } elseif ($type === 'material') {
        // student_activity_log — get unique students (latest view time)
        $stmt = $conn->prepare("
            SELECT s.full_name, s.profile_picture, s.branch, s.semester,
                   MAX(sal.created_at) AS viewed_at
            FROM student_activity_log sal
            JOIN students s ON sal.student_id = s.student_id
            JOIN materials m ON sal.reference_id = m.material_id
            WHERE sal.reference_id = ?
              AND sal.activity_type = 'material_view'
              AND m.teacher_id = ?
            GROUP BY s.student_id
            ORDER BY viewed_at DESC
        ");
        $stmt->bind_param("ii", $id, $teacher_id);
        $stmt->execute();
        $viewers = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

    } else {
        $viewers = [];
    }

    // Format time ago
    foreach ($viewers as &$v) {
        $diff = time() - strtotime($v['viewed_at']);
        if      ($diff < 60)     $v['ago'] = 'Just now';
        elseif  ($diff < 3600)   $v['ago'] = floor($diff/60) . 'm ago';
        elseif  ($diff < 86400)  $v['ago'] = floor($diff/3600) . 'h ago';
        elseif  ($diff < 604800) $v['ago'] = floor($diff/86400) . 'd ago';
        else                     $v['ago'] = date('d M Y', strtotime($v['viewed_at']));
        // Initials
        $words = explode(' ', trim($v['full_name']));
        $v['initials'] = strtoupper(substr(implode('', array_map(fn($w)=>$w[0]??'',$words)),0,2));
    }
    unset($v);

    echo json_encode(['viewers' => $viewers, 'count' => count($viewers)]);
    exit;
}

// ─── DELETE Material ───────────────────────────────────────────────
if (isset($_GET['del_mat'])) {
    $id = (int)$_GET['del_mat'];
    $stmt = $conn->prepare("DELETE FROM materials WHERE material_id = ? AND teacher_id = ?");
    $stmt->bind_param("ii", $id, $teacher_id);
    $stmt->execute();
    $toast_msg  = $stmt->affected_rows ? 'Material deleted.' : 'Could not delete material.';
    $toast_type = $stmt->affected_rows ? 'success' : 'warn';
    if ($stmt->affected_rows) {
        $log = $conn->prepare("INSERT INTO admin_activity_log (action) VALUES (?)");
        $action_txt = "Teacher ID $teacher_id deleted material ID: $id";
        $log->bind_param("s", $action_txt); $log->execute();
    }
    header("Location: my_content.php?toast=" . urlencode($toast_msg) . "&tt=" . $toast_type);
    exit;
}

// ─── DELETE Lecture ────────────────────────────────────────────────
if (isset($_GET['del_lec'])) {
    $id = (int)$_GET['del_lec'];
    $stmt = $conn->prepare("DELETE FROM lectures WHERE lecture_id = ? AND teacher_id = ?");
    $stmt->bind_param("ii", $id, $teacher_id);
    $stmt->execute();
    $toast_msg  = $stmt->affected_rows ? 'Lecture deleted.' : 'Could not delete lecture.';
    $toast_type = $stmt->affected_rows ? 'success' : 'warn';
    if ($stmt->affected_rows) {
        $log = $conn->prepare("INSERT INTO admin_activity_log (action) VALUES (?)");
        $action_txt = "Teacher ID $teacher_id deleted lecture ID: $id";
        $log->bind_param("s", $action_txt); $log->execute();
    }
    header("Location: my_content.php?toast=" . urlencode($toast_msg) . "&tt=" . $toast_type);
    exit;
}

// ─── Filters ──────────────────────────────────────────────────────
$tab    = isset($_GET['tab']) ? $_GET['tab'] : 'all';
$search = isset($_GET['q'])   ? trim($_GET['q']) : '';

// ─── Fetch Materials ───────────────────────────────────────────────
$mat_sql = "
    SELECT m.material_id AS id, m.title, m.file_type, m.file_path,
           m.status, m.created_at,
           sm.subject_name, sm.subject_code,
           'material' AS content_type
    FROM materials m
    JOIN subjects_master sm ON m.subject_id = sm.subject_id
    WHERE m.teacher_id = ?
";
$mat_params = [$teacher_id]; $mat_types = "i";
if (!empty($search)) {
    $mat_sql .= " AND (m.title LIKE ? OR sm.subject_name LIKE ?)";
    $lk = "%$search%";
    $mat_params[] = $lk; $mat_params[] = $lk; $mat_types .= "ss";
}
$mat_sql .= " ORDER BY m.created_at DESC";
$stmt = $conn->prepare($mat_sql);
$stmt->bind_param($mat_types, ...$mat_params);
$stmt->execute();
$materials = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

// CHANGE 1: Attach view count to each material (unique students)
foreach ($materials as &$m) {
    $vc = $conn->prepare("
        SELECT COUNT(DISTINCT student_id) AS cnt
        FROM student_activity_log
        WHERE reference_id = ? AND activity_type = 'material_view'
    ");
    $vc->bind_param("i", $m['id']);
    $vc->execute();
    $m['view_count'] = (int)$vc->get_result()->fetch_assoc()['cnt'];
    $vc->close();
}
unset($m);

// ─── Fetch Lectures ────────────────────────────────────────────────
$lec_sql = "
    SELECT l.lecture_id AS id, l.title, l.video_url AS file_path,
           'video' AS file_type,
           l.status, l.created_at,
           sm.subject_name, sm.subject_code,
           'lecture' AS content_type
    FROM lectures l
    JOIN subjects_master sm ON l.subject_id = sm.subject_id
    WHERE l.teacher_id = ?
";
$lec_params = [$teacher_id]; $lec_types = "i";
if (!empty($search)) {
    $lec_sql .= " AND (l.title LIKE ? OR sm.subject_name LIKE ?)";
    $lk = "%$search%";
    $lec_params[] = $lk; $lec_params[] = $lk; $lec_types .= "ss";
}
$lec_sql .= " ORDER BY l.created_at DESC";
$stmt = $conn->prepare($lec_sql);
$stmt->bind_param($lec_types, ...$lec_params);
$stmt->execute();
$lectures = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

// CHANGE 1: Attach view count to each lecture
foreach ($lectures as &$l) {
    $vc = $conn->prepare("SELECT COUNT(*) AS cnt FROM lecture_views WHERE lecture_id = ?");
    $vc->bind_param("i", $l['id']);
    $vc->execute();
    $l['view_count'] = (int)$vc->get_result()->fetch_assoc()['cnt'];
    $vc->close();
}
unset($l);

// ─── Merge & sort ──────────────────────────────────────────────────
$all_items = array_merge($materials, $lectures);
usort($all_items, fn($a, $b) => strtotime($b['created_at']) - strtotime($a['created_at']));

if ($tab === 'materials')    $display_items = $materials;
elseif ($tab === 'lectures') $display_items = $lectures;
else                         $display_items = $all_items;

// ─── Stats ─────────────────────────────────────────────────────────
$stats_stmt = $conn->prepare("
    SELECT
      (SELECT COUNT(*) FROM materials WHERE teacher_id = ?) +
      (SELECT COUNT(*) FROM lectures  WHERE teacher_id = ?) AS total,
      (SELECT COUNT(*) FROM materials WHERE teacher_id = ?) AS total_materials,
      (SELECT COUNT(*) FROM lectures  WHERE teacher_id = ?) AS total_lectures
");
$stats_stmt->bind_param("iiii", $teacher_id, $teacher_id, $teacher_id, $teacher_id);
$stats_stmt->execute();
$stats = $stats_stmt->get_result()->fetch_assoc();
$stats_stmt->close();

// CHANGE 4: Total views stat
$tv_stmt = $conn->prepare("
    SELECT COUNT(*) AS cnt FROM lecture_views lv
    JOIN lectures l ON lv.lecture_id = l.lecture_id
    WHERE l.teacher_id = ?
");
$tv_stmt->bind_param("i", $teacher_id);
$tv_stmt->execute();
$total_views = (int)$tv_stmt->get_result()->fetch_assoc()['cnt'];
$tv_stmt->close();

function ytId($url) {
    preg_match('/(?:youtube\.com\/(?:watch\?v=|embed\/)|youtu\.be\/)([a-zA-Z0-9_-]{11})/', $url, $m);
    return $m[1] ?? null;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>My Content | PolyTeach</title>
<meta name="viewport" content="width=device-width, initial-scale=1">
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">

<style>
/* ── ALL ORIGINAL CSS KEPT EXACTLY — only new styles added at bottom ── */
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
body { background: linear-gradient(135deg, var(--bg-primary) 0%, #e2e8f0 100%); color: var(--text-primary); min-height: 100vh; }

.page-header { background: var(--primary-gradient); color: white; padding: 2rem; border-radius: 24px; margin-bottom: 2rem; box-shadow: var(--shadow); position: relative; overflow: hidden; }
.page-header::before { content: ''; position: absolute; top: 0; left: 0; right: 0; height: 4px; background: linear-gradient(90deg, transparent, rgba(255,255,255,0.5), transparent); animation: shimmer 3s infinite; }
@keyframes shimmer { 0%{transform:translateX(-100%)} 100%{transform:translateX(100%)} }
.header-btn { background: rgba(255,255,255,0.2); backdrop-filter: blur(10px); border: 1px solid rgba(255,255,255,0.3); color: white; padding: 11px 22px; border-radius: 50px; text-decoration: none; font-weight: 500; font-size: 0.9rem; transition: all 0.3s cubic-bezier(0.4,0,0.2,1); display: inline-flex; align-items: center; gap: 8px; }
.header-btn:hover { background: rgba(255,255,255,0.9); color: var(--primary-solid); transform: translateY(-2px); box-shadow: 0 10px 20px rgba(0,0,0,0.2); }

/* CHANGE 4: 4 stat cards now */
.stats-row { display: grid; grid-template-columns: repeat(4, 1fr); gap: 1.25rem; margin-bottom: 2rem; }
.stat-card { background: var(--card-bg); backdrop-filter: blur(20px); border-radius: 20px; padding: 1.4rem 1.5rem; box-shadow: var(--shadow); border: 1px solid rgba(255,255,255,0.6); display: flex; align-items: center; gap: 1rem; transition: all 0.4s cubic-bezier(0.4,0,0.2,1); position: relative; overflow: hidden; }
.stat-card::before { content: ''; position: absolute; top: 0; left: 0; right: 0; height: 4px; }
.stat-card.s-total::before     { background: var(--primary-gradient); }
.stat-card.s-materials::before { background: linear-gradient(135deg,#3b82f6,#1d4ed8); }
.stat-card.s-lectures::before  { background: linear-gradient(135deg,#ef4444,#dc2626); }
.stat-card.s-views::before     { background: linear-gradient(135deg,#f59e0b,#d97706); }
.stat-card:hover { transform: translateY(-6px); box-shadow: var(--shadow-hover); }
.stat-icon { width: 52px; height: 52px; border-radius: 14px; display: flex; align-items: center; justify-content: center; font-size: 1.2rem; color: white; flex-shrink: 0; box-shadow: 0 8px 20px rgba(0,0,0,0.15); }
.stat-card.s-total .stat-icon     { background: var(--primary-gradient); }
.stat-card.s-materials .stat-icon { background: linear-gradient(135deg,#3b82f6,#1d4ed8); }
.stat-card.s-lectures .stat-icon  { background: linear-gradient(135deg,#ef4444,#dc2626); }
.stat-card.s-views .stat-icon     { background: linear-gradient(135deg,#f59e0b,#d97706); }
.stat-val { font-size: 1.9rem; font-weight: 700; line-height: 1; color: var(--text-primary); }
.stat-lbl { font-size: 0.78rem; font-weight: 500; color: var(--text-secondary); margin-top: 3px; }

.filter-bar { background: var(--card-bg); backdrop-filter: blur(20px); border-radius: 20px; padding: 1.4rem 1.5rem; margin-bottom: 2rem; box-shadow: var(--shadow); display: flex; align-items: center; gap: 1.25rem; flex-wrap: wrap; }
.pill-group { display: flex; gap: 0.6rem; flex-wrap: wrap; }
.filter-pill { padding: 9px 18px; border-radius: 50px; border: 2px solid transparent; background: rgba(102,126,234,0.1); color: var(--text-primary); text-decoration: none; font-weight: 500; font-size: 0.85rem; transition: all 0.3s ease; display: inline-flex; align-items: center; gap: 7px; white-space: nowrap; }
.filter-pill:hover, .filter-pill.active { background: var(--primary-solid); color: white; transform: translateY(-2px); box-shadow: 0 8px 20px rgba(102,126,234,0.3); }
.filter-pill .count { background: rgba(255,255,255,0.3); padding: 1px 8px; border-radius: 12px; font-size: 0.72rem; font-weight: 600; }
.filter-pill:not(.active) .count { background: rgba(102,126,234,0.15); color: var(--primary-solid); }
.divider-v { width: 1px; height: 32px; background: #e2e8f0; flex-shrink: 0; }
.search-wrap { flex: 1; min-width: 200px; position: relative; }
.search-wrap i { position: absolute; left: 16px; top: 50%; transform: translateY(-50%); color: var(--text-secondary); font-size: 0.88rem; }
.search-wrap input { width: 100%; padding: 11px 16px 11px 42px; border: 2px solid #e2e8f0; border-radius: 50px; font-family: 'Inter', sans-serif; font-size: 0.88rem; background: #fafbff; transition: all 0.3s; outline: none; color: var(--text-primary); }
.search-wrap input:focus { border-color: var(--primary-solid); box-shadow: 0 0 0 4px rgba(102,126,234,0.12); background: white; }

.content-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(310px, 1fr)); gap: 1.5rem; }

.content-card { background: var(--card-bg); backdrop-filter: blur(20px); border-radius: 20px; overflow: hidden; box-shadow: var(--shadow); border: 1px solid rgba(255,255,255,0.6); transition: all 0.4s cubic-bezier(0.4,0,0.2,1); display: flex; flex-direction: column; position: relative; }
.content-card::before { content: ''; position: absolute; top: 0; left: 0; right: 0; height: 4px; background: var(--primary-gradient); transform: scaleX(0); transition: transform 0.3s ease; z-index: 2; }
.content-card:hover { transform: translateY(-8px); box-shadow: var(--shadow-hover); }
.content-card:hover::before { transform: scaleX(1); }

.card-thumb { height: 150px; display: flex; align-items: center; justify-content: center; position: relative; overflow: hidden; }
.card-thumb.th-pdf   { background: linear-gradient(135deg, rgba(239,68,68,0.08), rgba(220,38,38,0.03)); }
.card-thumb.th-ppt   { background: linear-gradient(135deg, rgba(245,158,11,0.08), rgba(217,119,6,0.03)); }
.card-thumb.th-link  { background: linear-gradient(135deg, rgba(59,130,246,0.08), rgba(37,99,235,0.03)); }
.card-thumb.th-video { background: #0d0d1a; }
.card-thumb.th-other { background: linear-gradient(135deg, rgba(102,126,234,0.08), rgba(118,75,162,0.03)); }
.thumb-icon { font-size: 3.2rem; opacity: 0.65; }
.thumb-icon.ic-pdf   { color: #ef4444; }
.thumb-icon.ic-ppt   { color: #f59e0b; }
.thumb-icon.ic-link  { color: #3b82f6; }
.thumb-icon.ic-video { color: #ff4d4d; }
.thumb-icon.ic-other { color: var(--primary-solid); }
.yt-thumb-img { width: 100%; height: 100%; object-fit: cover; opacity: 0.8; }
.play-overlay { position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; background: rgba(0,0,0,0.32); }
.play-circle { width: 50px; height: 50px; border-radius: 50%; background: rgba(255,77,77,0.9); display: flex; align-items: center; justify-content: center; color: white; font-size: 1.05rem; box-shadow: 0 4px 18px rgba(255,77,77,0.5); transition: transform 0.3s; }
.content-card:hover .play-circle { transform: scale(1.15); }
.ribbon { position: absolute; top: 10px; left: 10px; padding: 3px 11px; border-radius: 50px; font-size: 0.68rem; font-weight: 700; display: inline-flex; align-items: center; gap: 5px; backdrop-filter: blur(8px); }
.ribbon-lecture  { background: rgba(255,77,77,0.88); color: white; }
.ribbon-material { background: rgba(102,126,234,0.88); color: white; }
.live-badge { position: absolute; top: 10px; right: 10px; padding: 3px 10px; border-radius: 50px; font-size: 0.65rem; font-weight: 700; background: rgba(16,185,129,0.88); color: white; display: inline-flex; align-items: center; gap: 4px; backdrop-filter: blur(8px); }

.card-body-inner { padding: 1.25rem 1.25rem 0.75rem; flex: 1; display: flex; flex-direction: column; gap: 0.6rem; }
.card-title-text { font-size: 0.95rem; font-weight: 700; color: var(--text-primary); line-height: 1.4; }
.card-subject { font-size: 0.78rem; font-weight: 500; color: var(--text-secondary); display: flex; align-items: center; gap: 5px; }
.card-subject .subject-chip { display: inline-flex; align-items: center; gap: 5px; background: rgba(102,126,234,0.1); color: var(--primary-solid); padding: 3px 10px; border-radius: 10px; font-size: 0.75rem; font-weight: 600; }
.meta-row { display: flex; align-items: center; justify-content: space-between; margin-top: auto; padding-top: 0.4rem; flex-wrap: wrap; gap: 6px; }
.type-badge { display: inline-flex; align-items: center; gap: 5px; padding: 3px 10px; border-radius: 10px; font-size: 0.7rem; font-weight: 600; }
.tb-pdf   { background: rgba(239,68,68,0.1);  color: #ef4444; }
.tb-ppt   { background: rgba(245,158,11,0.1); color: #d97706; }
.tb-link  { background: rgba(59,130,246,0.1); color: #3b82f6; }
.tb-video { background: rgba(255,77,77,0.1);  color: #ff4d4d; }
.tb-other { background: rgba(102,126,234,0.1);color: var(--primary-solid); }
.live-pill-sm { display: inline-flex; align-items: center; gap: 4px; padding: 4px 10px; border-radius: 50px; font-size: 0.7rem; font-weight: 700; background: rgba(16,185,129,0.12); color: #065f46; }
.live-pill-sm::before { content: ''; width: 6px; height: 6px; border-radius: 50%; background: #10b981; animation: pulse 1.5s infinite; }
@keyframes pulse { 0%,100%{opacity:1} 50%{opacity:0.4} }

.card-date { font-size: 0.75rem; color: var(--text-secondary); padding: 0 1.25rem 0.6rem; display: flex; align-items: center; gap: 5px; }
.card-actions { display: flex; gap: 0.6rem; padding: 0.9rem 1.25rem; border-top: 1px solid rgba(102,126,234,0.08); }
.ca-btn { flex: 1; padding: 10px 0; border-radius: 12px; border: none; cursor: pointer; font-family: 'Inter', sans-serif; font-weight: 600; font-size: 0.8rem; transition: all 0.25s; display: flex; align-items: center; justify-content: center; gap: 6px; text-decoration: none; }
.ca-view   { background: rgba(102,126,234,0.1); color: var(--primary-solid); }
.ca-view:hover { background: var(--primary-solid); color: white; transform: translateY(-2px); box-shadow: 0 8px 20px rgba(102,126,234,0.3); }
.ca-delete { background: rgba(239,68,68,0.1); color: var(--danger); }
.ca-delete:hover { background: var(--danger); color: white; transform: translateY(-2px); box-shadow: 0 8px 20px rgba(239,68,68,0.3); }

/* ── CHANGE 2: Views chip on card ── */
.views-chip {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    padding: 4px 11px;
    border-radius: 50px;
    font-size: 0.72rem;
    font-weight: 700;
    background: rgba(245,158,11,0.12);
    color: #b45309;
    cursor: pointer;
    transition: all 0.22s;
    border: 1px solid rgba(245,158,11,0.2);
    white-space: nowrap;
}
.views-chip:hover {
    background: #f59e0b;
    color: white;
    transform: translateY(-1px);
    box-shadow: 0 4px 12px rgba(245,158,11,0.3);
}
.views-chip.zero {
    background: rgba(100,116,139,0.1);
    color: var(--text-secondary);
    border-color: rgba(100,116,139,0.15);
    cursor: default;
}
.views-chip.zero:hover { background: rgba(100,116,139,0.1); color: var(--text-secondary); transform: none; box-shadow: none; }

/* ── CHANGE 2: Viewers slide-up panel ── */
.viewers-overlay {
    position: fixed; inset: 0;
    background: rgba(0,0,0,0.45);
    backdrop-filter: blur(4px);
    z-index: 9997;
    opacity: 0; pointer-events: none;
    transition: opacity 0.3s ease;
}
.viewers-overlay.open { opacity: 1; pointer-events: all; }

.viewers-panel {
    position: fixed;
    bottom: 0; left: 50%;
    transform: translateX(-50%) translateY(100%);
    width: min(500px, 96vw);
    background: #fff;
    border-radius: 28px 28px 0 0;
    box-shadow: 0 -12px 60px rgba(0,0,0,0.18);
    z-index: 9998;
    transition: transform 0.38s cubic-bezier(0.4,0,0.2,1);
    max-height: 85vh;
    display: flex;
    flex-direction: column;
}
.viewers-panel.open { transform: translateX(-50%) translateY(0); }

.vp-header {
    padding: 20px 22px 14px;
    border-bottom: 1px solid #f1f5f9;
    display: flex; align-items: center; justify-content: space-between;
    flex-shrink: 0;
    position: sticky; top: 0; background: #fff; z-index: 1;
    border-radius: 28px 28px 0 0;
}
.vp-title {
    font-size: 1rem; font-weight: 700; color: var(--text-primary);
    display: flex; align-items: center; gap: 8px;
}
.vp-title i { color: #f59e0b; }
.vp-count {
    font-size: 0.75rem; font-weight: 700;
    background: rgba(245,158,11,0.12); color: #b45309;
    padding: 3px 10px; border-radius: 20px;
    margin-left: 6px;
}
.vp-close {
    width: 32px; height: 32px; border-radius: 50%; border: none;
    background: rgba(100,116,139,0.1); color: var(--text-secondary);
    cursor: pointer; display: flex; align-items: center; justify-content: center;
    font-size: 0.9rem; transition: all 0.2s;
}
.vp-close:hover { background: rgba(239,68,68,0.1); color: var(--danger); }

.vp-content-title {
    padding: 10px 22px 8px;
    font-size: 0.8rem; color: var(--text-secondary);
    font-weight: 500;
    border-bottom: 1px solid #f8fafc;
    flex-shrink: 0;
}
.vp-content-title strong { color: var(--text-primary); }

.vp-list {
    overflow-y: auto;
    flex: 1;
    padding: 8px 0 20px;
}
.vp-item {
    display: flex; align-items: center; gap: 12px;
    padding: 12px 22px;
    transition: background 0.2s;
}
.vp-item:hover { background: #f8fafc; }
.vp-avatar {
    width: 42px; height: 42px; border-radius: 50%;
    background: var(--primary-gradient);
    color: white; font-weight: 700; font-size: 0.85rem;
    display: flex; align-items: center; justify-content: center;
    flex-shrink: 0; overflow: hidden;
}
.vp-avatar img { width: 42px; height: 42px; object-fit: cover; }
.vp-info { flex: 1; min-width: 0; }
.vp-name { font-weight: 700; font-size: 0.9rem; color: var(--text-primary); }
.vp-meta { font-size: 0.76rem; color: var(--text-secondary); margin-top: 2px; }
.vp-time { font-size: 0.76rem; color: var(--text-secondary); white-space: nowrap; }

/* Loading state inside panel */
.vp-loading {
    padding: 32px; text-align: center; color: var(--text-secondary);
    font-size: 0.88rem;
}
.vp-loading i { font-size: 1.5rem; margin-bottom: 8px; display: block; animation: spin 1s linear infinite; }
@keyframes spin { to { transform: rotate(360deg); } }

.vp-empty {
    padding: 40px 22px; text-align: center; color: var(--text-secondary);
}
.vp-empty i { font-size: 2.5rem; opacity: 0.3; margin-bottom: 10px; display: block; }
.vp-empty p { font-size: 0.88rem; }

.empty-state { grid-column: 1 / -1; text-align: center; padding: 4rem 2rem; background: var(--card-bg); border-radius: 24px; box-shadow: var(--shadow); }
.empty-state i { font-size: 4rem; color: var(--text-secondary); opacity: 0.4; margin-bottom: 1rem; display: block; }
.empty-state h3 { font-weight: 700; margin-bottom: 0.5rem; }
.empty-state p { color: var(--text-secondary); font-size: 0.92rem; }
.empty-cta { display: inline-flex; align-items: center; gap: 8px; padding: 12px 24px; border-radius: 50px; background: var(--primary-gradient); color: white; text-decoration: none; font-weight: 600; font-size: 0.9rem; box-shadow: 0 6px 18px rgba(102,126,234,0.35); transition: all 0.3s; margin: 0.3rem; }
.empty-cta:hover { transform: translateY(-3px); box-shadow: 0 12px 28px rgba(102,126,234,0.45); color: white; }
.empty-cta.red-cta { background: linear-gradient(135deg,#ff4d4d,#c0392b); box-shadow: 0 6px 18px rgba(255,77,77,0.35); }
.empty-cta.red-cta:hover { box-shadow: 0 12px 28px rgba(255,77,77,0.45); }

.toast-bar { position: fixed; bottom: 28px; left: 50%; transform: translateX(-50%); padding: 14px 28px; border-radius: 50px; color: white; font-weight: 600; font-size: 0.9rem; z-index: 9999; display: none; align-items: center; gap: 10px; box-shadow: 0 12px 32px rgba(0,0,0,0.18); animation: toastIn 0.4s ease; }
@keyframes toastIn { from{opacity:0;transform:translateX(-50%) translateY(20px)} to{opacity:1;transform:translateX(-50%) translateY(0)} }
.toast-success { background: linear-gradient(135deg,#10b981,#059669); }
.toast-warn    { background: linear-gradient(135deg,#f59e0b,#d97706); }

.modal-overlay { display: none; position: fixed; inset: 0; background: rgba(0,0,0,0.5); z-index: 9998; align-items: center; justify-content: center; backdrop-filter: blur(6px); }
.modal-overlay.show { display: flex; }
.modal-box { background: white; border-radius: 24px; padding: 2.5rem; max-width: 400px; width: 90%; box-shadow: 0 40px 80px rgba(0,0,0,0.22); text-align: center; animation: modalIn 0.3s ease; }
@keyframes modalIn { from{opacity:0;transform:scale(0.9)} to{opacity:1;transform:scale(1)} }
.modal-icon { font-size: 3rem; margin-bottom: 1rem; }
.modal-box h3 { font-size: 1.2rem; font-weight: 700; margin-bottom: 0.5rem; }
.modal-box p  { color: var(--text-secondary); font-size: 0.9rem; margin-bottom: 1.5rem; }
.modal-btns { display: flex; gap: 0.75rem; justify-content: center; }
.mbtn { padding: 11px 26px; border-radius: 50px; border: none; cursor: pointer; font-family: 'Inter', sans-serif; font-weight: 700; font-size: 0.9rem; transition: all 0.25s; }
.mbtn-cancel { background: #f1f5f9; color: var(--text-primary); }
.mbtn-cancel:hover { background: #e2e8f0; }
.mbtn-delete { background: linear-gradient(135deg,#ef4444,#dc2626); color: white; }
.mbtn-delete:hover { transform: translateY(-2px); box-shadow: 0 8px 20px rgba(239,68,68,0.4); }

@media(max-width:1024px) { .stats-row { grid-template-columns: repeat(2, 1fr); } }
@media(max-width:768px) {
    .stats-row { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .stat-card { padding: 1.1rem 1rem; }
    .stat-icon { width: 46px; height: 46px; font-size: 1rem; }
    .stat-val { font-size: 1.6rem; }
    .stat-lbl { font-size: 0.75rem; }
    .content-grid { grid-template-columns: 1fr; }
    .page-header { padding: 1.5rem; border-radius: 20px; }
    .filter-bar { flex-direction: column; align-items: stretch; }
    .divider-v { display: none; }
    .viewers-panel { width: 100%; border-radius: 24px 24px 0 0; }
}
@media(max-width:480px) {
    .stats-row { grid-template-columns: 1fr 1fr; }
    .stat-card { justify-content: flex-start; }
    .pill-group { gap: 0.4rem; }
}
</style>
</head>
<body>

<div class="container-fluid px-4 py-4">

    <!-- Page Header -->
    <div class="page-header">
        <div class="row align-items-center">
            <div class="col-md-8 col-12">
                <h1 class="h3 mb-2 fw-bold">
                    <i class="fas fa-layer-group me-3"></i>My Content
                </h1>
                <p class="mb-0 opacity-90 fs-6">All your uploaded materials and lectures in one place.</p>
            </div>
            <div class="col-md-4 col-12 text-md-end mt-3 mt-md-0 d-flex gap-2 justify-content-md-end flex-wrap">
                <a href="upload_combined.php" class="header-btn">
                    <i class="fas fa-file-arrow-up"></i> Upload Content
                </a>
                <a href="teacher_dashboard.php" class="header-btn">
                    <i class="fas fa-home"></i> Dashboard
                </a>
            </div>
        </div>
    </div>

    <!-- CHANGE 4: Stats Row — now 4 cards -->
    <div class="stats-row">
        <div class="stat-card s-total">
            <div class="stat-icon"><i class="fas fa-layer-group"></i></div>
            <div>
                <div class="stat-val"><?= $stats['total'] ?></div>
                <div class="stat-lbl">Total Uploads</div>
            </div>
        </div>
        <div class="stat-card s-materials">
            <div class="stat-icon"><i class="fas fa-file"></i></div>
            <div>
                <div class="stat-val"><?= $stats['total_materials'] ?></div>
                <div class="stat-lbl">Study Materials</div>
            </div>
        </div>
        <div class="stat-card s-lectures">
            <div class="stat-icon"><i class="fas fa-video"></i></div>
            <div>
                <div class="stat-val"><?= $stats['total_lectures'] ?></div>
                <div class="stat-lbl">Video Lectures</div>
            </div>
        </div>
        <!-- CHANGE 4: New total views stat -->
        <div class="stat-card s-views">
            <div class="stat-icon"><i class="fas fa-eye"></i></div>
            <div>
                <div class="stat-val"><?= $total_views ?></div>
                <div class="stat-lbl">Total Views</div>
            </div>
        </div>
    </div>

    <!-- Filter Bar -->
    <form method="GET" id="filter-form">
        <div class="filter-bar">
            <div class="pill-group">
                <a href="?tab=all&q=<?= urlencode($search) ?>"
                   class="filter-pill <?= $tab === 'all' ? 'active' : '' ?>">
                    <i class="fas fa-border-all"></i> All
                    <span class="count"><?= count($all_items) ?></span>
                </a>
                <a href="?tab=materials&q=<?= urlencode($search) ?>"
                   class="filter-pill <?= $tab === 'materials' ? 'active' : '' ?>">
                    <i class="fas fa-file"></i> Materials
                    <span class="count"><?= count($materials) ?></span>
                </a>
                <a href="?tab=lectures&q=<?= urlencode($search) ?>"
                   class="filter-pill <?= $tab === 'lectures' ? 'active' : '' ?>">
                    <i class="fas fa-video"></i> Lectures
                    <span class="count"><?= count($lectures) ?></span>
                </a>
            </div>
            <div class="divider-v"></div>
            <div class="search-wrap">
                <i class="fas fa-search"></i>
                <input type="text" name="q"
                       placeholder="Search title or subject…"
                       value="<?= htmlspecialchars($search) ?>"
                       onchange="document.getElementById('filter-form').submit()">
                <input type="hidden" name="tab" value="<?= $tab ?>">
            </div>
        </div>
    </form>

    <!-- Content Grid -->
    <div class="content-grid">
        <?php if (empty($display_items)): ?>
        <div class="empty-state">
            <i class="fas fa-folder-open"></i>
            <h3>Nothing here yet</h3>
            <p><?= !empty($search) ? 'No results for "'.htmlspecialchars($search).'"' : 'Start uploading materials or lectures for your students.' ?></p>
            <?php if (empty($search)): ?>
            <div class="mt-4">
                <a href="upload_combined.php" class="empty-cta"><i class="fas fa-file-arrow-up"></i> Upload Material</a>
                <a href="upload_combined.php" class="empty-cta red-cta"><i class="fas fa-video"></i> Upload Lecture</a>
            </div>
            <?php endif; ?>
        </div>

        <?php else: ?>
        <?php foreach ($display_items as $item):
            $isLecture = ($item['content_type'] === 'lecture');
            $ftype     = $item['file_type'];
            $ytId      = $isLecture ? ytId($item['file_path']) : null;
            $thClass   = 'th-' . ($ftype === 'other' ? 'other' : $ftype);
            $icClass   = 'ic-' . ($ftype === 'other' ? 'other' : $ftype);
            $typeIcon  = match($ftype) { 'pdf'=>'fa-file-pdf','ppt'=>'fa-file-powerpoint','link'=>'fa-link','video'=>'fa-play-circle', default=>'fa-file' };
            $typeLbl   = match($ftype) { 'pdf'=>'PDF','ppt'=>'PPT','link'=>'Link','video'=>'Video', default=>'File' };
            $tbClass   = 'tb-' . ($ftype === 'other' ? 'other' : $ftype);
            $deleteUrl = $isLecture
                ? "my_content.php?del_lec={$item['id']}&tab=$tab"
                : "my_content.php?del_mat={$item['id']}&tab=$tab";
            $viewUrl   = htmlspecialchars($item['file_path']);
            $viewCount = $item['view_count'] ?? 0;
            $itemType  = $isLecture ? 'lecture' : 'material';
        ?>
        <div class="content-card">

            <!-- Thumbnail -->
            <div class="card-thumb <?= $thClass ?>">
                <?php if ($isLecture && $ytId): ?>
                    <img class="yt-thumb-img" src="https://img.youtube.com/vi/<?= $ytId ?>/mqdefault.jpg" alt="thumb" loading="lazy">
                    <div class="play-overlay"><div class="play-circle"><i class="fas fa-play"></i></div></div>
                <?php elseif ($isLecture): ?>
                    <div class="play-overlay" style="background:rgba(0,0,0,0.18);">
                        <i class="fas fa-play-circle thumb-icon ic-video"></i>
                    </div>
                <?php else: ?>
                    <i class="fas <?= $typeIcon ?> thumb-icon <?= $icClass ?>"></i>
                <?php endif; ?>
                <div class="ribbon <?= $isLecture ? 'ribbon-lecture' : 'ribbon-material' ?>">
                    <i class="fas <?= $isLecture ? 'fa-video' : 'fa-file' ?>"></i>
                    <?= $isLecture ? 'LECTURE' : 'MATERIAL' ?>
                </div>
                <div class="live-badge">
                    <i class="fas fa-circle" style="font-size:6px;"></i> LIVE
                </div>
            </div>

            <!-- Body -->
            <div class="card-body-inner">
                <div class="card-title-text"><?= htmlspecialchars($item['title']) ?></div>
                <div class="card-subject">
                    <span class="subject-chip">
                        <i class="fas fa-book-open"></i>
                        <?= htmlspecialchars($item['subject_name']) ?>
                        &nbsp;·&nbsp;
                        <?= htmlspecialchars($item['subject_code']) ?>
                    </span>
                </div>
                <!-- CHANGE 2: Views chip -->
                <div class="meta-row">
                    <span class="type-badge <?= $tbClass ?>">
                        <i class="fas <?= $typeIcon ?>"></i><?= $typeLbl ?>
                    </span>
                    <div style="display:flex;align-items:center;gap:6px;">
                        <!-- Views chip — clickable if views > 0 -->
                        <?php if ($viewCount > 0): ?>
                        <span class="views-chip"
                              onclick="openViewers(<?= $item['id'] ?>,'<?= $itemType ?>','<?= htmlspecialchars(addslashes($item['title'])) ?>')">
                            <i class="fas fa-eye"></i>
                            <?= $viewCount ?> view<?= $viewCount > 1 ? 's' : '' ?>
                        </span>
                        <?php else: ?>
                        <span class="views-chip zero">
                            <i class="fas fa-eye"></i> 0 views
                        </span>
                        <?php endif; ?>
                        <span class="live-pill-sm">✓ Live</span>
                    </div>
                </div>
            </div>

            <div class="card-date">
                <i class="far fa-calendar"></i>
                <?= date('d M Y', strtotime($item['created_at'])) ?>
            </div>

            <!-- Actions -->
            <div class="card-actions">
                <a href="<?= $viewUrl ?>" target="_blank" class="ca-btn ca-view">
                    <i class="fas <?= $isLecture ? 'fa-play' : 'fa-eye' ?>"></i>
                    <?= $isLecture ? 'Watch' : 'View' ?>
                </a>
                <button type="button" class="ca-btn ca-delete"
                        onclick="confirmDelete('<?= $deleteUrl ?>','<?= htmlspecialchars(addslashes($item['title'])) ?>')">
                    <i class="fas fa-trash"></i> Delete
                </button>
            </div>
        </div>
        <?php endforeach; ?>
        <?php endif; ?>
    </div>

</div>

<!-- CHANGE 2: Viewers slide-up panel -->
<div class="viewers-overlay" id="viewersOverlay" onclick="closeViewers()"></div>
<div class="viewers-panel" id="viewersPanel">
    <div class="vp-header">
        <div class="vp-title">
            <i class="fas fa-eye"></i>
            Viewed By
            <span class="vp-count" id="vpCount">0</span>
        </div>
        <button class="vp-close" onclick="closeViewers()"><i class="fas fa-times"></i></button>
    </div>
    <div class="vp-content-title" id="vpContentTitle">
        <strong>Loading...</strong>
    </div>
    <div class="vp-list" id="vpList">
        <div class="vp-loading">
            <i class="fas fa-spinner"></i>
            Loading viewers...
        </div>
    </div>
</div>

<!-- Delete Modal -->
<div class="modal-overlay" id="del-modal">
    <div class="modal-box">
        <div class="modal-icon">🗑️</div>
        <h3>Delete Content?</h3>
        <p id="modal-msg">Are you sure you want to delete this item? This cannot be undone.</p>
        <div class="modal-btns">
            <button class="mbtn mbtn-cancel" onclick="closeModal()">Cancel</button>
            <a href="#" id="modal-confirm-link" class="mbtn mbtn-delete">Yes, Delete</a>
        </div>
    </div>
</div>

<!-- Toast -->
<div class="toast-bar" id="toast-bar">
    <i class="fas fa-circle-check"></i>
    <span id="toast-text"></span>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
// ── Delete Modal ──────────────────────────────────────────────────
function confirmDelete(url, title) {
    document.getElementById('modal-msg').textContent = `Delete "${title}"? This cannot be undone.`;
    document.getElementById('modal-confirm-link').href = url;
    document.getElementById('del-modal').classList.add('show');
}
function closeModal() { document.getElementById('del-modal').classList.remove('show'); }
document.getElementById('del-modal').addEventListener('click', function(e) { if (e.target === this) closeModal(); });

// ── Toast ──────────────────────────────────────────────────────────
(function() {
    const params = new URLSearchParams(window.location.search);
    const msg = params.get('toast'); const tt = params.get('tt');
    if (msg) {
        const bar = document.getElementById('toast-bar');
        document.getElementById('toast-text').textContent = decodeURIComponent(msg);
        bar.classList.add('toast-' + (tt || 'success'));
        bar.style.display = 'flex';
        setTimeout(() => bar.style.display = 'none', 3500);
        history.replaceState({}, '', window.location.pathname + '?tab=<?= $tab ?>');
    }
})();

document.querySelector('.search-wrap input').addEventListener('keydown', function(e) {
    if (e.key === 'Enter') { e.preventDefault(); document.getElementById('filter-form').submit(); }
});

// ── CHANGE 2: Viewers panel ────────────────────────────────────────
function openViewers(id, type, title) {
    // Open panel + overlay
    document.getElementById('viewersOverlay').classList.add('open');
    document.getElementById('viewersPanel').classList.add('open');
    document.body.style.overflow = 'hidden';

    // Set title
    document.getElementById('vpContentTitle').innerHTML = `<strong>${title}</strong>`;
    document.getElementById('vpCount').textContent = '...';

    // Show loading
    document.getElementById('vpList').innerHTML = `
        <div class="vp-loading">
            <i class="fas fa-spinner"></i>
            Loading viewers...
        </div>`;

    // Fetch viewers
    fetch(`?ajax=viewers&type=${type}&id=${id}`)
        .then(r => r.json())
        .then(data => {
            document.getElementById('vpCount').textContent = data.count;

            if (data.count === 0) {
                document.getElementById('vpList').innerHTML = `
                    <div class="vp-empty">
                        <i class="fas fa-eye-slash"></i>
                        <p>No one has viewed this ${type} yet.</p>
                    </div>`;
                return;
            }

            let html = '';
            data.viewers.forEach(v => {
                const pic = v.profile_picture
                    ? `<img src="${v.profile_picture}" alt="">`
                    : v.initials;
                html += `
                    <div class="vp-item">
                        <div class="vp-avatar">${pic}</div>
                        <div class="vp-info">
                            <div class="vp-name">${v.full_name}</div>
                            <div class="vp-meta">
                                ${v.branch ? `${v.branch} · Sem ${v.semester}` : 'Student'}
                            </div>
                        </div>
                        <div class="vp-time">${v.ago}</div>
                    </div>`;
            });
            document.getElementById('vpList').innerHTML = html;
        })
        .catch(() => {
            document.getElementById('vpList').innerHTML = `
                <div class="vp-empty">
                    <i class="fas fa-exclamation-circle"></i>
                    <p>Could not load viewers. Please try again.</p>
                </div>`;
        });
}

function closeViewers() {
    document.getElementById('viewersOverlay').classList.remove('open');
    document.getElementById('viewersPanel').classList.remove('open');
    document.body.style.overflow = '';
}

// Close viewers panel on Escape
document.addEventListener('keydown', e => { if (e.key === 'Escape') closeViewers(); });
</script>
</body>
</html>