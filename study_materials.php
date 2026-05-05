<?php
ini_set('display_errors',1);error_reporting(E_ALL);
session_start();require_once "../config.php";
$admin_name=$_SESSION['admin_name']??"Admin";
$active_tab=$_GET['tab']??"materials";

if(isset($_GET['delete_material'])){
    $mid=(int)$_GET['delete_material'];
    $r=mysqli_fetch_assoc(mysqli_query($conn,"SELECT file_path FROM materials WHERE material_id=$mid"));
    if($r&&$r['file_path']&&file_exists("../".$r['file_path']))@unlink("../".$r['file_path']);
    mysqli_query($conn,"DELETE FROM materials WHERE material_id=$mid");
    mysqli_query($conn,"INSERT INTO admin_activity_log (action) VALUES ('Admin deleted material ID: $mid')");
    header("Location: study_materials.php?tab=materials");exit;
}
if(isset($_GET['delete_lecture'])){
    $lid=(int)$_GET['delete_lecture'];
    mysqli_query($conn,"DELETE FROM lectures WHERE lecture_id=$lid");
    mysqli_query($conn,"INSERT INTO admin_activity_log (action) VALUES ('Admin deleted lecture ID: $lid')");
    header("Location: study_materials.php?tab=lectures");exit;
}

$limit=12;
$page=isset($_GET['page'])&&is_numeric($_GET['page'])?(int)$_GET['page']:1;
$offset=($page-1)*$limit;
$search=trim($_GET['search']??"");
$f_sem=isset($_GET['semester'])?(int)$_GET['semester']:0;
$f_branch=trim($_GET['branch']??"");
$like="%$search%";

$branches_list=[];
$bq=mysqli_query($conn,"SELECT branch_name FROM branches ORDER BY branch_name");
while($r=mysqli_fetch_assoc($bq))$branches_list[]=$r['branch_name'];

$stat_mat=mysqli_fetch_assoc(mysqli_query($conn,"SELECT COUNT(*) AS t FROM materials WHERE status='approved'"))['t']??0;
$stat_lec=mysqli_fetch_assoc(mysqli_query($conn,"SELECT COUNT(*) AS t FROM lectures WHERE status='approved'"))['t']??0;
$stat_views=mysqli_fetch_assoc(mysqli_query($conn,"SELECT COUNT(*) AS t FROM lecture_views"))['t']??0;
$stat_teach=mysqli_fetch_assoc(mysqli_query($conn,"SELECT COUNT(DISTINCT teacher_id) AS t FROM materials WHERE status='approved'"))['t']??0;

// MATERIALS DATA
if($active_tab==="materials"){
    $where="1=1";$params=[];$types="";
    if($search!==""){$where.=" AND (m.title LIKE ? OR sm.subject_name LIKE ? OR t.full_name LIKE ?)";$params[]=$like;$params[]=$like;$params[]=$like;$types.="sss";}
    if($f_sem>0){$where.=" AND bs.semester=?";$params[]=$f_sem;$types.="i";}
    if($f_branch!==""){$where.=" AND bs.branch_id=(SELECT branch_id FROM branches WHERE branch_name=? LIMIT 1)";$params[]=$f_branch;$types.="s";}
    $base="FROM materials m JOIN subjects_master sm ON m.subject_id=sm.subject_id LEFT JOIN branch_subjects bs ON bs.subject_id=m.subject_id LEFT JOIN teachers t ON m.teacher_id=t.teacher_id";
    $cstmt=mysqli_prepare($conn,"SELECT COUNT(DISTINCT m.material_id) AS total $base WHERE $where");
    if(!empty($params))mysqli_stmt_bind_param($cstmt,$types,...$params);
    mysqli_stmt_execute($cstmt);
    $total_mat=mysqli_fetch_assoc(mysqli_stmt_get_result($cstmt))['total']??0;
    $total_pages_mat=max(1,ceil($total_mat/$limit));
    $fp=array_merge($params,[$offset,$limit]);
    $stmt=mysqli_prepare($conn,"SELECT DISTINCT m.material_id,m.title,m.description,m.file_type,m.file_path,m.material_type,m.status,m.created_at,sm.subject_name,sm.subject_code,t.full_name AS teacher_name $base WHERE $where ORDER BY m.created_at DESC LIMIT ?,?");
    mysqli_stmt_bind_param($stmt,$types."ii",...$fp);
    mysqli_stmt_execute($stmt);
    $materials=mysqli_stmt_get_result($stmt);
}

// LECTURES DATA
if($active_tab==="lectures"){
    $where="1=1";$params=[];$types="";
    if($search!==""){$where.=" AND (l.title LIKE ? OR sm.subject_name LIKE ? OR t.full_name LIKE ?)";$params[]=$like;$params[]=$like;$params[]=$like;$types.="sss";}
    if($f_sem>0){$where.=" AND bs.semester=?";$params[]=$f_sem;$types.="i";}
    if($f_branch!==""){$where.=" AND bs.branch_id=(SELECT branch_id FROM branches WHERE branch_name=? LIMIT 1)";$params[]=$f_branch;$types.="s";}
    $base="FROM lectures l JOIN subjects_master sm ON l.subject_id=sm.subject_id LEFT JOIN branch_subjects bs ON bs.subject_id=l.subject_id LEFT JOIN teachers t ON l.teacher_id=t.teacher_id";
    $cstmt=mysqli_prepare($conn,"SELECT COUNT(DISTINCT l.lecture_id) AS total $base WHERE $where");
    if(!empty($params))mysqli_stmt_bind_param($cstmt,$types,...$params);
    mysqli_stmt_execute($cstmt);
    $total_lec=mysqli_fetch_assoc(mysqli_stmt_get_result($cstmt))['total']??0;
    $total_pages_lec=max(1,ceil($total_lec/$limit));
    $fp=array_merge($params,[$offset,$limit]);
    $stmt=mysqli_prepare($conn,"SELECT DISTINCT l.lecture_id,l.title,l.video_url,l.status,l.created_at,sm.subject_name,sm.subject_code,t.full_name AS teacher_name,(SELECT COUNT(*) FROM lecture_views WHERE lecture_id=l.lecture_id) AS views,(SELECT COUNT(*) FROM lecture_comments WHERE lecture_id=l.lecture_id) AS comments $base WHERE $where ORDER BY l.created_at DESC LIMIT ?,?");
    mysqli_stmt_bind_param($stmt,$types."ii",...$fp);
    mysqli_stmt_execute($stmt);
    $lectures=mysqli_stmt_get_result($stmt);
}

function yt_thumb($url){preg_match('/(?:youtu\.be\/|v=|\/embed\/)([a-zA-Z0-9_-]{11})/',$url,$m);return isset($m[1])?"https://img.youtube.com/vi/{$m[1]}/mqdefault.jpg":'';}
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>PolyTeach — Content Manager</title>
<link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
<style>
:root{--dark:#223148;--primary:#2f486d;--cream:#f3eae0;--taupe:#d2c7b8;--white:#fff;--text:#1a2535;--muted:#6b7a8d;--success:#3d8c5f;--warning:#c47c2a;--danger:#b84040;--sw:265px;}
*{margin:0;padding:0;box-sizing:border-box;font-family:"Poppins",sans-serif;}
body{display:flex;background:var(--cream);color:var(--text);min-height:100vh;}
.overlay{display:none;position:fixed;inset:0;background:rgba(0,0,0,.5);z-index:900;backdrop-filter:blur(2px);}
.overlay.active{display:block;}
.sidebar{width:var(--sw);min-height:100vh;background:var(--dark);position:fixed;top:0;left:0;z-index:1000;display:flex;flex-direction:column;transition:transform .3s;overflow-y:auto;scrollbar-width:thin;scrollbar-color:var(--primary) transparent;}
.sidebar::-webkit-scrollbar{width:4px;}.sidebar::-webkit-scrollbar-thumb{background:var(--primary);border-radius:4px;}
.sb-head{padding:26px 22px 20px;border-bottom:1px solid rgba(255,255,255,.07);display:flex;align-items:center;gap:13px;background:rgba(0,0,0,.25);flex-shrink:0;}
.sb-logo{width:42px;height:42px;border-radius:10px;object-fit:cover;border:2px solid rgba(255,255,255,.15);}
.sb-logo-icon{width:42px;height:42px;border-radius:10px;background:var(--primary);display:flex;align-items:center;justify-content:center;font-size:20px;color:var(--cream);}
.sb-name{font-size:18px;font-weight:800;color:#fff;}.sb-role{font-size:9px;color:var(--taupe);text-transform:uppercase;letter-spacing:1.2px;font-weight:600;}
.sb-nav{padding:14px 12px;flex:1;}
.sb-sect{font-size:9px;font-weight:700;letter-spacing:1.6px;text-transform:uppercase;color:rgba(255,255,255,.3);padding:14px 10px 6px;}
.sb-nav a{display:flex;align-items:center;gap:12px;color:rgba(255,255,255,.65);text-decoration:none;padding:10px 12px;border-radius:10px;margin-bottom:2px;font-size:13.5px;font-weight:500;transition:all .2s;position:relative;}
.sb-nav a i{width:17px;text-align:center;font-size:14px;}
.sb-nav a:hover{background:rgba(255,255,255,.09);color:#fff;transform:translateX(3px);}
.sb-nav a.active{background:var(--primary);color:#fff;font-weight:600;box-shadow:0 4px 14px rgba(47,72,109,.45);}
.sb-nav a.active::before{content:"";position:absolute;left:0;top:20%;height:60%;width:3px;background:var(--taupe);border-radius:0 3px 3px 0;}
.sb-foot{padding:14px 12px;border-top:1px solid rgba(255,255,255,.07);flex-shrink:0;}
.sb-foot a{display:flex;align-items:center;gap:12px;color:#ffcc66;text-decoration:none;padding:10px 12px;border-radius:10px;font-size:13.5px;font-weight:600;background:rgba(255,204,102,.07);border:1px solid rgba(255,204,102,.15);transition:background .2s;}
.sb-foot a:hover{background:rgba(255,204,102,.14);}
.main{margin-left:var(--sw);width:calc(100% - var(--sw));padding:28px 32px;min-height:100vh;}
.topbar{display:flex;justify-content:space-between;align-items:center;margin-bottom:24px;gap:12px;flex-wrap:wrap;}
.topbar-l{display:flex;align-items:center;gap:14px;}
.menu-btn{display:none;width:38px;height:38px;border:none;background:var(--white);border-radius:10px;box-shadow:0 2px 8px rgba(0,0,0,.1);cursor:pointer;font-size:16px;color:var(--dark);align-items:center;justify-content:center;}
.pg-title{font-size:22px;font-weight:800;color:var(--dark);}.pg-title em{font-style:normal;color:var(--primary);}
.welcome-pill{background:var(--white);border:1px solid var(--taupe);padding:7px 16px;border-radius:50px;font-size:13px;font-weight:600;color:var(--dark);}
.welcome-pill em{font-style:normal;color:var(--primary);}
.qstats{display:grid;grid-template-columns:repeat(4,1fr);gap:14px;margin-bottom:22px;}
.qs{background:var(--white);border-radius:13px;padding:16px 18px;display:flex;align-items:center;gap:13px;box-shadow:0 3px 14px rgba(34,49,72,.07);border:1px solid rgba(210,199,184,.35);transition:transform .2s;}
.qs:hover{transform:translateY(-2px);}
.qs-icon{width:44px;height:44px;border-radius:11px;display:flex;align-items:center;justify-content:center;font-size:18px;flex-shrink:0;}
.ic-d{background:var(--dark);color:var(--cream);}.ic-p{background:var(--primary);color:var(--cream);}.ic-t{background:var(--taupe);color:var(--dark);}.ic-s{background:#d6ede2;color:var(--success);}
.qs-info h4{font-size:22px;font-weight:800;color:var(--dark);line-height:1;}.qs-info p{font-size:11px;color:var(--muted);font-weight:500;margin-top:2px;}
.card{background:var(--white);border-radius:15px;padding:22px;box-shadow:0 3px 16px rgba(34,49,72,.07);border:1px solid rgba(210,199,184,.3);}
.tabs{display:flex;gap:4px;margin-bottom:20px;background:rgba(210,199,184,.25);padding:5px;border-radius:12px;width:fit-content;}
.tab-btn{padding:10px 22px;border:none;border-radius:9px;font-size:13.5px;font-weight:600;cursor:pointer;background:transparent;color:var(--muted);transition:all .2s;display:flex;align-items:center;gap:8px;}
.tab-btn.active{background:var(--dark);color:#fff;box-shadow:0 3px 10px rgba(34,49,72,.25);}
.tab-btn:hover:not(.active){background:rgba(34,49,72,.08);color:var(--dark);}
.tab-count{background:rgba(255,255,255,.2);padding:1px 7px;border-radius:20px;font-size:11px;}
.tab-btn:not(.active) .tab-count{background:rgba(34,49,72,.1);color:var(--dark);}
.filters{display:flex;gap:10px;flex-wrap:wrap;margin-bottom:18px;align-items:center;}
.filters input,.filters select{padding:9px 13px;border:1px solid var(--taupe);border-radius:9px;font-size:13px;color:var(--text);background:var(--white);font-family:"Poppins",sans-serif;outline:none;transition:border-color .2s;}
.filters input{flex:1;min-width:200px;}.filters select{min-width:150px;}
.filters input:focus,.filters select:focus{border-color:var(--primary);}
.btn{padding:9px 18px;border:none;border-radius:9px;font-size:13px;font-weight:600;cursor:pointer;display:inline-flex;align-items:center;gap:7px;text-decoration:none;transition:all .2s;font-family:"Poppins",sans-serif;}
.btn-p{background:var(--primary);color:#fff;}.btn-p:hover{background:var(--dark);}
.btn-c{background:var(--taupe);color:var(--dark);}.btn-c:hover{background:#c0b4a4;}
.tbl-wrap{overflow-x:auto;}
table{width:100%;border-collapse:collapse;font-size:13px;min-width:900px;}
th{padding:11px 13px;background:var(--cream);color:var(--primary);font-weight:700;font-size:11px;text-transform:uppercase;letter-spacing:.5px;text-align:left;}
th:first-child{border-radius:8px 0 0 8px;}th:last-child{border-radius:0 8px 8px 0;}
td{padding:11px 13px;border-bottom:1px solid rgba(210,199,184,.35);color:var(--text);vertical-align:middle;}
tr:last-child td{border-bottom:none;}tr:hover td{background:rgba(243,234,224,.4);}
.bdg{display:inline-block;padding:3px 9px;border-radius:20px;font-size:10px;font-weight:700;}
.bdg-approved{background:#d6ede2;color:var(--success);}.bdg-pending{background:#fef3e2;color:var(--warning);}.bdg-rejected{background:#fde8e8;color:var(--danger);}
.bdg-notes{background:rgba(47,72,109,.1);color:var(--primary);}.bdg-sample_paper{background:rgba(196,124,42,.12);color:var(--warning);}
.type-pill{display:inline-block;padding:3px 9px;border-radius:20px;font-size:10px;font-weight:700;background:var(--cream);color:var(--dark);border:1px solid var(--taupe);}
.acts{display:flex;gap:7px;align-items:center;}
.act-btn{width:32px;height:32px;border-radius:8px;border:none;display:flex;align-items:center;justify-content:center;cursor:pointer;font-size:13px;text-decoration:none;transition:all .2s;}
.av{background:rgba(47,72,109,.1);color:var(--primary);}.av:hover{background:var(--primary);color:#fff;}
.ad{background:rgba(184,64,64,.1);color:var(--danger);}.ad:hover{background:var(--danger);color:#fff;}
.yt-thumb{width:88px;height:50px;border-radius:7px;object-fit:cover;border:2px solid var(--taupe);display:block;}
.yt-empty{width:88px;height:50px;border-radius:7px;background:var(--cream);display:flex;align-items:center;justify-content:center;color:var(--muted);font-size:16px;border:2px solid var(--taupe);}
.sub-code{font-size:10px;background:var(--cream);color:var(--primary);padding:1px 6px;border-radius:4px;font-weight:700;border:1px solid var(--taupe);}
.sub-name{font-size:12px;color:var(--muted);margin-top:2px;}
.empty-st{text-align:center;padding:55px 20px;color:var(--muted);}
.empty-st i{font-size:44px;opacity:.28;display:block;margin-bottom:12px;}
.empty-st h4{font-size:15px;font-weight:700;color:var(--dark);margin-bottom:5px;}.empty-st p{font-size:12.5px;}
.pag{display:flex;gap:6px;justify-content:flex-end;margin-top:16px;flex-wrap:wrap;}
.pag a{padding:7px 13px;border-radius:8px;text-decoration:none;font-size:13px;font-weight:600;background:var(--white);color:var(--primary);border:1px solid var(--taupe);transition:all .2s;}
.pag a.active{background:var(--dark);color:#fff;border-color:var(--dark);}
.pag a:hover:not(.active){background:var(--cream);}
@media(max-width:1100px){.qstats{grid-template-columns:repeat(2,1fr);}}
@media(max-width:900px){.menu-btn{display:flex !important;}.sidebar{transform:translateX(-100%);}.sidebar.open{transform:translateX(0);}.main{margin-left:0;width:100%;padding:18px 16px;}}
@media(max-width:600px){.qstats{grid-template-columns:1fr 1fr;}.filters{flex-direction:column;}.filters input,.filters select,.btn{width:100%;}.pg-title{font-size:18px;}.tabs{width:100%;}.tab-btn{flex:1;justify-content:center;}}
</style>
</head>
<body>
<div class="overlay" id="ov" onclick="closeSB()"></div>
<div class="sidebar" id="sb">
  <div class="sb-head">
    <img src="../logo.jpeg" alt="Logo" class="sb-logo" onerror="this.style.display='none';this.nextElementSibling.style.display='flex';">
    <div class="sb-logo-icon" style="display:none;"><i class="fa fa-graduation-cap"></i></div>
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
    <a href="study_materials.php" class="active"><i class="fa fa-book-open"></i> Content</a>
    <a href="content_overview.php"><i class="fa fa-chart-pie"></i> Content Overview</a>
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
      <div class="pg-title">Content <em>Manager</em></div>
    </div>
    <div class="welcome-pill">&#x1F44B; Welcome, <em><?php echo htmlspecialchars($admin_name); ?></em></div>
  </div>
  <div class="qstats">
    <div class="qs"><div class="qs-icon ic-d"><i class="fa fa-file-pdf"></i></div><div class="qs-info"><h4><?php echo $stat_mat; ?></h4><p>Study Materials</p></div></div>
    <div class="qs"><div class="qs-icon ic-p"><i class="fa fa-video"></i></div><div class="qs-info"><h4><?php echo $stat_lec; ?></h4><p>Lectures</p></div></div>
    <div class="qs"><div class="qs-icon ic-t"><i class="fa fa-eye"></i></div><div class="qs-info"><h4><?php echo $stat_views; ?></h4><p>Total Views</p></div></div>
    <div class="qs"><div class="qs-icon ic-s"><i class="fa fa-chalkboard-teacher"></i></div><div class="qs-info"><h4><?php echo $stat_teach; ?></h4><p>Contributors</p></div></div>
  </div>
  <div class="card">
    <div class="tabs">
      <button class="tab-btn <?php echo $active_tab==="materials"?"active":""; ?>" onclick="goTab('materials')">
        <i class="fa fa-file-pdf"></i> Study Materials <span class="tab-count"><?php echo $stat_mat; ?></span>
      </button>
      <button class="tab-btn <?php echo $active_tab==="lectures"?"active":""; ?>" onclick="goTab('lectures')">
        <i class="fa fa-video"></i> Lectures <span class="tab-count"><?php echo $stat_lec; ?></span>
      </button>
    </div>

    <?php if($active_tab==="materials"): ?>
    <form method="GET" class="filters">
      <input type="hidden" name="tab" value="materials">
      <input type="text" name="search" placeholder="Search title, subject, teacher..." value="<?php echo htmlspecialchars($search); ?>">
      <select name="semester">
        <option value="0">All Semesters</option>
        <?php for($i=1;$i<=6;$i++): ?><option value="<?php echo $i; ?>" <?php echo $f_sem===$i?"selected":""; ?>>Semester <?php echo $i; ?></option><?php endfor; ?>
      </select>
      <select name="branch">
        <option value="">All Branches</option>
        <?php foreach($branches_list as $b): ?><option value="<?php echo htmlspecialchars($b); ?>" <?php echo $f_branch===$b?"selected":""; ?>><?php echo htmlspecialchars($b); ?></option><?php endforeach; ?>
      </select>
      <button type="submit" class="btn btn-p"><i class="fa fa-search"></i> Filter</button>
      <a href="?tab=materials" class="btn btn-c"><i class="fa fa-rotate"></i> Clear</a>
    </form>
    <div class="tbl-wrap">
      <table>
        <thead><tr><th>#</th><th>Title</th><th>Subject</th><th>Type</th><th>Teacher</th><th>Status</th><th>Date</th><th>Actions</th></tr></thead>
        <tbody>
        <?php if(isset($materials)&&mysqli_num_rows($materials)>0): while($row=mysqli_fetch_assoc($materials)): ?>
        <tr>
          <td style="color:var(--muted);font-size:11px;">#<?php echo $row['material_id']; ?></td>
          <td><strong><?php echo htmlspecialchars($row['title']); ?></strong><?php if($row['description']): ?><div class="sub-name"><?php echo htmlspecialchars(substr($row['description'],0,45)); ?>...</div><?php endif; ?></td>
          <td><span class="sub-code"><?php echo htmlspecialchars($row['subject_code']); ?></span><div class="sub-name"><?php echo htmlspecialchars(substr($row['subject_name'],0,28)); ?></div></td>
          <td><span class="type-pill"><?php echo strtoupper($row['file_type']); ?></span><br><span class="bdg bdg-<?php echo $row['material_type']; ?>" style="margin-top:4px;display:inline-block;"><?php echo $row['material_type']==="notes"?"Notes":"Sample Paper"; ?></span></td>
          <td style="font-size:12.5px;"><?php echo htmlspecialchars($row['teacher_name']??"&#8212;"); ?></td>
          <td><span class="bdg bdg-<?php echo $row['status']; ?>"><?php echo ucfirst($row['status']); ?></span></td>
          <td style="font-size:11.5px;color:var(--muted);"><?php echo date('d M Y',strtotime($row['created_at'])); ?></td>
          <td><div class="acts">
            <?php if($row['file_path']): ?><a href="<?php echo htmlspecialchars($row['file_path']); ?>" target="_blank" class="act-btn av" title="View"><i class="fa fa-eye"></i></a><?php endif; ?>
            <a href="?tab=materials&delete_material=<?php echo $row['material_id']; ?>" class="act-btn ad" title="Delete" onclick="return confirm('Delete this material?')"><i class="fa fa-trash"></i></a>
          </div></td>
        </tr>
        <?php endwhile; else: ?>
        <tr><td colspan="8"><div class="empty-st"><i class="fa fa-file-circle-xmark"></i><h4>No materials found</h4><p>Try adjusting your filters</p></div></td></tr>
        <?php endif; ?>
        </tbody>
      </table>
    </div>
    <?php if(($total_pages_mat??1)>1): ?>
    <div class="pag">
      <?php for($i=1;$i<=$total_pages_mat;$i++): ?>
      <a href="?<?php echo http_build_query(['tab'=>'materials','search'=>$search,'semester'=>$f_sem,'branch'=>$f_branch,'page'=>$i]); ?>" class="<?php echo $i===$page?'active':''; ?>"><?php echo $i; ?></a>
      <?php endfor; ?>
    </div>
    <?php endif; ?>
    <?php endif; ?>

    <?php if($active_tab==="lectures"): ?>
    <form method="GET" class="filters">
      <input type="hidden" name="tab" value="lectures">
      <input type="text" name="search" placeholder="Search title, subject, teacher..." value="<?php echo htmlspecialchars($search); ?>">
      <select name="semester">
        <option value="0">All Semesters</option>
        <?php for($i=1;$i<=6;$i++): ?><option value="<?php echo $i; ?>" <?php echo $f_sem===$i?"selected":""; ?>>Semester <?php echo $i; ?></option><?php endfor; ?>
      </select>
      <select name="branch">
        <option value="">All Branches</option>
        <?php foreach($branches_list as $b): ?><option value="<?php echo htmlspecialchars($b); ?>" <?php echo $f_branch===$b?"selected":""; ?>><?php echo htmlspecialchars($b); ?></option><?php endforeach; ?>
      </select>
      <button type="submit" class="btn btn-p"><i class="fa fa-search"></i> Filter</button>
      <a href="?tab=lectures" class="btn btn-c"><i class="fa fa-rotate"></i> Clear</a>
    </form>
    <div class="tbl-wrap">
      <table>
        <thead><tr><th>#</th><th>Preview</th><th>Title</th><th>Subject</th><th>Teacher</th><th>Views</th><th>Comments</th><th>Status</th><th>Date</th><th>Actions</th></tr></thead>
        <tbody>
        <?php if(isset($lectures)&&mysqli_num_rows($lectures)>0): while($row=mysqli_fetch_assoc($lectures)): $thumb=yt_thumb($row['video_url']); ?>
        <tr>
          <td style="color:var(--muted);font-size:11px;">#<?php echo $row['lecture_id']; ?></td>
          <td><?php if($thumb): ?><a href="<?php echo htmlspecialchars($row['video_url']); ?>" target="_blank"><img src="<?php echo $thumb; ?>" class="yt-thumb" alt="thumb"></a><?php else: ?><div class="yt-empty"><i class="fa fa-video"></i></div><?php endif; ?></td>
          <td><strong><?php echo htmlspecialchars($row['title']); ?></strong></td>
          <td><span class="sub-code"><?php echo htmlspecialchars($row['subject_code']); ?></span><div class="sub-name"><?php echo htmlspecialchars(substr($row['subject_name'],0,28)); ?></div></td>
          <td style="font-size:12.5px;"><?php echo htmlspecialchars($row['teacher_name']??"&#8212;"); ?></td>
          <td><span style="display:flex;align-items:center;gap:4px;font-size:12.5px;"><i class="fa fa-eye" style="color:var(--primary);"></i><?php echo $row['views']; ?></span></td>
          <td><span style="display:flex;align-items:center;gap:4px;font-size:12.5px;"><i class="fa fa-comment" style="color:var(--taupe);"></i><?php echo $row['comments']; ?></span></td>
          <td><span class="bdg bdg-<?php echo $row['status']; ?>"><?php echo ucfirst($row['status']); ?></span></td>
          <td style="font-size:11.5px;color:var(--muted);"><?php echo date('d M Y',strtotime($row['created_at'])); ?></td>
          <td><div class="acts">
            <a href="<?php echo htmlspecialchars($row['video_url']); ?>" target="_blank" class="act-btn av" title="Watch"><i class="fa fa-play"></i></a>
            <a href="?tab=lectures&delete_lecture=<?php echo $row['lecture_id']; ?>" class="act-btn ad" title="Delete" onclick="return confirm('Delete this lecture?')"><i class="fa fa-trash"></i></a>
          </div></td>
        </tr>
        <?php endwhile; else: ?>
        <tr><td colspan="10"><div class="empty-st"><i class="fa fa-video-slash"></i><h4>No lectures found</h4><p>Try adjusting your filters</p></div></td></tr>
        <?php endif; ?>
        </tbody>
      </table>
    </div>
    <?php if(($total_pages_lec??1)>1): ?>
    <div class="pag">
      <?php for($i=1;$i<=$total_pages_lec;$i++): ?>
      <a href="?<?php echo http_build_query(['tab'=>'lectures','search'=>$search,'semester'=>$f_sem,'branch'=>$f_branch,'page'=>$i]); ?>" class="<?php echo $i===$page?'active':''; ?>"><?php echo $i; ?></a>
      <?php endfor; ?>
    </div>
    <?php endif; ?>
    <?php endif; ?>

  </div>
</div>
<script>
function toggleSB(){document.getElementById('sb').classList.toggle('open');document.getElementById('ov').classList.toggle('active');}
function closeSB(){document.getElementById('sb').classList.remove('open');document.getElementById('ov').classList.remove('active');}
function goTab(t){window.location.href='study_materials.php?tab='+t;}
</script>
</body>
</html>