<?php
session_start();
if (!isset($_SESSION['teacher_id']) || !isset($_SESSION['teacher_name'])) {
    header("Location: Teacher_login.php");
    exit;
}
require_once "../config.php";

$teacherName = $_SESSION['teacher_name'];
$teacherId   = $_SESSION['teacher_id'];

$stmt = $conn->prepare("SELECT profile_completion, profile_picture, department, display_name FROM teachers WHERE teacher_id = ? LIMIT 1");
$stmt->bind_param("i", $teacherId);
$stmt->execute();
$teacher = $stmt->get_result()->fetch_assoc();
$profileCompletion = (int)($teacher['profile_completion'] ?? 0);
$_SESSION['profile_completion'] = $profileCompletion;
$profilePic  = $teacher['profile_picture'] ?? '';
$department  = $teacher['department'] ?? '';
$displayName = $teacher['display_name'] ?: $teacherName;

$stmtM = $conn->prepare("SELECT COUNT(*) as total FROM materials WHERE teacher_id = ?");
$stmtM->bind_param("i", $teacherId);
$stmtM->execute();
$totalMaterials = (int)$stmtM->get_result()->fetch_assoc()['total'];

$stmtL = $conn->prepare("SELECT COUNT(*) as total FROM lectures WHERE teacher_id = ?");
$stmtL->bind_param("i", $teacherId);
$stmtL->execute();
$totalLectures = (int)$stmtL->get_result()->fetch_assoc()['total'];

$stmtT = $conn->prepare("SELECT COUNT(*) as total FROM tests WHERE teacher_id = ? AND status='active'");
$stmtT->bind_param("i", $teacherId);
$stmtT->execute();
$activeTests = (int)$stmtT->get_result()->fetch_assoc()['total'];

$stmtS = $conn->prepare("SELECT COUNT(DISTINCT ta.student_id) as cnt FROM test_attempts ta JOIN tests t ON ta.test_id=t.test_id WHERE t.teacher_id=?");
$stmtS->bind_param("i", $teacherId);
$stmtS->execute();
$totalStudents = (int)$stmtS->get_result()->fetch_assoc()['cnt'];

$stmtPend = $conn->prepare("SELECT COUNT(*) as cnt FROM test_attempts ta JOIN tests t ON ta.test_id=t.test_id WHERE t.teacher_id=? AND ta.attempt_status='submitted' AND t.test_type IN ('theory','mixed')");
$stmtPend->bind_param("i", $teacherId);
$stmtPend->execute();
$pendingPapers = (int)$stmtPend->get_result()->fetch_assoc()['cnt'];

$stmtN = $conn->prepare("SELECT COUNT(*) as cnt FROM notifications WHERE user_id=? AND user_role='teacher' AND is_read=0");
$stmtN->bind_param("i", $teacherId);
$stmtN->execute();
$unreadNotifs = (int)$stmtN->get_result()->fetch_assoc()['cnt'];

$stmtUp = $conn->prepare("SELECT t.test_id, t.title, t.available_till, t.test_type, sm.subject_name, COUNT(ta.attempt_id) as attempts FROM tests t JOIN subjects_master sm ON t.subject_id=sm.subject_id LEFT JOIN test_attempts ta ON ta.test_id=t.test_id WHERE t.teacher_id=? AND t.status='active' AND t.available_till BETWEEN NOW() AND DATE_ADD(NOW(), INTERVAL 7 DAY) GROUP BY t.test_id ORDER BY t.available_till ASC LIMIT 3");
$stmtUp->bind_param("i", $teacherId);
$stmtUp->execute();
$upcomingDeadlines = $stmtUp->get_result()->fetch_all(MYSQLI_ASSOC);

$stmtPL = $conn->prepare("SELECT ta.attempt_id, ta.student_id, t.title, t.test_id, s.full_name AS student_name, ta.submitted_at FROM test_attempts ta JOIN tests t ON ta.test_id=t.test_id JOIN students s ON ta.student_id=s.student_id WHERE t.teacher_id=? AND ta.attempt_status='submitted' AND t.test_type IN ('theory','mixed') ORDER BY ta.submitted_at ASC LIMIT 3");
$stmtPL->bind_param("i", $teacherId);
$stmtPL->execute();
$pendingList = $stmtPL->get_result()->fetch_all(MYSQLI_ASSOC);

$stmtRT = $conn->prepare("SELECT t.test_id, t.title, t.test_type, t.status, sm.subject_name, COUNT(ta.attempt_id) as attempts, COALESCE(AVG(ta.percentage),0) as avg_pct FROM tests t JOIN subjects_master sm ON t.subject_id=sm.subject_id LEFT JOIN test_attempts ta ON ta.test_id=t.test_id AND ta.attempt_status IN ('checked','finalized') WHERE t.teacher_id=? GROUP BY t.test_id ORDER BY t.created_at DESC LIMIT 4");
$stmtRT->bind_param("i", $teacherId);
$stmtRT->execute();
$recentTests = $stmtRT->get_result()->fetch_all(MYSQLI_ASSOC);

$stmtRM = $conn->prepare("SELECT m.title, m.file_type, m.status, sm.subject_name, m.created_at FROM materials m JOIN subjects_master sm ON m.subject_id=sm.subject_id WHERE m.teacher_id=? ORDER BY m.created_at DESC LIMIT 4");
$stmtRM->bind_param("i", $teacherId);
$stmtRM->execute();
$recentMaterials = $stmtRM->get_result()->fetch_all(MYSQLI_ASSOC);

function human_time_diff($ts) {
    $d = time() - $ts;
    if ($d < 60)    return 'Just now';
    if ($d < 3600)  return floor($d/60).'m ago';
    if ($d < 86400) return floor($d/3600).'h ago';
    return floor($d/86400).'d ago';
}

$firstName = explode(' ', $teacherName)[0];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Teacher Dashboard | PolyTeach</title>
<meta name="viewport" content="width=device-width, initial-scale=1">
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
<style>
/* ══════════════════════════════════════════
   POLYTEACH COLOUR PALETTE
   Lilac Blue  #B7C3E8
   Solid Blue  #BEA2D7
   Sailing     #4569AD
   Dive        #1F3F74
   Deep Sea    #14366D
   Night Time  #081F44
══════════════════════════════════════════ */
:root {
    --lilac:    #B7C3E8;
    --solid:    #BEA2D7;
    --sailing:  #4569AD;
    --dive:     #1F3F74;
    --deepsea:  #14366D;
    --night:    #081F44;

    /* Gradients */
    --pg:       linear-gradient(135deg, #4569AD 0%, #1F3F74 100%);
    --pg-deep:  linear-gradient(135deg, #1F3F74 0%, #081F44 100%);
    --pg-soft:  linear-gradient(135deg, rgba(69,105,173,0.10) 0%, rgba(31,63,116,0.08) 100%);
    --pg-lilac: linear-gradient(135deg, rgba(183,195,232,0.18) 0%, rgba(190,162,215,0.14) 100%);

    /* Accents */
    --amber:    #f59e0b;
    --emerald:  #10b981;
    --rose:     #f43f5e;

    /* Surface */
    --bg:       #f2f5fb;
    --card:     #ffffff;
    --text:     #0d1b3e;
    --muted:    #5a6e99;
    --border:   rgba(69,105,173,0.13);

    /* Sidebar */
    --sb-bg:    #081F44;
    --sb-w:     262px;

    --radius:   20px;
    --shadow:   0 2px 20px rgba(20,54,109,0.09);
    --shadow-h: 0 12px 40px rgba(20,54,109,0.18);
}

*, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
html, body { overflow-x: hidden; max-width: 100%; }
body { font-family: 'Inter', sans-serif; background: var(--bg); color: var(--text); font-size: 14px; overflow-x: hidden; }

/* ════════════ SIDEBAR ════════════ */
.sidebar {
    position: fixed; top: 0; left: 0; bottom: 0;
    width: var(--sb-w);
    background: var(--sb-bg);
    display: flex; flex-direction: column;
    z-index: 1000;
    box-shadow: 4px 0 28px rgba(8,31,68,0.35);
    transition: transform .32s cubic-bezier(.4,0,.2,1);
}
.sidebar::before {
    content: '';
    position: absolute; inset: 0;
    background:
        radial-gradient(ellipse 200px 200px at 10% 10%, rgba(69,105,173,0.25) 0%, transparent 70%),
        radial-gradient(ellipse 150px 150px at 90% 90%, rgba(190,162,215,0.15) 0%, transparent 70%);
    pointer-events: none;
}
.sb-brand {
    display: flex; align-items: center; gap: 12px;
    padding: 22px 20px 18px;
    border-bottom: 1px solid rgba(183,195,232,0.10);
    text-decoration: none; position: relative; z-index: 1;
}
.sb-logo { width: 44px; height: 44px; border-radius: 13px; object-fit: cover; border: 2px solid rgba(183,195,232,0.20); box-shadow: 0 4px 14px rgba(0,0,0,0.3); }
.sb-name { font-size: 20px; font-weight: 800; color: white; letter-spacing: 0.2px; }

.sb-nav { flex: 1; padding: 14px 12px; overflow-y: auto; position: relative; z-index: 1; }
.sb-nav::-webkit-scrollbar { width: 0; }
.sb-lbl { font-size: 9.5px; font-weight: 700; color: rgba(183,195,232,0.35); letter-spacing: 2px; text-transform: uppercase; padding: 14px 12px 6px; }

.sb-nav a {
    display: flex; align-items: center; gap: 11px;
    color: rgba(183,195,232,0.55);
    padding: 11px 14px; border-radius: 12px;
    text-decoration: none; font-size: 14px; font-weight: 500;
    margin-bottom: 2px; transition: all .22s ease; position: relative;
}
.sb-nav a i { width: 20px; font-size: 14px; flex-shrink: 0; text-align: center; }
.sb-nav a:hover { background: rgba(183,195,232,0.08); color: rgba(255,255,255,0.90); }
.sb-nav a.active {
    background: linear-gradient(135deg, rgba(69,105,173,0.35), rgba(31,63,116,0.25));
    color: white;
    border: 1px solid rgba(183,195,232,0.18);
}
.sb-nav a.active::before {
    content: ''; position: absolute; left: 0; top: 22%; bottom: 22%;
    width: 3px; background: var(--lilac); border-radius: 0 4px 4px 0;
}
.nb      { margin-left: auto; background: var(--rose);  color: white; font-size: 9.5px; font-weight: 700; padding: 2px 7px; border-radius: 20px; line-height: 1.4; }
.nb-warn { margin-left: auto; background: var(--amber); color: white; font-size: 9.5px; font-weight: 700; padding: 2px 7px; border-radius: 20px; line-height: 1.4; }

.sb-foot { padding: 12px; border-top: 1px solid rgba(183,195,232,0.08); position: relative; z-index: 1; }
.sb-foot a { display: flex; align-items: center; gap: 10px; color: rgba(183,195,232,0.35); padding: 10px 14px; border-radius: 12px; text-decoration: none; font-size: 13.5px; font-weight: 500; transition: all .2s; }
.sb-foot a i { width: 18px; text-align: center; }
.sb-foot a:hover { background: rgba(244,63,94,0.1); color: #ff6b6b; }

/* ════════════ MOBILE HEADER ════════════ */
.mob-header {
    display: none; position: fixed; top: 0; left: 0; right: 0;
    background: white; border-bottom: 1px solid var(--border);
    box-shadow: 0 2px 16px rgba(20,54,109,0.08);
    z-index: 1500; padding: 10px 16px;
    align-items: center; justify-content: space-between; height: 58px;
}
.mh-brand { display: flex; align-items: center; gap: 9px; font-size: 18px; font-weight: 800; color: var(--sailing); text-decoration: none; }
.mh-brand img { width: 32px; height: 32px; border-radius: 9px; object-fit: cover; }
.mh-right { display: flex; align-items: center; gap: 10px; flex-shrink: 0; }
.mh-bell { position: relative; width: 38px; height: 38px; background: var(--pg-soft); border-radius: 11px; display: flex; align-items: center; justify-content: center; color: var(--sailing); font-size: 16px; text-decoration: none; }
.mh-bell .bell-count { position: absolute; top: -4px; right: -4px; background: var(--rose); color: white; font-size: 9px; font-weight: 700; padding: 1px 5px; border-radius: 20px; border: 2px solid white; line-height: 1.3; }
.mh-avatar    { width: 36px; height: 36px; border-radius: 50%; object-fit: cover; border: 2px solid var(--border); display: block; flex-shrink: 0; }
.mh-avatar-ph { width: 36px; height: 36px; border-radius: 50%; background: var(--pg); display: flex; align-items: center; justify-content: center; color: white; font-weight: 700; font-size: 14px; text-decoration: none; flex-shrink: 0; }

/* ════════════ MAIN ════════════ */
.main { margin-left: var(--sb-w); padding: 28px 30px; min-height: 100vh; width: calc(100% - var(--sb-w)); animation: pageIn .4s ease; }
@keyframes pageIn { from{opacity:0;transform:translateY(8px)} to{opacity:1;transform:translateY(0)} }

/* ── PROFILE ALERT ── */
.profile-alert {
    background: linear-gradient(135deg, #fff3e0, #ffe0b2);
    border: 2px solid var(--amber);
    border-radius: var(--radius);
    padding: 16px 22px;
    display: flex; align-items: center; gap: 16px;
    margin-bottom: 20px; position: relative;
    animation: alertPulse 2s ease-in-out infinite alternate;
    flex-wrap: wrap;
}
@keyframes alertPulse { from { box-shadow: 0 0 0 0 rgba(245,158,11,0.15); } to { box-shadow: 0 0 0 8px rgba(245,158,11,0); } }
.alert-icon { width: 48px; height: 48px; border-radius: 12px; background: linear-gradient(135deg, var(--amber), #d97706); display: flex; align-items: center; justify-content: center; color: white; font-size: 20px; flex-shrink: 0; }
.alert-body { flex: 1; min-width: 0; }
.alert-title { font-size: 14px; font-weight: 800; color: #92400e; margin-bottom: 3px; }
.alert-sub   { font-size: 12px; color: #b45309; font-weight: 500; }
.alert-btn { background: linear-gradient(135deg, var(--amber), #d97706); color: white; border: none; padding: 9px 18px; border-radius: 10px; font-size: 12px; font-weight: 700; font-family: 'Inter', sans-serif; cursor: pointer; text-decoration: none; white-space: nowrap; transition: all 0.2s; flex-shrink: 0; }
.alert-btn:hover { transform: translateY(-2px); box-shadow: 0 6px 16px rgba(245,158,11,0.4); color: white; }
.alert-close { position: absolute; top: 12px; right: 12px; background: none; border: none; color: #92400e; font-size: 14px; cursor: pointer; opacity: 0.6; transition: opacity 0.2s; }
.alert-close:hover { opacity: 1; }

/* ════════════ WELCOME BANNER ════════════ */
.welcome-banner {
    background: var(--pg-deep);
    border-radius: 24px;
    padding: 28px 32px;
    margin-bottom: 26px;
    position: relative; overflow: hidden;
    box-shadow: 0 12px 40px rgba(8,31,68,0.30);
    display: flex; justify-content: space-between; align-items: center;
}
.welcome-banner::before { content:''; position:absolute; width:300px; height:300px; border-radius:50%; background:rgba(183,195,232,0.06); top:-120px; right:-70px; }
.welcome-banner::after  { content:''; position:absolute; width:180px; height:180px; border-radius:50%; background:rgba(190,162,215,0.05); bottom:-60px; right:200px; }
.wb-shimmer { position:absolute; top:0; left:0; right:0; height:3px; background:linear-gradient(90deg,transparent,rgba(183,195,232,0.7),transparent); animation:shimmer 3s infinite; }
@keyframes shimmer { 0%{transform:translateX(-100%)} 100%{transform:translateX(100%)} }

.wb-left { z-index:1; min-width:0; flex:1; }
.wb-left h1 { font-size: clamp(1.25rem,3vw,1.7rem); font-weight:800; color:white; margin:0 0 5px; letter-spacing:-.3px; }
.wb-left p  { font-size:13px; color:rgba(183,195,232,0.65); margin:0; }
.wb-right { z-index:1; display:flex; align-items:center; gap:12px; flex-shrink:0; }
.wb-avatar    { width:56px; height:56px; border-radius:50%; object-fit:cover; border:3px solid rgba(183,195,232,0.25); box-shadow:0 4px 16px rgba(0,0,0,0.25); }
.wb-avatar-ph { width:56px; height:56px; border-radius:50%; background:rgba(183,195,232,0.15); border:3px solid rgba(183,195,232,0.25); display:flex; align-items:center; justify-content:center; color:white; font-weight:800; font-size:20px; }
.wb-info { text-align:right; }
.wb-info .wb-name { font-size:13.5px; font-weight:700; color:white; }
.wb-info .wb-dept { font-size:11px; color:rgba(183,195,232,0.55); margin-top:2px; }

/* ════════════ QUICK ACTIONS ════════════ */
.qa-grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 14px; margin-bottom: 24px; }
.qa-card {
    background: var(--card); border-radius: 14px;
    border: 1px solid var(--border); padding: 16px 14px;
    display: flex; align-items: center; gap: 12px;
    text-decoration: none; color: var(--text);
    transition: all .25s ease; box-shadow: var(--shadow); min-width: 0;
}
.qa-card:hover { transform: translateY(-5px); box-shadow: var(--shadow-h); color: var(--text); border-color: rgba(69,105,173,0.3); }
.qa-icon { width: 42px; height: 42px; border-radius: 11px; display: flex; align-items: center; justify-content: center; font-size: 17px; color: white; flex-shrink: 0; transition: transform .25s ease; }
.qa-card:hover .qa-icon { transform: scale(1.1); }
.qa-label { font-size: 12px; font-weight: 700; color: var(--text); }
.qa-sub   { font-size: 10px; color: var(--muted); }
.qa-disabled { opacity: 0.45; pointer-events: none; position: relative; }
.qa-disabled::after { content: '🔒'; position: absolute; top: 8px; right: 10px; font-size: 11px; }

/* ════════════ STAT CARDS ════════════ */
.stats-row { display:grid; grid-template-columns:repeat(4,1fr); gap:16px; margin-bottom:26px; }

.sc {
    background: var(--card);
    border-radius: var(--radius);
    padding: 20px 18px 18px;
    border: 1px solid var(--border);
    box-shadow: var(--shadow);
    transition: all .3s cubic-bezier(.4,0,.2,1);
    position: relative; overflow: hidden; cursor: default;
}
.sc::after { content:''; position:absolute; bottom:0; left:0; right:0; height:3px; border-radius:0 0 var(--radius) var(--radius); }
.sc.c1::after { background: var(--pg); }
.sc.c2::after { background: linear-gradient(90deg,var(--amber),#fbbf24); }
.sc.c3::after { background: linear-gradient(90deg,var(--emerald),#34d399); }
.sc.c4::after { background: linear-gradient(90deg,var(--rose),#fb7185); }
.sc::before { content:''; position:absolute; top:-30px; right:-30px; width:100px; height:100px; border-radius:50%; opacity:.04; transition:opacity .3s; }
.sc.c1::before { background:var(--sailing); }
.sc.c2::before { background:var(--amber); }
.sc.c3::before { background:var(--emerald); }
.sc.c4::before { background:var(--rose); }
.sc:hover { transform:translateY(-6px); box-shadow:var(--shadow-h); }
.sc:hover::before { opacity:.08; }

.sc-top { display:flex; justify-content:space-between; align-items:flex-start; margin-bottom:14px; }
.sc-icon { width:48px; height:48px; border-radius:14px; display:flex; align-items:center; justify-content:center; font-size:18px; color:white; }
.c1 .sc-icon { background:var(--pg);                                              box-shadow:0 4px 14px rgba(69,105,173,0.35); }
.c2 .sc-icon { background:linear-gradient(135deg,var(--amber),#d97706);           box-shadow:0 4px 14px rgba(245,158,11,0.35); }
.c3 .sc-icon { background:linear-gradient(135deg,var(--emerald),#059669);         box-shadow:0 4px 14px rgba(16,185,129,0.35); }
.c4 .sc-icon { background:linear-gradient(135deg,var(--rose),#e11d48);            box-shadow:0 4px 14px rgba(244,63,94,0.35); }

.sc-badge { font-size:10px; font-weight:700; padding:3px 9px; border-radius:20px; white-space:nowrap; }
.tu { background:rgba(16,185,129,0.1);  color:#065f46; }
.ti { background:rgba(69,105,173,0.1);  color:var(--sailing); }
.tw { background:rgba(245,158,11,0.1);  color:#b45309; }
.td { background:rgba(244,63,94,0.1);   color:#be123c; }

.sc-val { font-size:30px; font-weight:800; color:var(--text); line-height:1; }
.sc-lbl { font-size:12px; color:var(--muted); font-weight:500; margin-top:4px; }
.sc-sub { font-size:11px; color:var(--muted); margin-top:5px; }
.sc-sub strong { color:var(--sailing); font-weight:700; }

/* ════════════ SECTION HEADER ════════════ */
.sh {
    display:flex; align-items:center; gap:10px;
    font-size:14px; font-weight:700; color:var(--text);
    margin-bottom:16px;
}
.sh::after { content:''; flex:1; height:1px; background:var(--border); }
.sh i { color:var(--sailing); }

/* ════════════ BASE CARD ════════════ */
.dc { background:var(--card); border-radius:var(--radius); border:1px solid var(--border); box-shadow:var(--shadow); padding:20px; transition:box-shadow .3s ease; }
.dc:hover { box-shadow:var(--shadow-h); }
.ctitle { font-size:13px; font-weight:700; color:var(--text); margin-bottom:16px; display:flex; align-items:center; gap:8px; flex-wrap:wrap; }
.ctitle i { color:var(--sailing); }
.nodata { text-align:center; padding:20px; color:var(--muted); font-size:12px; }
.nodata i { font-size:26px; display:block; margin-bottom:8px; opacity:.25; }
.clink { display:block; text-align:center; font-size:12px; color:var(--sailing); font-weight:600; margin-top:12px; text-decoration:none; padding:6px; border-radius:10px; transition:background .2s; }
.clink:hover { background:var(--pg-soft); color:var(--sailing); }

/* ════════════ DEADLINE ROWS ════════════ */
.dl-row { display:flex; align-items:center; gap:11px; padding:11px; border-radius:14px; background:linear-gradient(135deg,rgba(245,158,11,0.08),rgba(245,158,11,0.04)); border:1px solid rgba(245,158,11,0.22); margin-bottom:8px; transition:all .22s ease; min-width:0; }
.dl-row:hover { background:rgba(245,158,11,0.12); border-color:rgba(245,158,11,0.4); transform:translateX(4px); box-shadow:0 4px 14px rgba(245,158,11,0.12); }
.dl-clock { width:42px; height:42px; border-radius:12px; background:linear-gradient(135deg,var(--amber),#d97706); display:flex; flex-direction:column; align-items:center; justify-content:center; color:white; flex-shrink:0; box-shadow:0 4px 10px rgba(245,158,11,0.35); }
.dl-clock .ddays { font-size:15px; font-weight:800; line-height:1; }
.dl-clock .dlbl  { font-size:8px; font-weight:700; opacity:.85; text-transform:uppercase; }
.dl-name { font-size:12px; font-weight:600; color:var(--text); white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
.dl-sub  { font-size:10px; color:var(--muted); margin-top:1px; }
.dl-att  { text-align:right; flex-shrink:0; }
.dl-att-v { font-size:13px; font-weight:700; color:var(--sailing); }
.dl-att-l { font-size:10px; color:var(--muted); }

/* ════════════ PENDING PAPER ROWS ════════════ */
.pp-row { display:flex; align-items:center; gap:11px; padding:11px; border-radius:14px; background:var(--pg-soft); border:1px solid var(--border); margin-bottom:8px; transition:all .22s ease; min-width:0; }
.pp-row:hover { background:linear-gradient(135deg,rgba(69,105,173,0.12),rgba(31,63,116,0.08)); border-color:rgba(69,105,173,0.3); transform:translateX(4px); box-shadow:0 4px 14px rgba(69,105,173,0.12); }
.pp-ico { width:38px; height:38px; border-radius:12px; background:rgba(69,105,173,0.12); color:var(--sailing); display:flex; align-items:center; justify-content:center; flex-shrink:0; font-size:15px; }
.pp-title   { font-size:12px; font-weight:600; color:var(--text); white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
.pp-student { font-size:10px; color:var(--muted); margin-top:1px; }
.pp-btn { background:var(--pg); color:white; border:none; padding:6px 12px; border-radius:10px; font-size:10px; font-weight:700; text-decoration:none; transition:all .2s; white-space:nowrap; font-family:'Inter',sans-serif; cursor:pointer; flex-shrink:0; box-shadow:0 3px 10px rgba(69,105,173,0.28); }
.pp-btn:hover { transform:translateY(-1px); box-shadow:0 6px 18px rgba(69,105,173,0.40); color:white; }

/* ════════════ RECENT TEST ROWS ════════════ */
.rt-row { display:flex; align-items:center; gap:11px; padding:10px 11px; border-radius:12px; background:var(--pg-soft); border:1px solid var(--border); margin-bottom:8px; transition:all .22s ease; min-width:0; overflow:hidden; }
.rt-row:hover { background:linear-gradient(135deg,rgba(69,105,173,0.12),rgba(31,63,116,0.08)); border-color:rgba(69,105,173,0.28); box-shadow:0 4px 14px rgba(69,105,173,0.10); }
.rt-dot  { width:8px; height:8px; border-radius:50%; flex-shrink:0; }
.rt-type { padding:2px 8px; border-radius:6px; font-size:9px; font-weight:800; text-transform:uppercase; flex-shrink:0; white-space:nowrap; }
.rt-mcq    { background:rgba(69,105,173,0.12); color:var(--diving,#1F3F74); }
.rt-theory { background:rgba(31,63,116,0.10);  color:var(--dive); }
.rt-mixed  { background:rgba(245,158,11,0.12);  color:#b45309; }
.rt-name { font-size:12px; font-weight:600; color:var(--text); flex:1; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; min-width:0; }
.rt-stat { text-align:right; flex-shrink:0; }
.rt-stat .rv { font-size:12px; font-weight:700; color:var(--text); }
.rt-stat .rl { font-size:9px; color:var(--muted); }

/* ════════════ RECENT MATERIALS ════════════ */
.rm-row { display:flex; align-items:center; gap:10px; padding:9px 11px; border-radius:12px; transition:all .2s; margin-bottom:6px; border:1px solid transparent; min-width:0; overflow:hidden; }
.rm-row:hover { background:var(--pg-soft); border-color:var(--border); box-shadow:0 3px 10px rgba(69,105,173,0.08); }
.rm-ico { width:34px; height:34px; border-radius:9px; display:flex; align-items:center; justify-content:center; color:white; font-size:12px; flex-shrink:0; }
.rm-pdf   { background:linear-gradient(135deg,var(--rose),#e11d48);        box-shadow:0 3px 8px rgba(244,63,94,0.3); }
.rm-ppt   { background:linear-gradient(135deg,var(--amber),#d97706);       box-shadow:0 3px 8px rgba(245,158,11,0.3); }
.rm-video { background:var(--pg);                                           box-shadow:0 3px 8px rgba(69,105,173,0.3); }
.rm-link  { background:linear-gradient(135deg,var(--emerald),#059669);     box-shadow:0 3px 8px rgba(16,185,129,0.3); }
.rm-other { background:var(--pg-deep);                                      box-shadow:0 3px 8px rgba(31,63,116,0.3); }
.rm-name { font-size:12px; font-weight:600; color:var(--text); flex:1; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; min-width:0; }
.rm-sub  { font-size:10px; color:var(--muted); }
.rm-status { font-size:9px; font-weight:700; padding:2px 7px; border-radius:20px; flex-shrink:0; white-space:nowrap; }
.st-app { background:rgba(16,185,129,0.1);  color:#065f46; }
.st-pen { background:rgba(245,158,11,0.1);  color:#b45309; }
.st-rej { background:rgba(244,63,94,0.1);   color:#be123c; }
.rm-time { font-size:10px; color:var(--muted); flex-shrink:0; white-space:nowrap; }

/* ════════════ PROFILE POPUP ════════════ */
#profilePopup {
    position:fixed; bottom:26px; right:26px; width:285px;
    background:white; border-radius:20px;
    box-shadow:0 20px 60px rgba(8,31,68,0.18), 0 4px 20px rgba(0,0,0,0.08);
    border:1px solid rgba(69,105,173,0.12);
    z-index:9999; animation:popIn .45s cubic-bezier(.34,1.56,.64,1) forwards; overflow:hidden;
}
@keyframes popIn { from{opacity:0;transform:translateY(28px) scale(.95)} to{opacity:1;transform:translateY(0) scale(1)} }
.pp-head { background:var(--pg-deep); padding:14px 18px; display:flex; justify-content:space-between; align-items:center; }
.pp-head span { color:white; font-weight:700; font-size:12.5px; }
.pp-close { background:rgba(255,255,255,0.15); border:none; color:white; width:24px; height:24px; border-radius:50%; cursor:pointer; font-size:11px; display:flex; align-items:center; justify-content:center; transition:background .2s; }
.pp-close:hover { background:rgba(255,255,255,0.30); }
.pp-body { padding:18px 20px; }
.pp-ring { display:flex; justify-content:center; margin-bottom:14px; }
.pp-ring-wrap { position:relative; width:84px; height:84px; }
.pp-ring-wrap svg { transform:rotate(-90deg); width:84px; height:84px; }
.pp-bg   { fill:none; stroke:#e8edf5; stroke-width:7; }
.pp-fill { fill:none; stroke:url(#ppg); stroke-width:7; stroke-linecap:round; stroke-dasharray:220; stroke-dashoffset:220; transition:stroke-dashoffset 1.4s cubic-bezier(.4,0,.2,1); }
.pp-ct   { position:absolute; top:50%; left:50%; transform:translate(-50%,-50%); text-align:center; }
.pp-pct  { font-size:18px; font-weight:800; color:var(--sailing); line-height:1; }
.pp-lbl  { font-size:9px; color:var(--muted); }
.pp-msg  { text-align:center; font-size:12px; color:#555; margin-bottom:14px; line-height:1.6; }
.pp-btn  { display:block; width:100%; padding:11px; background:var(--pg); color:white; border:none; border-radius:12px; font-size:13px; font-weight:700; font-family:'Inter',sans-serif; cursor:pointer; text-decoration:none; text-align:center; box-shadow:0 4px 16px rgba(69,105,173,0.3); transition:all .28s ease; }
.pp-btn:hover { transform:translateY(-2px); box-shadow:0 8px 24px rgba(69,105,173,0.42); color:white; }

/* ════════════ MOBILE BOTTOM NAV ════════════ */
.bnav { display:none; position:fixed; bottom:0; left:0; right:0; background:white; border-top:1px solid var(--border); box-shadow:0 -4px 20px rgba(20,54,109,0.10); z-index:2000; padding:6px 0 10px; }
.bn-inner { display:flex; justify-content:space-around; align-items:center; }
.bni { display:flex; flex-direction:column; align-items:center; gap:2px; text-decoration:none; color:#bbb; font-size:10px; font-weight:600; padding:4px 8px; border-radius:10px; transition:all .2s; min-width:48px; }
.bni i { font-size:19px; transition:transform .2s; }
.bni.active,.bni:hover { color:var(--sailing); }
.bni.active i { transform:translateY(-1px); }
.bnc { display:flex; flex-direction:column; align-items:center; gap:2px; text-decoration:none; }
.bnci { width:44px; height:44px; background:var(--pg); border-radius:14px; display:flex; align-items:center; justify-content:center; font-size:18px; color:white; box-shadow:0 6px 18px rgba(69,105,173,0.4); transition:all .22s; }
.bnc:hover .bnci { transform:translateY(-2px); }
.bnc span { color:var(--sailing); font-size:10px; font-weight:700; }

/* ════════════ GRID LAYOUTS ════════════ */
.two-col { display:grid; grid-template-columns:1fr 1fr; gap:20px; margin-bottom:24px; }

/* ════════════ RESPONSIVE ════════════ */
@media(max-width:1200px) { .stats-row { grid-template-columns:repeat(2,1fr); } .qa-grid { grid-template-columns:repeat(2,1fr); } }
@media(max-width:992px) {
    .sidebar { transform:translateX(-100%); } .sidebar.open { transform:translateX(0); }
    .mob-header { display:flex; } .main { margin-left:0; width:100%; padding:72px 14px 84px; }
    .two-col { grid-template-columns:1fr; } .stats-row { grid-template-columns:repeat(2,1fr); }
    .bnav { display:block; } #profilePopup { bottom:74px; right:12px; width:calc(100% - 24px); }
    .welcome-banner { flex-direction:column; align-items:flex-start; gap:14px; padding:22px 20px; border-radius:20px; }
    .wb-right { display:none !important; }
    .profile-alert { padding:14px 40px 14px 14px; gap:12px; }
    .alert-icon { width:38px; height:38px; font-size:16px; }
    .dl-att { display:none; }
}
@media(max-width:576px) { .stats-row { grid-template-columns:1fr 1fr; } .qa-grid { grid-template-columns:1fr 1fr; } .main { padding:66px 12px 84px; } .qa-card { padding:12px 10px; gap:8px; } .qa-icon { width:36px; height:36px; font-size:14px; } .qa-sub { display:none; } .sc { padding:16px 14px; } .sc-val { font-size:24px; } .dc { padding:16px 14px; } .rm-time { display:none; } }
@media(max-width:360px) { .stats-row { grid-template-columns:1fr; } }
</style>
</head>
<body>

<!-- MOBILE HEADER -->
<div class="mob-header">
    <a href="teacher_dashboard.php" class="mh-brand">
        <img src="../logo.jpeg" alt="PolyTeach"> PolyTeach
    </a>
    <div class="mh-right">
        <a href="teacher_notifications.php" class="mh-bell">
            <i class="fa-solid fa-bell"></i>
            <?php if ($unreadNotifs > 0): ?><span class="bell-count"><?= $unreadNotifs ?></span><?php endif; ?>
        </a>
        <?php if ($profilePic): ?>
            <a href="teacher_profile.php">
                <img src="<?= htmlspecialchars($profilePic) ?>" class="mh-avatar" alt=""
                     onerror="this.style.display='none';this.nextElementSibling.style.display='flex';">
                <span class="mh-avatar-ph" style="display:none;"><?= strtoupper(substr($teacherName,0,1)) ?></span>
            </a>
        <?php else: ?>
            <a href="teacher_profile.php" class="mh-avatar-ph"><?= strtoupper(substr($teacherName,0,1)) ?></a>
        <?php endif; ?>
    </div>
</div>

<!-- SIDEBAR -->
<div class="sidebar" id="sidebar">
    <a href="teacher_dashboard.php" class="sb-brand">
        <img src="../logo.jpeg" alt="PolyTeach" class="sb-logo">
        <span class="sb-name">PolyTeach</span>
    </a>
    <div class="sb-nav">
        <div class="sb-lbl">Main</div>
        <a href="teacher_dashboard.php" class="active"><i class="fa-solid fa-gauge"></i> Dashboard</a>
        <a href="upload_combined.php"><i class="fa-solid fa-cloud-arrow-up"></i> Upload Material</a>
        <a href="my_content.php"><i class="fa-solid fa-folder-open"></i> My Content</a>
        <a href="create_test.php"><i class="fa-solid fa-file-pen"></i> Create Test</a>
        <a href="test_results.php"><i class="fa-solid fa-chart-bar"></i> Test Results</a>
        <a href="my_students.php"><i class="fa-solid fa-users"></i> My Students</a>
        <div class="sb-lbl">Account</div>
        <a href="teacher_notifications.php">
            <i class="fa-solid fa-bell"></i> Notifications
            <?php if ($unreadNotifs > 0): ?><span class="nb"><?= $unreadNotifs ?></span><?php endif; ?>
        </a>
        <?php if ($pendingPapers > 0): ?>
        <a href="check_theory.php">
            <i class="fa-solid fa-file-pen"></i> Grade Papers
            <span class="nb-warn"><?= $pendingPapers ?></span>
        </a>
        <?php endif; ?>
        <a href="teacher_profile.php"><i class="fa-solid fa-user"></i> My Profile</a>
    </div>
    <div class="sb-foot">
        <a href="logout.php"><i class="fa-solid fa-right-from-bracket"></i> Logout</a>
    </div>
</div>

<!-- MAIN -->
<div class="main">

    <?php if ($profileCompletion < 100): ?>
    <div class="profile-alert" id="profileAlert">
        <div class="alert-icon"><i class="fa-solid fa-triangle-exclamation"></i></div>
        <div class="alert-body">
            <div class="alert-title">⚠️ Complete your profile to be visible to students!</div>
            <div class="alert-sub">Your profile is <?= $profileCompletion ?>% complete. Uploading will be restricted until complete.</div>
        </div>
        <a href="teacher_profile.php" class="alert-btn">Complete Now →</a>
        <button class="alert-close" onclick="closeAlert()">✕</button>
    </div>
    <?php endif; ?>

    <!-- WELCOME BANNER -->
    <div class="welcome-banner">
        <div class="wb-shimmer"></div>
        <div class="wb-left">
            <h1>Hey, <?= htmlspecialchars($firstName) ?> 👨‍🏫</h1>
            <p><?= date('l, d F Y') ?> &nbsp;·&nbsp; <?= $department ? htmlspecialchars($department) : 'Complete your profile to get started' ?></p>
        </div>
        <div class="wb-right">
            <div class="wb-info">
                <div class="wb-name"><?= htmlspecialchars($displayName) ?></div>
                <div class="wb-dept"><?= $department ?: 'PolyTeach Educator' ?></div>
            </div>
            <?php if ($profilePic): ?>
                <img src="<?= htmlspecialchars($profilePic) ?>" class="wb-avatar" alt=""
                     onerror="this.style.display='none';this.nextElementSibling.style.display='flex';">
                <div class="wb-avatar-ph" style="display:none;"><?= strtoupper(substr($teacherName,0,1)) ?></div>
            <?php else: ?>
                <div class="wb-avatar-ph"><?= strtoupper(substr($teacherName,0,1)) ?></div>
            <?php endif; ?>
        </div>
    </div>

    <!-- QUICK ACTIONS -->
    <div class="qa-grid">
        <a href="upload_combined.php?mode=material" class="qa-card">
            <div class="qa-icon" style="background:linear-gradient(135deg,var(--rose),#e11d48);box-shadow:0 4px 14px rgba(244,63,94,0.35);"><i class="fa-solid fa-cloud-arrow-up"></i></div>
            <div><div class="qa-label">Upload Material</div><div class="qa-sub">PDFs, PPTs, links</div></div>
        </a>
        <a href="upload_combined.php?mode=lecture" class="qa-card">
            <div class="qa-icon" style="background:var(--pg);box-shadow:0 4px 14px rgba(69,105,173,0.35);"><i class="fa-solid fa-video"></i></div>
            <div><div class="qa-label">Upload Lecture</div><div class="qa-sub">YouTube / video URL</div></div>
        </a>
        <a href="create_test.php" class="qa-card">
            <div class="qa-icon" style="background:var(--pg-deep);box-shadow:0 4px 14px rgba(31,63,116,0.35);"><i class="fa-solid fa-file-pen"></i></div>
            <div><div class="qa-label">Create Test</div><div class="qa-sub">MCQ / Theory / Mixed</div></div>
        </a>
        <a href="test_results.php" class="qa-card">
            <div class="qa-icon" style="background:linear-gradient(135deg,var(--emerald),#059669);box-shadow:0 4px 14px rgba(16,185,129,0.35);"><i class="fa-solid fa-chart-bar"></i></div>
            <div><div class="qa-label">View Results</div><div class="qa-sub">Student performance</div></div>
        </a>
    </div>

    <!-- STATS -->
    <div class="stats-row">
        <div class="sc c1">
            <div class="sc-top"><div class="sc-icon"><i class="fa-solid fa-users"></i></div><span class="sc-badge ti"><?= $totalStudents > 0 ? 'Reached' : 'None yet' ?></span></div>
            <div class="sc-val"><?= $totalStudents ?></div>
            <div class="sc-lbl">Students Reached</div>
            <div class="sc-sub">Via <strong>your tests</strong></div>
        </div>
        <div class="sc c2">
            <div class="sc-top"><div class="sc-icon"><i class="fa-solid fa-folder-open"></i></div><span class="sc-badge <?= $totalMaterials > 0 ? 'tu' : 'tw' ?>"><?= $totalMaterials > 0 ? 'Uploaded' : 'None yet' ?></span></div>
            <div class="sc-val"><?= $totalMaterials ?></div>
            <div class="sc-lbl">Materials Uploaded</div>
            <div class="sc-sub">+ <strong><?= $totalLectures ?></strong> lectures</div>
        </div>
        <div class="sc c3">
            <div class="sc-top"><div class="sc-icon"><i class="fa-solid fa-file-lines"></i></div><span class="sc-badge tu">Active</span></div>
            <div class="sc-val"><?= $activeTests ?></div>
            <div class="sc-lbl">Active Tests</div>
            <div class="sc-sub"><?= $activeTests > 0 ? 'Students can attempt' : 'Create a test' ?></div>
        </div>
        <div class="sc c4">
            <div class="sc-top"><div class="sc-icon"><i class="fa-solid fa-file-pen"></i></div><span class="sc-badge <?= $pendingPapers > 0 ? 'td' : 'tu' ?>"><?= $pendingPapers > 0 ? 'Pending' : 'All done' ?></span></div>
            <div class="sc-val"><?= $pendingPapers ?></div>
            <div class="sc-lbl">Papers to Grade</div>
            <div class="sc-sub"><?= $pendingPapers > 0 ? '<a href="check_theory.php" style="color:var(--sailing);font-weight:600;">Grade now →</a>' : 'No pending papers ✓' ?></div>
        </div>
    </div>

    <!-- URGENT -->
    <div class="sh"><i class="fa-solid fa-clock"></i> Urgent Actions</div>
    <div class="two-col">
        <div class="dc">
            <div class="ctitle"><i class="fa-solid fa-timer" style="color:var(--amber);"></i> Test Deadlines This Week</div>
            <?php if (empty($upcomingDeadlines)): ?>
                <div class="nodata"><i class="fa-solid fa-calendar-check" style="color:var(--emerald);opacity:1"></i>No tests expiring this week!</div>
            <?php else: foreach ($upcomingDeadlines as $dl):
                $days_left = max(1, ceil((strtotime($dl['available_till']) - time()) / 86400));
                $sn = trim(substr($dl['subject_name'], strpos($dl['subject_name'],'-')+1));
            ?>
            <div class="dl-row">
                <div class="dl-clock">
                    <div class="ddays"><?= $days_left ?></div>
                    <div class="dlbl"><?= $days_left == 1 ? 'day' : 'days' ?></div>
                </div>
                <div style="flex:1;min-width:0;">
                    <div class="dl-name"><?= htmlspecialchars($dl['title']) ?></div>
                    <div class="dl-sub"><?= htmlspecialchars(substr($sn,0,35)) ?></div>
                </div>
                <div class="dl-att">
                    <div class="dl-att-v"><?= $dl['attempts'] ?></div>
                    <div class="dl-att-l">attempts</div>
                </div>
            </div>
            <?php endforeach; endif; ?>
            <a href="my_tests.php" class="clink">View all tests →</a>
        </div>

        <div class="dc">
            <div class="ctitle">
                <i class="fa-solid fa-file-pen" style="color:var(--amber);"></i> Papers Awaiting Grading
                <?php if ($pendingPapers > 0): ?>
                    <span style="margin-left:auto;background:var(--rose);color:white;font-size:10px;font-weight:700;padding:2px 7px;border-radius:20px;"><?= $pendingPapers ?></span>
                <?php endif; ?>
            </div>
            <?php if (empty($pendingList)): ?>
                <div class="nodata"><i class="fa-solid fa-check-circle" style="color:var(--emerald);opacity:1"></i>All papers graded!</div>
            <?php else: foreach ($pendingList as $pp):
                $ago = human_time_diff(strtotime($pp['submitted_at']));
            ?>
            <div class="pp-row">
                <div class="pp-ico"><i class="fa-solid fa-file-pen"></i></div>
                <div style="flex:1;min-width:0;">
                    <div class="pp-title"><?= htmlspecialchars($pp['title']) ?></div>
                    <div class="pp-student"><i class="fa-solid fa-user" style="font-size:9px;margin-right:3px;"></i><?= htmlspecialchars($pp['student_name']) ?> · <?= $ago ?></div>
                </div>
                <a href="check_theory.php?id=<?= $pp['test_id'] ?>" class="pp-btn">Grade</a>
            </div>
            <?php endforeach; endif; ?>
            <a href="check_theory.php" class="clink">Grade all papers →</a>
        </div>
    </div>

    <!-- RECENT ACTIVITY -->
    <div class="sh"><i class="fa-solid fa-clock-rotate-left"></i> Recent Activity</div>
    <div class="two-col">
        <div class="dc">
            <div class="ctitle"><i class="fa-solid fa-list-check"></i> Recent Tests</div>
            <?php if (empty($recentTests)): ?>
                <div class="nodata"><i class="fa-solid fa-file-pen"></i>No tests created yet</div>
            <?php else: foreach ($recentTests as $rt):
                $dotColor  = $rt['status']==='active' ? 'var(--emerald)' : 'var(--muted)';
                $typeClass = 'rt-'.$rt['test_type'];
            ?>
            <div class="rt-row">
                <div class="rt-dot" style="background:<?= $dotColor ?>;<?= $rt['status']==='active'?'box-shadow:0 0 5px var(--emerald)':'' ?>"></div>
                <span class="rt-type <?= $typeClass ?>"><?= strtoupper($rt['test_type']) ?></span>
                <span class="rt-name"><?= htmlspecialchars($rt['title']) ?></span>
                <?php if ($rt['attempts'] > 0): ?>
                <div class="rt-stat"><div class="rv"><?= round($rt['avg_pct'],1) ?>%</div><div class="rl">avg</div></div>
                <div class="rt-stat"><div class="rv"><?= $rt['attempts'] ?></div><div class="rl">attempts</div></div>
                <?php else: ?>
                <div style="font-size:10px;color:var(--muted);flex-shrink:0;">No attempts</div>
                <?php endif; ?>
            </div>
            <?php endforeach; endif; ?>
            <a href="my_tests.php" class="clink">View all tests →</a>
        </div>

        <div class="dc">
            <div class="ctitle"><i class="fa-solid fa-folder-open"></i> Recent Materials</div>
            <?php if (empty($recentMaterials)): ?>
                <div class="nodata"><i class="fa-solid fa-cloud-arrow-up"></i>No materials uploaded yet</div>
            <?php else: foreach ($recentMaterials as $rm):
                $ago = human_time_diff(strtotime($rm['created_at']));
                $ftMap = ['pdf'=>['rm-pdf','fa-file-pdf'],'ppt'=>['rm-ppt','fa-file-powerpoint'],'video'=>['rm-video','fa-play'],'link'=>['rm-link','fa-link'],'other'=>['rm-other','fa-file']];
                $fc = $ftMap[$rm['file_type']] ?? $ftMap['other'];
                $stClass = $rm['status']==='approved' ? 'st-app' : ($rm['status']==='pending' ? 'st-pen' : 'st-rej');
                $sn = trim(substr($rm['subject_name'], strpos($rm['subject_name'],'-')+2));
            ?>
            <div class="rm-row">
                <div class="rm-ico <?= $fc[0] ?>"><i class="fa-solid <?= $fc[1] ?>"></i></div>
                <div style="flex:1;min-width:0;">
                    <div class="rm-name"><?= htmlspecialchars($rm['title']) ?></div>
                    <div class="rm-sub"><?= htmlspecialchars(substr($sn,0,28)) ?></div>
                </div>
                <span class="rm-status <?= $stClass ?>"><?= ucfirst($rm['status']) ?></span>
                <div class="rm-time"><?= $ago ?></div>
            </div>
            <?php endforeach; endif; ?>
            <a href="my_content.php" class="clink">View all content →</a>
        </div>
    </div>

</div><!-- end .main -->

<!-- PROFILE POPUP -->
<?php if ($profileCompletion < 100): ?>
<div id="profilePopup">
    <div class="pp-head">
        <span>✨ Complete Your Profile</span>
        <button class="pp-close" onclick="closePopup()">✕</button>
    </div>
    <div class="pp-body">
        <div class="pp-ring">
            <div class="pp-ring-wrap">
                <svg viewBox="0 0 84 84">
                    <defs>
                        <linearGradient id="ppg" x1="0%" y1="0%" x2="100%" y2="0%">
                            <stop offset="0%" style="stop-color:#4569AD"/>
                            <stop offset="100%" style="stop-color:#1F3F74"/>
                        </linearGradient>
                    </defs>
                    <circle class="pp-bg"   cx="42" cy="42" r="35"/>
                    <circle class="pp-fill" id="ppArc" cx="42" cy="42" r="35"/>
                </svg>
                <div class="pp-ct"><div class="pp-pct" id="ppPct">0%</div><div class="pp-lbl">Done</div></div>
            </div>
        </div>
        <div class="pp-msg"><strong>Be visible to students!</strong><br>Fill your profile to unlock uploading and personalized content.</div>
        <a href="teacher_profile.php" class="pp-btn">Complete Profile →</a>
    </div>
</div>
<?php endif; ?>

<!-- MOBILE BOTTOM NAV -->
<nav class="bnav">
    <div class="bn-inner">
        <a href="teacher_dashboard.php" class="bni active"><i class="fa-solid fa-house"></i><span>Home</span></a>
        <a href="my_content.php"        class="bni"><i class="fa-solid fa-folder-open"></i><span>Content</span></a>
        <a href="create_test.php" class="bnc"><div class="bnci"><i class="fa-solid fa-file-pen"></i></div><span>Test</span></a>
        <a href="my_students.php" class="bni"><i class="fa-solid fa-users"></i><span>Students</span></a>
        <a href="my_tests.php"    class="bni"><i class="fa-solid fa-list-check"></i><span>Tests</span></a>
    </div>
</nav>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
const completion = <?= $profileCompletion ?>;
const arc = document.getElementById('ppArc');
const pctEl = document.getElementById('ppPct');
if (arc) {
    const c = 219.9;
    arc.style.strokeDasharray = c;
    arc.style.strokeDashoffset = c;
    setTimeout(() => {
        arc.style.strokeDashoffset = c - (completion/100)*c;
        let cur=0, step=completion/60;
        const t=setInterval(()=>{cur+=step;if(cur>=completion){cur=completion;clearInterval(t);}pctEl.textContent=Math.round(cur)+'%';},16);
    },500);
}
function closePopup(){
    const p=document.getElementById('profilePopup');
    p.style.transition='all .28s ease'; p.style.opacity='0'; p.style.transform='translateY(20px) scale(.95)';
    setTimeout(()=>p.style.display='none',280);
    sessionStorage.setItem('popupClosed','1');
}
function closeAlert(){
    const a=document.getElementById('profileAlert');
    if(a){ a.style.transition='all .25s'; a.style.opacity='0'; a.style.maxHeight='0'; a.style.margin='0'; a.style.padding='0'; setTimeout(()=>a.style.display='none',250); }
    sessionStorage.setItem('alertClosed','1');
}
if(sessionStorage.getItem('popupClosed')==='1'){const p=document.getElementById('profilePopup');if(p)p.style.display='none';}
if(sessionStorage.getItem('alertClosed')==='1'){const a=document.getElementById('profileAlert');if(a)a.style.display='none';}

function updateNotifBadge(count) {
    const sbLink = document.querySelector('.sb-nav a[href="teacher_notifications.php"]');
    if (sbLink) {
        let nb = sbLink.querySelector('.nb');
        if (count > 0) {
            if (!nb) { nb = document.createElement('span'); nb.className = 'nb'; sbLink.appendChild(nb); }
            nb.textContent = count;
        } else { if (nb) nb.remove(); }
    }
    const bellEl    = document.querySelector('.mh-bell');
    const bellCount = document.querySelector('.mh-bell .bell-count');
    if (bellEl) {
        if (count > 0) {
            if (!bellCount) { const bc = document.createElement('span'); bc.className = 'bell-count'; bc.textContent = count; bellEl.appendChild(bc); }
            else bellCount.textContent = count;
        } else { if (bellCount) bellCount.remove(); }
    }
    document.title = count > 0 ? '(' + count + ') Teacher Dashboard | PolyTeach' : 'Teacher Dashboard | PolyTeach';
}
setInterval(function () {
    fetch('fetch_notifications.php').then(r => r.json()).then(data => updateNotifBadge(data.unread)).catch(() => {});
}, 10000);
</script>
</body>
</html>