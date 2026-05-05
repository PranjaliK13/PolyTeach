<?php
session_start();
require_once "../config.php";
$admin_name = $_SESSION['admin_name'] ?? "Admin";

// ── FILTERS ────────────────────────────────────────────────────────────
$filter_teacher  = isset($_GET['teacher'])  ? (int)$_GET['teacher']      : 0;
$filter_semester = isset($_GET['semester']) ? (int)$_GET['semester']     : 0;
$filter_status   = isset($_GET['status'])   ? $_GET['status']            : 'all';
$filter_type     = isset($_GET['type'])     ? $_GET['type']              : 'all';
$search          = isset($_GET['search'])   ? trim($_GET['search'])      : '';

$limit  = 15;
$page   = max(1, (int)($_GET['page'] ?? 1));
$offset = ($page - 1) * $limit;

// ── BUILD WHERE ────────────────────────────────────────────────────────
$where_conditions = ["1=1"];
$params = []; $types = "";

if ($filter_teacher > 0)       { $where_conditions[] = "t.teacher_id = ?";  $params[] = $filter_teacher;  $types .= "i"; }
if ($filter_semester > 0)      { $where_conditions[] = "t.semester = ?";     $params[] = $filter_semester; $types .= "i"; }
if ($filter_status !== 'all')  { $where_conditions[] = "t.status = ?";       $params[] = $filter_status;   $types .= "s"; }
if ($filter_type   !== 'all')  { $where_conditions[] = "t.test_type = ?";    $params[] = $filter_type;     $types .= "s"; }
if (!empty($search)) {
    $where_conditions[] = "(t.title LIKE ? OR sm.subject_name LIKE ? OR teach.full_name LIKE ?)";
    $sp = "%$search%"; $params[] = $sp; $params[] = $sp; $params[] = $sp; $types .= "sss";
}
$where_clause = implode(" AND ", $where_conditions);

// ── COUNT ──────────────────────────────────────────────────────────────
$count_sql = "SELECT COUNT(*) as total FROM tests t
              JOIN teachers teach ON t.teacher_id = teach.teacher_id
              JOIN subjects_master sm ON t.subject_id = sm.subject_id
              WHERE $where_clause";
if (!empty($params)) {
    $sc = $conn->prepare($count_sql); $sc->bind_param($types, ...$params); $sc->execute();
    $total = $sc->get_result()->fetch_assoc()['total'];
} else {
    $total = $conn->query($count_sql)->fetch_assoc()['total'];
}
$total_pages = max(1, ceil($total / $limit));

// ── FETCH TESTS ────────────────────────────────────────────────────────
$sql = "SELECT t.*, teach.full_name as teacher_name, sm.subject_name, sm.subject_code,
        (SELECT COUNT(*) FROM test_mcq_questions    WHERE test_id = t.test_id) as mcq_count,
        (SELECT COUNT(*) FROM test_theory_questions WHERE test_id = t.test_id) as theory_count,
        (SELECT COUNT(*) FROM test_attempts         WHERE test_id = t.test_id) as attempt_count,
        (SELECT COUNT(*) FROM test_attempts         WHERE test_id = t.test_id AND pass_status='pass') as pass_count
        FROM tests t
        JOIN teachers teach ON t.teacher_id = teach.teacher_id
        JOIN subjects_master sm ON t.subject_id = sm.subject_id
        WHERE $where_clause ORDER BY t.created_at DESC LIMIT ? OFFSET ?";
$p2 = $params; $p2[] = $limit; $p2[] = $offset; $t2 = $types."ii";
$stmt = $conn->prepare($sql); $stmt->bind_param($t2, ...$p2); $stmt->execute();
$tests = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

// ── TEACHERS LIST ──────────────────────────────────────────────────────
$teachers = $conn->query("SELECT teacher_id, full_name FROM teachers ORDER BY full_name")->fetch_all(MYSQLI_ASSOC);

// ── STATS ──────────────────────────────────────────────────────────────
$stats = $conn->query("SELECT
    COUNT(*) as total_tests,
    SUM(CASE WHEN status='active' THEN 1 ELSE 0 END) as active_tests,
    SUM(CASE WHEN status='draft'  THEN 1 ELSE 0 END) as draft_tests,
    (SELECT COUNT(*) FROM test_attempts) as total_attempts,
    (SELECT COUNT(*) FROM test_attempts WHERE pass_status='pass') as total_passed
    FROM tests")->fetch_assoc();

// ── TYPE CHART ─────────────────────────────────────────────────────────
$type_chart = [];
$tcq = $conn->query("SELECT test_type, COUNT(*) as c FROM tests GROUP BY test_type");
while($r = mysqli_fetch_assoc($tcq)) $type_chart[] = $r;

// ── SEMESTER CHART ─────────────────────────────────────────────────────
$sem_chart = [];
$scq = $conn->query("SELECT semester, COUNT(*) as c FROM tests GROUP BY semester ORDER BY semester");
while($r = mysqli_fetch_assoc($scq)) $sem_chart[] = $r;
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1.0">
<title>PolyTeach — Manage Tests</title>
<link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<style>
:root{
  --dark:#223148;--primary:#2f486d;--cream:#f3eae0;--taupe:#d2c7b8;
  --white:#fff;--text:#1a2535;--muted:#6b7a8d;
  --success:#3d8c5f;--warning:#c47c2a;--danger:#b84040;
  --info:#2e6b8a;--sw:265px;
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
.ic-i{background:#d4e8f0;color:var(--info);}
.sc-info h3{font-size:22px;font-weight:800;color:var(--dark);line-height:1;}
.sc-info p{font-size:11px;color:var(--muted);font-weight:500;margin-top:2px;}

/* ── CHARTS ── */
.g2{display:grid;grid-template-columns:1fr 1fr;gap:18px;margin-bottom:20px;}
.box{background:var(--white);border-radius:15px;padding:20px;box-shadow:0 3px 16px rgba(34,49,72,.07);border:1px solid rgba(210,199,184,.3);}
.sh{font-size:13px;font-weight:700;color:var(--dark);display:flex;align-items:center;gap:9px;margin-bottom:14px;padding-bottom:9px;border-bottom:2px solid var(--taupe);}
.sh i{color:var(--primary);}
.cw{height:195px;position:relative;}

/* ── FILTER BAR ── */
.filter-bar{background:var(--white);border-radius:13px;padding:14px 18px;margin-bottom:18px;display:flex;gap:9px;align-items:center;flex-wrap:wrap;box-shadow:0 2px 10px rgba(34,49,72,.06);border:1px solid rgba(210,199,184,.3);}
.filter-bar input,.filter-bar select{padding:8px 12px;border:1px solid var(--taupe);border-radius:9px;font-size:12.5px;color:var(--text);background:var(--white);font-family:'Poppins',sans-serif;outline:none;transition:border-color .2s;}
.filter-bar input:focus,.filter-bar select:focus{border-color:var(--primary);}
.filter-bar input[type=text]{flex:1;min-width:180px;}
.btn{padding:8px 16px;border:none;border-radius:9px;font-size:12.5px;font-weight:600;cursor:pointer;display:inline-flex;align-items:center;gap:7px;text-decoration:none;transition:all .2s;font-family:'Poppins',sans-serif;}
.btn-p{background:var(--primary);color:#fff;}.btn-p:hover{background:var(--dark);}
.btn-c{background:var(--taupe);color:var(--dark);}.btn-c:hover{background:#c0b4a4;}
.btn-exp{background:#fdebd0;color:var(--warning);border:1px solid rgba(196,124,42,.25);}.btn-exp:hover{background:var(--warning);color:#fff;}

/* ── SECTION HEADER ── */
.sec-head{display:flex;justify-content:space-between;align-items:center;margin-bottom:14px;flex-wrap:wrap;gap:10px;}
.sec-head h3{font-size:14px;font-weight:700;color:var(--dark);display:flex;align-items:center;gap:8px;}
.sec-head h3 i{color:var(--primary);}
.result-count{font-size:12px;color:var(--muted);font-weight:500;}

/* ── TABLE ── */
.tbl-wrap{background:var(--white);border-radius:15px;overflow:hidden;box-shadow:0 3px 16px rgba(34,49,72,.07);border:1px solid rgba(210,199,184,.3);}
.tbl-scroll{overflow-x:auto;}
table{width:100%;border-collapse:collapse;font-size:13px;min-width:1100px;}
thead tr{background:var(--dark);}
th{padding:13px 14px;color:var(--cream);font-size:10.5px;font-weight:700;text-transform:uppercase;letter-spacing:.8px;text-align:left;white-space:nowrap;}
td{padding:13px 14px;border-bottom:1px solid rgba(210,199,184,.25);vertical-align:middle;}
tbody tr:hover{background:rgba(243,234,224,.4);}
tbody tr:last-child td{border-bottom:none;}

/* Badges */
.bdg{display:inline-flex;align-items:center;gap:4px;padding:3px 9px;border-radius:20px;font-size:10px;font-weight:700;white-space:nowrap;}
.bdg-mcq    {background:#e8f0fe;color:#1a56b0;}
.bdg-theory {background:#f3e5f5;color:#6a1b9a;}
.bdg-mixed  {background:#fce4ec;color:#ad1457;}
.bdg-active {background:#d6ede2;color:var(--success);}
.bdg-draft  {background:#fdebd0;color:var(--warning);}
.bdg-expired{background:rgba(184,64,64,.1);color:var(--danger);}

/* Pass rate pill */
.pr-pill{display:inline-block;padding:3px 9px;border-radius:20px;font-size:11px;font-weight:700;}
.pr-good{background:#d6ede2;color:var(--success);}
.pr-bad {background:#fdebd0;color:var(--warning);}

/* Action buttons */
.act-btn{width:28px;height:28px;border-radius:7px;border:none;display:inline-flex;align-items:center;justify-content:center;cursor:pointer;font-size:11px;text-decoration:none;transition:all .2s;}
.av{background:rgba(47,72,109,.1);color:var(--primary);}.av:hover{background:var(--primary);color:#fff;}
.ad{background:rgba(184,64,64,.1);color:var(--danger);}.ad:hover{background:var(--danger);color:#fff;}

/* ── PAGINATION ── */
.pag{display:flex;gap:6px;justify-content:center;margin-top:16px;flex-wrap:wrap;}
.pag a{padding:7px 13px;border-radius:8px;text-decoration:none;font-size:13px;font-weight:600;background:var(--white);color:var(--primary);border:1px solid var(--taupe);transition:all .2s;}
.pag a.active{background:var(--dark);color:#fff;border-color:var(--dark);}
.pag a:hover:not(.active){background:var(--cream);}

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
    <a href="manage_students.php"><i class="fa fa-user-graduate"></i> Students</a>
    <a href="manage_tests.php" class="active"><i class="fa fa-file-circle-check"></i> Tests</a>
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
      <div class="pg-title">Manage <em>Tests</em></div>
    </div>
    <div class="welcome-pill">👋 Welcome, <em><?= htmlspecialchars($admin_name) ?></em></div>
  </div>

  <!-- STATS -->
  <div class="stat-row">
    <div class="sc">
      <div class="sc-icon ic-d"><i class="fa fa-file-circle-check"></i></div>
      <div class="sc-info"><h3><?= $stats['total_tests'] ?></h3><p>Total Tests</p></div>
    </div>
    <div class="sc">
      <div class="sc-icon ic-s"><i class="fa fa-circle-check"></i></div>
      <div class="sc-info"><h3><?= $stats['active_tests'] ?></h3><p>Active Tests</p></div>
    </div>
    <div class="sc">
      <div class="sc-icon ic-w"><i class="fa fa-pen-to-square"></i></div>
      <div class="sc-info"><h3><?= $stats['draft_tests'] ?></h3><p>Draft Tests</p></div>
    </div>
    <div class="sc">
      <div class="sc-icon ic-p"><i class="fa fa-users"></i></div>
      <div class="sc-info"><h3><?= $stats['total_attempts'] ?></h3><p>Total Attempts</p></div>
    </div>
    <div class="sc">
      <div class="sc-icon ic-i"><i class="fa fa-trophy"></i></div>
      <div class="sc-info">
        <h3><?= $stats['total_attempts'] > 0 ? round(($stats['total_passed']/$stats['total_attempts'])*100) : 0 ?>%</h3>
        <p>Overall Pass Rate</p>
      </div>
    </div>
  </div>

  <!-- CHARTS -->
  <div class="g2">
    <div class="box">
      <div class="sh"><i class="fa fa-layer-group"></i> Tests by Semester</div>
      <div class="cw"><canvas id="semChart"></canvas></div>
    </div>
    <div class="box">
      <div class="sh"><i class="fa fa-shapes"></i> Tests by Type</div>
      <div class="cw"><canvas id="typeChart"></canvas></div>
    </div>
  </div>

  <!-- FILTER BAR -->
  <form method="GET" class="filter-bar">
    <input type="text" name="search" placeholder="Search tests, subjects, teachers..."
           value="<?= htmlspecialchars($search) ?>">
    <select name="teacher">
      <option value="0">All Teachers</option>
      <?php foreach($teachers as $tc): ?>
      <option value="<?= $tc['teacher_id'] ?>" <?= $filter_teacher==$tc['teacher_id']?'selected':'' ?>>
        <?= htmlspecialchars($tc['full_name']) ?>
      </option>
      <?php endforeach; ?>
    </select>
    <select name="semester">
      <option value="0">All Semesters</option>
      <?php for($i=1;$i<=6;$i++): ?>
      <option value="<?= $i ?>" <?= $filter_semester==$i?'selected':'' ?>>Sem <?= $i ?></option>
      <?php endfor; ?>
    </select>
    <select name="status">
      <option value="all">All Status</option>
      <option value="active"  <?= $filter_status==='active' ?'selected':'' ?>>Active</option>
      <option value="draft"   <?= $filter_status==='draft'  ?'selected':'' ?>>Draft</option>
      <option value="expired" <?= $filter_status==='expired'?'selected':'' ?>>Expired</option>
    </select>
    <select name="type">
      <option value="all">All Types</option>
      <option value="mcq"    <?= $filter_type==='mcq'   ?'selected':'' ?>>MCQ</option>
      <option value="theory" <?= $filter_type==='theory'?'selected':'' ?>>Theory</option>
      <option value="mixed"  <?= $filter_type==='mixed' ?'selected':'' ?>>Mixed</option>
    </select>
    <button type="submit" class="btn btn-p"><i class="fa fa-filter"></i> Filter</button>
    <a href="manage_tests.php" class="btn btn-c"><i class="fa fa-rotate"></i> Reset</a>
    <a href="#" onclick="exportToCSV();return false;" class="btn btn-exp">
      <i class="fa fa-download"></i> Export CSV
    </a>
  </form>

  <!-- SECTION HEADER -->
  <div class="sec-head">
    <h3><i class="fa fa-table-list"></i> Tests List
      <span class="result-count">(<?= $total ?> found)</span>
    </h3>
  </div>

  <!-- TABLE -->
  <div class="tbl-wrap">
    <div class="tbl-scroll">
      <?php if(count($tests) > 0): ?>
      <table id="testsTable">
        <thead>
          <tr>
            <th>#</th>
            <th>Title</th>
            <th>Teacher</th>
            <th>Subject</th>
            <th>Sem</th>
            <th>Type</th>
            <th>Marks</th>
            <th>Questions</th>
            <th>Attempts</th>
            <th>Pass Rate</th>
            <th>Status</th>
            <th>Deadline</th>
            <th>Actions</th>
          </tr>
        </thead>
        <tbody>
        <?php foreach($tests as $test):
          $pass_rate = $test['attempt_count'] > 0
            ? round(($test['pass_count'] / $test['attempt_count']) * 100) : 0;
          $now = new DateTime();
          $deadline = new DateTime($test['available_till']);
          $is_expired = ($now > $deadline);
          $status_key = $is_expired ? 'expired' : $test['status'];
        ?>
        <tr>
          <td style="color:var(--muted);font-size:11px;"><?= $test['test_id'] ?></td>
          <td style="max-width:190px;">
            <strong style="color:var(--dark);"><?= htmlspecialchars($test['title']) ?></strong>
            <?php if(!empty($test['unit'])): ?>
              <br><small style="color:var(--muted);"><?= htmlspecialchars($test['unit']) ?></small>
            <?php endif; ?>
          </td>
          <td style="color:var(--text);font-size:12.5px;"><?= htmlspecialchars($test['teacher_name']) ?></td>
          <td>
            <span style="font-size:11px;font-weight:700;color:var(--primary);"><?= htmlspecialchars($test['subject_code']) ?></span><br>
            <small style="color:var(--muted);font-size:10px;"><?= htmlspecialchars(substr($test['subject_name'],0,20)) ?>...</small>
          </td>
          <td style="text-align:center;font-weight:700;color:var(--dark);"><?= $test['semester'] ?></td>
          <td><span class="bdg bdg-<?= $test['test_type'] ?>"><?= strtoupper($test['test_type']) ?></span></td>
          <td style="font-weight:700;color:var(--dark);"><?= $test['total_marks'] ?></td>
          <td>
            <?php if($test['mcq_count']>0): ?>
              <span style="font-size:11px;color:var(--primary);font-weight:600;">
                <i class="fa fa-list-check"></i> <?= $test['mcq_count'] ?> MCQ
              </span><br>
            <?php endif; ?>
            <?php if($test['theory_count']>0): ?>
              <span style="font-size:11px;color:#6a1b9a;font-weight:600;">
                <i class="fa fa-pen"></i> <?= $test['theory_count'] ?> Theory
              </span>
            <?php endif; ?>
          </td>
          <td style="font-weight:700;color:var(--dark);text-align:center;"><?= $test['attempt_count'] ?></td>
          <td>
            <span class="pr-pill <?= $pass_rate>=60?'pr-good':'pr-bad' ?>"><?= $pass_rate ?>%</span>
          </td>
          <td><span class="bdg bdg-<?= $status_key ?>"><?= strtoupper($status_key) ?></span></td>
          <td>
            <span style="font-size:11.5px;color:var(--muted);">
              <?= date('d M Y', strtotime($test['available_till'])) ?>
            </span>
          </td>
          <td>
            <div style="display:flex;gap:5px;">
              <a href="view_test.php?id=<?= $test['test_id'] ?>" class="act-btn av" title="View">
                <i class="fa fa-eye"></i>
              </a>
              <a href="delete_test.php?id=<?= $test['test_id'] ?>" class="act-btn ad" title="Delete"
                 onclick="return confirm('Delete this test? All questions and attempts will also be deleted!')">
                <i class="fa fa-trash"></i>
              </a>
            </div>
          </td>
        </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      <?php else: ?>
      <div class="empty-st">
        <i class="fa fa-file-circle-xmark"></i>
        <h4>No tests found</h4>
        <p>Try adjusting your filters or search query.</p>
      </div>
      <?php endif; ?>
    </div>
  </div>

  <!-- PAGINATION -->
  <?php if($total_pages > 1): ?>
  <div class="pag">
    <?php if($page > 1): ?>
      <a href="?<?= http_build_query(array_merge($_GET,['page'=>$page-1])) ?>">
        <i class="fa fa-chevron-left"></i>
      </a>
    <?php endif; ?>
    <?php for($i=max(1,$page-2);$i<=min($total_pages,$page+2);$i++): ?>
      <a href="?<?= http_build_query(array_merge($_GET,['page'=>$i])) ?>"
         class="<?= $i===$page?'active':'' ?>"><?= $i ?></a>
    <?php endfor; ?>
    <?php if($page < $total_pages): ?>
      <a href="?<?= http_build_query(array_merge($_GET,['page'=>$page+1])) ?>">
        <i class="fa fa-chevron-right"></i>
      </a>
    <?php endif; ?>
  </div>
  <?php endif; ?>

</div><!-- /main -->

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

// ── CHARTS ───────────────────────────────────────────
const C = {
    dark:'#223148', primary:'#2f486d', cream:'#f3eae0', taupe:'#d2c7b8',
    success:'#3d8c5f', warning:'#c47c2a', info:'#2e6b8a',
    palette:['#223148','#2f486d','#3d6645','#c47c2a','#d2c7b8','#7b3f6b','#5a4a8a']
};
const tipOpts = {
    plugins:{
        tooltip:{backgroundColor:C.dark,titleColor:C.cream,bodyColor:C.taupe,padding:10,cornerRadius:8}
    }
};

// Semester Bar Chart
new Chart(document.getElementById('semChart'), {
    type:'bar',
    data:{
        labels: <?= json_encode(array_map(fn($r)=>'Sem '.$r['semester'], $sem_chart)) ?>,
        datasets:[{
            label:'Tests',
            data: <?= json_encode(array_column($sem_chart,'c')) ?>,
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
            x:{grid:{display:false}, ticks:{font:{size:10}}}
        }
    }
});

// Type Doughnut Chart
new Chart(document.getElementById('typeChart'), {
    type:'doughnut',
    data:{
        labels: <?= json_encode(array_map(fn($r)=>strtoupper($r['test_type']), $type_chart)) ?>,
        datasets:[{
            data: <?= json_encode(array_column($type_chart,'c')) ?>,
            backgroundColor:['#1a56b0','#6a1b9a','#ad1457'],
            borderWidth:0,
            hoverOffset:6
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

// ── EXPORT CSV ───────────────────────────────────────
function exportToCSV(){
    const table = document.getElementById('testsTable');
    if(!table) return;
    let csv = [];
    const headers = [];
    for(let th of table.querySelectorAll('thead th')){
        if(th.textContent.trim() !== 'Actions') headers.push(th.textContent.trim());
    }
    csv.push(headers.join(','));
    for(let row of table.querySelectorAll('tbody tr')){
        const cells = row.querySelectorAll('td');
        const rowData = [];
        for(let i=0;i<cells.length-1;i++){
            rowData.push('"'+cells[i].textContent.trim().replace(/\s+/g,' ')+'"');
        }
        csv.push(rowData.join(','));
    }
    const blob = new Blob([csv.join('\n')],{type:'text/csv'});
    const url  = URL.createObjectURL(blob);
    const a    = document.createElement('a');
    a.href = url; a.download = 'polyteach_tests_'+new Date().toISOString().split('T')[0]+'.csv';
    a.click(); URL.revokeObjectURL(url);
}
</script>
</body>
</html>