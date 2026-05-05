<?php
ini_set('display_errors',1); error_reporting(E_ALL);
session_start(); require_once "../config.php";
$admin_name = $_SESSION['admin_name'] ?? "Admin";

// ── Filters ─────────────────────────────────────────────────────────────
$f_type   = trim($_GET['type']   ?? '');
$f_user   = trim($_GET['user']   ?? '');
$f_date   = trim($_GET['date']   ?? '');
$f_search = trim($_GET['search'] ?? '');

$limit  = 20;
$page   = max(1, (int)($_GET['page'] ?? 1));
$offset = ($page - 1) * $limit;

// ── Summary Stats ───────────────────────────────────────────────────────
$total_admin_logs   = mysqli_fetch_assoc(mysqli_query($conn,"SELECT COUNT(*) AS t FROM admin_activity_log"))['t'] ?? 0;
$total_student_logs = mysqli_fetch_assoc(mysqli_query($conn,"SELECT COUNT(*) AS t FROM student_activity_log"))['t'] ?? 0;

$today_admin = mysqli_fetch_assoc(mysqli_query($conn,
    "SELECT COUNT(*) AS t FROM admin_activity_log WHERE DATE(created_at)=CURDATE()"))['t'] ?? 0;
$today_student = mysqli_fetch_assoc(mysqli_query($conn,
    "SELECT COUNT(*) AS t FROM student_activity_log WHERE DATE(created_at)=CURDATE()"))['t'] ?? 0;

$active_7d = mysqli_fetch_assoc(mysqli_query($conn,
    "SELECT COUNT(DISTINCT student_id) AS t FROM student_activity_log WHERE created_at >= NOW() - INTERVAL 7 DAY"))['t'] ?? 0;

// ── Activity type counts ────────────────────────────────────────────────
$type_counts = [];
$tq = mysqli_query($conn,"SELECT activity_type, COUNT(*) AS c FROM student_activity_log GROUP BY activity_type ORDER BY c DESC");
while($r = mysqli_fetch_assoc($tq)) $type_counts[$r['activity_type']] = (int)$r['c'];

// ── Daily activity (last 7 days) ────────────────────────────────────────
$daily_labels = []; $daily_student = []; $daily_admin = [];
for($i=6;$i>=0;$i--){
    $date  = date('Y-m-d', strtotime("-$i days"));
    $daily_labels[]  = date('D d', strtotime($date));
    $daily_student[] = (int)(mysqli_fetch_assoc(mysqli_query($conn,
        "SELECT COUNT(*) AS c FROM student_activity_log WHERE DATE(created_at)='$date'"))['c'] ?? 0);
    $daily_admin[]   = (int)(mysqli_fetch_assoc(mysqli_query($conn,
        "SELECT COUNT(*) AS c FROM admin_activity_log WHERE DATE(created_at)='$date'"))['c'] ?? 0);
}

// ── BUILD UNIFIED LOG QUERY ─────────────────────────────────────────────
// We'll UNION admin_activity_log + student_activity_log into one sorted feed

$admin_where = "1=1";
$student_where = "1=1";

if($f_date !== ""){
    $safe_date = mysqli_real_escape_string($conn, $f_date);
    $admin_where   .= " AND DATE(a.created_at)='$safe_date'";
    $student_where .= " AND DATE(s.created_at)='$safe_date'";
}
if($f_search !== ""){
    $like = "%".mysqli_real_escape_string($conn,$f_search)."%";
    $admin_where   .= " AND a.action LIKE '$like'";
    $student_where .= " AND (st.full_name LIKE '$like' OR s.activity_type LIKE '$like')";
}
if($f_type === 'admin'){
    $student_where = "1=0";
} elseif($f_type === 'student'){
    $admin_where = "1=0";
} elseif($f_type !== '' && $f_type !== 'all'){
    $safe_type = mysqli_real_escape_string($conn, $f_type);
    $student_where .= " AND s.activity_type='$safe_type'";
    $admin_where = "1=0";
}
if($f_user !== ''){
    $safe_user = "%".mysqli_real_escape_string($conn,$f_user)."%";
    $student_where .= " AND st.full_name LIKE '$safe_user'";
    if($f_type !== 'student') $admin_where = "1=0";
}

// Count query
$count_sql = "
  SELECT COUNT(*) AS t FROM (
    SELECT a.log_id FROM admin_activity_log a WHERE $admin_where
    UNION ALL
    SELECT s.log_id FROM student_activity_log s
    LEFT JOIN students st ON s.student_id = st.student_id
    WHERE $student_where
  ) combined";
$total_logs = mysqli_fetch_assoc(mysqli_query($conn,$count_sql))['t'] ?? 0;
$total_pages = max(1, ceil($total_logs / $limit));

// Data query
$data_sql = "
  SELECT * FROM (
    SELECT
      a.log_id AS id,
      'admin' AS log_source,
      NULL AS student_id,
      'Admin' AS actor_name,
      NULL AS activity_type,
      a.action AS description,
      a.created_at AS created_at
    FROM admin_activity_log a
    WHERE $admin_where

    UNION ALL

    SELECT
      s.log_id AS id,
      'student' AS log_source,
      s.student_id,
      COALESCE(st.full_name,'Unknown') AS actor_name,
      s.activity_type,
      CASE s.activity_type
        WHEN 'login' THEN CONCAT(COALESCE(st.full_name,'Student'),' logged in')
        WHEN 'lecture_view' THEN CONCAT(COALESCE(st.full_name,'Student'),' viewed a lecture')
        WHEN 'material_view' THEN CONCAT(COALESCE(st.full_name,'Student'),' viewed study material')
        WHEN 'test_attempt' THEN CONCAT(COALESCE(st.full_name,'Student'),' attempted a test')
        WHEN 'profile_update' THEN CONCAT(COALESCE(st.full_name,'Student'),' updated profile')
        ELSE s.activity_type
      END AS description,
      s.created_at
    FROM student_activity_log s
    LEFT JOIN students st ON s.student_id = st.student_id
    WHERE $student_where
  ) all_logs
  ORDER BY created_at DESC
  LIMIT $limit OFFSET $offset";

$logs_result = mysqli_query($conn, $data_sql);
$logs = [];
while($r = mysqli_fetch_assoc($logs_result)) $logs[] = $r;

// ── Activity icon/color helper ─────────────────────────────────────────
function activity_meta($type, $source){
    if($source === 'admin') return ['icon'=>'fa-user-shield','bg'=>'#223148','label'=>'Admin','cls'=>'admin'];
    $map = [
        'login'          => ['icon'=>'fa-right-to-bracket','bg'=>'#2f486d','label'=>'Login','cls'=>'login'],
        'lecture_view'   => ['icon'=>'fa-play-circle','bg'=>'#1e3828','label'=>'Lecture','cls'=>'lecture'],
        'material_view'  => ['icon'=>'fa-file-pdf','bg'=>'#3a2516','label'=>'Material','cls'=>'material'],
        'test_attempt'   => ['icon'=>'fa-file-circle-check','bg'=>'#3d4a1e','label'=>'Test','cls'=>'test'],
        'profile_update' => ['icon'=>'fa-user-pen','bg'=>'#2e1e3a','label'=>'Profile','cls'=>'profile'],
    ];
    return $map[$type] ?? ['icon'=>'fa-circle','bg'=>'#6b7a8d','label'=>ucfirst($type),'cls'=>'other'];
}

function time_ago($dt){
    $diff = time() - strtotime($dt);
    if($diff < 60) return $diff.'s ago';
    if($diff < 3600) return floor($diff/60).'m ago';
    if($diff < 86400) return floor($diff/3600).'h ago';
    if($diff < 604800) return floor($diff/86400).'d ago';
    return date('d M', strtotime($dt));
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<title>PolyTeach — Activity Log</title>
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
.sb-logo-icon{width:42px;height:42px;border-radius:10px;background:var(--primary);display:flex;align-items:center;justify-content:center;font-size:20px;color:var(--cream);display:none;}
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
/* STAT CARDS */
.stat-row{display:grid;grid-template-columns:repeat(5,1fr);gap:13px;margin-bottom:20px;}
.sc{background:var(--white);border-radius:13px;padding:16px;display:flex;align-items:center;gap:12px;box-shadow:0 3px 14px rgba(34,49,72,.07);border:1px solid rgba(210,199,184,.35);transition:transform .2s;}
.sc:hover{transform:translateY(-2px);}
.sc-icon{width:42px;height:42px;border-radius:11px;display:flex;align-items:center;justify-content:center;font-size:17px;flex-shrink:0;}
.ic-d{background:var(--dark);color:var(--cream);}.ic-p{background:var(--primary);color:var(--cream);}
.ic-t{background:var(--taupe);color:var(--dark);}.ic-s{background:#d6ede2;color:var(--success);}.ic-w{background:#fef0dc;color:var(--warning);}
.sc-info h3{font-size:22px;font-weight:800;color:var(--dark);line-height:1;}
.sc-info p{font-size:11px;color:var(--muted);font-weight:500;margin-top:2px;}
/* CHARTS */
.g2{display:grid;grid-template-columns:1.6fr 1fr;gap:18px;margin-bottom:20px;}
.box{background:var(--white);border-radius:15px;padding:20px;box-shadow:0 3px 16px rgba(34,49,72,.07);border:1px solid rgba(210,199,184,.3);}
.sh{font-size:13px;font-weight:700;color:var(--dark);display:flex;align-items:center;gap:9px;margin-bottom:14px;padding-bottom:9px;border-bottom:2px solid var(--taupe);}
.sh i{color:var(--primary);}
.sh-sub{font-size:11px;font-weight:500;color:var(--muted);margin-left:auto;}
.cw{height:200px;position:relative;}
/* TYPE PILLS */
.type-pills{display:flex;flex-wrap:wrap;gap:8px;}
.type-pill{padding:7px 14px;border-radius:9px;font-size:12px;font-weight:600;display:flex;align-items:center;gap:7px;cursor:default;}
.tp-login{background:rgba(47,72,109,.1);color:var(--primary);}
.tp-lecture{background:#d6ede2;color:var(--success);}
.tp-material{background:#fef0dc;color:var(--warning);}
.tp-test{background:rgba(34,49,72,.1);color:var(--dark);}
.tp-profile{background:rgba(184,64,64,.08);color:var(--danger);}
.tp-count{font-weight:800;font-size:13px;}
/* FILTER BAR */
.filter-bar{background:var(--white);border-radius:13px;padding:16px 20px;margin-bottom:20px;display:flex;gap:11px;align-items:center;flex-wrap:wrap;box-shadow:0 2px 10px rgba(34,49,72,.06);border:1px solid rgba(210,199,184,.3);}
.filter-bar input,.filter-bar select{padding:9px 13px;border:1px solid var(--taupe);border-radius:9px;font-size:13px;color:var(--text);background:var(--white);font-family:'Poppins',sans-serif;outline:none;transition:border-color .2s;}
.filter-bar input:focus,.filter-bar select:focus{border-color:var(--primary);}
.filter-bar input[type=text]{min-width:200px;}
.btn{padding:9px 18px;border:none;border-radius:9px;font-size:13px;font-weight:600;cursor:pointer;display:inline-flex;align-items:center;gap:7px;text-decoration:none;transition:all .2s;font-family:'Poppins',sans-serif;}
.btn-p{background:var(--primary);color:#fff;}.btn-p:hover{background:var(--dark);}
.btn-c{background:var(--taupe);color:var(--dark);}.btn-c:hover{background:#c0b4a4;}
/* LOG FEED */
.log-wrap{background:var(--white);border-radius:15px;padding:22px;box-shadow:0 3px 16px rgba(34,49,72,.07);border:1px solid rgba(210,199,184,.3);}
.log-header{display:flex;justify-content:space-between;align-items:center;margin-bottom:16px;padding-bottom:12px;border-bottom:2px solid var(--taupe);}
.log-header h3{font-size:13px;font-weight:700;color:var(--dark);display:flex;align-items:center;gap:9px;}
.log-header h3 i{color:var(--primary);}
.log-count{font-size:12px;color:var(--muted);font-weight:600;}
.log-item{display:flex;align-items:flex-start;gap:14px;padding:13px 0;border-bottom:1px solid rgba(210,199,184,.35);transition:background .15s;border-radius:8px;}
.log-item:last-child{border-bottom:none;}
.log-item:hover{background:rgba(243,234,224,.5);padding-left:6px;padding-right:6px;}
.log-icon{width:36px;height:36px;border-radius:9px;display:flex;align-items:center;justify-content:center;font-size:14px;color:#fff;flex-shrink:0;margin-top:1px;}
.log-body{flex:1;min-width:0;}
.log-desc{font-size:13px;font-weight:500;color:var(--text);line-height:1.45;margin-bottom:3px;}
.log-meta{display:flex;gap:10px;align-items:center;flex-wrap:wrap;}
.log-source{font-size:10px;font-weight:700;padding:2px 8px;border-radius:20px;}
.src-admin{background:rgba(34,49,72,.12);color:var(--dark);}
.src-student{background:rgba(47,72,109,.1);color:var(--primary);}
.log-type{font-size:10.5px;color:var(--muted);font-weight:600;}
.log-time{font-size:11px;color:var(--muted);font-weight:600;white-space:nowrap;flex-shrink:0;}
/* PAGINATION */
.pag{display:flex;gap:6px;justify-content:center;margin-top:18px;flex-wrap:wrap;}
.pag a{padding:7px 13px;border-radius:8px;text-decoration:none;font-size:13px;font-weight:600;background:var(--white);color:var(--primary);border:1px solid var(--taupe);transition:all .2s;}
.pag a.active{background:var(--dark);color:#fff;border-color:var(--dark);}
.pag a:hover:not(.active){background:var(--cream);}
/* EMPTY */
.empty-st{text-align:center;padding:55px 20px;color:var(--muted);}
.empty-st i{font-size:44px;opacity:.28;display:block;margin-bottom:12px;}
.empty-st h4{font-size:15px;font-weight:700;color:var(--dark);margin-bottom:5px;}
/* RESPONSIVE */
@media(max-width:1200px){.stat-row{grid-template-columns:repeat(3,1fr);}}
@media(max-width:900px){.menu-btn{display:flex !important;}.sidebar{transform:translateX(-100%);}.sidebar.open{transform:translateX(0);}.main{margin-left:0;width:100%;padding:18px 16px;}.g2{grid-template-columns:1fr;}}
@media(max-width:600px){.stat-row{grid-template-columns:1fr 1fr;}.filter-bar{flex-direction:column;}.filter-bar input,.filter-bar select,.btn{width:100%;}}
</style>
</head>
<body>
<div class="overlay" id="ov" onclick="closeSB()"></div>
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
    <a href="manage_teachers.php"><i class="fa fa-chalkboard-teacher"></i> Teachers</a>
    <a href="manage_students.php"><i class="fa fa-user-graduate"></i> Students</a>
    <a href="manage_tests.php"><i class="fa fa-file-circle-check"></i> Tests</a>
    <div class="sb-sect">Content</div>
    <a href="study_materials.php"><i class="fa fa-book-open"></i> Content</a>
    <a href="content_overview.php"><i class="fa fa-chart-pie"></i> Content Overview</a>
    <div class="sb-sect">System</div>
    <a href="notifications.php"><i class="fa fa-bell"></i> Notifications</a>
    <a href="activity_log.php" class="active"><i class="fa fa-clock-rotate-left"></i> Activity Log</a>
  </div>
  <div class="sb-foot"><a href="logout.php"><i class="fa fa-right-from-bracket"></i> Logout</a></div>
</div>

<div class="main">
  <div class="topbar">
    <div class="topbar-l">
      <button class="menu-btn" onclick="toggleSB()"><i class="fa fa-bars"></i></button>
      <div class="pg-title">Activity <em>Log</em></div>
    </div>
    <div class="welcome-pill">👋 Welcome, <em><?= htmlspecialchars($admin_name) ?></em></div>
  </div>

  <!-- STATS -->
  <div class="stat-row">
    <div class="sc"><div class="sc-icon ic-d"><i class="fa fa-user-shield"></i></div><div class="sc-info"><h3><?= $total_admin_logs ?></h3><p>Admin Actions</p></div></div>
    <div class="sc"><div class="sc-icon ic-p"><i class="fa fa-users"></i></div><div class="sc-info"><h3><?= $total_student_logs ?></h3><p>Student Activities</p></div></div>
    <div class="sc"><div class="sc-icon ic-s"><i class="fa fa-calendar-day"></i></div><div class="sc-info"><h3><?= $today_admin + $today_student ?></h3><p>Today's Events</p></div></div>
    <div class="sc"><div class="sc-icon ic-t"><i class="fa fa-circle-dot"></i></div><div class="sc-info"><h3><?= $active_7d ?></h3><p>Active Students (7d)</p></div></div>
    <div class="sc"><div class="sc-icon ic-w"><i class="fa fa-list-check"></i></div><div class="sc-info"><h3><?= $total_admin_logs + $total_student_logs ?></h3><p>Total Events</p></div></div>
  </div>

  <!-- CHARTS -->
  <div class="g2">
    <div class="box">
      <div class="sh"><i class="fa fa-chart-area"></i> Activity — Last 7 Days<span class="sh-sub">Admin + Students</span></div>
      <div class="cw"><canvas id="actChart"></canvas></div>
    </div>
    <div class="box">
      <div class="sh"><i class="fa fa-tags"></i> Activity Breakdown</div>
      <div class="type-pills" style="margin-bottom:14px;">
        <?php
        $pill_classes = ['login'=>'tp-login','lecture_view'=>'tp-lecture','material_view'=>'tp-material','test_attempt'=>'tp-test','profile_update'=>'tp-profile'];
        $pill_icons = ['login'=>'fa-right-to-bracket','lecture_view'=>'fa-play-circle','material_view'=>'fa-file-pdf','test_attempt'=>'fa-file-circle-check','profile_update'=>'fa-user-pen'];
        $pill_labels = ['login'=>'Logins','lecture_view'=>'Lecture Views','material_view'=>'Material Views','test_attempt'=>'Test Attempts','profile_update'=>'Profile Updates'];
        foreach($type_counts as $type => $cnt):
          $cls = $pill_classes[$type] ?? '';
          $icon = $pill_icons[$type] ?? 'fa-circle';
          $lbl = $pill_labels[$type] ?? ucfirst($type);
        ?>
        <div class="type-pill <?= $cls ?>">
          <i class="fa <?= $icon ?>"></i>
          <span><?= $lbl ?></span>
          <span class="tp-count"><?= $cnt ?></span>
        </div>
        <?php endforeach; ?>
        <?php if(empty($type_counts)): ?><p style="color:var(--muted);font-size:13px;">No activity data</p><?php endif; ?>
      </div>
      <div style="height:120px;position:relative;">
        <canvas id="typeDonut"></canvas>
      </div>
    </div>
  </div>

  <!-- FILTERS -->
  <form method="GET" class="filter-bar">
    <input type="text" name="search" placeholder="Search activity or student name..." value="<?= htmlspecialchars($f_search) ?>">
    <select name="type">
      <option value="">All Types</option>
      <option value="admin"      <?= $f_type==='admin'?'selected':'' ?>>Admin Actions</option>
      <option value="student"    <?= $f_type==='student'?'selected':'' ?>>All Student</option>
      <option value="login"      <?= $f_type==='login'?'selected':'' ?>>Login</option>
      <option value="lecture_view"   <?= $f_type==='lecture_view'?'selected':'' ?>>Lecture View</option>
      <option value="material_view"  <?= $f_type==='material_view'?'selected':'' ?>>Material View</option>
      <option value="test_attempt"   <?= $f_type==='test_attempt'?'selected':'' ?>>Test Attempt</option>
      <option value="profile_update" <?= $f_type==='profile_update'?'selected':'' ?>>Profile Update</option>
    </select>
    <input type="text" name="user" placeholder="Filter by student name..." value="<?= htmlspecialchars($f_user) ?>" style="min-width:180px;">
    <input type="date" name="date" value="<?= htmlspecialchars($f_date) ?>">
    <button type="submit" class="btn btn-p"><i class="fa fa-filter"></i> Filter</button>
    <a href="activity_log.php" class="btn btn-c"><i class="fa fa-rotate"></i> Reset</a>
  </form>

  <!-- LOG FEED -->
  <div class="log-wrap">
    <div class="log-header">
      <h3><i class="fa fa-clock-rotate-left"></i> Activity Feed</h3>
      <span class="log-count"><?= $total_logs ?> total events · Page <?= $page ?>/<?= $total_pages ?></span>
    </div>

    <?php if(empty($logs)): ?>
    <div class="empty-st">
      <i class="fa fa-clock-rotate-left"></i>
      <h4>No activity found</h4>
      <p>Try adjusting your filters</p>
    </div>
    <?php else: ?>
    <?php foreach($logs as $log):
      $meta = activity_meta($log['activity_type'], $log['log_source']);
      $is_admin = $log['log_source'] === 'admin';
    ?>
    <div class="log-item">
      <div class="log-icon" style="background:<?= $meta['bg'] ?>;">
        <i class="fa <?= $meta['icon'] ?>"></i>
      </div>
      <div class="log-body">
        <div class="log-desc"><?= htmlspecialchars($log['description']) ?></div>
        <div class="log-meta">
          <span class="log-source <?= $is_admin ? 'src-admin' : 'src-student' ?>">
            <?= $is_admin ? '⚙ Admin' : '🎓 Student' ?>
          </span>
          <?php if(!$is_admin && $log['activity_type']): ?>
          <span class="log-type"><i class="fa <?= $meta['icon'] ?>" style="font-size:9px;"></i> <?= $meta['label'] ?></span>
          <?php endif; ?>
          <?php if(!$is_admin && $log['actor_name'] !== 'Unknown'): ?>
          <span class="log-type" style="color:var(--primary);">— <?= htmlspecialchars($log['actor_name']) ?></span>
          <?php endif; ?>
        </div>
      </div>
      <div class="log-time">
        <div><?= time_ago($log['created_at']) ?></div>
        <div style="font-size:10px;color:#b0a898;margin-top:2px;"><?= date('d M, H:i', strtotime($log['created_at'])) ?></div>
      </div>
    </div>
    <?php endforeach; ?>

    <?php if($total_pages > 1): ?>
    <div class="pag">
      <?php if($page > 1): ?>
      <a href="?<?= http_build_query(array_merge($_GET,['page'=>$page-1])) ?>"><i class="fa fa-chevron-left"></i></a>
      <?php endif; ?>
      <?php
      $start = max(1, $page-2);
      $end   = min($total_pages, $page+2);
      if($start > 1) echo '<a href="?'.http_build_query(array_merge($_GET,['page'=>1])).'">1</a>';
      if($start > 2) echo '<span style="padding:7px 5px;color:var(--muted);">...</span>';
      for($i=$start;$i<=$end;$i++):
      ?>
      <a href="?<?= http_build_query(array_merge($_GET,['page'=>$i])) ?>" class="<?= $i===$page?'active':'' ?>"><?= $i ?></a>
      <?php endfor;
      if($end < $total_pages-1) echo '<span style="padding:7px 5px;color:var(--muted);">...</span>';
      if($end < $total_pages) echo '<a href="?'.http_build_query(array_merge($_GET,['page'=>$total_pages])).'">'.$total_pages.'</a>';
      ?>
      <?php if($page < $total_pages): ?>
      <a href="?<?= http_build_query(array_merge($_GET,['page'=>$page+1])) ?>"><i class="fa fa-chevron-right"></i></a>
      <?php endif; ?>
    </div>
    <?php endif; ?>
    <?php endif; ?>
  </div>

</div><!-- /main -->

<script>
function toggleSB(){document.getElementById('sb').classList.toggle('open');document.getElementById('ov').classList.toggle('active');}
function closeSB(){document.getElementById('sb').classList.remove('open');document.getElementById('ov').classList.remove('active');}

const C = {dark:'#223148',primary:'#2f486d',cream:'#f3eae0',taupe:'#d2c7b8',success:'#3d8c5f',warning:'#c47c2a',danger:'#b84040'};
const tipOpts = {plugins:{tooltip:{backgroundColor:C.dark,titleColor:C.cream,bodyColor:C.taupe,padding:10,cornerRadius:8}}};

// Activity line chart
new Chart(document.getElementById('actChart'),{
  type:'line',
  data:{
    labels:<?= json_encode($daily_labels) ?>,
    datasets:[
      {label:'Students',data:<?= json_encode($daily_student) ?>,borderColor:C.primary,backgroundColor:'rgba(47,72,109,.1)',fill:true,tension:.4,pointRadius:4,pointBackgroundColor:C.primary},
      {label:'Admin',data:<?= json_encode($daily_admin) ?>,borderColor:C.dark,backgroundColor:'rgba(34,49,72,.07)',fill:true,tension:.4,pointRadius:4,pointBackgroundColor:C.dark}
    ]
  },
  options:{responsive:true,maintainAspectRatio:false,...tipOpts,plugins:{...tipOpts.plugins,legend:{display:true,position:'top',labels:{boxWidth:9,padding:10,font:{size:10},usePointStyle:true}}},scales:{y:{beginAtZero:true,grid:{color:'rgba(0,0,0,.04)'},ticks:{font:{size:10}}},x:{grid:{display:false},ticks:{font:{size:10}}}}}
});

// Activity type donut
const typeLabels = <?= json_encode(array_map(fn($t)=>ucfirst(str_replace('_',' ',$t)),array_keys($type_counts))) ?>;
const typeData   = <?= json_encode(array_values($type_counts)) ?>;
new Chart(document.getElementById('typeDonut'),{
  type:'doughnut',
  data:{labels:typeLabels,datasets:[{data:typeData,backgroundColor:[C.primary,C.success,C.warning,C.dark,'#8b5cf6'],borderWidth:0,hoverOffset:4}]},
  options:{responsive:true,maintainAspectRatio:false,...tipOpts,plugins:{...tipOpts.plugins,legend:{display:false}},cutout:'65%'}
});
</script>
</body>
</html>