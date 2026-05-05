<?php
ini_set('display_errors', 1);
error_reporting(E_ALL);
session_start();

if (!isset($_SESSION['student_id'])) {
    header("Location: student_login.php");
    exit;
}

$student_id = $_SESSION['student_id'];
include "../config.php";

// Get test ID
$test_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if (!$test_id) {
    header("Location: exams.php");
    exit;
}

// Get test attempt details
$attempt_sql = "
SELECT 
    ta.*,
    t.title,
    t.test_type,
    t.total_marks,
    t.passing_marks,
    t.show_correct_answers,
    t.time_limit_minutes,
    sm.subject_name,
    sm.subject_code,
    teach.full_name AS teacher_name
FROM test_attempts ta
JOIN tests t ON ta.test_id = t.test_id
JOIN subjects_master sm ON t.subject_id = sm.subject_id
JOIN teachers teach ON t.teacher_id = teach.teacher_id
WHERE ta.test_id = ? AND ta.student_id = ?";

$stmt = $conn->prepare($attempt_sql);
$stmt->bind_param("ii", $test_id, $student_id);
$stmt->execute();
$attempt = $stmt->get_result()->fetch_assoc();

if (!$attempt) {
    die("No attempt found for this test");
}

// Get MCQ answers with questions
$mcq_results = [];
if ($attempt['test_type'] === 'mcq' || $attempt['test_type'] === 'mixed') {
    $mcq_sql = "
    SELECT 
        q.question_id,
        q.question_text,
        q.option_a,
        q.option_b,
        q.option_c,
        q.option_d,
        q.correct_option,
        q.marks,
        a.selected_option,
        a.is_correct,
        a.marks_obtained
    FROM test_mcq_questions q
    LEFT JOIN test_mcq_answers a ON q.question_id = a.question_id AND a.attempt_id = ?
    WHERE q.test_id = ?
    ORDER BY q.question_id";
    
    $stmt = $conn->prepare($mcq_sql);
    $stmt->bind_param("ii", $attempt['attempt_id'], $test_id);
    $stmt->execute();
    $mcq_results = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}

// Get Theory answers with questions
$theory_results = [];
if ($attempt['test_type'] === 'theory' || $attempt['test_type'] === 'mixed') {
    $theory_sql = "
    SELECT 
        q.question_id,
        q.question_text,
        q.marks AS max_marks,
        a.answer_file_path,
        a.answer_file_type,
        a.marks_obtained,
        a.teacher_remarks,
        a.submitted_at
    FROM test_theory_questions q
    LEFT JOIN test_theory_answers a ON q.question_id = a.question_id AND a.attempt_id = ?
    WHERE q.test_id = ?
    ORDER BY q.question_id";
    
    $stmt = $conn->prepare($theory_sql);
    $stmt->bind_param("ii", $attempt['attempt_id'], $test_id);
    $stmt->execute();
    $theory_results = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}

// Calculate statistics for MCQ
$mcq_stats = [
    'total' => count($mcq_results),
    'correct' => 0,
    'wrong' => 0,
    'unanswered' => 0,
    'total_marks' => 0,
    'obtained_marks' => 0
];

foreach ($mcq_results as $mcq) {
    $mcq_stats['total_marks'] += $mcq['marks'];
    if ($mcq['selected_option'] === null) {
        $mcq_stats['unanswered']++;
    } elseif ($mcq['is_correct']) {
        $mcq_stats['correct']++;
        $mcq_stats['obtained_marks'] += $mcq['marks_obtained'];
    } else {
        $mcq_stats['wrong']++;
    }
}

// Calculate statistics for Theory
$theory_stats = [
    'total' => count($theory_results),
    'submitted' => 0,
    'checked' => 0,
    'pending' => 0,
    'total_marks' => 0,
    'obtained_marks' => 0
];

foreach ($theory_results as $theory) {
    $theory_stats['total_marks'] += $theory['max_marks'];
    if ($theory['answer_file_path']) {
        $theory_stats['submitted']++;
        if ($theory['marks_obtained'] !== null) {
            $theory_stats['checked']++;
            $theory_stats['obtained_marks'] += $theory['marks_obtained'];
        } else {
            $theory_stats['pending']++;
        }
    }
}

// Time taken formatting
$time_taken_minutes = round($attempt['time_taken_seconds'] / 60, 1);

// ── FIXED: Determine result display correctly ──
// Only show PASS/FAIL when test is fully checked and no theory pending
$is_fully_checked = ($attempt['attempt_status'] === 'checked' || $attempt['attempt_status'] === 'finalized');
$has_pending_theory = ($theory_stats['pending'] > 0);
$show_result = $is_fully_checked && !$has_pending_theory;

$is_pass = false;
$show_pass_fail_badge = false;

if ($show_result && $attempt['total_marks_obtained'] !== null) {
    $percentage_for_result = $attempt['percentage'];
    if ($percentage_for_result === null && $attempt['total_marks'] > 0) {
        $percentage_for_result = ($attempt['total_marks_obtained'] / $attempt['total_marks']) * 100;
    }

    if ($percentage_for_result !== null) {
        // PASS if percentage > 20, FAIL if percentage <= 20
        $is_pass = ($percentage_for_result > 20);
        $show_pass_fail_badge = true;
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Test Result | PolyTeach</title>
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
        
        .result-header {
            background: var(--primary-gradient);
            color: white;
            padding: 2rem;
            border-radius: 24px;
            margin-bottom: 2rem;
            box-shadow: var(--shadow);
            text-align: center;
        }
        
        .result-header h1 {
            font-size: 2rem;
            font-weight: 700;
            margin-bottom: 0.5rem;
        }
        
        .result-header .subject-info {
            font-size: 1.1rem;
            opacity: 0.95;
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
            transition: all 0.3s ease;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            margin-top: 1rem;
        }
        
        .back-btn:hover {
            background: rgba(255,255,255,0.9);
            color: var(--primary-solid);
            transform: translateY(-2px);
        }
        
        .container-result {
            max-width: 1200px;
            margin: 0 auto;
            padding: 0 1.5rem 2rem;
        }
        
        .score-card {
            background: var(--card-bg);
            border-radius: 24px;
            padding: 2.5rem;
            margin-bottom: 2rem;
            box-shadow: var(--shadow);
            text-align: center;
            position: relative;
            overflow: hidden;
        }
        
        .score-card::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            height: 6px;
            background: var(--primary-gradient);
        }
        
        .score-circle {
            width: 200px;
            height: 200px;
            margin: 0 auto 2rem;
            border-radius: 50%;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            position: relative;
        }

        /* Default: neutral/good (no pass/fail badge or passed) */
        .score-circle.neutral {
            background: linear-gradient(135deg, rgba(102, 126, 234, 0.1), rgba(118, 75, 162, 0.1));
            border: 8px solid var(--primary-solid);
        }

        .score-circle.passed {
            background: linear-gradient(135deg, rgba(16, 185, 129, 0.1), rgba(5, 150, 105, 0.1));
            border: 8px solid var(--success);
        }
        
        .score-circle.failed {
            background: linear-gradient(135deg, rgba(239, 68, 68, 0.1), rgba(220, 38, 38, 0.1));
            border: 8px solid var(--danger);
        }
        
        .score-circle.pending {
            background: linear-gradient(135deg, rgba(245, 158, 11, 0.1), rgba(217, 119, 6, 0.1));
            border: 8px solid var(--warning);
        }
        
        .score-percentage {
            font-size: 3.5rem;
            font-weight: 700;
            line-height: 1;
        }

        .score-circle.neutral .score-percentage { color: var(--primary-solid); }
        .score-circle.passed .score-percentage { color: var(--success); }
        .score-circle.failed .score-percentage { color: var(--danger); }
        .score-circle.pending .score-percentage { color: var(--warning); }
        
        .score-label {
            font-size: 0.9rem;
            color: var(--text-secondary);
            margin-top: 0.5rem;
        }
        
        .result-status {
            display: inline-block;
            padding: 12px 32px;
            border-radius: 50px;
            font-size: 1.1rem;
            font-weight: 700;
            margin-bottom: 1.5rem;
        }
        
        .result-status.pass {
            background: linear-gradient(135deg, var(--success), #059669);
            color: white;
        }
        
        .result-status.fail {
            background: linear-gradient(135deg, var(--danger), #dc2626);
            color: white;
        }
        
        .result-status.pending {
            background: linear-gradient(135deg, var(--warning), #d97706);
            color: white;
        }

        .result-status.score-only {
            background: var(--primary-gradient);
            color: white;
        }
        
        .score-breakdown {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 1.5rem;
            margin-top: 2rem;
        }
        
        .breakdown-item {
            text-align: center;
            padding: 1.5rem;
            background: rgba(102, 126, 234, 0.05);
            border-radius: 16px;
        }
        
        .breakdown-value {
            font-size: 2rem;
            font-weight: 700;
            color: var(--primary-solid);
            display: block;
        }
        
        .breakdown-label {
            font-size: 0.9rem;
            color: var(--text-secondary);
            margin-top: 0.5rem;
        }
        
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
            gap: 1.5rem;
            margin-bottom: 2rem;
        }
        
        .stat-card {
            background: var(--card-bg);
            border-radius: 20px;
            padding: 1.5rem;
            box-shadow: var(--shadow);
        }
        
        .stat-card h3 {
            font-size: 1rem;
            font-weight: 600;
            color: var(--text-secondary);
            margin-bottom: 1rem;
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }
        
        .stat-items {
            display: flex;
            flex-direction: column;
            gap: 0.75rem;
        }
        
        .stat-item {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 0.75rem;
            background: rgba(102, 126, 234, 0.05);
            border-radius: 12px;
        }
        
        .stat-label {
            font-size: 0.9rem;
            color: var(--text-secondary);
        }
        
        .stat-value {
            font-weight: 600;
            font-size: 1.1rem;
            color: var(--text-primary);
        }
        
        .stat-value.success { color: var(--success); }
        .stat-value.danger { color: var(--danger); }
        .stat-value.warning { color: var(--warning); }
        
        .section-title {
            font-size: 1.5rem;
            font-weight: 700;
            margin-bottom: 1.5rem;
            color: var(--text-primary);
            display: flex;
            align-items: center;
            gap: 0.75rem;
        }
        
        .section-title i {
            color: var(--primary-solid);
        }
        
        .question-result-card {
            background: var(--card-bg);
            border-radius: 20px;
            padding: 1.5rem;
            margin-bottom: 1.5rem;
            box-shadow: var(--shadow);
            border-left: 4px solid transparent;
        }
        
        .question-result-card.correct {
            border-left-color: var(--success);
            background: linear-gradient(to right, rgba(16, 185, 129, 0.05), var(--card-bg));
        }
        
        .question-result-card.wrong {
            border-left-color: var(--danger);
            background: linear-gradient(to right, rgba(239, 68, 68, 0.05), var(--card-bg));
        }
        
        .question-result-card.pending {
            border-left-color: var(--warning);
            background: linear-gradient(to right, rgba(245, 158, 11, 0.05), var(--card-bg));
        }
        
        .question-header {
            display: flex;
            justify-content: space-between;
            align-items: start;
            margin-bottom: 1rem;
            gap: 1rem;
        }
        
        .question-number {
            background: var(--primary-gradient);
            color: white;
            padding: 8px 16px;
            border-radius: 12px;
            font-weight: 600;
            font-size: 0.9rem;
            white-space: nowrap;
        }
        
        .question-status {
            padding: 8px 16px;
            border-radius: 12px;
            font-weight: 600;
            font-size: 0.85rem;
            white-space: nowrap;
        }
        
        .status-correct {
            background: var(--success);
            color: white;
        }
        
        .status-wrong {
            background: var(--danger);
            color: white;
        }
        
        .status-pending {
            background: var(--warning);
            color: white;
        }
        
        .question-text {
            font-size: 1.05rem;
            line-height: 1.7;
            color: var(--text-primary);
            margin-bottom: 1.5rem;
            font-weight: 500;
        }
        
        .option-result {
            padding: 1rem 1.25rem;
            border: 2px solid #e5e7eb;
            border-radius: 12px;
            margin-bottom: 0.75rem;
            display: flex;
            align-items: start;
            gap: 1rem;
        }
        
        .option-result.correct-answer {
            background: rgba(16, 185, 129, 0.1);
            border-color: var(--success);
        }
        
        .option-result.wrong-answer {
            background: rgba(239, 68, 68, 0.1);
            border-color: var(--danger);
        }
        
        .option-result.your-answer {
            background: rgba(59, 130, 246, 0.1);
            border-color: var(--info);
        }
        
        .option-icon {
            font-size: 1.2rem;
            margin-top: 0.1rem;
        }
        
        .option-icon.correct { color: var(--success); }
        .option-icon.wrong { color: var(--danger); }
        .option-icon.selected { color: var(--info); }
        
        .option-text {
            flex: 1;
            line-height: 1.6;
        }
        
        .marks-display {
            margin-top: 1rem;
            padding: 1rem;
            background: rgba(102, 126, 234, 0.05);
            border-radius: 12px;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        
        .marks-label {
            font-weight: 600;
            color: var(--text-secondary);
        }
        
        .marks-value {
            font-weight: 700;
            font-size: 1.2rem;
        }
        
        .marks-value.earned { color: var(--success); }
        .marks-value.lost { color: var(--danger); }
        .marks-value.pending { color: var(--warning); }
        
        .theory-answer {
            margin-top: 1rem;
            padding: 1.5rem;
            background: rgba(102, 126, 234, 0.05);
            border-radius: 12px;
        }
        
        .file-info {
            display: flex;
            align-items: center;
            gap: 1rem;
            padding: 1rem;
            background: white;
            border-radius: 8px;
            margin-bottom: 1rem;
        }
        
        .file-icon {
            width: 50px;
            height: 50px;
            background: var(--primary-gradient);
            color: white;
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.5rem;
        }
        
        .file-details {
            flex: 1;
        }
        
        .file-name {
            font-weight: 600;
            color: var(--text-primary);
        }
        
        .file-meta {
            font-size: 0.85rem;
            color: var(--text-secondary);
            margin-top: 0.25rem;
        }
        
        .view-file-btn {
            background: var(--primary-solid);
            color: white;
            padding: 8px 20px;
            border-radius: 8px;
            text-decoration: none;
            font-weight: 500;
            transition: all 0.3s ease;
            display: inline-block;
        }
        
        .view-file-btn:hover {
            background: var(--secondary);
            transform: translateY(-2px);
        }
        
        .teacher-feedback {
            margin-top: 1rem;
            padding: 1rem;
            background: rgba(59, 130, 246, 0.1);
            border-left: 3px solid var(--info);
            border-radius: 8px;
        }
        
        .feedback-label {
            font-weight: 600;
            color: var(--info);
            margin-bottom: 0.5rem;
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }
        
        .feedback-text {
            color: var(--text-primary);
            line-height: 1.6;
        }
        
        .info-banner {
            background: rgba(59, 130, 246, 0.1);
            border: 2px solid var(--info);
            border-radius: 16px;
            padding: 1.5rem;
            margin-bottom: 2rem;
            display: flex;
            align-items: start;
            gap: 1rem;
        }
        
        .info-banner i {
            font-size: 1.5rem;
            color: var(--info);
            margin-top: 0.25rem;
        }
        
        .info-content {
            flex: 1;
        }
        
        .info-title {
            font-weight: 700;
            color: var(--info);
            margin-bottom: 0.5rem;
        }
        
        @media (max-width: 768px) {
            .score-breakdown {
                grid-template-columns: 1fr;
            }
            
            .stats-grid {
                grid-template-columns: 1fr;
            }
            
            .question-header {
                flex-direction: column;
            }
        }
    </style>
</head>

<body>
    <div class="container-result">
        <!-- Header -->
        <div class="result-header">
            <h1><?php echo htmlspecialchars($attempt['title']); ?></h1>
            <div class="subject-info">
                <?php echo htmlspecialchars($attempt['subject_code']); ?> • 
                <?php echo htmlspecialchars($attempt['subject_name']); ?>
            </div>
            <a href="exams.php" class="back-btn">
                <i class="fas fa-arrow-left"></i>
                Back to Exams
            </a>
        </div>

        <!-- Score Card -->
        <div class="score-card">
            <?php if ($show_result && $attempt['total_marks_obtained'] !== null): 
                $percentage = round($attempt['percentage'], 1);
            ?>
                <?php 
                // Determine circle class
                if ($show_pass_fail_badge) {
                    $circle_class = $is_pass ? 'passed' : 'failed';
                } else {
                    $circle_class = 'neutral';
                }
                ?>
                <div class="score-circle <?php echo $circle_class; ?>">
                    <span class="score-percentage"><?php echo $percentage; ?>%</span>
                    <span class="score-label">Score</span>
                </div>
                
                <?php if ($show_pass_fail_badge): ?>
                    <div class="result-status <?php echo $is_pass ? 'pass' : 'fail'; ?>">
                        <i class="fas fa-<?php echo $is_pass ? 'check-circle' : 'times-circle'; ?>"></i>
                        <?php echo $is_pass ? 'PASSED' : 'FAILED'; ?>
                    </div>
                <?php else: ?>
                    <!-- No passing marks defined — just show a positive "submitted" status -->
                    <div class="result-status score-only">
                        <i class="fas fa-check-circle"></i>
                        TEST SUBMITTED
                    </div>
                <?php endif; ?>
                
                <div class="score-breakdown">
                    <div class="breakdown-item">
                        <span class="breakdown-value"><?php echo number_format($attempt['total_marks_obtained'], 1); ?></span>
                        <div class="breakdown-label">Marks Obtained</div>
                    </div>
                    <div class="breakdown-item">
                        <span class="breakdown-value"><?php echo $attempt['total_marks']; ?></span>
                        <div class="breakdown-label">Total Marks</div>
                    </div>
                    <div class="breakdown-item">
                        <span class="breakdown-value"><?php echo $time_taken_minutes; ?> min</span>
                        <div class="breakdown-label">Time Taken</div>
                    </div>
                    <?php if ($attempt['passing_marks']): ?>
                    <div class="breakdown-item">
                        <span class="breakdown-value"><?php echo $attempt['passing_marks']; ?></span>
                        <div class="breakdown-label">Passing Marks</div>
                    </div>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <div class="score-circle pending">
                    <i class="fas fa-hourglass-half" style="font-size: 3rem; color: var(--warning);"></i>
                    <span class="score-label">Checking...</span>
                </div>
                
                <div class="result-status pending">
                    <i class="fas fa-clock"></i>
                    UNDER EVALUATION
                </div>
                
                <div class="info-banner">
                    <i class="fas fa-info-circle"></i>
                    <div class="info-content">
                        <div class="info-title">Your test is being evaluated</div>
                        <div>Your teacher is checking the theory answers. Results will be available once evaluation is complete.</div>
                    </div>
                </div>
            <?php endif; ?>
        </div>

        <!-- Statistics -->
        <div class="stats-grid">
            <?php if ($mcq_stats['total'] > 0): ?>
            <div class="stat-card">
                <h3>
                    <i class="fas fa-list-check"></i>
                    MCQ Statistics
                </h3>
                <div class="stat-items">
                    <div class="stat-item">
                        <span class="stat-label">Total Questions</span>
                        <span class="stat-value"><?php echo $mcq_stats['total']; ?></span>
                    </div>
                    <div class="stat-item">
                        <span class="stat-label">Correct</span>
                        <span class="stat-value success"><?php echo $mcq_stats['correct']; ?></span>
                    </div>
                    <div class="stat-item">
                        <span class="stat-label">Wrong</span>
                        <span class="stat-value danger"><?php echo $mcq_stats['wrong']; ?></span>
                    </div>
                    <div class="stat-item">
                        <span class="stat-label">Marks Obtained</span>
                        <span class="stat-value success"><?php echo $mcq_stats['obtained_marks']; ?> / <?php echo $mcq_stats['total_marks']; ?></span>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <?php if ($theory_stats['total'] > 0): ?>
            <div class="stat-card">
                <h3>
                    <i class="fas fa-pen"></i>
                    Theory Statistics
                </h3>
                <div class="stat-items">
                    <div class="stat-item">
                        <span class="stat-label">Total Questions</span>
                        <span class="stat-value"><?php echo $theory_stats['total']; ?></span>
                    </div>
                    <div class="stat-item">
                        <span class="stat-label">Submitted</span>
                        <span class="stat-value"><?php echo $theory_stats['submitted']; ?></span>
                    </div>
                    <div class="stat-item">
                        <span class="stat-label">Checked</span>
                        <span class="stat-value success"><?php echo $theory_stats['checked']; ?></span>
                    </div>
                    <div class="stat-item">
                        <span class="stat-label">Pending Evaluation</span>
                        <span class="stat-value warning"><?php echo $theory_stats['pending']; ?></span>
                    </div>
                    <?php if ($theory_stats['checked'] > 0): ?>
                    <div class="stat-item">
                        <span class="stat-label">Marks Obtained</span>
                        <span class="stat-value success"><?php echo $theory_stats['obtained_marks']; ?> / <?php echo $theory_stats['total_marks']; ?></span>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
            <?php endif; ?>
        </div>

        <!-- MCQ Answers -->
        <?php if (!empty($mcq_results) && $attempt['show_correct_answers']): ?>
        <h2 class="section-title">
            <i class="fas fa-list-check"></i>
            MCQ Answer Review
        </h2>
        
        <?php foreach ($mcq_results as $index => $mcq): ?>
            <div class="question-result-card <?php echo $mcq['is_correct'] ? 'correct' : 'wrong'; ?>">
                <div class="question-header">
                    <span class="question-number">Question <?php echo $index + 1; ?></span>
                    <span class="question-status <?php echo $mcq['is_correct'] ? 'status-correct' : 'status-wrong'; ?>">
                        <i class="fas fa-<?php echo $mcq['is_correct'] ? 'check-circle' : 'times-circle'; ?>"></i>
                        <?php echo $mcq['is_correct'] ? 'Correct' : 'Wrong'; ?>
                    </span>
                </div>
                
                <div class="question-text">
                    <?php echo nl2br(htmlspecialchars($mcq['question_text'])); ?>
                </div>
                
                <?php 
                $options = [
                    'A' => $mcq['option_a'], 
                    'B' => $mcq['option_b'], 
                    'C' => $mcq['option_c'], 
                    'D' => $mcq['option_d']
                ];
                
                foreach ($options as $key => $value): 
                    $is_correct = ($key === $mcq['correct_option']);
                    $is_selected = ($key === $mcq['selected_option']);
                    $class = '';
                    $icon = '';
                    
                    if ($is_correct) {
                        $class = 'correct-answer';
                        $icon = '<i class="fas fa-check-circle option-icon correct"></i>';
                    } elseif ($is_selected && !$is_correct) {
                        $class = 'wrong-answer';
                        $icon = '<i class="fas fa-times-circle option-icon wrong"></i>';
                    } elseif ($is_selected) {
                        $class = 'your-answer';
                        $icon = '<i class="fas fa-arrow-right option-icon selected"></i>';
                    }
                ?>
                    <div class="option-result <?php echo $class; ?>">
                        <?php echo $icon; ?>
                        <div class="option-text">
                            <strong><?php echo $key; ?>.</strong> <?php echo htmlspecialchars($value); ?>
                            <?php if ($is_correct): ?>
                                <span style="color: var(--success); font-weight: 600; margin-left: 1rem;">
                                    ✓ Correct Answer
                                </span>
                            <?php endif; ?>
                            <?php if ($is_selected && !$is_correct): ?>
                                <span style="color: var(--danger); font-weight: 600; margin-left: 1rem;">
                                    ✗ Your Answer
                                </span>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
                
                <div class="marks-display">
                    <span class="marks-label">Marks</span>
                    <span class="marks-value <?php echo $mcq['is_correct'] ? 'earned' : 'lost'; ?>">
                        <?php echo $mcq['marks_obtained']; ?> / <?php echo $mcq['marks']; ?>
                    </span>
                </div>
            </div>
        <?php endforeach; ?>
        <?php endif; ?>

        <!-- Theory Answers -->
        <?php if (!empty($theory_results)): ?>
        <h2 class="section-title">
            <i class="fas fa-pen"></i>
            Theory Answer Review
        </h2>
        
        <?php 
        $start_index = count($mcq_results);
        foreach ($theory_results as $index => $theory): 
            $q_num = $start_index + $index + 1;
            $is_checked = ($theory['marks_obtained'] !== null);
        ?>
            <div class="question-result-card <?php echo $is_checked ? 'correct' : 'pending'; ?>">
                <div class="question-header">
                    <span class="question-number">Question <?php echo $q_num; ?> (Theory)</span>
                    <span class="question-status <?php echo $is_checked ? 'status-correct' : 'status-pending'; ?>">
                        <i class="fas fa-<?php echo $is_checked ? 'check-circle' : 'clock'; ?>"></i>
                        <?php echo $is_checked ? 'Checked' : 'Under Review'; ?>
                    </span>
                </div>
                
                <div class="question-text">
                    <?php echo nl2br(htmlspecialchars($theory['question_text'])); ?>
                </div>
                
                <?php if ($theory['answer_file_path']): ?>
                <div class="theory-answer">
                    <div class="file-info">
                        <div class="file-icon">
                            <i class="fas fa-file-<?php echo $theory['answer_file_type'] === 'pdf' ? 'pdf' : 'image'; ?>"></i>
                        </div>
                        <div class="file-details">
                            <div class="file-name">Your Submitted Answer</div>
                            <div class="file-meta">
                                Submitted on <?php echo date('M j, Y • g:i A', strtotime($theory['submitted_at'])); ?>
                            </div>
                        </div>
                        <a href="<?php echo htmlspecialchars($theory['answer_file_path']); ?>" 
                           target="_blank" class="view-file-btn">
                            <i class="fas fa-eye"></i> View
                        </a>
                    </div>
                    
                    <?php if ($is_checked): ?>
                        <div class="marks-display">
                            <span class="marks-label">Marks Awarded</span>
                            <span class="marks-value earned">
                                <?php echo number_format($theory['marks_obtained'], 1); ?> / <?php echo $theory['max_marks']; ?>
                            </span>
                        </div>
                        
                        <?php if ($theory['teacher_remarks']): ?>
                        <div class="teacher-feedback">
                            <div class="feedback-label">
                                <i class="fas fa-comment-dots"></i>
                                Teacher's Feedback
                            </div>
                            <div class="feedback-text">
                                <?php echo nl2br(htmlspecialchars($theory['teacher_remarks'])); ?>
                            </div>
                        </div>
                        <?php endif; ?>
                    <?php else: ?>
                        <div class="info-banner">
                            <i class="fas fa-hourglass-half"></i>
                            <div class="info-content">
                                <div class="info-title">Awaiting Teacher Evaluation</div>
                                <div>Your teacher will check this answer soon and provide marks and feedback.</div>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>
                <?php else: ?>
                <div class="info-banner">
                    <i class="fas fa-exclamation-triangle"></i>
                    <div class="info-content">
                        <div class="info-title">No Answer Submitted</div>
                        <div>You did not upload an answer for this question.</div>
                    </div>
                </div>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
        <?php endif; ?>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>