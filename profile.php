<?php
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

session_start();
if (!isset($_SESSION['student_id']) || !isset($_SESSION['student_name'])) {
    header("Location: student_login.php");
    exit;
}

$student_id = $_SESSION['student_id'];
$student_name = $_SESSION['student_name'];

include "../config.php";

// ══ PROFILE COMPLETION CALCULATOR ══
function calculateProfileCompletion($student) {
    $fields = [
        'full_name'    => !empty(trim($student['full_name'] ?? '')),
        'email'        => !empty(trim($student['email'] ?? '')),
        'phone_number' => !empty(trim($student['phone_number'] ?? '')),
        'branch'       => !empty(trim($student['branch'] ?? '')),
        'semester'     => !empty($student['semester']) && $student['semester'] > 0,
        'bio'          => !empty(trim($student['bio'] ?? '')),
    ];
    return (int) round((array_sum($fields) / count($fields)) * 100);
}

function updateProfileCompletion($conn, $student_id, $student) {
    $pct = calculateProfileCompletion($student);
    $stmt = $conn->prepare("UPDATE students SET profile_completion = ? WHERE student_id = ?");
    $stmt->bind_param("ii", $pct, $student_id);
    $stmt->execute();
    $stmt->close();
    return $pct;
}

// Handle AJAX requests for updates
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    
    if (isset($_POST['action'])) {
        switch ($_POST['action']) {
            case 'update_profile':
                $full_name = trim($_POST['full_name']);
                $phone = trim($_POST['phone_number']);
                $branch = trim($_POST['branch']);
                $semester = (int)$_POST['semester'];
                $bio = trim($_POST['bio'] ?? '');
                
                $stmt = $conn->prepare("UPDATE students SET full_name = ?, phone_number = ?, branch = ?, semester = ?, bio = ? WHERE student_id = ?");
                $stmt->bind_param("sssisi", $full_name, $phone, $branch, $semester, $bio, $student_id);
                $success = $stmt->execute();
                $stmt->close();
                
                if ($success) {
                    $_SESSION['student_name'] = $full_name;
                    $updatedStudent = [
                        'full_name'    => $full_name,
                        'email'        => $_POST['email_val'] ?? '',
                        'phone_number' => $phone,
                        'branch'       => $branch,
                        'semester'     => $semester,
                        'bio'          => $bio,
                    ];
                    $newPct = updateProfileCompletion($conn, $student_id, $updatedStudent);
                    $_SESSION['profile_completion'] = $newPct;
                }
                
                echo json_encode(['success' => $success, 'profile_completion' => $newPct ?? 0]);
                exit;
                
            case 'update_notification_settings':
                $settings = [
                    'notify_new_tests' => isset($_POST['notify_new_tests']) ? 1 : 0,
                    'notify_test_deadlines' => isset($_POST['notify_test_deadlines']) ? 1 : 0,
                    'notify_new_materials' => isset($_POST['notify_new_materials']) ? 1 : 0,
                    'notify_new_lectures' => isset($_POST['notify_new_lectures']) ? 1 : 0,
                    'notify_test_results' => isset($_POST['notify_test_results']) ? 1 : 0,
                    'email_notifications' => isset($_POST['email_notifications']) ? 1 : 0
                ];
                $sql = "INSERT INTO student_notification_settings 
                        (student_id, notify_new_tests, notify_test_deadlines, notify_new_materials, 
                         notify_new_lectures, notify_test_results, email_notifications) 
                        VALUES (?, ?, ?, ?, ?, ?, ?)
                        ON DUPLICATE KEY UPDATE
                        notify_new_tests = VALUES(notify_new_tests),
                        notify_test_deadlines = VALUES(notify_test_deadlines),
                        notify_new_materials = VALUES(notify_new_materials),
                        notify_new_lectures = VALUES(notify_new_lectures),
                        notify_test_results = VALUES(notify_test_results),
                        email_notifications = VALUES(email_notifications)";
                $stmt = $conn->prepare($sql);
                $stmt->bind_param("iiiiiii", $student_id, 
                    $settings['notify_new_tests'], $settings['notify_test_deadlines'],
                    $settings['notify_new_materials'], $settings['notify_new_lectures'],
                    $settings['notify_test_results'], $settings['email_notifications']);
                echo json_encode(['success' => $stmt->execute()]);
                exit;
                
            case 'update_subject_preferences':
                $selected_subjects = isset($_POST['subjects']) ? $_POST['subjects'] : [];
                $conn->query("DELETE FROM student_subject_preferences WHERE student_id = $student_id");
                if (!empty($selected_subjects)) {
                    $stmt = $conn->prepare("INSERT INTO student_subject_preferences (student_id, subject_id, notify_enabled) VALUES (?, ?, 1)");
                    foreach ($selected_subjects as $subject_id) {
                        $stmt->bind_param("ii", $student_id, $subject_id);
                        $stmt->execute();
                    }
                }
                echo json_encode(['success' => true]);
                exit;
        }
    }
}

// Get student info
$stmt = $conn->prepare("SELECT * FROM students WHERE student_id = ?");
$stmt->bind_param("i", $student_id);
$stmt->execute();
$student = $stmt->get_result()->fetch_assoc();

// Calculate & sync completion
$profileCompletion = calculateProfileCompletion($student);
if ((int)$student['profile_completion'] !== $profileCompletion) {
    $syncStmt = $conn->prepare("UPDATE students SET profile_completion = ? WHERE student_id = ?");
    $syncStmt->bind_param("ii", $profileCompletion, $student_id);
    $syncStmt->execute();
}
$_SESSION['profile_completion'] = $profileCompletion;

$missingFields = [];
if (empty(trim($student['phone_number'] ?? ''))) $missingFields[] = 'Phone Number';
if (empty(trim($student['branch'] ?? '')))        $missingFields[] = 'Branch';
if (!($student['semester'] > 0))                  $missingFields[] = 'Semester';
if (empty(trim($student['bio'] ?? '')))            $missingFields[] = 'Bio';

// Get notification settings
$stmt = $conn->prepare("SELECT * FROM student_notification_settings WHERE student_id = ?");
$stmt->bind_param("i", $student_id);
$stmt->execute();
$notification_settings = $stmt->get_result()->fetch_assoc();
if (!$notification_settings) {
    $notification_settings = ['notify_new_tests'=>1,'notify_test_deadlines'=>1,'notify_new_materials'=>1,'notify_new_lectures'=>1,'notify_test_results'=>1,'email_notifications'=>0];
}

$branches = $conn->query("SELECT branch_id, branch_name FROM branches ORDER BY branch_name")->fetch_all(MYSQLI_ASSOC);
$semester = $student['semester'];
$branch_name = $student['branch'];
$stmt = $conn->prepare("SELECT branch_id FROM branches WHERE branch_name = ?");
$stmt->bind_param("s", $branch_name);
$stmt->execute();
$branch_result = $stmt->get_result()->fetch_assoc();
$branch_id = $branch_result ? $branch_result['branch_id'] : 0;

$subjects_query = "SELECT sm.subject_id, sm.subject_code, sm.subject_name, COALESCE(sp.notify_enabled, 0) AS is_selected FROM subjects_master sm JOIN branch_subjects bs ON sm.subject_id = bs.subject_id LEFT JOIN student_subject_preferences sp ON sm.subject_id = sp.subject_id AND sp.student_id = ? WHERE bs.branch_id = ? AND bs.semester = ? ORDER BY sm.subject_code";
$stmt = $conn->prepare($subjects_query);
$stmt->bind_param("iii", $student_id, $branch_id, $semester);
$stmt->execute();
$subjects = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

$stmt = $conn->prepare("SELECT COUNT(*) as total_attempts, AVG(percentage) as avg_percentage, MAX(percentage) as best_score, MIN(percentage) as worst_score, SUM(CASE WHEN pass_status = 'pass' THEN 1 ELSE 0 END) as passed_count FROM test_attempts WHERE student_id = ? AND attempt_status IN ('checked', 'finalized')");
$stmt->bind_param("i", $student_id); $stmt->execute();
$test_stats = $stmt->get_result()->fetch_assoc();

$stmt = $conn->prepare("SELECT COUNT(*) as count FROM tests t WHERE t.status = 'active' AND NOW() BETWEEN t.available_from AND t.available_till AND NOT EXISTS (SELECT 1 FROM test_attempts ta WHERE ta.test_id = t.test_id AND ta.student_id = ?)");
$stmt->bind_param("i", $student_id); $stmt->execute();
$available_tests = $stmt->get_result()->fetch_assoc()['count'];

$stmt = $conn->prepare("SELECT activity_type, reference_id, created_at FROM student_activity_log WHERE student_id = ? AND activity_type != 'login' ORDER BY created_at DESC LIMIT 15");
$stmt->bind_param("i", $student_id); $stmt->execute();
$recent_activity = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

$stmt = $conn->prepare("SELECT COALESCE(SUM(duration_seconds) / 60, 0) as total_minutes FROM student_activity_log WHERE student_id = ? AND activity_type IN ('lecture_view', 'material_view')");
$stmt->bind_param("i", $student_id); $stmt->execute();
$study_time = $stmt->get_result()->fetch_assoc()['total_minutes'];

$stmt = $conn->prepare("SELECT sm.subject_name, COUNT(ta.attempt_id) as attempts, AVG(ta.percentage) as avg_score FROM test_attempts ta JOIN tests t ON ta.test_id = t.test_id JOIN subjects_master sm ON t.subject_id = sm.subject_id WHERE ta.student_id = ? AND ta.attempt_status IN ('checked', 'finalized') GROUP BY sm.subject_id, sm.subject_name ORDER BY avg_score DESC");
$stmt->bind_param("i", $student_id); $stmt->execute();
$subject_performance = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

$pass_rate = $test_stats['total_attempts'] > 0 ? round(($test_stats['passed_count'] / $test_stats['total_attempts']) * 100, 1) : 0;

$stmt = $conn->prepare("SELECT DATE(created_at) as date, COUNT(*) as activity_count FROM student_activity_log WHERE student_id = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY) GROUP BY DATE(created_at) ORDER BY date");
$stmt->bind_param("i", $student_id); $stmt->execute();
$weekly_activity = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$weekly_data = [];
for ($i = 6; $i >= 0; $i--) {
    $date = date('Y-m-d', strtotime("-$i days")); $found = false;
    foreach ($weekly_activity as $activity) {
        if ($activity['date'] === $date) { $weekly_data[] = ['date'=>$date,'count'=>$activity['activity_count']]; $found=true; break; }
    }
    if (!$found) $weekly_data[] = ['date'=>$date,'count'=>0];
}

$stmt = $conn->prepare("SELECT COALESCE(SUM(duration_seconds)/60,0) as total_minutes FROM student_activity_log WHERE student_id=? AND activity_type='lecture_view'");
$stmt->bind_param("i",$student_id); $stmt->execute();
$lecture_time = $stmt->get_result()->fetch_assoc()['total_minutes'];

$stmt = $conn->prepare("SELECT COUNT(*) as total_views FROM student_activity_log WHERE student_id=? AND activity_type='material_view'");
$stmt->bind_param("i",$student_id); $stmt->execute();
$notes_views = $stmt->get_result()->fetch_assoc()['total_views'];

$stmt = $conn->prepare("SELECT COUNT(DISTINCT reference_id) as total_lectures FROM student_activity_log WHERE student_id=? AND activity_type='lecture_view'");
$stmt->bind_param("i",$student_id); $stmt->execute();
$lectures_watched = $stmt->get_result()->fetch_assoc()['total_lectures'];

$stmt = $conn->prepare("SELECT DATE(created_at) as date, COUNT(*) as activity_count, SUM(CASE WHEN activity_type='lecture_view' THEN duration_seconds ELSE 0 END)/60 as lecture_minutes, SUM(CASE WHEN activity_type='material_view' THEN 1 ELSE 0 END) as material_views, SUM(CASE WHEN activity_type='test_attempt' THEN 1 ELSE 0 END) as test_attempts FROM student_activity_log WHERE student_id=? AND created_at>=DATE_SUB(NOW(),INTERVAL 30 DAY) GROUP BY DATE(created_at) ORDER BY date");
$stmt->bind_param("i",$student_id); $stmt->execute();
$monthly_progress = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$monthly_data = [];
for ($i=29;$i>=0;$i--) {
    $date=date('Y-m-d',strtotime("-$i days")); $found=false;
    foreach ($monthly_progress as $p) {
        if ($p['date']===$date) { $monthly_data[]=['date'=>$date,'activities'=>$p['activity_count'],'lecture_minutes'=>round($p['lecture_minutes']??0,1),'material_views'=>$p['material_views']??0,'test_attempts'=>$p['test_attempts']??0]; $found=true; break; }
    }
    if (!$found) $monthly_data[]=['date'=>$date,'activities'=>0,'lecture_minutes'=>0,'material_views'=>0,'test_attempts'=>0];
}

$stmt = $conn->prepare("SELECT DISTINCT DATE(created_at) as study_date FROM student_activity_log WHERE student_id=? AND created_at>=DATE_SUB(NOW(),INTERVAL 60 DAY) ORDER BY study_date DESC");
$stmt->bind_param("i",$student_id); $stmt->execute();
$study_dates=$stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$current_streak=0; $check_date=date('Y-m-d');
foreach ($study_dates as $dr) {
    if ($dr['study_date']===$check_date) { $current_streak++; $check_date=date('Y-m-d',strtotime($check_date.' -1 day')); } else break;
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Profile | PolyTeach</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700&display=swap" rel="stylesheet">
    
    <style>
        :root {
            --primary-gradient: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            --primary-solid: #667eea;
            --secondary: #764ba2;
            --accent: #f093fb;
            --bg-primary: #f8fafc;
            --card-bg: rgba(255, 255, 255, 0.95);
            --border-light: rgba(255, 255, 255, 0.2);
            --text-primary: #1e293b;
            --text-secondary: #64748b;
            --success: #10b981;
            --danger: #ef4444;
            --warning: #f59e0b;
            --shadow: 0 20px 25px -5px rgba(0,0,0,0.1), 0 10px 10px -5px rgba(0,0,0,0.04);
            --shadow-hover: 0 25px 50px -12px rgba(0,0,0,0.25);
        }
        * { font-family: 'Inter', sans-serif; margin: 0; padding: 0; box-sizing: border-box; }
        body { background: linear-gradient(135deg, var(--bg-primary) 0%, #e2e8f0 100%); color: var(--text-primary); min-height: 100vh; }

        /* ══ COMPLETION BANNER ══ */
        .completion-banner {
            background: var(--primary-gradient);
            border-radius: 24px;
            padding: 22px 28px;
            margin-bottom: 2rem;
            display: flex;
            align-items: center;
            gap: 22px;
            box-shadow: var(--shadow);
            position: relative;
            overflow: hidden;
        }
        .completion-banner::before {
            content: '';
            position: absolute;
            width: 260px; height: 260px;
            background: rgba(255,255,255,0.05);
            border-radius: 50%;
            top: -110px; right: -60px;
        }
        .cp-wrap { position: relative; width: 86px; height: 86px; flex-shrink: 0; z-index: 1; }
        .cp-wrap svg { transform: rotate(-90deg); width: 86px; height: 86px; }
        .cp-bg   { fill: none; stroke: rgba(255,255,255,0.2); stroke-width: 7; }
        .cp-fill { fill: none; stroke: white; stroke-width: 7; stroke-linecap: round; stroke-dasharray: 226; transition: stroke-dashoffset 1.2s cubic-bezier(0.4,0,0.2,1); }
        .cp-text { position: absolute; top: 50%; left: 50%; transform: translate(-50%,-50%); text-align: center; }
        .cp-pct  { font-size: 17px; font-weight: 800; color: white; line-height: 1; }
        .cp-lbl  { font-size: 9px; color: rgba(255,255,255,0.7); }
        .cb-info { flex: 1; z-index: 1; }
        .cb-info h3 { font-size: 15px; font-weight: 700; color: white; margin-bottom: 4px; }
        .cb-info p  { font-size: 12px; color: rgba(255,255,255,0.7); margin: 0 0 10px; }
        .missing-chips { display: flex; flex-wrap: wrap; gap: 6px; }
        .mc { background: rgba(255,255,255,0.15); color: white; font-size: 10px; font-weight: 600; padding: 3px 10px; border-radius: 20px; border: 1px solid rgba(255,255,255,0.25); }
        .cb-btn { background: rgba(255,255,255,0.2); border: 1px solid rgba(255,255,255,0.35); color: white; padding: 9px 20px; border-radius: 50px; font-size: 12px; font-weight: 600; cursor: pointer; transition: all 0.2s; display: inline-flex; align-items: center; gap: 6px; z-index:1; position:relative; }
        .cb-btn:hover { background: rgba(255,255,255,0.9); color: var(--primary-solid); }

        /* ══ PAGE HEADER ══ */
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
        @keyframes shimmer {
            0% { transform: translateX(-100%); }
            100% { transform: translateX(100%); }
        }
        .back-btn {
            background: rgba(255,255,255,0.2);
            backdrop-filter: blur(10px);
            border: 1px solid rgba(255,255,255,0.3);
            color: white;
            padding: 12px 24px;
            border-radius: 50px;
            text-decoration: none;
            font-weight: 500;
            transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
            display: inline-flex;
            align-items: center;
            gap: 8px;
        }
        .back-btn:hover { background: rgba(255,255,255,0.9); color: var(--primary-solid); transform: translateY(-2px); box-shadow: 0 10px 20px rgba(0,0,0,0.2); }

        /* ══ PROFILE CARD ══ */
        .profile-card {
            background: var(--card-bg);
            backdrop-filter: blur(20px);
            border-radius: 24px;
            padding: 2rem;
            box-shadow: var(--shadow);
            border: 1px solid var(--border-light);
            margin-bottom: 2rem;
            transition: all 0.4s cubic-bezier(0.4, 0, 0.2, 1);
        }
        .profile-card:hover { box-shadow: var(--shadow-hover); transform: translateY(-4px); }

        /* ══ EQUAL HEIGHT ROW — Weekly + Recent Activity ══ */
        .equal-height-row { display: flex; flex-wrap: wrap; align-items: stretch; }
        .equal-height-row > [class*="col-"] { display: flex; flex-direction: column; }
        .equal-height-row > [class*="col-"] > .profile-card {
            flex: 1;
            display: flex;
            flex-direction: column;
            /* override the default hover transform so layout stays stable */
        }
        /* scrollable activity list — takes remaining space inside card */
        .activity-scroll-wrap {
            flex: 1;
            overflow-y: auto;
            min-height: 0;
            padding-right: 4px;
        }
        .activity-scroll-wrap::-webkit-scrollbar { width: 5px; }
        .activity-scroll-wrap::-webkit-scrollbar-track { background: rgba(102,126,234,0.06); border-radius: 10px; }
        .activity-scroll-wrap::-webkit-scrollbar-thumb { background: rgba(102,126,234,0.35); border-radius: 10px; }
        .activity-scroll-wrap::-webkit-scrollbar-thumb:hover { background: rgba(102,126,234,0.6); }

        .profile-header-section {
            display: flex;
            align-items: center;
            gap: 2rem;
            margin-bottom: 2rem;
            padding-bottom: 2rem;
            border-bottom: 2px solid rgba(102, 126, 234, 0.1);
        }
        .profile-avatar {
            width: 120px; height: 120px;
            background: var(--primary-gradient);
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            color: white;
            font-size: 3rem;
            font-weight: 700;
            box-shadow: 0 8px 30px rgba(102, 126, 234, 0.4);
            position: relative;
            flex-shrink: 0;
            overflow: hidden;
        }
        .profile-avatar img { width: 120px; height: 120px; border-radius: 50%; object-fit: cover; }
        .profile-avatar::after { content: ''; position: absolute; inset: -4px; background: var(--primary-gradient); border-radius: 50%; z-index: -1; opacity: 0.3; filter: blur(10px); }
        .profile-info { flex: 1; }
        .profile-name { font-size: 2rem; font-weight: 700; color: var(--text-primary); margin-bottom: 0.5rem; font-family: 'Poppins', sans-serif; }
        .profile-meta { display: flex; gap: 1.5rem; flex-wrap: wrap; margin-bottom: 1rem; }
        .meta-item { display: flex; align-items: center; gap: 0.5rem; color: var(--text-secondary); font-size: 0.95rem; }
        .meta-item i { color: var(--primary-solid); }
        .edit-profile-btn {
            background: var(--primary-gradient);
            color: white; border: none;
            padding: 10px 24px;
            border-radius: 50px;
            font-weight: 600; cursor: pointer;
            transition: all 0.3s ease;
            display: inline-flex; align-items: center; gap: 8px;
        }
        .edit-profile-btn:hover { transform: translateY(-2px); box-shadow: 0 8px 20px rgba(102, 126, 234, 0.4); }
        .section-title {
            font-size: 1.3rem; font-weight: 700;
            margin-bottom: 1.5rem; color: var(--text-primary);
            display: flex; align-items: center; gap: 0.75rem;
            font-family: 'Poppins', sans-serif;
        }
        .section-title i { color: var(--primary-solid); font-size: 1.5rem; }
        .stats-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 1.5rem; margin-bottom: 2rem; }
        .stat-box {
            background: linear-gradient(135deg, rgba(102,126,234,0.1), rgba(118,75,162,0.1));
            border-radius: 20px; padding: 1.5rem; text-align: center;
            transition: all 0.3s ease; border: 2px solid transparent;
        }
        .stat-box:hover { border-color: var(--primary-solid); transform: translateY(-4px); box-shadow: 0 12px 30px rgba(102,126,234,0.2); }
        .stat-icon { width: 60px; height: 60px; margin: 0 auto 1rem; background: var(--primary-gradient); border-radius: 50%; display: flex; align-items: center; justify-content: center; color: white; font-size: 1.5rem; }
        .stat-value { font-size: 2rem; font-weight: 700; color: var(--primary-solid); margin-bottom: 0.5rem; font-family: 'Poppins', sans-serif; }
        .stat-label { color: var(--text-secondary); font-size: 0.9rem; font-weight: 500; }
        .toggle-switch { position: relative; display: inline-block; width: 60px; height: 30px; }
        .toggle-switch input { opacity: 0; width: 0; height: 0; }
        .slider { position: absolute; cursor: pointer; top: 0; left: 0; right: 0; bottom: 0; background-color: #cbd5e1; transition: .3s; border-radius: 50px; }
        .slider:before { position: absolute; content: ""; height: 22px; width: 22px; left: 4px; bottom: 4px; background-color: white; transition: .3s; border-radius: 50%; }
        input:checked + .slider { background: var(--primary-gradient); }
        input:checked + .slider:before { transform: translateX(30px); }
        .settings-item { display: flex; justify-content: space-between; align-items: center; padding: 1.25rem; background: rgba(102,126,234,0.05); border-radius: 16px; margin-bottom: 1rem; transition: all 0.3s ease; }
        .settings-item:hover { background: rgba(102,126,234,0.1); transform: translateX(4px); }
        .settings-label { display: flex; align-items: center; gap: 1rem; flex: 1; }
        .settings-icon { width: 40px; height: 40px; background: var(--primary-gradient); border-radius: 12px; display: flex; align-items: center; justify-content: center; color: white; }
        .settings-text h4 { font-size: 1rem; font-weight: 600; color: var(--text-primary); margin-bottom: 0.25rem; }
        .settings-text p { font-size: 0.85rem; color: var(--text-secondary); margin: 0; }
        .subject-checkbox-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(280px, 1fr)); gap: 1rem; }
        .subject-checkbox-item { display: flex; align-items: center; padding: 1rem 1.25rem; background: rgba(102,126,234,0.05); border-radius: 16px; cursor: pointer; transition: all 0.3s ease; border: 2px solid transparent; }
        .subject-checkbox-item:hover { background: rgba(102,126,234,0.1); border-color: var(--primary-solid); }
        .subject-checkbox-item input[type="checkbox"] { width: 24px; height: 24px; margin-right: 1rem; cursor: pointer; accent-color: var(--primary-solid); }
        .subject-checkbox-item.selected { background: rgba(102,126,234,0.15); border-color: var(--primary-solid); }
        .subject-checkbox-label { flex: 1; }
        .subject-checkbox-label .subject-name { font-weight: 600; color: var(--text-primary); margin-bottom: 0.25rem; }
        .subject-checkbox-label .subject-code { font-size: 0.85rem; color: var(--text-secondary); }
        .save-btn { background: var(--primary-gradient); color: white; border: none; padding: 14px 36px; border-radius: 50px; font-weight: 600; font-size: 1rem; cursor: pointer; transition: all 0.3s ease; display: inline-flex; align-items: center; gap: 8px; box-shadow: 0 4px 15px rgba(102,126,234,0.3); }
        .save-btn:hover { transform: translateY(-2px); box-shadow: 0 8px 25px rgba(102,126,234,0.4); }
        .save-btn:disabled { opacity: 0.6; cursor: not-allowed; }
        .performance-table { width: 100%; border-collapse: separate; border-spacing: 0 0.75rem; }
        .performance-table thead th { background: rgba(102,126,234,0.1); padding: 1rem; text-align: left; font-weight: 600; color: var(--text-primary); border: none; }
        .performance-table thead th:first-child { border-radius: 12px 0 0 12px; }
        .performance-table thead th:last-child  { border-radius: 0 12px 12px 0; }
        .performance-table tbody tr { background: rgba(102,126,234,0.05); transition: all 0.3s ease; }
        .performance-table tbody tr:hover { background: rgba(102,126,234,0.1); transform: scale(1.01); }
        .performance-table tbody td { padding: 1rem; border: none; }
        .performance-table tbody tr td:first-child { border-radius: 12px 0 0 12px; }
        .performance-table tbody tr td:last-child  { border-radius: 0 12px 12px 0; }
        .score-badge { display: inline-block; padding: 6px 16px; border-radius: 50px; font-weight: 600; font-size: 0.9rem; }
        .score-excellent { background: linear-gradient(135deg, var(--success), #059669); color: white; }
        .score-good      { background: linear-gradient(135deg, #3b82f6, #2563eb); color: white; }
        .score-average   { background: linear-gradient(135deg, var(--warning), #d97706); color: white; }
        .score-poor      { background: linear-gradient(135deg, var(--danger), #dc2626); color: white; }
        .activity-timeline { position: relative; padding-left: 2rem; }
        .activity-timeline::before { content: ''; position: absolute; left: 8px; top: 0; bottom: 0; width: 2px; background: linear-gradient(to bottom, var(--primary-solid), transparent); }
        .activity-item { position: relative; padding: 1rem 0; margin-bottom: 0.5rem; }
        .activity-item::before { content: ''; position: absolute; left: -1.5rem; top: 1.25rem; width: 12px; height: 12px; background: var(--primary-solid); border-radius: 50%; border: 3px solid white; box-shadow: 0 0 0 3px rgba(102,126,234,0.2); }
        .activity-content { background: rgba(102,126,234,0.05); padding: 1rem 1.25rem; border-radius: 12px; transition: all 0.3s ease; }
        .activity-content:hover { background: rgba(102,126,234,0.1); transform: translateX(4px); }
        .activity-title { font-weight: 600; color: var(--text-primary); margin-bottom: 0.25rem; }
        .activity-time  { font-size: 0.85rem; color: var(--text-secondary); }
        .chart-container { position: relative; height: 300px; background: rgba(102,126,234,0.05); border-radius: 16px; padding: 1.5rem; }
        .form-input { width: 100%; padding: 12px 18px; border: 2px solid rgba(102,126,234,0.2); border-radius: 12px; font-size: 1rem; transition: all 0.3s ease; background: rgba(255,255,255,0.8); }
        .form-input:focus { outline: none; border-color: var(--primary-solid); box-shadow: 0 0 0 4px rgba(102,126,234,0.1); background: white; }
        .form-group { margin-bottom: 1.5rem; }
        .form-label { display: block; font-weight: 600; color: var(--text-primary); margin-bottom: 0.5rem; }
        .alert-success { background: linear-gradient(135deg, rgba(16,185,129,0.1), rgba(5,150,105,0.1)); border: 2px solid var(--success); border-radius: 16px; padding: 1rem 1.5rem; color: var(--success); font-weight: 600; display: none; margin-bottom: 1rem; animation: slideIn 0.3s ease; }
        @keyframes slideIn { from { opacity: 0; transform: translateY(-10px); } to { opacity: 1; transform: translateY(0); } }
        .select-all-btn { background: rgba(102,126,234,0.1); color: var(--primary-solid); border: 2px solid var(--primary-solid); padding: 8px 20px; border-radius: 50px; font-weight: 600; cursor: pointer; transition: all 0.3s ease; margin-bottom: 1rem; display: inline-block; }
        .select-all-btn:hover { background: var(--primary-solid); color: white; }

        /* ══ 30-Day Progress Bar Styles ══ */
        .prog-card { background: rgba(102,126,234,0.05); border-radius: 16px; padding: 1.25rem 1.5rem; border: 1.5px solid rgba(102,126,234,0.1); transition: all 0.3s ease; }
        .prog-card:hover { border-color: rgba(102,126,234,0.3); background: rgba(102,126,234,0.08); transform: translateY(-2px); }
        .prog-label { font-size: 0.93rem; font-weight: 600; color: var(--text-primary); }
        .prog-val   { font-size: 1.1rem; font-weight: 700; font-family: 'Poppins', sans-serif; }
        .prog-track { height: 14px; background: rgba(102,126,234,0.12); border-radius: 50px; overflow: hidden; }
        .prog-fill  { height: 100%; border-radius: 50px; width: 0; transition: width 1.4s cubic-bezier(0.4,0,0.2,1); }
        .prog-sub   { font-size: 0.78rem; color: var(--text-secondary); margin-top: 6px; }
        .daily-bars-wrap { display: flex; align-items: flex-end; gap: 3px; height: 100px; padding: 0 2px; }
        .daily-bar-col   { flex: 1; display: flex; flex-direction: column; align-items: center; gap: 3px; height: 100%; cursor: pointer; }
        .daily-bar-inner { flex: 1; width: 100%; display: flex; align-items: flex-end; }
        .daily-bar-fill  { width: 100%; border-radius: 3px 3px 0 0; min-height: 4px; transition: height 0.8s ease; }
        .daily-bar-lbl   { font-size: 8px; color: var(--text-secondary); white-space: nowrap; }
        .daily-bar-col:hover .daily-bar-fill { filter: brightness(1.2); transform: scaleY(1.05); transform-origin: bottom; }

        @media (max-width: 991px) {
            /* on mobile stack normally, equal-height not needed */
            .equal-height-row { display: block; }
            .equal-height-row > [class*="col-"] { display: block; }
            .equal-height-row > [class*="col-"] > .profile-card { display: block; flex: unset; }
            .activity-scroll-wrap { max-height: 400px; }
        }
        @media (max-width: 768px) {
            .completion-banner { flex-direction: column; align-items: flex-start; gap: 14px; }
            .profile-header-section { flex-direction: column; text-align: center; }
            .profile-meta { justify-content: center; }
            .stats-grid { grid-template-columns: 1fr; }
            .subject-checkbox-grid { grid-template-columns: 1fr; }
            .performance-table { font-size: 0.85rem; }
            .performance-table thead { display: none; }
            .performance-table tbody tr { display: block; margin-bottom: 1rem; border-radius: 12px; }
            .performance-table tbody td { display: block; text-align: right; padding: 0.75rem; border-radius: 0; }
            .performance-table tbody td:first-child { border-radius: 12px 12px 0 0; }
            .performance-table tbody td:last-child  { border-radius: 0 0 12px 12px; }
            .performance-table tbody td::before { content: attr(data-label); float: left; font-weight: 600; color: var(--text-secondary); }
            .daily-bar-lbl { display: none; }
        }
    </style>
</head>

<body>
<div class="container-fluid px-4 py-4">

    <!-- ══ PROFILE COMPLETION BANNER ══ -->
    <div class="completion-banner">
        <div class="cp-wrap">
            <svg viewBox="0 0 86 86">
                <circle class="cp-bg"   cx="43" cy="43" r="36"/>
                <circle class="cp-fill" id="cpArc" cx="43" cy="43" r="36"/>
            </svg>
            <div class="cp-text">
                <div class="cp-pct" id="cpPct">0%</div>
                <div class="cp-lbl">Done</div>
            </div>
        </div>
        <div class="cb-info">
            <?php if ($profileCompletion >= 100): ?>
                <h3>🎉 Profile Complete!</h3>
                <p>You're all set — personalized content is now active.</p>
            <?php else: ?>
                <h3>Complete Your Profile</h3>
                <p>Fill in the missing details to unlock personalized recommendations.</p>
                <?php if (!empty($missingFields)): ?>
                <div class="missing-chips">
                    <?php foreach ($missingFields as $mf): ?>
                        <span class="mc">✗ <?= htmlspecialchars($mf) ?></span>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            <?php endif; ?>
        </div>
        <?php if ($profileCompletion < 100): ?>
        <button class="cb-btn" onclick="toggleEditMode(); setTimeout(()=>document.getElementById('editForm').scrollIntoView({behavior:'smooth'}),100)">
            <i class="fas fa-edit"></i> Fill Now
        </button>
        <?php endif; ?>
    </div>

    <!-- ══ PAGE HEADER ══ -->
    <div class="page-header">
        <div class="row align-items-center">
            <div class="col-md-8 col-12">
                <h1 class="h3 mb-2 fw-bold">
                    <i class="fas fa-user-circle me-3"></i>
                    My Profile
                </h1>
                <p class="mb-0 opacity-90 fs-6">Manage your account, preferences, and view your progress</p>
            </div>
            <div class="col-md-4 col-12 text-md-end mt-3 mt-md-0">
                <a href="dashboard.php" class="back-btn">
                    <i class="fas fa-arrow-left"></i>
                    Back to Dashboard
                </a>
            </div>
        </div>
    </div>

    <!-- ══ PROFILE INFO CARD ══ -->
    <div class="profile-card">
        <div class="profile-header-section">
            <div class="profile-avatar">
                <?php if (!empty($student['profile_picture'])): ?>
                    <img src="<?= htmlspecialchars($student['profile_picture']) ?>" alt="Profile">
                <?php else: ?>
                    <?php echo strtoupper(substr($student_name, 0, 2)); ?>
                <?php endif; ?>
            </div>
            <div class="profile-info">
                <h2 class="profile-name"><?php echo htmlspecialchars($student_name); ?></h2>
                <div class="profile-meta">
                    <div class="meta-item"><i class="fas fa-envelope"></i><span><?php echo htmlspecialchars($student['email']); ?></span></div>
                    <?php if ($student['branch']): ?><div class="meta-item"><i class="fas fa-building"></i><span><?php echo htmlspecialchars($student['branch']); ?></span></div><?php endif; ?>
                    <?php if ($student['semester']): ?><div class="meta-item"><i class="fas fa-graduation-cap"></i><span>Semester <?php echo $student['semester']; ?></span></div><?php endif; ?>
                    <?php if ($student['phone_number']): ?><div class="meta-item"><i class="fas fa-phone"></i><span><?php echo htmlspecialchars($student['phone_number']); ?></span></div><?php endif; ?>
                </div>
                <button class="edit-profile-btn" onclick="toggleEditMode()">
                    <i class="fas fa-edit"></i> Edit Profile
                </button>
            </div>
        </div>

        <!-- Edit Form -->
        <div id="editForm" style="display: none;">
            <div class="alert-success" id="profileUpdateSuccess">
                <i class="fas fa-check-circle me-2"></i> Profile updated successfully!
            </div>
            <form id="profileForm">
                <input type="hidden" name="email_val" value="<?= htmlspecialchars($student['email']) ?>">
                <div class="row">
                    <div class="col-md-6">
                        <div class="form-group">
                            <label class="form-label">Full Name</label>
                            <input type="text" class="form-input" name="full_name" value="<?php echo htmlspecialchars($student_name); ?>" required>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="form-group">
                            <label class="form-label">Phone Number</label>
                            <input type="tel" class="form-input" name="phone_number" value="<?php echo htmlspecialchars($student['phone_number'] ?? ''); ?>" placeholder="+91 XXXXX XXXXX">
                        </div>
                    </div>
                </div>
                <div class="row">
                    <div class="col-md-6">
                        <div class="form-group">
                            <label class="form-label">Email (Read-only)</label>
                            <input type="email" class="form-input" value="<?php echo htmlspecialchars($student['email']); ?>" disabled>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="form-group">
                            <label class="form-label">Branch</label>
                            <select class="form-input" name="branch" required>
                                <option value="">Select Branch</option>
                                <?php foreach ($branches as $branch): ?>
                                <option value="<?php echo htmlspecialchars($branch['branch_name']); ?>" <?php echo ($student['branch'] === $branch['branch_name']) ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($branch['branch_name']); ?>
                                </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                </div>
                <div class="row">
                    <div class="col-md-6">
                        <div class="form-group">
                            <label class="form-label">Semester</label>
                            <select class="form-input" name="semester" required>
                                <option value="">Select Semester</option>
                                <?php for ($i = 1; $i <= 8; $i++): ?>
                                <option value="<?php echo $i; ?>" <?php echo ($student['semester'] == $i) ? 'selected' : ''; ?>>
                                    Semester <?php echo $i; ?>
                                </option>
                                <?php endfor; ?>
                            </select>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="form-group">
                            <label class="form-label">Bio <small style="color:var(--text-secondary);font-weight:400">(optional — counts toward completion)</small></label>
                            <textarea class="form-input" name="bio" rows="2" placeholder="Tell us a little about yourself..."><?= htmlspecialchars($student['bio'] ?? '') ?></textarea>
                        </div>
                    </div>
                </div>
                <div class="text-end">
                    <button type="button" class="save-btn" onclick="toggleEditMode()" style="background: #6b7280; margin-right: 1rem;">
                        <i class="fas fa-times"></i> Cancel
                    </button>
                    <button type="submit" class="save-btn">
                        <i class="fas fa-save"></i> Save Changes
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- ══ QUICK STATS ══ -->
    <div class="profile-card">
        <h3 class="section-title"><i class="fas fa-chart-line"></i> Quick Stats</h3>
        <div class="stats-grid">
            <div class="stat-box"><div class="stat-icon"><i class="fas fa-clock"></i></div><div class="stat-value"><?php echo round($study_time); ?></div><div class="stat-label">Minutes Studied</div></div>
            <div class="stat-box"><div class="stat-icon"><i class="fas fa-file-alt"></i></div><div class="stat-value"><?php echo $test_stats['total_attempts']; ?></div><div class="stat-label">Tests Attempted</div></div>
            <div class="stat-box"><div class="stat-icon"><i class="fas fa-trophy"></i></div><div class="stat-value"><?php echo round($test_stats['avg_percentage'] ?? 0, 1); ?>%</div><div class="stat-label">Average Score</div></div>
            <div class="stat-box"><div class="stat-icon"><i class="fas fa-check-circle"></i></div><div class="stat-value"><?php echo $pass_rate; ?>%</div><div class="stat-label">Pass Rate</div></div>
            <div class="stat-box"><div class="stat-icon"><i class="fas fa-star"></i></div><div class="stat-value"><?php echo round($test_stats['best_score'] ?? 0, 1); ?>%</div><div class="stat-label">Best Score</div></div>
            <div class="stat-box"><div class="stat-icon"><i class="fas fa-hourglass-start"></i></div><div class="stat-value"><?php echo $available_tests; ?></div><div class="stat-label">Pending Tests</div></div>
        </div>
    </div>

    <!-- ══ ADVANCED STATISTICS ══ -->
    <div class="profile-card">
        <h3 class="section-title"><i class="fas fa-chart-pie"></i> Advanced Statistics &amp; Progress</h3>
        <div class="stats-grid">
            <div class="stat-box"><div class="stat-icon"><i class="fas fa-play-circle"></i></div><div class="stat-value"><?php echo round($lecture_time); ?></div><div class="stat-label">Minutes Watching Lectures</div></div>
            <div class="stat-box"><div class="stat-icon"><i class="fas fa-book-reader"></i></div><div class="stat-value"><?php echo $notes_views; ?></div><div class="stat-label">Study Materials Viewed</div></div>
            <div class="stat-box"><div class="stat-icon"><i class="fas fa-video"></i></div><div class="stat-value"><?php echo $lectures_watched; ?></div><div class="stat-label">Lectures Watched</div></div>
            <div class="stat-box"><div class="stat-icon"><i class="fas fa-fire"></i></div><div class="stat-value"><?php echo $current_streak; ?></div><div class="stat-label">Day Streak</div></div>
        </div>
    </div>

    <div class="row">
        <!-- Subject Preferences -->
        <div class="col-lg-6">
            <div class="profile-card">
                <h3 class="section-title"><i class="fas fa-book"></i> Subject Preferences</h3>
                <p class="text-secondary mb-3"><i class="fas fa-info-circle me-2"></i>Select subjects from your branch and semester. You'll receive notifications only for your selected subjects.</p>
                <div class="alert-success" id="subjectUpdateSuccess"><i class="fas fa-check-circle me-2"></i>Subject preferences updated!</div>
                <?php if (empty($subjects)): ?>
                <div class="alert alert-warning"><i class="fas fa-exclamation-triangle me-2"></i>No subjects found for your branch and semester. Please update your branch and semester in Edit Profile.</div>
                <?php else: ?>
                <button type="button" class="select-all-btn mb-3" onclick="toggleSelectAll()"><i class="fas fa-check-double me-2"></i>Select All / Deselect All</button>
                <form id="subjectPreferencesForm">
                    <div class="subject-checkbox-grid">
                        <?php foreach ($subjects as $subject): ?>
                        <label class="subject-checkbox-item <?php echo $subject['is_selected'] ? 'selected' : ''; ?>">
                            <input type="checkbox" name="subjects[]" value="<?php echo $subject['subject_id']; ?>" <?php echo $subject['is_selected'] ? 'checked' : ''; ?> onchange="this.parentElement.classList.toggle('selected', this.checked)">
                            <div class="subject-checkbox-label">
                                <div class="subject-name"><?php echo htmlspecialchars($subject['subject_name']); ?></div>
                                <div class="subject-code"><?php echo htmlspecialchars($subject['subject_code']); ?></div>
                            </div>
                        </label>
                        <?php endforeach; ?>
                    </div>
                    <div class="text-center mt-4">
                        <button type="submit" class="save-btn"><i class="fas fa-save"></i> Save Subject Preferences</button>
                    </div>
                </form>
                <?php endif; ?>
            </div>
        </div>

        <!-- Notification Settings -->
        <div class="col-lg-6">
            <div class="profile-card">
                <h3 class="section-title"><i class="fas fa-bell"></i> Notification Settings</h3>
                <p class="text-secondary mb-3">Choose what notifications you want to receive</p>
                <div class="alert-success" id="notificationUpdateSuccess"><i class="fas fa-check-circle me-2"></i>Notification settings saved!</div>
                <form id="notificationSettingsForm">
                    <div class="settings-item">
                        <div class="settings-label"><div class="settings-icon"><i class="fas fa-file-alt"></i></div><div class="settings-text"><h4>New Tests</h4><p>Get notified when new tests are published</p></div></div>
                        <label class="toggle-switch"><input type="checkbox" name="notify_new_tests" <?php echo $notification_settings['notify_new_tests'] ? 'checked' : ''; ?>><span class="slider"></span></label>
                    </div>
                    <div class="settings-item">
                        <div class="settings-label"><div class="settings-icon"><i class="fas fa-clock"></i></div><div class="settings-text"><h4>Test Deadlines</h4><p>Reminders 24-48 hours before deadline</p></div></div>
                        <label class="toggle-switch"><input type="checkbox" name="notify_test_deadlines" <?php echo $notification_settings['notify_test_deadlines'] ? 'checked' : ''; ?>><span class="slider"></span></label>
                    </div>
                    <div class="settings-item">
                        <div class="settings-label"><div class="settings-icon"><i class="fas fa-book"></i></div><div class="settings-text"><h4>New Materials</h4><p>When new study materials are uploaded</p></div></div>
                        <label class="toggle-switch"><input type="checkbox" name="notify_new_materials" <?php echo $notification_settings['notify_new_materials'] ? 'checked' : ''; ?>><span class="slider"></span></label>
                    </div>
                    <div class="settings-item">
                        <div class="settings-label"><div class="settings-icon"><i class="fas fa-play-circle"></i></div><div class="settings-text"><h4>New Lectures</h4><p>When faculty uploads new video lectures</p></div></div>
                        <label class="toggle-switch"><input type="checkbox" name="notify_new_lectures" <?php echo $notification_settings['notify_new_lectures'] ? 'checked' : ''; ?>><span class="slider"></span></label>
                    </div>
                    <div class="settings-item">
                        <div class="settings-label"><div class="settings-icon"><i class="fas fa-check-circle"></i></div><div class="settings-text"><h4>Test Results</h4><p>When your test results are published</p></div></div>
                        <label class="toggle-switch"><input type="checkbox" name="notify_test_results" <?php echo $notification_settings['notify_test_results'] ? 'checked' : ''; ?>><span class="slider"></span></label>
                    </div>
                    <div class="settings-item">
                        <div class="settings-label"><div class="settings-icon"><i class="fas fa-envelope"></i></div><div class="settings-text"><h4>Email Notifications</h4><p>Send notifications to your email (Coming Soon)</p></div></div>
                        <label class="toggle-switch"><input type="checkbox" name="email_notifications" disabled <?php echo $notification_settings['email_notifications'] ? 'checked' : ''; ?>><span class="slider"></span></label>
                    </div>
                    <div class="text-center mt-4">
                        <button type="submit" class="save-btn"><i class="fas fa-save"></i> Save Notification Settings</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- ══ SUBJECT-WISE PERFORMANCE ══ -->
    <?php if (!empty($subject_performance)): ?>
    <div class="profile-card">
        <h3 class="section-title"><i class="fas fa-chart-bar"></i> Subject-wise Performance</h3>
        <div class="table-responsive">
            <table class="performance-table">
                <thead>
                    <tr><th>Subject</th><th>Tests Taken</th><th>Average Score</th><th>Performance</th></tr>
                </thead>
                <tbody>
                    <?php foreach ($subject_performance as $perf):
                        $avg = round($perf['avg_score'], 1);
                        if ($avg >= 85)     $badge_class = 'score-excellent';
                        elseif ($avg >= 70) $badge_class = 'score-good';
                        elseif ($avg >= 50) $badge_class = 'score-average';
                        else                $badge_class = 'score-poor';
                    ?>
                    <tr>
                        <td data-label="Subject"><?php echo htmlspecialchars($perf['subject_name']); ?></td>
                        <td data-label="Tests Taken"><?php echo $perf['attempts']; ?></td>
                        <td data-label="Average Score"><?php echo $avg; ?>%</td>
                        <td data-label="Performance">
                            <span class="score-badge <?php echo $badge_class; ?>">
                                <?php
                                if ($avg >= 85)     echo '<i class="fas fa-star me-1"></i>Excellent';
                                elseif ($avg >= 70) echo '<i class="fas fa-thumbs-up me-1"></i>Good';
                                elseif ($avg >= 50) echo '<i class="fas fa-minus-circle me-1"></i>Average';
                                else                echo '<i class="fas fa-exclamation-triangle me-1"></i>Needs Work';
                                ?>
                            </span>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php endif; ?>

    <!-- ══ WEEKLY ACTIVITY & RECENT ACTIVITY (equal height) ══ -->
    <div class="row equal-height-row">

        <!-- Weekly Activity -->
        <div class="col-lg-7">
            <div class="profile-card">
                <h3 class="section-title"><i class="fas fa-calendar-week"></i> Weekly Activity</h3>
                <div class="chart-container"><canvas id="weeklyChart"></canvas></div>
            </div>
        </div>

        <!-- Recent Activity -->
        <div class="col-lg-5">
            <div class="profile-card">
                <h3 class="section-title"><i class="fas fa-history"></i> Recent Activity</h3>
                <?php if (!empty($recent_activity)): ?>
                <!-- scrollable wrapper — grows to fill remaining card height -->
                <div class="activity-scroll-wrap">
                    <div class="activity-timeline">
                        <?php foreach ($recent_activity as $activity):
                            $icon = 'fa-circle'; $title = 'Activity';
                            switch ($activity['activity_type']) {
                                case 'lecture_view':   $icon = 'fa-play-circle';  $title = 'Watched a lecture';     break;
                                case 'material_view':  $icon = 'fa-book';         $title = 'Viewed study material';  break;
                                case 'test_attempt':   $icon = 'fa-file-alt';     $title = 'Attempted a test';       break;
                                case 'profile_update': $icon = 'fa-user-edit';    $title = 'Updated profile';        break;
                            }
                            $diff = time() - strtotime($activity['created_at']);
                            if ($diff < 60)            $time_ago = 'Just now';
                            elseif ($diff < 3600)      $time_ago = floor($diff/60).' minutes ago';
                            elseif ($diff < 86400)     $time_ago = floor($diff/3600).' hours ago';
                            else                       $time_ago = floor($diff/86400).' days ago';
                        ?>
                        <div class="activity-item">
                            <div class="activity-content">
                                <div class="activity-title"><i class="fas <?php echo $icon; ?> me-2"></i><?php echo $title; ?></div>
                                <div class="activity-time"><?php echo $time_ago; ?></div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php else: ?>
                <div class="text-center text-secondary py-5">
                    <i class="fas fa-inbox fa-3x mb-3" style="opacity: 0.3;"></i>
                    <p>No recent activity</p>
                </div>
                <?php endif; ?>
            </div>
        </div>

    </div><!-- /.equal-height-row -->

    <!-- ══ 30-DAY PROGRESS OVERVIEW ══ -->
    <div class="profile-card">
        <h3 class="section-title"><i class="fas fa-chart-line"></i> 30-Day Progress Overview</h3>
        <p class="text-secondary mb-4" style="font-size:0.93rem;">
            <i class="fas fa-calendar-alt me-2"></i>Your learning activity over the last 30 days
        </p>

        <?php
        $total_activities_30  = array_sum(array_column($monthly_data, 'activities'));
        $total_lecture_min_30 = array_sum(array_column($monthly_data, 'lecture_minutes'));
        $total_material_30    = array_sum(array_column($monthly_data, 'material_views'));
        $total_tests_30       = array_sum(array_column($monthly_data, 'test_attempts'));
        $max_daily = max(array_map(fn($d) => $d['activities'], $monthly_data) ?: [1]);
        ?>

        <!-- 4 Summary Progress Bars -->
        <div class="row g-4 mb-4">
            <div class="col-md-6">
                <div class="prog-card">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <span class="prog-label"><i class="fas fa-bolt me-2" style="color:#667eea;"></i>Total Activities</span>
                        <span class="prog-val" style="color:#667eea;"><?= $total_activities_30 ?></span>
                    </div>
                    <div class="prog-track">
                        <div class="prog-fill" data-width="100" style="background:linear-gradient(90deg,#667eea,#764ba2);"></div>
                    </div>
                    <div class="prog-sub">Sessions, views &amp; attempts combined</div>
                </div>
            </div>
            <div class="col-md-6">
                <div class="prog-card">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <span class="prog-label"><i class="fas fa-play-circle me-2" style="color:#10b981;"></i>Lecture Minutes</span>
                        <span class="prog-val" style="color:#10b981;"><?= round($total_lecture_min_30) ?> min</span>
                    </div>
                    <div class="prog-track">
                        <?php $lec_pct = $total_activities_30 > 0 ? min(100, round($total_lecture_min_30 / max($total_lecture_min_30,1) * 100)) : 0; ?>
                        <div class="prog-fill" data-width="<?= $lec_pct ?>" style="background:linear-gradient(90deg,#10b981,#059669);"></div>
                    </div>
                    <div class="prog-sub">Time spent watching video lectures</div>
                </div>
            </div>
            <div class="col-md-6">
                <div class="prog-card">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <span class="prog-label"><i class="fas fa-book-open me-2" style="color:#f59e0b;"></i>Materials Viewed</span>
                        <span class="prog-val" style="color:#f59e0b;"><?= $total_material_30 ?></span>
                    </div>
                    <div class="prog-track">
                        <?php $mat_pct = $total_activities_30 > 0 ? min(100, round(($total_material_30 / max($total_activities_30,1)) * 100)) : 0; ?>
                        <div class="prog-fill" data-width="<?= max($mat_pct, $total_material_30 > 0 ? 8 : 0) ?>" style="background:linear-gradient(90deg,#f59e0b,#d97706);"></div>
                    </div>
                    <div class="prog-sub">Notes, PDFs &amp; study resources opened</div>
                </div>
            </div>
            <div class="col-md-6">
                <div class="prog-card">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <span class="prog-label"><i class="fas fa-pencil-alt me-2" style="color:#ef4444;"></i>Tests Attempted</span>
                        <span class="prog-val" style="color:#ef4444;"><?= $total_tests_30 ?></span>
                    </div>
                    <div class="prog-track">
                        <?php $tst_pct = $total_activities_30 > 0 ? min(100, round(($total_tests_30 / max($total_activities_30,1)) * 100)) : 0; ?>
                        <div class="prog-fill" data-width="<?= max($tst_pct, $total_tests_30 > 0 ? 8 : 0) ?>" style="background:linear-gradient(90deg,#ef4444,#dc2626);"></div>
                    </div>
                    <div class="prog-sub">Tests submitted in the last 30 days</div>
                </div>
            </div>
        </div>

        <!-- Daily Activity Bar Chart -->
        <h5 style="font-size:1rem;color:var(--text-primary);font-weight:600;margin-bottom:12px;">
            <i class="fas fa-calendar-check me-2" style="color:var(--primary-solid);"></i>Daily Activity — Last 30 Days
        </h5>
        <div class="daily-bars-wrap">
            <?php foreach ($monthly_data as $day):
                $pct = $max_daily > 0 ? round($day['activities'] / $max_daily * 100) : 0;
                $label = date('d M', strtotime($day['date']));
                $tip = $day['activities'] . ' activities on ' . $label;
                if ($pct === 0)      $barColor = 'rgba(102,126,234,0.12)';
                elseif ($pct >= 70)  $barColor = 'linear-gradient(180deg,#667eea,#764ba2)';
                elseif ($pct >= 35)  $barColor = 'linear-gradient(180deg,#818cf8,#a78bfa)';
                else                 $barColor = 'linear-gradient(180deg,#c4b5fd,#ddd6fe)';
            ?>
                <div class="daily-bar-col" title="<?= htmlspecialchars($tip) ?>">
                    <div class="daily-bar-inner">
                        <div class="daily-bar-fill" style="height:<?= max(4, $pct) ?>%; background:<?= $barColor ?>;"></div>
                    </div>
                    <div class="daily-bar-lbl"><?= date('d', strtotime($day['date'])) ?></div>
                </div>
            <?php endforeach; ?>
        </div>
        <div class="d-flex justify-content-between mt-1 px-1" style="font-size:10px;color:var(--text-secondary);">
            <span><?= date('d M', strtotime($monthly_data[0]['date'])) ?></span>
            <span>Today</span>
        </div>

        <!-- Legend -->
        <div class="d-flex flex-wrap gap-3 mt-3 pt-3" style="border-top:1px solid rgba(102,126,234,0.1);">
            <span style="font-size:12px;color:var(--text-secondary);display:flex;align-items:center;gap:5px;">
                <span style="display:inline-block;width:12px;height:12px;border-radius:3px;background:linear-gradient(135deg,#667eea,#764ba2);"></span>High activity
            </span>
            <span style="font-size:12px;color:var(--text-secondary);display:flex;align-items:center;gap:5px;">
                <span style="display:inline-block;width:12px;height:12px;border-radius:3px;background:linear-gradient(135deg,#818cf8,#a78bfa);"></span>Medium
            </span>
            <span style="font-size:12px;color:var(--text-secondary);display:flex;align-items:center;gap:5px;">
                <span style="display:inline-block;width:12px;height:12px;border-radius:3px;background:linear-gradient(135deg,#c4b5fd,#ddd6fe);"></span>Low
            </span>
            <span style="font-size:12px;color:var(--text-secondary);display:flex;align-items:center;gap:5px;">
                <span style="display:inline-block;width:12px;height:12px;border-radius:3px;background:rgba(102,126,234,0.12);"></span>No activity
            </span>
        </div>
    </div>

</div><!-- /.container-fluid -->

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script>
    // ── COMPLETION CIRCLE ANIMATION ──
    const completion = <?= $profileCompletion ?>;
    const arc = document.getElementById('cpArc');
    const pctT = document.getElementById('cpPct');
    const circumference = 226;
    if (arc) {
        arc.style.strokeDasharray = circumference;
        arc.style.strokeDashoffset = circumference;
        setTimeout(() => {
            arc.style.strokeDashoffset = circumference - (completion / 100) * circumference;
            let cur = 0, step = completion / 60;
            const t = setInterval(() => {
                cur += step;
                if (cur >= completion) { cur = completion; clearInterval(t); }
                pctT.textContent = Math.round(cur) + '%';
            }, 16);
        }, 400);
    }

    // ── ANIMATE PROGRESS BARS ON LOAD ──
    window.addEventListener('load', () => {
        document.querySelectorAll('.prog-fill').forEach(el => {
            const target = el.getAttribute('data-width') || 0;
            setTimeout(() => { el.style.width = target + '%'; }, 300);
        });
    });

    function toggleEditMode() {
        const editForm = document.getElementById('editForm');
        editForm.style.display = editForm.style.display === 'none' ? 'block' : 'none';
    }

    document.getElementById('profileForm').addEventListener('submit', async (e) => {
        e.preventDefault();
        const formData = new FormData(e.target);
        formData.append('action', 'update_profile');
        const response = await fetch('', { method: 'POST', body: formData });
        const data = await response.json();
        if (data.success) {
            if (arc) arc.style.strokeDashoffset = circumference - (data.profile_completion / 100) * circumference;
            if (pctT) pctT.textContent = data.profile_completion + '%';
            const successAlert = document.getElementById('profileUpdateSuccess');
            successAlert.style.display = 'block';
            setTimeout(() => { successAlert.style.display = 'none'; location.reload(); }, 2000);
        }
    });

    document.getElementById('notificationSettingsForm').addEventListener('submit', async (e) => {
        e.preventDefault();
        const formData = new FormData(e.target);
        formData.append('action', 'update_notification_settings');
        const response = await fetch('', { method: 'POST', body: formData });
        const data = await response.json();
        if (data.success) {
            const successAlert = document.getElementById('notificationUpdateSuccess');
            successAlert.style.display = 'block';
            setTimeout(() => successAlert.style.display = 'none', 3000);
        }
    });

    document.getElementById('subjectPreferencesForm').addEventListener('submit', async (e) => {
        e.preventDefault();
        const formData = new FormData(e.target);
        formData.append('action', 'update_subject_preferences');
        const response = await fetch('', { method: 'POST', body: formData });
        const data = await response.json();
        if (data.success) {
            const successAlert = document.getElementById('subjectUpdateSuccess');
            successAlert.style.display = 'block';
            setTimeout(() => successAlert.style.display = 'none', 3000);
        }
    });

    function toggleSelectAll() {
        const checkboxes = document.querySelectorAll('input[name="subjects[]"]');
        const allChecked = Array.from(checkboxes).every(cb => cb.checked);
        checkboxes.forEach(cb => {
            cb.checked = !allChecked;
            cb.parentElement.classList.toggle('selected', !allChecked);
        });
    }

    const weeklyData = <?php echo json_encode($weekly_data); ?>;
    new Chart(document.getElementById('weeklyChart').getContext('2d'), {
        type: 'bar',
        data: {
            labels: weeklyData.map(d => new Date(d.date).toLocaleDateString('en-US', { weekday: 'short' })),
            datasets: [{
                label: 'Activities',
                data: weeklyData.map(d => d.count),
                backgroundColor: 'rgba(102, 126, 234, 0.8)',
                borderColor: 'rgba(102, 126, 234, 1)',
                borderWidth: 2,
                borderRadius: 8
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: { legend: { display: false } },
            scales: {
                y: { beginAtZero: true, ticks: { stepSize: 1, color: '#64748b' }, grid: { color: 'rgba(102, 126, 234, 0.1)' } },
                x: { ticks: { color: '#64748b' }, grid: { display: false } }
            }
        }
    });
</script>
</body>
</html>