<?php
/**
 * students/view_material.php — FIXED v2
 *
 * FIX for HTTP 500:
 * student_activity_log has NO unique constraint on (student_id, activity_type, reference_id).
 * So affected_rows after INSERT is always 1 — useless for first-view detection.
 *
 * CORRECT APPROACH:
 * Query for existing row BEFORE inserting. If 0 rows found = first view.
 * Then insert the log. Then trigger notification with that flag.
 */
session_start();
if (!isset($_SESSION['student_id'])) {
    header("Location: student_login.php");
    exit;
}
include "../config.php";
include "../teacher/notify_helper.php";

$student_id   = $_SESSION['student_id'];
$student_name = $_SESSION['student_name'] ?? 'A student';
$material_id  = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($material_id <= 0) { header("Location: faculty_channels.php"); exit; }

// ── Fetch material ──
$stmt = $conn->prepare("
    SELECT m.*, t.full_name, COALESCE(t.display_name,'') AS display_name,
           t.teacher_id, COALESCE(t.profile_picture,'') AS profile_picture,
           sm.subject_name, sm.subject_code
    FROM materials m
    JOIN teachers t ON m.teacher_id = t.teacher_id
    JOIN subjects_master sm ON m.subject_id = sm.subject_id
    WHERE m.material_id = ? AND m.status = 'approved'
");
$stmt->bind_param("i", $material_id);
$stmt->execute();
$mat = $stmt->get_result()->fetch_assoc();
$stmt->close();
if (!$mat) { header("Location: faculty_channels.php"); exit; }

// ── Teacher display ──
$t_name   = !empty($mat['display_name']) ? $mat['display_name'] : $mat['full_name'];
$initials = strtoupper(substr(implode('', array_map(fn($w) => $w[0] ?? '', explode(' ', trim($t_name)))), 0, 2));

// ── Subscribed? ──
$sq = $conn->prepare("SELECT id FROM teacher_subscriptions WHERE student_id=? AND teacher_id=?");
$sq->bind_param("ii", $student_id, $mat['teacher_id']);
$sq->execute();
$is_sub = $sq->get_result()->num_rows > 0;
$sq->close();

// ── First view detection: check BEFORE inserting log ──
// (student_activity_log has no unique key so affected_rows is always 1 — can't use it)
$chk = $conn->prepare("
    SELECT log_id FROM student_activity_log
    WHERE student_id = ? AND activity_type = 'material_view' AND reference_id = ?
    LIMIT 1
");
$chk->bind_param("ii", $student_id, $material_id);
$chk->execute();
$is_new_view = ($chk->get_result()->num_rows === 0);
$chk->close();

// ── Always log the visit ──
$al = $conn->prepare("INSERT INTO student_activity_log (student_id, activity_type, reference_id) VALUES (?, 'material_view', ?)");
$al->bind_param("ii", $student_id, $material_id);
$al->execute();
$al->close();

// ── Notify teacher on first view only ──
triggerMaterialView(
    $conn,
    $material_id,
    $student_id,
    $student_name,
    $mat['teacher_id'],
    $mat['title'],
    $is_new_view
);

// ── Related materials from same teacher ──
$rel = $conn->prepare("
    SELECT m.material_id, m.title, m.file_type, m.file_path, m.created_at, sm.subject_name
    FROM materials m
    JOIN subjects_master sm ON m.subject_id = sm.subject_id
    WHERE m.teacher_id = ? AND m.material_id != ? AND m.status = 'approved'
    ORDER BY m.created_at DESC LIMIT 8
");
$rel->bind_param("ii", $mat['teacher_id'], $material_id);
$rel->execute();
$related = $rel->get_result()->fetch_all(MYSQLI_ASSOC);
$rel->close();

// ── File info ──
$file_path = $mat['file_path'];
$file_type = strtolower($mat['file_type']);
$ext       = strtolower(pathinfo($file_path, PATHINFO_EXTENSION));
$is_link   = ($file_type === 'link' || $file_type === 'video' || filter_var($file_path, FILTER_VALIDATE_URL));
$is_pdf    = ($ext === 'pdf' || $file_type === 'pdf');
$is_ppt    = in_array($ext, ['ppt', 'pptx']) || $file_type === 'ppt';
$is_yt     = str_contains($file_path, 'youtube') || str_contains($file_path, 'youtu.be');

$yt_embed = '';
if ($is_yt) {
    preg_match('/(?:v=|youtu\.be\/|embed\/)([a-zA-Z0-9_-]{11})/', $file_path, $m2);
    if (!empty($m2[1])) $yt_embed = "https://www.youtube.com/embed/{$m2[1]}?rel=0";
}

$gdrive_embed = '';
if (str_contains($file_path, 'drive.google.com')) {
    preg_match('/\/d\/([a-zA-Z0-9_-]+)/', $file_path, $gm);
    if (!empty($gm[1])) $gdrive_embed = "https://drive.google.com/file/d/{$gm[1]}/preview";
}

function timeAgo($d) {
    $s = time() - strtotime($d);
    if ($s < 3600)  return floor($s/60).'m ago';
    if ($s < 86400) return floor($s/3600).'h ago';
    return floor($s/86400).'d ago';
}
function fileIcon($type, $ext) {
    if ($type === 'pdf' || $ext === 'pdf') return ['fa-file-pdf', '#ef4444'];
    if (in_array($ext, ['ppt','pptx']) || $type === 'ppt') return ['fa-file-powerpoint', '#f59e0b'];
    if ($type === 'video') return ['fa-play-circle', '#8b5cf6'];
    if ($type === 'link')  return ['fa-link', '#3b82f6'];
    return ['fa-file-alt', '#667eea'];
}
[$ficon, $fcolor] = fileIcon($file_type, $ext);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= htmlspecialchars($mat['title']) ?> | PolyTeach</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
<link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@300;400;500;600;700&family=Sora:wght@700;800&display=swap" rel="stylesheet">
<style>
:root {
    --p1: #667eea; --p2: #764ba2;
    --grad: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
    --bg: #0d0e1a; --bg2: #13142b;
    --card: #1a1b35;
    --border: rgba(102,126,234,0.2);
    --text: #f1f2ff; --muted: #8b8fa8;
    --radius: 16px;
    --shadow: 0 4px 24px rgba(0,0,0,0.4);
}
*, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
body { font-family: 'DM Sans', sans-serif; background: var(--bg); color: var(--text); min-height: 100vh; }
h1,h2,h3 { font-family: 'Sora', sans-serif; }
a { text-decoration: none; }

.topbar {
    background: var(--bg2); border-bottom: 1px solid var(--border);
    padding: 14px 24px; display: flex; align-items: center; gap: 16px;
    position: sticky; top: 0; z-index: 100;
}
.topbar-logo { font-family: 'Sora', sans-serif; font-weight: 800; font-size: 1.3rem; background: var(--grad); -webkit-background-clip: text; -webkit-text-fill-color: transparent; background-clip: text; }
.back-link { color: var(--muted); font-size: 0.88rem; display: flex; align-items: center; gap: 6px; transition: color 0.2s; }
.back-link:hover { color: var(--p1); }

.page-wrap { max-width: 1440px; margin: 0 auto; display: grid; grid-template-columns: 1fr 360px; gap: 24px; padding: 24px; }

.viewer-wrap {
    background: #000; border-radius: var(--radius);
    overflow: hidden; min-height: 480px;
    display: flex; align-items: center; justify-content: center; position: relative;
}
.viewer-wrap iframe { width: 100%; height: 520px; border: none; display: block; }
.viewer-wrap video  { width: 100%; max-height: 520px; object-fit: contain; }
.pdf-viewer { width: 100%; height: 600px; border: none; border-radius: var(--radius); display: block; }

.open-card {
    display: flex; flex-direction: column; align-items: center; justify-content: center;
    padding: 60px 40px; text-align: center; gap: 20px; width: 100%;
}
.open-icon { font-size: 5rem; margin-bottom: 8px; }
.open-title { font-size: 1.4rem; font-weight: 700; color: var(--text); }
.open-sub { font-size: 0.92rem; color: var(--muted); max-width: 420px; line-height: 1.6; }
.open-btn {
    display: inline-flex; align-items: center; gap: 10px;
    padding: 14px 36px; border-radius: 99px; background: var(--grad); color: white;
    font-weight: 700; font-size: 1rem; box-shadow: 0 6px 24px rgba(102,126,234,0.4);
    transition: all 0.3s; margin-top: 4px;
}
.open-btn:hover { transform: translateY(-3px); box-shadow: 0 12px 32px rgba(102,126,234,0.5); color: white; }
.open-btn-outline {
    display: inline-flex; align-items: center; gap: 8px;
    padding: 11px 26px; border-radius: 99px; background: transparent; color: var(--p1);
    border: 2px solid rgba(102,126,234,0.4); font-weight: 600; font-size: 0.9rem; transition: all 0.3s;
}
.open-btn-outline:hover { background: rgba(102,126,234,0.1); color: var(--p1); }

.mat-info { margin-top: 18px; }
.mat-title-text { font-size: 1.2rem; font-weight: 700; color: var(--text); line-height: 1.4; margin-bottom: 12px; }
.meta-bar { display: flex; align-items: center; gap: 16px; flex-wrap: wrap; padding-bottom: 14px; border-bottom: 1px solid var(--border); }
.meta-chip { display: inline-flex; align-items: center; gap: 6px; padding: 4px 12px; border-radius: 99px; font-size: 0.78rem; font-weight: 600; }
.chip-type { background: rgba(102,126,234,0.15); color: var(--p1); }
.chip-subj { background: rgba(118,75,162,0.15); color: #a78bfa; }
.chip-date { background: rgba(255,255,255,0.06); color: var(--muted); }

.teacher-strip {
    margin-top: 16px; padding: 16px; background: var(--card);
    border-radius: var(--radius); border: 1px solid var(--border);
    display: flex; align-items: center; gap: 14px; flex-wrap: wrap;
}
.t-avatar {
    width: 52px; height: 52px; border-radius: 50%; background: var(--grad);
    color: white; font-weight: 700; font-size: 1.1rem;
    display: flex; align-items: center; justify-content: center; flex-shrink: 0; overflow: hidden; cursor: pointer;
}
.t-avatar img { width: 52px; height: 52px; object-fit: cover; }
.t-name { font-weight: 700; font-size: 0.95rem; margin-bottom: 2px; cursor: pointer; transition: color 0.2s; }
.t-name:hover { color: var(--p1); }
.t-sub { font-size: 0.78rem; color: var(--muted); }
.sub-btn-sm {
    margin-left: auto; padding: 9px 20px; border-radius: 99px;
    font-size: 0.84rem; font-weight: 700; border: none; cursor: pointer;
    transition: all 0.3s; font-family: 'DM Sans', sans-serif;
}
.sub-btn-sm.not-s { background: var(--grad); color: white; }
.sub-btn-sm.is-s   { background: rgba(102,126,234,0.12); color: var(--p1); border: 1px solid rgba(102,126,234,0.35); }
.sub-btn-sm:hover  { transform: translateY(-2px); }

.sidebar-section { background: var(--card); border-radius: var(--radius); border: 1px solid var(--border); overflow: hidden; }
.sidebar-head { padding: 16px 18px 12px; font-size: 0.92rem; font-weight: 700; border-bottom: 1px solid var(--border); display: flex; align-items: center; gap: 8px; }
.rel-card { display: flex; gap: 10px; padding: 12px 14px; border-bottom: 1px solid var(--border); cursor: pointer; transition: background 0.2s; }
.rel-card:last-child { border-bottom: none; }
.rel-card:hover { background: rgba(102,126,234,0.08); }
.rel-icon { width: 52px; height: 52px; border-radius: 10px; display: flex; align-items: center; justify-content: center; font-size: 1.4rem; flex-shrink: 0; }
.rel-info { flex: 1; min-width: 0; }
.rel-title { font-size: 0.85rem; font-weight: 600; color: var(--text); line-height: 1.35; margin-bottom: 4px; overflow: hidden; max-height: 2.7em; }
.rel-meta { font-size: 0.74rem; color: var(--muted); }

.toast-stack { position: fixed; bottom: 24px; right: 24px; z-index: 9999; display: flex; flex-direction: column; gap: 8px; }
.toast-item { background: #1a1b35; color: white; border: 1px solid var(--border); padding: 11px 18px; border-radius: 14px; font-size: 0.85rem; font-weight: 500; display: flex; align-items: center; gap: 8px; transform: translateX(110%); transition: transform 0.3s cubic-bezier(0.34,1.56,0.64,1); }
.toast-item.show { transform: translateX(0); }

@media (max-width: 1024px) {
    .page-wrap { grid-template-columns: 1fr; }
    .sub-btn-sm { margin-left: 0; }
}
@media (max-width: 600px) {
    .page-wrap { padding: 12px; gap: 16px; }
    .topbar { padding: 12px 16px; }
    .topbar-logo { font-size: 1.1rem; }
    .back-link { font-size: 0.78rem; }
    .open-card { padding: 32px 20px; }
    .open-title { font-size: 1.1rem; }
    .open-btn { padding: 12px 24px; font-size: 0.9rem; }
    .viewer-wrap { min-height: 220px; }
    .viewer-wrap iframe { height: 260px; }
    .pdf-viewer { height: 400px; }
    .meta-bar { gap: 8px; }
    .teacher-strip { gap: 10px; }
    .sub-btn-sm { width: 100%; text-align: center; justify-content: center; margin-left: 0; }
}
</style>
</head>
<body>

<div class="topbar">
    <span class="topbar-logo">PolyTeach</span>
    <a href="faculty_channels.php" class="back-link"><i class="fas fa-arrow-left"></i> Back to Channels</a>
    <a href="STteacher_profile.php?id=<?= $mat['teacher_id'] ?>" class="back-link ms-auto">
        <i class="fas fa-user-circle"></i> View Channel
    </a>
</div>

<div class="page-wrap">
    <div>
        <!-- VIEWER -->
        <?php if (!empty($yt_embed)): ?>
            <div class="viewer-wrap">
                <iframe src="<?= $yt_embed ?>" allowfullscreen allow="autoplay; encrypted-media"></iframe>
            </div>
        <?php elseif (!empty($gdrive_embed)): ?>
            <div class="viewer-wrap">
                <iframe src="<?= $gdrive_embed ?>" allowfullscreen></iframe>
            </div>
        <?php elseif ($is_pdf && !$is_link):
            $clean_path = '/PolyTeach_Project/' . ltrim(str_replace('../', '', $file_path), '/');
        ?>
            <iframe class="pdf-viewer" src="<?= htmlspecialchars($clean_path) ?>"></iframe>
        <?php elseif ($file_type === 'video' && !$is_link && !$is_yt):
            $clean_path = '/PolyTeach_Project/' . ltrim(str_replace('../', '', $file_path), '/');
        ?>
            <div class="viewer-wrap">
                <video controls autoplay>
                    <source src="<?= htmlspecialchars($clean_path) ?>" type="video/mp4">
                    Your browser does not support video.
                </video>
            </div>
        <?php else: ?>
            <div class="viewer-wrap">
                <div class="open-card">
                    <div class="open-icon">
                        <i class="fas <?= $ficon ?>" style="color:<?= $fcolor ?>"></i>
                    </div>
                    <div class="open-title"><?= htmlspecialchars($mat['title']) ?></div>
                    <div class="open-sub">
                        <?php if ($file_type === 'ppt' || $is_ppt): ?>
                            This is a PowerPoint presentation. Click below to open or download it.
                        <?php elseif ($file_type === 'link'): ?>
                            This material is hosted externally. Click to open the link in a new tab.
                        <?php else: ?>
                            Click below to open or download this material.
                        <?php endif; ?>
                    </div>
                    <div style="display:flex;gap:12px;flex-wrap:wrap;justify-content:center;">
                        <a href="<?= htmlspecialchars($file_path) ?>" target="_blank" class="open-btn">
                            <i class="fas fa-external-link-alt"></i>
                            <?= ($file_type === 'link') ? 'Open Link' : 'Open File' ?>
                        </a>
                        <?php if (!$is_link):
                            $dl_path2 = '/PolyTeach_Project/' . ltrim(str_replace('../', '', $file_path), '/');
                        ?>
                        <a href="<?= htmlspecialchars($dl_path2) ?>" download class="open-btn-outline">
                            <i class="fas fa-download"></i> Download
                        </a>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        <?php endif; ?>

        <!-- MATERIAL INFO -->
        <div class="mat-info">
            <div class="mat-title-text"><?= htmlspecialchars($mat['title']) ?></div>
            <div class="meta-bar">
                <span class="meta-chip chip-type">
                    <i class="fas <?= $ficon ?>"></i> <?= strtoupper($file_type) ?>
                </span>
                <span class="meta-chip chip-subj">
                    <i class="fas fa-book-open"></i>
                    <?= htmlspecialchars($mat['subject_name']) ?> · <?= htmlspecialchars($mat['subject_code']) ?>
                </span>
                <span class="meta-chip chip-date">
                    <i class="fas fa-calendar"></i>
                    <?= date('d M Y', strtotime($mat['created_at'])) ?>
                </span>
                <?php if (!$is_link && !$is_yt && !empty($file_path)):
                    $dl_path = '/PolyTeach_Project/' . ltrim(str_replace('../', '', $file_path), '/');
                ?>
                <a href="<?= htmlspecialchars($dl_path) ?>" download
                   class="meta-chip" style="background:rgba(16,185,129,0.15);color:#10b981;margin-left:auto;">
                    <i class="fas fa-download"></i> Download
                </a>
                <?php elseif ($is_link || $is_yt): ?>
                <a href="<?= htmlspecialchars($file_path) ?>" target="_blank"
                   class="meta-chip" style="background:rgba(59,130,246,0.15);color:#3b82f6;margin-left:auto;">
                    <i class="fas fa-external-link-alt"></i> Open
                </a>
                <?php endif; ?>
            </div>

            <?php if (!empty($mat['description'])): ?>
            <div style="margin-top:14px;padding:14px 16px;background:var(--card);border-radius:var(--radius);border:1px solid var(--border);font-size:0.88rem;color:var(--muted);line-height:1.7;">
                <?= nl2br(htmlspecialchars($mat['description'])) ?>
            </div>
            <?php endif; ?>

            <div class="teacher-strip">
                <div class="t-avatar" onclick="window.location='STteacher_profile.php?id=<?= $mat['teacher_id'] ?>'">
                    <?php if ($mat['profile_picture']): ?>
                        <img src="<?= htmlspecialchars($mat['profile_picture']) ?>" alt="">
                    <?php else: ?>
                        <?= $initials ?>
                    <?php endif; ?>
                </div>
                <div>
                    <div class="t-name" onclick="window.location='STteacher_profile.php?id=<?= $mat['teacher_id'] ?>'">
                        <?= htmlspecialchars($t_name) ?>
                    </div>
                    <div class="t-sub"><?= htmlspecialchars($mat['subject_name']) ?></div>
                </div>
                <button class="sub-btn-sm <?= $is_sub ? 'is-s' : 'not-s' ?>" id="subBtn" onclick="toggleSub()">
                    <?= $is_sub ? '<i class="fas fa-bell-slash"></i> Subscribed' : '<i class="fas fa-bell"></i> Subscribe' ?>
                </button>
            </div>
        </div>
    </div>

    <!-- SIDEBAR -->
    <div>
        <div class="sidebar-section">
            <div class="sidebar-head">
                <i class="fas fa-folder-open" style="color:var(--p1)"></i>
                More from <?= htmlspecialchars($t_name) ?>
            </div>
            <?php if (empty($related)): ?>
            <div style="padding:24px;text-align:center;color:var(--muted);font-size:0.85rem">
                <i class="fas fa-folder" style="font-size:2rem;opacity:0.3;display:block;margin-bottom:8px"></i>
                No other materials yet.
            </div>
            <?php else: foreach ($related as $r):
                [$ricon, $rcolor] = fileIcon($r['file_type'], strtolower(pathinfo($r['file_path'] ?? '', PATHINFO_EXTENSION)));
            ?>
            <div class="rel-card" onclick="window.location='view_material.php?id=<?= $r['material_id'] ?>'">
                <div class="rel-icon" style="background:<?= $rcolor ?>18;">
                    <i class="fas <?= $ricon ?>" style="color:<?= $rcolor ?>"></i>
                </div>
                <div class="rel-info">
                    <div class="rel-title"><?= htmlspecialchars($r['title']) ?></div>
                    <div class="rel-meta">
                        <?= htmlspecialchars($r['subject_name']) ?> · <?= timeAgo($r['created_at']) ?>
                    </div>
                </div>
            </div>
            <?php endforeach; endif; ?>
        </div>
    </div>
</div>

<div class="toast-stack" id="toasts"></div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
let isSub = <?= $is_sub ? 'true' : 'false' ?>;

async function toggleSub() {
    const btn = document.getElementById('subBtn');
    btn.disabled = true;
    const fd = new FormData();
    fd.append('action', isSub ? 'unsubscribe' : 'subscribe');
    fd.append('teacher_id', <?= $mat['teacher_id'] ?>);
    const res  = await fetch('faculty_channels.php', { method: 'POST', body: fd });
    const data = await res.json();
    if (data.success) {
        isSub = !isSub;
        btn.className = 'sub-btn-sm ' + (isSub ? 'is-s' : 'not-s');
        btn.innerHTML = isSub
            ? '<i class="fas fa-bell-slash"></i> Subscribed'
            : '<i class="fas fa-bell"></i> Subscribe';
        toast(isSub ? '🔔 Subscribed!' : '🔕 Unsubscribed');
    }
    btn.disabled = false;
}

function toast(msg) {
    const w = document.getElementById('toasts');
    const d = document.createElement('div');
    d.className = 'toast-item';
    d.innerHTML = `<i class="fas fa-check-circle" style="color:#667eea"></i> ${msg}`;
    w.appendChild(d);
    requestAnimationFrame(() => requestAnimationFrame(() => d.classList.add('show')));
    setTimeout(() => { d.classList.remove('show'); setTimeout(() => d.remove(), 300); }, 2800);
}
</script>
</body>
</html>