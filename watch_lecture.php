<?php
/**
 * students/watch_lecture.php — FIXED VERSION v2
 *
 * FIXES vs previous version:
 * ─────────────────────────────────────────────────────────────────────────────
 * 1. COMMENTS — previously postComment() was pure JS (DOM only, never saved).
 *    Now: postComment() does a fetch() to save_comment.php which writes to the
 *    lecture_comments table and fires a lecture_comment notification to the
 *    teacher. Existing comments from the DB also render correctly (they always
 *    did on the PHP side — the bug was JS-only posting; now both work).
 *
 * 2. LIKES — toggleLike() was purely cosmetic (no backend).
 *    Now: toggleLike() does a fetch() to toggle_like.php which writes to the
 *    lecture_likes table and fires a lecture_like notification to the teacher.
 *    Like count is shown and updated live.
 *
 * 3. Like count is fetched from lecture_likes table and shown next to the
 *    Like button (same way view count is shown).
 *
 * Everything else — UI, styles, layout, related lectures, subscribe, YouTube
 * redirect, local video player — IDENTICAL to previous version.
 * ─────────────────────────────────────────────────────────────────────────────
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

$lecture_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($lecture_id <= 0) { header("Location: faculty_channels.php"); exit; }

$stmt = $conn->prepare("
    SELECT l.*, t.full_name, COALESCE(t.display_name,'') AS display_name,
           t.teacher_id, t.profile_picture, sm.subject_name
    FROM lectures l
    JOIN teachers t ON l.teacher_id=t.teacher_id
    JOIN subjects_master sm ON l.subject_id=sm.subject_id
    WHERE l.lecture_id=? AND l.status='approved'
");
$stmt->bind_param("i",$lecture_id);
$stmt->execute();
$lec = $stmt->get_result()->fetch_assoc();
$stmt->close();
if (!$lec) { header("Location: faculty_channels.php"); exit; }

$video_url = $lec['video_url'];
$is_yt     = str_contains($video_url, 'youtube') || str_contains($video_url, 'youtu.be');

// ── YouTube path ─────────────────────────────────────────────────────────────
if ($is_yt) {
    // FIX: capture affected_rows BEFORE close()
    $vw = $conn->prepare("INSERT IGNORE INTO lecture_views (lecture_id,student_id) VALUES (?,?)");
    $vw->bind_param("ii",$lecture_id,$student_id);
    $vw->execute();
    $is_new_view = ($vw->affected_rows === 1);
    $vw->close();

    $al = $conn->prepare("INSERT INTO student_activity_log (student_id, activity_type, reference_id) VALUES (?, 'lecture_view', ?)");
    $al->bind_param("ii", $student_id, $lecture_id);
    $al->execute();
    $al->close();

    triggerLectureView(
        $conn,
        $lecture_id,
        $student_id,
        $student_name,
        $lec['teacher_id'],
        $lec['title'],
        $is_new_view
    );

    header("Location: $video_url");
    exit;
}

// ── Local video path ─────────────────────────────────────────────────────────
preg_match('/(?:youtube\.com\/watch\?v=|youtu\.be\/)([^&\n?#]+)/', $video_url, $m);
$youtube_id = $m[1] ?? '';

// FIX: capture affected_rows BEFORE close()
$vw = $conn->prepare("INSERT IGNORE INTO lecture_views (lecture_id,student_id) VALUES (?,?)");
$vw->bind_param("ii",$lecture_id,$student_id);
$vw->execute();
$is_new_view = ($vw->affected_rows === 1);
$vw->close();

// Activity log
$al = $conn->prepare("INSERT INTO student_activity_log (student_id, activity_type, reference_id) VALUES (?, 'lecture_view', ?)");
$al->bind_param("ii", $student_id, $lecture_id);
$al->execute();
$al->close();

triggerLectureView(
    $conn,
    $lecture_id,
    $student_id,
    $student_name,
    $lec['teacher_id'],
    $lec['title'],
    $is_new_view
);

// View count
$vc = $conn->prepare("SELECT COUNT(*) AS cnt FROM lecture_views WHERE lecture_id=?");
$vc->bind_param("i",$lecture_id);
$vc->execute();
$view_count = (int)$vc->get_result()->fetch_assoc()['cnt'];
$vc->close();

// ── FIX: Like count from lecture_likes table ─────────────────────────────────
// Auto-create table if not exists (safe, idempotent)
$conn->query("
    CREATE TABLE IF NOT EXISTS `lecture_likes` (
        `id`         int(11)   NOT NULL AUTO_INCREMENT,
        `lecture_id` int(11)   NOT NULL,
        `student_id` int(11)   NOT NULL,
        `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        UNIQUE KEY `unique_like` (`lecture_id`, `student_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8
");
$lkq = $conn->prepare("SELECT COUNT(*) AS cnt FROM lecture_likes WHERE lecture_id=?");
$lkq->bind_param("i",$lecture_id);
$lkq->execute();
$like_count = (int)$lkq->get_result()->fetch_assoc()['cnt'];
$lkq->close();

// Has current student already liked?
$lkme = $conn->prepare("SELECT id FROM lecture_likes WHERE lecture_id=? AND student_id=?");
$lkme->bind_param("ii",$lecture_id,$student_id);
$lkme->execute();
$already_liked = $lkme->get_result()->num_rows > 0;
$lkme->close();

// Subscribed?
$sq = $conn->prepare("SELECT id FROM teacher_subscriptions WHERE student_id=? AND teacher_id=?");
$sq->bind_param("ii",$student_id,$lec['teacher_id']);
$sq->execute();
$is_sub = $sq->get_result()->num_rows > 0;
$sq->close();

// Teacher name
$t_name  = !empty($lec['display_name']) ? $lec['display_name'] : $lec['full_name'];
$initials = strtoupper(substr(implode('', array_map(fn($w)=>$w[0]??'', explode(' ', trim($t_name)))), 0, 2));

// Related lectures
$rel = $conn->prepare("SELECT l.lecture_id, l.title, l.video_url, l.created_at,
    (SELECT COUNT(*) FROM lecture_views WHERE lecture_id=l.lecture_id) AS views
    FROM lectures l
    WHERE l.teacher_id=? AND l.lecture_id!=? AND l.status='approved'
    ORDER BY l.created_at DESC LIMIT 8");
$rel->bind_param("ii",$lec['teacher_id'],$lecture_id);
$rel->execute();
$related = $rel->get_result()->fetch_all(MYSQLI_ASSOC);
$rel->close();

// ── FIX: Comments fetched from DB (always was done in PHP, rendering is correct) ──
$cq = $conn->prepare("SELECT lc.*, s.full_name AS student_name FROM lecture_comments lc
    JOIN students s ON lc.student_id=s.student_id
    WHERE lc.lecture_id=? ORDER BY lc.created_at DESC");
$cq->bind_param("i",$lecture_id);
$cq->execute();
$comments = $cq->get_result()->fetch_all(MYSQLI_ASSOC);
$cq->close();

function ytThumb($url) {
    preg_match('/(?:v=|youtu\.be\/|embed\/)([a-zA-Z0-9_-]{11})/', $url ?? '', $m);
    return isset($m[1]) ? "https://img.youtube.com/vi/{$m[1]}/mqdefault.jpg" : '';
}
function timeAgo($d) {
    $s=time()-strtotime($d);
    if($s<3600)return floor($s/60).'m ago';
    if($s<86400)return floor($s/3600).'h ago';
    return floor($s/86400).'d ago';
}
function fmtNum($n){if($n>=1000)return round($n/1000,1).'K';return $n;}
function videoMimeType($path) {
    $ext = strtolower(pathinfo((string)$path, PATHINFO_EXTENSION));
    return match ($ext) {
        'webm' => 'video/webm',
        'ogg', 'ogv' => 'video/ogg',
        'mov' => 'video/quicktime',
        'm4v' => 'video/x-m4v',
        default => 'video/mp4',
    };
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= htmlspecialchars($lec['title']) ?> | PolyTeach</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
<link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@300;400;500;600;700&family=Sora:wght@700;800&display=swap" rel="stylesheet">
<style>
:root {
    --p1: #667eea; --p2: #764ba2;
    --grad: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
    --bg: #0d0e1a;
    --bg2: #13142b;
    --card: #1a1b35;
    --border: rgba(102,126,234,0.2);
    --text: #f1f2ff;
    --muted: #8b8fa8;
    --radius: 16px;
    --shadow: 0 4px 24px rgba(0,0,0,0.4);
}
*, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
body { font-family: 'DM Sans', sans-serif; background: var(--bg); color: var(--text); min-height: 100vh; }
h1,h2,h3 { font-family: 'Sora', sans-serif; }
a { text-decoration: none; }

/* TOPBAR */
.topbar {
    background: var(--bg2); border-bottom: 1px solid var(--border);
    padding: 14px 24px; display: flex; align-items: center; gap: 16px;
    position: sticky; top: 0; z-index: 100;
}
.topbar-logo { font-family: 'Sora', sans-serif; font-weight: 800; font-size: 1.3rem; background: var(--grad); -webkit-background-clip: text; -webkit-text-fill-color: transparent; background-clip: text; }
.back-link { color: var(--muted); font-size: 0.88rem; display: flex; align-items: center; gap: 6px; transition: color 0.2s; }
.back-link:hover { color: var(--p1); }

/* LAYOUT */
.page-wrap { max-width: 1440px; margin: 0 auto; display: grid; grid-template-columns: 1fr 380px; gap: 24px; padding: 24px; }

/* PLAYER */
.player-wrap { background: #000; border-radius: var(--radius); overflow: hidden; aspect-ratio: 16/9; display: flex; align-items: center; justify-content: center; }
.player-wrap iframe { width: 100%; height: 100%; border: none; }
.player-wrap video { width: 100%; height: 100%; object-fit: contain; }
.player-placeholder { display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 12px; color: var(--muted); }
.player-placeholder i { font-size: 4rem; color: var(--p1); opacity: 0.5; }

/* VIDEO INFO */
.video-info { margin-top: 16px; }
.video-title-text { font-size: 1.25rem; font-weight: 700; color: var(--text); line-height: 1.4; margin-bottom: 14px; }
.video-actions { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; padding-bottom: 16px; border-bottom: 1px solid var(--border); }
.action-btn {
    padding: 9px 18px; border-radius: 99px; font-size: 0.86rem; font-weight: 600;
    border: none; cursor: pointer; display: inline-flex; align-items: center; gap: 7px;
    transition: all 0.25s; font-family: 'DM Sans', sans-serif;
}
.action-btn.primary { background: var(--grad); color: white; box-shadow: 0 4px 16px rgba(102,126,234,0.35); }
.action-btn.primary:hover { transform: translateY(-2px); box-shadow: 0 8px 24px rgba(102,126,234,0.45); }
.action-btn.ghost { background: rgba(255,255,255,0.06); color: var(--text); border: 1px solid var(--border); }
.action-btn.ghost:hover { background: rgba(102,126,234,0.15); border-color: var(--p1); color: var(--p1); }
.action-btn.liked { background: rgba(102,126,234,0.2); color: var(--p1); border: 1px solid var(--p1); }
.view-count { font-size: 0.82rem; color: var(--muted); display: flex; align-items: center; gap: 5px; }

/* TEACHER STRIP */
.teacher-strip {
    margin-top: 16px; padding: 16px; background: var(--card);
    border-radius: var(--radius); border: 1px solid var(--border);
    display: flex; align-items: center; gap: 14px; flex-wrap: wrap;
}
.t-avatar {
    width: 52px; height: 52px; border-radius: 50%;
    background: var(--grad); color: white; font-weight: 700; font-size: 1.1rem;
    display: flex; align-items: center; justify-content: center; flex-shrink: 0; overflow: hidden;
}
.t-avatar img { width: 52px; height: 52px; object-fit: cover; }
.t-name { font-weight: 700; font-size: 0.95rem; margin-bottom: 2px; }
.t-sub { font-size: 0.78rem; color: var(--muted); }
.sub-btn-sm {
    margin-left: auto; padding: 9px 20px; border-radius: 99px;
    font-size: 0.84rem; font-weight: 700; border: none; cursor: pointer;
    transition: all 0.3s; font-family: 'DM Sans', sans-serif;
}
.sub-btn-sm.not-s { background: var(--grad); color: white; }
.sub-btn-sm.is-s { background: rgba(102,126,234,0.12); color: var(--p1); border: 1px solid rgba(102,126,234,0.35); }
.sub-btn-sm:hover { transform: translateY(-2px); }

/* COMMENTS */
.comments-section { margin-top: 20px; }
.section-head { font-size: 1rem; font-weight: 700; margin-bottom: 14px; display: flex; align-items: center; gap: 8px; color: var(--text); }
.comment-input-wrap { display: flex; gap: 10px; margin-bottom: 16px; }
.c-avatar { width: 36px; height: 36px; border-radius: 50%; background: var(--grad); color: white; font-size: 0.75rem; font-weight: 700; display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
.c-textarea { flex: 1; background: rgba(255,255,255,0.05); border: 1px solid var(--border); border-radius: 12px; padding: 10px 14px; color: var(--text); font-family: 'DM Sans', sans-serif; font-size: 0.88rem; resize: none; outline: none; transition: border-color 0.2s; }
.c-textarea:focus { border-color: var(--p1); }
.c-submit { padding: 8px 18px; background: var(--grad); color: white; border: none; border-radius: 99px; font-weight: 700; font-size: 0.82rem; cursor: pointer; align-self: flex-end; font-family: 'DM Sans', sans-serif; transition: all 0.2s; }
.c-submit:hover { transform: translateY(-2px); }
.c-submit:disabled { opacity: 0.6; cursor: not-allowed; transform: none; }
.comment-item { display: flex; gap: 10px; margin-bottom: 12px; }
.comment-body { background: rgba(255,255,255,0.04); border-radius: 12px; padding: 10px 14px; flex: 1; }
.c-name { font-weight: 700; font-size: 0.82rem; color: var(--p1); margin-bottom: 3px; }
.c-text { font-size: 0.85rem; color: var(--text); line-height: 1.5; }
.c-time { font-size: 0.72rem; color: var(--muted); margin-top: 4px; }

/* SIDEBAR - RELATED */
.sidebar-section { background: var(--card); border-radius: var(--radius); border: 1px solid var(--border); overflow: hidden; }
.sidebar-head { padding: 16px 18px 12px; font-size: 0.92rem; font-weight: 700; border-bottom: 1px solid var(--border); display: flex; align-items: center; gap: 8px; }
.rel-card {
    display: flex; gap: 10px; padding: 12px 14px;
    border-bottom: 1px solid var(--border); cursor: pointer;
    transition: background 0.2s;
}
.rel-card:last-child { border-bottom: none; }
.rel-card:hover { background: rgba(102,126,234,0.08); }
.rel-thumb { width: 120px; height: 68px; border-radius: 10px; object-fit: cover; flex-shrink: 0; background: var(--bg2); display: flex; align-items: center; justify-content: center; overflow: hidden; }
.rel-thumb img { width: 100%; height: 100%; object-fit: cover; }
.rel-thumb .no-img { color: var(--muted); font-size: 1.5rem; }
.rel-info { flex: 1; min-width: 0; }
.rel-title { font-size: 0.85rem; font-weight: 600; color: var(--text); line-height: 1.35; margin-bottom: 5px; overflow: hidden; max-height: 2.7em; }
.rel-meta { font-size: 0.74rem; color: var(--muted); display: flex; flex-direction: column; gap: 2px; }
.yt-pill { display: inline-flex; align-items: center; gap: 3px; background: rgba(255,0,0,0.15); color: #ff6b6b; font-size: 0.68rem; font-weight: 700; padding: 1px 6px; border-radius: 4px; }

/* TOAST */
.toast-stack { position: fixed; bottom: 24px; right: 24px; z-index: 9999; display: flex; flex-direction: column; gap: 8px; }
.toast-item { background: #1a1b35; color: white; border: 1px solid var(--border); padding: 11px 18px; border-radius: 14px; font-size: 0.85rem; font-weight: 500; display: flex; align-items: center; gap: 8px; transform: translateX(110%); transition: transform 0.3s cubic-bezier(0.34,1.56,0.64,1); }
.toast-item.show { transform: translateX(0); }

/* RESPONSIVE */
@media (max-width: 1024px) {
    .page-wrap { grid-template-columns: 1fr; }
    .sub-btn-sm { margin-left: 0; }
}
@media (max-width: 600px) {
    .page-wrap { padding: 12px; gap: 16px; }
    .video-title-text { font-size: 1.05rem; }
    .topbar { padding: 12px 16px; }
    .topbar-logo { font-size: 1.1rem; }
    .back-link { font-size: 0.78rem; }
    .teacher-strip { gap: 10px; }
    .sub-btn-sm { width: 100%; text-align: center; justify-content: center; margin-left: 0; }
    .comment-input-wrap { flex-wrap: wrap; }
    .c-submit { width: 100%; }
}
</style>
</head>
<body>

<!-- TOPBAR -->
<div class="topbar">
    <span class="topbar-logo">PolyTeach</span>
    <a href="faculty_channels.php" class="back-link"><i class="fas fa-arrow-left"></i> Back to Channels</a>
    <a href="STteacher_profile.php?id=<?= $lec['teacher_id'] ?>" class="back-link ms-auto"><i class="fas fa-user-circle"></i> View Channel</a>
</div>

<div class="page-wrap">
    <!-- LEFT: PLAYER + INFO -->
    <div>
        <!-- PLAYER -->
        <div class="player-wrap">
            <?php if (!empty($video_url) && !$is_yt): ?>
                <video controls autoplay>
                    <source src="<?= htmlspecialchars($video_url) ?>" type="<?= htmlspecialchars(videoMimeType($video_url)) ?>">
                    Your browser does not support video playback.
                </video>
            <?php else: ?>
                <div class="player-placeholder">
                    <i class="fas fa-play-circle"></i>
                    <p>Video not available</p>
                </div>
            <?php endif; ?>
        </div>

        <!-- VIDEO INFO -->
        <div class="video-info">
            <div class="video-title-text"><?= htmlspecialchars($lec['title']) ?></div>

            <!-- ── FIX: Like button now connected to backend, like count shown ── -->
            <div class="video-actions">
                <button class="action-btn <?= $already_liked ? 'liked' : 'ghost' ?>" id="likeBtn" onclick="toggleLike(this)">
                    <i class="<?= $already_liked ? 'fas' : 'far' ?> fa-thumbs-up"></i>
                    <span id="likeBtnLabel"><?= $already_liked ? 'Liked' : 'Like' ?></span>
                </button>
                <span class="view-count" id="likeCountBadge">
                    <i class="fas fa-heart" style="color:#e06c75"></i>
                    <span id="likeCountNum"><?= fmtNum($like_count) ?></span> likes
                </span>
                <span class="view-count"><i class="fas fa-eye"></i> <?= fmtNum($view_count) ?> views</span>
                <span class="view-count ms-auto"><i class="fas fa-calendar"></i> <?= date('M j, Y', strtotime($lec['created_at'])) ?></span>
            </div>

            <!-- TEACHER STRIP -->
            <div class="teacher-strip">
                <div class="t-avatar" onclick="window.location='STteacher_profile.php?id=<?= $lec['teacher_id'] ?>'" style="cursor:pointer">
                    <?php if ($lec['profile_picture']): ?>
                        <img src="<?= htmlspecialchars($lec['profile_picture']) ?>" alt="">
                    <?php else: ?>
                        <?= $initials ?>
                    <?php endif; ?>
                </div>
                <div>
                    <div class="t-name" onclick="window.location='STteacher_profile.php?id=<?= $lec['teacher_id'] ?>'" style="cursor:pointer;transition:color 0.2s" onmouseover="this.style.color='#667eea'" onmouseout="this.style.color=''"><?= htmlspecialchars($t_name) ?></div>
                    <div class="t-sub"><?= htmlspecialchars($lec['subject_name']) ?></div>
                </div>
                <button class="sub-btn-sm <?= $is_sub ? 'is-s' : 'not-s' ?>" id="subBtn2" onclick="toggleSub()">
                    <?= $is_sub ? '<i class="fas fa-bell-slash"></i> Subscribed' : '<i class="fas fa-bell"></i> Subscribe' ?>
                </button>
            </div>

            <!-- COMMENTS -->
            <div class="comments-section">
                <div class="section-head">
                    <i class="fas fa-comments" style="color:var(--p1)"></i>
                    Comments <span id="commentCount" style="color:var(--muted);font-weight:400;font-size:0.82rem">(<?= count($comments) ?>)</span>
                </div>

                <div class="comment-input-wrap">
                    <div class="c-avatar"><?= $initials ?></div>
                    <textarea class="c-textarea" id="commentText" rows="2" placeholder="Add a comment..."></textarea>
                    <!-- ── FIX: submit calls backend via AJAX ── -->
                    <button class="c-submit" id="commentSubmitBtn" onclick="postComment()">Post</button>
                </div>

                <!-- ── FIX: Comments are rendered from DB; new ones prepended via JS ── -->
                <div id="commentsList">
                <?php foreach ($comments as $c): ?>
                <div class="comment-item">
                    <div class="c-avatar" style="font-size:0.7rem"><?= strtoupper(substr($c['student_name'],0,2)) ?></div>
                    <div class="comment-body">
                        <div class="c-name"><?= htmlspecialchars($c['student_name']) ?></div>
                        <div class="c-text"><?= nl2br(htmlspecialchars($c['comment'])) ?></div>
                        <div class="c-time"><?= timeAgo($c['created_at']) ?></div>
                    </div>
                </div>
                <?php endforeach; ?>
                </div>
            </div>
        </div>
    </div>

    <!-- SIDEBAR: RELATED -->
    <div>
        <div class="sidebar-section">
            <div class="sidebar-head"><i class="fas fa-play-circle" style="color:var(--p1)"></i> More from <?= htmlspecialchars($t_name) ?></div>
            <?php if (empty($related)): ?>
            <div style="padding:24px;text-align:center;color:var(--muted);font-size:0.85rem"><i class="fas fa-video-slash" style="font-size:2rem;opacity:0.3;display:block;margin-bottom:8px"></i>No other lectures yet.</div>
            <?php else: foreach ($related as $r):
                $rThumb = ytThumb($r['video_url']);
                $rIsYT  = str_contains($r['video_url'],'youtube') || str_contains($r['video_url'],'youtu.be');
                $rClick = $rIsYT ? "window.open('".$r['video_url']."','_blank')" : "window.location='watch_lecture.php?id={$r['lecture_id']}'";
            ?>
            <div class="rel-card" onclick="<?= $rClick ?>">
                <div class="rel-thumb">
                    <?php if ($rThumb): ?>
                        <img src="<?= $rThumb ?>" alt="" loading="lazy">
                    <?php else: ?>
                        <i class="fas fa-play rel-thumb no-img"></i>
                    <?php endif; ?>
                </div>
                <div class="rel-info">
                    <div class="rel-title"><?= htmlspecialchars($r['title']) ?></div>
                    <div class="rel-meta">
                        <span><?= fmtNum($r['views'] ?? 0) ?> views · <?= timeAgo($r['created_at']) ?></span>
                        <?php if ($rIsYT): ?><span class="yt-pill"><i class="fab fa-youtube"></i> YouTube</span><?php endif; ?>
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
const LECTURE_ID = <?= $lecture_id ?>;
let currentLikeCount = <?= $like_count ?>;
let totalComments    = <?= count($comments) ?>;

// ── LIKE — FIX: calls toggle_like.php backend ────────────────────────────────
async function toggleLike(btn) {
    btn.disabled = true;
    const fd = new FormData();
    fd.append('lecture_id', LECTURE_ID);

    try {
        const res  = await fetch('toggle_like.php', { method: 'POST', body: fd });
        const data = await res.json();

        if (data.success) {
            currentLikeCount = data.like_count;

            const icon  = btn.querySelector('i');
            const label = document.getElementById('likeBtnLabel');

            if (data.liked) {
                btn.classList.remove('ghost');
                btn.classList.add('liked');
                icon.className  = 'fas fa-thumbs-up';
                label.textContent = 'Liked';
                toast('👍 Liked! Teacher notified.');
            } else {
                btn.classList.remove('liked');
                btn.classList.add('ghost');
                icon.className  = 'far fa-thumbs-up';
                label.textContent = 'Like';
                toast('Like removed');
            }

            document.getElementById('likeCountNum').textContent = fmtNum(currentLikeCount);
        } else {
            toast('❌ Could not update like');
        }
    } catch (e) {
        toast('❌ Network error');
    }

    btn.disabled = false;
}

// ── SUBSCRIBE ── (unchanged — faculty_channels.php handles notification)
let isSub = <?= $is_sub ? 'true' : 'false' ?>;

async function toggleSub() {
    const btn = document.getElementById('subBtn2');
    btn.disabled = true;
    const fd = new FormData();
    fd.append('action', isSub ? 'unsubscribe' : 'subscribe');
    fd.append('teacher_id', <?= $lec['teacher_id'] ?>);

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

// ── COMMENT — FIX: calls save_comment.php, saves to DB, notifies teacher ────
async function postComment() {
    const txt = document.getElementById('commentText').value.trim();
    if (!txt) { toast('⚠️ Please write something first'); return; }

    const submitBtn = document.getElementById('commentSubmitBtn');
    submitBtn.disabled = true;
    submitBtn.textContent = 'Posting…';

    const fd = new FormData();
    fd.append('lecture_id', LECTURE_ID);
    fd.append('comment', txt);

    try {
        const res  = await fetch('save_comment.php', { method: 'POST', body: fd });
        const data = await res.json();

        if (data.success) {
            // Clear input
            document.getElementById('commentText').value = '';

            // Prepend new comment to the list
            const initials = data.student_name.split(' ').map(w => w[0] || '').join('').substring(0,2).toUpperCase();
            const div = document.createElement('div');
            div.className = 'comment-item';
            div.innerHTML = `
                <div class="c-avatar" style="font-size:0.7rem">${initials}</div>
                <div class="comment-body">
                    <div class="c-name">${escHtml(data.student_name)}</div>
                    <div class="c-text">${escHtml(txt).replace(/\n/g,'<br>')}</div>
                    <div class="c-time">Just now</div>
                </div>`;
            document.getElementById('commentsList').prepend(div);

            // Update comment count in heading
            totalComments++;
            document.getElementById('commentCount').textContent = '(' + totalComments + ')';

            toast('💬 Comment posted! Teacher has been notified.');
        } else {
            toast('❌ ' + (data.error || 'Could not post comment'));
        }
    } catch (e) {
        toast('❌ Network error. Please try again.');
    }

    submitBtn.disabled = false;
    submitBtn.textContent = 'Post';
}

// ── HELPERS ──────────────────────────────────────────────────────────────────
function fmtNum(n) { return n >= 1000 ? (n / 1000).toFixed(1) + 'K' : n; }

function escHtml(str) {
    return str.replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;')
              .replace(/"/g,'&quot;').replace(/'/g,'&#39;');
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