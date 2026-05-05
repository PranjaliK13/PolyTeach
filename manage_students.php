<?php
ini_set('display_errors',1);
ini_set('display_startup_errors',1);
error_reporting(E_ALL);
session_start(); require_once "../config.php";
$admin_name = $_SESSION['admin_name'] ?? "Admin";
// ── ADD ────────────────────────────────────────────────────────────────
$add_error = '';
if($_SERVER['REQUEST_METHOD']==='POST' && ($_POST['action']??'')==='add'){
    $name   = mysqli_real_escape_string($conn, trim($_POST['full_name']??''));
    $email  = mysqli_real_escape_string($conn, trim($_POST['email']??''));
    $branch = mysqli_real_escape_string($conn, trim($_POST['branch']??''));
    $year   = (int)($_POST['year']??0);
    $sem    = (int)($_POST['semester']??0);
    $rawpw  = trim($_POST['password']??'');

    if(!$name||!$email||!$branch||!$year||!$sem||!$rawpw)
        $add_error='All fields are required.';
    elseif(!filter_var($email,FILTER_VALIDATE_EMAIL))
        $add_error='Invalid email address.';
    elseif(strlen($rawpw)<6)
        $add_error='Password must be at least 6 characters.';
    else{
        $chk=mysqli_query($conn,"SELECT student_id FROM students WHERE email='$email' LIMIT 1");
        if(mysqli_num_rows($chk)>0) $add_error='This email is already registered.';
    }
    if(!$add_error){
        $pass=password_hash($rawpw,PASSWORD_DEFAULT);
        mysqli_query($conn,"INSERT INTO students (full_name,email,password,branch,year,semester,auth_type,profile_completion) VALUES ('$name','$email','$pass','$branch',$year,$sem,'email',0)");
        mysqli_query($conn,"INSERT INTO admin_activity_log (action) VALUES ('Admin added new student: $name')");
        header("Location: manage_students.php?msg=added"); exit;
    }
}

// ── EDIT ───────────────────────────────────────────────────────────────
if($_SERVER['REQUEST_METHOD']==='POST' && ($_POST['action']??'')==='edit'){
    $sid    = (int)($_POST['student_id']??0);
    $name   = mysqli_real_escape_string($conn, trim($_POST['full_name']??''));
    $email  = mysqli_real_escape_string($conn, trim($_POST['email']??''));
    $branch = mysqli_real_escape_string($conn, trim($_POST['branch']??''));
    $year   = (int)($_POST['year']??1);
    $sem    = (int)($_POST['semester']??1);
    $rawpw  = trim($_POST['password']??'');
    if($rawpw!==''){
        $h=password_hash($rawpw,PASSWORD_DEFAULT);
        mysqli_query($conn,"UPDATE students SET full_name='$name',email='$email',password='$h',branch='$branch',year=$year,semester=$sem WHERE student_id=$sid");
    } else {
        mysqli_query($conn,"UPDATE students SET full_name='$name',email='$email',branch='$branch',year=$year,semester=$sem WHERE student_id=$sid");
    }
    mysqli_query($conn,"INSERT INTO admin_activity_log (action) VALUES ('Admin updated student ID: $sid')");
    header("Location: manage_students.php?msg=updated"); exit;
}

// ── DELETE ─────────────────────────────────────────────────────────────
if(isset($_GET['delete'])){
    $sid=(int)$_GET['delete'];
    $row=mysqli_fetch_assoc(mysqli_query($conn,"SELECT full_name FROM students WHERE student_id=$sid"));
    if($row){
        mysqli_query($conn,"DELETE FROM students WHERE student_id=$sid");
        mysqli_query($conn,"INSERT INTO admin_activity_log (action) VALUES ('Admin deleted student: {$row['full_name']} (ID:$sid)')");
    }
    header("Location: manage_students.php?msg=deleted"); exit;
}

// ── FILTERS ────────────────────────────────────────────────────────────
$search  = trim($_GET['search']??'');
$f_branch= trim($_GET['branch']??'');
$f_sem   = isset($_GET['semester'])?(int)$_GET['semester']:0;
$f_year  = isset($_GET['year'])?(int)$_GET['year']:0;
$f_auth  = trim($_GET['auth']??'');
$limit=12; $page=max(1,(int)($_GET['page']??1)); $offset=($page-1)*$limit;

$where="1=1";
if($search!==''){
    $like="%".mysqli_real_escape_string($conn,$search)."%";
    $where.=" AND (s.full_name LIKE '$like' OR s.email LIKE '$like')";
}
if($f_branch!=='') $where.=" AND s.branch='".mysqli_real_escape_string($conn,$f_branch)."'";
if($f_sem>0)       $where.=" AND s.semester=$f_sem";
if($f_year>0)      $where.=" AND s.year=$f_year";
if($f_auth!=='')   $where.=" AND s.auth_type='".mysqli_real_escape_string($conn,$f_auth)."'";

$total_rows =mysqli_fetch_assoc(mysqli_query($conn,"SELECT COUNT(*) AS t FROM students s WHERE $where"))['t']??0;
$total_pages=max(1,ceil($total_rows/$limit));

$students_res=mysqli_query($conn,
    "SELECT s.*,
        (SELECT COUNT(*) FROM student_activity_log WHERE student_id=s.student_id AND activity_type='login') AS login_count,
        (SELECT MAX(created_at) FROM student_activity_log WHERE student_id=s.student_id) AS last_active,
        (SELECT COUNT(*) FROM test_attempts WHERE student_id=s.student_id) AS test_count,
        (SELECT COUNT(*) FROM lecture_views WHERE student_id=s.student_id) AS lecture_views
     FROM students s WHERE $where ORDER BY s.created_at DESC LIMIT $limit OFFSET $offset");

// ── STATS ──────────────────────────────────────────────────────────────
$total_students =mysqli_fetch_assoc(mysqli_query($conn,"SELECT COUNT(*) AS t FROM students"))['t']??0;
$active_7d      =mysqli_fetch_assoc(mysqli_query($conn,"SELECT COUNT(DISTINCT student_id) AS t FROM student_activity_log WHERE created_at>=NOW()-INTERVAL 7 DAY"))['t']??0;
$google_auth    =mysqli_fetch_assoc(mysqli_query($conn,"SELECT COUNT(*) AS t FROM students WHERE auth_type='google'"))['t']??0;
$email_auth     =$total_students-$google_auth;
$total_attempts =mysqli_fetch_assoc(mysqli_query($conn,"SELECT COUNT(*) AS t FROM test_attempts"))['t']??0;

// Branch list from DB
$branches=[];
$bq=mysqli_query($conn,"SELECT branch_name FROM branches ORDER BY branch_name");
while($r=mysqli_fetch_assoc($bq)) $branches[]=$r['branch_name'];

// Charts
$branch_chart=[];
$bcq=mysqli_query($conn,"SELECT branch,COUNT(*) AS c FROM students GROUP BY branch ORDER BY c DESC");
while($r=mysqli_fetch_assoc($bcq)) $branch_chart[]=$r;

$sem_chart=[];
$scq=mysqli_query($conn,"SELECT semester,COUNT(*) AS c FROM students GROUP BY semester ORDER BY semester");
while($r=mysqli_fetch_assoc($scq)) $sem_chart[]=$r;

// Profile completion avg
$avg_profile=mysqli_fetch_assoc(mysqli_query($conn,"SELECT ROUND(AVG(profile_completion)) AS a FROM students"))['a']??0;

function time_ago($dt){
    if(!$dt) return 'Never';
    $d=time()-strtotime($dt);
    if($d<60) return $d.'s ago';
    if($d<3600) return floor($d/60).'m ago';
    if($d<86400) return floor($d/3600).'h ago';
    if($d<604800) return floor($d/86400).'d ago';
    return date('d M Y',strtotime($dt));
}

function profile_color($p){
    if($p>=80) return '#3d8c5f';
    if($p>=50) return '#c47c2a';
    return '#b84040';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1.0">
<title>PolyTeach — Manage Students</title>
<link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<style>
:root{
  --dark:#223148;--primary:#2f486d;--cream:#f3eae0;--taupe:#d2c7b8;
  --white:#fff;--text:#1a2535;--muted:#6b7a8d;
  --success:#3d8c5f;--warning:#c47c2a;--danger:#b84040;--sw:265px;
}
*{margin:0;padding:0;box-sizing:border-box;font-family:'Poppins',sans-serif;}
body{display:flex;background:var(--cream);color:var(--text);min-height:100vh;}
.overlay{display:none;position:fixed;inset:0;background:rgba(0,0,0,.5);z-index:900;backdrop-filter:blur(2px);}
.overlay.active{display:block;}

/* ── SIDEBAR ── */
.sidebar{width:var(--sw);min-height:100vh;background:var(--dark);position:fixed;top:0;left:0;z-index:1000;display:flex;flex-direction:column;transition:transform .3s;overflow-y:auto;scrollbar-width:thin;scrollbar-color:var(--primary) transparent;}
.sidebar::-webkit-scrollbar{width:4px;}.sidebar::-webkit-scrollbar-thumb{background:var(--primary);border-radius:4px;}
.sb-head{padding:26px 22px 20px;border-bottom:1px solid rgba(255,255,255,.07);display:flex;align-items:center;gap:13px;background:rgba(0,0,0,.25);flex-shrink:0;}
.sb-logo{width:42px;height:42px;border-radius:10px;object-fit:cover;border:2px solid rgba(255,255,255,.15);}
.sb-logo-icon{width:42px;height:42px;border-radius:10px;background:var(--primary);display:none;align-items:center;justify-content:center;font-size:20px;color:var(--cream);}
.sb-name{font-size:18px;font-weight:800;color:#fff;}
.sb-role{font-size:9px;color:var(--taupe);text-transform:uppercase;letter-spacing:1.2px;font-weight:600;}
.sb-nav{padding:14px 12px;flex:1;}
.sb-sect{font-size:9px;font-weight:700;letter-spacing:1.6px;text-transform:uppercase;color:rgba(255,255,255,.3);padding:14px 10px 6px;}
.sb-nav a{display:flex;align-items:center;gap:12px;color:rgba(255,255,255,.65);text-decoration:none;padding:10px 12px;border-radius:10px;margin-bottom:2px;font-size:13.5px;font-weight:500;transition:all .2s;position:relative;}
.sb-nav a i{width:17px;text-align:center;font-size:14px;}
.sb-nav a:hover{background:rgba(255,255,255,.09);color:#fff;transform:translateX(3px);}
.sb-nav a.active{background:var(--primary);color:#fff;font-weight:600;box-shadow:0 4px 14px rgba(47,72,109,.45);}
.sb-nav a.active::before{content:'';position:absolute;left:0;top:20%;height:60%;width:3px;background:var(--taupe);border-radius:0 3px 3px 0;}
.sb-foot{padding:14px 12px;border-top:1px solid rgba(255,255,255,.07);flex-shrink:0;}
.sb-foot a{display:flex;align-items:center;gap:12px;color:#ffcc66;text-decoration:none;padding:10px 12px;border-radius:10px;font-size:13.5px;font-weight:600;background:rgba(255,204,102,.07);border:1px solid rgba(255,204,102,.15);transition:background .2s;}
.sb-foot a:hover{background:rgba(255,204,102,.14);}

/* ── MAIN ── */
.main{margin-left:var(--sw);width:calc(100% - var(--sw));padding:28px 32px;min-height:100vh;}
.topbar{display:flex;justify-content:space-between;align-items:center;margin-bottom:24px;gap:12px;flex-wrap:wrap;}
.topbar-l{display:flex;align-items:center;gap:14px;}
.menu-btn{display:none;width:38px;height:38px;border:none;background:var(--white);border-radius:10px;box-shadow:0 2px 8px rgba(0,0,0,.1);cursor:pointer;font-size:16px;color:var(--dark);align-items:center;justify-content:center;}
.pg-title{font-size:22px;font-weight:800;color:var(--dark);}
.pg-title em{font-style:normal;color:var(--primary);}
.welcome-pill{background:var(--white);border:1px solid var(--taupe);padding:7px 16px;border-radius:50px;font-size:13px;font-weight:600;color:var(--dark);}
.welcome-pill em{font-style:normal;color:var(--primary);}

/* ── STATS ── */
.stat-row{display:grid;grid-template-columns:repeat(5,1fr);gap:14px;margin-bottom:20px;}
.sc{background:var(--white);border-radius:14px;padding:16px;display:flex;align-items:center;gap:12px;box-shadow:0 3px 14px rgba(34,49,72,.07);border:1px solid rgba(210,199,184,.35);transition:transform .2s;}
.sc:hover{transform:translateY(-2px);}
.sc-icon{width:44px;height:44px;border-radius:12px;display:flex;align-items:center;justify-content:center;font-size:17px;flex-shrink:0;}
.ic-d{background:var(--dark);color:var(--cream);}
.ic-p{background:var(--primary);color:var(--cream);}
.ic-t{background:var(--taupe);color:var(--dark);}
.ic-s{background:#d6ede2;color:var(--success);}
.ic-w{background:#fdebd0;color:var(--warning);}
.sc-info h3{font-size:22px;font-weight:800;color:var(--dark);line-height:1;}
.sc-info p{font-size:11px;color:var(--muted);font-weight:500;margin-top:2px;}

/* ── CHARTS ── */
.g2{display:grid;grid-template-columns:1.4fr 1fr;gap:18px;margin-bottom:20px;}
.box{background:var(--white);border-radius:15px;padding:20px;box-shadow:0 3px 16px rgba(34,49,72,.07);border:1px solid rgba(210,199,184,.3);}
.sh{font-size:13px;font-weight:700;color:var(--dark);display:flex;align-items:center;gap:9px;margin-bottom:14px;padding-bottom:9px;border-bottom:2px solid var(--taupe);}
.sh i{color:var(--primary);}
.cw{height:195px;position:relative;}

/* ── FILTER BAR ── */
.filter-bar{background:var(--white);border-radius:13px;padding:14px 18px;margin-bottom:18px;display:flex;gap:9px;align-items:center;flex-wrap:wrap;box-shadow:0 2px 10px rgba(34,49,72,.06);border:1px solid rgba(210,199,184,.3);}
.filter-bar input,.filter-bar select{padding:8px 12px;border:1px solid var(--taupe);border-radius:9px;font-size:12.5px;color:var(--text);background:var(--white);font-family:'Poppins',sans-serif;outline:none;transition:border-color .2s;}
.filter-bar input:focus,.filter-bar select:focus{border-color:var(--primary);}
.filter-bar input[type=text]{flex:1;min-width:200px;}
.btn{padding:8px 16px;border:none;border-radius:9px;font-size:12.5px;font-weight:600;cursor:pointer;display:inline-flex;align-items:center;gap:7px;text-decoration:none;transition:all .2s;font-family:'Poppins',sans-serif;}
.btn-p{background:var(--primary);color:#fff;}.btn-p:hover{background:var(--dark);}
.btn-c{background:var(--taupe);color:var(--dark);}.btn-c:hover{background:#c0b4a4;}
.btn-s{background:#d6ede2;color:var(--success);border:1px solid rgba(61,140,95,.25);}.btn-s:hover{background:var(--success);color:#fff;}

/* ── SECTION HEADER ── */
.sec-head{display:flex;justify-content:space-between;align-items:center;margin-bottom:14px;flex-wrap:wrap;gap:10px;}
.sec-head h3{font-size:14px;font-weight:700;color:var(--dark);display:flex;align-items:center;gap:8px;}
.sec-head h3 i{color:var(--primary);}
.result-count{font-size:12px;color:var(--muted);font-weight:500;}

/* ── STUDENT CARDS ── */
.sc-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(290px,1fr));gap:16px;margin-bottom:20px;}
.stcard{background:var(--white);border-radius:15px;padding:0;overflow:hidden;box-shadow:0 3px 16px rgba(34,49,72,.07);border:1px solid rgba(210,199,184,.3);transition:transform .2s,box-shadow .2s;}
.stcard:hover{transform:translateY(-3px);box-shadow:0 8px 26px rgba(34,49,72,.12);}

/* Card Top Banner */
.stcard-banner{height:6px;background:linear-gradient(90deg,var(--primary),var(--dark));}
.stcard-banner.google{background:linear-gradient(90deg,#4285f4,#34a853);}
.stcard-banner.yr1{background:linear-gradient(90deg,var(--taupe),#b0a496);}
.stcard-banner.yr2{background:linear-gradient(90deg,var(--primary),#3d6690);}
.stcard-banner.yr3{background:linear-gradient(90deg,var(--dark),#1a2637);}

.stcard-body{padding:18px;}
.stcard-top{display:flex;align-items:flex-start;gap:12px;margin-bottom:14px;}

/* Avatar */
.st-ava{width:50px;height:50px;border-radius:13px;object-fit:cover;border:3px solid var(--taupe);flex-shrink:0;}
.st-ava-ph{width:50px;height:50px;border-radius:13px;display:flex;align-items:center;justify-content:center;font-size:19px;font-weight:800;color:#fff;flex-shrink:0;border:3px solid rgba(47,72,109,.25);}

.st-info{flex:1;min-width:0;}
.st-name{font-size:14px;font-weight:700;color:var(--dark);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
.st-email{font-size:11px;color:var(--muted);margin-top:2px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
.st-branch{font-size:11px;color:var(--primary);font-weight:600;margin-top:3px;display:flex;align-items:center;gap:4px;}

.stcard-actions{display:flex;gap:6px;flex-shrink:0;}
.act-btn{width:30px;height:30px;border-radius:8px;border:none;display:flex;align-items:center;justify-content:center;cursor:pointer;font-size:12px;text-decoration:none;transition:all .2s;}
.ae{background:rgba(47,72,109,.1);color:var(--primary);}.ae:hover{background:var(--primary);color:#fff;}
.ad{background:rgba(184,64,64,.1);color:var(--danger);}.ad:hover{background:var(--danger);color:#fff;}

/* Badges row */
.st-badges{display:flex;gap:6px;flex-wrap:wrap;margin-bottom:12px;}
.bdg{display:inline-flex;align-items:center;gap:4px;padding:3px 9px;border-radius:20px;font-size:10px;font-weight:700;}
.bdg-sem{background:var(--cream);color:var(--dark);border:1px solid var(--taupe);}
.bdg-yr{background:rgba(47,72,109,.1);color:var(--primary);}
.bdg-g{background:#e8f5e9;color:#2e7d32;}
.bdg-e{background:rgba(47,72,109,.08);color:var(--primary);}
.bdg-active{background:#e8f5e9;color:var(--success);}
.bdg-inactive{background:#fce4ec;color:#c62828;}

/* Stats mini grid */
.st-stats{display:grid;grid-template-columns:repeat(3,1fr);gap:6px;margin-bottom:12px;}
.st-stat{background:var(--cream);border-radius:9px;padding:8px 6px;text-align:center;}
.st-stat h4{font-size:16px;font-weight:800;color:var(--dark);}
.st-stat p{font-size:9.5px;color:var(--muted);font-weight:500;margin-top:1px;}

/* Profile progress */
.prog-wrap{margin-bottom:4px;}
.prog-head{display:flex;justify-content:space-between;font-size:10.5px;margin-bottom:4px;}
.prog-head span:first-child{color:var(--muted);font-weight:600;}
.prog-head span:last-child{font-weight:700;}
.prog-bar{height:5px;background:rgba(210,199,184,.5);border-radius:3px;overflow:hidden;}
.prog-fill{height:100%;border-radius:3px;transition:width .4s;}

/* Card footer */
.stcard-foot{display:flex;justify-content:space-between;align-items:center;padding:10px 18px;border-top:1px solid rgba(210,199,184,.35);background:rgba(243,234,224,.3);}
.st-joined{font-size:10.5px;color:var(--muted);display:flex;align-items:center;gap:5px;}
.st-last{font-size:10.5px;color:var(--muted);display:flex;align-items:center;gap:5px;}

/* ── PAGINATION ── */
.pag{display:flex;gap:6px;justify-content:center;margin-top:6px;flex-wrap:wrap;}
.pag a{padding:7px 13px;border-radius:8px;text-decoration:none;font-size:13px;font-weight:600;background:var(--white);color:var(--primary);border:1px solid var(--taupe);transition:all .2s;}
.pag a.active{background:var(--dark);color:#fff;border-color:var(--dark);}
.pag a:hover:not(.active){background:var(--cream);}

/* ── MODALS ── */
.modal-bg{display:none;position:fixed;inset:0;background:rgba(0,0,0,.55);z-index:2000;backdrop-filter:blur(3px);align-items:center;justify-content:center;padding:20px;}
.modal-bg.show{display:flex;}
.modal{background:var(--white);border-radius:18px;width:100%;max-width:520px;box-shadow:0 20px 60px rgba(0,0,0,.2);max-height:92vh;overflow-y:auto;scrollbar-width:thin;}
.modal-header{padding:22px 26px 0;display:flex;justify-content:space-between;align-items:center;}
.modal-title{font-size:17px;font-weight:800;color:var(--dark);display:flex;align-items:center;gap:10px;}
.modal-title i{color:var(--primary);}
.modal-close{width:30px;height:30px;border-radius:50%;border:none;background:var(--cream);color:var(--muted);cursor:pointer;font-size:13px;display:flex;align-items:center;justify-content:center;transition:all .2s;}
.modal-close:hover{background:var(--danger);color:#fff;}
.modal-body{padding:20px 26px;}
.modal-footer{padding:0 26px 22px;display:flex;gap:10px;justify-content:flex-end;border-top:1px solid var(--taupe);padding-top:16px;margin-top:4px;}

.form-grid{display:grid;grid-template-columns:1fr 1fr;gap:12px;}
.fg{display:flex;flex-direction:column;gap:5px;margin-bottom:12px;}
.fg.full{grid-column:1/-1;}
.fg label{font-size:11.5px;font-weight:700;color:var(--dark);}
.fg input,.fg select{padding:10px 13px;border:1px solid var(--taupe);border-radius:9px;font-size:13px;font-family:'Poppins',sans-serif;color:var(--text);outline:none;transition:border-color .2s;background:var(--white);}
.fg input:focus,.fg select:focus{border-color:var(--primary);box-shadow:0 0 0 3px rgba(47,72,109,.08);}
.fg small{font-size:10.5px;color:var(--muted);}
.form-err{background:#fde8e8;color:var(--danger);padding:10px 13px;border-radius:9px;font-size:12px;font-weight:600;margin-bottom:14px;display:flex;align-items:center;gap:8px;border-left:3px solid var(--danger);}

/* ── TOAST ── */
.toast{position:fixed;bottom:24px;right:24px;padding:12px 20px;border-radius:10px;font-size:13px;font-weight:600;z-index:9999;transform:translateY(80px);opacity:0;transition:all .3s;display:flex;align-items:center;gap:9px;color:#fff;box-shadow:0 6px 20px rgba(0,0,0,.2);}
.toast.show{transform:translateY(0);opacity:1;}
.toast.success{background:var(--success);}
.toast.danger{background:var(--danger);}

/* ── EMPTY ── */
.empty-st{text-align:center;padding:55px 20px;color:var(--muted);}
.empty-st i{font-size:48px;opacity:.2;display:block;margin-bottom:14px;}
.empty-st h4{font-size:16px;font-weight:700;color:var(--dark);}
.empty-st p{font-size:13px;margin-top:6px;}

/* ── RESPONSIVE ── */
@media(max-width:1200px){.stat-row{grid-template-columns:repeat(3,1fr);}}
@media(max-width:1000px){.stat-row{grid-template-columns:repeat(2,1fr);}.g2{grid-template-columns:1fr;}}
@media(max-width:900px){
  .menu-btn{display:flex !important;}
  .sidebar{transform:translateX(-100%);}
  .sidebar.open{transform:translateX(0);}
  .main{margin-left:0;width:100%;padding:18px 16px;}
}
@media(max-width:600px){
  .stat-row{grid-template-columns:1fr 1fr;}
  .filter-bar{flex-direction:column;}
  .filter-bar input,.filter-bar select,.btn{width:100%;}
  .form-grid{grid-template-columns:1fr;}
  .sc-grid{grid-template-columns:1fr;}
}
</style>
</head>
<body>

<div class="overlay" id="ov" onclick="closeSB()"></div>

<!-- SIDEBAR -->
<div class="sidebar" id="sb">
  <div class="sb-head">
    <img src="../logo.jpeg" alt="Logo" class="sb-logo"
         onerror="this.style.display='none';this.nextElementSibling.style.display='flex';">
    <div class="sb-logo-icon"><i class="fa fa-graduation-cap"></i></div>
    <div>
      <div class="sb-name">PolyTeach</div>
      <div class="sb-role">Admin Panel</div>
    </div>
  </div>
  <div class="sb-nav">
    <div class="sb-sect">Main</div>
    <a href="dashboard.php"><i class="fa fa-gauge-high"></i> Dashboard</a>
    <div class="sb-sect">Management</div>
    <a href="manage_teachers.php"><i class="fa fa-chalkboard-teacher"></i> Teachers</a>
    <a href="manage_students.php" class="active"><i class="fa fa-user-graduate"></i> Students</a>
    <a href="manage_tests.php"><i class="fa fa-file-circle-check"></i> Tests</a>
    <div class="sb-sect">Content</div>
    <a href="study_materials.php"><i class="fa fa-book-open"></i> Content</a>
    <a href="content_overview.php"><i class="fa fa-chart-pie"></i> Content Overview</a>
    <div class="sb-sect">System</div>
    <a href="notifications.php"><i class="fa fa-bell"></i> Notifications</a>
    <a href="activity_log.php"><i class="fa fa-clock-rotate-left"></i> Activity Log</a>
  </div>
  <div class="sb-foot">
    <a href="logout.php"><i class="fa fa-right-from-bracket"></i> Logout</a>
  </div>
</div>

<!-- MAIN -->
<div class="main">

  <!-- TOPBAR -->
  <div class="topbar">
    <div class="topbar-l">
      <button class="menu-btn" onclick="toggleSB()"><i class="fa fa-bars"></i></button>
      <div class="pg-title">Manage <em>Students</em></div>
    </div>
    <div class="welcome-pill">👋 Welcome, <em><?= htmlspecialchars($admin_name) ?></em></div>
  </div>

  <!-- TOAST -->
  <?php
  $msg=$_GET['msg']??'';
  $tmap=['added'=>['success','✓ Student added successfully!'],
         'updated'=>['success','✓ Student details updated!'],
         'deleted'=>['danger','Student removed.']];
  if(isset($tmap[$msg])): [$tc,$tm]=$tmap[$msg]; ?>
  <div id="toast" class="toast <?= $tc ?> show">
    <i class="fa fa-circle-check"></i> <?= $tm ?>
  </div>
  <script>setTimeout(()=>document.getElementById('toast').classList.remove('show'),3500);</script>
  <?php endif; ?>

  <!-- STATS -->
  <div class="stat-row">
    <div class="sc">
      <div class="sc-icon ic-d"><i class="fa fa-user-graduate"></i></div>
      <div class="sc-info"><h3><?= $total_students ?></h3><p>Total Students</p></div>
    </div>
    <div class="sc">
      <div class="sc-icon ic-s"><i class="fa fa-circle-dot"></i></div>
      <div class="sc-info"><h3><?= $active_7d ?></h3><p>Active (7 Days)</p></div>
    </div>
    <div class="sc">
      <div class="sc-icon ic-p"><i class="fab fa-google"></i></div>
      <div class="sc-info"><h3><?= $google_auth ?></h3><p>Google Auth</p></div>
    </div>
    <div class="sc">
      <div class="sc-icon ic-t"><i class="fa fa-envelope"></i></div>
      <div class="sc-info"><h3><?= $email_auth ?></h3><p>Email Auth</p></div>
    </div>
    <div class="sc">
      <div class="sc-icon ic-w"><i class="fa fa-pen-to-square"></i></div>
      <div class="sc-info"><h3><?= $total_attempts ?></h3><p>Test Attempts</p></div>
    </div>
  </div>

  <!-- CHARTS -->
  <div class="g2">
    <div class="box">
      <div class="sh"><i class="fa fa-building-columns"></i> Students by Branch</div>
      <div class="cw"><canvas id="branchChart"></canvas></div>
    </div>
    <div class="box">
      <div class="sh"><i class="fa fa-layer-group"></i> Students by Semester</div>
      <div class="cw"><canvas id="semChart"></canvas></div>
    </div>
  </div>

  <!-- FILTER BAR -->
  <form method="GET" class="filter-bar">
    <input type="text" name="search" placeholder="&#xf002;  Search name or email..."
           value="<?= htmlspecialchars($search) ?>">
    <select name="branch">
      <option value="">All Branches</option>
      <?php foreach($branches as $b): ?>
      <option value="<?= htmlspecialchars($b) ?>" <?= $f_branch===$b?'selected':'' ?>>
        <?= htmlspecialchars($b) ?>
      </option>
      <?php endforeach; ?>
    </select>
    <select name="year">
      <option value="0">All Years</option>
      <?php for($i=1;$i<=3;$i++): ?>
      <option value="<?= $i ?>" <?= $f_year===$i?'selected':'' ?>>Year <?= $i ?></option>
      <?php endfor; ?>
    </select>
    <select name="semester">
      <option value="0">All Semesters</option>
      <?php for($i=1;$i<=6;$i++): ?>
      <option value="<?= $i ?>" <?= $f_sem===$i?'selected':'' ?>>Sem <?= $i ?></option>
      <?php endfor; ?>
    </select>
    <select name="auth">
      <option value="">All Auth Types</option>
      <option value="google" <?= $f_auth==='google'?'selected':'' ?>>Google</option>
      <option value="email"  <?= $f_auth==='email' ?'selected':'' ?>>Email</option>
    </select>
    <button type="submit" class="btn btn-p"><i class="fa fa-filter"></i> Filter</button>
    <a href="manage_students.php" class="btn btn-c"><i class="fa fa-rotate"></i> Reset</a>
  </form>

  <!-- SECTION HEADER -->
  <div class="sec-head">
    <h3>
      <i class="fa fa-id-card"></i> Student Cards
      <span class="result-count">(<?= $total_rows ?> found)</span>
    </h3>
    <button class="btn btn-s" onclick="openModal('addModal')">
      <i class="fa fa-user-plus"></i> Add Student
    </button>
  </div>

  <!-- STUDENT CARDS -->
  <?php if($students_res && mysqli_num_rows($students_res)>0): ?>
  <div class="sc-grid">
  <?php while($s=mysqli_fetch_assoc($students_res)):
    $init   = strtoupper(substr($s['full_name'],0,1));
    $pc     = (int)$s['profile_completion'];
    $pc_col = profile_color($pc);
    // Banner class by year
    $banner_cls = ['','yr1','yr2','yr3'][(int)$s['year']] ?? '';
    if($s['auth_type']==='google') $banner_cls='google';
    // Avatar bg color based on name initial
    $avatar_colors=['#2f486d','#3d6645','#7b3f6b','#5a4a8a','#8b4513','#2e6b8a','#4a6741'];
    $color_idx = ord($init) % count($avatar_colors);
    $av_color  = $avatar_colors[$color_idx];
    // Active status
    $is_active = $s['last_active'] && (time()-strtotime($s['last_active']))<604800;
  ?>
  <div class="stcard">
    <div class="stcard-banner <?= $banner_cls ?>"></div>
    <div class="stcard-body">

      <!-- Top: Avatar + Info + Actions -->
      <div class="stcard-top">
        <?php if($s['profile_picture']): ?>
          <img src="<?= htmlspecialchars($s['profile_picture']) ?>" class="st-ava"
               onerror="this.style.display='none';this.nextElementSibling.style.display='flex';">
          <div class="st-ava-ph" style="background:<?= $av_color ?>;display:none;"><?= $init ?></div>
        <?php else: ?>
          <div class="st-ava-ph" style="background:<?= $av_color ?>;"><?= $init ?></div>
        <?php endif; ?>

        <div class="st-info">
          <div class="st-name"><?= htmlspecialchars($s['full_name']) ?></div>
          <div class="st-email"><?= htmlspecialchars($s['email']) ?></div>
          <div class="st-branch">
            <i class="fa fa-building-columns" style="font-size:9px;"></i>
            <?= htmlspecialchars($s['branch']) ?>
          </div>
        </div>

        <div class="stcard-actions">
          <button class="act-btn ae" title="Edit Student"
            onclick='openEditModal(<?= json_encode($s) ?>)'>
            <i class="fa fa-pen"></i>
          </button>
          <a href="?delete=<?= $s['student_id'] ?>&<?= http_build_query(['search'=>$search,'branch'=>$f_branch,'semester'=>$f_sem,'year'=>$f_year,'auth'=>$f_auth,'page'=>$page]) ?>"
             class="act-btn ad" title="Delete Student"
             onclick="return confirm('Delete student:\n<?= htmlspecialchars(addslashes($s['full_name'])) ?>\n\nThis action cannot be undone.')">
            <i class="fa fa-trash"></i>
          </a>
        </div>
      </div>

      <!-- Badges -->
      <div class="st-badges">
        <span class="bdg bdg-sem"><i class="fa fa-layer-group" style="font-size:9px;"></i> Sem <?= $s['semester'] ?></span>
        <span class="bdg bdg-yr"><i class="fa fa-calendar" style="font-size:9px;"></i> Year <?= $s['year'] ?></span>
        <?php if($s['auth_type']==='google'): ?>
          <span class="bdg bdg-g"><i class="fab fa-google" style="font-size:9px;"></i> Google</span>
        <?php else: ?>
          <span class="bdg bdg-e"><i class="fa fa-envelope" style="font-size:9px;"></i> Email</span>
        <?php endif; ?>
        <?php if($is_active): ?>
          <span class="bdg bdg-active"><i class="fa fa-circle" style="font-size:7px;"></i> Active</span>
        <?php else: ?>
          <span class="bdg bdg-inactive"><i class="fa fa-clock" style="font-size:9px;"></i> Inactive</span>
        <?php endif; ?>
      </div>

      <!-- Mini Stats -->
      <div class="st-stats">
        <div class="st-stat">
          <h4><?= $s['login_count'] ?></h4>
          <p>Logins</p>
        </div>
        <div class="st-stat">
          <h4><?= $s['test_count'] ?></h4>
          <p>Tests</p>
        </div>
        <div class="st-stat">
          <h4><?= $s['lecture_views'] ?></h4>
          <p>Lectures Watched</p>
        </div>
      </div>

      <!-- Profile Completion Progress -->
      <div class="prog-wrap">
        <div class="prog-head">
          <span>Profile Completion</span>
          <span style="color:<?= $pc_col ?>;"><?= $pc ?>%</span>
        </div>
        <div class="prog-bar">
          <div class="prog-fill" style="width:<?= $pc ?>%;background:<?= $pc_col ?>;"></div>
        </div>
      </div>

    </div><!-- /stcard-body -->

    <!-- Card Footer -->
    <div class="stcard-foot">
      <div class="st-joined">
        <i class="fa fa-calendar-plus" style="font-size:10px;"></i>
        Joined <?= date('d M Y', strtotime($s['created_at'])) ?>
      </div>
      <div class="st-last">
        <i class="fa fa-clock" style="font-size:10px;"></i>
        <?= time_ago($s['last_active']) ?>
      </div>
    </div>
  </div>
  <?php endwhile; ?>
  </div>

  <?php else: ?>
  <div class="box">
    <div class="empty-st">
      <i class="fa fa-user-slash"></i>
      <h4>No students found</h4>
      <p>Try adjusting your filters or
        <button onclick="openModal('addModal')"
          style="background:none;border:none;color:var(--primary);font-weight:700;cursor:pointer;font-size:13px;font-family:inherit;">
          add a new student
        </button>
      </p>
    </div>
  </div>
  <?php endif; ?>

  <!-- PAGINATION -->
  <?php if($total_pages>1): ?>
  <div class="pag">
    <?php if($page>1): ?>
      <a href="?<?= http_build_query(array_merge($_GET,['page'=>$page-1])) ?>">
        <i class="fa fa-chevron-left"></i>
      </a>
    <?php endif; ?>
    <?php for($i=max(1,$page-2);$i<=min($total_pages,$page+2);$i++): ?>
      <a href="?<?= http_build_query(array_merge($_GET,['page'=>$i])) ?>"
         class="<?= $i===$page?'active':'' ?>"><?= $i ?></a>
    <?php endfor; ?>
    <?php if($page<$total_pages): ?>
      <a href="?<?= http_build_query(array_merge($_GET,['page'=>$page+1])) ?>">
        <i class="fa fa-chevron-right"></i>
      </a>
    <?php endif; ?>
  </div>
  <?php endif; ?>

</div><!-- /main -->

<!-- ══ ADD MODAL ══ -->
<div class="modal-bg" id="addModal">
  <div class="modal">
    <div class="modal-header">
      <div class="modal-title"><i class="fa fa-user-plus"></i> Add New Student</div>
      <button class="modal-close" onclick="closeModal('addModal')"><i class="fa fa-xmark"></i></button>
    </div>
    <div class="modal-body">
      <?php if($add_error): ?>
      <div class="form-err"><i class="fa fa-circle-exclamation"></i><?= htmlspecialchars($add_error) ?></div>
      <?php endif; ?>
      <form method="POST" id="addForm">
        <input type="hidden" name="action" value="add">
        <div class="form-grid">
          <div class="fg full">
            <label>Full Name *</label>
            <input type="text" name="full_name" placeholder="e.g. Priya Sharma" required
                   value="<?= $add_error?htmlspecialchars($_POST['full_name']??''):'' ?>">
          </div>
          <div class="fg full">
            <label>Email Address *</label>
            <input type="email" name="email" placeholder="student@example.com" required
                   value="<?= $add_error?htmlspecialchars($_POST['email']??''):'' ?>">
          </div>
          <div class="fg full">
            <label>Password *</label>
            <input type="password" name="password" placeholder="Min 6 characters" minlength="6" required>
            <small>Student will use this to login</small>
          </div>
          <div class="fg full">
            <label>Branch *</label>
            <select name="branch" required>
              <option value="">Select branch...</option>
              <?php foreach($branches as $b): ?>
              <option value="<?= htmlspecialchars($b) ?>"
                <?= ($add_error&&($_POST['branch']??'')===$b)?'selected':'' ?>>
                <?= htmlspecialchars($b) ?>
              </option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="fg">
            <label>Year *</label>
            <select name="year" required>
              <option value="">Select...</option>
              <?php for($i=1;$i<=3;$i++): ?>
              <option value="<?= $i ?>" <?= ($add_error&&($_POST['year']??'')==$i)?'selected':'' ?>>
                Year <?= $i ?>
              </option>
              <?php endfor; ?>
            </select>
          </div>
          <div class="fg">
            <label>Semester *</label>
            <select name="semester" required>
              <option value="">Select...</option>
              <?php for($i=1;$i<=6;$i++): ?>
              <option value="<?= $i ?>" <?= ($add_error&&($_POST['semester']??'')==$i)?'selected':'' ?>>
                Semester <?= $i ?>
              </option>
              <?php endfor; ?>
            </select>
          </div>
        </div>
      </form>
    </div>
    <div class="modal-footer">
      <button type="button" class="btn btn-c" onclick="closeModal('addModal')">
        <i class="fa fa-xmark"></i> Cancel
      </button>
      <button type="submit" form="addForm" class="btn btn-p">
        <i class="fa fa-user-plus"></i> Add Student
      </button>
    </div>
  </div>
</div>

<!-- ══ EDIT MODAL ══ -->
<div class="modal-bg" id="editModal">
  <div class="modal">
    <div class="modal-header">
      <div class="modal-title"><i class="fa fa-user-pen"></i> Edit Student</div>
      <button class="modal-close" onclick="closeModal('editModal')"><i class="fa fa-xmark"></i></button>
    </div>
    <div class="modal-body">
      <form method="POST" id="editForm">
        <input type="hidden" name="action" value="edit">
        <input type="hidden" name="student_id" id="e_sid">
        <div class="form-grid">
          <div class="fg full">
            <label>Full Name *</label>
            <input type="text" name="full_name" id="e_name" required>
          </div>
          <div class="fg full">
            <label>Email Address *</label>
            <input type="email" name="email" id="e_email" required>
          </div>
          <div class="fg full">
            <label>New Password</label>
            <input type="password" name="password" placeholder="Leave blank to keep current" minlength="6">
            <small>Leave blank to keep existing password</small>
          </div>
          <div class="fg full">
            <label>Branch *</label>
            <select name="branch" id="e_branch" required>
              <?php foreach($branches as $b): ?>
              <option value="<?= htmlspecialchars($b) ?>"><?= htmlspecialchars($b) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="fg">
            <label>Year *</label>
            <select name="year" id="e_year" required>
              <?php for($i=1;$i<=3;$i++): ?>
              <option value="<?= $i ?>">Year <?= $i ?></option>
              <?php endfor; ?>
            </select>
          </div>
          <div class="fg">
            <label>Semester *</label>
            <select name="semester" id="e_sem" required>
              <?php for($i=1;$i<=6;$i++): ?>
              <option value="<?= $i ?>">Semester <?= $i ?></option>
              <?php endfor; ?>
            </select>
          </div>
        </div>
      </form>
    </div>
    <div class="modal-footer">
      <button type="button" class="btn btn-c" onclick="closeModal('editModal')">
        <i class="fa fa-xmark"></i> Cancel
      </button>
      <button type="submit" form="editForm" class="btn btn-p">
        <i class="fa fa-floppy-disk"></i> Save Changes
      </button>
    </div>
  </div>
</div>

<script>
// ── SIDEBAR ──────────────────────────────────────────
function toggleSB(){
    document.getElementById('sb').classList.toggle('open');
    document.getElementById('ov').classList.toggle('active');
}
function closeSB(){
    document.getElementById('sb').classList.remove('open');
    document.getElementById('ov').classList.remove('active');
}

// ── MODALS ───────────────────────────────────────────
function openModal(id){ document.getElementById(id).classList.add('show'); }
function closeModal(id){ document.getElementById(id).classList.remove('show'); }

function openEditModal(s){
    document.getElementById('e_sid').value    = s.student_id;
    document.getElementById('e_name').value   = s.full_name;
    document.getElementById('e_email').value  = s.email;
    document.getElementById('e_branch').value = s.branch;
    document.getElementById('e_year').value   = s.year;
    document.getElementById('e_sem').value    = s.semester;
    openModal('editModal');
}

// Close modal on backdrop click
['addModal','editModal'].forEach(id=>{
    document.getElementById(id).addEventListener('click', e=>{
        if(e.target === document.getElementById(id)) closeModal(id);
    });
});

// Auto-open add modal if there's a validation error
<?php if($add_error): ?>
openModal('addModal');
<?php endif; ?>

// ── CHARTS ───────────────────────────────────────────
const C = {
    dark:'#223148', primary:'#2f486d', cream:'#f3eae0', taupe:'#d2c7b8',
    success:'#3d8c5f', warning:'#c47c2a',
    palette:['#223148','#2f486d','#3d6645','#c47c2a','#d2c7b8','#7b3f6b','#5a4a8a']
};
const tipOpts = {
    plugins:{
        tooltip:{backgroundColor:C.dark,titleColor:C.cream,bodyColor:C.taupe,padding:10,cornerRadius:8}
    }
};

// Branch Bar Chart
new Chart(document.getElementById('branchChart'), {
    type:'bar',
    data:{
        labels: <?= json_encode(array_column($branch_chart,'branch')) ?>,
        datasets:[{
            data: <?= json_encode(array_column($branch_chart,'c')) ?>,
            backgroundColor: C.palette,
            borderRadius: 8,
            borderSkipped: false
        }]
    },
    options:{
        responsive:true, maintainAspectRatio:false, ...tipOpts,
        plugins:{...tipOpts.plugins, legend:{display:false}},
        scales:{
            y:{beginAtZero:true, grid:{color:'rgba(0,0,0,.04)'}, ticks:{font:{size:10}}},
            x:{grid:{display:false}, ticks:{font:{size:9}, maxRotation:15}}
        }
    }
});

// Semester Doughnut Chart
new Chart(document.getElementById('semChart'), {
    type:'doughnut',
    data:{
        labels: <?= json_encode(array_map(fn($r)=>'Semester '.$r['semester'], $sem_chart)) ?>,
        datasets:[{
            data: <?= json_encode(array_column($sem_chart,'c')) ?>,
            backgroundColor: C.palette,
            borderWidth: 0,
            hoverOffset: 6
        }]
    },
    options:{
        responsive:true, maintainAspectRatio:false, ...tipOpts,
        plugins:{
            ...tipOpts.plugins,
            legend:{display:true, position:'bottom', labels:{boxWidth:9,padding:10,font:{size:10},usePointStyle:true}}
        },
        cutout:'65%'
    }
});
</script>
</body>
</html>