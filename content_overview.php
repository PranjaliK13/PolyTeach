<?php
ini_set('display_errors',1); error_reporting(E_ALL);
session_start(); require_once "../config.php";
$admin_name = $_SESSION['admin_name'] ?? "Admin";

// ── Filter ─────────────────────────────────────────────────────────────
$f_branch   = trim($_GET['branch']   ?? '');
$f_semester = isset($_GET['semester']) ? (int)$_GET['semester'] : 0;

// ── All Branches ───────────────────────────────────────────────────────
$branches_list = [];
$bq = mysqli_query($conn,"SELECT branch_id, branch_name FROM branches ORDER BY branch_name");
while($r = mysqli_fetch_assoc($bq)) $branches_list[] = $r;

// ── Summary Counts ─────────────────────────────────────────────────────
$total_subjects  = mysqli_fetch_assoc(mysqli_query($conn,"SELECT COUNT(*) AS t FROM subjects_master"))['t'] ?? 0;
$total_materials = mysqli_fetch_assoc(mysqli_query($conn,"SELECT COUNT(*) AS t FROM materials WHERE status='approved'"))['t'] ?? 0;
$total_lectures  = mysqli_fetch_assoc(mysqli_query($conn,"SELECT COUNT(*) AS t FROM lectures  WHERE status='approved'"))['t'] ?? 0;

// Subjects WITH content
$subjects_with_content = mysqli_fetch_assoc(mysqli_query($conn,
    "SELECT COUNT(DISTINCT subject_id) AS t FROM (
        SELECT subject_id FROM materials WHERE status='approved'
        UNION ALL
        SELECT subject_id FROM lectures  WHERE status='approved'
     ) x"))['t'] ?? 0;
$subjects_no_content = $total_subjects - $subjects_with_content;

// ── Build WHERE for filters ────────────────────────────────────────────
$branch_join  = "";
$branch_where = "";
if($f_branch !== "" || $f_semester > 0){
    $branch_join = "JOIN branch_subjects bs ON sm.subject_id = bs.subject_id";
    $conds = [];
    if($f_branch !== ""){
        $bid = (int)mysqli_fetch_assoc(mysqli_query($conn,
            "SELECT branch_id FROM branches WHERE branch_name='".mysqli_real_escape_string($conn,$f_branch)."' LIMIT 1"))['branch_id'];
        $conds[] = "bs.branch_id = $bid";
    }
    if($f_semester > 0) $conds[] = "bs.semester = $f_semester";
    $branch_where = "AND ".implode(" AND ", $conds);
}

// ── Subject Content Table ──────────────────────────────────────────────
$subject_content = [];
$sq = mysqli_query($conn,
    "SELECT DISTINCT sm.subject_id, sm.subject_code, sm.subject_name,
        (SELECT COUNT(*) FROM materials m WHERE m.subject_id=sm.subject_id AND m.status='approved') AS mat_count,
        (SELECT COUNT(*) FROM lectures  l WHERE l.subject_id=sm.subject_id AND l.status='approved') AS lec_count
     FROM subjects_master sm $branch_join
     WHERE 1=1 $branch_where
     ORDER BY sm.subject_code");
while($r = mysqli_fetch_assoc($sq)) $subject_content[] = $r;

$covered   = array_filter($subject_content, fn($s) => ($s['mat_count']+$s['lec_count']) > 0);
$gaps      = array_filter($subject_content, fn($s) => ($s['mat_count']+$s['lec_count']) === 0);
$mat_only  = array_filter($subject_content, fn($s) => $s['mat_count'] > 0 && $s['lec_count'] === 0);
$lec_only  = array_filter($subject_content, fn($s) => $s['lec_count'] > 0 && $s['mat_count'] === 0);
$both      = array_filter($subject_content, fn($s) => $s['mat_count'] > 0 && $s['lec_count'] > 0);

// ── Branch-wise content coverage ──────────────────────────────────────
$branch_coverage = [];
$bcq = mysqli_query($conn,
    "SELECT b.branch_name, bs.semester,
        COUNT(DISTINCT bs.subject_id) AS total_subjects,
        SUM(CASE WHEN (
            SELECT COUNT(*) FROM materials m WHERE m.subject_id=bs.subject_id AND m.status='approved'
        )+(
            SELECT COUNT(*) FROM lectures  l WHERE l.subject_id=bs.subject_id AND l.status='approved'
        )>0 THEN 1 ELSE 0 END) AS covered_subjects
     FROM branch_subjects bs
     JOIN branches b ON bs.branch_id = b.branch_id
     GROUP BY b.branch_name, bs.semester
     ORDER BY b.branch_name, bs.semester");
while($r = mysqli_fetch_assoc($bcq)){
    $branch_coverage[$r['branch_name']][$r['semester']] = [
        'total'   => (int)$r['total_subjects'],
        'covered' => (int)$r['covered_subjects']
    ];
}

// ── Top content subjects ───────────────────────────────────────────────
$top_subjects = [];
$tsq = mysqli_query($conn,
    "SELECT subject_code, subject_name, mats, lecs FROM (
        SELECT sm.subject_code, sm.subject_name,
            COUNT(DISTINCT m.material_id) AS mats,
            COUNT(DISTINCT l.lecture_id)  AS lecs
         FROM subjects_master sm
         LEFT JOIN materials m ON sm.subject_id=m.subject_id AND m.status='approved'
         LEFT JOIN lectures  l ON sm.subject_id=l.subject_id  AND l.status='approved'
         GROUP BY sm.subject_id, sm.subject_code, sm.subject_name
     ) sub
     WHERE (mats+lecs)>0
     ORDER BY (mats+lecs) DESC LIMIT 8");
while($r = mysqli_fetch_assoc($tsq)) $top_subjects[] = $r;

// ── File type breakdown ────────────────────────────────────────────────
$file_types = [];
$ftq = mysqli_query($conn,"SELECT file_type, COUNT(*) AS c FROM materials WHERE status='approved' GROUP BY file_type");
while($r = mysqli_fetch_assoc($ftq)) $file_types[] = $r;

// ── Upload trend (last 6 months) ──────────────────────────────────────
$trend_labels = []; $trend_mats = []; $trend_lecs = [];
for($i=5;$i>=0;$i--){
    $month = date('Y-m', strtotime("-$i months"));
    $label = date('M Y', strtotime("-$i months"));
    $trend_labels[] = $label;
    $trend_mats[] = (int)(mysqli_fetch_assoc(mysqli_query($conn,
        "SELECT COUNT(*) AS c FROM materials WHERE status='approved' AND DATE_FORMAT(created_at,'%Y-%m')='$month'"))['c'] ?? 0);
    $trend_lecs[] = (int)(mysqli_fetch_assoc(mysqli_query($conn,
        "SELECT COUNT(*) AS c FROM lectures WHERE status='approved' AND DATE_FORMAT(created_at,'%Y-%m')='$month'"))['c'] ?? 0);
}

// ── Material type split ────────────────────────────────────────────────
$notes_count   = mysqli_fetch_assoc(mysqli_query($conn,"SELECT COUNT(*) AS t FROM materials WHERE status='approved' AND material_type='notes'"))['t'] ?? 0;
$sample_count  = mysqli_fetch_assoc(mysqli_query($conn,"SELECT COUNT(*) AS t FROM materials WHERE status='approved' AND material_type='sample_paper'"))['t'] ?? 0;
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<title>PolyTeach — Content Overview</title>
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
.stat-row{display:grid;grid-template-columns:repeat(4,1fr);gap:14px;margin-bottom:22px;}
.sc{background:var(--white);border-radius:14px;padding:18px 16px;display:flex;align-items:center;gap:13px;box-shadow:0 3px 14px rgba(34,49,72,.07);border:1px solid rgba(210,199,184,.35);transition:transform .2s;}
.sc:hover{transform:translateY(-2px);}
.sc-icon{width:46px;height:46px;border-radius:12px;display:flex;align-items:center;justify-content:center;font-size:18px;flex-shrink:0;}
.ic-d{background:var(--dark);color:var(--cream);}.ic-p{background:var(--primary);color:var(--cream);}
.ic-t{background:var(--taupe);color:var(--dark);}.ic-s{background:#d6ede2;color:var(--success);}
.ic-w{background:#fef0dc;color:var(--warning);}.ic-r{background:#fde8e8;color:var(--danger);}
.sc-info h3{font-size:24px;font-weight:800;color:var(--dark);line-height:1;}
.sc-info p{font-size:11.5px;color:var(--muted);font-weight:500;margin-top:2px;}
/* FILTERS */
.filter-bar{background:var(--white);border-radius:13px;padding:16px 20px;margin-bottom:20px;display:flex;gap:12px;align-items:center;flex-wrap:wrap;box-shadow:0 2px 10px rgba(34,49,72,.06);border:1px solid rgba(210,199,184,.3);}
.filter-bar select,.filter-bar input{padding:9px 13px;border:1px solid var(--taupe);border-radius:9px;font-size:13px;color:var(--text);background:var(--white);font-family:'Poppins',sans-serif;outline:none;transition:border-color .2s;min-width:170px;}
.filter-bar select:focus,.filter-bar input:focus{border-color:var(--primary);}
.btn{padding:9px 18px;border:none;border-radius:9px;font-size:13px;font-weight:600;cursor:pointer;display:inline-flex;align-items:center;gap:7px;text-decoration:none;transition:all .2s;font-family:'Poppins',sans-serif;}
.btn-p{background:var(--primary);color:#fff;}.btn-p:hover{background:var(--dark);}
.btn-c{background:var(--taupe);color:var(--dark);}.btn-c:hover{background:#c0b4a4;}
/* GRIDS */
.g2{display:grid;grid-template-columns:1fr 1fr;gap:18px;margin-bottom:20px;}
.g3{display:grid;grid-template-columns:repeat(3,1fr);gap:18px;margin-bottom:20px;}
.g4{display:grid;grid-template-columns:2fr 1fr;gap:18px;margin-bottom:20px;}
/* BOX */
.box{background:var(--white);border-radius:15px;padding:20px;box-shadow:0 3px 16px rgba(34,49,72,.07);border:1px solid rgba(210,199,184,.3);}
.sh{font-size:13px;font-weight:700;color:var(--dark);display:flex;align-items:center;gap:9px;margin-bottom:14px;padding-bottom:9px;border-bottom:2px solid var(--taupe);}
.sh i{color:var(--primary);}
.sh-sub{font-size:11px;font-weight:500;color:var(--muted);margin-left:auto;}
/* PROGRESS */
.pr{margin-bottom:12px;}
.pr-lbl{display:flex;justify-content:space-between;font-size:12.5px;font-weight:600;color:var(--text);margin-bottom:5px;}
.pr-lbl span{color:var(--muted);font-weight:500;font-size:11.5px;}
.pr-bar{height:8px;background:rgba(210,199,184,.4);border-radius:6px;overflow:hidden;}
.pr-fill{height:100%;border-radius:6px;transition:width .6s ease;}
/* TABLE */
.tbl-wrap{overflow-x:auto;max-height:380px;overflow-y:auto;scrollbar-width:thin;scrollbar-color:var(--taupe) transparent;}
.tbl-wrap::-webkit-scrollbar{width:4px;height:4px;}.tbl-wrap::-webkit-scrollbar-thumb{background:var(--taupe);border-radius:4px;}
table{width:100%;border-collapse:collapse;font-size:12.5px;min-width:500px;}
th{padding:10px 12px;background:var(--cream);color:var(--primary);font-weight:700;font-size:10.5px;text-transform:uppercase;letter-spacing:.5px;text-align:left;position:sticky;top:0;z-index:1;}
th:first-child{border-radius:8px 0 0 8px;}th:last-child{border-radius:0 8px 8px 0;}
td{padding:10px 12px;border-bottom:1px solid rgba(210,199,184,.35);color:var(--text);vertical-align:middle;}
tr:last-child td{border-bottom:none;}tr:hover td{background:rgba(243,234,224,.4);}
/* BADGES */
.bdg{display:inline-block;padding:2px 8px;border-radius:20px;font-size:10px;font-weight:700;}
.bdg-covered{background:#d6ede2;color:var(--success);}
.bdg-gap{background:#fde8e8;color:var(--danger);}
.bdg-partial{background:#fef0dc;color:var(--warning);}
.bdg-mat{background:rgba(47,72,109,.12);color:var(--primary);}
.bdg-lec{background:rgba(34,49,72,.1);color:var(--dark);}
/* CHART */
.cw{height:220px;position:relative;}
/* COVERAGE GRID */
.cov-grid{display:grid;gap:8px;}
.cov-row{display:flex;align-items:center;gap:8px;font-size:12px;}
.cov-label{width:140px;font-weight:600;color:var(--text);font-size:11.5px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
.cov-sems{display:flex;gap:4px;flex:1;flex-wrap:wrap;}
.sem-box{display:flex;align-items:center;justify-content:center;width:34px;height:24px;border-radius:5px;font-size:10px;font-weight:700;cursor:default;border:1px solid transparent;}
.sem-full{background:var(--primary);color:#fff;border-color:var(--primary);}
.sem-part{background:#fef0dc;color:var(--warning);border-color:var(--warning);}
.sem-none{background:#fde8e8;color:var(--danger);border-color:#f5c5c5;}
/* GAP LIST */
.gap-scroll{max-height:320px;overflow-y:auto;scrollbar-width:thin;scrollbar-color:var(--taupe) transparent;}
.gap-scroll::-webkit-scrollbar{width:3px;}.gap-scroll::-webkit-scrollbar-thumb{background:var(--taupe);}
.gap-item{display:flex;align-items:center;gap:10px;padding:9px 0;border-bottom:1px solid rgba(210,199,184,.35);font-size:12.5px;}
.gap-item:last-child{border-bottom:none;}
.gap-icon{width:28px;height:28px;border-radius:7px;background:#fde8e8;display:flex;align-items:center;justify-content:center;font-size:12px;color:var(--danger);flex-shrink:0;}
.gap-code{font-size:10px;background:var(--cream);color:var(--primary);padding:2px 7px;border-radius:5px;font-weight:700;border:1px solid var(--taupe);white-space:nowrap;}
/* DONUT LEGEND */
.pie-legend{display:flex;flex-wrap:wrap;gap:8px;justify-content:center;margin-top:10px;}
.pie-legend-item{display:flex;align-items:center;gap:5px;font-size:11px;font-weight:600;}
.pie-dot{width:9px;height:9px;border-radius:50%;flex-shrink:0;}
/* RESPONSIVE */
@media(max-width:1100px){.stat-row{grid-template-columns:repeat(2,1fr);}.g3{grid-template-columns:1fr 1fr;}.g4{grid-template-columns:1fr;}}
@media(max-width:900px){.menu-btn{display:flex !important;}.sidebar{transform:translateX(-100%);}.sidebar.open{transform:translateX(0);}.main{margin-left:0;width:100%;padding:18px 16px;}}
@media(max-width:680px){.g2{grid-template-columns:1fr;}.g3{grid-template-columns:1fr;}.stat-row{grid-template-columns:1fr 1fr;}.filter-bar{flex-direction:column;}.filter-bar select,.btn{width:100%;}}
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
    <a href="content_overview.php" class="active"><i class="fa fa-chart-pie"></i> Content Overview</a>
    <div class="sb-sect">System</div>
    <a href="notifications.php"><i class="fa fa-bell"></i> Notifications</a>
    <a href="activity_log.php"><i class="fa fa-clock-rotate-left"></i> Activity Log</a>
  </div>
  <div class="sb-foot"><a href="logout.php"><i class="fa fa-right-from-bracket"></i> Logout</a></div>
</div>

<div class="main">
  <div class="topbar">
    <div class="topbar-l">
      <button class="menu-btn" onclick="toggleSB()"><i class="fa fa-bars"></i></button>
      <div class="pg-title">Content <em>Overview</em></div>
    </div>
    <div class="welcome-pill">👋 Welcome, <em><?= htmlspecialchars($admin_name) ?></em></div>
  </div>

  <!-- STAT CARDS -->
  <div class="stat-row">
    <div class="sc"><div class="sc-icon ic-d"><i class="fa fa-book"></i></div><div class="sc-info"><h3><?= $total_subjects ?></h3><p>Total Subjects</p></div></div>
    <div class="sc"><div class="sc-icon ic-s"><i class="fa fa-circle-check"></i></div><div class="sc-info"><h3><?= $subjects_with_content ?></h3><p>Subjects with Content</p></div></div>
    <div class="sc"><div class="sc-icon ic-w"><i class="fa fa-triangle-exclamation"></i></div><div class="sc-info"><h3><?= $subjects_no_content ?></h3><p>Content Gaps</p></div></div>
    <div class="sc"><div class="sc-icon ic-p"><i class="fa fa-layer-group"></i></div><div class="sc-info"><h3><?= $total_materials + $total_lectures ?></h3><p>Total Content Items</p></div></div>
  </div>

  <!-- FILTERS -->
  <form method="GET" class="filter-bar">
    <select name="branch">
      <option value="">All Branches</option>
      <?php foreach($branches_list as $b): ?>
      <option value="<?= htmlspecialchars($b['branch_name']) ?>" <?= $f_branch===$b['branch_name']?'selected':'' ?>><?= htmlspecialchars($b['branch_name']) ?></option>
      <?php endforeach; ?>
    </select>
    <select name="semester">
      <option value="0">All Semesters</option>
      <?php for($i=1;$i<=6;$i++): ?>
      <option value="<?= $i ?>" <?= $f_semester===$i?'selected':'' ?>>Semester <?= $i ?></option>
      <?php endfor; ?>
    </select>
    <button type="submit" class="btn btn-p"><i class="fa fa-filter"></i> Apply Filter</button>
    <a href="content_overview.php" class="btn btn-c"><i class="fa fa-rotate"></i> Reset</a>
    <span style="margin-left:auto;font-size:12px;color:var(--muted);font-weight:600;">
      Showing <?= count($subject_content) ?> subjects
    </span>
  </form>

  <!-- CHARTS ROW -->
  <div class="g3">
    <div class="box">
      <div class="sh"><i class="fa fa-chart-pie"></i> Coverage Status</div>
      <div class="cw"><canvas id="coverageChart"></canvas></div>
    </div>
    <div class="box">
      <div class="sh"><i class="fa fa-chart-line"></i> Upload Trend (6 Months)</div>
      <div class="cw"><canvas id="trendChart"></canvas></div>
    </div>
    <div class="box">
      <div class="sh"><i class="fa fa-file-lines"></i> Material Types</div>
      <div class="cw"><canvas id="typeChart"></canvas></div>
    </div>
  </div>

  <!-- COVERAGE HEATMAP + TOP SUBJECTS -->
  <div class="g4">
    <div class="box">
      <div class="sh"><i class="fa fa-table-cells"></i> Branch × Semester Coverage
        <span class="sh-sub">
          <span style="display:inline-flex;align-items:center;gap:4px;"><span style="width:10px;height:10px;background:var(--primary);border-radius:2px;display:inline-block;"></span>Full</span> &nbsp;
          <span style="display:inline-flex;align-items:center;gap:4px;"><span style="width:10px;height:10px;background:#fef0dc;border:1px solid var(--warning);border-radius:2px;display:inline-block;"></span>Partial</span> &nbsp;
          <span style="display:inline-flex;align-items:center;gap:4px;"><span style="width:10px;height:10px;background:#fde8e8;border:1px solid #f5c5c5;border-radius:2px;display:inline-block;"></span>None</span>
        </span>
      </div>
      <div class="cov-grid">
        <?php foreach($branch_coverage as $bname => $sems): ?>
        <div class="cov-row">
          <div class="cov-label" title="<?= htmlspecialchars($bname) ?>"><?= htmlspecialchars(explode(' ',$bname)[0]) ?></div>
          <div class="cov-sems">
            <?php for($s=1;$s<=6;$s++):
              $d = $sems[$s] ?? ['total'=>0,'covered'=>0];
              if($d['total']===0){ echo "<div class='sem-box' style='background:#f3eae0;color:#b0a898;border-color:#e0d5c8;'>S$s</div>"; continue; }
              $pct = $d['total'] > 0 ? ($d['covered']/$d['total']) : 0;
              $cls = $pct >= 1 ? 'sem-full' : ($pct > 0 ? 'sem-part' : 'sem-none');
              $tip = "{$d['covered']}/{$d['total']} covered";
            ?>
            <div class="sem-box <?= $cls ?>" title="Sem <?= $s ?>: <?= $tip ?>">S<?= $s ?></div>
            <?php endfor; ?>
          </div>
        </div>
        <?php endforeach; ?>
      </div>
    </div>
    <div class="box">
      <div class="sh"><i class="fa fa-trophy"></i> Most Content</div>
      <?php foreach($top_subjects as $ts):
        $total_c = $ts['mats'] + $ts['lecs'];
        $max_c = !empty($top_subjects) ? ($top_subjects[0]['mats']+$top_subjects[0]['lecs']) : 1;
        $pct = $max_c > 0 ? round(($total_c/$max_c)*100) : 0;
      ?>
      <div class="pr">
        <div class="pr-lbl">
          <span><?= htmlspecialchars(substr($ts['subject_code'],0,18)) ?></span>
          <span><?= $ts['mats'] ?>M &nbsp; <?= $ts['lecs'] ?>L</span>
        </div>
        <div class="pr-bar"><div class="pr-fill" style="width:<?= $pct ?>%;background:var(--primary);"></div></div>
      </div>
      <?php endforeach; ?>
      <?php if(empty($top_subjects)): ?><p style="text-align:center;padding:30px 0;color:var(--muted);font-size:13px;">No content yet</p><?php endif; ?>
    </div>
  </div>

  <!-- SUBJECT TABLE + GAPS -->
  <div class="g2">
    <div class="box">
      <div class="sh"><i class="fa fa-table"></i> Subject-wise Content
        <span class="sh-sub"><?= count($covered) ?> covered · <?= count($gaps) ?> gaps</span>
      </div>
      <div class="tbl-wrap">
        <table>
          <thead><tr><th>Code</th><th>Subject</th><th>Materials</th><th>Lectures</th><th>Status</th></tr></thead>
          <tbody>
          <?php foreach($subject_content as $s):
            $total_c = $s['mat_count'] + $s['lec_count'];
            if($total_c > 0 && $s['mat_count'] > 0 && $s['lec_count'] > 0) $status_cls = 'bdg-covered';
            elseif($total_c > 0) $status_cls = 'bdg-partial';
            else $status_cls = 'bdg-gap';
            $status_lbl = $total_c === 0 ? 'No Content' : ($s['mat_count']>0&&$s['lec_count']>0 ? 'Both' : 'Partial');
          ?>
          <tr>
            <td><span style="font-size:10px;font-weight:700;background:var(--cream);color:var(--primary);padding:2px 6px;border-radius:4px;border:1px solid var(--taupe);"><?= htmlspecialchars($s['subject_code']) ?></span></td>
            <td style="font-size:12px;max-width:180px;"><?= htmlspecialchars($s['subject_name']) ?></td>
            <td><?php if($s['mat_count']>0): ?><span class="bdg bdg-mat"><?= $s['mat_count'] ?> files</span><?php else: ?><span style="color:var(--muted);font-size:11px;">—</span><?php endif; ?></td>
            <td><?php if($s['lec_count']>0): ?><span class="bdg bdg-lec"><?= $s['lec_count'] ?> videos</span><?php else: ?><span style="color:var(--muted);font-size:11px;">—</span><?php endif; ?></td>
            <td><span class="bdg <?= $status_cls ?>"><?= $status_lbl ?></span></td>
          </tr>
          <?php endforeach; ?>
          <?php if(empty($subject_content)): ?>
          <tr><td colspan="5" style="text-align:center;padding:40px;color:var(--muted);">No subjects found</td></tr>
          <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>

    <div class="box">
      <div class="sh"><i class="fa fa-circle-exclamation"></i> Content Gaps
        <span class="sh-sub"><?= count($gaps) ?> subjects need content</span>
      </div>
      <?php if(empty($gaps)): ?>
      <div style="text-align:center;padding:60px 20px;">
        <i class="fa fa-circle-check" style="font-size:36px;color:var(--success);display:block;margin-bottom:12px;"></i>
        <p style="font-size:13.5px;font-weight:700;color:var(--success);">All subjects have content!</p>
        <p style="font-size:12px;color:var(--muted);margin-top:6px;">No gaps found<?= ($f_branch||$f_semester)?(' in current filter'):''; ?></p>
      </div>
      <?php else: ?>
      <div class="gap-scroll">
        <?php foreach($gaps as $g): ?>
        <div class="gap-item">
          <div class="gap-icon"><i class="fa fa-triangle-exclamation"></i></div>
          <div style="flex:1;min-width:0;">
            <div style="font-size:12px;font-weight:600;color:var(--text);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;"><?= htmlspecialchars($g['subject_name']) ?></div>
          </div>
          <span class="gap-code"><?= htmlspecialchars($g['subject_code']) ?></span>
        </div>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
    </div>
  </div>

</div><!-- /main -->

<script>
function toggleSB(){document.getElementById('sb').classList.toggle('open');document.getElementById('ov').classList.toggle('active');}
function closeSB(){document.getElementById('sb').classList.remove('open');document.getElementById('ov').classList.remove('active');}

const C = {dark:'#223148',primary:'#2f486d',cream:'#f3eae0',taupe:'#d2c7b8',success:'#3d8c5f',warning:'#c47c2a',danger:'#b84040'};
const tipOpts = {plugins:{tooltip:{backgroundColor:C.dark,titleColor:C.cream,bodyColor:C.taupe,padding:10,cornerRadius:8}}};

// Coverage donut
new Chart(document.getElementById('coverageChart'),{
  type:'doughnut',
  data:{
    labels:['Both (Mat+Lec)','Mat Only','Lec Only','No Content'],
    datasets:[{
      data:[<?= count($both)?>, <?= count($mat_only)?>, <?= count($lec_only)?>, <?= count($gaps)?>],
      backgroundColor:[C.success,'#2f6d4d',C.primary,C.danger],
      borderWidth:0,hoverOffset:6
    }]
  },
  options:{responsive:true,maintainAspectRatio:false,...tipOpts,plugins:{...tipOpts.plugins,legend:{display:true,position:'bottom',labels:{boxWidth:9,padding:10,font:{size:10},usePointStyle:true}}}}
});

// Upload trend
new Chart(document.getElementById('trendChart'),{
  type:'line',
  data:{
    labels:<?= json_encode($trend_labels) ?>,
    datasets:[
      {label:'Materials',data:<?= json_encode($trend_mats) ?>,borderColor:C.primary,backgroundColor:'rgba(47,72,109,.1)',fill:true,tension:.4,pointRadius:4,pointBackgroundColor:C.primary},
      {label:'Lectures',data:<?= json_encode($trend_lecs) ?>,borderColor:C.dark,backgroundColor:'rgba(34,49,72,.07)',fill:true,tension:.4,pointRadius:4,pointBackgroundColor:C.dark}
    ]
  },
  options:{responsive:true,maintainAspectRatio:false,...tipOpts,plugins:{...tipOpts.plugins,legend:{display:true,position:'bottom',labels:{boxWidth:9,padding:8,font:{size:10},usePointStyle:true}}},scales:{y:{beginAtZero:true,grid:{color:'rgba(0,0,0,.04)'},ticks:{font:{size:10}}},x:{grid:{display:false},ticks:{font:{size:9}}}}}
});

// Material type
new Chart(document.getElementById('typeChart'),{
  type:'doughnut',
  data:{
    labels:['Notes','Sample Papers','Lectures (Videos)'],
    datasets:[{
      data:[<?= $notes_count ?>, <?= $sample_count ?>, <?= $total_lectures ?>],
      backgroundColor:[C.dark,C.warning,C.primary],
      borderWidth:0,hoverOffset:6
    }]
  },
  options:{responsive:true,maintainAspectRatio:false,...tipOpts,plugins:{...tipOpts.plugins,legend:{display:true,position:'bottom',labels:{boxWidth:9,padding:10,font:{size:10},usePointStyle:true}}}}
});
</script>
</body>
</html>