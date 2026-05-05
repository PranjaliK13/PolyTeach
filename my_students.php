<?php
session_start();
header('Content-Type: text/html; charset=UTF-8');
if (!isset($_SESSION['teacher_id']) || !isset($_SESSION['teacher_name'])) {
    header("Location: Teacher_login.php");
    exit;
}
require_once "../config.php";

$teacherName = $_SESSION['teacher_name'];
$teacherId   = $_SESSION['teacher_id'];

$flashSuccess = $_SESSION['msg_success'] ?? null; unset($_SESSION['msg_success']);
$flashError   = $_SESSION['msg_error']   ?? null; unset($_SESSION['msg_error']);

$selectedStudentId = isset($_GET['student_id']) ? (int)$_GET['student_id'] : 0;
$selectedStudent   = null;
$studentTests      = [];
$studentActivity   = [];
$subjectPerf       = [];
$trendData         = [];
$sentMessages      = [];
$loginStreak       = 0;
$engagementScore   = 0;
$totalAttempted = $totalPassed = $avgPct = $bestScore = 0;

$stmtTotal = $conn->prepare("SELECT COUNT(*) as c FROM tests WHERE teacher_id=? AND status='active'");
$stmtTotal->bind_param("i", $teacherId);
$stmtTotal->execute();
$totalTeacherTests = (int)$stmtTotal->get_result()->fetch_assoc()['c'];

if ($selectedStudentId > 0) {
    $stmtV = $conn->prepare("SELECT 1 FROM teacher_subscriptions WHERE student_id=? AND teacher_id=?");
    $stmtV->bind_param("ii", $selectedStudentId, $teacherId);
    $stmtV->execute();
    if ($stmtV->get_result()->num_rows > 0) {
        $stmtS = $conn->prepare("SELECT * FROM students WHERE student_id=? LIMIT 1");
        $stmtS->bind_param("i", $selectedStudentId);
        $stmtS->execute();
        $selectedStudent = $stmtS->get_result()->fetch_assoc();

        $stmtTA = $conn->prepare("
            SELECT ta.*, t.title as test_title, t.test_type, sm.subject_name
            FROM test_attempts ta
            JOIN tests t ON ta.test_id=t.test_id
            JOIN subjects_master sm ON t.subject_id=sm.subject_id
            WHERE ta.student_id=? AND t.teacher_id=?
            ORDER BY ta.submitted_at DESC
        ");
        $stmtTA->bind_param("ii", $selectedStudentId, $teacherId);
        $stmtTA->execute();
        $studentTests = $stmtTA->get_result()->fetch_all(MYSQLI_ASSOC);

        $totalAttempted = count($studentTests);
        foreach ($studentTests as $ta) {
            if ($ta['pass_status'] === 'pass') $totalPassed++;
            $avgPct  += (float)$ta['percentage'];
            if ((float)$ta['percentage'] > $bestScore) $bestScore = (float)$ta['percentage'];
        }
        $avgPct = $totalAttempted > 0 ? round($avgPct / $totalAttempted, 1) : 0;

        $subjMap = [];
        foreach ($studentTests as $ta) {
            $sn = trim(substr($ta['subject_name'], strpos($ta['subject_name'],'-')+1));
            if (!isset($subjMap[$sn])) $subjMap[$sn] = ['total'=>0,'sum'=>0,'pass'=>0];
            $subjMap[$sn]['total']++;
            $subjMap[$sn]['sum'] += (float)$ta['percentage'];
            if ($ta['pass_status']==='pass') $subjMap[$sn]['pass']++;
        }
        foreach ($subjMap as $sn => $sv) {
            $subjectPerf[] = ['name'=>$sn,'avg'=>round($sv['sum']/$sv['total'],1),'tests'=>$sv['total'],'pass'=>$sv['pass']];
        }
        usort($subjectPerf, fn($a,$b) => $b['avg'] <=> $a['avg']);

        $trendData = array_reverse(array_slice($studentTests, 0, 5));

        $stmtAL = $conn->prepare("SELECT * FROM student_activity_log WHERE student_id=? ORDER BY created_at DESC LIMIT 10");
        $stmtAL->bind_param("i", $selectedStudentId);
        $stmtAL->execute();
        $studentActivity = $stmtAL->get_result()->fetch_all(MYSQLI_ASSOC);

        $stmtLG = $conn->prepare("SELECT DATE(created_at) as d FROM student_activity_log WHERE student_id=? AND activity_type='login' GROUP BY DATE(created_at) ORDER BY d DESC LIMIT 30");
        $stmtLG->bind_param("i", $selectedStudentId);
        $stmtLG->execute();
        $loginDays = $stmtLG->get_result()->fetch_all(MYSQLI_ASSOC);
        $streak = 0; $checkDate = date('Y-m-d');
        foreach ($loginDays as $ld) {
            if ($ld['d']===$checkDate || $ld['d']===date('Y-m-d',strtotime($checkDate.' -1 day'))) {
                $streak++; $checkDate = date('Y-m-d',strtotime($checkDate.' -1 day'));
            } else break;
        }
        $loginStreak = $streak;

        $actCount = count($studentActivity);
        $engagementScore = min(40,$totalAttempted*8) + min(30,$actCount*3) + min(20,$loginStreak*5) + ($totalAttempted>0?min(10,round(($totalPassed/$totalAttempted)*10)):0);

        $stmtMsg = $conn->prepare("SELECT tm.* FROM teacher_messages tm WHERE tm.teacher_id=? AND tm.student_id=? ORDER BY tm.sent_at DESC LIMIT 10");
        $stmtMsg->bind_param("ii", $teacherId, $selectedStudentId);
        $stmtMsg->execute();
        $sentMessages = $stmtMsg->get_result()->fetch_all(MYSQLI_ASSOC);

    } else { $selectedStudentId = 0; }
}

$stmtList = $conn->prepare("
    SELECT s.student_id, s.full_name, s.email, s.branch, s.semester,
           s.profile_picture, s.profile_completion, s.bio,
           MIN(ts.created_at) as subscribed_at,
           COUNT(DISTINCT ta.attempt_id) as test_count,
           COALESCE(AVG(ta.percentage),0) as avg_score,
           MAX(sal.created_at) as last_active
    FROM teacher_subscriptions ts
    JOIN students s ON ts.student_id=s.student_id
    LEFT JOIN test_attempts ta ON ta.student_id=s.student_id
        AND ta.test_id IN (SELECT test_id FROM tests WHERE teacher_id=?)
    LEFT JOIN student_activity_log sal ON sal.student_id=s.student_id
    WHERE ts.teacher_id=?
    GROUP BY s.student_id,s.full_name,s.email,s.branch,s.semester,s.profile_picture,s.profile_completion,s.bio
    ORDER BY last_active DESC
");
$stmtList->bind_param("ii", $teacherId, $teacherId);
$stmtList->execute();
$students  = $stmtList->get_result()->fetch_all(MYSQLI_ASSOC);
$totalSubs = count($students);

function tdiff($ts){if(!$ts)return'Never';$d=time()-strtotime($ts);if($d<60)return'Just now';if($d<3600)return floor($d/60).'m ago';if($d<86400)return floor($d/3600).'h ago';return floor($d/86400).'d ago';}
function ini2($n){$p=explode(' ',trim($n));return strtoupper(substr($p[0],0,1).(isset($p[1])?substr($p[1],0,1):''));}
function scoreColor($p){if($p>=80)return'#10b981';if($p>=60)return'#f59e0b';return'#ef4444';}
$grads=['linear-gradient(135deg,#667eea,#764ba2)','linear-gradient(135deg,#f093fb,#f5576c)','linear-gradient(135deg,#4facfe,#00f2fe)','linear-gradient(135deg,#43e97b,#38f9d7)','linear-gradient(135deg,#fa709a,#fee140)'];
$msgTypeColors=['progress'=>['#3b82f6','fa-info-circle'],'announcement'=>['#667eea','fa-bullhorn'],'warning'=>['#ef4444','fa-exclamation-circle'],'encouragement'=>['#10b981','fa-award'],'general'=>['#64748b','fa-comment']];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>My Students | PolyTeach</title>
<meta name="viewport" content="width=device-width, initial-scale=1">
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<style>
:root {
    /* aligned with teacher/my_content.php */
    --pg: linear-gradient(135deg,#667eea 0%,#764ba2 100%);
    --ps: #667eea; --pd: #764ba2;
    --ok: #10b981; --err: #ef4444; --warn: #f59e0b;
    --t1: #1e293b; --t2: #64748b; --t3: #94a3b8;
    --card: #ffffff;
    --bg: linear-gradient(135deg,#f8fafc 0%,#e2e8f0 100%);
    --bdr: #e8ecf0;
    --shad-sm: 0 2px 8px rgba(0,0,0,.06);
    --shad: 0 20px 25px -5px rgba(0,0,0,.10);
    --r: 24px;
}
* { font-family:'Inter',sans-serif; margin:0; padding:0; box-sizing:border-box; }
body { background:var(--bg); color:var(--t1); min-height:100vh; }

.wrap { max-width:1520px; margin:0 auto; }

.flash { border-radius:14px; padding:11px 16px; margin-bottom:1.2rem; font-weight:600; font-size:.82rem; display:flex; align-items:center; gap:8px; }
.flash-ok  { background:#d1fae5; color:#065f46; border:1px solid #a7f3d0; }
.flash-err { background:#fee2e2; color:#991b1b; border:1px solid #fca5a5; }

/* PAGE HEADER — same style as create_test */
.page-header {
    background:var(--pg); color:white;
    border-radius:var(--r); padding:2rem; margin-bottom:1.6rem;
    box-shadow:var(--shad); position:relative; overflow:hidden;
}
.page-header::before {
    content:''; position:absolute; top:0; left:0; right:0; height:4px;
    background:linear-gradient(90deg,transparent,rgba(255,255,255,.5),transparent);
    animation:shimmer 3s infinite;
}
@keyframes shimmer { 0%{transform:translateX(-100%)} 100%{transform:translateX(100%)} }
.ph-left { position:relative; z-index:1; }
.ph-title { font-size:1.55rem; font-weight:800; color:white; margin-bottom:6px; display:flex; align-items:center; gap:10px; }
.ph-sub   { font-size:.92rem; color:rgba(255,255,255,.85); margin-bottom:12px; }
.ph-stats { display:flex; gap:10px; flex-wrap:wrap; }
.ph-stat  { background:rgba(255,255,255,.15); border:1px solid rgba(255,255,255,.25); border-radius:12px; padding:6px 16px; text-align:center; }
.ph-stat-v { font-size:16px; font-weight:800; color:white; line-height:1.2; }
.ph-stat-l { font-size:10px; color:rgba(255,255,255,.7); }
.header-btn {
    background:rgba(255,255,255,.2); border:1px solid rgba(255,255,255,.3);
    color:white; padding:12px 24px; border-radius:50px; font-size:.85rem; font-weight:600;
    text-decoration:none; display:inline-flex; align-items:center; gap:8px;
    transition:all .3s; white-space:nowrap; position:relative; z-index:1;
    backdrop-filter: blur(10px);
}
.header-btn:hover { background:rgba(255,255,255,.9); color:var(--pd); transform:translateY(-2px); }

/* LAYOUT */
.main-layout { display:grid; grid-template-columns:300px 1fr; gap:20px; align-items:start; }

/* LEFT PANEL */
.list-panel { background:var(--card); border-radius:var(--r); box-shadow:var(--shad); overflow:hidden; position:sticky; top:16px; border:1px solid var(--bdr); }
.lp-head { padding:16px 18px 12px; border-bottom:1px solid var(--bdr); display:flex; justify-content:space-between; align-items:center; }
.lp-head-title { font-size:13px; font-weight:700; color:var(--t1); display:flex; align-items:center; gap:8px; }
.lp-head-title i { color:var(--ps); }
.lp-count { background:rgba(102,126,234,.1); color:var(--ps); font-size:11px; font-weight:800; padding:3px 10px; border-radius:20px; }
.lp-search { padding:10px 14px; border-bottom:1px solid var(--bdr); }
.search-wrap { position:relative; }
.search-wrap input { width:100%; padding:9px 12px 9px 34px; border:2px solid var(--bdr); border-radius:50px; font-size:12px; background:#f8fafc; outline:none; transition:all .3s; color:var(--t1); font-family:'Inter',sans-serif; }
.search-wrap input:focus { border-color:var(--ps); background:white; box-shadow:0 0 0 4px rgba(102,126,234,.1); }
.search-wrap i { position:absolute; left:11px; top:50%; transform:translateY(-50%); color:var(--t3); font-size:12px; pointer-events:none; }
.stu-list { max-height:calc(100vh - 260px); overflow-y:auto; }
.stu-list::-webkit-scrollbar { width:3px; }
.stu-list::-webkit-scrollbar-thumb { background:#e2e8f0; border-radius:3px; }

.srow { display:flex; align-items:center; gap:11px; padding:12px 16px; border-bottom:1px solid #f5f7fa; text-decoration:none; color:inherit; transition:background .15s; }
.srow:last-child { border-bottom:none; }
.srow:hover { background:rgba(102,126,234,.04); }
.srow.active { background:linear-gradient(90deg,rgba(102,126,234,.08),rgba(118,75,162,.04)); border-left:3px solid var(--ps); }
.srow.active .sname { color:var(--ps); }
.sav    { width:40px; height:40px; border-radius:12px; flex-shrink:0; object-fit:cover; }
.sav-ph { width:40px; height:40px; border-radius:12px; flex-shrink:0; display:flex; align-items:center; justify-content:center; font-weight:800; font-size:13px; color:white; }
.sinfo  { flex:1; min-width:0; }
.sname  { font-size:13px; font-weight:700; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; color:var(--t1); margin-bottom:2px; }
.smeta  { font-size:11px; color:var(--t3); white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
.sscore { font-size:12px; font-weight:800; flex-shrink:0; }

/* RIGHT */
.detail { display:flex; flex-direction:column; gap:20px; }

/* PROFILE HERO */
.profile-hero { background:var(--card); border-radius:var(--r); box-shadow:var(--shad); border:1px solid var(--bdr); overflow:hidden; }
.hero-cover { height:90px; background:var(--pg); position:relative; }
.hero-cover-pat { position:absolute; inset:0; background-image:radial-gradient(circle,rgba(255,255,255,.1) 1px,transparent 1px); background-size:20px 20px; }
.hero-body { padding:0 28px 28px; }
.hero-toprow { display:flex; justify-content:space-between; align-items:flex-end; margin-top:-44px; margin-bottom:16px; flex-wrap:wrap; gap:8px; }
.hero-av    { width:88px; height:88px; border-radius:18px; border:4px solid white; object-fit:cover; box-shadow:0 6px 20px rgba(0,0,0,.15); }
.hero-av-ph { width:88px; height:88px; border-radius:18px; border:4px solid white; display:flex; align-items:center; justify-content:center; font-weight:800; font-size:30px; color:white; box-shadow:0 6px 20px rgba(0,0,0,.15); }
.hero-badges { display:flex; flex-direction:column; align-items:flex-end; gap:5px; padding-top:10px; }
.badge-pill { font-size:10px; font-weight:600; padding:4px 11px; border-radius:20px; display:inline-flex; align-items:center; gap:5px; }
.bp-joined   { background:#f1f5f9; color:var(--t2); }
.bp-eng-high { background:#d1fae5; color:#065f46; }
.bp-eng-med  { background:#fef3c7; color:#92400e; }
.bp-eng-new  { background:#ede9fe; color:#5b21b6; }
.hero-name   { font-size:1.3rem; font-weight:800; color:var(--t1); margin-bottom:5px; }
.hero-branch { font-size:.85rem; color:var(--t2); margin-bottom:8px; display:flex; align-items:center; gap:6px; flex-wrap:wrap; }
.hero-email  { font-size:.82rem; color:var(--t2); background:#f8fafc; border:2px solid var(--bdr); display:inline-flex; align-items:center; gap:6px; padding:5px 12px; border-radius:20px; margin-bottom:16px; word-break:break-all; }
.hero-bio    { font-size:.83rem; color:var(--t2); line-height:1.65; background:#f8fafc; border-radius:12px; padding:10px 14px; margin-bottom:18px; border:1px solid var(--bdr); }

/* PROGRESS GRID */
.prog-grid { display:grid; grid-template-columns:1fr 1fr; gap:12px; margin-bottom:18px; }
.prog-box  { background:#f8fafc; border-radius:16px; padding:14px 16px; border:2px solid var(--bdr); transition:all .2s; }
.prog-box:hover { border-color:rgba(102,126,234,.3); }
.prog-top  { display:flex; justify-content:space-between; align-items:center; margin-bottom:8px; }
.prog-label { font-size:11px; font-weight:600; color:var(--t2); display:flex; align-items:center; gap:5px; }
.prog-label i { font-size:11px; }
.prog-val   { font-size:13px; font-weight:800; color:var(--t1); }
.prog-bar   { height:6px; background:#e8ecf0; border-radius:6px; overflow:hidden; margin-bottom:5px; }
.prog-fill  { height:100%; border-radius:6px; transition:width 1.1s cubic-bezier(.4,0,.2,1); }
.prog-sub   { font-size:10px; color:var(--t3); }

/* SEND MSG BTN */
.btn-msg { width:100%; background:var(--pg); color:white; border:none; border-radius:50px; padding:13px 20px; font-size:14px; font-weight:600; cursor:pointer; transition:all .3s; display:flex; align-items:center; justify-content:center; gap:8px; font-family:'Inter',sans-serif; }
.btn-msg:hover { transform:translateY(-2px); box-shadow:0 8px 25px rgba(102,126,234,.35); color:white; }

/* STAT CARDS */
.stats-row { display:grid; grid-template-columns:repeat(4,1fr); gap:14px; }
.stat-card { background:rgba(255,255,255,.95); border-radius:20px; box-shadow:var(--shad); border:1px solid rgba(255,255,255,.6); padding:18px 18px; display:flex; align-items:center; gap:12px; transition:all .3s; overflow:hidden; position:relative; }
.stat-card::before { content:''; position:absolute; top:0; left:0; right:0; height:4px; opacity:.95; }
.stat-card:hover { transform:translateY(-4px); box-shadow:0 25px 50px -12px rgba(0,0,0,.20); }
.stat-icon-wrap { width:48px; height:48px; border-radius:14px; display:flex; align-items:center; justify-content:center; font-size:18px; color:white; flex-shrink:0; box-shadow:0 8px 18px rgba(0,0,0,.12); }
.si1{background:linear-gradient(135deg,#667eea,#764ba2);}
.si2{background:linear-gradient(135deg,#10b981,#059669);}
.si3{background:linear-gradient(135deg,#f59e0b,#d97706);}
.si4{background:linear-gradient(135deg,#ef4444,#dc2626);}
.stat-card.si1c::before { background:linear-gradient(135deg,#667eea,#764ba2); }
.stat-card.si2c::before { background:linear-gradient(135deg,#10b981,#059669); }
.stat-card.si3c::before { background:linear-gradient(135deg,#f59e0b,#d97706); }
.stat-card.si4c::before { background:linear-gradient(135deg,#ef4444,#dc2626); }
.stat-val { font-size:1.65rem; font-weight:800; color:var(--t1); line-height:1.05; }
.stat-lbl { font-size:.78rem; color:var(--t2); font-weight:600; margin-top:2px; }

/* SECTION CARD — same as create_test form-card */
.sc { background:var(--card); border-radius:var(--r); box-shadow:var(--shad); border:1px solid var(--bdr); padding:24px; }
.sc-head { display:flex; align-items:center; gap:10px; font-size:1.1rem; font-weight:700; color:var(--t1); margin-bottom:16px; padding-bottom:12px; border-bottom:2px solid rgba(102,126,234,.15); }
.sc-head i { color:var(--ps); font-size:16px; }
.sc-badge { margin-left:auto; background:rgba(102,126,234,.1); color:var(--ps); font-size:10px; font-weight:700; padding:3px 10px; border-radius:20px; }

/* SUBJECT PERFORMANCE */
.subj-row { margin-bottom:14px; }
.subj-row:last-child { margin-bottom:0; }
.subj-top  { display:flex; justify-content:space-between; align-items:center; margin-bottom:6px; gap:8px; }
.subj-name { font-size:12px; font-weight:600; flex:1; min-width:0; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
.subj-right { display:flex; align-items:center; gap:6px; flex-shrink:0; }
.subj-pct   { font-size:13px; font-weight:800; }
.subj-tests { font-size:10px; color:var(--t3); }
.subj-pill  { font-size:9px; font-weight:700; padding:2px 8px; border-radius:20px; }
.pill-pass { background:#d1fae5; color:#065f46; }
.pill-fail { background:#fee2e2; color:#991b1b; }
.subj-bar  { height:6px; background:#f1f5f9; border-radius:6px; overflow:hidden; }
.subj-fill { height:100%; border-radius:6px; transition:width 1.2s cubic-bezier(.4,0,.2,1); }

/* TREND */
.trend-bars { display:flex; align-items:flex-end; gap:8px; height:90px; padding:0 4px; }
.trend-col  { flex:1; display:flex; flex-direction:column; align-items:center; gap:4px; height:100%; }
.trend-col-outer { flex:1; width:100%; display:flex; align-items:flex-end; }
.trend-bar  { width:100%; border-radius:6px 6px 0 0; min-height:4px; transition:height 1s ease; }
.trend-pct  { font-size:10px; font-weight:700; color:var(--t1); }
.trend-name { font-size:9px; color:var(--t3); text-align:center; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; max-width:100%; }
.trend-sum  { display:flex; align-items:center; gap:8px; margin-top:14px; font-size:12px; font-weight:600; padding:10px 16px; border-radius:12px; }
.ts-up { background:#f0fdf4; color:#065f46; }
.ts-dn { background:#fef2f2; color:#991b1b; }
.ts-eq { background:#fffbeb; color:#92400e; }

/* TEST TABLE */
.tt { width:100%; border-collapse:collapse; table-layout:fixed; }
.tt thead th { font-size:10px; font-weight:700; color:var(--t3); text-transform:uppercase; letter-spacing:.6px; padding:8px 10px; border-bottom:2px solid var(--bdr); text-align:left; }
.tt tbody td { padding:11px 10px; border-bottom:1px solid #f5f7fa; font-size:12px; vertical-align:middle; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
.tt tbody tr:last-child td { border-bottom:none; }
.tt tbody tr:hover td { background:#fafbff; }
.tt col.c-test{width:35%;} .tt col.c-type{width:13%;} .tt col.c-subj{width:21%;} .tt col.c-score{width:12%;} .tt col.c-status{width:11%;} .tt col.c-date{width:10%;}
.tp { padding:3px 8px; border-radius:6px; font-size:9.5px; font-weight:800; text-transform:uppercase; }
.tp-mcq    { background:rgba(59,130,246,.1); color:#3b82f6; }
.tp-theory { background:rgba(139,92,246,.1); color:#8b5cf6; }
.tp-mixed  { background:rgba(236,72,153,.1); color:#ec4899; }
.sp { font-size:9px; font-weight:700; padding:3px 8px; border-radius:20px; text-transform:uppercase; }
.sp-ch { background:#d1fae5; color:#065f46; }
.sp-su { background:#fef3c7; color:#92400e; }
.sp-ip { background:#dbeafe; color:#1e40af; }

/* MESSAGES */
.msg-item { display:flex; gap:12px; padding:12px 0; border-bottom:1px solid #f5f7fa; }
.msg-item:last-child { border-bottom:none; }
.msg-ico   { width:36px; height:36px; border-radius:10px; display:flex; align-items:center; justify-content:center; font-size:14px; color:white; flex-shrink:0; }
.msg-bw    { flex:1; min-width:0; }
.msg-ttl   { font-size:13px; font-weight:700; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; margin-bottom:3px; }
.msg-prev  { font-size:11px; color:var(--t2); white-space:nowrap; overflow:hidden; text-overflow:ellipsis; margin-bottom:5px; }
.msg-meta  { display:flex; align-items:center; gap:6px; flex-wrap:wrap; }
.msg-type-badge { font-size:9px; font-weight:700; padding:2px 8px; border-radius:20px; }
.msg-time  { font-size:10px; color:var(--t3); }
.msg-read  { font-size:9px; font-weight:600; padding:2px 8px; border-radius:20px; display:inline-flex; align-items:center; gap:4px; }
.mr-y { background:#d1fae5; color:#065f46; }
.mr-n { background:#fef3c7; color:#92400e; }

/* EMPTY / PLACEHOLDER */
.empty-state { text-align:center; padding:48px 20px; }
.empty-state .es-icon { font-size:40px; color:#e2e8f0; margin-bottom:12px; }
.empty-state h3 { font-size:14px; font-weight:700; margin-bottom:6px; }
.empty-state p  { font-size:12px; color:var(--t2); }
.select-ph { background:var(--card); border-radius:var(--r); box-shadow:var(--shad); border:1px solid var(--bdr); padding:72px 24px; text-align:center; }
.select-ph .sp-icon { font-size:3.5rem; color:#cbd5e1; margin-bottom:16px; display:block; }
.select-ph h3 { font-size:16px; font-weight:700; margin-bottom:8px; }
.select-ph p  { font-size:13px; color:var(--t2); max-width:300px; margin:0 auto; }
.no-students  { background:var(--card); border-radius:var(--r); box-shadow:var(--shad); border:1px solid var(--bdr); padding:72px 24px; text-align:center; }
.no-students i { font-size:56px; color:#e2e8f0; margin-bottom:16px; display:block; }
.no-students h3 { font-size:16px; font-weight:700; margin-bottom:8px; }
.no-students p  { font-size:13px; color:var(--t2); }

/* MODAL — same style as create_test */
.modal-content { border-radius:var(--r); border:none; box-shadow:0 25px 60px rgba(0,0,0,.18); overflow:hidden; }
.modal-header  { background:var(--pg); border:none; padding:1.2rem 1.5rem; }
.modal-title   { color:white; font-weight:700; font-size:.95rem; display:flex; align-items:center; gap:8px; }
.modal-header .btn-close { filter:invert(1) opacity(.7); }
.modal-body   { padding:1.5rem; }
.modal-footer { border-top:2px solid var(--bdr); padding:1rem 1.5rem; }
.form-label   { font-size:.8rem; font-weight:700; color:var(--t2); margin-bottom:6px; display:block; }
.form-control,.form-select { border-radius:12px; border:2px solid #e5e7eb; font-size:.9rem; padding:10px 14px; transition:all .3s; width:100%; font-family:'Inter',sans-serif; }
.form-control:focus,.form-select:focus { border-color:var(--ps); box-shadow:0 0 0 4px rgba(102,126,234,.1); outline:none; }
.type-badges { display:flex; gap:6px; flex-wrap:wrap; margin-top:6px; }
.type-badge  { padding:6px 14px; border-radius:50px; font-size:.75rem; font-weight:600; border:2px solid transparent; cursor:pointer; transition:all .3s; font-family:'Inter',sans-serif; display:inline-flex; align-items:center; gap:5px; }
.type-badge[data-val="progress"]     { background:rgba(59,130,246,.1); color:#3b82f6; border-color:rgba(59,130,246,.2); }
.type-badge[data-val="announcement"] { background:rgba(102,126,234,.1); color:#667eea; border-color:rgba(102,126,234,.2); }
.type-badge[data-val="warning"]      { background:rgba(239,68,68,.1); color:#ef4444; border-color:rgba(239,68,68,.2); }
.type-badge[data-val="encouragement"]{ background:rgba(16,185,129,.1); color:#10b981; border-color:rgba(16,185,129,.2); }
.type-badge[data-val="general"]      { background:rgba(100,116,139,.1); color:#64748b; border-color:rgba(100,116,139,.2); }
.type-badge.sel { transform:translateY(-1px); box-shadow:0 4px 12px rgba(0,0,0,.12); }
.type-badge[data-val="progress"].sel     { background:#3b82f6; color:white; border-color:#3b82f6; }
.type-badge[data-val="announcement"].sel { background:#667eea; color:white; border-color:#667eea; }
.type-badge[data-val="warning"].sel      { background:#ef4444; color:white; border-color:#ef4444; }
.type-badge[data-val="encouragement"].sel{ background:#10b981; color:white; border-color:#10b981; }
.type-badge[data-val="general"].sel      { background:#64748b; color:white; border-color:#64748b; }
.btn-send { background:var(--pg); color:white; border:none; border-radius:12px; padding:10px 28px; font-weight:600; font-size:.9rem; cursor:pointer; transition:all .3s; font-family:'Inter',sans-serif; display:inline-flex; align-items:center; gap:8px; }
.btn-send:hover { transform:translateY(-2px); box-shadow:0 8px 25px rgba(102,126,234,.35); }
.char-cnt { font-size:.72rem; color:var(--t3); text-align:right; margin-top:4px; }

html,body { overflow-x:hidden; }
* { min-width:0; }

@media (max-width:1100px) { .main-layout{grid-template-columns:270px 1fr;} .stats-row{grid-template-columns:repeat(2,1fr);} }
@media (max-width:900px)  { .main-layout{grid-template-columns:1fr;} .list-panel{position:static;} .stu-list{max-height:260px;} }
@media (max-width:600px)  {
    .page-header{padding:1.5rem;flex-direction:column;align-items:flex-start;}
    .wrap{padding:0;} .hero-body{padding:0 14px 18px;}
    .sc{padding:16px;} .stats-row{grid-template-columns:repeat(2,1fr);gap:10px;}
    .prog-grid{grid-template-columns:1fr 1fr;gap:10px;}
    .hero-badges{flex-direction:row;flex-wrap:wrap;justify-content:flex-end;gap:4px;}
    .subj-pill{display:none;} .msg-prev{white-space:normal;} .trend-sum{font-size:11px;}
    .tt colgroup{display:none;} .tt,.tt tbody,.tt tr,.tt td{display:block;width:100%;box-sizing:border-box;}
    .tt thead{display:none;}
    .tt tbody tr{background:#f8fafc;border-radius:12px;margin-bottom:10px;border:1px solid var(--bdr);padding:12px 14px;display:grid;grid-template-columns:1fr auto;column-gap:8px;row-gap:4px;}
    .tt tbody td{padding:0;border:none;white-space:normal;font-size:11px;}
    .tt tbody td:nth-child(1){grid-column:1;grid-row:1;font-weight:700;font-size:12px;}
    .tt tbody td:nth-child(2){grid-column:2;grid-row:1;text-align:right;}
    .tt tbody td:nth-child(3){grid-column:1;grid-row:2;color:var(--t2);}
    .tt tbody td:nth-child(4){grid-column:2;grid-row:2;text-align:right;font-weight:800;}
    .tt tbody td:nth-child(5){grid-column:1;grid-row:3;}
    .tt tbody td:nth-child(6){grid-column:2;grid-row:3;text-align:right;color:var(--t3);font-size:10px;}
}
</style>
</head>
<body>
<div class="container-fluid px-4 py-4">
<div class="wrap">

<!-- PAGE HEADER -->
<div class="page-header">
    <div class="row align-items-center position-relative" style="z-index:1;">
        <div class="col-lg-8 col-12">
            <div class="ph-left">
                <div class="ph-title"><i class="fas fa-users"></i> My Students</div>
                <div class="ph-sub">Track progress, engagement &amp; communicate with your students</div>
                <div class="ph-stats">
                    <div class="ph-stat"><div class="ph-stat-v"><?= $totalSubs ?></div><div class="ph-stat-l">Subscribers</div></div>
                    <?php $a3=0; foreach($students as $s){ if($s['last_active']&&(time()-strtotime($s['last_active']))<86400*3)$a3++; } ?>
                    <div class="ph-stat"><div class="ph-stat-v"><?= $a3 ?></div><div class="ph-stat-l">Active (3d)</div></div>
                    <div class="ph-stat"><div class="ph-stat-v"><?= array_sum(array_column($students,'test_count')) ?></div><div class="ph-stat-l">Total Attempts</div></div>
                </div>
            </div>
        </div>
        <div class="col-lg-4 col-12 text-lg-end mt-3 mt-lg-0 d-flex gap-2 justify-content-lg-end flex-wrap">
            <a href="teacher_dashboard.php" class="header-btn"><i class="fas fa-home"></i> Dashboard</a>
        </div>
    </div>
</div>

<?php if($flashSuccess):?><div class="flash flash-ok"><i class="fas fa-check-circle"></i> <?= htmlspecialchars($flashSuccess) ?></div><?php endif; ?>
<?php if($flashError):?><div class="flash flash-err"><i class="fas fa-exclamation-circle"></i> <?= htmlspecialchars($flashError) ?></div><?php endif; ?>

<?php if(empty($students)): ?>
<div class="no-students">
    <i class="fas fa-user"></i>
    <h3>No students yet</h3>
    <p>Students appear here once they subscribe to you.</p>
</div>
<?php else: ?>

<div class="main-layout">
    <!-- LEFT: STUDENT LIST -->
    <div class="list-panel">
        <div class="lp-head">
            <div class="lp-head-title"><i class="fas fa-layer-group"></i> Students</div>
            <span class="lp-count"><?= $totalSubs ?></span>
        </div>
        <div class="lp-search">
            <div class="search-wrap">
                <i class="fas fa-search"></i>
                <input type="text" id="stuSearch" placeholder="Search name or branch...">
            </div>
        </div>
        <div class="stu-list" id="stuList">
            <?php foreach($students as $i => $s):
                $g=$grads[$i%count($grads)]; $ini=ini2($s['full_name']);
                $sc=scoreColor((float)$s['avg_score']); $sel=$s['student_id']==$selectedStudentId;
            ?>
            <a href="?student_id=<?= $s['student_id'] ?>" class="srow <?= $sel?'active':'' ?>"
               data-name="<?= htmlspecialchars(strtolower($s['full_name'])) ?>"
               data-branch="<?= htmlspecialchars(strtolower($s['branch'])) ?>">
                <?php if($s['profile_picture']): ?>
                    <img src="<?= htmlspecialchars($s['profile_picture']) ?>" class="sav" alt=""
                         onerror="this.style.display='none';this.nextElementSibling.style.display='flex';">
                    <div class="sav-ph" style="display:none;background:<?= $g ?>"><?= $ini ?></div>
                <?php else: ?>
                    <div class="sav-ph" style="background:<?= $g ?>"><?= $ini ?></div>
                <?php endif; ?>
                <div class="sinfo">
                    <div class="sname"><?= htmlspecialchars($s['full_name']) ?></div>
                    <div class="smeta"><?= htmlspecialchars(substr($s['branch'],0,22)) ?> &middot; Sem <?= $s['semester'] ?></div>
                </div>
                <div class="sscore" style="color:<?= $s['test_count']>0?$sc:'#cbd5e1' ?>">
                    <?= $s['test_count']>0?round($s['avg_score']).'%':'--' ?>
                </div>
            </a>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- RIGHT: DETAIL -->
    <div class="detail">
    <?php if($selectedStudent):
        $idx=0; foreach($students as $ii=>$ss){if($ss['student_id']==$selectedStudentId){$idx=$ii;break;}}
        $g=$grads[$idx%count($grads)];
        $engLabel=$engagementScore>=70?'High':($engagementScore>=40?'Medium':'New');
        $engClass=$engagementScore>=70?'bp-eng-high':($engagementScore>=40?'bp-eng-med':'bp-eng-new');
        $overallProg=$totalTeacherTests>0?round(($totalAttempted/$totalTeacherTests)*100):0;
        $passRate=$totalAttempted>0?round(($totalPassed/$totalAttempted)*100):0;
        $firstName=explode(' ',$selectedStudent['full_name'])[0];
    ?>
        <!-- PROFILE HERO -->
        <div class="profile-hero">
            <div class="hero-cover"><div class="hero-cover-pat"></div></div>
            <div class="hero-body">
                <div class="hero-toprow">
                    <?php if($selectedStudent['profile_picture']): ?>
                        <img src="<?= htmlspecialchars($selectedStudent['profile_picture']) ?>" class="hero-av" alt=""
                             onerror="this.style.display='none';this.nextElementSibling.style.display='flex';">
                        <div class="hero-av-ph" style="display:none;background:<?= $g ?>"><?= ini2($selectedStudent['full_name']) ?></div>
                    <?php else: ?>
                        <div class="hero-av-ph" style="background:<?= $g ?>"><?= ini2($selectedStudent['full_name']) ?></div>
                    <?php endif; ?>
                    <div class="hero-badges">
                        <span class="badge-pill bp-joined"><i class="fas fa-clock"></i> Joined <?= tdiff($selectedStudent['subscribed_at']??'') ?></span>
                        <span class="badge-pill <?= $engClass ?>"><i class="fas fa-award"></i> <?= $engLabel ?> Engagement</span>
                    </div>
                </div>
                <div class="hero-name"><?= htmlspecialchars($selectedStudent['full_name']) ?></div>
                <div class="hero-branch">
                    <i class="fas fa-info-circle" style="color:var(--ps);"></i>
                    <?= htmlspecialchars($selectedStudent['branch']) ?>
                    &nbsp;&bull;&nbsp; Semester <?= $selectedStudent['semester'] ?>
                </div>
                <div class="hero-email">
                    <i class="fas fa-envelope" style="color:var(--ps);"></i>
                    <?= htmlspecialchars($selectedStudent['email']) ?>
                </div>
                <?php if(!empty($selectedStudent['bio'])): ?>
                <div class="hero-bio"><?= htmlspecialchars($selectedStudent['bio']) ?></div>
                <?php endif; ?>

                <div class="prog-grid">
                    <div class="prog-box">
                        <div class="prog-top">
                            <span class="prog-label"><i class="fas fa-chart-bar" style="color:#667eea;"></i> Overall Progress</span>
                            <span class="prog-val"><?= $overallProg ?>%</span>
                        </div>
                        <div class="prog-bar"><div class="prog-fill" data-w="<?= $overallProg ?>" style="width:0%;background:linear-gradient(90deg,#667eea,#764ba2);"></div></div>
                        <div class="prog-sub"><?= $totalAttempted ?>/<?= $totalTeacherTests ?> tests attempted</div>
                    </div>
                    <div class="prog-box">
                        <div class="prog-top">
                            <span class="prog-label"><i class="fas fa-award" style="color:#f59e0b;"></i> Engagement</span>
                            <span class="prog-val"><?= $engagementScore ?>/100</span>
                        </div>
                        <div class="prog-bar"><div class="prog-fill" data-w="<?= $engagementScore ?>" style="width:0%;background:linear-gradient(90deg,#f59e0b,#d97706);"></div></div>
                        <div class="prog-sub">Activity &amp; score based</div>
                    </div>
                    <div class="prog-box">
                        <div class="prog-top">
                            <span class="prog-label"><i class="fas fa-calendar-alt" style="color:#ef4444;"></i> Login Streak</span>
                            <span class="prog-val"><?= $loginStreak ?> days</span>
                        </div>
                        <div class="prog-bar"><div class="prog-fill" data-w="<?= min(100,$loginStreak*10) ?>" style="width:0%;background:linear-gradient(90deg,#ef4444,#f97316);"></div></div>
                        <div class="prog-sub">Consecutive login days</div>
                    </div>
                    <div class="prog-box">
                        <div class="prog-top">
                            <span class="prog-label"><i class="fas fa-check-circle" style="color:#10b981;"></i> Pass Rate</span>
                            <span class="prog-val"><?= $passRate ?>%</span>
                        </div>
                        <div class="prog-bar"><div class="prog-fill" data-w="<?= $passRate ?>" style="width:0%;background:linear-gradient(90deg,#10b981,#059669);"></div></div>
                        <div class="prog-sub"><?= $totalPassed ?>/<?= $totalAttempted ?> passed</div>
                    </div>
                </div>

                <button class="btn-msg" data-bs-toggle="modal" data-bs-target="#sendMsgModal"
                        data-student-id="<?= $selectedStudent['student_id'] ?>"
                        data-student-name="<?= htmlspecialchars($selectedStudent['full_name']) ?>">
                    <i class="fas fa-pen"></i> Send Message to <?= htmlspecialchars($firstName) ?>
                </button>
            </div>
        </div>

        <!-- QUICK STATS -->
        <div class="stats-row">
            <div class="stat-card si1c">
                <div class="stat-icon-wrap si1"><i class="fas fa-pen"></i></div>
                <div>
                    <div class="stat-val"><?= $totalAttempted ?></div>
                    <div class="stat-lbl">Tests Taken</div>
                </div>
            </div>
            <div class="stat-card si2c">
                <div class="stat-icon-wrap si2"><i class="fas fa-check-circle"></i></div>
                <div>
                    <div class="stat-val"><?= $totalPassed ?></div>
                    <div class="stat-lbl">Passed</div>
                </div>
            </div>
            <div class="stat-card si3c">
                <div class="stat-icon-wrap si3"><i class="fas fa-chart-bar"></i></div>
                <div>
                    <div class="stat-val"><?= $avgPct ?>%</div>
                    <div class="stat-lbl">Avg Score</div>
                </div>
            </div>
            <div class="stat-card si4c">
                <div class="stat-icon-wrap si4"><i class="fas fa-award"></i></div>
                <div>
                    <div class="stat-val"><?= $bestScore ?>%</div>
                    <div class="stat-lbl">Best Score</div>
                </div>
            </div>
        </div>

        <!-- SUBJECT PERFORMANCE -->
        <?php if(!empty($subjectPerf)): ?>
        <div class="sc">
            <div class="sc-head"><i class="fas fa-layer-group"></i> Subject-wise Performance</div>
            <?php foreach($subjectPerf as $sp):
                $col=scoreColor($sp['avg']);
                $pr=$sp['tests']>0?round(($sp['pass']/$sp['tests'])*100):0;
            ?>
            <div class="subj-row">
                <div class="subj-top">
                    <span class="subj-name"><?= htmlspecialchars(substr($sp['name'],0,36)) ?></span>
                    <div class="subj-right">
                        <span class="subj-tests"><?= $sp['tests'] ?> test<?= $sp['tests']>1?'s':'' ?></span>
                        <span class="subj-pct" style="color:<?= $col ?>;"><?= $sp['avg'] ?>%</span>
                        <span class="subj-pill <?= $pr>=50?'pill-pass':'pill-fail' ?>"><?= $pr ?>% pass</span>
                    </div>
                </div>
                <div class="subj-bar"><div class="subj-fill" data-w="<?= $sp['avg'] ?>" style="width:0%;background:<?= $col ?>;"></div></div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <!-- TREND -->
        <?php if(count($trendData)>=2):
            $tFirst=(float)$trendData[0]['percentage']; $tLast=(float)end($trendData)['percentage'];
            $diff=$tLast-$tFirst; $td=$diff>3?'up':($diff<-3?'down':'stable');
            $maxPct=max(array_column($trendData,'percentage'))?:100;
        ?>
        <div class="sc">
            <div class="sc-head"><i class="fas fa-chart-bar"></i> Score Improvement Trend</div>
            <div class="trend-bars">
                <?php foreach($trendData as $t):
                    $h=max(4,round(((float)$t['percentage']/$maxPct)*100));
                    $bc=scoreColor((float)$t['percentage']);
                    $sn=explode(' ',$t['test_title'])[0];
                ?>
                <div class="trend-col">
                    <span class="trend-pct"><?= round($t['percentage']) ?>%</span>
                    <div class="trend-col-outer">
                        <div class="trend-bar" data-h="<?= $h ?>" style="height:0%;background:<?= $bc ?>;opacity:.85;"></div>
                    </div>
                    <span class="trend-name"><?= htmlspecialchars(substr($sn,0,7)) ?></span>
                </div>
                <?php endforeach; ?>
            </div>
            <div class="trend-sum <?= $td==='up'?'ts-up':($td==='down'?'ts-dn':'ts-eq') ?>">
                <?php if($td==='up'): ?>
                    <i class="fas fa-arrow-right"></i><span>Improving! Up <?= abs(round($diff,1)) ?>% over last <?= count($trendData) ?> tests</span>
                <?php elseif($td==='down'): ?>
                    <i class="fas fa-arrow-right"></i><span>Score dropped <?= abs(round($diff,1)) ?>% &mdash; consider reaching out.</span>
                <?php else: ?>
                    <i class="fas fa-arrow-right"></i><span>Stable performance over last <?= count($trendData) ?> tests</span>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>

        <!-- TEST HISTORY -->
        <div class="sc">
            <div class="sc-head">
                <i class="fas fa-list-check"></i> Test History
                <?php if(!empty($studentTests)): ?><span class="sc-badge"><?= count($studentTests) ?></span><?php endif; ?>
            </div>
            <?php if(empty($studentTests)): ?>
            <div class="empty-state">
                <div class="es-icon"><i class="fas fa-pen"></i></div>
                <h3>No tests attempted yet</h3>
                <p>Tests appear here once the student attempts them.</p>
            </div>
            <?php else: ?>
            <table class="tt">
                <colgroup><col class="c-test"><col class="c-type"><col class="c-subj"><col class="c-score"><col class="c-status"><col class="c-date"></colgroup>
                <thead><tr><th>Test</th><th>Type</th><th>Subject</th><th>Score</th><th>Status</th><th>Date</th></tr></thead>
                <tbody>
                <?php foreach($studentTests as $ta):
                    $pct=(float)$ta['percentage']; $col=scoreColor($pct);
                    $sub=trim(substr($ta['subject_name'],strpos($ta['subject_name'],'-')+2));
                    $spc=$ta['attempt_status']==='checked'?'sp-ch':($ta['attempt_status']==='submitted'?'sp-su':'sp-ip');
                ?>
                <tr>
                    <td style="font-weight:700;"><?= htmlspecialchars($ta['test_title']) ?></td>
                    <td><span class="tp tp-<?= $ta['test_type'] ?>"><?= strtoupper($ta['test_type']) ?></span></td>
                    <td style="color:var(--t2);"><?= htmlspecialchars(substr($sub,0,18)) ?></td>
                    <td style="font-weight:800;color:<?= $col ?>;"><?= $pct ?>%</td>
                    <td><span class="sp <?= $spc ?>"><?= ucfirst($ta['attempt_status']) ?></span></td>
                    <td style="color:var(--t3);font-size:11px;"><?= date('d M',strtotime($ta['submitted_at'])) ?></td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php endif; ?>
        </div>

        <!-- MESSAGES -->
        <div class="sc">
            <div class="sc-head">
                <i class="fas fa-pen"></i> Messages to <?= htmlspecialchars($firstName) ?>
                <?php if(!empty($sentMessages)): ?><span class="sc-badge"><?= count($sentMessages) ?></span><?php endif; ?>
            </div>
            <?php if(empty($sentMessages)): ?>
            <div class="empty-state">
                <div class="es-icon"><i class="fas fa-pen"></i></div>
                <h3>No messages sent yet</h3>
                <p>Send a message to keep <?= htmlspecialchars($firstName) ?> motivated!</p>
                <div style="margin-top:16px;">
                    <button class="btn-msg" style="width:auto;padding:9px 22px;font-size:13px;border-radius:50px;display:inline-flex;"
                            data-bs-toggle="modal" data-bs-target="#sendMsgModal"
                            data-student-id="<?= $selectedStudent['student_id'] ?>"
                            data-student-name="<?= htmlspecialchars($selectedStudent['full_name']) ?>">
                        <i class="fas fa-pen"></i> Send First Message
                    </button>
                </div>
            </div>
            <?php else: ?>
                <?php foreach($sentMessages as $msg):
                    $mc=$msgTypeColors[$msg['message_type']]??['#64748b','fa-comment'];
                ?>
                <div class="msg-item">
                    <div class="msg-ico" style="background:<?= $mc[0] ?>;"><i class="fas <?= $mc[1] ?>"></i></div>
                    <div class="msg-bw">
                        <div class="msg-ttl"><?= htmlspecialchars($msg['title']) ?></div>
                        <div class="msg-prev"><?= htmlspecialchars(substr($msg['body'],0,80)) ?>...</div>
                        <div class="msg-meta">
                            <span class="msg-type-badge" style="background:<?= $mc[0] ?>22;color:<?= $mc[0] ?>;"><?= ucfirst($msg['message_type']) ?></span>
                            <span class="msg-time"><?= tdiff($msg['sent_at']) ?></span>
                            <span class="msg-read <?= $msg['is_read']?'mr-y':'mr-n' ?>">
                                <?php if($msg['is_read']): ?><i class="fas fa-check-circle"></i> Read
                                <?php else: ?><i class="fas fa-clock"></i> Unread<?php endif; ?>
                            </span>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>

    <?php else: ?>
        <div class="select-ph">
            <span class="sp-icon"><i class="fas fa-arrow-right"></i></span>
            <h3>Select a student</h3>
            <p>Click any student from the list to view their full profile, progress, subject performance, trends &amp; messages.</p>
        </div>
    <?php endif; ?>
    </div>
</div>
<?php endif; ?>
</div>
</div>

<!-- MODAL -->
<div class="modal fade" id="sendMsgModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered" style="max-width:500px;">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title"><i class="fas fa-pen"></i> Send Message</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <form method="POST" action="send_message.php">
        <input type="hidden" name="student_id" id="modalStudentId" value="">
        <input type="hidden" name="message_type" id="modalMsgType" value="general">
        <div class="modal-body">
          <div style="background:#f0fdf4;border:1px solid #a7f3d0;border-radius:12px;padding:10px 16px;margin-bottom:16px;font-size:13px;color:var(--t2);display:flex;align-items:center;gap:8px;">
            <i class="fas fa-user" style="color:#10b981;"></i>
            To: <strong id="modalStudentName" style="color:var(--t1);"></strong>
          </div>
          <div class="mb-3">
            <label class="form-label">Message Type</label>
            <div class="type-badges">
              <div class="type-badge" data-val="progress"><i class="fas fa-chart-bar"></i> Progress</div>
              <div class="type-badge" data-val="announcement"><i class="fas fa-bullhorn"></i> Announce</div>
              <div class="type-badge" data-val="warning"><i class="fas fa-exclamation-circle"></i> Warning</div>
              <div class="type-badge" data-val="encouragement"><i class="fas fa-award"></i> Encourage</div>
              <div class="type-badge sel" data-val="general"><i class="fas fa-comment"></i> General</div>
            </div>
          </div>
          <div class="mb-3">
            <label class="form-label">Title <span style="color:#ef4444;">*</span></label>
            <input type="text" name="title" class="form-control" placeholder="e.g. Keep it up! Great improvement." maxlength="255" required>
          </div>
          <div class="mb-1">
            <label class="form-label">Message <span style="color:#ef4444;">*</span></label>
            <textarea name="body" class="form-control" rows="4" placeholder="Write your message..." maxlength="1000" required id="modalBodyInput"></textarea>
          </div>
          <div class="char-cnt"><span id="modalCharCount">0</span>/1000</div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-light" data-bs-dismiss="modal" style="border-radius:10px;font-size:.88rem;padding:9px 20px;">
            <i class="fas fa-times"></i> Cancel
          </button>
          <button type="submit" class="btn-send"><i class="fas fa-arrow-right"></i> Send Message</button>
        </div>
      </form>
    </div>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('.prog-fill').forEach(b => setTimeout(() => b.style.width = b.dataset.w + '%', 350));
    document.querySelectorAll('.subj-fill').forEach(b => setTimeout(() => b.style.width = b.dataset.w + '%', 500));
    document.querySelectorAll('.trend-bar').forEach(b => setTimeout(() => b.style.height = b.dataset.h + '%', 500));
    const modal = document.getElementById('sendMsgModal');
    if(modal){ modal.addEventListener('show.bs.modal', e => { const btn=e.relatedTarget; if(btn){ document.getElementById('modalStudentId').value=btn.dataset.studentId; document.getElementById('modalStudentName').textContent=btn.dataset.studentName; } }); }
    document.querySelectorAll('.type-badge').forEach(b => { b.addEventListener('click', () => { document.querySelectorAll('.type-badge').forEach(x=>x.classList.remove('sel')); b.classList.add('sel'); document.getElementById('modalMsgType').value=b.dataset.val; }); });
    const mb=document.getElementById('modalBodyInput'), mc=document.getElementById('modalCharCount');
    if(mb) mb.addEventListener('input', ()=>mc.textContent=mb.value.length);
    const se=document.getElementById('stuSearch');
    if(se) se.addEventListener('input', function(){ const q=this.value.toLowerCase(); document.querySelectorAll('.srow').forEach(r=>{ r.style.display=(r.dataset.name.includes(q)||r.dataset.branch.includes(q))?'':'none'; }); });
});
</script>
</body>
</html>