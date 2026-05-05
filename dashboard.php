<?php
session_start();
if (!isset($_SESSION['student_id']) || !isset($_SESSION['student_name'])) {
    header("Location: student_login.php");
    exit;
}
require_once "../config.php";

$studentName = $_SESSION['student_name'];
$studentId   = $_SESSION['student_id'];

$stmt = $conn->prepare("SELECT profile_completion, profile_picture, branch, year, semester FROM students WHERE student_id = ? LIMIT 1");
$stmt->bind_param("i", $studentId); $stmt->execute();
$student = $stmt->get_result()->fetch_assoc();
$profileCompletion = (int)($student['profile_completion'] ?? 0);
$_SESSION['profile_completion'] = $profileCompletion;
$profilePic = $student['profile_picture'] ?? '';
$branch     = $student['branch'] ?? '';
$semester   = (int)($student['semester'] ?? 0);

$stmtT = $conn->prepare("SELECT COUNT(*) as total, MAX(percentage) as best FROM test_attempts WHERE student_id = ?");
$stmtT->bind_param("i", $studentId); $stmtT->execute();
$testStats = $stmtT->get_result()->fetch_assoc();
$testsAttempted = (int)$testStats['total'];
$bestScore = $testStats['best'] !== null ? round($testStats['best'], 1) : 0;

$stmtP = $conn->prepare("SELECT COUNT(*) as cnt FROM tests t WHERE t.status='active' AND t.available_till>=NOW() AND t.available_from<=NOW() AND t.test_id NOT IN (SELECT test_id FROM test_attempts WHERE student_id=?)");
$stmtP->bind_param("i", $studentId); $stmtP->execute();
$pendingExams = (int)$stmtP->get_result()->fetch_assoc()['cnt'];

$stmtSub = $conn->prepare("SELECT COUNT(*) as cnt FROM teacher_subscriptions WHERE student_id=?");
$stmtSub->bind_param("i", $studentId); $stmtSub->execute();
$teachersSubscribed = (int)$stmtSub->get_result()->fetch_assoc()['cnt'];

$stmtN = $conn->prepare("SELECT COUNT(*) as cnt FROM notifications WHERE user_id=? AND user_role='student' AND is_read=0");
$stmtN->bind_param("i", $studentId); $stmtN->execute();
$unreadNotifs = (int)$stmtN->get_result()->fetch_assoc()['cnt'];

$stmtUp = $conn->prepare("SELECT t.test_id, t.title, t.available_till, t.test_type, s.subject_name FROM tests t JOIN subjects_master s ON t.subject_id=s.subject_id WHERE t.status='active' AND t.available_till>=NOW() AND t.available_from<=NOW() AND t.test_id NOT IN (SELECT test_id FROM test_attempts WHERE student_id=?) ORDER BY t.available_till ASC LIMIT 3");
$stmtUp->bind_param("i", $studentId); $stmtUp->execute();
$upcomingExams = $stmtUp->get_result()->fetch_all(MYSQLI_ASSOC);

$stmtLV = $conn->prepare("SELECT l.title, s.subject_name, lv.viewed_at FROM lecture_views lv JOIN lectures l ON lv.lecture_id=l.lecture_id JOIN subjects_master s ON l.subject_id=s.subject_id WHERE lv.student_id=? ORDER BY lv.viewed_at DESC LIMIT 4");
$stmtLV->bind_param("i", $studentId); $stmtLV->execute();
$recentViews = $stmtLV->get_result()->fetch_all(MYSQLI_ASSOC);

$stmtTeachers = $conn->prepare("SELECT t.full_name, t.department, t.profile_picture FROM teacher_subscriptions ts JOIN teachers t ON ts.teacher_id=t.teacher_id WHERE ts.student_id=? LIMIT 4");
$stmtTeachers->bind_param("i", $studentId); $stmtTeachers->execute();
$subscribedTeachers = $stmtTeachers->get_result()->fetch_all(MYSQLI_ASSOC);

$subjectShortcuts = [];
if ($branch && $semester) {
    $stmtSubjects = $conn->prepare("SELECT sm.subject_id, sm.subject_name, sm.subject_code FROM branch_subjects bs JOIN subjects_master sm ON bs.subject_id=sm.subject_id JOIN branches b ON bs.branch_id=b.branch_id WHERE b.branch_name=? AND bs.semester=? LIMIT 6");
    $stmtSubjects->bind_param("si", $branch, $semester); $stmtSubjects->execute();
    $subjectShortcuts = $stmtSubjects->get_result()->fetch_all(MYSQLI_ASSOC);
}

$stmtRes = $conn->prepare("SELECT ta.percentage, ta.pass_status, t.title, ta.submitted_at FROM test_attempts ta JOIN tests t ON ta.test_id=t.test_id WHERE ta.student_id=? AND ta.attempt_status!='in_progress' ORDER BY ta.submitted_at DESC LIMIT 3");
$stmtRes->bind_param("i", $studentId); $stmtRes->execute();
$recentResults = $stmtRes->get_result()->fetch_all(MYSQLI_ASSOC);

function human_time_diff($ts) {
    $d = time() - $ts;
    if ($d < 60)    return 'Just now';
    if ($d < 3600)  return floor($d/60).'m ago';
    if ($d < 86400) return floor($d/3600).'h ago';
    return floor($d/86400).'d ago';
}
$firstName = explode(' ', $studentName)[0];
$hour = (int)date('H');
$greeting = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Dashboard | PolyTeach</title>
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
.nb { margin-left: auto; background: var(--rose); color: white; font-size: 9.5px; font-weight: 700; padding: 2px 7px; border-radius: 20px; line-height: 1.4; }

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
.mh-right { display: flex; align-items: center; gap: 10px; }
.mh-bell { position: relative; width: 38px; height: 38px; background: var(--pg-soft); border-radius: 11px; display: flex; align-items: center; justify-content: center; color: var(--sailing); font-size: 16px; text-decoration: none; }
.mh-bell .bcount { position: absolute; top: -4px; right: -4px; background: var(--rose); color: white; font-size: 9px; font-weight: 700; padding: 1px 5px; border-radius: 20px; border: 2px solid white; line-height: 1.3; }
.mh-av { width: 36px; height: 36px; border-radius: 50%; object-fit: cover; border: 2px solid var(--border); display: block; }
.mh-av-ph { width: 36px; height: 36px; border-radius: 50%; background: var(--pg); display: flex; align-items: center; justify-content: center; color: white; font-weight: 700; font-size: 14px; text-decoration: none; flex-shrink: 0; }

/* ════════════ MAIN ════════════ */
.main { margin-left: var(--sb-w); padding: 28px 30px; min-height: 100vh; animation: pageIn .4s ease; }
@keyframes pageIn { from{opacity:0;transform:translateY(8px)} to{opacity:1;transform:translateY(0)} }

/* ════════════ WELCOME BANNER ════════════ */
.welcome-banner {
    background: var(--pg-deep);
    border-radius: 24px;
    padding: 28px 32px;
    margin-bottom: 26px;
    position: relative; overflow: hidden;
    box-shadow: 0 12px 40px rgba(8,31,68,0.30);
}
/* decorative circles */
.welcome-banner::before { content:''; position:absolute; width:300px; height:300px; border-radius:50%; background:rgba(183,195,232,0.06); top:-120px; right:-70px; }
.welcome-banner::after  { content:''; position:absolute; width:180px; height:180px; border-radius:50%; background:rgba(190,162,215,0.05); bottom:-60px; right:200px; }
/* shimmer */
.wb-shimmer { position:absolute; top:0; left:0; right:0; height:3px; background:linear-gradient(90deg,transparent,rgba(183,195,232,0.7),transparent); animation:shimmer 3s infinite; }
@keyframes shimmer { 0%{transform:translateX(-100%)} 100%{transform:translateX(100%)} }

.wb-inner { display:flex; justify-content:space-between; align-items:center; position:relative; z-index:1; }
.wb-left h1 { font-size: clamp(1.25rem,3vw,1.7rem); font-weight:800; color:white; margin:0 0 5px; letter-spacing:-.3px; }
.wb-left p  { font-size:13px; color:rgba(183,195,232,0.65); margin:0; }
.wb-tags { display:flex; gap:8px; margin-top:12px; flex-wrap:wrap; }
.wb-tag {
    background: rgba(183,195,232,0.12);
    border: 1px solid rgba(183,195,232,0.22);
    color: var(--lilac); font-size:11px; font-weight:600;
    padding:4px 12px; border-radius:20px;
    display:inline-flex; align-items:center; gap:5px;
    backdrop-filter:blur(6px);
}
.wb-right { display:flex; align-items:center; gap:12px; }
.wb-av { width:56px; height:56px; border-radius:50%; object-fit:cover; border:3px solid rgba(183,195,232,0.25); box-shadow:0 4px 16px rgba(0,0,0,0.25); }
.wb-av-ph { width:56px; height:56px; border-radius:50%; background:rgba(183,195,232,0.15); border:3px solid rgba(183,195,232,0.25); display:flex; align-items:center; justify-content:center; color:white; font-weight:800; font-size:20px; }
.wb-info { text-align:right; }
.wb-info .wbname { font-size:13.5px; font-weight:700; color:white; }
.wb-info .wbsem  { font-size:11px; color:rgba(183,195,232,0.55); margin-top:2px; }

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
/* colour accent bottom bar */
.sc::after { content:''; position:absolute; bottom:0; left:0; right:0; height:3px; border-radius:0 0 var(--radius) var(--radius); }
.sc.c1::after { background: var(--pg); }
.sc.c2::after { background: linear-gradient(90deg,var(--amber),#fbbf24); }
.sc.c3::after { background: linear-gradient(90deg,var(--emerald),#34d399); }
.sc.c4::after { background: linear-gradient(90deg,var(--rose),#fb7185); }
/* subtle bg orb */
.sc::before { content:''; position:absolute; top:-30px; right:-30px; width:100px; height:100px; border-radius:50%; opacity:.04; transition:opacity .3s; }
.sc.c1::before { background:var(--sailing); }
.sc.c2::before { background:var(--amber); }
.sc.c3::before { background:var(--emerald); }
.sc.c4::before { background:var(--rose); }
.sc:hover { transform:translateY(-6px); box-shadow:var(--shadow-h); }
.sc:hover::before { opacity:.08; }

.sc-top { display:flex; justify-content:space-between; align-items:flex-start; margin-bottom:14px; }
.sc-icon { width:48px; height:48px; border-radius:14px; display:flex; align-items:center; justify-content:center; font-size:18px; color:white; }
.c1 .sc-icon { background:var(--pg);           box-shadow:0 4px 14px rgba(69,105,173,0.35); }
.c2 .sc-icon { background:linear-gradient(135deg,var(--amber),#d97706);    box-shadow:0 4px 14px rgba(245,158,11,0.35); }
.c3 .sc-icon { background:linear-gradient(135deg,var(--emerald),#059669);  box-shadow:0 4px 14px rgba(16,185,129,0.35); }
.c4 .sc-icon { background:linear-gradient(135deg,var(--rose),#e11d48);     box-shadow:0 4px 14px rgba(244,63,94,0.35); }

.sc-pill { font-size:10px; font-weight:700; padding:3px 9px; border-radius:20px; }
.pill-blue  { background:rgba(69,105,173,0.1);  color:var(--sailing); }
.pill-amber { background:rgba(245,158,11,0.1);  color:#b45309; }
.pill-green { background:rgba(16,185,129,0.1);  color:#065f46; }
.pill-rose  { background:rgba(244,63,94,0.1);   color:#be123c; }

.sc-val { font-size:30px; font-weight:800; color:var(--text); line-height:1; }
.sc-lbl { font-size:12px; color:var(--muted); font-weight:500; margin-top:4px; }
.sc-sub { font-size:11px; color:var(--muted); margin-top:5px; }
.sc-sub strong { color:var(--sailing); font-weight:700; }

/* ════════════ SECTION HEADER ════════════ */
.sec-hdr {
    display:flex; align-items:center; gap:10px;
    font-size:14px; font-weight:700; color:var(--text);
    margin-bottom:16px;
}
.sec-hdr::after { content:''; flex:1; height:1px; background:var(--border); }
.sec-hdr-icon {
    width:32px; height:32px; border-radius:10px;
    background:var(--pg-soft);
    display:flex; align-items:center; justify-content:center;
    color:var(--sailing); font-size:13px; flex-shrink:0;
}

/* ════════════ BASE CARD ════════════ */
.dc { background:var(--card); border-radius:var(--radius); border:1px solid var(--border); box-shadow:var(--shadow); padding:20px; transition:box-shadow .3s ease; height:100%; }
.dc:hover { box-shadow:var(--shadow-h); }
.ctitle { font-size:13px; font-weight:700; color:var(--text); margin-bottom:16px; display:flex; align-items:center; gap:8px; }
.ctitle-icon { width:28px; height:28px; border-radius:8px; background:var(--pg-soft); display:flex; align-items:center; justify-content:center; color:var(--sailing); font-size:11px; }
.nodata { text-align:center; padding:20px; color:var(--muted); font-size:12px; }
.nodata i { font-size:26px; display:block; margin-bottom:8px; opacity:.25; }
.clink { display:block; text-align:center; font-size:12px; color:var(--sailing); font-weight:600; margin-top:12px; text-decoration:none; padding:6px; border-radius:10px; transition:background .2s; }
.clink:hover { background:var(--pg-soft); color:var(--sailing); }

/* ════════════ EXAM ROWS ════════════ */
.exam-row {
    display:flex; align-items:center; gap:11px;
    padding:11px 12px; border-radius:14px;
    background: linear-gradient(135deg,rgba(69,105,173,0.05),rgba(31,63,116,0.04));
    border:1px solid var(--border);
    margin-bottom:9px; transition:all .22s ease; cursor:pointer;
}
.exam-row:hover { background:var(--pg-soft); border-color:rgba(69,105,173,0.25); transform:translateX(4px); }
.eb { width:40px; height:40px; border-radius:12px; display:flex; align-items:center; justify-content:center; font-size:14px; flex-shrink:0; color:white; }
.emcq  { background:var(--pg); }
.etheo { background:linear-gradient(135deg,var(--amber),#d97706); }
.emix  { background:linear-gradient(135deg,var(--rose),#e11d48); }
.ename { font-size:12.5px; font-weight:600; color:var(--text); white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
.esub  { font-size:10px; color:var(--muted); margin-top:2px; }
.ecd   { text-align:right; flex-shrink:0; }
.cdval { font-size:11.5px; font-weight:800; color:var(--rose); }
.cdlbl { font-size:9.5px; color:var(--muted); }

/* ════════════ RESULT ROWS ════════════ */
.ri {
    display:flex; align-items:center; gap:11px;
    padding:11px 12px; border-radius:14px;
    background:linear-gradient(135deg,rgba(69,105,173,0.05),rgba(31,63,116,0.04));
    border:1px solid var(--border);
    margin-bottom:9px; transition:all .22s ease;
}
.ri:hover { border-color:rgba(69,105,173,0.25); transform:translateX(4px); }
.rs { width:48px; height:48px; border-radius:14px; display:flex; align-items:center; justify-content:center; font-size:12px; font-weight:800; flex-shrink:0; color:white; }
.rp { background:linear-gradient(135deg,var(--emerald),#059669); box-shadow:0 4px 12px rgba(16,185,129,0.3); }
.rf { background:linear-gradient(135deg,var(--rose),#e11d48);   box-shadow:0 4px 12px rgba(244,63,94,0.3); }
.rname  { font-size:12.5px; font-weight:600; color:var(--text); }
.rdate  { font-size:10px; color:var(--muted); margin-top:2px; }
.rbadge { margin-left:auto; padding:4px 10px; border-radius:20px; font-size:10px; font-weight:700; flex-shrink:0; }
.bp { background:rgba(16,185,129,0.1); color:#065f46; }
.bf { background:rgba(244,63,94,0.1);  color:#be123c; }

/* ════════════ SUBJECT CHIPS ════════════ */
.sub-grid { display:grid; grid-template-columns:1fr 1fr; gap:8px; }
.sub-chip {
    display:flex; align-items:center; gap:9px;
    padding:10px 12px; border-radius:13px;
    background:linear-gradient(135deg,rgba(69,105,173,0.06),rgba(31,63,116,0.04));
    border:1px solid var(--border);
    text-decoration:none; color:var(--text);
    transition:all .22s ease; font-size:11.5px; font-weight:600;
}
.sub-chip:hover { background:var(--pg-soft); border-color:rgba(69,105,173,0.3); color:var(--sailing); transform:translateY(-2px); box-shadow:0 4px 14px rgba(69,105,173,0.12); }
.sub-chip-icon { width:30px; height:30px; border-radius:9px; background:var(--pg); display:flex; align-items:center; justify-content:center; color:white; font-size:11px; flex-shrink:0; }
.scode { font-size:9.5px; color:var(--muted); font-weight:500; display:block; margin-top:1px; }

/* ════════════ TEACHER ROWS ════════════ */
.ti-row { display:flex; align-items:center; gap:11px; padding:10px 12px; border-radius:14px; border:1px solid var(--border); margin-bottom:9px; transition:all .22s ease; }
.ti-row:hover { border-color:rgba(69,105,173,0.25); background:var(--pg-soft); transform:translateX(4px); }
.tav   { width:40px; height:40px; border-radius:50%; object-fit:cover; border:2px solid var(--border); flex-shrink:0; }
.tavph { width:40px; height:40px; border-radius:50%; background:var(--pg); display:flex; align-items:center; justify-content:center; color:white; font-weight:700; font-size:15px; flex-shrink:0; box-shadow:0 3px 10px rgba(69,105,173,0.3); }
.tname { font-size:12.5px; font-weight:600; color:var(--text); }
.tdept { font-size:10px; color:var(--muted); margin-top:1px; }

/* ════════════ RECENT VIEWS ════════════ */
.vi { display:flex; align-items:center; gap:10px; padding:9px 11px; border-radius:12px; transition:all .2s; margin-bottom:7px; border:1px solid transparent; }
.vi:hover { background:var(--pg-soft); border-color:var(--border); }
.vico { width:36px; height:36px; border-radius:11px; background:var(--pg); display:flex; align-items:center; justify-content:center; color:white; font-size:12px; flex-shrink:0; box-shadow:0 3px 10px rgba(69,105,173,0.28); }
.vname { font-size:12.5px; font-weight:600; color:var(--text); }
.vsub  { font-size:10px; color:var(--muted); }
.vtime { margin-left:auto; font-size:10px; color:var(--muted); flex-shrink:0; }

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

/* ════════════ GRIDS ════════════ */
.two-col   { display:grid; grid-template-columns:1fr 1fr;     gap:20px; margin-bottom:24px; }
.three-col { display:grid; grid-template-columns:1fr 1fr 1fr; gap:20px; margin-bottom:24px; }

/* ════════════ RESPONSIVE ════════════ */
@media(max-width:1200px) { .stats-row { grid-template-columns:repeat(2,1fr); } }
@media(max-width:992px) {
    .sidebar { transform:translateX(-100%); } .sidebar.open { transform:translateX(0); }
    .mob-header { display:flex; } .main { margin-left:0; padding:72px 14px 84px; }
    .two-col,.three-col { grid-template-columns:1fr; } .stats-row { grid-template-columns:repeat(2,1fr); }
    .bnav { display:block; } #profilePopup { bottom:74px; right:12px; width:calc(100% - 24px); }
    .wb-right { display:none !important; }
}
@media(max-width:576px) { .stats-row { grid-template-columns:1fr 1fr; } .sub-grid { grid-template-columns:1fr; } .main { padding:66px 12px 84px; } .welcome-banner { padding:22px 20px; border-radius:20px; } }
@media(max-width:360px) { .stats-row { grid-template-columns:1fr; } }
</style>
</head>
<body>

<!-- MOBILE HEADER -->
<div class="mob-header">
    <a href="dashboard.php" class="mh-brand">
        <img src="../logo.jpeg" alt="PolyTeach"> PolyTeach
    </a>
    <div class="mh-right">
        <a href="notifications.php" class="mh-bell">
            <i class="fa-solid fa-bell"></i>
            <?php if ($unreadNotifs > 0): ?><span class="bcount"><?= $unreadNotifs ?></span><?php endif; ?>
        </a>
        <?php if ($profilePic): ?>
            <a href="profile.php"><img src="<?= htmlspecialchars($profilePic) ?>" class="mh-av" alt=""></a>
        <?php else: ?>
            <a href="profile.php" class="mh-av-ph"><?= strtoupper(substr($studentName,0,1)) ?></a>
        <?php endif; ?>
    </div>
</div>

<!-- SIDEBAR -->
<div class="sidebar" id="sidebar">
    <a href="dashboard.php" class="sb-brand">
        <img src="../logo.jpeg" alt="PolyTeach" class="sb-logo">
        <span class="sb-name">PolyTeach</span>
    </a>
    <div class="sb-nav">
        <div class="sb-lbl">Main</div>
        <a href="dashboard.php" class="active"><i class="fa-solid fa-gauge-high"></i> Dashboard</a>
        <a href="faculty_channels.php"><i class="fa-solid fa-play-circle"></i> Faculty Channels</a>
        <a href="browse_teachers.php"><i class="fa-solid fa-chalkboard-teacher"></i> Browse Teachers</a>
        <a href="exams.php"><i class="fa-solid fa-file-lines"></i> Exams</a>
        <div class="sb-lbl">Account</div>
        <a href="notifications.php">
            <i class="fa-solid fa-bell"></i> Notifications
            <?php if ($unreadNotifs > 0): ?><span class="nb"><?= $unreadNotifs ?></span><?php endif; ?>
        </a>
        <a href="profile.php"><i class="fa-solid fa-user-circle"></i> My Profile</a>
    </div>
    <div class="sb-foot">
        <a href="logout.php"><i class="fa-solid fa-right-from-bracket"></i> Logout</a>
    </div>
</div>

<!-- MAIN -->
<div class="main">

    <!-- WELCOME BANNER -->
    <div class="welcome-banner">
        <div class="wb-shimmer"></div>
        <div class="wb-inner">
            <div class="wb-left">
                <h1><?= $greeting ?>, <?= htmlspecialchars($firstName) ?> 👋</h1>
                <p><?= date('l, d F Y') ?><?= $branch ? ' &nbsp;·&nbsp; '.htmlspecialchars($branch) : '' ?></p>
                <div class="wb-tags">
                    <?php if ($semester): ?><span class="wb-tag"><i class="fas fa-graduation-cap"></i> Semester <?= $semester ?></span><?php endif; ?>
                    <?php if ($pendingExams > 0): ?><span class="wb-tag"><i class="fas fa-clock"></i> <?= $pendingExams ?> exam<?= $pendingExams>1?'s':'' ?> pending</span><?php endif; ?>
                    <?php if ($unreadNotifs > 0): ?><span class="wb-tag"><i class="fas fa-bell"></i> <?= $unreadNotifs ?> new</span><?php endif; ?>
                </div>
            </div>
            <div class="wb-right">
                <div class="wb-info">
                    <div class="wbname"><?= htmlspecialchars($studentName) ?></div>
                    <div class="wbsem">Semester <?= $semester ?: '—' ?></div>
                </div>
                <?php if ($profilePic): ?>
                    <img src="<?= htmlspecialchars($profilePic) ?>" class="wb-av" alt="">
                <?php else: ?>
                    <div class="wb-av-ph"><?= strtoupper(substr($studentName,0,1)) ?></div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- STATS -->
    <div class="stats-row">
        <div class="sc c1">
            <div class="sc-top"><div class="sc-icon"><i class="fa-solid fa-pen-to-square"></i></div><span class="sc-pill pill-blue"><?= $testsAttempted>0?'Active':'Start!' ?></span></div>
            <div class="sc-val"><?= $testsAttempted ?></div>
            <div class="sc-lbl">Tests Attempted</div>
            <div class="sc-sub">Best: <strong><?= $bestScore ?>%</strong></div>
        </div>
        <div class="sc c2">
            <div class="sc-top"><div class="sc-icon"><i class="fa-solid fa-hourglass-half"></i></div><span class="sc-pill <?= $pendingExams>0?'pill-amber':'pill-green' ?>"><?= $pendingExams>0?'Due Soon':'All Done' ?></span></div>
            <div class="sc-val"><?= $pendingExams ?></div>
            <div class="sc-lbl">Pending Exams</div>
            <div class="sc-sub"><?= $pendingExams>0?'Attempt before deadline':'No pending exams 🎉' ?></div>
        </div>
        <div class="sc c3">
            <div class="sc-top"><div class="sc-icon"><i class="fa-solid fa-chalkboard-teacher"></i></div><span class="sc-pill pill-green">Following</span></div>
            <div class="sc-val"><?= $teachersSubscribed ?></div>
            <div class="sc-lbl">Teachers Subscribed</div>
            <div class="sc-sub"><?= $teachersSubscribed>0?'Stay updated':'<a href="browse_teachers.php" style="color:var(--sailing);font-weight:600;">Find teachers →</a>' ?></div>
        </div>
        <div class="sc c4">
            <div class="sc-top"><div class="sc-icon"><i class="fa-solid fa-bell"></i></div><span class="sc-pill <?= $unreadNotifs>0?'pill-rose':'pill-green' ?>"><?= $unreadNotifs>0?'New':'All read' ?></span></div>
            <div class="sc-val"><?= $unreadNotifs ?></div>
            <div class="sc-lbl">Unread Alerts</div>
            <div class="sc-sub"><?= $unreadNotifs>0?'Check notifications':'All caught up ✓' ?></div>
        </div>
    </div>

    <!-- EXAMS & RESULTS -->
    <div class="sec-hdr"><div class="sec-hdr-icon"><i class="fas fa-calendar-check"></i></div> Exams &amp; Results</div>
    <div class="two-col">
        <div class="dc">
            <div class="ctitle"><div class="ctitle-icon"><i class="fas fa-clock"></i></div> Upcoming Exams</div>
            <?php if (empty($upcomingExams)): ?>
                <div class="nodata"><i class="fa-solid fa-check-circle" style="color:var(--emerald);opacity:1"></i>No pending exams!</div>
            <?php else: foreach ($upcomingExams as $ex):
                $deadline=new DateTime($ex['available_till']); $now2=new DateTime();
                $diff=$now2->diff($deadline);
                $timeLeft=$diff->days>0?$diff->days.'d '.$diff->h.'h':$diff->h.'h '.$diff->i.'m';
                $tc=$ex['test_type']==='mcq'?'emcq':($ex['test_type']==='theory'?'etheo':'emix');
                $ti2=$ex['test_type']==='mcq'?'fa-list-check':($ex['test_type']==='theory'?'fa-pen':'fa-layer-group');
                $subName=trim(substr($ex['subject_name'],strpos($ex['subject_name'],'-')+1));
            ?>
            <div class="exam-row" onclick="window.location.href='exams.php'">
                <div class="eb <?= $tc ?>"><i class="fa-solid <?= $ti2 ?>"></i></div>
                <div style="flex:1;min-width:0;"><div class="ename"><?= htmlspecialchars($ex['title']) ?></div><div class="esub"><?= htmlspecialchars(substr($subName,0,36)) ?></div></div>
                <div class="ecd"><div class="cdval"><?= $timeLeft ?></div><div class="cdlbl">left</div></div>
            </div>
            <?php endforeach; endif; ?>
            <a href="exams.php" class="clink">View all exams →</a>
        </div>
        <div class="dc">
            <div class="ctitle"><div class="ctitle-icon"><i class="fas fa-trophy"></i></div> Recent Results</div>
            <?php if (empty($recentResults)): ?>
                <div class="nodata"><i class="fa-solid fa-file-pen"></i>Attempt a test to see results</div>
            <?php else: foreach ($recentResults as $r): $isPass=$r['pass_status']==='pass'; ?>
            <div class="ri">
                <div class="rs <?= $isPass?'rp':'rf' ?>"><?= round($r['percentage']) ?>%</div>
                <div><div class="rname"><?= htmlspecialchars($r['title']) ?></div><div class="rdate"><?= date('d M Y',strtotime($r['submitted_at'])) ?></div></div>
                <span class="rbadge <?= $isPass?'bp':'bf' ?>"><?= strtoupper($r['pass_status']) ?></span>
            </div>
            <?php endforeach; endif; ?>
            <a href="exams.php" class="clink">View all results →</a>
        </div>
    </div>

    <!-- LEARNING SPACE -->
    <div class="sec-hdr"><div class="sec-hdr-icon"><i class="fas fa-book-open"></i></div> Your Learning Space</div>
    <div class="three-col">
        <div class="dc">
            <div class="ctitle"><div class="ctitle-icon"><i class="fas fa-book"></i></div> Your Subjects</div>
            <?php if (empty($subjectShortcuts)): ?>
                <div class="nodata"><i class="fa-solid fa-graduation-cap"></i>Complete profile to see subjects</div>
            <?php else: ?>
            <div class="sub-grid">
                <?php foreach ($subjectShortcuts as $sub):
                    $sn=substr($sub['subject_name'],strpos($sub['subject_name'],'-')+2);
                    $sn=strlen($sn)>22?substr($sn,0,22).'…':$sn;
                ?>
                <a href="faculty_channels.php" class="sub-chip">
                    <div class="sub-chip-icon"><i class="fa-solid fa-book-open"></i></div>
                    <div><div><?= htmlspecialchars($sn) ?></div><span class="scode"><?= htmlspecialchars($sub['subject_code']) ?></span></div>
                </a>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>
        <div class="dc">
            <div class="ctitle"><div class="ctitle-icon"><i class="fas fa-chalkboard-teacher"></i></div> Your Teachers</div>
            <?php if (empty($subscribedTeachers)): ?>
                <div class="nodata"><i class="fa-solid fa-user-plus"></i>Subscribe to teachers</div>
                <a href="browse_teachers.php" class="clink">Browse Faculty →</a>
            <?php else: foreach ($subscribedTeachers as $t): ?>
            <div class="ti-row">
                <?php if ($t['profile_picture']): ?>
                    <img src="<?= htmlspecialchars($t['profile_picture']) ?>" class="tav" alt="">
                <?php else: ?>
                    <div class="tavph"><?= strtoupper(substr($t['full_name'],0,1)) ?></div>
                <?php endif; ?>
                <div><div class="tname"><?= htmlspecialchars($t['full_name']) ?></div><div class="tdept"><?= htmlspecialchars($t['department']?:'PolyTeach Faculty') ?></div></div>
            </div>
            <?php endforeach;
            echo '<a href="browse_teachers.php" class="clink">Browse all faculty →</a>';
            endif; ?>
        </div>
        <div class="dc">
            <div class="ctitle"><div class="ctitle-icon"><i class="fas fa-history"></i></div> Recently Viewed</div>
            <?php if (empty($recentViews)): ?>
                <div class="nodata"><i class="fa-solid fa-play-circle"></i>Watch a lecture to track history</div>
            <?php else: foreach ($recentViews as $v):
                $ago=human_time_diff(strtotime($v['viewed_at']));
                $sn2=substr($v['subject_name'],strpos($v['subject_name'],'-')+2);
            ?>
            <div class="vi">
                <div class="vico"><i class="fa-solid fa-play"></i></div>
                <div><div class="vname"><?= htmlspecialchars($v['title']) ?></div><div class="vsub"><?= htmlspecialchars(substr($sn2,0,26)) ?></div></div>
                <div class="vtime"><?= $ago ?></div>
            </div>
            <?php endforeach; endif; ?>
            <a href="faculty_channels.php" class="clink">Browse lectures →</a>
        </div>
    </div>

</div>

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
        <div class="pp-msg"><strong>Almost there!</strong><br>Fill your profile to unlock personalized content.</div>
        <a href="profile.php" class="pp-btn">Complete Profile →</a>
    </div>
</div>
<?php endif; ?>

<!-- MOBILE BOTTOM NAV -->
<nav class="bnav">
    <div class="bn-inner">
        <a href="dashboard.php" class="bni active"><i class="fa-solid fa-house"></i><span>Home</span></a>
        <a href="browse_teachers.php" class="bni"><i class="fa-solid fa-chalkboard-teacher"></i><span>Teachers</span></a>
        <a href="exams.php" class="bnc"><div class="bnci"><i class="fa-solid fa-file-lines"></i></div><span>Exams</span></a>
        <a href="faculty_channels.php" class="bni"><i class="fa-solid fa-play-circle"></i><span>Lectures</span></a>
        <a href="profile.php" class="bni"><i class="fa-solid fa-user"></i><span>Profile</span></a>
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
if(sessionStorage.getItem('popupClosed')==='1'){const p=document.getElementById('profilePopup');if(p)p.style.display='none';}
document.querySelectorAll('.sc-val').forEach(el=>{
    const target=parseInt(el.textContent)||0; if(!target)return;
    let cur=0,step=Math.max(1,Math.ceil(target/40));
    const t=setInterval(()=>{cur+=step;if(cur>=target){cur=target;clearInterval(t);}el.textContent=cur;},20);
});
</script>
</body>
</html>