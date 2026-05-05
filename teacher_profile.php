<?php
session_start();
if (!isset($_SESSION['teacher_id']) || !isset($_SESSION['teacher_name'])) {
    header("Location: Teacher_login.php");
    exit;
}

$teacher_id   = $_SESSION['teacher_id'];
$teacher_name = $_SESSION['teacher_name'];

include "../config.php";

$success = '';
$error   = '';

function calcCompletion($t) {
    $fields = [
        'display_name'              => 10,
        'bio'                       => 15,
        'education_qualification'   => 10,
        'degree_certifications'     => 10,
        'subject_expertise'         => 15,
        'teaching_experience_years' => 10,
        'languages_known'           => 10,
        'specialization_tags'       => 10,
        'profile_picture'           => 10,
    ];
    $total = 0;
    foreach ($fields as $f => $w) {
        if (!empty($t[$f])) $total += $w;
    }
    return min(100, $total);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if ($_POST['action'] === 'update_profile') {
        $display_name              = trim($_POST['display_name'] ?? '');
        $bio                       = trim($_POST['bio'] ?? '');
        $education_qualification   = trim($_POST['education_qualification'] ?? '');
        $degree_certifications     = trim($_POST['degree_certifications'] ?? '');
        $subject_expertise         = trim($_POST['subject_expertise'] ?? '');
        $teaching_experience_years = (int)($_POST['teaching_experience_years'] ?? 0);
        $currently_teaching_at     = trim($_POST['currently_teaching_at'] ?? '');
        $languages_known           = trim($_POST['languages_known'] ?? '');
        $contact_preference        = trim($_POST['contact_preference'] ?? '');
        $specialization_tags       = trim($_POST['specialization_tags'] ?? '');
        $department                = trim($_POST['department'] ?? '');

        $stmp = $conn->prepare("SELECT * FROM teachers WHERE teacher_id = ?");
        $stmp->bind_param("i", $teacher_id);
        $stmp->execute();
        $cur = $stmp->get_result()->fetch_assoc();

        $updated = array_merge($cur, [
            'display_name'              => $display_name,
            'bio'                       => $bio,
            'education_qualification'   => $education_qualification,
            'degree_certifications'     => $degree_certifications,
            'subject_expertise'         => $subject_expertise,
            'teaching_experience_years' => $teaching_experience_years ?: null,
            'languages_known'           => $languages_known,
            'specialization_tags'       => $specialization_tags,
        ]);
        $profile_completion = calcCompletion($updated);

        $stmt2 = $conn->prepare("UPDATE teachers SET display_name=?,bio=?,education_qualification=?,degree_certifications=?,subject_expertise=?,teaching_experience_years=?,currently_teaching_at=?,languages_known=?,contact_preference=?,specialization_tags=?,department=?,profile_completion=? WHERE teacher_id=?");
        $exp_years = $teaching_experience_years > 0 ? $teaching_experience_years : null;
        $stmt2->bind_param("sssssssssssii",
            $display_name,$bio,$education_qualification,$degree_certifications,
            $subject_expertise,$exp_years,$currently_teaching_at,
            $languages_known,$contact_preference,$specialization_tags,$department,
            $profile_completion,$teacher_id
        );
        if ($stmt2->execute()) {
            $_SESSION['teacher_name'] = $display_name ?: $teacher_name;
            $_SESSION['profile_completion'] = $profile_completion;
            $success = 'Profile updated! Completion: '.$profile_completion.'%';
        } else {
            $error = 'Failed to update profile.';
        }
    }

    if ($_POST['action'] === 'change_password') {
        $current_pw = $_POST['current_password'];
        $new_pw     = trim($_POST['new_password']);
        $confirm_pw = trim($_POST['confirm_password']);

        $stmt = $conn->prepare("SELECT password FROM teachers WHERE teacher_id = ?");
        $stmt->bind_param("i", $teacher_id);
        $stmt->execute();
        $row    = $stmt->get_result()->fetch_assoc();
        $stored = $row['password'];
        $pw_ok  = ($current_pw === $stored) || password_verify($current_pw, $stored);

        if (!$pw_ok)                     $error = 'Current password is incorrect.';
        elseif (strlen($new_pw) < 6)     $error = 'New password must be at least 6 characters.';
        elseif ($new_pw !== $confirm_pw) $error = 'Passwords do not match.';
        else {
            $hashed = password_hash($new_pw, PASSWORD_DEFAULT);
            $stmt2  = $conn->prepare("UPDATE teachers SET password=? WHERE teacher_id=?");
            $stmt2->bind_param("si", $hashed, $teacher_id);
            $success = $stmt2->execute() ? 'Password changed successfully!' : 'Failed to change password.';
        }
    }
}

// Fetch teacher
$stmt = $conn->prepare("SELECT * FROM teachers WHERE teacher_id = ?");
$stmt->bind_param("i", $teacher_id);
$stmt->execute();
$teacher = $stmt->get_result()->fetch_assoc();
$profileCompletion = (int)($teacher['profile_completion'] ?? 0);

// Stats
$stmt = $conn->prepare("
    SELECT
      (SELECT COUNT(*) FROM materials WHERE teacher_id=?)                         AS total_materials,
      (SELECT COUNT(*) FROM materials WHERE teacher_id=? AND status='approved')   AS approved_materials,
      (SELECT COUNT(*) FROM materials WHERE teacher_id=? AND status='pending')    AS pending_materials,
      (SELECT COUNT(*) FROM materials WHERE teacher_id=? AND status='rejected')   AS rejected_materials,
      (SELECT COUNT(*) FROM lectures  WHERE teacher_id=?)                         AS total_lectures,
      (SELECT COUNT(*) FROM lectures  WHERE teacher_id=? AND status='approved')   AS approved_lectures,
      (SELECT COUNT(*) FROM lectures  WHERE teacher_id=? AND status='pending')    AS pending_lectures,
      (SELECT COUNT(*) FROM tests     WHERE teacher_id=?)                         AS total_tests,
      (SELECT COUNT(*) FROM tests     WHERE teacher_id=? AND status='active')     AS active_tests,
      (SELECT COUNT(*) FROM test_attempts ta JOIN tests t ON ta.test_id=t.test_id WHERE t.teacher_id=?) AS total_attempts,
      (SELECT COALESCE(AVG(ta.percentage),0) FROM test_attempts ta JOIN tests t ON ta.test_id=t.test_id WHERE t.teacher_id=? AND ta.attempt_status IN ('checked','finalized')) AS avg_score
");
$stmt->bind_param("iiiiiiiiiii",
    $teacher_id,$teacher_id,$teacher_id,$teacher_id,
    $teacher_id,$teacher_id,$teacher_id,$teacher_id,
    $teacher_id,$teacher_id,$teacher_id
);
$stmt->execute();
$stats = $stmt->get_result()->fetch_assoc();

$stmt2 = $conn->prepare("SELECT COUNT(DISTINCT ta.student_id) as u FROM test_attempts ta JOIN tests t ON ta.test_id=t.test_id WHERE t.teacher_id=?");
$stmt2->bind_param("i", $teacher_id);
$stmt2->execute();
$unique_students = (int)$stmt2->get_result()->fetch_assoc()['u'];

// Pending papers
$stmtP = $conn->prepare("SELECT ta.attempt_id,ta.student_id,t.title,t.test_id,s.full_name AS student_name,ta.submitted_at FROM test_attempts ta JOIN tests t ON ta.test_id=t.test_id JOIN students s ON ta.student_id=s.student_id WHERE t.teacher_id=? AND ta.attempt_status='submitted' AND t.test_type IN ('theory','mixed') ORDER BY ta.submitted_at ASC LIMIT 5");
$stmtP->bind_param("i", $teacher_id);
$stmtP->execute();
$pending_papers = $stmtP->get_result()->fetch_all(MYSQLI_ASSOC);
$pending_count  = count($pending_papers);

// Upcoming deadlines
$stmtD = $conn->prepare("SELECT t.test_id,t.title,t.available_till,sm.subject_name,COUNT(ta.attempt_id) AS attempts_so_far FROM tests t JOIN subjects_master sm ON t.subject_id=sm.subject_id LEFT JOIN test_attempts ta ON ta.test_id=t.test_id WHERE t.teacher_id=? AND t.status='active' AND t.available_till BETWEEN NOW() AND DATE_ADD(NOW(),INTERVAL 7 DAY) GROUP BY t.test_id ORDER BY t.available_till ASC");
$stmtD->bind_param("i", $teacher_id);
$stmtD->execute();
$upcoming_deadlines = $stmtD->get_result()->fetch_all(MYSQLI_ASSOC);

// Subject coverage
$stmtSC = $conn->prepare("SELECT sm.subject_id,sm.subject_name,sm.subject_code,(SELECT COUNT(*) FROM materials WHERE teacher_id=? AND subject_id=sm.subject_id AND status='approved') AS mat_count,(SELECT COUNT(*) FROM lectures WHERE teacher_id=? AND subject_id=sm.subject_id AND status='approved') AS lec_count,(SELECT COUNT(*) FROM tests WHERE teacher_id=? AND subject_id=sm.subject_id) AS test_count FROM subjects_master sm WHERE sm.subject_id IN (SELECT DISTINCT subject_id FROM materials WHERE teacher_id=? UNION SELECT DISTINCT subject_id FROM lectures WHERE teacher_id=? UNION SELECT DISTINCT subject_id FROM tests WHERE teacher_id=?) ORDER BY (mat_count+lec_count+test_count) DESC LIMIT 8");
$stmtSC->bind_param("iiiiii",$teacher_id,$teacher_id,$teacher_id,$teacher_id,$teacher_id,$teacher_id);
$stmtSC->execute();
$subject_coverage = $stmtSC->get_result()->fetch_all(MYSQLI_ASSOC);

// Best/worst test
$stmtB = $conn->prepare("SELECT t.title,COALESCE(AVG(ta.percentage),0) AS avg_pct,COUNT(ta.attempt_id) AS cnt FROM tests t LEFT JOIN test_attempts ta ON ta.test_id=t.test_id AND ta.attempt_status IN ('checked','finalized') WHERE t.teacher_id=? GROUP BY t.test_id HAVING cnt>0 ORDER BY avg_pct DESC LIMIT 1");
$stmtB->bind_param("i",$teacher_id); $stmtB->execute();
$best_test = $stmtB->get_result()->fetch_assoc();

$stmtW = $conn->prepare("SELECT t.title,COALESCE(AVG(ta.percentage),0) AS avg_pct,COUNT(ta.attempt_id) AS cnt FROM tests t LEFT JOIN test_attempts ta ON ta.test_id=t.test_id AND ta.attempt_status IN ('checked','finalized') WHERE t.teacher_id=? GROUP BY t.test_id HAVING cnt>0 ORDER BY avg_pct ASC LIMIT 1");
$stmtW->bind_param("i",$teacher_id); $stmtW->execute();
$worst_test = $stmtW->get_result()->fetch_assoc();

// Upload activity
$stmtU = $conn->prepare("SELECT DATE_FORMAT(created_at,'%Y-%m') AS month,COUNT(*) AS uploads FROM (SELECT created_at FROM materials WHERE teacher_id=? UNION ALL SELECT created_at FROM lectures WHERE teacher_id=?) c WHERE created_at>=DATE_SUB(NOW(),INTERVAL 6 MONTH) GROUP BY month ORDER BY month");
$stmtU->bind_param("ii",$teacher_id,$teacher_id); $stmtU->execute();
$upload_raw = $stmtU->get_result()->fetch_all(MYSQLI_ASSOC);
$upload_activity=[];
for($i=5;$i>=0;$i--){
    $m=date('Y-m',strtotime("-$i months")); $found=false;
    foreach($upload_raw as $r){if($r['month']===$m){$upload_activity[]=['month'=>date('M',strtotime($m.'-01')),'uploads'=>(int)$r['uploads']];$found=true;break;}}
    if(!$found)$upload_activity[]=['month'=>date('M',strtotime($m.'-01')),'uploads'=>0];
}

// Score distribution
$stmtSD = $conn->prepare("SELECT SUM(CASE WHEN ta.percentage>=90 THEN 1 ELSE 0 END) AS excellent,SUM(CASE WHEN ta.percentage>=70 AND ta.percentage<90 THEN 1 ELSE 0 END) AS good,SUM(CASE WHEN ta.percentage>=50 AND ta.percentage<70 THEN 1 ELSE 0 END) AS average,SUM(CASE WHEN ta.percentage<50 THEN 1 ELSE 0 END) AS poor FROM test_attempts ta JOIN tests t ON ta.test_id=t.test_id WHERE t.teacher_id=? AND ta.attempt_status IN ('checked','finalized')");
$stmtSD->bind_param("i",$teacher_id); $stmtSD->execute();
$score_dist = $stmtSD->get_result()->fetch_assoc();

// Recent tests
$stmtRT = $conn->prepare("SELECT t.title,t.test_id,t.test_type,t.status,COUNT(ta.attempt_id) AS attempts,COALESCE(AVG(ta.percentage),0) AS avg_pct FROM tests t LEFT JOIN test_attempts ta ON ta.test_id=t.test_id AND ta.attempt_status IN ('checked','finalized') WHERE t.teacher_id=? GROUP BY t.test_id ORDER BY t.created_at DESC LIMIT 5");
$stmtRT->bind_param("i",$teacher_id); $stmtRT->execute();
$recent_tests = $stmtRT->get_result()->fetch_all(MYSQLI_ASSOC);

// Badges
$badges=[];
if($stats['total_materials']>=1)  $badges[]=['icon'=>'📄','label'=>'First Upload','desc'=>'Uploaded first material'];
if($stats['total_materials']>=10) $badges[]=['icon'=>'📚','label'=>'Content Creator','desc'=>'10+ materials uploaded'];
if($stats['total_lectures']>=5)   $badges[]=['icon'=>'🎬','label'=>'Lecture Pro','desc'=>'5+ lectures uploaded'];
if($stats['total_tests']>=5)      $badges[]=['icon'=>'📝','label'=>'Test Master','desc'=>'5+ tests created'];
if($stats['total_attempts']>=1)   $badges[]=['icon'=>'⭐','label'=>'First Attempt','desc'=>'Student attempted your test'];
if($stats['total_attempts']>=50)  $badges[]=['icon'=>'🏆','label'=>'Top Educator','desc'=>'50+ student attempts'];
if($unique_students>=10)          $badges[]=['icon'=>'👥','label'=>'Community Builder','desc'=>'10+ unique students reached'];
if($profileCompletion===100)      $badges[]=['icon'=>'✅','label'=>'Profile Complete','desc'=>'100% profile filled'];

$words=$teacher['full_name']?explode(' ',trim($teacher['full_name'])):['T'];
$initials=strtoupper(substr(implode('',array_map(fn($w)=>$w[0],$words)),0,2));
$approval_rate=$stats['total_materials']>0?round(($stats['approved_materials']/$stats['total_materials'])*100):0;

$completionFields = [
    ['field'=>'display_name',             'label'=>'Display Name',     'weight'=>10],
    ['field'=>'bio',                      'label'=>'Short Bio',         'weight'=>15],
    ['field'=>'education_qualification',  'label'=>'Education',         'weight'=>10],
    ['field'=>'degree_certifications',    'label'=>'Degree/Certs',      'weight'=>10],
    ['field'=>'subject_expertise',        'label'=>'Subject Expertise', 'weight'=>15],
    ['field'=>'teaching_experience_years','label'=>'Experience',        'weight'=>10],
    ['field'=>'languages_known',          'label'=>'Languages',         'weight'=>10],
    ['field'=>'specialization_tags',      'label'=>'Tags',              'weight'=>10],
    ['field'=>'profile_picture',          'label'=>'Profile Photo',     'weight'=>10],
];

$missingFields = [];
foreach ($completionFields as $cf) {
    if (empty($teacher[$cf['field']])) $missingFields[] = $cf['label'];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>My Profile | PolyTeach</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&family=Poppins:wght@400;600;700;800&display=swap" rel="stylesheet">
<style>
:root {
    --primary-gradient: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
    --primary-solid:    #667eea;
    --secondary:        #764ba2;
    --bg:               #f8fafc;
    --card-bg:          rgba(255,255,255,0.97);
    --text:             #1e293b;
    --muted:            #64748b;
    --success:          #10b981;
    --danger:           #ef4444;
    --warning:          #f59e0b;
    --shadow:           0 4px 24px rgba(102,126,234,0.10);
    --radius:           20px;
}
*,*::before,*::after { box-sizing: border-box; margin: 0; padding: 0; }
html,body { overflow-x: hidden; max-width: 100%; }
body { font-family: 'Inter', sans-serif; background: linear-gradient(135deg, var(--bg) 0%, #e8eaf6 100%); color: var(--text); font-size: 14px; min-height: 100vh; }

/* ── ALERTS ── */
.alert-c { padding: 13px 18px; border-radius: 14px; font-weight: 600; font-size: .88rem; display: flex; align-items: center; gap: 10px; margin-bottom: 18px; animation: slideIn .35s ease; }
@keyframes slideIn { from { opacity:0; transform:translateY(-10px); } to { opacity:1; transform:translateY(0); } }
.alert-success { background: rgba(16,185,129,.1); border: 2px solid rgba(16,185,129,.35); color: #064e3b; }
.alert-error   { background: rgba(239,68,68,.1);  border: 2px solid rgba(239,68,68,.35);  color: #7f1d1d; }

/* ── PAGE HEADER ── */
.page-header {
    background: var(--primary-gradient);
    color: white; padding: 2rem; border-radius: 24px;
    margin-bottom: 1.5rem;
    box-shadow: 0 20px 25px -5px rgba(0,0,0,0.1), 0 10px 10px -5px rgba(0,0,0,0.04);
    position: relative; overflow: hidden;
}
.page-header::before {
    content: ''; position: absolute; top: 0; left: 0; right: 0; height: 4px;
    background: linear-gradient(90deg, transparent, rgba(255,255,255,0.5), transparent);
    animation: shimmer 3s infinite;
}
@keyframes shimmer { 0% { transform: translateX(-100%); } 100% { transform: translateX(100%); } }
.ph-title { font-size: 1.4rem; font-weight: 800; color: white; margin-bottom: 3px; font-family: 'Poppins', sans-serif; position: relative; z-index: 1; }
.ph-sub   { font-size: 13px; color: rgba(255,255,255,0.7); position: relative; z-index: 1; }
.nav-btn  { background: rgba(255,255,255,0.2); backdrop-filter: blur(10px); border: 1px solid rgba(255,255,255,0.3); color: white; padding: 12px 24px; border-radius: 50px; text-decoration: none; font-weight: 600; font-size: .9rem; display: inline-flex; align-items: center; gap: 8px; transition: all 0.3s cubic-bezier(0.4,0,0.2,1); position: relative; z-index: 1; }
.nav-btn:hover { background: rgba(255,255,255,0.9); color: var(--primary-solid); transform: translateY(-2px); box-shadow: 0 10px 20px rgba(0,0,0,0.2); }

/* ── COMPLETION BANNER ── */
.completion-banner { background: var(--primary-gradient); border-radius: var(--radius); padding: 20px 24px; margin-bottom: 20px; display: flex; align-items: center; gap: 20px; flex-wrap: wrap; box-shadow: var(--shadow); position: relative; overflow: hidden; }
.completion-banner::before { content: ''; position: absolute; width: 240px; height: 240px; background: rgba(255,255,255,0.05); border-radius: 50%; top: -100px; right: -50px; }
.cp-wrap { position: relative; width: 84px; height: 84px; flex-shrink: 0; z-index: 1; }
.cp-wrap svg { transform: rotate(-90deg); width: 84px; height: 84px; }
.cp-bg   { fill: none; stroke: rgba(255,255,255,0.2); stroke-width: 7; }
.cp-fill { fill: none; stroke: white; stroke-width: 7; stroke-linecap: round; stroke-dasharray: 220; transition: stroke-dashoffset 1.2s cubic-bezier(0.4,0,0.2,1); }
.cp-text { position: absolute; top: 50%; left: 50%; transform: translate(-50%,-50%); text-align: center; }
.cp-pct  { font-size: 16px; font-weight: 800; color: white; line-height: 1; }
.cp-lbl  { font-size: 9px; color: rgba(255,255,255,0.7); }
.cb-info { flex: 1; min-width: 0; z-index: 1; }
.cb-info h3 { font-size: 14px; font-weight: 700; color: white; margin-bottom: 4px; }
.cb-info p  { font-size: 11px; color: rgba(255,255,255,0.7); margin: 0 0 8px; }
.missing-chips { display: flex; flex-wrap: wrap; gap: 5px; }
.mc { background: rgba(255,255,255,0.15); color: white; font-size: 10px; font-weight: 600; padding: 3px 9px; border-radius: 20px; border: 1px solid rgba(255,255,255,0.25); }
.cb-btn { background: rgba(255,255,255,0.2); border: 1px solid rgba(255,255,255,0.35); color: white; padding: 9px 18px; border-radius: 50px; font-size: 12px; font-weight: 600; cursor: pointer; transition: all 0.2s; display: inline-flex; align-items: center; gap: 6px; flex-shrink: 0; z-index: 1; position: relative; white-space: nowrap; font-family: 'Inter', sans-serif; }
.cb-btn:hover { background: rgba(255,255,255,0.9); color: var(--primary-solid); }

/* ── BASE CARD ── */
.dc { background: var(--card-bg); border-radius: 24px; border: 1px solid rgba(255,255,255,0.2); box-shadow: var(--shadow); padding: 2rem; margin-bottom: 1.5rem; transition: all 0.4s cubic-bezier(0.4,0,0.2,1); backdrop-filter: blur(20px); }
.dc:hover { box-shadow: 0 25px 50px -12px rgba(0,0,0,0.25); transform: translateY(-4px); }
.section-title { font-size: 1.3rem; font-weight: 700; color: var(--text); margin-bottom: 1.5rem; display: flex; align-items: center; gap: 0.75rem; padding-bottom: 12px; border-bottom: 2px solid rgba(102,126,234,0.1); font-family: 'Poppins', sans-serif; }
.section-title i { color: var(--primary-solid); font-size: 1.4rem; }

/* ── PROFILE HERO ── */
.profile-hero { display: flex; align-items: flex-start; gap: 20px; }
.profile-avatar { width: 100px; height: 100px; flex-shrink: 0; background: var(--primary-gradient); border-radius: 50%; display: flex; align-items: center; justify-content: center; color: white; font-size: 2.2rem; font-weight: 700; box-shadow: 0 8px 24px rgba(102,126,234,0.4); position: relative; }
.profile-avatar img { width: 100px; height: 100px; border-radius: 50%; object-fit: cover; }
.profile-avatar::after { content: ''; position: absolute; inset: -4px; background: var(--primary-gradient); border-radius: 50%; z-index: -1; opacity: 0.25; filter: blur(10px); }
.profile-name    { font-size: 20px; font-weight: 800; color: var(--text); margin-bottom: 4px; font-family: 'Poppins', sans-serif; }
.profile-display { font-size: 12px; color: var(--muted); margin-bottom: 8px; }
.profile-meta    { display: flex; gap: 12px; flex-wrap: wrap; margin-bottom: 10px; }
.pm-item { display: flex; align-items: center; gap: 5px; color: var(--muted); font-size: 12px; }
.pm-item i { color: var(--primary-solid); font-size: 11px; }
.active-dot { width: 8px; height: 8px; border-radius: 50%; background: var(--success); display: inline-block; margin-right: 4px; box-shadow: 0 0 6px var(--success); }
.edit-profile-btn { background: var(--primary-gradient); color: white; border: none; padding: 9px 20px; border-radius: 50px; font-weight: 600; font-size: .82rem; cursor: pointer; transition: all 0.3s; display: inline-flex; align-items: center; gap: 7px; font-family: 'Inter', sans-serif; }
.edit-profile-btn:hover { transform: translateY(-2px); box-shadow: 0 8px 20px rgba(102,126,234,0.4); }

/* ── MINI STATS ── */
.mini-stats { display: grid; grid-template-columns: repeat(6, 1fr); gap: 14px; margin-bottom: 20px; }
.ms-box { background: rgba(102,126,234,0.06); border-radius: 14px; padding: 14px 10px; text-align: center; border: 1px solid rgba(102,126,234,0.1); transition: all 0.25s; }
.ms-box:hover { background: rgba(102,126,234,0.12); transform: translateY(-2px); }
.ms-box i { color: var(--primary-solid); font-size: 16px; margin-bottom: 6px; display: block; }
.ms-val { font-size: 18px; font-weight: 800; color: var(--primary-solid); }
.ms-lbl { font-size: 10px; color: var(--muted); font-weight: 500; }

/* ── STATS GRID ── */
.stats-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: 14px; }
.stat-box { background: linear-gradient(135deg, rgba(102,126,234,0.08), rgba(118,75,162,0.05)); border-radius: 16px; padding: 16px; text-align: center; border: 2px solid transparent; transition: all 0.3s; }
.stat-box:hover { border-color: var(--primary-solid); transform: translateY(-4px); box-shadow: 0 8px 24px rgba(102,126,234,0.15); }
.sb-icon { width: 48px; height: 48px; margin: 0 auto 10px; background: var(--primary-gradient); border-radius: 50%; display: flex; align-items: center; justify-content: center; color: white; font-size: 17px; }
.sb-val  { font-size: 20px; font-weight: 800; color: var(--primary-solid); margin-bottom: 4px; font-family: 'Poppins', sans-serif; }
.sb-lbl  { color: var(--muted); font-size: 11px; font-weight: 500; }
.sb-sub  { font-size: 10px; margin-top: 3px; }

/* ── RING ── */
.ring-wrap { display: flex; align-items: center; gap: 18px; flex-wrap: wrap; }
.ring-outer { position: relative; width: 88px; height: 88px; flex-shrink: 0; }
.ring-outer svg { transform: rotate(-90deg); }
.ring-bg   { fill: none; stroke: rgba(102,126,234,0.12); stroke-width: 9; }
.ring-fill { fill: none; stroke: url(#gaugeGrad); stroke-width: 9; stroke-linecap: round; transition: stroke-dashoffset .8s ease; }
.ring-center { position: absolute; inset: 0; display: flex; flex-direction: column; align-items: center; justify-content: center; }
.ring-pct { font-size: 1.1rem; font-weight: 800; color: var(--primary-solid); }
.ring-sub { font-size: .6rem; color: var(--muted); }
.appr-grid { flex: 1; display: grid; grid-template-columns: 1fr 1fr; gap: .6rem; }
.appr-cell { padding: .65rem .9rem; border-radius: 12px; }
.appr-cell .n { font-size: 1.3rem; font-weight: 800; }
.appr-cell .l { font-size: .72rem; font-weight: 600; color: var(--muted); }

/* ── CHART ── */
.chart-wrap { height: 200px; background: rgba(102,126,234,0.03); border-radius: 14px; padding: 10px; }

/* ── PENDING PAPERS ── */
.paper-item { display: flex; align-items: center; gap: 12px; padding: 10px 14px; background: rgba(245,158,11,.06); border: 1.5px solid rgba(245,158,11,.25); border-radius: 14px; margin-bottom: 8px; transition: all .25s; min-width: 0; }
.paper-item:hover { background: rgba(245,158,11,.12); transform: translateX(3px); }
.paper-ico { width: 36px; height: 36px; border-radius: 10px; background: rgba(245,158,11,.15); color: var(--warning); display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
.paper-title   { font-weight: 700; font-size: .86rem; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.paper-student { font-size: .76rem; color: var(--muted); margin-top: 2px; }
.btn-grade { background: var(--primary-gradient); color: white; border: none; padding: 7px 14px; border-radius: 8px; font-size: .78rem; font-weight: 700; text-decoration: none; display: inline-flex; align-items: center; gap: 5px; transition: all .25s; cursor: pointer; flex-shrink: 0; font-family: 'Inter', sans-serif; }
.btn-grade:hover { transform: translateY(-2px); box-shadow: 0 5px 16px rgba(102,126,234,.3); color: white; }

/* ── DEADLINES ── */
.deadline-item { display: flex; align-items: center; gap: 12px; padding: 10px 14px; background: rgba(239,68,68,.05); border: 1.5px solid rgba(239,68,68,.2); border-radius: 14px; margin-bottom: 8px; transition: all .25s; }
.deadline-item:hover { background: rgba(239,68,68,.1); }
.dl-clock { width: 46px; height: 46px; border-radius: 11px; background: linear-gradient(135deg,#ef4444,#dc2626); display: flex; flex-direction: column; align-items: center; justify-content: center; color: white; flex-shrink: 0; }
.dl-clock .days { font-size: 1.1rem; font-weight: 800; line-height: 1; }
.dl-clock .dlbl { font-size: .55rem; font-weight: 700; opacity: .85; text-transform: uppercase; }

/* ── COVERAGE ── */
.coverage-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(240px, 1fr)); gap: 10px; }
.cov-card { padding: 12px 14px; background: rgba(102,126,234,.04); border: 2px solid transparent; border-radius: 14px; transition: all .25s; }
.cov-card:hover { border-color: var(--primary-solid); background: rgba(102,126,234,.08); }
.cov-name { font-weight: 700; font-size: .86rem; color: var(--text); margin-bottom: 2px; }
.cov-code { font-size: .72rem; color: var(--muted); margin-bottom: 8px; }
.cov-pills { display: flex; gap: .4rem; flex-wrap: wrap; }
.cpill   { padding: 2px 9px; border-radius: 20px; font-size: .7rem; font-weight: 700; }
.cpill-m { background: rgba(59,130,246,.12); color: #2563eb; }
.cpill-l { background: rgba(16,185,129,.12); color: #059669; }
.cpill-t { background: rgba(139,92,246,.12); color: #7c3aed; }

/* ── BADGES ── */
.badges-grid { display: flex; flex-wrap: wrap; gap: 10px; }
.badge-card { display: flex; align-items: center; gap: 10px; padding: .8rem 1rem; background: linear-gradient(135deg,rgba(102,126,234,.07),rgba(118,75,162,.04)); border: 2px solid rgba(102,126,234,.15); border-radius: 14px; transition: all .25s; flex: 1; min-width: 160px; }
.badge-card:hover { border-color: var(--primary-solid); transform: translateY(-3px); box-shadow: 0 8px 20px rgba(102,126,234,.15); }
.badge-emoji { font-size: 1.6rem; line-height: 1; }
.badge-name  { font-weight: 700; font-size: .84rem; }
.badge-desc  { font-size: .72rem; color: var(--muted); }

/* ── RECENT TESTS ── */
.test-row { display: flex; align-items: center; gap: 10px; padding: 11px 14px; background: rgba(102,126,234,.04); border: 1.5px solid rgba(102,126,234,.1); border-radius: 14px; margin-bottom: 8px; transition: all .25s; min-width: 0; overflow: hidden; }
.test-row:hover { background: rgba(102,126,234,.1); border-color: rgba(102,126,234,.28); }
.test-type-badge { padding: 2px 9px; border-radius: 6px; font-size: .69rem; font-weight: 800; text-transform: uppercase; flex-shrink: 0; white-space: nowrap; }
.tbadge-mcq    { background: rgba(59,130,246,.14); color: #1d4ed8; }
.tbadge-theory { background: rgba(139,92,246,.14); color: #6d28d9; }
.tbadge-mixed  { background: rgba(245,158,11,.14); color: #b45309; }
.test-row-title { flex: 1; font-weight: 600; font-size: .86rem; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; min-width: 0; }
.status-dot { width: 8px; height: 8px; border-radius: 50%; flex-shrink: 0; }
.t-stat     { text-align: right; flex-shrink: 0; }
.t-stat .v  { font-weight: 700; font-size: .88rem; }
.t-stat .l  { font-size: .7rem; color: var(--muted); }

/* ── DIST ── */
.dist-row  { display: flex; align-items: center; gap: 12px; margin-bottom: 10px; }
.dist-lbl  { font-size: .76rem; font-weight: 600; color: var(--muted); width: 120px; flex-shrink: 0; }
.dist-track { flex: 1; height: 7px; background: rgba(102,126,234,.1); border-radius: 4px; overflow: hidden; }
.dist-fill { height: 100%; border-radius: 4px; transition: width 1.2s ease; }
.dist-cnt  { font-size: .76rem; font-weight: 700; color: var(--muted); width: 22px; text-align: right; flex-shrink: 0; }

/* ── INSIGHT ── */
.insight-card { display: flex; align-items: center; gap: 12px; padding: 12px 14px; border-radius: 14px; border: 1.5px solid transparent; margin-bottom: 10px; transition: all .25s; }
.insight-card:hover { transform: translateX(4px); }
.insight-best  { background: rgba(16,185,129,.07); border-color: rgba(16,185,129,.25); }
.insight-worst { background: rgba(239,68,68,.07);  border-color: rgba(239,68,68,.25); }
.i-ico { width: 40px; height: 40px; border-radius: 11px; display: flex; align-items: center; justify-content: center; color: white; font-size: 15px; flex-shrink: 0; }
.ico-g { background: linear-gradient(135deg,#10b981,#059669); }
.ico-r { background: linear-gradient(135deg,#ef4444,#dc2626); }
.i-title { font-weight: 700; font-size: .72rem; color: var(--muted); text-transform: uppercase; letter-spacing: .03em; margin-bottom: 2px; }
.i-val   { font-weight: 700; font-size: .88rem; }
.i-sub   { font-size: .72rem; color: var(--muted); }

/* ── COMPLETION FIELDS ── */
.cc-fields { display: grid; grid-template-columns: repeat(auto-fill, minmax(160px, 1fr)); gap: 7px; }
.cf-item   { display: flex; align-items: center; gap: 7px; font-size: 11px; font-weight: 500; padding: 6px 10px; border-radius: 9px; }
.cf-done   { background: rgba(16,185,129,.1); color: #065f46; }
.cf-miss   { background: rgba(245,158,11,.1); color: #92400e; }

/* ── FORMS ── */
.form-grid   { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; margin-bottom: 14px; }
.form-grid-1 { display: grid; grid-template-columns: 1fr; gap: 14px; margin-bottom: 14px; }
.fg { display: flex; flex-direction: column; gap: .4rem; }
.fg label { font-weight: 600; font-size: .84rem; color: var(--text); }
.fg label span { color: var(--danger); }
.f-input { padding: 11px 15px; border: 2px solid rgba(102,126,234,0.2); border-radius: 12px; font-size: .86rem; color: var(--text); background: rgba(255,255,255,0.8); transition: all .25s; outline: none; width: 100%; font-family: 'Inter', sans-serif; }
.f-input:focus { border-color: var(--primary-solid); box-shadow: 0 0 0 4px rgba(102,126,234,.1); background: white; }
.f-input:disabled { background: #f1f5f9; color: var(--muted); cursor: not-allowed; }
.f-textarea { resize: vertical; min-height: 88px; }
.f-hint      { font-size: .72rem; color: var(--muted); margin-top: 2px; line-height: 1.4; }
.f-hint-info { font-size: .72rem; color: var(--primary-solid); margin-top: 2px; font-weight: 500; }

/* ── BUTTONS ── */
.btn-save { background: var(--primary-gradient); color: white; border: none; padding: 12px 28px; border-radius: 50px; font-weight: 700; font-size: .88rem; cursor: pointer; transition: all .25s; display: inline-flex; align-items: center; gap: 8px; box-shadow: 0 5px 18px rgba(102,126,234,.28); font-family: 'Inter', sans-serif; }
.btn-save:hover { transform: translateY(-3px); box-shadow: 0 10px 28px rgba(102,126,234,.4); }

/* ── PW ── */
.pw-wrap { position: relative; }
.pw-eye  { position: absolute; right: 12px; top: 50%; transform: translateY(-50%); background: none; border: none; cursor: pointer; color: var(--muted); padding: 0; }
.pw-eye:hover { color: var(--primary-solid); }
.pw-bar-wrap { height: 4px; border-radius: 4px; background: rgba(102,126,234,.1); overflow: hidden; margin-top: 5px; }
.pw-bar { height: 100%; border-radius: 4px; width: 0; transition: all .4s; }
.pw-bar.weak   { background: var(--danger);  width: 33%; }
.pw-bar.medium { background: var(--warning); width: 66%; }
.pw-bar.strong { background: var(--success); width: 100%; }
.pw-lbl        { font-size: .72rem; font-weight: 700; margin-top: 3px; }
.pw-lbl.weak   { color: var(--danger);  }
.pw-lbl.medium { color: var(--warning); }
.pw-lbl.strong { color: var(--success); }
.match-hint { font-size: .72rem; font-weight: 600; margin-top: 3px; }

/* ── ACCOUNT INFO ── */
.info-grid  { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
.info-item  { padding: 12px 16px; background: rgba(102,126,234,.05); border-radius: 12px; border: 1.5px solid rgba(102,126,234,.1); }
.info-label { font-size: .7rem; font-weight: 700; color: var(--muted); text-transform: uppercase; letter-spacing: .04em; margin-bottom: 4px; }
.info-value { font-size: .9rem; font-weight: 600; color: var(--text); word-break: break-word; }

/* ── GOOGLE CARD ── */
.google-card { background: rgba(102,126,234,.04); border: 1.5px solid rgba(102,126,234,.15); border-radius: 14px; padding: 16px 20px; display: flex; align-items: center; gap: 12px; }

/* ══ RESPONSIVE ══ */
@media (max-width: 768px) {
    .form-grid   { grid-template-columns: 1fr; }
    .info-grid   { grid-template-columns: 1fr; }
    .mini-stats  { grid-template-columns: repeat(3, 1fr); }
    .profile-hero { gap: 14px; }
    .profile-name { font-size: 17px; }
    .completion-banner { flex-direction: column; align-items: flex-start; gap: 14px; }
    .coverage-grid { grid-template-columns: 1fr 1fr; }
    .badge-card { min-width: 140px; }
    .t-stat:last-of-type { display: none; }
}
@media (max-width: 480px) {
    .mini-stats  { grid-template-columns: repeat(3, 1fr); gap: 8px; }
    .ms-val      { font-size: 16px; }
    .stats-grid  { grid-template-columns: repeat(2, 1fr); }
    .coverage-grid { grid-template-columns: 1fr; }
    .dc          { padding: 16px 14px; }
    .cc-fields   { grid-template-columns: 1fr; }
    .profile-hero { flex-direction: column; align-items: center; text-align: center; }
    .profile-meta { justify-content: center; }
}
</style>
</head>
<body>

<div class="container-fluid px-4 py-4">

    <?php if ($success): ?>
    <div class="alert-c alert-success"><i class="fas fa-circle-check"></i><?= htmlspecialchars($success) ?></div>
    <?php endif; ?>
    <?php if ($error): ?>
    <div class="alert-c alert-error"><i class="fas fa-circle-exclamation"></i><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <!-- PAGE HEADER -->
    <div class="page-header">
        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px;">
            <div>
                <div class="ph-title"><i class="fa-solid fa-user-tie me-2"></i>My Profile</div>
                <div class="ph-sub">Manage your teaching identity and track your impact</div>
            </div>
            <a href="teacher_dashboard.php" class="nav-btn"><i class="fas fa-arrow-left"></i> Back to Dashboard</a>
        </div>
    </div>

    <!-- COMPLETION BANNER -->
    <div class="completion-banner">
        <div class="cp-wrap">
            <svg viewBox="0 0 84 84">
                <circle class="cp-bg"   cx="42" cy="42" r="35"/>
                <circle class="cp-fill" id="cpArc" cx="42" cy="42" r="35"/>
            </svg>
            <div class="cp-text">
                <div class="cp-pct" id="cpPct">0%</div>
                <div class="cp-lbl">Done</div>
            </div>
        </div>
        <div class="cb-info">
            <?php if ($profileCompletion >= 100): ?>
                <h3>🎉 Profile Complete!</h3>
                <p>You're fully visible to students — great job!</p>
            <?php else: ?>
                <h3>Complete Your Profile</h3>
                <p>Fill missing fields to unlock visibility & content uploads.</p>
                <?php if (!empty($missingFields)): ?>
                <div class="missing-chips">
                    <?php foreach ($missingFields as $mf): ?>
                        <span class="mc">✗ <?= htmlspecialchars($mf) ?></span>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            <?php endif; ?>
        </div>
        <?php if ($profileCompletion < 100): ?>
        <button class="cb-btn" onclick="openEditForm()"><i class="fas fa-edit"></i> Fill Now</button>
        <?php endif; ?>
    </div>

    <!-- PROFILE HERO -->
    <div class="dc">
        <div class="profile-hero">
            <div class="profile-avatar">
                <?php if ($teacher['profile_picture']): ?>
                    <img src="<?= htmlspecialchars($teacher['profile_picture']) ?>" alt="">
                <?php else: ?>
                    <?= $initials ?>
                <?php endif; ?>
            </div>
            <div style="flex:1;min-width:0;">
                <div class="profile-name"><?= htmlspecialchars($teacher['full_name']) ?></div>
                <?php if (!empty($teacher['display_name'])): ?>
                <div class="profile-display"><i class="fa-solid fa-id-badge" style="color:var(--primary-solid);margin-right:4px;"></i>"<?= htmlspecialchars($teacher['display_name']) ?>" <span style="font-size:10px;color:var(--muted);">(shown to students)</span></div>
                <?php endif; ?>
                <div class="profile-meta">
                    <div class="pm-item"><i class="fa-solid fa-envelope"></i><?= htmlspecialchars($teacher['email']) ?></div>
                    <?php if (!empty($teacher['department'])): ?><div class="pm-item"><i class="fa-solid fa-building"></i><?= htmlspecialchars($teacher['department']) ?></div><?php endif; ?>
                    <?php if (!empty($teacher['teaching_experience_years'])): ?><div class="pm-item"><i class="fa-solid fa-clock"></i><?= $teacher['teaching_experience_years'] ?> yrs exp</div><?php endif; ?>
                    <div class="pm-item"><span class="active-dot"></span><strong style="color:var(--success)">Active</strong></div>
                    <?php if ($pending_count > 0): ?><div class="pm-item"><span style="background:var(--danger);color:white;padding:2px 9px;border-radius:20px;font-size:10px;font-weight:800;"><?= $pending_count ?> to grade</span></div><?php endif; ?>
                </div>
                <?php if (!empty($teacher['bio'])): ?>
                <p style="font-size:12px;color:var(--muted);line-height:1.6;max-width:520px;margin-bottom:10px;"><?= nl2br(htmlspecialchars($teacher['bio'])) ?></p>
                <?php endif; ?>
                <?php if (!empty($teacher['specialization_tags'])): ?>
                <div style="display:flex;flex-wrap:wrap;gap:6px;margin-bottom:10px;">
                    <?php foreach (explode(',', $teacher['specialization_tags']) as $tag): ?>
                    <span style="background:rgba(102,126,234,.12);color:var(--primary-solid);padding:3px 10px;border-radius:20px;font-size:11px;font-weight:600;"><?= htmlspecialchars(trim($tag)) ?></span>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
                <button class="edit-profile-btn" onclick="openEditForm()"><i class="fas fa-edit"></i> Edit Profile</button>
                <!-- <a href="teacher_chat.php" class="edit-profile-btn" style="background:linear-gradient(135deg,#10b981,#059669);box-shadow:0 5px 18px rgba(16,185,129,.28);text-decoration:none;">
              <i class="fas fa-comments"></i> Teacher Chat -->
                </a>
            </div>
        </div>
    </div>

    <!-- MINI STATS -->
    <div class="mini-stats">
        <?php $ms = [
            ['fa-users',       $unique_students,             'Students'],
            ['fa-folder-open', $stats['total_materials'],    'Materials'],
            ['fa-video',       $stats['total_lectures'],     'Lectures'],
            ['fa-file-lines',  $stats['total_tests'],        'Tests'],
            ['fa-pen-to-square',$stats['total_attempts'],    'Attempts'],
            ['fa-star',        round($stats['avg_score'],1).'%','Avg Score'],
        ];
        foreach ($ms as $m): ?>
        <div class="ms-box">
            <i class="fa-solid <?= $m[0] ?>"></i>
            <div class="ms-val"><?= $m[1] ?></div>
            <div class="ms-lbl"><?= $m[2] ?></div>
        </div>
        <?php endforeach; ?>
    </div>

    <!-- TEACHING OVERVIEW -->
    <div class="dc">
        <div class="section-title"><i class="fa-solid fa-chart-line"></i>Teaching Overview</div>
        <div class="stats-grid">
            <?php $boxes=[
                ['fa-folder-open',  $stats['total_materials'],  'Materials',       '✓ '.$stats['approved_materials'].' approved', 'var(--success)'],
                ['fa-video',        $stats['total_lectures'],   'Lectures',        '✓ '.$stats['approved_lectures'].' approved',  'var(--success)'],
                ['fa-file-lines',   $stats['total_tests'],      'Tests',           '▶ '.$stats['active_tests'].' active',         'var(--primary-solid)'],
                ['fa-users',        $unique_students,           'Unique Students', 'Reached via tests',                           'var(--muted)'],
                ['fa-pen-to-square',$stats['total_attempts'],   'Total Attempts',  'All tests',                                   'var(--muted)'],
                ['fa-star',         round($stats['avg_score'],1).'%','Avg Student Score','Checked/finalized',                    'var(--muted)'],
            ];
            foreach($boxes as $b): ?>
            <div class="stat-box">
                <div class="sb-icon"><i class="fa-solid <?= $b[0] ?>"></i></div>
                <div class="sb-val"><?= $b[1] ?></div>
                <div class="sb-lbl"><?= $b[2] ?></div>
                <div class="sb-sub" style="color:<?= $b[4] ?>"><?= $b[3] ?></div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- APPROVAL RING + UPLOAD CHART -->
    <div class="row g-3 mb-3">
        <div class="col-lg-5">
            <div class="dc h-100" style="margin-bottom:0">
                <div class="section-title"><i class="fa-solid fa-chart-pie"></i>Content Approval Rate</div>
                <div class="ring-wrap">
                    <div class="ring-outer">
                        <svg viewBox="0 0 88 88" width="88" height="88">
                            <defs>
                                <linearGradient id="gaugeGrad" x1="0%" y1="0%" x2="100%" y2="0%">
                                    <stop offset="0%" style="stop-color:#667eea"/>
                                    <stop offset="100%" style="stop-color:#764ba2"/>
                                </linearGradient>
                            </defs>
                            <circle class="ring-bg"   cx="44" cy="44" r="36"/>
                            <circle class="ring-fill" cx="44" cy="44" r="36" stroke-dasharray="226.2" stroke-dashoffset="<?= 226.2-(226.2*$approval_rate/100) ?>"/>
                        </svg>
                        <div class="ring-center">
                            <div class="ring-pct"><?= $approval_rate ?>%</div>
                            <div class="ring-sub">approved</div>
                        </div>
                    </div>
                    <div class="appr-grid">
                        <div class="appr-cell" style="background:rgba(16,185,129,.1);border:1.5px solid rgba(16,185,129,.3)"><div class="n" style="color:var(--success)"><?= $stats['approved_materials'] ?></div><div class="l">Approved</div></div>
                        <div class="appr-cell" style="background:rgba(245,158,11,.1);border:1.5px solid rgba(245,158,11,.3)"><div class="n" style="color:var(--warning)"><?= $stats['pending_materials'] ?></div><div class="l">Pending</div></div>
                        <div class="appr-cell" style="background:rgba(239,68,68,.1);border:1.5px solid rgba(239,68,68,.3)"><div class="n" style="color:var(--danger)"><?= $stats['rejected_materials'] ?></div><div class="l">Rejected</div></div>
                        <div class="appr-cell" style="background:rgba(102,126,234,.1);border:1.5px solid rgba(102,126,234,.3)"><div class="n" style="color:var(--primary-solid)"><?= $stats['total_materials'] ?></div><div class="l">Total</div></div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-lg-7">
            <div class="dc h-100" style="margin-bottom:0">
                <div class="section-title"><i class="fa-solid fa-calendar-days"></i>Upload Activity (Last 6 Months)</div>
                <div class="chart-wrap"><canvas id="uploadChart"></canvas></div>
            </div>
        </div>
    </div>

    <!-- SCORE DIST + INSIGHTS -->
    <div class="row g-3 mb-3">
        <div class="col-lg-6">
            <div class="dc h-100" style="margin-bottom:0">
                <div class="section-title"><i class="fa-solid fa-chart-bar"></i>Student Score Distribution</div>
                <?php
                $total_scored = max(1,$score_dist['excellent']+$score_dist['good']+$score_dist['average']+$score_dist['poor']);
                $drows=[
                    ['Excellent (90%+)', $score_dist['excellent'],'var(--success)', round($score_dist['excellent']/$total_scored*100)],
                    ['Good (70–89%)',    $score_dist['good'],     '#3b82f6',        round($score_dist['good']/$total_scored*100)],
                    ['Average (50–69%)',$score_dist['average'],  'var(--warning)', round($score_dist['average']/$total_scored*100)],
                    ['Poor (<50%)',      $score_dist['poor'],     'var(--danger)',  round($score_dist['poor']/$total_scored*100)],
                ];
                foreach($drows as $dr): ?>
                <div class="dist-row">
                    <div class="dist-lbl"><?= $dr[0] ?></div>
                    <div class="dist-track"><div class="dist-fill" style="width:<?= $dr[3] ?>%;background:<?= $dr[2] ?>"></div></div>
                    <div class="dist-cnt"><?= $dr[1] ?></div>
                </div>
                <?php endforeach; ?>
                <?php if ($stats['total_attempts'] > 0): ?>
                <div class="chart-wrap mt-3" style="height:140px"><canvas id="distChart"></canvas></div>
                <?php endif; ?>
            </div>
        </div>
        <div class="col-lg-6">
            <div class="dc h-100" style="margin-bottom:0">
                <div class="section-title"><i class="fa-solid fa-trophy"></i>Performance Insights</div>
                <?php if ($best_test): ?>
                <div class="insight-card insight-best">
                    <div class="i-ico ico-g"><i class="fas fa-arrow-trend-up"></i></div>
                    <div><div class="i-title">🏆 Best Test</div><div class="i-val"><?= htmlspecialchars($best_test['title']) ?></div><div class="i-sub">Avg <?= round($best_test['avg_pct'],1) ?>% · <?= $best_test['cnt'] ?> attempts</div></div>
                </div>
                <?php endif; ?>
                <?php if ($worst_test && $worst_test['title'] !== ($best_test['title'] ?? '')): ?>
                <div class="insight-card insight-worst">
                    <div class="i-ico ico-r"><i class="fas fa-arrow-trend-down"></i></div>
                    <div><div class="i-title">⚠️ Needs Attention</div><div class="i-val"><?= htmlspecialchars($worst_test['title']) ?></div><div class="i-sub">Avg <?= round($worst_test['avg_pct'],1) ?>% · <?= $worst_test['cnt'] ?> attempts</div></div>
                </div>
                <?php endif; ?>
                <?php if (!$best_test && !$worst_test): ?>
                <div class="text-center py-4" style="color:var(--muted)"><i class="fas fa-chart-simple fa-2x mb-2" style="opacity:.25"></i><p class="mb-0 small">No data yet.</p></div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- RECENT TESTS -->
    <?php if (!empty($recent_tests)): ?>
    <div class="dc">
        <div class="section-title"><i class="fa-solid fa-list-check"></i>Recent Tests</div>
        <?php foreach ($recent_tests as $rt): ?>
        <div class="test-row">
            <div class="status-dot" style="background:<?= $rt['status']==='active'?'var(--success)':'var(--muted)' ?>;<?= $rt['status']==='active'?'box-shadow:0 0 5px var(--success)':'' ?>"></div>
            <span class="test-type-badge tbadge-<?= $rt['test_type'] ?>"><?= strtoupper($rt['test_type']) ?></span>
            <span class="test-row-title"><?= htmlspecialchars($rt['title']) ?></span>
            <?php if ($rt['attempts'] > 0): ?>
            <div class="t-stat"><div class="v"><?= round($rt['avg_pct'],1) ?>%</div><div class="l">Avg</div></div>
            <div class="t-stat"><div class="v"><?= $rt['attempts'] ?></div><div class="l">Attempts</div></div>
            <?php else: ?>
            <div style="font-size:.74rem;color:var(--muted);flex-shrink:0;">No attempts</div>
            <?php endif; ?>
            <a href="test_results.php?id=<?= $rt['test_id'] ?>" style="color:var(--primary-solid);font-size:.76rem;font-weight:700;text-decoration:none;flex-shrink:0;">View <i class="fas fa-arrow-right"></i></a>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <!-- PENDING PAPERS + DEADLINES -->
    <div class="row g-3 mb-3">
        <div class="col-lg-6">
            <div class="dc h-100" style="margin-bottom:0">
                <div class="section-title">
                    <i class="fa-solid fa-clock-rotate-left" style="color:var(--warning)"></i>Pending Theory Papers
                    <?php if ($pending_count > 0): ?><span style="margin-left:auto;background:var(--danger);color:white;padding:2px 9px;border-radius:20px;font-size:10px;font-weight:800;"><?= $pending_count ?></span><?php endif; ?>
                </div>
                <?php if (empty($pending_papers)): ?>
                <div class="text-center py-4" style="color:var(--muted)"><i class="fas fa-check-circle fa-2x mb-2" style="color:var(--success)"></i><p class="mb-0 small">All papers graded!</p></div>
                <?php else: foreach ($pending_papers as $p):
                    $d=time()-strtotime($p['submitted_at']);
                    $ago=$d<3600?floor($d/60).'m ago':($d<86400?floor($d/3600).'h ago':floor($d/86400).'d ago');
                ?>
                <div class="paper-item">
                    <div class="paper-ico"><i class="fas fa-file-pen"></i></div>
                    <div style="flex:1;min-width:0;">
                        <div class="paper-title"><?= htmlspecialchars($p['title']) ?></div>
                        <div class="paper-student"><i class="fas fa-user me-1" style="font-size:.6rem"></i><?= htmlspecialchars($p['student_name']) ?> · <?= $ago ?></div>
                    </div>
                    <a href="check_theory.php?id=<?= $p['test_id'] ?>" class="btn-grade"><i class="fas fa-pen"></i> Grade</a>
                </div>
                <?php endforeach; endif; ?>
            </div>
        </div>
        <div class="col-lg-6">
            <div class="dc h-100" style="margin-bottom:0">
                <div class="section-title"><i class="fa-solid fa-timer" style="color:var(--danger)"></i>Deadlines This Week</div>
                <?php if (empty($upcoming_deadlines)): ?>
                <div class="text-center py-4" style="color:var(--muted)"><i class="fas fa-calendar-check fa-2x mb-2" style="color:var(--primary-solid)"></i><p class="mb-0 small">No tests expiring this week.</p></div>
                <?php else: foreach ($upcoming_deadlines as $d):
                    $days_left=ceil((strtotime($d['available_till'])-time())/86400);
                ?>
                <div class="deadline-item">
                    <div class="dl-clock"><div class="days"><?= $days_left ?></div><div class="dlbl"><?= $days_left==1?'day':'days' ?></div></div>
                    <div style="flex:1;min-width:0;">
                        <div style="font-weight:700;font-size:.86rem;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;"><?= htmlspecialchars($d['title']) ?></div>
                        <div style="font-size:.74rem;color:var(--muted)"><i class="fas fa-users me-1"></i><?= $d['attempts_so_far'] ?> attempts</div>
                    </div>
                    <a href="test_results.php?id=<?= $d['test_id'] ?>" style="color:var(--primary-solid);font-size:.76rem;font-weight:700;text-decoration:none;flex-shrink:0;">View <i class="fas fa-arrow-right"></i></a>
                </div>
                <?php endforeach; endif; ?>
            </div>
        </div>
    </div>

    <!-- SUBJECT COVERAGE -->
    <?php if (!empty($subject_coverage)): ?>
    <div class="dc">
        <div class="section-title"><i class="fa-solid fa-map"></i>Subject Coverage</div>
        <div class="coverage-grid">
            <?php foreach ($subject_coverage as $sub): ?>
            <div class="cov-card">
                <div class="cov-name"><?= htmlspecialchars($sub['subject_name']) ?></div>
                <div class="cov-code"><?= htmlspecialchars($sub['subject_code']) ?></div>
                <div class="cov-pills">
                    <?php if($sub['mat_count']>0):?><span class="cpill cpill-m"><?= $sub['mat_count'] ?> material<?= $sub['mat_count']>1?'s':'' ?></span><?php endif;?>
                    <?php if($sub['lec_count']>0):?><span class="cpill cpill-l"><?= $sub['lec_count'] ?> lecture<?= $sub['lec_count']>1?'s':'' ?></span><?php endif;?>
                    <?php if($sub['test_count']>0):?><span class="cpill cpill-t"><?= $sub['test_count'] ?> test<?= $sub['test_count']>1?'s':'' ?></span><?php endif;?>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>

    <!-- ACHIEVEMENTS -->
    <div class="dc">
        <div class="section-title"><i class="fa-solid fa-medal"></i>Achievements</div>
        <?php if (empty($badges)): ?>
        <p style="color:var(--muted);font-size:.88rem">Upload materials, lectures and create tests to earn badges! 🚀</p>
        <?php else: ?>
        <div class="badges-grid">
            <?php foreach ($badges as $b): ?>
            <div class="badge-card">
                <div class="badge-emoji"><?= $b['icon'] ?></div>
                <div><div class="badge-name"><?= $b['label'] ?></div><div class="badge-desc"><?= $b['desc'] ?></div></div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </div>

    <!-- COMPLETION FIELDS -->
    <div class="dc">
        <div class="section-title"><i class="fa-solid fa-list-check"></i>Profile Completion Breakdown</div>
        <div class="cc-fields">
            <?php foreach ($completionFields as $cf): ?>
            <div class="cf-item <?= !empty($teacher[$cf['field']]) ? 'cf-done' : 'cf-miss' ?>">
                <i class="fa-solid <?= !empty($teacher[$cf['field']]) ? 'fa-circle-check' : 'fa-circle' ?>" style="font-size:12px;flex-shrink:0;"></i>
                <?= $cf['label'] ?>
                <span style="margin-left:auto;font-size:10px;opacity:.7;"><?= $cf['weight'] ?>%</span>
            </div>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- EDIT PROFILE -->
    <div class="dc" id="editSection">
        <div class="section-title"><i class="fa-solid fa-user-pen"></i>Edit Profile</div>
        <div id="editFormWrapper" style="display:none;">
            <form method="POST" id="editProfileForm">
                <input type="hidden" name="action" value="update_profile">
                <div class="form-grid">
                    <div class="fg">
                        <label>Display Name <span>*</span></label>
                        <input type="text" name="display_name" class="f-input" value="<?= htmlspecialchars($teacher['display_name'] ?? '') ?>" placeholder="e.g. Prof. Sharma / Rahul Sir">
                        <div class="f-hint-info"><i class="fa-solid fa-circle-info" style="font-size:.7rem;"></i> Visible to students.</div>
                    </div>
                    <div class="fg">
                        <label>Gmail Name (Account)</label>
                        <input type="text" class="f-input" value="<?= htmlspecialchars($teacher['full_name']) ?>" disabled>
                        <div class="f-hint"><i class="fa-solid fa-lock" style="font-size:.7rem;"></i> Auto-fetched from Google.</div>
                    </div>
                </div>
                <div class="form-grid">
                    <div class="fg">
                        <label>Email Address</label>
                        <input type="email" class="f-input" value="<?= htmlspecialchars($teacher['email']) ?>" disabled>
                        <div class="f-hint"><i class="fa-solid fa-lock" style="font-size:.7rem;"></i> Cannot be changed.</div>
                    </div>
                    <div class="fg">
                        <label>Department / Institution</label>
                        <input type="text" name="department" class="f-input" value="<?= htmlspecialchars($teacher['department'] ?? '') ?>" placeholder="e.g. Computer Engineering">
                    </div>
                </div>
                <div class="form-grid-1">
                    <div class="fg">
                        <label>Short Bio / About</label>
                        <textarea name="bio" class="f-input f-textarea" placeholder="Tell students about yourself..."><?= htmlspecialchars($teacher['bio'] ?? '') ?></textarea>
                    </div>
                </div>
                <div class="form-grid">
                    <div class="fg">
                        <label>Education Qualification</label>
                        <input type="text" name="education_qualification" class="f-input" value="<?= htmlspecialchars($teacher['education_qualification'] ?? '') ?>" placeholder="e.g. B.E. Computer, M.Tech">
                    </div>
                    <div class="fg">
                        <label>Degree / Certifications</label>
                        <input type="text" name="degree_certifications" class="f-input" value="<?= htmlspecialchars($teacher['degree_certifications'] ?? '') ?>" placeholder="e.g. GATE Qualified, AWS Certified">
                    </div>
                </div>
                <div class="form-grid">
                    <div class="fg">
                        <label>Subject Expertise</label>
                        <input type="text" name="subject_expertise" class="f-input" value="<?= htmlspecialchars($teacher['subject_expertise'] ?? '') ?>" placeholder="e.g. Data Structures, DBMS, Python">
                        <div class="f-hint">Separate with commas.</div>
                    </div>
                    <div class="fg">
                        <label>Teaching Experience (Years)</label>
                        <input type="number" name="teaching_experience_years" class="f-input" value="<?= htmlspecialchars($teacher['teaching_experience_years'] ?? '') ?>" placeholder="e.g. 5" min="0" max="60">
                    </div>
                </div>
                <div class="form-grid">
                    <div class="fg">
                        <label>Currently Teaching At</label>
                        <input type="text" name="currently_teaching_at" class="f-input" value="<?= htmlspecialchars($teacher['currently_teaching_at'] ?? '') ?>" placeholder="School / College / Private Tuition">
                    </div>
                    <div class="fg">
                        <label>Languages Known</label>
                        <input type="text" name="languages_known" class="f-input" value="<?= htmlspecialchars($teacher['languages_known'] ?? '') ?>" placeholder="e.g. English, Marathi, Hindi">
                    </div>
                </div>
                <div class="form-grid">
                    <div class="fg">
                        <label>Contact Preference <span style="font-size:.7rem;color:var(--muted);font-weight:400;">(optional)</span></label>
                        <input type="text" name="contact_preference" class="f-input" value="<?= htmlspecialchars($teacher['contact_preference'] ?? '') ?>" placeholder="e.g. WhatsApp, Email only">
                    </div>
                    <div class="fg">
                        <label>Specialization Tags</label>
                        <input type="text" name="specialization_tags" class="f-input" value="<?= htmlspecialchars($teacher['specialization_tags'] ?? '') ?>" placeholder="e.g. Web Dev, AI, Robotics">
                        <div class="f-hint">Separate with commas.</div>
                    </div>
                </div>
                <div style="display:flex;gap:10px;justify-content:flex-end;flex-wrap:wrap;margin-top:8px;">
                    <button type="button" onclick="closeEditForm()" style="background:#e2e8f0;color:var(--muted);border:none;padding:11px 22px;border-radius:50px;font-weight:600;cursor:pointer;font-family:'Inter',sans-serif;">Cancel</button>
                    <button type="submit" class="btn-save"><i class="fas fa-floppy-disk"></i> Save Profile</button>
                </div>
            </form>
        </div>
        <div id="editFormClosed" style="text-align:center;padding:16px 0;">
            <button class="btn-save" onclick="openEditForm()"><i class="fas fa-edit"></i> Edit Profile Info</button>
        </div>
    </div>

    <!-- CHANGE PASSWORD -->
    <?php if ($teacher['auth_type'] !== 'google'): ?>
    <div class="dc">
        <div class="section-title"><i class="fa-solid fa-lock" style="color:var(--success)"></i>Change Password</div>
        <form method="POST">
            <input type="hidden" name="action" value="change_password">
            <div class="form-grid" style="margin-bottom:14px">
                <div class="fg">
                    <label>Current Password <span>*</span></label>
                    <div class="pw-wrap">
                        <input type="password" name="current_password" id="cur-pw" class="f-input" placeholder="Enter current password" required style="padding-right:42px">
                        <button type="button" class="pw-eye" onclick="togglePw('cur-pw',this)"><i class="fas fa-eye"></i></button>
                    </div>
                </div>
                <div></div>
            </div>
            <div class="form-grid" style="margin-bottom:14px">
                <div class="fg">
                    <label>New Password <span>*</span></label>
                    <div class="pw-wrap">
                        <input type="password" name="new_password" id="new-pw" class="f-input" placeholder="Min. 6 characters" required style="padding-right:42px" oninput="checkStrength(this.value)">
                        <button type="button" class="pw-eye" onclick="togglePw('new-pw',this)"><i class="fas fa-eye"></i></button>
                    </div>
                    <div class="pw-bar-wrap"><div class="pw-bar" id="pw-bar"></div></div>
                    <div class="pw-lbl" id="pw-lbl"></div>
                </div>
                <div class="fg">
                    <label>Confirm Password <span>*</span></label>
                    <div class="pw-wrap">
                        <input type="password" name="confirm_password" id="conf-pw" class="f-input" placeholder="Re-enter new password" required style="padding-right:42px" oninput="checkMatch()">
                        <button type="button" class="pw-eye" onclick="togglePw('conf-pw',this)"><i class="fas fa-eye"></i></button>
                    </div>
                    <div class="match-hint" id="match-hint"></div>
                </div>
            </div>
            <div style="text-align:right;">
                <button type="submit" class="btn-save" style="background:linear-gradient(135deg,#10b981,#059669);box-shadow:0 5px 18px rgba(16,185,129,.28);"><i class="fas fa-shield-halved"></i> Update Password</button>
            </div>
        </form>
    </div>
    <?php else: ?>
    <div class="dc">
        <div class="section-title"><i class="fa-brands fa-google" style="color:#ea4335"></i>Google Account</div>
        <div class="google-card">
            <i class="fa-brands fa-google" style="color:#ea4335;font-size:22px;flex-shrink:0;"></i>
            <div>
                <div style="font-weight:700;font-size:.9rem;">Signed in via Google OAuth</div>
                <div style="font-size:.78rem;color:var(--muted);">Your password is managed by Google. No password change needed here.</div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- ACCOUNT INFO -->
    <div class="dc">
        <div class="section-title"><i class="fa-solid fa-circle-info" style="color:var(--warning)"></i>Account Information</div>
        <div class="info-grid">
            <div class="info-item"><div class="info-label"><i class="fas fa-id-badge me-1"></i>Teacher ID</div><div class="info-value">#<?= str_pad($teacher_id,4,'0',STR_PAD_LEFT) ?></div></div>
            <div class="info-item"><div class="info-label"><i class="fas fa-calendar-plus me-1"></i>Joined</div><div class="info-value"><?= date('d M Y', strtotime($teacher['created_at'])) ?></div></div>
            <div class="info-item"><div class="info-label"><i class="fas fa-envelope me-1"></i>Email</div><div class="info-value"><?= htmlspecialchars($teacher['email']) ?></div></div>
            <div class="info-item"><div class="info-label"><i class="fas fa-key me-1"></i>Auth Type</div><div class="info-value"><?= $teacher['auth_type'] === 'google' ? '<i class="fa-brands fa-google" style="color:#ea4335;margin-right:5px;"></i>Google OAuth' : '<i class="fa-solid fa-envelope" style="margin-right:5px;"></i>Email/Password' ?></div></div>
            <div class="info-item"><div class="info-label"><i class="fas fa-circle-check me-1" style="color:var(--success)"></i>Status</div><div class="info-value" style="color:var(--success)">Active</div></div>
            <div class="info-item"><div class="info-label"><i class="fas fa-percent me-1"></i>Profile Completion</div><div class="info-value"><?= $profileCompletion ?>%</div></div>
        </div>
    </div>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script>
// Completion circle
const completion = <?= $profileCompletion ?>;
const cpArc = document.getElementById('cpArc');
const cpPct = document.getElementById('cpPct');
const circ  = 2 * Math.PI * 35;
if (cpArc) {
    cpArc.style.strokeDasharray  = circ;
    cpArc.style.strokeDashoffset = circ;
    setTimeout(() => {
        cpArc.style.strokeDashoffset = circ - (completion / 100) * circ;
        let cur = 0, step = completion / 60;
        const t = setInterval(() => {
            cur += step;
            if (cur >= completion) { cur = completion; clearInterval(t); }
            cpPct.textContent = Math.round(cur) + '%';
        }, 16);
    }, 400);
}

function openEditForm() {
    document.getElementById('editFormWrapper').style.display = 'block';
    document.getElementById('editFormClosed').style.display  = 'none';
    document.getElementById('editSection').scrollIntoView({behavior:'smooth'});
}
function closeEditForm() {
    document.getElementById('editFormWrapper').style.display = 'none';
    document.getElementById('editFormClosed').style.display  = 'block';
}

// Upload chart
const uploadData = <?= json_encode($upload_activity) ?>;
new Chart(document.getElementById('uploadChart').getContext('2d'), {
    type: 'bar',
    data: {
        labels: uploadData.map(d => d.month),
        datasets: [{
            label: 'Uploads',
            data: uploadData.map(d => d.uploads),
            backgroundColor: uploadData.map((_, i) => i === uploadData.length-1 ? 'rgba(102,126,234,0.9)' : 'rgba(102,126,234,0.45)'),
            borderColor: 'rgba(102,126,234,1)',
            borderWidth: 2, borderRadius: 9, borderSkipped: false
        }]
    },
    options: {
        responsive: true, maintainAspectRatio: false,
        plugins: { legend: { display: false } },
        scales: {
            y: { beginAtZero: true, ticks: { stepSize: 1, color: '#64748b' }, grid: { color: 'rgba(102,126,234,0.08)' } },
            x: { ticks: { color: '#64748b' }, grid: { display: false } }
        }
    }
});

<?php if ($stats['total_attempts'] > 0): ?>
new Chart(document.getElementById('distChart').getContext('2d'), {
    type: 'doughnut',
    data: {
        labels: ['Excellent','Good','Average','Poor'],
        datasets: [{
            data: [<?= $score_dist['excellent'] ?>,<?= $score_dist['good'] ?>,<?= $score_dist['average'] ?>,<?= $score_dist['poor'] ?>],
            backgroundColor: ['rgba(16,185,129,0.8)','rgba(59,130,246,0.8)','rgba(245,158,11,0.8)','rgba(239,68,68,0.8)'],
            borderColor: '#fff', borderWidth: 2, hoverOffset: 5
        }]
    },
    options: {
        responsive: true, maintainAspectRatio: false, cutout: '65%',
        plugins: { legend: { position: 'right', labels: { padding: 10, font: { size: 10 }, boxWidth: 10 } } }
    }
});
<?php endif; ?>

function togglePw(id, btn) {
    const inp = document.getElementById(id), ico = btn.querySelector('i');
    inp.type = inp.type === 'password' ? 'text' : 'password';
    ico.className = inp.type === 'password' ? 'fas fa-eye' : 'fas fa-eye-slash';
}
function checkStrength(val) {
    const bar = document.getElementById('pw-bar'), lbl = document.getElementById('pw-lbl');
    bar.className = 'pw-bar'; lbl.className = 'pw-lbl';
    if (!val) { bar.style.width = '0'; lbl.textContent = ''; return; }
    let s = 0;
    if (val.length >= 8) s++; if (/[A-Z]/.test(val)) s++; if (/[0-9]/.test(val)) s++; if (/[^A-Za-z0-9]/.test(val)) s++;
    const cls = s <= 1 ? 'weak' : s <= 3 ? 'medium' : 'strong';
    bar.classList.add(cls); lbl.classList.add(cls);
    lbl.textContent = s <= 1 ? 'Weak' : s <= 3 ? 'Medium' : 'Strong ✓';
}
function checkMatch() {
    const np = document.getElementById('new-pw').value, cp = document.getElementById('conf-pw').value, h = document.getElementById('match-hint');
    if (!cp) { h.textContent = ''; return; }
    h.textContent = np === cp ? '✓ Passwords match' : '✗ Do not match';
    h.style.color = np === cp ? 'var(--success)' : 'var(--danger)';
}
</script>
</body>
</html>