<?php
ini_set('display_errors', 1);
error_reporting(E_ALL);
session_start();

if (!isset($_SESSION['teacher_id'])) {
    header("Location: teacher_login.php");
    exit;
}

$teacher_id = $_SESSION['teacher_id'];
include "../config.php";

// Accept either:
// - id=<test_id> (from My Tests)
// - attempt_id=<attempt_id> (from notifications)
$test_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$attempt_from_notif = isset($_GET['attempt_id']) ? (int)$_GET['attempt_id'] : 0;

if (!$test_id && $attempt_from_notif) {
    // Resolve attempt_id → test_id and verify ownership
    $res_sql = "
        SELECT ta.test_id
        FROM test_attempts ta
        JOIN tests t ON ta.test_id = t.test_id
        WHERE ta.attempt_id = ? AND t.teacher_id = ?
        LIMIT 1
    ";
    $stmt = $conn->prepare($res_sql);
    $stmt->bind_param("ii", $attempt_from_notif, $teacher_id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $test_id = (int)($row['test_id'] ?? 0);
}

// If still no test id, show a teacher-wide pending grading hub (used by sidebar "Grade Papers")
$is_hub_mode = false;
if (!$test_id) {
    $is_hub_mode = true;
}

$test = null;
if (!$is_hub_mode) {
    // Verify test belongs to teacher
    $test_sql = "SELECT * FROM tests WHERE test_id = ? AND teacher_id = ?";
    $stmt = $conn->prepare($test_sql);
    $stmt->bind_param("ii", $test_id, $teacher_id);
    $stmt->execute();
    $test = $stmt->get_result()->fetch_assoc();

    if (!$test) {
        die("Test not found or you don't have permission");
    }
}

// Handle marking submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_marks'])) {
    $answer_id = (int)$_POST['answer_id'];
    $marks = (float)$_POST['marks'];
    $remarks = trim($_POST['remarks']);
    
    // Update theory answer
    $update_sql = "UPDATE test_theory_answers SET marks_obtained = ?, teacher_remarks = ? WHERE answer_id = ?";
    $stmt = $conn->prepare($update_sql);
    $stmt->bind_param("dsi", $marks, $remarks, $answer_id);
    $stmt->execute();
    
    // Get attempt_id for this answer
    $attempt_sql = "SELECT attempt_id FROM test_theory_answers WHERE answer_id = ?";
    $stmt = $conn->prepare($attempt_sql);
    $stmt->bind_param("i", $answer_id);
    $stmt->execute();
    $attempt_id = (int)($stmt->get_result()->fetch_assoc()['attempt_id'] ?? 0);

    // Resolve test_id from attempt to safely redirect and validate ownership
    $tid_sql = "
        SELECT ta.test_id
        FROM test_attempts ta
        JOIN tests t ON ta.test_id = t.test_id
        WHERE ta.attempt_id = ? AND t.teacher_id = ?
        LIMIT 1
    ";
    $stmt = $conn->prepare($tid_sql);
    $stmt->bind_param("ii", $attempt_id, $teacher_id);
    $stmt->execute();
    $tid_row = $stmt->get_result()->fetch_assoc();
    $resolved_test_id = (int)($tid_row['test_id'] ?? 0);
    if (!$resolved_test_id) {
        die("Invalid attempt or permission denied");
    }
    $test_id = $resolved_test_id;
    
    // Check if all theory questions are checked for this attempt
    $check_all_sql = "
    SELECT COUNT(*) as total,
           SUM(CASE WHEN marks_obtained IS NOT NULL THEN 1 ELSE 0 END) as checked
    FROM test_theory_answers 
    WHERE attempt_id = ?";
    $stmt = $conn->prepare($check_all_sql);
    $stmt->bind_param("i", $attempt_id);
    $stmt->execute();
    $check_result = $stmt->get_result()->fetch_assoc();
    
    // If all theory questions are checked, update attempt status and calculate total
    if ($check_result['total'] == $check_result['checked']) {
        // Get MCQ marks
        $mcq_marks_sql = "SELECT COALESCE(SUM(marks_obtained), 0) as mcq_marks FROM test_mcq_answers WHERE attempt_id = ?";
        $stmt = $conn->prepare($mcq_marks_sql);
        $stmt->bind_param("i", $attempt_id);
        $stmt->execute();
        $mcq_marks = $stmt->get_result()->fetch_assoc()['mcq_marks'];
        
        // Get theory marks
        $theory_marks_sql = "SELECT COALESCE(SUM(marks_obtained), 0) as theory_marks FROM test_theory_answers WHERE attempt_id = ?";
        $stmt = $conn->prepare($theory_marks_sql);
        $stmt->bind_param("i", $attempt_id);
        $stmt->execute();
        $theory_marks = $stmt->get_result()->fetch_assoc()['theory_marks'];
        
        $total_obtained = $mcq_marks + $theory_marks;
        
        // Get total marks and passing marks from test
        $test_info_sql = "SELECT total_marks, passing_marks FROM tests WHERE test_id = ?";
        $stmt = $conn->prepare($test_info_sql);
        $stmt->bind_param("i", $test_id);
        $stmt->execute();
        $test_info = $stmt->get_result()->fetch_assoc();
        
        $percentage = ($test_info['total_marks'] > 0) ? (($total_obtained / $test_info['total_marks']) * 100) : 0;
        // PASS if percentage > 20, FAIL if percentage <= 20
        $pass_status = ($percentage > 20) ? 'pass' : 'fail';
        
        // Update attempt
         $update_attempt_sql = "UPDATE test_attempts SET 
        total_marks_obtained = ?, 
        percentage = ?, 
        pass_status = ?, 
        attempt_status = 'checked'
        WHERE attempt_id = ?";
        $stmt = $conn->prepare($update_attempt_sql);
        $stmt->bind_param("ddsi", $total_obtained, $percentage, $pass_status, $attempt_id);
        $stmt->execute();
    }
    
    $_SESSION['success_message'] = "Marks submitted successfully!";
    // Keep the teacher on the same student's attempt after submit.
    $keep_attempt = isset($_POST['keep_attempt_id']) ? (int)$_POST['keep_attempt_id'] : 0;
    $redir = "check_theory.php?id=$test_id";
    if ($keep_attempt) $redir .= "&attempt=" . $keep_attempt;
    header("Location: $redir");
    exit;
}

// Get submissions list
$submissions = [];
if (!$is_hub_mode) {
    $submissions_sql = "
    SELECT 
        ta.attempt_id,
        ta.student_id,
        s.full_name as student_name,
        ta.submitted_at,
        COUNT(DISTINCT tans.answer_id) as total_questions,
        SUM(CASE WHEN tans.marks_obtained IS NOT NULL THEN 1 ELSE 0 END) as checked_questions
    FROM test_attempts ta
    JOIN students s ON ta.student_id = s.student_id
    LEFT JOIN test_theory_answers tans ON ta.attempt_id = tans.attempt_id
    WHERE ta.test_id = ? AND ta.attempt_status IN ('submitted','checked')
    GROUP BY ta.attempt_id
    ORDER BY ta.submitted_at DESC";

    $stmt = $conn->prepare($submissions_sql);
    $stmt->bind_param("i", $test_id);
    $stmt->execute();
    $submissions = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
} else {
    // Hub mode: show pending attempts across all tests for this teacher
    $submissions_sql = "
    SELECT
        ta.attempt_id,
        ta.test_id,
        t.title as test_title,
        ta.student_id,
        s.full_name as student_name,
        ta.submitted_at,
        COUNT(DISTINCT tans.answer_id) as total_questions,
        SUM(CASE WHEN tans.marks_obtained IS NOT NULL THEN 1 ELSE 0 END) as checked_questions
    FROM test_attempts ta
    JOIN tests t ON ta.test_id = t.test_id
    JOIN students s ON ta.student_id = s.student_id
    LEFT JOIN test_theory_answers tans ON ta.attempt_id = tans.attempt_id
    WHERE t.teacher_id = ?
      AND t.test_type IN ('theory','mixed')
      AND ta.attempt_status IN ('submitted','checked')
    GROUP BY ta.attempt_id
    ORDER BY ta.submitted_at DESC
    LIMIT 200";

    $stmt = $conn->prepare($submissions_sql);
    $stmt->bind_param("i", $teacher_id);
    $stmt->execute();
    $submissions = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}

// Get selected attempt details
$selected_attempt_id = isset($_GET['attempt']) ? (int)$_GET['attempt'] : 0;
if (!$selected_attempt_id && $attempt_from_notif) {
    $selected_attempt_id = $attempt_from_notif;
}
$theory_answers = [];

if ($selected_attempt_id) {
    $answers_sql = "
    SELECT 
        tans.*,
        tq.question_text,
        tq.marks as max_marks,
        s.full_name as student_name,
        ta.submitted_at
    FROM test_theory_answers tans
    JOIN test_theory_questions tq ON tans.question_id = tq.question_id
    JOIN test_attempts ta ON tans.attempt_id = ta.attempt_id
    JOIN students s ON ta.student_id = s.student_id
    WHERE tans.attempt_id = ?
    ORDER BY tans.question_id";
    
    $stmt = $conn->prepare($answers_sql);
    $stmt->bind_param("i", $selected_attempt_id);
    $stmt->execute();
    $theory_answers = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Check Theory Answers | PolyTeach</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    
    <style>
        :root {
            --primary-gradient: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            --primary-solid: #667eea;
            --success: #10b981;
            --danger: #ef4444;
            --warning: #f59e0b;
            --info: #3b82f6;
            --text-primary: #1e293b;
            --text-secondary: #64748b;
            --card-bg: rgba(255, 255, 255, 0.95);
            --shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.1);
        }
        
        * { font-family: 'Inter', sans-serif; margin: 0; padding: 0; box-sizing: border-box; }
        
        body {
            background: linear-gradient(135deg, #f8fafc 0%, #e2e8f0 100%);
            color: var(--text-primary);
            min-height: 100vh;
        }
        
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
            top: 0;
            left: 0;
            right: 0;
            height: 4px;
            background: linear-gradient(90deg, transparent, rgba(255,255,255,0.5), transparent);
            animation: shimmer 3s infinite;
        }
        
        @keyframes shimmer {
            0% { transform: translateX(-100%); }
            100% { transform: translateX(100%); }
        }
        
        .back-btn, .btn-dashboard {
            background: rgba(255,255,255,0.2);
            backdrop-filter: blur(10px);
            border: 1px solid rgba(255,255,255,0.3);
            color: white;
            padding: 12px 24px;
            border-radius: 50px;
            text-decoration: none;
            font-weight: 500;
            transition: all 0.3s ease;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            margin: 0.25rem;
        }
        
        .back-btn:hover, .btn-dashboard:hover {
            background: rgba(255,255,255,0.9);
            color: var(--primary-solid);
            transform: translateY(-2px);
        }
        
        .container-check {
            max-width: 1400px;
            margin: 0 auto;
            padding: 0 1rem 2rem;
        }
        
        .two-column-layout {
            display: grid;
            grid-template-columns: 350px 1fr;
            gap: 2rem;
        }
        
        .submissions-list {
            background: var(--card-bg);
            border-radius: 20px;
            padding: 1.5rem;
            box-shadow: var(--shadow);
            height: fit-content;
            position: sticky;
            top: 20px;
        }
        
        .list-title {
            font-weight: 700;
            margin-bottom: 1.5rem;
            color: var(--text-primary);
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }
        
        .submission-item {
            padding: 1rem;
            margin-bottom: 0.75rem;
            border-radius: 12px;
            border: 2px solid #e5e7eb;
            cursor: pointer;
            transition: all 0.3s ease;
            text-decoration: none;
            display: block;
        }
        
        .submission-item:hover {
            border-color: var(--primary-solid);
            background: rgba(102, 126, 234, 0.05);
            transform: translateX(4px);
        }
        
        .submission-item.active {
            border-color: var(--primary-solid);
            background: rgba(102, 126, 234, 0.1);
        }
        
        .student-name {
            font-weight: 600;
            color: var(--text-primary);
            margin-bottom: 0.5rem;
            word-break: break-word;
        }
        
        .submission-meta {
            display: flex;
            justify-content: space-between;
            font-size: 0.85rem;
            color: var(--text-secondary);
            flex-wrap: wrap;
            gap: 0.5rem;
        }
        
        .progress-indicator {
            display: flex;
            align-items: center;
            gap: 0.5rem;
            margin-top: 0.5rem;
        }
        
        .progress-bar-mini {
            flex: 1;
            height: 6px;
            background: #e5e7eb;
            border-radius: 3px;
            overflow: hidden;
        }
        
        .progress-fill {
            height: 100%;
            background: var(--success);
            transition: width 0.3s ease;
        }
        
        .progress-fill.partial {
            background: var(--warning);
        }
        
        .checking-area {
            background: var(--card-bg);
            border-radius: 20px;
            padding: 2rem;
            box-shadow: var(--shadow);
        }
        
        .answer-card {
            background: white;
            border-radius: 16px;
            padding: 2rem;
            margin-bottom: 2rem;
            border: 2px solid #e5e7eb;
        }
        
        .answer-header {
            display: flex;
            justify-content: space-between;
            align-items: start;
            margin-bottom: 1.5rem;
            padding-bottom: 1rem;
            border-bottom: 2px solid #e5e7eb;
            flex-wrap: wrap;
            gap: 1rem;
        }
        
        .question-number {
            background: var(--primary-gradient);
            color: white;
            padding: 8px 16px;
            border-radius: 12px;
            font-weight: 600;
            white-space: nowrap;
        }
        
        .max-marks {
            background: rgba(102, 126, 234, 0.1);
            color: var(--primary-solid);
            padding: 8px 16px;
            border-radius: 12px;
            font-weight: 600;
            white-space: nowrap;
        }
        
        .question-text {
            font-size: 1.05rem;
            line-height: 1.7;
            color: var(--text-primary);
            margin-bottom: 1.5rem;
            font-weight: 500;
        }
        
        .submitted-file {
            background: rgba(102, 126, 234, 0.05);
            border-radius: 12px;
            padding: 1.5rem;
            margin-bottom: 1.5rem;
        }
        
        .file-preview {
            display: flex;
            align-items: center;
            gap: 1rem;
            margin-bottom: 1rem;
            flex-wrap: wrap;
        }
        
        .file-icon {
            width: 60px;
            height: 60px;
            background: var(--primary-gradient);
            color: white;
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.8rem;
            flex-shrink: 0;
        }
        
        .file-info {
            flex: 1;
            min-width: 200px;
        }
        
        .file-name {
            font-weight: 600;
            color: var(--text-primary);
            margin-bottom: 0.25rem;
            word-break: break-word;
        }
        
        .file-meta {
            font-size: 0.85rem;
            color: var(--text-secondary);
        }
        
        .btn-view-file {
            background: var(--primary-solid);
            color: white;
            padding: 10px 24px;
            border-radius: 8px;
            text-decoration: none;
            font-weight: 500;
            transition: all 0.3s ease;
            display: inline-block;
            white-space: nowrap;
        }
        
        .btn-view-file:hover {
            background: var(--secondary);
            transform: translateY(-2px);
            color: white;
        }
        
        .marking-form {
            background: rgba(59, 130, 246, 0.05);
            border: 2px solid var(--info);
            border-radius: 12px;
            padding: 1.5rem;
        }
        
        .form-label {
            font-weight: 600;
            color: var(--text-primary);
            margin-bottom: 0.5rem;
            display: block;
        }
        
        .form-control {
            padding: 12px 16px;
            border: 2px solid #e5e7eb;
            border-radius: 12px;
            font-size: 0.95rem;
            transition: all 0.3s ease;
            width: 100%;
        }
        
        .form-control:focus {
            border-color: var(--primary-solid);
            box-shadow: 0 0 0 4px rgba(102, 126, 234, 0.1);
            outline: none;
        }
        
        .marks-input-group {
            display: flex;
            gap: 1rem;
            margin-bottom: 1.5rem;
        }
        
        .marks-input {
            flex: 1;
        }
        
        .btn-submit {
            background: var(--primary-gradient);
            color: white;
            border: none;
            padding: 12px 32px;
            border-radius: 12px;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.3s ease;
            display: inline-flex;
            align-items: center;
            gap: 0.5rem;
            width: 100%;
            justify-content: center;
        }
        
        .btn-submit:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 25px rgba(102, 126, 234, 0.3);
        }
        
        .already-checked {
            background: rgba(16, 185, 129, 0.1);
            border: 2px solid var(--success);
            border-radius: 12px;
            padding: 1.5rem;
            margin-top: 1rem;
        }
        
        .checked-badge {
            display: inline-flex;
            align-items: center;
            gap: 0.5rem;
            background: var(--success);
            color: white;
            padding: 8px 16px;
            border-radius: 12px;
            font-weight: 600;
            margin-bottom: 1rem;
        }
        
        .awarded-marks {
            font-size: 1.5rem;
            font-weight: 700;
            color: var(--success);
            margin-bottom: 0.5rem;
        }
        
        .teacher-remarks {
            background: white;
            border-radius: 8px;
            padding: 1rem;
            margin-top: 1rem;
        }
        
        .remarks-label {
            font-weight: 600;
            color: var(--text-secondary);
            margin-bottom: 0.5rem;
        }
        
        .no-submissions {
            text-align: center;
            padding: 4rem 2rem;
            color: var(--text-secondary);
        }
        
        .no-submissions i {
            font-size: 4rem;
            opacity: 0.5;
            margin-bottom: 1rem;
        }
        
        .alert {
            padding: 1rem 1.5rem;
            border-radius: 12px;
            margin-bottom: 1.5rem;
            display: flex;
            align-items: center;
            gap: 1rem;
        }
        
        .alert-success {
            background: rgba(16, 185, 129, 0.1);
            border-left: 4px solid var(--success);
            color: var(--success);
        }
        
        @media (max-width: 1200px) {
            .two-column-layout {
                grid-template-columns: 300px 1fr;
            }
        }
        
        @media (max-width: 1024px) {
            .two-column-layout {
                grid-template-columns: 1fr;
            }
            
            .submissions-list {
                position: static;
            }
        }
        
        @media (max-width: 768px) {
            .page-header {
                padding: 1.5rem;
            }
            
            .container-check {
                padding: 0 0.75rem 2rem;
            }
            
            .checking-area {
                padding: 1.5rem;
            }
            
            .answer-card {
                padding: 1.5rem;
            }
            
            .file-preview {
                flex-direction: column;
                align-items: stretch;
            }
            
            .file-info {
                min-width: 100%;
            }
            
            .btn-view-file {
                width: 100%;
                text-align: center;
            }
            
            .answer-header {
                flex-direction: column;
                align-items: stretch;
            }
            
            .page-header h1 {
                font-size: 1.5rem !important;
            }
            
            .page-header p {
                font-size: 0.9rem;
            }
        }
        
        @media (max-width: 576px) {
            .back-btn, .btn-dashboard {
                width: 100%;
                justify-content: center;
                margin: 0.25rem 0;
            }
            
            .submissions-list {
                padding: 1rem;
            }
            
            .list-title {
                font-size: 1rem;
            }
            
            .submission-item {
                padding: 0.75rem;
            }
            
            .student-name {
                font-size: 0.9rem;
            }
            
            .submission-meta {
                font-size: 0.75rem;
            }
            
            .question-number, .max-marks {
                width: 100%;
                text-align: center;
            }
            
            .awarded-marks {
                font-size: 1.2rem;
            }
        }
    </style>
</head>

<body>
    <div class="container-check">
        <!-- Header -->
        <div class="page-header">
            <div class="row align-items-center">
                <div class="col-md-8">
                    <h1 class="h3 mb-2 fw-bold">
                        <i class="fas fa-clipboard-check me-3"></i>
                        Check Theory Answers
                    </h1>
                    <p class="mb-0 opacity-90">
                        <?php if ($is_hub_mode): ?>
                            Papers awaiting grading
                        <?php else: ?>
                            <?php echo htmlspecialchars($test['title']); ?>
                        <?php endif; ?>
                    </p>
                </div>
                <div class="col-md-4 text-md-end mt-3 mt-md-0">
                    <a href="teacher_dashboard.php" class="btn-dashboard">
                        <i class="fas fa-home"></i>
                        Dashboard
                    </a>
                    <a href="my_tests.php" class="back-btn">
                        <i class="fas fa-arrow-left"></i>
                        Back to My Tests
                    </a>
                </div>
            </div>
        </div>

        <?php if (isset($_SESSION['success_message'])): ?>
        <div class="alert alert-success">
            <i class="fas fa-check-circle"></i>
            <span><?php echo $_SESSION['success_message']; unset($_SESSION['success_message']); ?></span>
        </div>
        <?php endif; ?>

        <?php if (empty($submissions)): ?>
            <div class="no-submissions">
                <i class="fas fa-inbox"></i>
                <h3 class="fw-bold mb-3">No Submissions Yet</h3>
                <p class="lead">
                    <?php echo $is_hub_mode ? "No papers are waiting for grading right now." : "Students haven't submitted answers for this test"; ?>
                </p>
            </div>
        <?php else: ?>
            <div class="two-column-layout">
                <!-- Submissions List -->
                <div class="submissions-list">
                    <div class="list-title">
                        <i class="fas fa-users"></i>
                        <?php echo $is_hub_mode ? "Papers to Grade" : "Student Submissions"; ?> (<?php echo count($submissions); ?>)
                    </div>
                    
                    <?php foreach ($submissions as $submission): 
                        $progress = $submission['total_questions'] > 0 ? 
                            ($submission['checked_questions'] / $submission['total_questions']) * 100 : 0;
                        $is_complete = ($submission['checked_questions'] == $submission['total_questions']);
                    ?>
                    <a href="?id=<?php echo $is_hub_mode ? (int)$submission['test_id'] : $test_id; ?>&attempt=<?php echo $submission['attempt_id']; ?>" 
                       class="submission-item <?php echo ($selected_attempt_id == $submission['attempt_id']) ? 'active' : ''; ?>">
                        <div class="student-name"><?php echo htmlspecialchars($submission['student_name']); ?></div>
                        <?php if ($is_hub_mode): ?>
                            <div style="font-size:0.85rem;color:var(--text-secondary);margin-top:-2px;">
                                <?php echo htmlspecialchars($submission['test_title']); ?>
                            </div>
                        <?php endif; ?>
                        <div class="submission-meta">
                            <span>
                                <i class="fas fa-calendar"></i>
                                <?php echo date('M j, g:i A', strtotime($submission['submitted_at'])); ?>
                            </span>
                        </div>
                        <div class="progress-indicator">
                            <div class="progress-bar-mini">
                                <div class="progress-fill <?php echo $is_complete ? '' : 'partial'; ?>" 
                                     style="width: <?php echo $progress; ?>%"></div>
                            </div>
                            <span style="font-size: 0.75rem; color: var(--text-secondary); white-space: nowrap;">
                                <?php echo $submission['checked_questions']; ?>/<?php echo $submission['total_questions']; ?>
                            </span>
                        </div>
                    </a>
                    <?php endforeach; ?>
                </div>

                <!-- Checking Area -->
                <div class="checking-area">
                    <?php if (empty($theory_answers)): ?>
                        <div class="no-submissions">
                            <i class="fas fa-hand-pointer"></i>
                            <h3 class="fw-bold mb-3">Select a Student</h3>
                            <p class="lead">Choose a student from the list to check their answers</p>
                        </div>
                    <?php else: ?>
                        <?php foreach ($theory_answers as $index => $answer): 
                            $is_checked = ($answer['marks_obtained'] !== null);
                        ?>
                        <div class="answer-card">
                            <div class="answer-header">
                                <span class="question-number">
                                    <i class="fas fa-pen"></i>
                                    Question <?php echo $index + 1; ?>
                                </span>
                                <span class="max-marks">
                                    <i class="fas fa-star"></i>
                                    Max: <?php echo $answer['max_marks']; ?> marks
                                </span>
                            </div>
                            
                            <div class="question-text">
                                <?php echo nl2br(htmlspecialchars($answer['question_text'])); ?>
                            </div>
                            
                            <?php if ($answer['answer_file_path']): ?>
                            <div class="submitted-file">
                                <div class="file-preview">
                                    <div class="file-icon">
                                        <i class="fas fa-file-<?php echo $answer['answer_file_type'] === 'pdf' ? 'pdf' : 'image'; ?>"></i>
                                    </div>
                                    <div class="file-info">
                                        <div class="file-name">
                                            <?php echo htmlspecialchars($answer['student_name']); ?>'s Answer
                                        </div>
                                        <div class="file-meta">
                                            Submitted <?php echo date('M j, Y • g:i A', strtotime($answer['submitted_at'])); ?>
                                        </div>
                                    </div>
                                    <a href="<?php echo htmlspecialchars($answer['answer_file_path']); ?>" 
                                       target="_blank" class="btn-view-file">
                                        <i class="fas fa-external-link-alt"></i> View Answer
                                    </a>
                                </div>
                            </div>
                            
                            <?php if ($is_checked): ?>
                                <div class="already-checked">
                                    <div class="checked-badge">
                                        <i class="fas fa-check-circle"></i>
                                        Already Checked
                                    </div>
                                    <div class="awarded-marks">
                                        <?php echo number_format($answer['marks_obtained'], 1); ?> / <?php echo $answer['max_marks']; ?> marks
                                    </div>
                                    <?php if ($answer['teacher_remarks']): ?>
                                    <div class="teacher-remarks">
                                        <div class="remarks-label">Your Feedback:</div>
                                        <div><?php echo nl2br(htmlspecialchars($answer['teacher_remarks'])); ?></div>
                                    </div>
                                    <?php endif; ?>
                                </div>
                            <?php else: ?>
                                <form method="POST" class="marking-form">
                                    <input type="hidden" name="answer_id" value="<?php echo $answer['answer_id']; ?>">
                                    <input type="hidden" name="keep_attempt_id" value="<?php echo $selected_attempt_id; ?>">
                                    
                                    <div class="marks-input-group">
                                        <div class="marks-input">
                                            <label class="form-label">
                                                Marks Obtained <span style="color: var(--danger);">*</span>
                                            </label>
                                            <input type="number" name="marks" class="form-control" 
                                                   min="0" max="<?php echo $answer['max_marks']; ?>" 
                                                   step="0.5" placeholder="Enter marks" required>
                                        </div>
                                    </div>
                                    
                                    <div class="mb-3">
                                        <label class="form-label">Feedback / Remarks</label>
                                        <textarea name="remarks" class="form-control" rows="3" 
                                                  placeholder="Add feedback for the student (optional)"></textarea>
                                    </div>
                                    
                                    <button type="submit" name="submit_marks" class="btn-submit">
                                        <i class="fas fa-check"></i>
                                        Submit Marks
                                    </button>
                                </form>
                            <?php endif; ?>
                            <?php else: ?>
                            <div class="no-submissions">
                                <i class="fas fa-exclamation-triangle"></i>
                                <p>No answer submitted for this question</p>
                            </div>
                            <?php endif; ?>
                        </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>