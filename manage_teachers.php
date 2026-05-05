<?php
ini_set('display_errors',1); error_reporting(E_ALL);
session_start(); require_once "../config.php";
$admin_name = $_SESSION['admin_name'] ?? "Admin";

// ── DELETE ─────────────────────────────────────────────────────────────
if(isset($_GET['delete'])){
    $tid = (int)$_GET['delete'];
    mysqli_query($conn,"DELETE FROM teachers WHERE teacher_id=$tid");
    mysqli_query($conn,"INSERT INTO admin_activity_log (action) VALUES ('Admin deleted teacher ID: $tid')");
    header("Location: manage_teachers.php"); exit;
}

// ── EDIT SAVE ──────────────────────────────────────────────────────────
if($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['edit_teacher'])){
    $tid   = (int)$_POST['teacher_id'];
    $name  = mysqli_real_escape_string($conn, trim($_POST['full_name']));
    $email = mysqli_real_escape_string($conn, trim($_POST['email']));
    $dept  = mysqli_real_escape_string($conn, trim($_POST['department']));
    $dname = mysqli_real_escape_string($conn, trim($_POST['display_name']));
    $exp   = (int)$_POST['exp'];
    mysqli_query($conn,"UPDATE teachers SET full_name='$name',email='$email',department='$dept',display_name='$dname',teaching_experience_years=$exp WHERE teacher_id=$tid");
    mysqli_query($conn,"INSERT INTO admin_activity_log (action) VALUES ('Admin updated teacher ID: $tid')");
    header("Location: manage_teachers.php?msg=updated"); exit;
}

// ── FILTERS & PAGINATION ───────────────────────────────────────────────
$search   = trim($_GET['search']     ?? '');
$f_dept   = trim($_GET['department'] ?? '');
$limit    = 12;
$page     = max(1,(int)($_GET['page'] ?? 1));
$offset   = ($page-1)*$limit;

$where = "1=1";
if($search!==''){
    $like = "%".mysqli_real_escape_string($conn,$search)."%";
    $where .= " AND (t.full_name LIKE '$like' OR t.email LIKE '$like' OR t.department LIKE '$like' OR t.subject_expertise LIKE '$like')";
}
if($f_dept!=='') $where .= " AND t.department='".mysqli_real_escape_string($conn,$f_dept)."'";

$total_rows  = mysqli_fetch_assoc(mysqli_query($conn,"SELECT COUNT(*) AS c FROM teachers t WHERE $where"))['c'] ?? 0;
$total_pages = max(1, ceil($total_rows/$limit));

$teachers_res = mysqli_query($conn,
    "SELECT t.*,
        (SELECT COUNT(*) FROM materials  WHERE teacher_id=t.teacher_id AND status='approved') AS mat_count,
        (SELECT COUNT(*) FROM lectures   WHERE teacher_id=t.teacher_id AND status='approved') AS lec_count,
        (SELECT COUNT(*) FROM teacher_subscriptions WHERE teacher_id=t.teacher_id) AS subscribers,
        (SELECT AVG(rating) FROM teacher_ratings WHERE teacher_id=t.teacher_id) AS avg_rating
     FROM teachers t WHERE $where ORDER BY t.created_at DESC LIMIT $limit OFFSET $offset");

// ── STATS ──────────────────────────────────────────────────────────────
$total_teachers = mysqli_fetch_assoc(mysqli_query($conn,"SELECT COUNT(*) AS t FROM teachers"))['t'] ?? 0;
$total_content  = mysqli_fetch_assoc(mysqli_query($conn,
    "SELECT (SELECT COUNT(*) FROM materials WHERE status='approved')+(SELECT COUNT(*) FROM lectures WHERE status='approved') AS t"))['t'] ?? 0;
$total_subs     = mysqli_fetch_assoc(mysqli_query($conn,"SELECT COUNT(*) AS t FROM teacher_subscriptions"))['t'] ?? 0;
$google_auth    = mysqli_fetch_assoc(mysqli_query($conn,"SELECT COUNT(*) AS t FROM teachers WHERE auth_type='google'"))['t'] ?? 0;

// Departments list
$departments = [];
$dq = mysqli_query($conn,"SELECT DISTINCT department FROM teachers WHERE department!='' ORDER BY department");
while($r=mysqli_fetch_assoc($dq)) $departments[] = $r['department'];

// Top teachers by content for chart
$top_chart = [];
$tcq = mysqli_query($conn,
    "SELECT t.full_name,
        (SELECT COUNT(*) FROM materials WHERE teacher_id=t.teacher_id AND status='approved') AS mats,
        (SELECT COUNT(*) FROM lectures  WHERE teacher_id=t.teacher_id AND status='approved') AS lecs
     FROM teachers t ORDER BY (mats+lecs) DESC LIMIT 6");
while($r=mysqli_fetch_assoc($tcq)) $top_chart[] = $r;

// Dept distribution
$dept_chart = [];
$dcq = mysqli_query($conn,"SELECT department, COUNT(*) AS c FROM teachers WHERE department!='' GROUP BY department ORDER BY c DESC");
while($r=mysqli_fetch_assoc($dcq)) $dept_chart[] = $r;

// Edit modal
$edit_teacher = null;
if(isset($_GET['edit'])){
    $edit_teacher = mysqli_fetch_assoc(mysqli_query($conn,
        "SELECT * FROM teachers WHERE teacher_id=".(int)$_GET['edit']));
}

function star_rating($rating){
    if(!$rating) return '<span style="color:var(--muted);font-size:11px;">No ratings</span>';
    $r = round((float)$rating, 1);
    $stars = '';
    for($i=1;$i<=5;$i++) $stars .= $i<=$r ? '★' : '☆';
    return "<span style='color:#c47c2a;font-size:13px;'>$stars</span> <span style='font-size:11px;color:var(--muted);'>$r</span>";
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<title>PolyTeach — Manage Teachers</title>
<link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<style>
:root{--dark:#223148;--primary:#2f486d;--cream:#f3eae0;--taupe:#d2c7b8;--white:#fff;--text:#1a2535;--muted:#6b7a8d;--success:#3d8c5f;--warning:#c47c2a;--danger:#b84040;--sw:265px;}
*{margin:0;padding:0;box-sizing:border-box;font-family:'Poppins',sans-serif;}
body{display:flex;background:var(--cream);color:var(--text);min-height:100vh;}
.overlay{display:none;position:fixed;inset:0;background:rgba(0,0,0,.5);z-index:900;backdrop-filter:blur(2px);}
.overlay.active{display:block;}
/* SIDEBAR */
.sidebar{width:var(--sw);min-height:100vh;background:var(--dark);position:fixed;top:0;left:0;z-index:1000;display:flex;flex-direction:column;transition:transform .3s;overflow-y:auto;scrollbar-width:thin;scrollbar-color:var(--primary) transparent;}
.sidebar::-webkit-scrollbar{width:4px;}.sidebar::-webkit-scrollbar-thumb{background:var(--primary);border-radius:4px;}
.sb-head{padding:26px 22px 20px;border-bottom:1px solid rgba(255,255,255,.07);display:flex;align-items:center;gap:13px;background:rgba(0,0,0,.25);flex-shrink:0;}
.sb-logo{width:42px;height:42px;border-radius:10px;object-fit:cover;border:2px solid rgba(255,255,255,.15);}
.sb-logo-icon{width:42px;height:42px;border-radius:10px;background:var(--primary);display:none;align-items:center;justify-content:center;font-size:20px;color:var(--cream);}
.sb-name{font-size:18px;font-weight:800;color:#fff;}.sb-role{font-size:9px;color:var(--taupe);text-transform:uppercase;letter-spacing:1.2px;font-weight:600;}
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
/* MAIN */
.main{margin-left:var(--sw);width:calc(100% - var(--sw));padding:28px 32px;min-height:100vh;}
.topbar{display:flex;justify-content:space-between;align-items:center;margin-bottom:24px;gap:12px;flex-wrap:wrap;}
.topbar-l{display:flex;align-items:center;gap:14px;}
.menu-btn{display:none;width:38px;height:38px;border:none;background:var(--white);border-radius:10px;box-shadow:0 2px 8px rgba(0,0,0,.1);cursor:pointer;font-size:16px;color:var(--dark);align-items:center;justify-content:center;}
.pg-title{font-size:22px;font-weight:800;color:var(--dark);}.pg-title em{font-style:normal;color:var(--primary);}
.welcome-pill{background:var(--white);border:1px solid var(--taupe);padding:7px 16px;border-radius:50px;font-size:13px;font-weight:600;color:var(--dark);}
.welcome-pill em{font-style:normal;color:var(--primary);}
/* STATS */
.stat-row{display:grid;grid-template-columns:repeat(4,1fr);gap:14px;margin-bottom:20px;}
.sc{background:var(--white);border-radius:14px;padding:18px 16px;display:flex;align-items:center;gap:13px;box-shadow:0 3px 14px rgba(34,49,72,.07);border:1px solid rgba(210,199,184,.35);transition:transform .2s;}
.sc:hover{transform:translateY(-2px);}
.sc-icon{width:46px;height:46px;border-radius:12px;display:flex;align-items:center;justify-content:center;font-size:18px;flex-shrink:0;}
.ic-d{background:var(--dark);color:var(--cream);}.ic-p{background:var(--primary);color:var(--cream);}
.ic-t{background:var(--taupe);color:var(--dark);}.ic-s{background:#d6ede2;color:var(--success);}
.sc-info h3{font-size:24px;font-weight:800;color:var(--dark);line-height:1;}
.sc-info p{font-size:11.5px;color:var(--muted);font-weight:500;margin-top:2px;}
/* CHARTS */
.g2{display:grid;grid-template-columns:1.6fr 1fr;gap:18px;margin-bottom:20px;}
.box{background:var(--white);border-radius:15px;padding:20px;box-shadow:0 3px 16px rgba(34,49,72,.07);border:1px solid rgba(210,199,184,.3);}
.sh{font-size:13px;font-weight:700;color:var(--dark);display:flex;align-items:center;gap:9px;margin-bottom:14px;padding-bottom:9px;border-bottom:2px solid var(--taupe);}
.sh i{color:var(--primary);}
.cw{height:200px;position:relative;}
/* FILTER */
.filter-bar{background:var(--white);border-radius:13px;padding:16px 20px;margin-bottom:18px;display:flex;gap:10px;align-items:center;flex-wrap:wrap;box-shadow:0 2px 10px rgba(34,49,72,.06);border:1px solid rgba(210,199,184,.3);}
.filter-bar input,.filter-bar select{padding:9px 13px;border:1px solid var(--taupe);border-radius:9px;font-size:13px;color:var(--text);background:var(--white);font-family:'Poppins',sans-serif;outline:none;transition:border-color .2s;}
.filter-bar input:focus,.filter-bar select:focus{border-color:var(--primary);}
.filter-bar input[type=text]{flex:1;min-width:220px;}
.btn{padding:9px 18px;border:none;border-radius:9px;font-size:13px;font-weight:600;cursor:pointer;display:inline-flex;align-items:center;gap:7px;text-decoration:none;transition:all .2s;font-family:'Poppins',sans-serif;}
.btn-p{background:var(--primary);color:#fff;}.btn-p:hover{background:var(--dark);}
.btn-c{background:var(--taupe);color:var(--dark);}.btn-c:hover{background:#c0b4a4;}
/* TEACHER CARDS GRID */
.tc-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(310px,1fr));gap:16px;margin-bottom:20px;}
.tc{background:var(--white);border-radius:15px;padding:20px;box-shadow:0 3px 16px rgba(34,49,72,.07);border:1px solid rgba(210,199,184,.3);transition:transform .2s,box-shadow .2s;}
.tc:hover{transform:translateY(-3px);box-shadow:0 8px 26px rgba(34,49,72,.12);}
.tc-top{display:flex;align-items:flex-start;gap:13px;margin-bottom:14px;}
.tc-ava{width:52px;height:52px;border-radius:13px;object-fit:cover;border:3px solid var(--taupe);flex-shrink:0;}
.tc-ava-ph{width:52px;height:52px;border-radius:13px;background:var(--primary);display:flex;align-items:center;justify-content:center;font-size:20px;font-weight:800;color:#fff;border:3px solid rgba(47,72,109,.3);flex-shrink:0;}
.tc-name{font-size:14px;font-weight:700;color:var(--dark);}
.tc-disp{font-size:11.5px;color:var(--primary);font-weight:600;}
.tc-dept{font-size:11px;color:var(--muted);margin-top:2px;}
.tc-actions{margin-left:auto;display:flex;gap:6px;}
.act-btn{width:30px;height:30px;border-radius:7px;border:none;display:flex;align-items:center;justify-content:center;cursor:pointer;font-size:12px;text-decoration:none;transition:all .2s;flex-shrink:0;}
.ae{background:rgba(47,72,109,.1);color:var(--primary);}.ae:hover{background:var(--primary);color:#fff;}
.ad{background:rgba(184,64,64,.1);color:var(--danger);}.ad:hover{background:var(--danger);color:#fff;}
.tc-stats{display:grid;grid-template-columns:repeat(3,1fr);gap:8px;margin-bottom:12px;}
.tc-stat{background:var(--cream);border-radius:9px;padding:9px 8px;text-align:center;}
.tc-stat h4{font-size:17px;font-weight:800;color:var(--dark);}
.tc-stat p{font-size:10px;color:var(--muted);font-weight:500;margin-top:1px;}
.tc-tags{display:flex;flex-wrap:wrap;gap:5px;margin-bottom:10px;}
.tc-tag{font-size:10px;background:rgba(47,72,109,.08);color:var(--primary);padding:3px 8px;border-radius:6px;font-weight:600;}
.tc-foot{display:flex;justify-content:space-between;align-items:center;padding-top:10px;border-top:1px solid rgba(210,199,184,.35);}
.tc-email{font-size:11px;color:var(--muted);display:flex;align-items:center;gap:5px;}
.tc-join{font-size:10.5px;color:var(--muted);}
/* BADGE */
.bdg{display:inline-block;padding:2px 9px;border-radius:20px;font-size:10px;font-weight:700;}
.bdg-g{background:#d6ede2;color:var(--success);}
.bdg-e{background:rgba(47,72,109,.12);color:var(--primary);}
/* PAGINATION */
.pag{display:flex;gap:6px;justify-content:center;margin-top:8px;flex-wrap:wrap;}
.pag a{padding:7px 13px;border-radius:8px;text-decoration:none;font-size:13px;font-weight:600;background:var(--white);color:var(--primary);border:1px solid var(--taupe);transition:all .2s;}
.pag a.active{background:var(--dark);color:#fff;border-color:var(--dark);}
.pag a:hover:not(.active){background:var(--cream);}
/* MODAL */
.modal-bg{display:none;position:fixed;inset:0;background:rgba(0,0,0,.55);z-index:2000;backdrop-filter:blur(3px);align-items:center;justify-content:center;padding:20px;}
.modal-bg.show{display:flex;}
.modal{background:var(--white);border-radius:18px;padding:30px;width:100%;max-width:540px;box-shadow:0 20px 60px rgba(0,0,0,.2);max-height:90vh;overflow-y:auto;}
.modal h2{font-size:18px;font-weight:800;color:var(--dark);margin-bottom:20px;display:flex;align-items:center;gap:10px;}
.modal h2 i{color:var(--primary);}
.form-row{display:grid;grid-template-columns:1fr 1fr;gap:14px;margin-bottom:14px;}
.form-group{display:flex;flex-direction:column;gap:6px;}
.form-group label{font-size:12px;font-weight:700;color:var(--dark);}
.form-group input,.form-group select{padding:10px 13px;border:1px solid var(--taupe);border-radius:9px;font-size:13px;font-family:'Poppins',sans-serif;color:var(--text);outline:none;transition:border-color .2s;background:var(--white);}
.form-group input:focus,.form-group select:focus{border-color:var(--primary);}
.modal-btns{display:flex;gap:10px;justify-content:flex-end;margin-top:20px;}
/* TOAST */
.toast{position:fixed;bottom:24px;right:24px;background:var(--dark);color:#fff;padding:12px 20px;border-radius:10px;font-size:13px;font-weight:600;z-index:9999;transform:translateY(80px);opacity:0;transition:all .3s;display:flex;align-items:center;gap:9px;}
.toast.show{transform:translateY(0);opacity:1;}
/* EMPTY */
.empty-st{text-align:center;padding:55px 20px;color:var(--muted);}
.empty-st i{font-size:44px;opacity:.28;display:block;margin-bottom:12px;}
.empty-st h4{font-size:15px;font-weight:700;color:var(--dark);}
/* RESPONSIVE */
@media(max-width:1100px){.stat-row{grid-template-columns:repeat(2,1fr);}.g2{grid-template-columns:1fr;}}
@media(max-width:900px){.menu-btn{display:flex !important;}.sidebar{transform:translateX(-100%);}.sidebar.open{transform:translateX(0);}.main{margin-left:0;width:100%;padding:18px 16px;}}
@media(max-width:600px){.stat-row{grid-template-columns:1fr 1fr;}.filter-bar{flex-direction:column;}.tc-grid{grid-template-columns:1fr;}.form-row{grid-template-columns:1fr;}}
</style>
</head>
<body>
<div class="overlay" id="ov" onclick="closeSB()"></div>

<!-- SIDEBAR -->
<div class="sidebar" id="sb">
  <div class="sb-head">
    <img src="../logo.jpeg" alt="Logo" class="sb-logo" onerror="this.style.display='none';this.nextElementSibling.style.display='flex';">
    <div class="sb-logo-icon"><i class="fa fa-graduation-cap"></i></div>
    <div><div class="sb-name">PolyTeach</div><div class="sb-role">Admin Panel</div></div>
  </div>
  <div class="sb-nav">
    <div class="sb-sect">Main</div>
    <a href="dashboard.php"><i class="fa fa-gauge-high"></i> Dashboard</a>
    <div class="sb-sect">Management</div>
    <a href="manage_teachers.php" class="active"><i class="fa fa-chalkboard-teacher"></i> Teachers</a>
    <a href="manage_students.php"><i class="fa fa-user-graduate"></i> Students</a>
    <a href="manage_tests.php"><i class="fa fa-file-circle-check"></i> Tests</a>
    <div class="sb-sect">Content</div>
    <a href="study_materials.php"><i class="fa fa-book-open"></i> Content</a>
    <a href="content_overview.php"><i class="fa fa-chart-pie"></i> Content Overview</a>
    <div class="sb-sect">System</div>
    <a href="notifications.php"><i class="fa fa-bell"></i> Notifications</a>
    <a href="activity_log.php"><i class="fa fa-clock-rotate-left"></i> Activity Log</a>
  </div>
  <div class="sb-foot"><a href="logout.php"><i class="fa fa-right-from-bracket"></i> Logout</a></div>
</div>

<!-- MAIN -->
<div class="main">
  <div class="topbar">
    <div class="topbar-l">
      <button class="menu-btn" onclick="toggleSB()"><i class="fa fa-bars"></i></button>
      <div class="pg-title">Manage <em>Teachers</em></div>
    </div>
    <div class="welcome-pill">👋 Welcome, <em><?= htmlspecialchars($admin_name) ?></em></div>
  </div>

  <?php if(isset($_GET['msg'])): ?>
  <div id="toast" class="toast show"><i class="fa fa-circle-check"></i> Teacher updated successfully!</div>
  <script>setTimeout(()=>document.getElementById('toast').classList.remove('show'),3000);</script>
  <?php endif; ?>

  <!-- STATS -->
  <div class="stat-row">
    <div class="sc"><div class="sc-icon ic-d"><i class="fa fa-chalkboard-teacher"></i></div><div class="sc-info"><h3><?= $total_teachers ?></h3><p>Total Teachers</p></div></div>
    <div class="sc"><div class="sc-icon ic-p"><i class="fa fa-layer-group"></i></div><div class="sc-info"><h3><?= $total_content ?></h3><p>Total Content Uploaded</p></div></div>
    <div class="sc"><div class="sc-icon ic-s"><i class="fa fa-bell"></i></div><div class="sc-info"><h3><?= $total_subs ?></h3><p>Total Subscriptions</p></div></div>
    <div class="sc"><div class="sc-icon ic-t"><i class="fab fa-google"></i></div><div class="sc-info"><h3><?= $google_auth ?></h3><p>Google Auth Teachers</p></div></div>
  </div>

  <!-- CHARTS -->
  <div class="g2">
    <div class="box">
      <div class="sh"><i class="fa fa-trophy"></i> Content Uploaded per Teacher</div>
      <div class="cw"><canvas id="teacherChart"></canvas></div>
    </div>
    <div class="box">
      <div class="sh"><i class="fa fa-building-columns"></i> Teachers by Department</div>
      <div class="cw"><canvas id="deptChart"></canvas></div>
    </div>
  </div>

  <!-- FILTERS -->
  <form method="GET" class="filter-bar">
    <input type="text" name="search" placeholder="Search name, email, subject..." value="<?= htmlspecialchars($search) ?>">
    <select name="department">
      <option value="">All Departments</option>
      <?php foreach($departments as $d): ?>
      <option value="<?= htmlspecialchars($d) ?>" <?= $f_dept===$d?'selected':'' ?>><?= htmlspecialchars($d) ?></option>
      <?php endforeach; ?>
    </select>
    <button type="submit" class="btn btn-p"><i class="fa fa-filter"></i> Filter</button>
    <a href="manage_teachers.php" class="btn btn-c"><i class="fa fa-rotate"></i> Reset</a>
    <span style="margin-left:auto;font-size:12px;color:var(--muted);font-weight:600;"><?= $total_rows ?> teachers</span>
  </form>

  <!-- TEACHER CARDS -->
  <?php if(mysqli_num_rows($teachers_res)>0): ?>
  <div class="tc-grid">
  <?php while($t=mysqli_fetch_assoc($teachers_res)):
    $initials = strtoupper(substr($t['full_name'],0,1));
    $tags = array_filter(array_map('trim', explode(',', $t['specialization_tags']??'')));
    $tags = array_slice($tags,0,3);
  ?>
  <div class="tc">
    <div class="tc-top">
      <?php if($t['profile_picture']): ?>
      <img src="<?= htmlspecialchars($t['profile_picture']) ?>" class="tc-ava" onerror="this.style.display='none';this.nextElementSibling.style.display='flex';">
      <div class="tc-ava-ph" style="display:none;"><?= $initials ?></div>
      <?php else: ?>
      <div class="tc-ava-ph"><?= $initials ?></div>
      <?php endif; ?>
      <div style="flex:1;min-width:0;">
        <div class="tc-name"><?= htmlspecialchars($t['full_name']) ?></div>
        <?php if($t['display_name']): ?><div class="tc-disp"><?= htmlspecialchars($t['display_name']) ?></div><?php endif; ?>
        <div class="tc-dept"><?= htmlspecialchars($t['department'] ?: 'No Department') ?></div>
        <div style="margin-top:4px;"><?= star_rating($t['avg_rating']) ?></div>
      </div>
      <div class="tc-actions">
        <a href="?edit=<?= $t['teacher_id'] ?>&<?= http_build_query(['search'=>$search,'department'=>$f_dept,'page'=>$page]) ?>" class="act-btn ae" title="Edit"><i class="fa fa-pen"></i></a>
        <a href="?delete=<?= $t['teacher_id'] ?>" class="act-btn ad" title="Delete" onclick="return confirm('Delete teacher <?= htmlspecialchars($t['full_name']) ?>?')"><i class="fa fa-trash"></i></a>
      </div>
    </div>

    <div class="tc-stats">
      <div class="tc-stat"><h4><?= $t['mat_count'] ?></h4><p>Materials</p></div>
      <div class="tc-stat"><h4><?= $t['lec_count'] ?></h4><p>Lectures</p></div>
      <div class="tc-stat"><h4><?= $t['subscribers'] ?></h4><p>Subscribers</p></div>
    </div>

    <?php if(!empty($tags)): ?>
    <div class="tc-tags">
      <?php foreach($tags as $tag): ?><span class="tc-tag"><?= htmlspecialchars($tag) ?></span><?php endforeach; ?>
      <?php if($t['teaching_experience_years']): ?><span class="tc-tag"><i class="fa fa-clock"></i> <?= $t['teaching_experience_years'] ?>yr exp</span><?php endif; ?>
    </div>
    <?php endif; ?>

    <div class="tc-foot">
      <div class="tc-email"><i class="fa fa-envelope"></i><?= htmlspecialchars($t['email']) ?></div>
      <div style="display:flex;align-items:center;gap:6px;">
        <?php if($t['auth_type']==='google'): ?>
        <span class="bdg bdg-g"><i class="fab fa-google"></i></span>
        <?php else: ?>
        <span class="bdg bdg-e"><i class="fa fa-envelope"></i></span>
        <?php endif; ?>
        <span class="tc-join"><?= date('M Y',strtotime($t['created_at'])) ?></span>
      </div>
    </div>
  </div>
  <?php endwhile; ?>
  </div>
  <?php else: ?>
  <div style="background:var(--white);border-radius:15px;padding:22px;box-shadow:0 3px 16px rgba(34,49,72,.07);border:1px solid rgba(210,199,184,.3);">
    <div class="empty-st"><i class="fa fa-chalkboard-teacher"></i><h4>No teachers found</h4><p style="margin-top:6px;font-size:12.5px;">Try adjusting your search filters</p></div>
  </div>
  <?php endif; ?>

  <?php if($total_pages>1): ?>
  <div class="pag">
    <?php if($page>1): ?><a href="?<?= http_build_query(array_merge($_GET,['page'=>$page-1])) ?>"><i class="fa fa-chevron-left"></i></a><?php endif; ?>
    <?php for($i=max(1,$page-2);$i<=min($total_pages,$page+2);$i++): ?>
    <a href="?<?= http_build_query(array_merge($_GET,['page'=>$i])) ?>" class="<?= $i===$page?'active':'' ?>"><?= $i ?></a>
    <?php endfor; ?>
    <?php if($page<$total_pages): ?><a href="?<?= http_build_query(array_merge($_GET,['page'=>$page+1])) ?>"><i class="fa fa-chevron-right"></i></a><?php endif; ?>
  </div>
  <?php endif; ?>
</div>

<!-- EDIT MODAL -->
<?php if($edit_teacher): ?>
<div class="modal-bg show" id="editModal">
  <div class="modal">
    <h2><i class="fa fa-user-pen"></i> Edit Teacher</h2>
    <form method="POST">
      <input type="hidden" name="edit_teacher" value="1">
      <input type="hidden" name="teacher_id" value="<?= $edit_teacher['teacher_id'] ?>">
      <div class="form-row">
        <div class="form-group">
          <label>Full Name</label>
          <input type="text" name="full_name" value="<?= htmlspecialchars($edit_teacher['full_name']) ?>" required>
        </div>
        <div class="form-group">
          <label>Display Name</label>
          <input type="text" name="display_name" value="<?= htmlspecialchars($edit_teacher['display_name']??'') ?>">
        </div>
        <div class="form-group" style="grid-column:1/-1;">
          <label>Email</label>
          <input type="email" name="email" value="<?= htmlspecialchars($edit_teacher['email']) ?>" required>
        </div>
        <div class="form-group">
          <label>Department</label>
          <select name="department">
            <option value="">Select...</option>
            <?php
            $depts_all = ['Computer Engineering','Electronics and Telecommunication','Mechanical Engineering','Electrical Engineering','Civil Engineering'];
            foreach($depts_all as $d):
            ?>
            <option value="<?= htmlspecialchars($d) ?>" <?= $edit_teacher['department']===$d?'selected':'' ?>><?= htmlspecialchars($d) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="form-group">
          <label>Experience (Years)</label>
          <input type="number" name="exp" min="0" max="50" value="<?= $edit_teacher['teaching_experience_years'] ?? 0 ?>">
        </div>
      </div>
      <div class="modal-btns">
        <a href="manage_teachers.php" class="btn btn-c"><i class="fa fa-xmark"></i> Cancel</a>
        <button type="submit" class="btn btn-p"><i class="fa fa-floppy-disk"></i> Save Changes</button>
      </div>
    </form>
  </div>
</div>
<?php endif; ?>

<script>
function toggleSB(){document.getElementById('sb').classList.toggle('open');document.getElementById('ov').classList.toggle('active');}
function closeSB(){document.getElementById('sb').classList.remove('open');document.getElementById('ov').classList.remove('active');}

const C={dark:'#223148',primary:'#2f486d',cream:'#f3eae0',taupe:'#d2c7b8',success:'#3d8c5f',warning:'#c47c2a'};
const tipOpts={plugins:{tooltip:{backgroundColor:C.dark,titleColor:C.cream,bodyColor:C.taupe,padding:10,cornerRadius:8}}};

// Teacher content bar
const tcNames = <?= json_encode(array_column($top_chart,'full_name')) ?>;
const tcMats  = <?= json_encode(array_column($top_chart,'mats')) ?>;
const tcLecs  = <?= json_encode(array_column($top_chart,'lecs')) ?>;
new Chart(document.getElementById('teacherChart'),{
  type:'bar',
  data:{
    labels:tcNames,
    datasets:[
      {label:'Materials',data:tcMats,backgroundColor:C.primary,borderRadius:5,borderSkipped:false},
      {label:'Lectures', data:tcLecs,backgroundColor:C.taupe,  borderRadius:5,borderSkipped:false}
    ]
  },
  options:{responsive:true,maintainAspectRatio:false,...tipOpts,
    plugins:{...tipOpts.plugins,legend:{display:true,position:'top',labels:{boxWidth:9,padding:10,font:{size:10},usePointStyle:true}}},
    scales:{y:{beginAtZero:true,stacked:false,grid:{color:'rgba(0,0,0,.04)'},ticks:{font:{size:10}}},x:{grid:{display:false},ticks:{font:{size:9},maxRotation:15}}}}
});

// Dept doughnut
new Chart(document.getElementById('deptChart'),{
  type:'doughnut',
  data:{
    labels:<?= json_encode(array_column($dept_chart,'department')) ?>,
    datasets:[{data:<?= json_encode(array_column($dept_chart,'c')) ?>,backgroundColor:[C.dark,C.primary,'#3d6645',C.warning,C.taupe],borderWidth:0,hoverOffset:5}]
  },
  options:{responsive:true,maintainAspectRatio:false,...tipOpts,
    plugins:{...tipOpts.plugins,legend:{display:true,position:'bottom',labels:{boxWidth:9,padding:8,font:{size:9},usePointStyle:true}}}}
});
</script>
</body>
</html>