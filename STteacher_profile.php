<?php
session_start();
if (!isset($_SESSION['student_id'])) {
    header("Location: student_login.php");
    exit;
}
include "../config.php";
include "../teacher/notify_helper.php"; // ← ADDED

$student_id   = $_SESSION['student_id'];
$student_name = $_SESSION['student_name'] ?? 'A student'; // ← ADDED
$teacher_id   = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($teacher_id <= 0) { header("Location: faculty_channels.php"); exit; }

// ── AJAX: subscribe/unsubscribe ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    header('Content-Type: application/json');
    if ($_POST['action'] === 'subscribe') {
        $s = $conn->prepare("INSERT IGNORE INTO teacher_subscriptions (student_id,teacher_id) VALUES (?,?)");
        $s->bind_param("ii",$student_id,$teacher_id);
        $ok = $s->execute();
        $is_new_sub = ($s->affected_rows === 1); // ← ADDED
        $s->close();
        if ($ok && $is_new_sub) {
            triggerNewSubscribe($conn, $teacher_id, $student_name); // ← ADDED
        }
        echo json_encode(['success'=>$ok]);
    } elseif ($_POST['action'] === 'unsubscribe') {
        $s = $conn->prepare("DELETE FROM teacher_subscriptions WHERE student_id=? AND teacher_id=?");
        $s->bind_param("ii",$student_id,$teacher_id);
        echo json_encode(['success'=>$s->execute()]);
    } elseif ($_POST['action'] === 'rate') {
        $rating = min(5,max(1,(int)$_POST['rating']));
        // ← ADDED: check new rating before insert
        $chk = $conn->prepare("SELECT id FROM teacher_ratings WHERE student_id=? AND teacher_id=?");
        $chk->bind_param("ii",$student_id,$teacher_id);
        $chk->execute();
        $is_new_rating = ($chk->get_result()->num_rows === 0);
        $chk->close();
        $s = $conn->prepare("INSERT INTO teacher_ratings (student_id,teacher_id,rating) VALUES (?,?,?) ON DUPLICATE KEY UPDATE rating=VALUES(rating)");
        if ($s) {
            $s->bind_param("iii",$student_id,$teacher_id,$rating);
            $ok = $s->execute();
            $s->close();
            if ($ok && $is_new_rating) {
                triggerNewRating($conn, $teacher_id, $student_name, $rating); // ← ADDED
            }
            echo json_encode(['success'=>$ok]);
        } else {
            echo json_encode(['success'=>false,'msg'=>'Table may not exist']);
        }
    }
    exit;
}

// ── FETCH TEACHER ──
$stmt = $conn->prepare("SELECT * FROM teachers WHERE teacher_id=?");
$stmt->bind_param("i",$teacher_id);
$stmt->execute();
$teacher = $stmt->get_result()->fetch_assoc();
if (!$teacher) { header("Location: faculty_channels.php"); exit; }

$display_name = !empty($teacher['display_name']) ? $teacher['display_name'] : $teacher['full_name'];
$words = explode(' ', trim($display_name));
$initials = strtoupper(substr(implode('', array_map(fn($w) => $w[0] ?? '', $words)), 0, 2));

// ── SUBSCRIBER COUNT ──
$sub_stmt = $conn->prepare("SELECT COUNT(*) AS cnt FROM teacher_subscriptions WHERE teacher_id=?");
$sub_stmt->bind_param("i",$teacher_id);
$sub_stmt->execute();
$subscriber_count = (int)$sub_stmt->get_result()->fetch_assoc()['cnt'];

// ── IS SUBSCRIBED? ──
$my_sub = $conn->prepare("SELECT id FROM teacher_subscriptions WHERE student_id=? AND teacher_id=?");
$my_sub->bind_param("ii",$student_id,$teacher_id);
$my_sub->execute();
$is_subscribed = $my_sub->get_result()->num_rows > 0;

// ── RATING ──
$avg_rating = 0; $my_rating = 0; $rating_count = 0;
$rq = $conn->prepare("SELECT AVG(rating) AS avg_r, COUNT(*) AS cnt FROM teacher_ratings WHERE teacher_id=?");
if ($rq) {
    $rq->bind_param("i",$teacher_id); $rq->execute();
    $rd = $rq->get_result()->fetch_assoc();
    $avg_rating   = round((float)$rd['avg_r'], 1);
    $rating_count = (int)$rd['cnt'];
}
$mrq = $conn->prepare("SELECT rating FROM teacher_ratings WHERE student_id=? AND teacher_id=?");
if ($mrq) {
    $mrq->bind_param("ii",$student_id,$teacher_id); $mrq->execute();
    $mrd = $mrq->get_result()->fetch_assoc();
    $my_rating = $mrd ? (int)$mrd['rating'] : 0;
}

// ── STATS ──
$stt = $conn->prepare("SELECT
    (SELECT COUNT(*) FROM lectures WHERE teacher_id=? AND status='approved') AS lec,
    (SELECT COUNT(*) FROM materials WHERE teacher_id=? AND status='approved') AS mat,
    (SELECT COUNT(*) FROM tests WHERE teacher_id=? AND status='active') AS tests,
    (SELECT SUM(lv.cnt) FROM (SELECT lecture_id, COUNT(*) AS cnt FROM lecture_views GROUP BY lecture_id) lv
     JOIN lectures l ON l.lecture_id=lv.lecture_id WHERE l.teacher_id=?) AS total_views
");
$stt->bind_param("iiii",$teacher_id,$teacher_id,$teacher_id,$teacher_id);
$stt->execute();
$stats = $stt->get_result()->fetch_assoc();

// ── TAB ──
$tab = in_array($_GET['tab'] ?? 'lectures', ['lectures','notes','papers','tests']) ? ($_GET['tab'] ?? 'lectures') : 'lectures';

// ── FETCH LECTURES ──
$lectures = [];
if ($tab === 'lectures') {
    $lq = $conn->prepare("SELECT l.*, sm.subject_name,
        (SELECT COUNT(*) FROM lecture_views WHERE lecture_id=l.lecture_id) AS views
        FROM lectures l JOIN subjects_master sm ON l.subject_id=sm.subject_id
        WHERE l.teacher_id=? AND l.status='approved' ORDER BY l.created_at DESC");
    $lq->bind_param("i",$teacher_id); $lq->execute();
    $lectures = $lq->get_result()->fetch_all(MYSQLI_ASSOC);
}

// ── FETCH NOTES ──
$notes = [];
if ($tab === 'notes') {
    $nq = $conn->prepare("SELECT m.*, sm.subject_name FROM materials m
        JOIN subjects_master sm ON m.subject_id=sm.subject_id
        WHERE m.teacher_id=? AND m.status='approved'
        AND (m.material_type='notes' OR m.material_type IS NULL OR m.material_type='')
        ORDER BY m.created_at DESC");
    $nq->bind_param("i",$teacher_id); $nq->execute();
    $notes = $nq->get_result()->fetch_all(MYSQLI_ASSOC);
}

// ── FETCH PAPERS ──
$papers = [];
if ($tab === 'papers') {
    $pq = $conn->prepare("SELECT m.*, sm.subject_name FROM materials m
        JOIN subjects_master sm ON m.subject_id=sm.subject_id
        WHERE m.teacher_id=? AND m.status='approved' AND m.material_type='sample_paper'
        ORDER BY m.created_at DESC");
    $pq->bind_param("i",$teacher_id); $pq->execute();
    $papers = $pq->get_result()->fetch_all(MYSQLI_ASSOC);
}

// ── FETCH TESTS (active) ──
$tests = [];
if ($tab === 'tests') {
    $tq = $conn->prepare("SELECT t.*, sm.subject_name FROM tests t
        JOIN subjects_master sm ON t.subject_id=sm.subject_id
        WHERE t.teacher_id=? AND t.status='active' AND t.available_till >= NOW()
        ORDER BY t.available_till ASC");
    $tq->bind_param("i",$teacher_id); $tq->execute();
    $tests = $tq->get_result()->fetch_all(MYSQLI_ASSOC);
}

// ── HELPERS ──
function ytThumb($url) {
    preg_match('/(?:v=|youtu\.be\/|embed\/)([a-zA-Z0-9_-]{11})/', $url ?? '', $m);
    return isset($m[1]) ? "https://img.youtube.com/vi/{$m[1]}/mqdefault.jpg" : '';
}
function isYT($url) {
    return str_contains($url ?? '', 'youtube') || str_contains($url ?? '', 'youtu.be');
}
function timeAgo($date) {
    $d = time() - strtotime($date);
    if ($d < 3600)   return floor($d/60).'m ago';
    if ($d < 86400)  return floor($d/3600).'h ago';
    if ($d < 604800) return floor($d/86400).'d ago';
    return floor($d/2592000).'mo ago';
}
function fmtNum($n) {
    if ($n >= 1000000) return round($n/1000000,1).'M';
    if ($n >= 1000)    return round($n/1000,1).'K';
    return $n;
}
function fmtSubs($n) {
    return fmtNum($n) . ' subscriber' . ($n !== 1 ? 's' : '');
}
$palette = ['#667eea','#764ba2','#3b82f6','#059669','#f59e0b','#ef4444','#8b5cf6','#06b6d4'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= htmlspecialchars($display_name) ?> | PolyTeach Channel</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
<link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@300;400;500;600;700&family=Sora:wght@600;700;800&display=swap" rel="stylesheet">
<style>
:root {
    --p1: #667eea; --p2: #764ba2;
    --grad: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
    --grad-r: linear-gradient(135deg, #764ba2 0%, #667eea 100%);
    --bg: #f0f2ff;
    --card: #ffffff;
    --text: #1a1a2e;
    --muted: #6b7280;
    --border: rgba(102,126,234,0.15);
    --shadow: 0 4px 24px rgba(102,126,234,0.12);
    --shadow-h: 0 12px 40px rgba(102,126,234,0.22);
    --radius: 20px;
}
*, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
body { font-family: 'DM Sans', sans-serif; background: var(--bg); color: var(--text); min-height: 100vh; }
h1,h2,h3,h4 { font-family: 'Sora', sans-serif; }

/* ═══════════════════════════
   BANNER — enhanced visuals
   ═══════════════════════════ */
.channel-banner {
    height: 200px;
    background: var(--grad);
    position: relative;
    overflow: hidden;
}

/* Soft radial light top-right */
.channel-banner::before {
    content: '';
    position: absolute; inset: 0;
    background:
        radial-gradient(ellipse 60% 80% at 85% -10%, rgba(255,255,255,0.18) 0%, transparent 60%),
        radial-gradient(ellipse 40% 60% at 10% 110%, rgba(118,75,162,0.6) 0%, transparent 55%);
}

/* Diagonal stripe texture */
.channel-banner::after {
    content: '';
    position: absolute; inset: 0;
    background-image: repeating-linear-gradient(
        -55deg,
        transparent,
        transparent 18px,
        rgba(255,255,255,0.028) 18px,
        rgba(255,255,255,0.028) 19px
    );
}

/* Animated shimmer sweep */
.banner-shimmer {
    position: absolute;
    top: 0; left: -80%; width: 50%; height: 100%;
    background: linear-gradient(
        105deg,
        transparent 30%,
        rgba(255,255,255,0.07) 50%,
        transparent 70%
    );
    animation: bannerShim 6s ease-in-out infinite;
    transform: skewX(-8deg);
    z-index: 1;
}
@keyframes bannerShim {
    0%   { left: -80%; }
    100% { left: 140%; }
}

/* Floating circle accents */
.banner-orb {
    position: absolute; border-radius: 50%; pointer-events: none; z-index: 1;
}
.banner-orb-1 {
    width: 280px; height: 280px;
    top: -100px; right: -60px;
    background: radial-gradient(circle, rgba(255,255,255,0.1) 0%, transparent 65%);
}
.banner-orb-2 {
    width: 140px; height: 140px;
    top: -20px; right: 200px;
    background: radial-gradient(circle, rgba(255,255,255,0.07) 0%, transparent 70%);
}
.banner-orb-3 {
    width: 80px; height: 80px;
    bottom: 10px; left: 42%;
    background: radial-gradient(circle, rgba(255,255,255,0.08) 0%, transparent 70%);
}

/* Thin glowing top border */
.banner-glow-line {
    position: absolute; top: 0; left: 0; right: 0; height: 2px; z-index: 2;
    background: linear-gradient(90deg,
        transparent 0%,
        rgba(255,255,255,0.5) 30%,
        rgba(255,255,255,0.8) 50%,
        rgba(255,255,255,0.5) 70%,
        transparent 100%
    );
}

/* Bottom fade */
.banner-fade {
    position: absolute; bottom: 0; left: 0; right: 0; height: 60px; z-index: 2;
    background: linear-gradient(to bottom, transparent, rgba(80,50,130,0.25));
    pointer-events: none;
}

.back-btn {
    position: absolute; top: 20px; left: 20px; z-index: 10;
    background: rgba(255,255,255,0.18); backdrop-filter: blur(14px);
    border: 1px solid rgba(255,255,255,0.3); color: white;
    padding: 8px 18px; border-radius: 50px; text-decoration: none;
    font-size: 0.88rem; font-weight: 600; display: inline-flex; align-items: center; gap: 6px;
    transition: all 0.3s;
}
.back-btn:hover { background: rgba(255,255,255,0.9); color: var(--p1); }

/* CHANNEL INFO */
.channel-info-wrap {
    background: var(--card); border-bottom: 1px solid var(--border);
    box-shadow: 0 4px 20px rgba(102,126,234,0.08);
}
.channel-info {
    max-width: 1200px; margin: 0 auto; padding: 0 24px 24px;
    display: flex; align-items: flex-end; gap: 24px; flex-wrap: wrap;
    margin-top: -54px; position: relative;
}

/* AVATAR */
.ch-avatar {
    width: 108px; height: 108px; border-radius: 50%;
    background: var(--grad); color: white;
    font-family: 'Sora', sans-serif; font-size: 2.2rem; font-weight: 700;
    display: flex; align-items: center; justify-content: center;
    border: 4px solid white; box-shadow: 0 8px 24px rgba(102,126,234,0.3);
    flex-shrink: 0; overflow: hidden;
}
.ch-avatar img { width: 100%; height: 100%; object-fit: cover; }

.ch-details { flex: 1; padding-top: 60px; min-width: 0; }
.ch-name { font-size: 1.7rem; font-weight: 800; color: var(--text); line-height: 1.2; margin-bottom: 4px; }
.ch-sub-line { font-size: 0.88rem; color: var(--muted); margin-bottom: 10px; display: flex; align-items: center; gap: 14px; flex-wrap: wrap; }
.ch-sub-count { font-weight: 700; color: var(--p1); }
.ch-dot { width: 3px; height: 3px; border-radius: 50%; background: var(--muted); }
.ch-tags { display: flex; gap: 6px; flex-wrap: wrap; margin-bottom: 12px; }
.ch-tag {
    background: rgba(102,126,234,0.1); color: var(--p1);
    padding: 3px 12px; border-radius: 99px; font-size: 0.78rem; font-weight: 600;
}
.ch-bio { font-size: 0.88rem; color: var(--muted); line-height: 1.6; max-width: 560px; }
.ch-actions { display: flex; align-items: center; gap: 10px; padding-top: 60px; flex-shrink: 0; flex-wrap: wrap; }

/* SUBSCRIBE BTN */
.sub-btn {
    padding: 12px 28px; border-radius: 99px; font-weight: 700; font-size: 0.92rem;
    border: none; cursor: pointer; transition: all 0.3s;
    display: inline-flex; align-items: center; gap: 8px;
}
.sub-btn.not-subbed { background: var(--grad); color: white; box-shadow: 0 6px 20px rgba(102,126,234,0.35); }
.sub-btn.not-subbed:hover { transform: translateY(-2px); box-shadow: 0 10px 28px rgba(102,126,234,0.45); }
.sub-btn.is-subbed { background: rgba(102,126,234,0.1); color: var(--p1); border: 2px solid rgba(102,126,234,0.3); }
.sub-btn.is-subbed:hover { background: rgba(239,68,68,0.08); border-color: #ef4444; color: #ef4444; }

/* RATING */
.rate-btn {
    padding: 11px 20px; border-radius: 99px; font-weight: 600; font-size: 0.88rem;
    background: var(--card); border: 2px solid var(--border); color: var(--text);
    cursor: pointer; transition: all 0.3s; display: inline-flex; align-items: center; gap: 8px;
}
.rate-btn:hover { border-color: var(--p1); color: var(--p1); }
.rating-stars { display: flex; gap: 4px; }
.star { font-size: 1.4rem; cursor: pointer; color: #d1d5db; transition: all 0.15s; }
.star.active, .star:hover, .star.hover { color: #f59e0b; transform: scale(1.15); }

/* STATS BAR */
.stats-bar {
    background: var(--card); max-width: 1200px; margin: 16px auto; border-radius: var(--radius);
    padding: 16px 24px; display: flex; gap: 0; box-shadow: var(--shadow);
    border: 1px solid var(--border); overflow: hidden;
}
.stat-item {
    flex: 1; text-align: center; padding: 8px 12px;
    border-right: 1px solid var(--border);
}
.stat-item:last-child { border-right: none; }
.stat-val { font-size: 1.4rem; font-weight: 800; color: var(--p1); font-family: 'Sora', sans-serif; }
.stat-lbl { font-size: 0.75rem; color: var(--muted); font-weight: 500; margin-top: 2px; }

/* TABS */
.tabs-wrap { background: var(--card); border-bottom: 1px solid var(--border); position: sticky; top: 0; z-index: 100; box-shadow: 0 2px 12px rgba(102,126,234,0.08); }
.tabs { max-width: 1200px; margin: 0 auto; padding: 0 24px; display: flex; gap: 0; }
.tab-link {
    padding: 16px 22px; font-size: 0.92rem; font-weight: 600;
    color: var(--muted); text-decoration: none;
    border-bottom: 3px solid transparent; margin-bottom: -1px;
    display: inline-flex; align-items: center; gap: 8px;
    transition: all 0.25s; white-space: nowrap;
}
.tab-link:hover { color: var(--p1); }
.tab-link.active { color: var(--p1); border-bottom-color: var(--p1); }

/* MAIN CONTENT */
.content-wrap { max-width: 1200px; margin: 28px auto; padding: 0 24px 60px; }

/* VIDEO GRID */
.video-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(290px, 1fr)); gap: 20px; }

/* VIDEO CARD */
.vcard {
    background: var(--card); border-radius: var(--radius); overflow: hidden;
    box-shadow: var(--shadow); border: 1px solid var(--border);
    transition: all 0.35s cubic-bezier(0.4,0,0.2,1); cursor: pointer;
    animation: fadeUp 0.35s ease both;
}
.vcard:hover { transform: translateY(-8px) scale(1.02); box-shadow: var(--shadow-h); border-color: var(--p1); }
@keyframes fadeUp { from{opacity:0;transform:translateY(16px)} to{opacity:1;transform:translateY(0)} }

.vcard-thumb {
    position: relative; height: 168px;
    background: linear-gradient(45deg, #e8ecff, #f0f2ff);
    overflow: hidden;
}
.vcard-thumb img { width: 100%; height: 100%; object-fit: cover; transition: transform 0.4s; }
.vcard:hover .vcard-thumb img { transform: scale(1.06); }
.vcard-thumb .no-thumb { display: flex; align-items: center; justify-content: center; height: 100%; color: rgba(102,126,234,0.3); font-size: 3rem; }
.play-overlay { position: absolute; inset: 0; background: transparent; transition: background 0.3s; display: flex; align-items: center; justify-content: center; }
.vcard:hover .play-overlay { background: rgba(0,0,0,0.3); }
.play-circle { width: 48px; height: 48px; border-radius: 50%; background: rgba(255,255,255,0.95); display: flex; align-items: center; justify-content: center; font-size: 16px; opacity: 0; transform: scale(0.6); transition: all 0.25s; box-shadow: 0 4px 16px rgba(0,0,0,0.2); }
.vcard:hover .play-circle { opacity: 1; transform: scale(1); }
.yt-badge { position: absolute; top: 8px; right: 8px; background: #ff0000; color: white; font-size: 9px; font-weight: 800; padding: 3px 7px; border-radius: 4px; display: flex; align-items: center; gap: 3px; }
.subj-badge { position: absolute; bottom: 8px; left: 8px; background: rgba(0,0,0,0.65); color: white; font-size: 10px; font-weight: 600; padding: 3px 9px; border-radius: 99px; max-width: 160px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }

.vcard-body { padding: 14px 16px; }
.vcard-title { font-weight: 600; font-size: 0.95rem; line-height: 1.4; color: var(--text); margin-bottom: 8px; overflow: hidden; max-height: 2.66em; }
.vcard-meta { display: flex; gap: 12px; font-size: 0.78rem; color: var(--muted); flex-wrap: wrap; }
.vcard-meta span { display: flex; align-items: center; gap: 4px; }

/* MATERIAL CARD */
.mcard {
    background: var(--card); border-radius: var(--radius); overflow: hidden;
    box-shadow: var(--shadow); border: 1px solid var(--border);
    transition: all 0.35s cubic-bezier(0.4,0,0.2,1); cursor: pointer;
    animation: fadeUp 0.35s ease both; display: flex; flex-direction: column;
}
.mcard:hover { transform: translateY(-8px) scale(1.02); box-shadow: var(--shadow-h); border-color: var(--p1); }
.mcard-icon { height: 110px; display: flex; align-items: center; justify-content: center; position: relative; }
.mcard-icon .big-i { font-size: 2.8rem; }
.mcard-body { padding: 14px 16px; flex: 1; display: flex; flex-direction: column; gap: 6px; }
.mcard-title { font-weight: 600; font-size: 0.93rem; line-height: 1.4; color: var(--text); overflow: hidden; max-height: 2.6em; }
.mcard-meta { display: flex; gap: 10px; font-size: 0.76rem; color: var(--muted); flex-wrap: wrap; margin-top: auto; }
.file-ext { font-weight: 800; color: var(--p1); text-transform: uppercase; font-size: 0.7rem; }

/* TEST CARD */
.tcard {
    background: var(--card); border-radius: var(--radius);
    box-shadow: var(--shadow); border: 1px solid var(--border);
    padding: 20px; transition: all 0.3s; cursor: pointer;
    animation: fadeUp 0.35s ease both;
}
.tcard:hover { transform: translateY(-6px); box-shadow: var(--shadow-h); border-color: var(--p1); }
.tcard-header { display: flex; align-items: center; gap: 12px; margin-bottom: 12px; }
.tcard-icon { width: 48px; height: 48px; border-radius: 14px; background: var(--grad); display: flex; align-items: center; justify-content: center; color: white; font-size: 1.2rem; flex-shrink: 0; }
.tcard-type { font-size: 0.7rem; font-weight: 800; text-transform: uppercase; padding: 2px 8px; border-radius: 6px; }
.tbadge-mcq { background: rgba(59,130,246,0.12); color: #2563eb; }
.tbadge-theory { background: rgba(139,92,246,0.12); color: #6d28d9; }
.tbadge-mixed { background: rgba(245,158,11,0.12); color: #b45309; }
.tcard-title { font-weight: 700; font-size: 1rem; margin-bottom: 6px; }
.tcard-deadline { font-size: 0.8rem; color: #ef4444; font-weight: 600; display: flex; align-items: center; gap: 5px; }
.tcard-footer { display: flex; gap: 12px; margin-top: 12px; flex-wrap: wrap; }
.tcard-pill { padding: 3px 10px; border-radius: 99px; font-size: 0.75rem; font-weight: 600; background: rgba(102,126,234,0.1); color: var(--p1); }

/* EMPTY STATE */
.empty-state { text-align: center; padding: 4rem 2rem; }
.empty-state i { font-size: 3rem; color: var(--muted); opacity: 0.3; margin-bottom: 1rem; display: block; }
.empty-state h3 { font-size: 1.1rem; color: var(--text); margin-bottom: 6px; }
.empty-state p { color: var(--muted); font-size: 0.88rem; }

/* RATING MODAL */
.modal-overlay { position: fixed; inset: 0; background: rgba(0,0,0,0.5); backdrop-filter: blur(6px); z-index: 2000; display: none; align-items: center; justify-content: center; }
.modal-overlay.open { display: flex; }
.rate-modal { background: var(--card); border-radius: 24px; padding: 32px; max-width: 380px; width: 90%; box-shadow: 0 24px 60px rgba(0,0,0,0.2); text-align: center; animation: popIn 0.35s cubic-bezier(0.34,1.56,0.64,1); }
@keyframes popIn { from{opacity:0;transform:scale(0.85)} to{opacity:1;transform:scale(1)} }
.rate-modal h3 { font-size: 1.2rem; margin-bottom: 6px; }
.rate-modal p { font-size: 0.85rem; color: var(--muted); margin-bottom: 20px; }
.stars-row { display: flex; gap: 10px; justify-content: center; margin-bottom: 20px; }
.stars-row .star { font-size: 2.2rem; }
.rate-submit { background: var(--grad); color: white; border: none; padding: 12px 32px; border-radius: 99px; font-weight: 700; font-size: 0.92rem; cursor: pointer; transition: all 0.3s; font-family: 'DM Sans', sans-serif; }
.rate-submit:hover { transform: translateY(-2px); box-shadow: 0 8px 24px rgba(102,126,234,0.4); }
.rate-cancel { background: none; border: none; color: var(--muted); font-size: 0.85rem; cursor: pointer; margin-top: 10px; display: block; width: 100%; font-family: 'DM Sans', sans-serif; }

/* TOAST */
.toast-stack { position: fixed; bottom: 24px; right: 24px; z-index: 9999; display: flex; flex-direction: column; gap: 8px; }
.toast-item { background: var(--text); color: white; padding: 12px 18px; border-radius: 14px; font-size: 0.88rem; font-weight: 500; display: flex; align-items: center; gap: 8px; box-shadow: 0 8px 24px rgba(0,0,0,0.2); transform: translateX(110%); transition: transform 0.3s cubic-bezier(0.34,1.56,0.64,1); }
.toast-item.show { transform: translateX(0); }

/* RATING DISPLAY */
.rating-display { display: flex; align-items: center; gap: 6px; }
.stars-display { display: flex; gap: 2px; }
.stars-display i { font-size: 0.85rem; color: #f59e0b; }
.stars-display i.empty { color: #d1d5db; }

@media (max-width: 768px) {
    .channel-info { flex-direction: column; align-items: flex-start; margin-top: -54px; gap: 0; }
    .ch-details { padding-top: 20px; }
    .ch-actions { padding-top: 0; width: 100%; }
    .channel-banner { height: 160px; }
    .ch-avatar { width: 90px; height: 90px; font-size: 1.8rem; }
    .video-grid { grid-template-columns: repeat(auto-fill, minmax(250px, 1fr)); gap: 14px; }
    .stats-bar { flex-wrap: wrap; gap: 0; }
    .stat-item { min-width: 50%; border-bottom: 1px solid var(--border); }
    .tabs { overflow-x: auto; gap: 0; }
    .tab-link { padding: 14px 16px; font-size: 0.85rem; }
}
@media (max-width: 480px) {
    .content-wrap { padding: 0 14px 60px; }
    .video-grid { grid-template-columns: 1fr; }
}
</style>
</head>
<body>

<!-- CHANNEL BANNER -->
<div class="channel-banner">
    <div class="banner-orb banner-orb-1"></div>
    <div class="banner-orb banner-orb-2"></div>
    <div class="banner-orb banner-orb-3"></div>
    <div class="banner-shimmer"></div>
    <div class="banner-glow-line"></div>
    <div class="banner-fade"></div>
    <a href="faculty_channels.php" class="back-btn"><i class="fas fa-arrow-left"></i> Back</a>
</div>

<!-- CHANNEL INFO -->
<div class="channel-info-wrap">
    <div class="channel-info">
        <!-- AVATAR -->
        <div class="ch-avatar">
            <?php if ($teacher['profile_picture']): ?>
                <img src="<?= htmlspecialchars($teacher['profile_picture']) ?>" alt="">
            <?php else: ?>
                <?= $initials ?>
            <?php endif; ?>
        </div>

        <!-- DETAILS -->
        <div class="ch-details">
            <div class="ch-name"><?= htmlspecialchars($display_name) ?></div>
            <div class="ch-sub-line">
                <span class="ch-sub-count" id="subCountText"><?= fmtSubs($subscriber_count) ?></span>
                <span class="ch-dot"></span>
                <?php if (!empty($teacher['department'])): ?>
                    <span><?= htmlspecialchars($teacher['department']) ?></span>
                    <span class="ch-dot"></span>
                <?php endif; ?>
                <?php if (!empty($teacher['teaching_experience_years'])): ?>
                    <span><?= $teacher['teaching_experience_years'] ?> yrs experience</span>
                <?php endif; ?>
            </div>

            <?php if ($avg_rating > 0): ?>
            <div class="rating-display mb-2">
                <div class="stars-display">
                    <?php for ($i = 1; $i <= 5; $i++): ?>
                        <i class="fas fa-star <?= $i <= round($avg_rating) ? '' : 'empty' ?>"></i>
                    <?php endfor; ?>
                </div>
                <span style="font-size:0.85rem;font-weight:700;color:var(--p1)"><?= $avg_rating ?></span>
                <span style="font-size:0.78rem;color:var(--muted)">(<?= $rating_count ?> rating<?= $rating_count !== 1 ? 's' : '' ?>)</span>
            </div>
            <?php endif; ?>

            <?php if (!empty($teacher['specialization_tags'])): ?>
            <div class="ch-tags">
                <?php foreach (array_slice(explode(',', $teacher['specialization_tags']), 0, 5) as $tag): ?>
                <span class="ch-tag"><?= htmlspecialchars(trim($tag)) ?></span>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>

            <?php if (!empty($teacher['bio'])): ?>
            <div class="ch-bio"><?= nl2br(htmlspecialchars(substr($teacher['bio'], 0, 180))) ?><?= strlen($teacher['bio']) > 180 ? '...' : '' ?></div>
            <?php endif; ?>
        </div>

        <!-- ACTIONS -->
        <div class="ch-actions">
            <button class="sub-btn <?= $is_subscribed ? 'is-subbed' : 'not-subbed' ?>"
                    id="subBtn" onclick="toggleSubscribe()">
                <?php if ($is_subscribed): ?>
                    <i class="fas fa-bell-slash"></i> Subscribed
                <?php else: ?>
                    <i class="fas fa-bell"></i> Subscribe
                <?php endif; ?>
            </button>

            <button class="rate-btn" onclick="openRateModal()">
                <i class="fas fa-star" style="color:#f59e0b"></i>
                <?= $my_rating > 0 ? "Rated $my_rating★" : 'Rate' ?>
            </button>
        </div>
    </div>
</div>

<!-- STATS BAR -->
<div class="stats-bar">
    <?php $st = [
        [fmtNum($stats['lec']), 'Lectures'],
        [fmtNum($stats['mat']), 'Materials'],
        [fmtNum($stats['tests']), 'Active Tests'],
        [fmtNum($stats['total_views'] ?? 0), 'Total Views'],
        [fmtNum($subscriber_count), 'Subscribers'],
        [$avg_rating > 0 ? $avg_rating.'★' : 'N/A', 'Rating'],
    ];
    foreach ($st as $s): ?>
    <div class="stat-item">
        <div class="stat-val"><?= $s[0] ?></div>
        <div class="stat-lbl"><?= $s[1] ?></div>
    </div>
    <?php endforeach; ?>
</div>

<!-- TABS -->
<div class="tabs-wrap">
    <div class="tabs">
        <?php foreach ([
            ['lectures', 'fa-play-circle', 'Lectures'],
            ['notes',    'fa-file-alt',   'Notes'],
            ['papers',   'fa-scroll',     'Sample Papers'],
            ['tests',    'fa-file-pen',   'Tests'],
        ] as [$t, $icon, $label]): ?>
        <a href="?id=<?= $teacher_id ?>&tab=<?= $t ?>"
           class="tab-link <?= $tab === $t ? 'active' : '' ?>">
            <i class="fas <?= $icon ?>"></i> <?= $label ?>
        </a>
        <?php endforeach; ?>
    </div>
</div>

<!-- CONTENT -->
<div class="content-wrap">

    <?php if ($tab === 'lectures'): ?>
    <?php if (empty($lectures)): ?>
    <div class="empty-state"><i class="fas fa-video-slash"></i><h3>No lectures yet</h3><p>This teacher hasn't uploaded any approved lectures.</p></div>
    <?php else: ?>
    <div class="video-grid">
        <?php foreach ($lectures as $idx => $lec):
            $thumb  = ytThumb($lec['video_url']);
            $isYT   = isYT($lec['video_url']);
            $onClick = $isYT ? "window.open('".htmlspecialchars($lec['video_url'])."','_blank')" : "window.location='watch_lecture.php?id={$lec['lecture_id']}'";
        ?>
        <div class="vcard" style="animation-delay:<?= min($idx*0.05,0.5) ?>s" onclick="<?= $onClick ?>">
            <div class="vcard-thumb">
                <?php if ($thumb): ?>
                    <img src="<?= $thumb ?>" alt="" loading="lazy">
                    <div class="play-overlay"><div class="play-circle"><i class="fas fa-play" style="margin-left:2px"></i></div></div>
                <?php else: ?>
                    <div class="no-thumb"><i class="fas fa-play-circle"></i></div>
                <?php endif; ?>
                <?php if ($isYT): ?>
                <div class="yt-badge"><i class="fab fa-youtube"></i> YouTube</div>
                <?php endif; ?>
                <div class="subj-badge"><?= htmlspecialchars($lec['subject_name']) ?></div>
            </div>
            <div class="vcard-body">
                <div class="vcard-title"><?= htmlspecialchars($lec['title']) ?></div>
                <div class="vcard-meta">
                    <span><i class="fas fa-eye"></i><?= fmtNum($lec['views'] ?? 0) ?> views</span>
                    <span><i class="fas fa-clock"></i><?= timeAgo($lec['created_at']) ?></span>
                    <?php if ($isYT): ?><span style="color:#ff4444"><i class="fab fa-youtube"></i> Opens on YouTube</span><?php endif; ?>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <?php elseif ($tab === 'notes'): ?>
    <?php if (empty($notes)): ?>
    <div class="empty-state"><i class="fas fa-file-slash"></i><h3>No notes yet</h3><p>This teacher hasn't uploaded any notes.</p></div>
    <?php else: ?>
    <div class="video-grid">
        <?php foreach ($notes as $idx => $note):
            $clr = $palette[$idx % count($palette)];
            $ext = strtolower(pathinfo($note['file_path'] ?? '', PATHINFO_EXTENSION));
            $ficon = match($ext) { 'pdf'=>'fa-file-pdf','doc','docx'=>'fa-file-word','ppt','pptx'=>'fa-file-powerpoint', default=>'fa-file-alt' };
        ?>
        <div class="mcard" style="animation-delay:<?= min($idx*0.05,0.5) ?>s" onclick="window.location='view_material.php?id=<?= $note['material_id'] ?>'">
            <div class="mcard-icon" style="background:<?= $clr ?>18">
                <i class="fas <?= $ficon ?> big-i" style="color:<?= $clr ?>"></i>
                <div class="subj-badge" style="bottom:8px;left:8px"><?= htmlspecialchars($note['subject_name']) ?></div>
            </div>
            <div class="mcard-body">
                <div class="mcard-title"><?= htmlspecialchars($note['title']) ?></div>
                <div class="mcard-meta">
                    <span><i class="fas fa-clock"></i><?= timeAgo($note['created_at']) ?></span>
                    <?php if ($ext): ?><span class="file-ext"><?= strtoupper($ext) ?></span><?php endif; ?>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <?php elseif ($tab === 'papers'): ?>
    <?php if (empty($papers)): ?>
    <div class="empty-state"><i class="fas fa-scroll"></i><h3>No sample papers yet</h3><p>This teacher hasn't uploaded any sample papers.</p></div>
    <?php else: ?>
    <div class="video-grid">
        <?php foreach ($papers as $idx => $paper):
            $clr = $palette[$idx % count($palette)];
            $ext = strtolower(pathinfo($paper['file_path'] ?? '', PATHINFO_EXTENSION));
        ?>
        <div class="mcard" style="animation-delay:<?= min($idx*0.05,0.5) ?>s" onclick="window.location='view_material.php?id=<?= $paper['material_id'] ?>'">
            <div class="mcard-icon" style="background:<?= $clr ?>18">
                <i class="fas fa-scroll big-i" style="color:<?= $clr ?>"></i>
                <div class="subj-badge" style="bottom:8px;left:8px"><?= htmlspecialchars($paper['subject_name']) ?></div>
            </div>
            <div class="mcard-body">
                <div class="mcard-title"><?= htmlspecialchars($paper['title']) ?></div>
                <div class="mcard-meta">
                    <span><i class="fas fa-clock"></i><?= timeAgo($paper['created_at']) ?></span>
                    <?php if ($ext): ?><span class="file-ext"><?= strtoupper($ext) ?></span><?php endif; ?>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <?php elseif ($tab === 'tests'): ?>
    <?php if (empty($tests)): ?>
    <div class="empty-state"><i class="fas fa-file-pen"></i><h3>No active tests</h3><p>This teacher has no currently active tests.</p></div>
    <?php else: ?>
    <div class="video-grid">
        <?php foreach ($tests as $idx => $test):
            $deadline  = strtotime($test['available_till']);
            $days_left = ceil(($deadline - time()) / 86400);
        ?>
        <div class="tcard" style="animation-delay:<?= min($idx*0.05,0.5) ?>s" onclick="window.location='take_test.php?id=<?= $test['test_id'] ?>'">
            <div class="tcard-header">
                <div class="tcard-icon"><i class="fas fa-file-pen"></i></div>
                <span class="tcard-type tbadge-<?= $test['test_type'] ?>"><?= strtoupper($test['test_type']) ?></span>
            </div>
            <div class="tcard-title"><?= htmlspecialchars($test['title']) ?></div>
            <div style="font-size:0.8rem;color:var(--muted);margin-bottom:8px"><?= htmlspecialchars($test['subject_name']) ?></div>
            <div class="tcard-deadline">
                <i class="fas fa-clock"></i>
                <?= $days_left ?> day<?= $days_left !== 1 ? 's' : '' ?> left
            </div>
            <div class="tcard-footer">
                <span class="tcard-pill"><i class="fas fa-star" style="color:#f59e0b"></i> <?= $test['total_marks'] ?> marks</span>
                <span class="tcard-pill"><i class="fas fa-timer"></i> <?= $test['time_limit_minutes'] ?> min</span>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <?php endif; ?>

</div>

<!-- RATING MODAL -->
<div class="modal-overlay" id="rateModal">
    <div class="rate-modal">
        <h3>Rate <?= htmlspecialchars($display_name) ?></h3>
        <p>How would you rate this teacher's content?</p>
        <div class="stars-row" id="starsRow">
            <?php for ($i = 1; $i <= 5; $i++): ?>
            <span class="star <?= $i <= $my_rating ? 'active' : '' ?>"
                  data-val="<?= $i ?>"
                  onmouseover="hoverStar(<?= $i ?>)"
                  onmouseout="resetStars()"
                  onclick="selectStar(<?= $i ?>)">★</span>
            <?php endfor; ?>
        </div>
        <div id="rateLabel" style="font-size:0.85rem;color:var(--muted);margin-bottom:16px;height:20px;">
            <?= $my_rating > 0 ? ['','Poor','Fair','Good','Great','Excellent'][$my_rating] : 'Tap a star to rate' ?>
        </div>
        <button class="rate-submit" onclick="submitRating()">Submit Rating</button>
        <button class="rate-cancel" onclick="closeRateModal()">Cancel</button>
    </div>
</div>

<div class="toast-stack" id="toasts"></div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
let selectedRating = <?= $my_rating ?>;
let isSubscribed   = <?= $is_subscribed ? 'true' : 'false' ?>;
let subCount       = <?= $subscriber_count ?>;

// ── SUBSCRIBE ──
async function toggleSubscribe() {
    const btn  = document.getElementById('subBtn');
    btn.disabled = true;
    const fd   = new FormData();
    fd.append('action', isSubscribed ? 'unsubscribe' : 'subscribe');
    const res  = await fetch('', {method:'POST', body:fd});
    const data = await res.json();
    if (data.success) {
        isSubscribed = !isSubscribed;
        subCount += isSubscribed ? 1 : -1;
        document.getElementById('subCountText').textContent = fmtSubs(subCount);
        btn.className = 'sub-btn ' + (isSubscribed ? 'is-subbed' : 'not-subbed');
        btn.innerHTML = isSubscribed
            ? '<i class="fas fa-bell-slash"></i> Subscribed'
            : '<i class="fas fa-bell"></i> Subscribe';
        toast(isSubscribed ? '🔔 Subscribed!' : '🔕 Unsubscribed');
    }
    btn.disabled = false;
}

function fmtSubs(n) {
    let s = n >= 1000000 ? (n/1000000).toFixed(1)+'M' : n >= 1000 ? (n/1000).toFixed(1)+'K' : n;
    return s + (n === 1 ? ' subscriber' : ' subscribers');
}

// ── RATING ──
const labels = ['','Poor','Fair','Good','Great','Excellent'];
function openRateModal()  { document.getElementById('rateModal').classList.add('open'); }
function closeRateModal() { document.getElementById('rateModal').classList.remove('open'); }
function hoverStar(v) {
    document.querySelectorAll('.star').forEach((s,i) => s.classList.toggle('hover', i < v));
    document.getElementById('rateLabel').textContent = labels[v];
}
function resetStars() {
    document.querySelectorAll('.star').forEach(s => s.classList.remove('hover'));
    document.getElementById('rateLabel').textContent = selectedRating > 0 ? labels[selectedRating] : 'Tap a star to rate';
}
function selectStar(v) {
    selectedRating = v;
    document.querySelectorAll('.star').forEach((s,i) => s.classList.toggle('active', i < v));
    document.getElementById('rateLabel').textContent = labels[v];
}
async function submitRating() {
    if (!selectedRating) { toast('⭐ Please select a star!'); return; }
    const fd = new FormData();
    fd.append('action','rate'); fd.append('rating', selectedRating);
    const res  = await fetch('', {method:'POST', body:fd});
    const data = await res.json();
    if (data.success) {
        toast('⭐ Rated '+selectedRating+' stars!');
        closeRateModal();
        document.querySelector('.rate-btn').innerHTML = `<i class="fas fa-star" style="color:#f59e0b"></i> Rated ${selectedRating}★`;
    } else {
        toast('Could not save rating. Table may need setup.');
    }
}
document.getElementById('rateModal').addEventListener('click', function(e) {
    if (e.target === this) closeRateModal();
});

// ── TOAST ──
function toast(msg) {
    const w   = document.getElementById('toasts');
    const div = document.createElement('div');
    div.className = 'toast-item';
    div.innerHTML = `<i class="fas fa-check-circle" style="color:#667eea"></i> ${msg}`;
    w.appendChild(div);
    requestAnimationFrame(() => requestAnimationFrame(() => div.classList.add('show')));
    setTimeout(() => { div.classList.remove('show'); setTimeout(() => div.remove(), 300); }, 2800);
}
</script>
</body>
</html>