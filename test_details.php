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

// Check if already attempted
$check_sql = "SELECT * FROM test_attempts WHERE test_id = ? AND student_id = ?";
$stmt = $conn->prepare($check_sql);
$stmt->bind_param("ii", $test_id, $student_id);
$stmt->execute();
$existing_attempt = $stmt->get_result()->fetch_assoc();

if ($existing_attempt) {
    header("Location: test_result.php?id=$test_id");
    exit;
}

// Get test details with subject and teacher info
$test_sql = "
SELECT 
    t.*,
    sm.subject_name,
    sm.subject_code,
    teach.full_name AS teacher_name,
    b.branch_name,
    (SELECT COUNT(*) FROM test_mcq_questions WHERE test_id = t.test_id) AS mcq_count,
    (SELECT COUNT(*) FROM test_theory_questions WHERE test_id = t.test_id) AS theory_count,
    (SELECT SUM(marks) FROM test_mcq_questions WHERE test_id = t.test_id) AS mcq_total_marks,
    (SELECT SUM(marks) FROM test_theory_questions WHERE test_id = t.test_id) AS theory_total_marks
FROM tests t
JOIN subjects_master sm ON t.subject_id = sm.subject_id
JOIN teachers teach ON t.teacher_id = teach.teacher_id
LEFT JOIN branch_subjects bs ON sm.subject_id = bs.subject_id AND bs.semester = t.semester
LEFT JOIN branches b ON bs.branch_id = b.branch_id
WHERE t.test_id = ? AND t.status = 'active'
GROUP BY t.test_id";

$stmt = $conn->prepare($test_sql);
$stmt->bind_param("i", $test_id);
$stmt->execute();
$test = $stmt->get_result()->fetch_assoc();

if (!$test) {
    die("Test not found or not active");
}

// Check test availability
$now = new DateTime();
$available_from = new DateTime($test['available_from']);
$available_till = new DateTime($test['available_till']);

$is_upcoming = ($now < $available_from);
$is_expired = ($now > $available_till);
$is_available = (!$is_upcoming && !$is_expired);

// Calculate time remaining
$interval = $now->diff($available_till);
$days_left = $interval->days;
$hours_left = $interval->h;
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars($test['title']); ?> | Preview</title>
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
        
        .preview-header {
            background: var(--primary-gradient);
            color: white;
            padding: 2.5rem 2rem;
            border-radius: 24px;
            margin-bottom: 2rem;
            box-shadow: var(--shadow);
            position: relative;
            overflow: hidden;
        }
        
        .preview-header::before {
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
        
        .test-type-badge {
            display: inline-block;
            padding: 8px 20px;
            border-radius: 50px;
            font-size: 0.85rem;
            font-weight: 600;
            background: rgba(255,255,255,0.2);
            margin-bottom: 1rem;
        }
        
        .preview-title {
            font-size: 2rem;
            font-weight: 700;
            margin-bottom: 0.75rem;
            line-height: 1.3;
        }
        
        .preview-meta {
            display: flex;
            gap: 2rem;
            flex-wrap: wrap;
            font-size: 1rem;
            opacity: 0.95;
        }
        
        .meta-item-header {
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }
        
        .back-btn {
            position: absolute;
            top: 2rem;
            right: 2rem;
            background: rgba(255,255,255,0.2);
            backdrop-filter: blur(10px);
            border: 1px solid rgba(255,255,255,0.3);
            color: white;
            padding: 10px 20px;
            border-radius: 50px;
            text-decoration: none;
            font-weight: 500;
            transition: all 0.3s ease;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            font-size: 0.9rem;
        }
        
        .back-btn:hover {
            background: rgba(255,255,255,0.9);
            color: var(--primary-solid);
            transform: translateY(-2px);
        }
        
        .container-preview {
            max-width: 1000px;
            margin: 0 auto;
            padding: 0 1.5rem 2rem;
        }
        
        .info-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));
            gap: 1.5rem;
            margin-bottom: 2rem;
        }
        
        .info-card {
            background: var(--card-bg);
            border-radius: 20px;
            padding: 2rem;
            box-shadow: var(--shadow);
            text-align: center;
            transition: all 0.3s ease;
        }
        
        .info-card:hover {
            transform: translateY(-4px);
            box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.25);
        }
        
        .info-icon {
            width: 70px;
            height: 70px;
            margin: 0 auto 1rem;
            background: var(--primary-gradient);
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 2rem;
            color: white;
        }
        
        .info-value {
            font-size: 2rem;
            font-weight: 700;
            color: var(--text-primary);
            margin-bottom: 0.25rem;
        }
        
        .info-label {
            font-size: 0.9rem;
            color: var(--text-secondary);
            font-weight: 500;
        }
        
        .section-card {
            background: var(--card-bg);
            border-radius: 20px;
            padding: 2rem;
            margin-bottom: 1.5rem;
            box-shadow: var(--shadow);
        }
        
        .section-title {
            font-size: 1.3rem;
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
        
        .details-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(280px, 1fr));
            gap: 1.5rem;
        }
        
        .detail-item {
            padding: 1.25rem;
            background: rgba(102, 126, 234, 0.05);
            border-radius: 12px;
            border-left: 3px solid var(--primary-solid);
        }
        
        .detail-label {
            font-size: 0.85rem;
            color: var(--text-secondary);
            font-weight: 600;
            margin-bottom: 0.5rem;
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }
        
        .detail-value {
            font-size: 1.1rem;
            color: var(--text-primary);
            font-weight: 600;
        }
        
        .detail-value.urgent {
            color: var(--danger);
        }
        
        .instructions-list {
            list-style: none;
            padding: 0;
        }
        
        .instructions-list li {
            padding: 1rem 1.5rem;
            margin-bottom: 0.75rem;
            background: rgba(102, 126, 234, 0.05);
            border-radius: 12px;
            border-left: 3px solid var(--info);
            line-height: 1.6;
            position: relative;
        }
        
        .instructions-list li strong {
            color: var(--primary-solid);
        }
        
        .question-breakdown {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
            gap: 1.25rem;
        }
        
        .breakdown-card {
            padding: 1.5rem;
            background: linear-gradient(135deg, rgba(59, 130, 246, 0.1), rgba(139, 92, 246, 0.1));
            border-radius: 16px;
            border: 2px solid var(--info);
        }
        
        .breakdown-header {
            display: flex;
            align-items: center;
            gap: 0.75rem;
            margin-bottom: 1rem;
            font-weight: 700;
            color: var(--info);
        }
        
        .breakdown-stats {
            display: flex;
            justify-content: space-between;
            margin-top: 0.75rem;
            padding-top: 0.75rem;
            border-top: 2px solid rgba(59, 130, 246, 0.2);
        }
        
        .stat {
            text-align: center;
        }
        
        .stat-value {
            font-size: 1.5rem;
            font-weight: 700;
            color: var(--text-primary);
        }
        
        .stat-label {
            font-size: 0.8rem;
            color: var(--text-secondary);
            margin-top: 0.25rem;
        }
        
        .alert-banner {
            padding: 1.5rem;
            border-radius: 16px;
            margin-bottom: 2rem;
            display: flex;
            align-items: start;
            gap: 1rem;
            border-left: 4px solid;
        }
        
        .alert-banner.success {
            background: rgba(16, 185, 129, 0.1);
            border-color: var(--success);
        }
        
        .alert-banner.warning {
            background: rgba(245, 158, 11, 0.1);
            border-color: var(--warning);
        }
        
        .alert-banner.danger {
            background: rgba(239, 68, 68, 0.1);
            border-color: var(--danger);
        }
        
        .alert-banner i {
            font-size: 1.5rem;
            margin-top: 0.25rem;
        }
        
        .alert-banner.success i { color: var(--success); }
        .alert-banner.warning i { color: var(--warning); }
        .alert-banner.danger i { color: var(--danger); }
        
        .alert-content {
            flex: 1;
        }
        
        .alert-title {
            font-weight: 700;
            margin-bottom: 0.5rem;
            font-size: 1.05rem;
        }
        
        .alert-banner.success .alert-title { color: var(--success); }
        .alert-banner.warning .alert-title { color: var(--warning); }
        .alert-banner.danger .alert-title { color: var(--danger); }
        
        .action-section {
            background: var(--card-bg);
            border-radius: 20px;
            padding: 2.5rem;
            text-align: center;
            box-shadow: var(--shadow);
            position: sticky;
            bottom: 20px;
        }
        
        .start-btn {
            background: var(--primary-gradient);
            color: white;
            border: none;
            padding: 1.25rem 3rem;
            border-radius: 16px;
            font-size: 1.2rem;
            font-weight: 700;
            cursor: pointer;
            transition: all 0.3s ease;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 1rem;
            box-shadow: 0 8px 25px rgba(102, 126, 234, 0.3);
        }
        
        .start-btn:hover {
            transform: translateY(-3px);
            box-shadow: 0 12px 35px rgba(102, 126, 234, 0.4);
        }
        
        .start-btn i {
            font-size: 1.5rem;
        }
        
        .start-btn:disabled {
            background: linear-gradient(135deg, #9ca3af, #6b7280);
            cursor: not-allowed;
            opacity: 0.6;
        }
        
        .start-btn:disabled:hover {
            transform: none;
            box-shadow: none;
        }
        
        .action-note {
            margin-top: 1rem;
            color: var(--text-secondary);
            font-size: 0.95rem;
        }
        
        @media (max-width: 768px) {
            .preview-header {
                padding: 2rem 1.5rem;
            }
            
            .back-btn {
                position: static;
                margin-top: 1.5rem;
            }
            
            .preview-title {
                font-size: 1.5rem;
            }
            
            .info-grid, .details-grid, .question-breakdown {
                grid-template-columns: 1fr;
            }
        }
    </style>
</head>

<body>
    <div class="container-preview">
        <!-- Header -->
        <div class="preview-header">
            <a href="exams.php" class="back-btn">
                <i class="fas fa-arrow-left"></i>
                Back
            </a>
            
            <div class="test-type-badge">
                <?php 
                if ($test['test_type'] === 'mcq') {
                    echo '<i class="fas fa-list-check"></i> Multiple Choice Questions';
                } elseif ($test['test_type'] === 'theory') {
                    echo '<i class="fas fa-pen"></i> Theory Questions';
                } else {
                    echo '<i class="fas fa-layer-group"></i> Mixed (MCQ + Theory)';
                }
                ?>
            </div>
            
            <h1 class="preview-title"><?php echo htmlspecialchars($test['title']); ?></h1>
            
            <div class="preview-meta">
                <div class="meta-item-header">
                    <i class="fas fa-book"></i>
                    <span><?php echo htmlspecialchars($test['subject_code']); ?> • <?php echo htmlspecialchars($test['subject_name']); ?></span>
                </div>
                <div class="meta-item-header">
                    <i class="fas fa-graduation-cap"></i>
                    <span>Semester <?php echo $test['semester']; ?></span>
                </div>
                <div class="meta-item-header">
                    <i class="fas fa-user-tie"></i>
                    <span><?php echo htmlspecialchars($test['teacher_name']); ?></span>
                </div>
            </div>
        </div>

        <!-- Status Alert -->
        <?php if ($is_upcoming): ?>
        <div class="alert-banner warning">
            <i class="fas fa-clock"></i>
            <div class="alert-content">
                <div class="alert-title">Test Not Yet Available</div>
                <div>This test will be available from <strong><?php echo date('M j, Y • g:i A', strtotime($test['available_from'])); ?></strong></div>
            </div>
        </div>
        <?php elseif ($is_expired): ?>
        <div class="alert-banner danger">
            <i class="fas fa-ban"></i>
            <div class="alert-content">
                <div class="alert-title">Test Deadline Passed</div>
                <div>This test was available until <strong><?php echo date('M j, Y • g:i A', strtotime($test['available_till'])); ?></strong></div>
            </div>
        </div>
        <?php elseif ($days_left <= 2): ?>
        <div class="alert-banner warning">
            <i class="fas fa-exclamation-triangle"></i>
            <div class="alert-content">
                <div class="alert-title">Urgent: Deadline Approaching!</div>
                <div>Only <strong><?php echo $days_left; ?> day(s)</strong> remaining to complete this test. Deadline: <strong><?php echo date('M j, Y • g:i A', strtotime($test['available_till'])); ?></strong></div>
            </div>
        </div>
        <?php else: ?>
        <div class="alert-banner success">
            <i class="fas fa-check-circle"></i>
            <div class="alert-content">
                <div class="alert-title">Test Available</div>
                <div>You can start this test now. Make sure you have stable internet connection and uninterrupted time.</div>
            </div>
        </div>
        <?php endif; ?>

        <!-- Quick Info Cards -->
        <div class="info-grid">
            <div class="info-card">
                <div class="info-icon">
                    <i class="fas fa-question-circle"></i>
                </div>
                <div class="info-value"><?php echo $test['mcq_count'] + $test['theory_count']; ?></div>
                <div class="info-label">Total Questions</div>
            </div>
            
            <div class="info-card">
                <div class="info-icon">
                    <i class="fas fa-award"></i>
                </div>
                <div class="info-value"><?php echo $test['total_marks']; ?></div>
                <div class="info-label">Total Marks</div>
            </div>
            
            <div class="info-card">
                <div class="info-icon">
                    <i class="fas fa-clock"></i>
                </div>
                <div class="info-value"><?php echo $test['time_limit_minutes']; ?></div>
                <div class="info-label">Minutes</div>
            </div>
            
            <?php if ($test['passing_marks']): ?>
            <div class="info-card">
                <div class="info-icon">
                    <i class="fas fa-check-double"></i>
                </div>
                <div class="info-value"><?php echo $test['passing_marks']; ?></div>
                <div class="info-label">Passing Marks</div>
            </div>
            <?php endif; ?>
        </div>

        <!-- Test Details -->
        <div class="section-card">
            <h2 class="section-title">
                <i class="fas fa-info-circle"></i>
                Test Details
            </h2>
            
            <?php if ($test['description']): ?>
            <div style="margin-bottom: 1.5rem; padding: 1rem; background: rgba(102, 126, 234, 0.05); border-radius: 12px; line-height: 1.6;">
                <?php echo nl2br(htmlspecialchars($test['description'])); ?>
            </div>
            <?php endif; ?>
            
            <div class="details-grid">
                <div class="detail-item">
                    <div class="detail-label">
                        <i class="fas fa-calendar-check"></i>
                        Available From
                    </div>
                    <div class="detail-value">
                        <?php echo date('M j, Y • g:i A', strtotime($test['available_from'])); ?>
                    </div>
                </div>
                
                <div class="detail-item">
                    <div class="detail-label">
                        <i class="fas fa-calendar-times"></i>
                        Available Till
                    </div>
                    <div class="detail-value <?php echo ($days_left <= 2 && $is_available) ? 'urgent' : ''; ?>">
                        <?php echo date('M j, Y • g:i A', strtotime($test['available_till'])); ?>
                        <?php if ($is_available && $days_left <= 2): ?>
                            <br><small>(<?php echo $days_left; ?> day(s) left)</small>
                        <?php endif; ?>
                    </div>
                </div>
                
                <div class="detail-item">
                    <div class="detail-label">
                        <i class="fas fa-hourglass-half"></i>
                        Time Limit
                    </div>
                    <div class="detail-value">
                        <?php echo $test['time_limit_minutes']; ?> minutes
                    </div>
                </div>
                
                <?php if ($test['unit']): ?>
                <div class="detail-item">
                    <div class="detail-label">
                        <i class="fas fa-bookmark"></i>
                        Unit/Chapter
                    </div>
                    <div class="detail-value">
                        <?php echo htmlspecialchars($test['unit']); ?>
                    </div>
                </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- Question Breakdown -->
        <?php if ($test['mcq_count'] > 0 || $test['theory_count'] > 0): ?>
        <div class="section-card">
            <h2 class="section-title">
                <i class="fas fa-chart-pie"></i>
                Question Breakdown
            </h2>
            
            <div class="question-breakdown">
                <?php if ($test['mcq_count'] > 0): ?>
                <div class="breakdown-card">
                    <div class="breakdown-header">
                        <i class="fas fa-list-check"></i>
                        Multiple Choice Questions
                    </div>
                    <div>Auto-graded questions with instant results</div>
                    <div class="breakdown-stats">
                        <div class="stat">
                            <div class="stat-value"><?php echo $test['mcq_count']; ?></div>
                            <div class="stat-label">Questions</div>
                        </div>
                        <div class="stat">
                            <div class="stat-value"><?php echo $test['mcq_total_marks'] ?? 0; ?></div>
                            <div class="stat-label">Marks</div>
                        </div>
                    </div>
                </div>
                <?php endif; ?>
                
                <?php if ($test['theory_count'] > 0): ?>
                <div class="breakdown-card" style="background: linear-gradient(135deg, rgba(139, 92, 246, 0.1), rgba(236, 72, 153, 0.1)); border-color: #8b5cf6;">
                    <div class="breakdown-header" style="color: #8b5cf6;">
                        <i class="fas fa-pen"></i>
                        Theory Questions
                    </div>
                    <div>Upload your answers as PDF or images</div>
                    <div class="breakdown-stats">
                        <div class="stat">
                            <div class="stat-value"><?php echo $test['theory_count']; ?></div>
                            <div class="stat-label">Questions</div>
                        </div>
                        <div class="stat">
                            <div class="stat-value"><?php echo $test['theory_total_marks'] ?? 0; ?></div>
                            <div class="stat-label">Marks</div>
                        </div>
                    </div>
                </div>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>

        <!-- Instructions -->
        <div class="section-card">
            <h2 class="section-title">
                <i class="fas fa-list-ol"></i>
                Important Instructions
            </h2>
            
            <ul class="instructions-list">
                <li>
                    <strong>Time Limit:</strong> You have exactly <strong><?php echo $test['time_limit_minutes']; ?> minutes</strong> to complete this test from the moment you start.
                </li>
                <li>
                    <strong>Auto-Submit:</strong> The test will automatically submit when the timer reaches zero. Make sure to submit before time runs out.
                </li>
                <li>
                    <strong>Single Attempt:</strong> You can only attempt this test <strong>once</strong>. Once submitted, you cannot retake it.
                </li>
                <?php if ($test['mcq_count'] > 0): ?>
                <li>
                    <strong>MCQ Questions:</strong> Select the correct option for each question. Results will be shown immediately after submission.
                </li>
                <?php endif; ?>
                <?php if ($test['theory_count'] > 0): ?>
                <li>
                    <strong>Theory Questions:</strong> Upload your answers as <strong>PDF, JPG, or PNG</strong> files (max 10MB each). Teacher will check and provide marks.
                </li>
                <?php endif; ?>
                <li>
                    <strong>Stable Connection:</strong> Ensure you have a stable internet connection throughout the test to avoid submission issues.
                </li>
                <li>
                    <strong>No Interruptions:</strong> Choose a quiet place and time when you won't be disturbed for <?php echo $test['time_limit_minutes']; ?> minutes.
                </li>
                <?php if ($test['show_correct_answers']): ?>
                <li>
                    <strong>Answer Review:</strong> You will be able to see correct answers and your performance after submission.
                </li>
                <?php endif; ?>
                <li>
                    <strong>Preparation:</strong> Make sure you have reviewed all relevant materials before starting the test.
                </li>
            </ul>
        </div>

        <!-- Action Button -->
        <div class="action-section">
            <?php if ($is_available): ?>
                <a href="start_test.php?id=<?php echo $test_id; ?>" class="start-btn">
                    <i class="fas fa-play-circle"></i>
                    Start Test Now
                </a>
                <div class="action-note">
                    <i class="fas fa-info-circle"></i>
                    Make sure you are ready. Once started, the timer cannot be paused.
                </div>
            <?php elseif ($is_upcoming): ?>
                <button class="start-btn" disabled>
                    <i class="fas fa-hourglass-start"></i>
                    Test Not Yet Available
                </button>
                <div class="action-note">
                    Test will be available from <?php echo date('M j, Y • g:i A', strtotime($test['available_from'])); ?>
                </div>
            <?php else: ?>
                <button class="start-btn" disabled>
                    <i class="fas fa-ban"></i>
                    Test Deadline Passed
                </button>
                <div class="action-note">
                    This test is no longer available for attempt
                </div>
            <?php endif; ?>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>