<?php
session_start();
if (!isset($_SESSION['teacher_id']) || !isset($_SESSION['teacher_name'])) {
    header("Location: teacher_login.php");
    exit;
}

$teacher_id   = $_SESSION['teacher_id'];
$teacher_name = $_SESSION['teacher_name'];

include "../config.php";

$success_message = '';
$error_message   = '';

// ─── AJAX: Semesters ───────────────────────────────────────────────
if (isset($_GET['ajax']) && $_GET['ajax'] === 'semesters') {
    header('Content-Type: application/json');
    $branch_id = (int)$_GET['branch_id'];
    $stmt = $conn->prepare("SELECT DISTINCT semester FROM branch_subjects WHERE branch_id = ? ORDER BY semester");
    $stmt->bind_param("i", $branch_id);
    $stmt->execute();
    echo json_encode($stmt->get_result()->fetch_all(MYSQLI_ASSOC));
    exit;
}

// ─── AJAX: Subjects ────────────────────────────────────────────────
if (isset($_GET['ajax']) && $_GET['ajax'] === 'subjects') {
    header('Content-Type: application/json');
    $branch_id = (int)$_GET['branch_id'];
    $semester  = (int)$_GET['semester'];
    $stmt = $conn->prepare("
        SELECT sm.subject_id, sm.subject_code, sm.subject_name
        FROM subjects_master sm
        JOIN branch_subjects bs ON sm.subject_id = bs.subject_id
        WHERE bs.branch_id = ? AND bs.semester = ?
        ORDER BY sm.subject_code
    ");
    $stmt->bind_param("ii", $branch_id, $semester);
    $stmt->execute();
    echo json_encode($stmt->get_result()->fetch_all(MYSQLI_ASSOC));
    exit;
}

// ─── Helper: Send notifications based on branch + semester ────────
function sendNotificationsToStudents($conn, $subject_id, $notification_type, $reference_id, $message) {
    $bs_stmt = $conn->prepare("
        SELECT bs.semester, b.branch_name
        FROM branch_subjects bs
        JOIN branches b ON bs.branch_id = b.branch_id
        WHERE bs.subject_id = ?
    ");
    $bs_stmt->bind_param("i", $subject_id);
    $bs_stmt->execute();
    $branch_rows = $bs_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $bs_stmt->close();

    if (empty($branch_rows)) return 0;

    $all_student_ids = [];
    foreach ($branch_rows as $row) {
        $stu_stmt = $conn->prepare("
            SELECT student_id FROM students
            WHERE LOWER(branch) = LOWER(?) AND semester = ?
        ");
        $stu_stmt->bind_param("si", $row['branch_name'], $row['semester']);
        $stu_stmt->execute();
        $students = $stu_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stu_stmt->close();
        foreach ($students as $s) {
            $all_student_ids[$s['student_id']] = true;
        }
    }

    if (empty($all_student_ids)) return 0;

    $notif_stmt = $conn->prepare("
        INSERT IGNORE INTO notifications
            (user_id, user_role, notification_type, subject_id, reference_id, message)
        VALUES (?, 'student', ?, ?, ?, ?)
    ");

    $count = 0;
    foreach (array_keys($all_student_ids) as $student_id) {
        $notif_stmt->bind_param("issis",
            $student_id,
            $notification_type,
            $subject_id,
            $reference_id,
            $message
        );
        if ($notif_stmt->execute()) $count++;
    }
    $notif_stmt->close();

    return $count;
}

// ─── Handle POST: Upload Material ─────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'upload_material') {
    $subject_id    = (int)$_POST['subject_id'];
    $title         = trim($_POST['title']);
    $description   = trim($_POST['description'] ?? '');
    $file_type     = $_POST['file_type'];
    $material_type = $_POST['material_type'] ?? 'notes'; // 'notes' or 'sample_paper'

    if (!in_array($file_type, ['pdf', 'ppt', 'link', 'video'])) {
        $error_message = 'Invalid file type.';
    } elseif (empty($title) || $subject_id <= 0) {
        $error_message = 'Title and subject are required.';
    } else {
        $file_path = '';
        if ($file_type === 'link' || $file_type === 'video') {
            $file_path = trim($_POST['url'] ?? '');
            if (empty($file_path)) $error_message = 'URL is required for link/video type.';
        } else {
            if (isset($_FILES['file']) && $_FILES['file']['error'] === UPLOAD_ERR_OK) {
                $allowed_ext = ($file_type === 'pdf') ? ['pdf'] : ['ppt', 'pptx'];
                $ext = strtolower(pathinfo($_FILES['file']['name'], PATHINFO_EXTENSION));
                if (!in_array($ext, $allowed_ext)) {
                    $error_message = 'Invalid file extension for selected type.';
                } else {
                    $upload_dir = '../uploads/materials/';
                    if (!is_dir($upload_dir)) mkdir($upload_dir, 0755, true);
                    $filename = 'mat_' . $teacher_id . '_' . time() . '.' . $ext;
                    $file_path = $upload_dir . $filename;
                    if (!move_uploaded_file($_FILES['file']['tmp_name'], $file_path)) {
                        $error_message = 'File upload failed. Check server permissions.';
                        $file_path = '';
                    }
                }
            } else {
                $error_message = 'No file uploaded or upload error occurred.';
            }
        }

        if (empty($error_message) && !empty($file_path)) {
            $stmt = $conn->prepare("
                INSERT INTO materials (subject_id, title, description, file_type, file_path, material_type, uploaded_by, teacher_id, status)
                VALUES (?, ?, ?, ?, ?, ?, 'teacher', ?, 'approved')
            ");
            $stmt->bind_param("isssssi", $subject_id, $title, $description, $file_type, $file_path, $material_type, $teacher_id);
            if ($stmt->execute()) {
                $mat_id = $conn->insert_id;

                $log = $conn->prepare("INSERT INTO admin_activity_log (action) VALUES (?)");
                $action_txt = "Teacher ID $teacher_id uploaded material: '$title' (ID: $mat_id)";
                $log->bind_param("s", $action_txt);
                $log->execute();
                $log->close();

                $notif_message = "New study material uploaded: $title";
                $notified_count = sendNotificationsToStudents(
                    $conn, $subject_id, 'material_new', $mat_id, $notif_message
                );

                $mat_label = ($material_type === 'sample_paper') ? 'Sample Paper' : 'Material';
                $success_message = "✅ $mat_label uploaded successfully! Students can now access it.";
                if ($notified_count > 0) {
                    $success_message .= " 🔔 $notified_count student(s) notified.";
                }
            } else {
                $error_message = 'Database error: ' . $conn->error;
            }
        }
    }
}

// ─── Handle POST: Upload Lecture ───────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'upload_lecture') {
    $subject_id = (int)$_POST['subject_id'];
    $title      = trim($_POST['title']);
    $video_url  = trim($_POST['video_url'] ?? '');

    if (empty($title)) {
        $error_message = 'Lecture title is required.';
    } elseif ($subject_id <= 0) {
        $error_message = 'Please complete all steps and select a subject.';
    } else {
        // Allow lecture upload either via file explorer or external URL.
        if (isset($_FILES['lecture_file']) && $_FILES['lecture_file']['error'] === UPLOAD_ERR_OK) {
            $allowed_ext = ['mp4', 'mov', 'm4v', 'webm', 'ogg'];
            $ext = strtolower(pathinfo($_FILES['lecture_file']['name'], PATHINFO_EXTENSION));
            if (!in_array($ext, $allowed_ext, true)) {
                $error_message = 'Invalid video format. Allowed: MP4, MOV, M4V, WEBM, OGG.';
            } else {
                $upload_dir = '../uploads/lectures/';
                if (!is_dir($upload_dir)) mkdir($upload_dir, 0755, true);
                $filename = 'lec_' . $teacher_id . '_' . time() . '.' . $ext;
                $saved_path = $upload_dir . $filename;
                if (!move_uploaded_file($_FILES['lecture_file']['tmp_name'], $saved_path)) {
                    $error_message = 'Video upload failed. Check server permissions.';
                } else {
                    $video_url = $saved_path;
                }
            }
        } elseif (!empty($video_url)) {
            if (!filter_var($video_url, FILTER_VALIDATE_URL)) {
                $error_message = 'Please enter a valid video URL.';
            }
        } else {
            $error_message = 'Please provide a video URL or upload a video file.';
        }

        if (!empty($error_message)) {
            // Prevent DB write when validation/upload fails.
        } else {
        $stmt = $conn->prepare("
            INSERT INTO lectures (subject_id, title, video_url, uploaded_by, teacher_id, status)
            VALUES (?, ?, ?, 'teacher', ?, 'approved')
        ");
        $stmt->bind_param("issi", $subject_id, $title, $video_url, $teacher_id);
        if ($stmt->execute()) {
            $lec_id = $conn->insert_id;

            $log = $conn->prepare("INSERT INTO admin_activity_log (action) VALUES (?)");
            $action_txt = "Teacher ID $teacher_id uploaded lecture: '$title' (ID: $lec_id)";
            $log->bind_param("s", $action_txt);
            $log->execute();
            $log->close();

            $notif_message = "New video lecture uploaded: $title";
            $notified_count = sendNotificationsToStudents(
                $conn, $subject_id, 'lecture_new', $lec_id, $notif_message
            );

            $success_message = '🎬 Lecture uploaded successfully! Students can now watch it.';
            if ($notified_count > 0) {
                $success_message .= " 🔔 $notified_count student(s) notified.";
            }
        } else {
            $error_message = 'Database error: ' . $conn->error;
        }
        }
    }
}

// ─── Fetch branches ────────────────────────────────────────────────
$branches = $conn->query("SELECT branch_id, branch_name FROM branches ORDER BY branch_name")->fetch_all(MYSQLI_ASSOC);

// ─── Recent activity ───────────────────────────────────────────────
$recent_mat_stmt = $conn->prepare("
    SELECT m.title, m.file_type, m.material_type, m.status, m.created_at, sm.subject_name, 'material' AS kind
    FROM materials m JOIN subjects_master sm ON m.subject_id = sm.subject_id
    WHERE m.teacher_id = ? ORDER BY m.created_at DESC LIMIT 4
");
$recent_mat_stmt->bind_param("i", $teacher_id);
$recent_mat_stmt->execute();
$recent_materials = $recent_mat_stmt->get_result()->fetch_all(MYSQLI_ASSOC);

$recent_lec_stmt = $conn->prepare("
    SELECT l.title, l.video_url, l.status, l.created_at, sm.subject_name, 'lecture' AS kind
    FROM lectures l JOIN subjects_master sm ON l.subject_id = sm.subject_id
    WHERE l.teacher_id = ? ORDER BY l.created_at DESC LIMIT 4
");
$recent_lec_stmt->bind_param("i", $teacher_id);
$recent_lec_stmt->execute();
$recent_lectures = $recent_lec_stmt->get_result()->fetch_all(MYSQLI_ASSOC);

function getYoutubeId($url) {
    preg_match('/(?:youtube\.com\/(?:watch\?v=|embed\/)|youtu\.be\/)([a-zA-Z0-9_-]{11})/', $url, $m);
    return $m[1] ?? null;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Upload Content | PolyTeach</title>
<meta name="viewport" content="width=device-width, initial-scale=1">
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
<!-- CHANGE 1: Inter font (same as faculty channels) -->
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">

<style>
:root {
    --primary-gradient: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
    --primary-solid:    #667eea;
    --bg-primary:       #f8fafc;
    --card-bg:          rgba(255,255,255,0.95);
    --border-light:     rgba(255,255,255,0.2);
    --text-primary:     #1e293b;
    --text-secondary:   #64748b;
    --success:          #10b981;
    --danger:           #ef4444;
    --warning:          #f59e0b;
    --info:             #3b82f6;
    --shadow:           0 20px 25px -5px rgba(0,0,0,0.1), 0 10px 10px -5px rgba(0,0,0,0.04);
    --shadow-hover:     0 25px 50px -12px rgba(0,0,0,0.25);
}

/* CHANGE 1: Inter font everywhere */
*, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
body {
    font-family: 'Inter', sans-serif;
    background: linear-gradient(135deg, var(--bg-primary) 0%, #e2e8f0 100%);
    color: var(--text-primary);
    min-height: 100vh;
}

/* CHANGE 2: Full width - container-fluid style like faculty channels */
.page-wrap {
    padding: 2rem;
}

/* PAGE HEADER - same as faculty channels */
.page-header {
    background: var(--primary-gradient);
    color: white;
    padding: 2rem;
    border-radius: 24px;
    margin-bottom: 2rem;
    box-shadow: var(--shadow);
    position: relative;
    overflow: hidden;
}
.page-header::before {
    content: '';
    position: absolute;
    top: 0; left: 0; right: 0;
    height: 4px;
    background: linear-gradient(90deg, transparent, rgba(255,255,255,0.5), transparent);
    animation: shimmer 3s infinite;
}
@keyframes shimmer { 0%{transform:translateX(-100%)} 100%{transform:translateX(100%)} }

.back-btn {
    background: rgba(255,255,255,0.2);
    backdrop-filter: blur(10px);
    border: 1px solid rgba(255,255,255,0.3);
    color: white;
    padding: 12px 24px;
    border-radius: 50px;
    text-decoration: none;
    font-weight: 500;
    display: inline-flex;
    align-items: center;
    gap: 8px;
    transition: all 0.3s;
}
.back-btn:hover {
    background: rgba(255,255,255,0.9);
    color: var(--primary-solid);
    transform: translateY(-2px);
    box-shadow: 0 10px 20px rgba(0,0,0,0.2);
}

/* ALERTS */
.alert-custom {
    padding: 16px 22px;
    border-radius: 16px;
    font-weight: 500;
    font-size: 0.92rem;
    display: flex;
    align-items: center;
    gap: 12px;
    margin-bottom: 24px;
    animation: slideDown 0.4s ease;
}
@keyframes slideDown { from{opacity:0;transform:translateY(-12px)} to{opacity:1;transform:translateY(0)} }
.alert-success { background: rgba(16,185,129,.1); border: 2px solid rgba(16,185,129,.4); color: #065f46; }
.alert-error   { background: rgba(239,68,68,.1);  border: 2px solid rgba(239,68,68,.4);  color: #991b1b; }

/* MODE TABS */
.mode-tabs {
    display: flex;
    gap: 0;
    background: white;
    border-radius: 20px;
    padding: 6px;
    box-shadow: var(--shadow);
    margin-bottom: 1.5rem;
    border: 1px solid #e5e7eb;
}
.mode-tab {
    flex: 1;
    padding: 14px 20px;
    border-radius: 16px;
    border: none;
    background: transparent;
    font-family: 'Inter', sans-serif;
    font-weight: 700;
    font-size: 0.95rem;
    color: var(--text-secondary);
    cursor: pointer;
    transition: all 0.3s;
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 10px;
}
.mode-tab:hover { color: var(--primary-solid); }
.mode-tab.active {
    background: var(--primary-gradient);
    color: white;
    box-shadow: 0 6px 20px rgba(102,126,234,0.35);
}
.mode-tab .tab-icon {
    width: 28px; height: 28px;
    border-radius: 8px;
    background: rgba(255,255,255,0.25);
    display: flex; align-items: center; justify-content: center;
    font-size: 0.82rem;
    transition: background 0.3s;
}
.mode-tab:not(.active) .tab-icon {
    background: rgba(102,126,234,0.1);
    color: var(--primary-solid);
}

/* STEP BAR */
.step-bar {
    display: flex;
    align-items: center;
    background: white;
    border-radius: 20px;
    padding: 18px 26px;
    margin-bottom: 1.5rem;
    box-shadow: var(--shadow);
    border: 1px solid #e5e7eb;
}
.step { display: flex; align-items: center; gap: 8px; flex: 1; position: relative; }
.step:not(:last-child)::after {
    content: '';
    flex: 1; height: 2px;
    background: #e2e8f0;
    margin: 0 10px;
    transition: background 0.4s;
    min-width: 16px;
}
.step.done:not(:last-child)::after  { background: var(--success); }
.step.active:not(:last-child)::after { background: linear-gradient(90deg, var(--primary-solid), #e2e8f0); }
.step-num {
    width: 34px; height: 34px;
    border-radius: 50%;
    display: flex; align-items: center; justify-content: center;
    font-weight: 700; font-size: 0.82rem;
    border: 2px solid #e2e8f0;
    color: var(--text-secondary);
    background: white;
    transition: all 0.4s;
    flex-shrink: 0;
}
.step.done .step-num   { background: var(--success); border-color: var(--success); color: white; }
.step.active .step-num { background: var(--primary-gradient); border-color: var(--primary-solid); color: white; box-shadow: 0 4px 12px rgba(102,126,234,0.35); }
.step-label { font-size: 0.8rem; font-weight: 600; color: var(--text-secondary); white-space: nowrap; }
.step.active .step-label { color: var(--primary-solid); }
.step.done  .step-label { color: var(--success); }

/* CARD BLOCK */
.card-block {
    background: var(--card-bg);
    border-radius: 22px;
    padding: 28px 32px;
    box-shadow: var(--shadow);
    margin-bottom: 1.5rem;
    border: 1px solid rgba(255,255,255,0.7);
    transition: box-shadow 0.3s;
}
.card-block:hover { box-shadow: var(--shadow-hover); }
.card-block.locked { opacity: 0.5; pointer-events: none; }

.section-title {
    font-size: 1.05rem;
    font-weight: 700;
    color: var(--text-primary);
    margin-bottom: 18px;
    display: flex;
    align-items: center;
    gap: 10px;
    padding-bottom: 14px;
    border-bottom: 2px solid rgba(102,126,234,0.1);
}
.sec-icon {
    width: 34px; height: 34px;
    border-radius: 10px;
    background: var(--primary-gradient);
    color: white;
    display: flex; align-items: center; justify-content: center;
    font-size: 0.85rem;
    flex-shrink: 0;
}

/* SELECTOR GRID */
.selector-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(175px, 1fr)); gap: 12px; }
.selector-btn {
    padding: 13px 14px;
    border-radius: 14px;
    border: 2px solid #e5e7eb;
    background: white;
    cursor: pointer;
    font-family: 'Inter', sans-serif;
    font-weight: 600;
    font-size: 0.87rem;
    color: var(--text-primary);
    text-align: left;
    transition: all 0.22s;
    display: flex;
    align-items: center;
    gap: 10px;
}
.selector-btn:hover {
    border-color: var(--primary-solid);
    background: rgba(102,126,234,0.04);
    transform: translateY(-2px);
    box-shadow: 0 8px 20px rgba(102,126,234,0.12);
}
.selector-btn.selected {
    border-color: var(--primary-solid);
    background: linear-gradient(135deg, rgba(102,126,234,0.1), rgba(118,75,162,0.07));
    color: var(--primary-solid);
    box-shadow: 0 6px 18px rgba(102,126,234,0.18);
}
.selector-btn .btn-ico {
    width: 30px; height: 30px;
    border-radius: 8px;
    background: var(--primary-gradient);
    color: white;
    display: flex; align-items: center; justify-content: center;
    font-size: 0.82rem;
    flex-shrink: 0;
    transition: transform 0.3s;
}
.selector-btn.selected .btn-ico { transform: scale(1.15); }
.btn-lbl { line-height: 1.3; }
.btn-sub { font-size: 0.73rem; font-weight: 400; color: var(--text-secondary); }
.selector-btn.selected .btn-sub { color: #764ba2; }

/* LOADING DOTS */
.loading-dots { padding: 18px 0; }
.loading-dots span {
    display: inline-block; width: 8px; height: 8px;
    border-radius: 50%; background: var(--primary-solid);
    margin: 0 3px; animation: bounce 1.2s infinite;
}
.loading-dots span:nth-child(2) { animation-delay: 0.2s; }
.loading-dots span:nth-child(3) { animation-delay: 0.4s; }
@keyframes bounce { 0%,100%{transform:translateY(0);opacity:.5} 50%{transform:translateY(-6px);opacity:1} }

/* CHIPS */
.chip-row { display: flex; gap: 8px; flex-wrap: wrap; margin-bottom: 20px; }
.chip {
    display: inline-flex; align-items: center; gap: 5px;
    padding: 5px 13px;
    border-radius: 50px;
    background: rgba(102,126,234,0.1);
    border: 1px solid rgba(102,126,234,0.2);
    font-size: 0.8rem; font-weight: 600; color: var(--primary-solid);
}

/* FORM CONTROLS */
.form-grp { margin-bottom: 18px; }
.form-lbl {
    display: block;
    font-weight: 600;
    font-size: 0.88rem;
    color: var(--text-primary);
    margin-bottom: 7px;
}
.form-lbl .req { color: var(--danger); }
.form-inp {
    width: 100%;
    padding: 12px 16px;
    border: 2px solid #e5e7eb;
    border-radius: 12px;
    font-family: 'Inter', sans-serif;
    font-size: 0.93rem;
    color: var(--text-primary);
    background: #fafbff;
    transition: all 0.28s;
    outline: none;
}
.form-inp:focus {
    border-color: var(--primary-solid);
    box-shadow: 0 0 0 4px rgba(102,126,234,0.1);
    background: white;
}
.form-inp::placeholder { color: #b0bcc8; }
textarea.form-inp { resize: vertical; min-height: 90px; }

/* CONTENT TYPE TABS */
.type-tabs { display: flex; gap: 8px; flex-wrap: wrap; margin-bottom: 18px; }
.type-tab {
    padding: 9px 18px;
    border-radius: 50px;
    border: 2px solid #e5e7eb;
    background: white;
    cursor: pointer;
    font-family: 'Inter', sans-serif;
    font-weight: 600;
    font-size: 0.83rem;
    color: var(--text-secondary);
    transition: all 0.22s;
    display: flex; align-items: center; gap: 7px;
}
.type-tab:hover { border-color: var(--primary-solid); color: var(--primary-solid); }
.type-tab.active {
    background: var(--primary-gradient);
    color: white;
    border-color: transparent;
    box-shadow: 0 4px 14px rgba(102,126,234,0.28);
}

/* MATERIAL CATEGORY TABS (Notes / Sample Paper) */
.mat-cat-tabs { display: flex; gap: 8px; flex-wrap: wrap; margin-bottom: 18px; }
.mat-cat-tab {
    padding: 9px 18px;
    border-radius: 50px;
    border: 2px solid #e5e7eb;
    background: white;
    cursor: pointer;
    font-family: 'Inter', sans-serif;
    font-weight: 600;
    font-size: 0.83rem;
    color: var(--text-secondary);
    transition: all 0.22s;
    display: flex; align-items: center; gap: 7px;
}
.mat-cat-tab:hover { border-color: var(--primary-solid); color: var(--primary-solid); }
.mat-cat-tab.active {
    background: var(--primary-gradient);
    color: white;
    border-color: transparent;
    box-shadow: 0 4px 14px rgba(102,126,234,0.28);
}

/* DROP ZONE */
.drop-zone {
    border: 2.5px dashed #c5cfea;
    border-radius: 18px;
    padding: 36px 20px;
    text-align: center;
    cursor: pointer;
    transition: all 0.28s;
    background: #f9faff;
    position: relative;
}
.drop-zone:hover, .drop-zone.drag-over {
    border-color: var(--primary-solid);
    background: rgba(102,126,234,0.03);
}
.drop-zone input[type="file"] {
    position: absolute; inset: 0; opacity: 0;
    cursor: pointer; width: 100%; height: 100%;
}
.drop-ico {
    font-size: 2.4rem;
    margin-bottom: 10px;
    background: var(--primary-gradient);
    -webkit-background-clip: text;
    -webkit-text-fill-color: transparent;
    background-clip: text;
}
.drop-txt { font-weight: 700; font-size: 0.97rem; color: var(--text-primary); margin-bottom: 4px; }
.drop-hint-txt { font-size: 0.8rem; color: var(--text-secondary); }
.file-chosen { margin-top: 10px; font-size: 0.83rem; font-weight: 600; color: var(--success); display: none; }

/* URL INPUT */
.url-wrap { position: relative; }
.url-wrap .form-inp { padding-right: 120px; }
.preview-btn {
    position: absolute; right: 7px; top: 50%; transform: translateY(-50%);
    padding: 7px 15px;
    border-radius: 9px;
    border: none;
    cursor: pointer;
    font-family: 'Inter', sans-serif;
    font-weight: 700;
    font-size: 0.78rem;
    background: var(--primary-gradient);
    color: white;
    transition: all 0.22s;
    white-space: nowrap;
}
.preview-btn:hover { opacity: 0.88; transform: translateY(-50%) scale(1.04); }

/* PLATFORM BADGES */
.platform-hints { display: flex; gap: 7px; flex-wrap: wrap; margin-top: 8px; }
.pb {
    display: inline-flex; align-items: center; gap: 5px;
    padding: 4px 11px;
    border-radius: 50px;
    font-size: 0.76rem; font-weight: 700;
    cursor: pointer;
    border: 1.5px solid transparent;
    transition: all 0.22s;
    font-family: 'Inter', sans-serif;
}
.pb-yt  { background: rgba(255,61,61,.09);  color: #cc0000; border-color: rgba(255,61,61,.25); }
.pb-gd  { background: rgba(52,168,83,.09);  color: #1a7a3a; border-color: rgba(52,168,83,.25); }
.pb-vm  { background: rgba(26,183,234,.09); color: #0a7fa0; border-color: rgba(26,183,234,.25); }
.pb:hover { transform: translateY(-2px); filter: brightness(1.08); }

/* VIDEO PREVIEW */
.yt-preview-wrap {
    margin-top: 16px;
    border-radius: 16px;
    overflow: hidden;
    box-shadow: 0 12px 32px rgba(0,0,0,.16);
    display: none;
    background: #000;
}
.yt-preview-wrap.show { display: block; animation: fadeUp 0.38s ease; }
@keyframes fadeUp { from{opacity:0;transform:translateY(8px)} to{opacity:1;transform:translateY(0)} }
.yt-preview-wrap iframe { width: 100%; height: 320px; border: none; display: block; }
.preview-bar {
    position: absolute; bottom: 0; left: 0; right: 0;
    padding: 12px 16px;
    background: linear-gradient(0deg, rgba(0,0,0,.8), transparent);
    color: white; font-size: 0.8rem; font-weight: 500;
}
.yt-preview-wrap { position: relative; }

.link-card {
    display: none;
    margin-top: 16px;
    padding: 18px 20px;
    background: linear-gradient(135deg, rgba(102,126,234,.07), rgba(118,75,162,.04));
    border: 2px solid rgba(102,126,234,.18);
    border-radius: 14px;
}
.link-card.show { display: flex; gap: 14px; align-items: center; animation: fadeUp 0.38s ease; }
.link-ico { width: 48px; height: 48px; border-radius: 12px; background: var(--primary-gradient); color: white; display: flex; align-items: center; justify-content: center; font-size: 1.2rem; flex-shrink: 0; }
.link-url { font-size: 0.82rem; color: var(--text-secondary); word-break: break-all; margin-top: 3px; }

/* SUBMIT BUTTON */
.submit-btn {
    background: var(--primary-gradient);
    color: white; border: none;
    padding: 14px 36px;
    border-radius: 50px;
    font-family: 'Inter', sans-serif;
    font-weight: 700; font-size: 0.97rem;
    cursor: pointer;
    transition: all 0.28s;
    display: inline-flex;
    align-items: center;
    gap: 10px;
    box-shadow: 0 6px 20px rgba(102,126,234,.32);
}
.submit-btn:hover { transform: translateY(-3px); box-shadow: 0 14px 32px rgba(102,126,234,.42); }
.submit-btn:disabled { opacity: 0.45; cursor: not-allowed; transform: none; box-shadow: none; }

/* RECENT TABLE */
.recent-tbl { width: 100%; border-collapse: collapse; }
.recent-tbl th {
    padding: 10px 14px;
    text-align: left;
    font-size: 0.76rem;
    font-weight: 700;
    color: var(--text-secondary);
    text-transform: uppercase;
    letter-spacing: .05em;
    border-bottom: 2px solid #f1f5f9;
}
.recent-tbl td {
    padding: 13px 14px;
    font-size: 0.86rem;
    border-bottom: 1px solid #f8fafc;
}
.recent-tbl tbody tr:hover td { background: rgba(102,126,234,.03); }
.type-icon-sm {
    width: 28px; height: 28px; border-radius: 8px;
    display: inline-flex; align-items: center; justify-content: center;
    font-size: 0.76rem; color: white;
}
.t-pdf   { background: var(--danger); }
.t-ppt   { background: var(--warning); }
.t-link  { background: var(--info); }
.t-video { background: var(--success); }
.live-pill {
    display: inline-block; padding: 3px 11px;
    border-radius: 50px; font-size: .72rem; font-weight: 700;
    background: rgba(16,185,129,.12); color: #065f46;
}
.paper-pill {
    display: inline-block; padding: 3px 11px;
    border-radius: 50px; font-size: .72rem; font-weight: 700;
    background: rgba(102,126,234,0.12); color: var(--primary-solid);
}
.yt-thumb { width: 52px; height: 34px; border-radius: 7px; object-fit: cover; }
.yt-placeholder { width: 52px; height: 34px; border-radius: 7px; background: #ff3d3d; display: inline-flex; align-items: center; justify-content: center; color: white; font-size: 0.85rem; }

/* DIVIDER */
.section-divider { display: flex; align-items: center; gap: 14px; margin: 8px 0 22px; }
.section-divider span { font-size: 0.8rem; font-weight: 700; color: var(--text-secondary); white-space: nowrap; text-transform: uppercase; letter-spacing: .06em; }
.section-divider::before, .section-divider::after { content: ''; flex: 1; height: 1px; background: #e5e7eb; }

/* ── RESPONSIVE ── */
@media(max-width:768px) {
    .page-wrap { padding: 1rem; }

    /* Header */
    .page-header { padding: 1.25rem; }
    .page-header h1 { font-size: 1.3rem; }
    .page-header .row > div:last-child { text-align: left !important; }

    /* Mode tabs */
    .mode-tab { padding: 11px 12px; font-size: 0.85rem; gap: 7px; }
    .mode-tab .tab-label { display: none; }
    .mode-tab .tab-icon { width: 24px; height: 24px; }

    /* Step bar */
    .step-bar { padding: 14px 16px; }
    .step-label { display: none; }
    .step-num { width: 30px; height: 30px; font-size: 0.78rem; }

    /* Cards */
    .card-block { padding: 18px 16px; }
    .section-title { font-size: 0.95rem; }

    /* Selector grid */
    .selector-grid { grid-template-columns: 1fr 1fr; gap: 10px; }

    /* Type/Category tabs — wrap nicely */
    .type-tabs, .mat-cat-tabs { gap: 6px; }
    .type-tab, .mat-cat-tab { padding: 8px 13px; font-size: 0.79rem; }

    /* URL preview button — move below input on small screens */
    .url-wrap .form-inp { padding-right: 16px; padding-bottom: 52px; }
    .preview-btn {
        top: auto; bottom: 8px;
        right: 8px;
        transform: none;
    }
    .preview-btn:hover { transform: scale(1.04); }

    /* YouTube iframe */
    .yt-preview-wrap iframe { height: 210px; }

    /* Submit row */
    .submit-btn { width: 100%; justify-content: center; }

    /* Recent table — hide less important cols */
    .recent-tbl .hide-mobile { display: none; }

    /* Chips */
    .chip { font-size: 0.73rem; padding: 4px 10px; }

    /* Alert */
    .alert-custom { font-size: 0.85rem; padding: 13px 16px; }
}

@media(max-width:480px) {
    .page-wrap { padding: 0.75rem; }

    /* Selector grid - single column */
    .selector-grid { grid-template-columns: 1fr; }

    /* Step bar - tighter */
    .step-bar { padding: 12px 12px; gap: 0; }
    .step:not(:last-child)::after { margin: 0 5px; min-width: 8px; }

    /* Mode tabs — icon only */
    .mode-tab { padding: 10px 8px; }

    /* Back button text — shorter */
    .back-btn span { display: none; }

    /* Type tabs full width */
    .type-tabs, .mat-cat-tabs { flex-direction: column; }
    .type-tab, .mat-cat-tab { width: 100%; justify-content: center; }

    /* Cards */
    .card-block { padding: 15px 13px; border-radius: 16px; }

    /* Drop zone less padding */
    .drop-zone { padding: 24px 16px; }

    /* Link card stack */
    .link-card.show { flex-direction: column; align-items: flex-start; }

    /* Submit */
    .submit-btn { padding: 13px 20px; font-size: 0.88rem; }
}
</style>
</head>
<body>

<div class="page-wrap">

    <!-- PAGE HEADER -->
    <div class="page-header">
        <div class="row align-items-center">
            <div class="col-md-8 col-12">
                <h1 class="h3 mb-2 fw-bold"><i class="fas fa-cloud-arrow-up me-3"></i>Upload Content</h1>
                <p class="mb-0 opacity-90 fs-6">Upload study materials or video lectures — select branch, semester &amp; subject first.</p>
            </div>
            <div class="col-md-4 col-12 text-md-end mt-3 mt-md-0">
                <a href="teacher_dashboard.php" class="back-btn"><i class="fas fa-arrow-left"></i> Dashboard</a>
            </div>
        </div>
    </div>

    <!-- ALERTS -->
    <?php if ($success_message): ?>
    <div class="alert-custom alert-success">
        <i class="fa-solid fa-circle-check fa-lg"></i>
        <?= htmlspecialchars($success_message) ?>
    </div>
    <?php endif; ?>
    <?php if ($error_message): ?>
    <div class="alert-custom alert-error">
        <i class="fa-solid fa-circle-exclamation fa-lg"></i>
        <?= htmlspecialchars($error_message) ?>
    </div>
    <?php endif; ?>

    <!-- MODE TABS -->
    <div class="mode-tabs">
        <button class="mode-tab active" id="tab-material" onclick="switchMode('material')">
            <div class="tab-icon"><i class="fa-solid fa-folder-open"></i></div>
            <span class="tab-label">Study Material</span>
        </button>
        <button class="mode-tab" id="tab-lecture" onclick="switchMode('lecture')">
            <div class="tab-icon"><i class="fa-solid fa-video"></i></div>
            <span class="tab-label">Video Lecture</span>
        </button>
    </div>

    <!-- STEP BAR -->
    <div class="step-bar">
        <div class="step active" id="step1-indicator">
            <div class="step-num" id="step1-num">1</div>
            <span class="step-label">Branch</span>
        </div>
        <div class="step locked" id="step2-indicator">
            <div class="step-num" id="step2-num">2</div>
            <span class="step-label">Semester</span>
        </div>
        <div class="step locked" id="step3-indicator">
            <div class="step-num" id="step3-num">3</div>
            <span class="step-label">Subject</span>
        </div>
        <div class="step locked" id="step4-indicator">
            <div class="step-num" id="step4-num">4</div>
            <span class="step-label">Details</span>
        </div>
    </div>

    <!-- STEP 1: Branch -->
    <div class="card-block" id="step1-card">
        <div class="section-title">
            <div class="sec-icon"><i class="fa-solid fa-building"></i></div>
            Select Branch
        </div>
        <div class="selector-grid">
            <?php foreach ($branches as $b): ?>
            <button type="button" class="selector-btn branch-btn"
                    data-id="<?= $b['branch_id'] ?>"
                    data-name="<?= htmlspecialchars($b['branch_name']) ?>">
                <div class="btn-ico"><i class="fa-solid fa-code-branch"></i></div>
                <div class="btn-lbl"><?= htmlspecialchars($b['branch_name']) ?></div>
            </button>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- STEP 2: Semester -->
    <div class="card-block locked" id="step2-card">
        <div class="section-title">
            <div class="sec-icon"><i class="fa-solid fa-calendar-days"></i></div>
            Select Semester
        </div>
        <div class="loading-dots" id="sem-loading" style="display:none;"><span></span><span></span><span></span></div>
        <div class="selector-grid" id="semester-grid"></div>
    </div>

    <!-- STEP 3: Subject -->
    <div class="card-block locked" id="step3-card">
        <div class="section-title">
            <div class="sec-icon"><i class="fa-solid fa-book"></i></div>
            Select Subject
        </div>
        <div class="loading-dots" id="subj-loading" style="display:none;"><span></span><span></span><span></span></div>
        <div class="selector-grid" id="subject-grid"></div>
    </div>

    <!-- STEP 4A: MATERIAL UPLOAD FORM -->
    <div class="card-block locked" id="step4-material" style="display:block;">
        <div class="section-title">
            <div class="sec-icon"><i class="fa-solid fa-upload"></i></div>
            Material Details
        </div>
        <div class="chip-row" id="chips-material"></div>
        <form method="POST" enctype="multipart/form-data" id="material-form">
            <input type="hidden" name="action" value="upload_material">
            <input type="hidden" name="subject_id" id="mat-subject-id">
            <input type="hidden" name="material_type" id="mat-material-type" value="notes">

            <!-- CHANGE 3: Material Category (Notes / Sample Paper) -->
            <div class="form-grp">
                <label class="form-lbl">Material Category <span class="req">*</span></label>
                <div class="mat-cat-tabs">
                    <button type="button" class="mat-cat-tab active" data-cat="notes">
                        <i class="fa-solid fa-file-alt"></i> Notes
                    </button>
                    <button type="button" class="mat-cat-tab" data-cat="sample_paper">
                        <i class="fa-solid fa-scroll"></i> Sample Paper
                    </button>
                </div>
            </div>

            <div class="form-grp">
                <label class="form-lbl">Title <span class="req">*</span></label>
                <input type="text" name="title" class="form-inp"
                       placeholder="e.g. Unit 2 – Data Structures Notes" required
                       value="<?= isset($_POST['title']) && $_POST['action']==='upload_material' ? htmlspecialchars($_POST['title']) : '' ?>">
            </div>

            <div class="form-grp">
                <label class="form-lbl">Description <span style="font-weight:400;color:var(--text-secondary);">(optional)</span></label>
                <textarea name="description" class="form-inp"
                          placeholder="Brief description of this material..."><?= isset($_POST['description']) && $_POST['action']==='upload_material' ? htmlspecialchars($_POST['description']) : '' ?></textarea>
            </div>

            <div class="form-grp">
                <label class="form-lbl">Content Type <span class="req">*</span></label>
                <div class="type-tabs">
                    <button type="button" class="type-tab active" data-type="pdf">
                        <i class="fa-solid fa-file-pdf"></i> PDF
                    </button>
                    <button type="button" class="type-tab" data-type="ppt">
                        <i class="fa-solid fa-file-powerpoint"></i> PPT / PPTX
                    </button>
                    <button type="button" class="type-tab" data-type="link">
                        <i class="fa-solid fa-link"></i> Link / URL
                    </button>
                    <button type="button" class="type-tab" data-type="video">
                        <i class="fa-solid fa-play-circle"></i> Video URL
                    </button>
                </div>
                <input type="hidden" name="file_type" id="mat-file-type" value="pdf">
            </div>

            <!-- Drop zone -->
            <div id="mat-file-zone" class="form-grp">
                <div class="drop-zone" id="drop-zone">
                    <input type="file" name="file" id="mat-file-input" accept=".pdf">
                    <div class="drop-ico"><i class="fa-solid fa-cloud-arrow-up"></i></div>
                    <div class="drop-txt">Drag &amp; drop your file here</div>
                    <div class="drop-hint-txt" id="drop-hint">Accepts: PDF files (max 20 MB)</div>
                    <div class="file-chosen" id="file-name-display">
                        <i class="fa-solid fa-check-circle"></i>
                        <span id="file-name-text"></span>
                    </div>
                </div>
            </div>

            <!-- URL zone -->
            <div id="mat-url-zone" class="form-grp" style="display:none;">
                <label class="form-lbl" id="mat-url-label">URL / Link <span class="req">*</span></label>
                <input type="url" name="url" id="mat-url-input" class="form-inp"
                       placeholder="https://drive.google.com/...">
                <p style="margin-top:7px;font-size:0.8rem;color:var(--text-secondary);">
                    <i class="fa-solid fa-info-circle"></i>
                    <span id="mat-url-hint">Paste a Google Drive, GitHub, or any public URL</span>
                </p>
            </div>

            <div style="display:flex;justify-content:space-between;align-items:center;padding-top:10px;border-top:1px solid #f1f5f9;flex-wrap:wrap;gap:12px;">
                <p style="font-size:0.78rem;color:var(--text-secondary);margin:0;">
                    <i class="fa-solid fa-bolt"></i>
                    Content goes live immediately &amp; subscribed students get notified.
                </p>
                <button type="submit" class="submit-btn" id="mat-submit-btn" disabled>
                    <i class="fa-solid fa-cloud-arrow-up"></i> Upload Material
                </button>
            </div>
        </form>
    </div>

    <!-- STEP 4B: LECTURE UPLOAD FORM -->
    <div class="card-block locked" id="step4-lecture" style="display:none;">
        <div class="section-title">
            <div class="sec-icon" style="background:linear-gradient(135deg,#f093fb,#f5576c);"><i class="fa-solid fa-video"></i></div>
            Lecture Details
        </div>
        <div class="chip-row" id="chips-lecture"></div>
        <form method="POST" id="lecture-form" enctype="multipart/form-data">
            <input type="hidden" name="action" value="upload_lecture">
            <input type="hidden" name="subject_id" id="lec-subject-id">

            <div class="form-grp">
                <label class="form-lbl">Lecture Title <span class="req">*</span></label>
                <input type="text" name="title" class="form-inp"
                       placeholder="e.g. Unit 3 – Linked Lists Introduction" required
                       value="<?= isset($_POST['title']) && $_POST['action']==='upload_lecture' ? htmlspecialchars($_POST['title']) : '' ?>">
            </div>

            <div class="form-grp">
                <div class="type-tabs" style="margin-bottom:14px;">
                    <button type="button" class="type-tab active" id="lec-type-url" data-lec-type="url">
                        <i class="fa-solid fa-link"></i> Video URL
                    </button>
                    <button type="button" class="type-tab" id="lec-type-file" data-lec-type="file">
                        <i class="fa-solid fa-folder-open"></i> Upload File
                    </button>
                </div>
            </div>

            <div class="form-grp" id="lec-url-zone">
                <label class="form-lbl">Video URL <span class="req">*</span></label>
                <div class="url-wrap">
                    <input type="url" name="video_url" id="lec-url-input" class="form-inp"
                           placeholder="https://youtube.com/watch?v=..."
                           value="<?= isset($_POST['video_url']) && $_POST['action']==='upload_lecture' ? htmlspecialchars($_POST['video_url']) : '' ?>"
                           required>
                    <button type="button" class="preview-btn" onclick="previewVideo()">
                        <i class="fa-solid fa-eye"></i> Preview
                    </button>
                </div>
                <div class="platform-hints">
                    <span class="pb pb-yt" onclick="setPH('yt')"><i class="fa-brands fa-youtube"></i> YouTube</span>
                    <span class="pb pb-gd" onclick="setPH('gd')"><i class="fa-brands fa-google-drive"></i> Google Drive</span>
                    <span class="pb pb-vm" onclick="setPH('vm')"><i class="fa-brands fa-vimeo"></i> Vimeo</span>
                </div>
            </div>

            <div class="form-grp" id="lec-file-zone" style="display:none;">
                <label class="form-lbl">Upload Video File <span class="req">*</span></label>
                <label class="drop-zone" id="lec-drop-zone">
                    <input type="file" name="lecture_file" id="lec-file-input" accept="video/mp4,video/webm,video/ogg,video/quicktime,.m4v">
                    <div class="drop-ico"><i class="fa-solid fa-file-video"></i></div>
                    <div class="drop-txt">Click to choose video from file explorer</div>
                    <div class="drop-hint-txt">Allowed: MP4, MOV, M4V, WEBM, OGG</div>
                    <div class="file-chosen" id="lec-file-name-display">
                        <i class="fa-solid fa-circle-check"></i>
                        <span id="lec-file-name-text"></span>
                    </div>
                </label>
            </div>

            <div class="yt-preview-wrap" id="yt-preview-wrap">
                <iframe id="yt-iframe" src="" allowfullscreen allow="autoplay; encrypted-media"></iframe>
                <div class="preview-bar">
                    <i class="fa-brands fa-youtube" style="color:#ff4444;margin-right:6px;"></i>
                    Preview — students will watch this directly in the portal
                </div>
            </div>

            <div class="link-card" id="link-card">
                <div class="link-ico"><i class="fa-solid fa-link"></i></div>
                <div>
                    <div style="font-weight:700;font-size:0.93rem;">External Video Link</div>
                    <div class="link-url" id="link-url-text"></div>
                    <div style="margin-top:6px;font-size:0.8rem;color:var(--text-secondary);">
                        <i class="fa-solid fa-info-circle"></i> Students will be redirected to this URL
                    </div>
                </div>
            </div>

            <div style="display:flex;justify-content:space-between;align-items:center;padding-top:14px;border-top:1px solid #f1f5f9;flex-wrap:wrap;gap:12px;margin-top:6px;">
                <p style="font-size:0.78rem;color:var(--text-secondary);margin:0;">
                    <i class="fa-solid fa-bolt"></i>
                    Content goes live immediately &amp; subscribed students get notified.
                </p>
                <button type="submit" class="submit-btn" id="lec-submit-btn" disabled
                        style="background:linear-gradient(135deg,#f093fb,#f5576c);box-shadow:0 6px 20px rgba(240,147,251,0.32);">
                    <i class="fa-solid fa-circle-play"></i> Upload Lecture
                </button>
            </div>
        </form>
    </div>

    <!-- RECENT ACTIVITY -->
    <?php if (!empty($recent_materials) || !empty($recent_lectures)): ?>
    <div class="card-block" style="margin-top:8px;">
        <div class="section-title">
            <div class="sec-icon"><i class="fa-solid fa-clock-rotate-left"></i></div>
            Recent Uploads
        </div>

        <?php if (!empty($recent_materials)): ?>
        <div class="section-divider"><span>Study Materials</span></div>
        <div style="overflow-x:auto;">
            <table class="recent-tbl">
                <thead>
                    <tr>
                        <th>Type</th><th>Title</th><th class="hide-mobile">Subject</th><th class="hide-mobile">Category</th><th>Status</th><th class="hide-mobile">Date</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($recent_materials as $u):
                        $icons = ['pdf'=>'fa-file-pdf','ppt'=>'fa-file-powerpoint','link'=>'fa-link','video'=>'fa-play'];
                        $tcls  = ['pdf'=>'t-pdf','ppt'=>'t-ppt','link'=>'t-link','video'=>'t-video'];
                        $isSamplePaper = isset($u['material_type']) && $u['material_type'] === 'sample_paper';
                    ?>
                    <tr>
                        <td>
                            <span class="type-icon-sm <?= $tcls[$u['file_type']] ?? 't-link' ?>">
                                <i class="fa-solid <?= $icons[$u['file_type']] ?? 'fa-file' ?>"></i>
                            </span>
                        </td>
                        <td style="font-weight:600;"><?= htmlspecialchars($u['title']) ?></td>
                        <td class="hide-mobile" style="color:var(--text-secondary);font-size:0.82rem;"><?= htmlspecialchars($u['subject_name']) ?></td>
                        <td class="hide-mobile">
                            <?php if ($isSamplePaper): ?>
                                <span class="paper-pill"><i class="fa-solid fa-scroll"></i> Sample Paper</span>
                            <?php else: ?>
                                <span style="font-size:0.78rem;color:var(--text-secondary);font-weight:600;">Notes</span>
                            <?php endif; ?>
                        </td>
                        <td><span class="live-pill">✓ Live</span></td>
                        <td class="hide-mobile" style="color:var(--text-secondary);font-size:0.8rem;"><?= date('d M Y', strtotime($u['created_at'])) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>

        <?php if (!empty($recent_lectures)): ?>
        <div class="section-divider" style="margin-top:20px;"><span>Video Lectures</span></div>
        <div style="overflow-x:auto;">
            <table class="recent-tbl">
                <thead>
                    <tr>
                        <th>Thumb</th><th>Title</th><th class="hide-mobile">Subject</th><th>Status</th><th class="hide-mobile">Date</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($recent_lectures as $lec):
                        $ytId = getYoutubeId($lec['video_url']);
                    ?>
                    <tr>
                        <td>
                            <?php if ($ytId): ?>
                                <img class="yt-thumb" src="https://img.youtube.com/vi/<?= $ytId ?>/mqdefault.jpg" alt="thumb" loading="lazy">
                            <?php else: ?>
                                <div class="yt-placeholder"><i class="fa-solid fa-play"></i></div>
                            <?php endif; ?>
                        </td>
                        <td style="font-weight:600;"><?= htmlspecialchars($lec['title']) ?></td>
                        <td class="hide-mobile" style="color:var(--text-secondary);font-size:0.82rem;"><?= htmlspecialchars($lec['subject_name']) ?></td>
                        <td><span class="live-pill">✓ Live</span></td>
                        <td class="hide-mobile" style="color:var(--text-secondary);font-size:0.8rem;"><?= date('d M Y', strtotime($lec['created_at'])) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>

        <div style="margin-top:16px;text-align:right;">
            <a href="my_content.php" style="color:var(--primary-solid);font-weight:700;font-size:0.86rem;text-decoration:none;">
                View all content <i class="fa-solid fa-arrow-right"></i>
            </a>
        </div>
    </div>
    <?php endif; ?>

</div><!-- /page-wrap -->

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
// ── State ──────────────────────────────────────────────
let state = { branch_id: null, branch_name: '', semester: null, subject_id: null, subject_name: '' };
let currentMode = 'material';

// ── Mode switch ────────────────────────────────────────
function switchMode(mode) {
    currentMode = mode;
    document.getElementById('tab-material').classList.toggle('active', mode === 'material');
    document.getElementById('tab-lecture').classList.toggle('active', mode === 'lecture');
    document.getElementById('step4-material').style.display = (mode === 'material') ? 'block' : 'none';
    document.getElementById('step4-lecture').style.display  = (mode === 'lecture')  ? 'block' : 'none';
    if (state.subject_id) unlockStep4();
}

// ── Step helpers ───────────────────────────────────────
function markDone(n) {
    const ind = document.getElementById('step'+n+'-indicator');
    ind.classList.remove('locked','active'); ind.classList.add('done');
    document.getElementById('step'+n+'-num').innerHTML = '<i class="fa-solid fa-check" style="font-size:.76rem;"></i>';
}
function markActive(n) {
    const ind  = document.getElementById('step'+n+'-indicator');
    const card = document.getElementById('step'+n+'-card');
    ind.classList.remove('locked','done'); ind.classList.add('active');
    document.getElementById('step'+n+'-num').textContent = n;
    if (card) { card.classList.remove('locked'); setTimeout(()=>card.scrollIntoView({behavior:'smooth',block:'start'}),80); }
}
function lockStep(n) {
    const card = document.getElementById('step'+n+'-card');
    if (card) card.classList.add('locked');
    const ind = document.getElementById('step'+n+'-indicator');
    ind.classList.remove('active','done'); ind.classList.add('locked');
    document.getElementById('step'+n+'-num').textContent = n;
}
function activateStep4() {
    const ind = document.getElementById('step4-indicator');
    ind.classList.remove('locked','done'); ind.classList.add('active');
    document.getElementById('step4-num').textContent = '4';
    unlockStep4();
    setTimeout(()=>{
        const active = currentMode === 'material' ? 'step4-material' : 'step4-lecture';
        document.getElementById(active).scrollIntoView({behavior:'smooth',block:'start'});
    }, 80);
}
function unlockStep4() {
    const matCard = document.getElementById('step4-material');
    const lecCard = document.getElementById('step4-lecture');
    if (currentMode === 'material') {
        matCard.classList.remove('locked');
        lecCard.classList.add('locked');
    } else {
        lecCard.classList.remove('locked');
        matCard.classList.add('locked');
    }
}
function lockStep4() {
    document.getElementById('step4-material').classList.add('locked');
    document.getElementById('step4-lecture').classList.add('locked');
    const ind = document.getElementById('step4-indicator');
    ind.classList.remove('active','done'); ind.classList.add('locked');
    document.getElementById('step4-num').textContent = '4';
}

// ── Branch ─────────────────────────────────────────────
document.querySelectorAll('.branch-btn').forEach(btn => {
    btn.addEventListener('click', function() {
        document.querySelectorAll('.branch-btn').forEach(b=>b.classList.remove('selected'));
        this.classList.add('selected');
        state.branch_id = this.dataset.id; state.branch_name = this.dataset.name;
        state.semester = null; state.subject_id = null;
        markDone(1); markActive(2); lockStep(3); lockStep4();
        loadSemesters(state.branch_id);
    });
});

async function loadSemesters(branch_id) {
    const grid = document.getElementById('semester-grid');
    const load = document.getElementById('sem-loading');
    grid.innerHTML=''; load.style.display='block';
    const data = await (await fetch(`?ajax=semesters&branch_id=${branch_id}`)).json();
    load.style.display='none';
    data.forEach(row => {
        const btn = document.createElement('button');
        btn.type='button'; btn.className='selector-btn sem-btn'; btn.dataset.sem=row.semester;
        btn.innerHTML=`<div class="btn-ico"><i class="fa-solid fa-layer-group"></i></div>
                       <div class="btn-lbl">Semester ${row.semester}<div class="btn-sub">Select semester</div></div>`;
        btn.addEventListener('click', function() {
            document.querySelectorAll('.sem-btn').forEach(b=>b.classList.remove('selected'));
            this.classList.add('selected');
            state.semester = this.dataset.sem; state.subject_id=null;
            markDone(2); markActive(3); lockStep4();
            loadSubjects(state.branch_id, state.semester);
        });
        grid.appendChild(btn);
    });
}

async function loadSubjects(branch_id, semester) {
    const grid = document.getElementById('subject-grid');
    const load = document.getElementById('subj-loading');
    grid.innerHTML=''; load.style.display='block';
    const data = await (await fetch(`?ajax=subjects&branch_id=${branch_id}&semester=${semester}`)).json();
    load.style.display='none';
    data.forEach(row => {
        const btn = document.createElement('button');
        btn.type='button'; btn.className='selector-btn subj-btn';
        btn.dataset.id=row.subject_id; btn.dataset.name=row.subject_name; btn.dataset.code=row.subject_code;
        btn.innerHTML=`<div class="btn-ico"><i class="fa-solid fa-book-open"></i></div>
                       <div class="btn-lbl">${esc(row.subject_name)}<div class="btn-sub">${esc(row.subject_code)}</div></div>`;
        btn.addEventListener('click', function() {
            document.querySelectorAll('.subj-btn').forEach(b=>b.classList.remove('selected'));
            this.classList.add('selected');
            state.subject_id=this.dataset.id; state.subject_name=this.dataset.name;
            document.getElementById('mat-subject-id').value = state.subject_id;
            document.getElementById('lec-subject-id').value = state.subject_id;
            markDone(3); activateStep4();
            updateChips();
            document.getElementById('mat-submit-btn').removeAttribute('disabled');
            document.getElementById('lec-submit-btn').removeAttribute('disabled');
        });
        grid.appendChild(btn);
    });
}

function updateChips() {
    const html = `
        <div class="chip"><i class="fa-solid fa-building"></i>${esc(state.branch_name)}</div>
        <div class="chip"><i class="fa-solid fa-layer-group"></i>Semester ${state.semester}</div>
        <div class="chip"><i class="fa-solid fa-book"></i>${esc(state.subject_name)}</div>`;
    document.getElementById('chips-material').innerHTML = html;
    document.getElementById('chips-lecture').innerHTML  = html;
}

// ── Material Category (Notes / Sample Paper) ───────────
document.querySelectorAll('.mat-cat-tab').forEach(tab => {
    tab.addEventListener('click', function() {
        document.querySelectorAll('.mat-cat-tab').forEach(t=>t.classList.remove('active'));
        this.classList.add('active');
        document.getElementById('mat-material-type').value = this.dataset.cat;
        // Update submit button label
        const btn = document.getElementById('mat-submit-btn');
        if (this.dataset.cat === 'sample_paper') {
            btn.innerHTML = '<i class="fa-solid fa-scroll"></i> Upload Sample Paper';
        } else {
            btn.innerHTML = '<i class="fa-solid fa-cloud-arrow-up"></i> Upload Material';
        }
    });
});

// ── Material: Content type tabs ────────────────────────
const fileZone   = document.getElementById('mat-file-zone');
const urlZone    = document.getElementById('mat-url-zone');
const matUrlInp  = document.getElementById('mat-url-input');
const dropHintEl = document.getElementById('drop-hint');
const matUrlHint = document.getElementById('mat-url-hint');
const matUrlLbl  = document.getElementById('mat-url-label');
const matFtInp   = document.getElementById('mat-file-type');
const matFileInp = document.getElementById('mat-file-input');

document.querySelectorAll('.type-tab').forEach(tab => {
    tab.addEventListener('click', function() {
        document.querySelectorAll('.type-tab').forEach(t=>t.classList.remove('active'));
        this.classList.add('active');
        const t = this.dataset.type;
        matFtInp.value = t;
        if (t === 'pdf' || t === 'ppt') {
            fileZone.style.display='block'; urlZone.style.display='none';
            matFileInp.accept = (t==='pdf') ? '.pdf' : '.ppt,.pptx';
            dropHintEl.textContent = t==='pdf' ? 'Accepts: PDF files (max 20 MB)' : 'Accepts: PPT / PPTX files (max 50 MB)';
            matUrlInp.removeAttribute('required');
        } else {
            fileZone.style.display='none'; urlZone.style.display='block';
            matUrlInp.setAttribute('required','required');
            if (t==='video') {
                matUrlLbl.innerHTML = 'Video URL <span class="req">*</span>';
                matUrlInp.placeholder = 'https://youtube.com/watch?v=...';
                matUrlHint.textContent = 'Paste a YouTube, Vimeo, or Google Drive video link';
            } else {
                matUrlLbl.innerHTML = 'URL / Link <span class="req">*</span>';
                matUrlInp.placeholder = 'https://drive.google.com/...';
                matUrlHint.textContent = 'Paste a Google Drive, GitHub, or any public link';
            }
        }
    });
});

// Drag and drop
const dropZone = document.getElementById('drop-zone');
dropZone.addEventListener('dragover', e=>{e.preventDefault();dropZone.classList.add('drag-over');});
dropZone.addEventListener('dragleave', ()=>dropZone.classList.remove('drag-over'));
dropZone.addEventListener('drop', e=>{
    e.preventDefault(); dropZone.classList.remove('drag-over');
    if (e.dataTransfer.files.length) { matFileInp.files=e.dataTransfer.files; showFileName(e.dataTransfer.files[0].name); }
});
matFileInp.addEventListener('change', function(){ if(this.files.length) showFileName(this.files[0].name); });
function showFileName(name) {
    document.getElementById('file-name-text').textContent = name;
    document.getElementById('file-name-display').style.display = 'block';
}

// ── Lecture: Video URL Preview ─────────────────────────
function getYtId(url) {
    const m = url.match(/(?:youtube\.com\/(?:watch\?v=|embed\/)|youtu\.be\/)([a-zA-Z0-9_-]{11})/);
    return m ? m[1] : null;
}
function previewVideo() {
    const url = document.getElementById('lec-url-input').value.trim();
    if (!url) { alert('Please paste a video URL first.'); return; }
    const ytWrap  = document.getElementById('yt-preview-wrap');
    const lkCard  = document.getElementById('link-card');
    ytWrap.classList.remove('show'); lkCard.classList.remove('show');
    const ytId = getYtId(url);
    if (ytId) {
        document.getElementById('yt-iframe').src = `https://www.youtube.com/embed/${ytId}?rel=0`;
        ytWrap.classList.add('show');
    } else {
        document.getElementById('link-url-text').textContent = url;
        lkCard.classList.add('show');
    }
}
window.addEventListener('DOMContentLoaded', () => {
    const existing = document.getElementById('lec-url-input').value.trim();
    if (existing) previewVideo();
});
window.addEventListener('DOMContentLoaded', () => {
    const mode = new URLSearchParams(window.location.search).get('mode');
    if (mode === 'lecture') switchMode('lecture');
    else if (mode === 'material') switchMode('material');
});
document.getElementById('lec-url-input').addEventListener('paste', ()=>setTimeout(previewVideo, 80));
document.getElementById('lec-url-input').addEventListener('keydown', e=>{ if(e.key==='Enter'){e.preventDefault();previewVideo();} });
function setPH(type) {
    const inp = document.getElementById('lec-url-input');
    if (type==='yt') inp.placeholder='https://youtube.com/watch?v=VIDEO_ID';
    if (type==='gd') inp.placeholder='https://drive.google.com/file/d/FILE_ID/view';
    if (type==='vm') inp.placeholder='https://vimeo.com/VIDEO_ID';
    inp.focus();
}

// ── Lecture: URL/File mode + file picker ───────────────
const lecUrlZone     = document.getElementById('lec-url-zone');
const lecFileZone    = document.getElementById('lec-file-zone');
const lecUrlInput    = document.getElementById('lec-url-input');
const lecFileInput   = document.getElementById('lec-file-input');
const lecFileNameTxt = document.getElementById('lec-file-name-text');
const lecFileNameBox = document.getElementById('lec-file-name-display');
const lecYtWrap      = document.getElementById('yt-preview-wrap');
const lecLinkCard    = document.getElementById('link-card');

document.querySelectorAll('[data-lec-type]').forEach(tab => {
    tab.addEventListener('click', function() {
        document.querySelectorAll('[data-lec-type]').forEach(t => t.classList.remove('active'));
        this.classList.add('active');
        const mode = this.dataset.lecType;
        if (mode === 'file') {
            lecUrlZone.style.display = 'none';
            lecFileZone.style.display = 'block';
            lecUrlInput.removeAttribute('required');
            lecFileInput.setAttribute('required', 'required');
            lecYtWrap.classList.remove('show');
            lecLinkCard.classList.remove('show');
        } else {
            lecUrlZone.style.display = 'block';
            lecFileZone.style.display = 'none';
            lecFileInput.removeAttribute('required');
            lecUrlInput.setAttribute('required', 'required');
        }
    });
});

lecFileInput.addEventListener('change', function() {
    if (!this.files.length) return;
    lecFileNameTxt.textContent = this.files[0].name;
    lecFileNameBox.style.display = 'block';
});

// ── Form guards ──────────────────────────────────────────
document.getElementById('material-form').addEventListener('submit', function(e){
    if (!state.subject_id) { e.preventDefault(); alert('Please complete all steps: Branch → Semester → Subject'); }
});
document.getElementById('lecture-form').addEventListener('submit', function(e){
    if (!state.subject_id) { e.preventDefault(); alert('Please complete all steps: Branch → Semester → Subject'); }
});

// ── Escape helper ────────────────────────────────────────
function esc(s) { return s.replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;'); }

<?php if (isset($_POST['action']) && $_POST['action'] === 'upload_lecture'): ?>
window.addEventListener('DOMContentLoaded', ()=>switchMode('lecture'));
<?php endif; ?>
</script>
</body>
</html>