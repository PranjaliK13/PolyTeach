<?php
ini_set('display_errors', 1);
error_reporting(E_ALL);
session_start();

if (!isset($_SESSION['student_id'])) {
    header("Location: student_login.php");
    exit;
}

$student_id = $_SESSION['student_id'];
$student_name = $_SESSION['student_name'] ?? 'A student'; // ← ADDED
include "../config.php";
include "../teacher/notify_helper.php"; // ← ADDED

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

// Get test details
$test_sql = "
SELECT t.*, sm.subject_name, sm.subject_code, teach.full_name AS teacher_name
FROM tests t
JOIN subjects_master sm ON t.subject_id = sm.subject_id
JOIN teachers teach ON t.teacher_id = teach.teacher_id
WHERE t.test_id = ? AND t.status = 'active'";

$stmt = $conn->prepare($test_sql);
$stmt->bind_param("i", $test_id);
$stmt->execute();
$test = $stmt->get_result()->fetch_assoc();

if (!$test) {
    die("Test not found or not active");
}

// Check if test is available
$now = new DateTime();
$available_from = new DateTime($test['available_from']);
$available_till = new DateTime($test['available_till']);

if ($now < $available_from) {
    die("Test has not started yet");
}

if ($now > $available_till) {
    die("Test deadline has passed");
}

// Get questions
$mcq_questions = [];
$theory_questions = [];

if ($test['test_type'] === 'mcq' || $test['test_type'] === 'mixed') {
    $mcq_sql = "SELECT * FROM test_mcq_questions WHERE test_id = ? ORDER BY question_id";
    $stmt = $conn->prepare($mcq_sql);
    $stmt->bind_param("i", $test_id);
    $stmt->execute();
    $mcq_questions = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}

if ($test['test_type'] === 'theory' || $test['test_type'] === 'mixed') {
    $theory_sql = "SELECT * FROM test_theory_questions WHERE test_id = ? ORDER BY question_id";
    $stmt = $conn->prepare($theory_sql);
    $stmt->bind_param("i", $test_id);
    $stmt->execute();
    $theory_questions = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_test'])) {
    $conn->begin_transaction();
    
    try {
        // Create attempt record
        $started_at = $_POST['started_at'];
        $submitted_at = date('Y-m-d H:i:s');
        $time_taken = strtotime($submitted_at) - strtotime($started_at);
        
        $attempt_sql = "INSERT INTO test_attempts (
            test_id, student_id, started_at, submitted_at, time_taken_seconds, 
            total_marks, attempt_status
        ) VALUES (?, ?, ?, ?, ?, ?, ?)";
        
        $status = 'submitted';
        $stmt = $conn->prepare($attempt_sql);
        $stmt->bind_param("iissids", $test_id, $student_id, $started_at, $submitted_at, 
                         $time_taken, $test['total_marks'], $status);
        $stmt->execute();
        $attempt_id = $conn->insert_id;
        
        $total_marks_obtained = 0;
        
        // Save MCQ answers and calculate score AUTO-CHECK!
        if (!empty($mcq_questions)) {
            foreach ($mcq_questions as $question) {
                $q_id = $question['question_id'];
                $selected = isset($_POST['mcq_' . $q_id]) ? $_POST['mcq_' . $q_id] : null;
                
                $is_correct = ($selected === $question['correct_option']) ? 1 : 0;
                $marks = $is_correct ? $question['marks'] : 0;
                $total_marks_obtained += $marks;
                
                $ans_sql = "INSERT INTO test_mcq_answers (
                    attempt_id, question_id, selected_option, is_correct, marks_obtained
                ) VALUES (?, ?, ?, ?, ?)";
                $stmt = $conn->prepare($ans_sql);
                $stmt->bind_param("iisid", $attempt_id, $q_id, $selected, $is_correct, $marks);
                $stmt->execute();
            }
        }
        
        // Save theory answers (file uploads)
        if (!empty($theory_questions)) {
            $upload_dir = "../uploads/materials/test_answers/";
            if (!file_exists($upload_dir)) {
                mkdir($upload_dir, 0777, true);
            }
            
            foreach ($theory_questions as $question) {
                $q_id = $question['question_id'];
                $file_key = 'theory_' . $q_id;
                
                if (isset($_FILES[$file_key]) && $_FILES[$file_key]['error'] === 0) {
                    $file = $_FILES[$file_key];
                    $file_ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
                    $allowed_ext = ['pdf', 'jpg', 'jpeg', 'png'];
                    
                    if (in_array($file_ext, $allowed_ext)) {
                        $file_name = "test_{$test_id}_attempt_{$attempt_id}_q_{$q_id}." . $file_ext;
                        $file_path = $upload_dir . $file_name;
                        
                        if (move_uploaded_file($file['tmp_name'], $file_path)) {
                            $theory_ans_sql = "INSERT INTO test_theory_answers (
                                attempt_id, question_id, answer_file_path, answer_file_type
                            ) VALUES (?, ?, ?, ?)";
                            $stmt = $conn->prepare($theory_ans_sql);
                            $stmt->bind_param("iiss", $attempt_id, $q_id, $file_path, $file_ext);
                            $stmt->execute();
                        }
                    }
                }
            }
        }
        
        // Update attempt with scores (for MCQ - INSTANT!)
        if ($test['test_type'] === 'mcq') {
            $percentage = ($test['total_marks'] > 0) ? (($total_marks_obtained / $test['total_marks']) * 100) : 0;
            // PASS if percentage > 20, FAIL if percentage <= 20
            $pass_status = ($percentage > 20) ? 'pass' : 'fail';
            $final_status = 'checked';
            
            $update_sql = "UPDATE test_attempts SET 
                total_marks_obtained = ?, percentage = ?, pass_status = ?, attempt_status = ?
                WHERE attempt_id = ?";
            $stmt = $conn->prepare($update_sql);
            $stmt->bind_param("ddssi", $total_marks_obtained, $percentage, $pass_status, $final_status, $attempt_id);
            $stmt->execute();
        }
        
        $al = $conn->prepare("INSERT INTO student_activity_log (student_id, activity_type, reference_id) VALUES (?, 'test_attempt', ?)");
        $al->bind_param("ii", $student_id, $test_id);
        $al->execute();
        $conn->commit();

        // ── ADDED: Notify teacher after commit — only theory/mixed needs review ──
        if ($test['test_type'] === 'theory' || $test['test_type'] === 'mixed') {
            triggerTestSubmitted($conn, $test['teacher_id'], $student_name, $test['title'], $attempt_id);
        }

        header("Location: test_result.php?id=$test_id");
        exit;
        
    } catch (Exception $e) {
        $conn->rollback();
        $error_message = "Error submitting test: " . $e->getMessage();
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars($test['title']); ?> | PolyTeach</title>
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
        }
        
        * { font-family: 'Inter', sans-serif; margin: 0; padding: 0; box-sizing: border-box; }
        
        body {
            background: linear-gradient(135deg, #f8fafc 0%, #e2e8f0 100%);
            color: var(--text-primary);
            min-height: 100vh;
        }
        
        .test-header {
            background: var(--primary-gradient);
            color: white;
            padding: 2rem;
            position: sticky;
            top: 0;
            z-index: 100;
            box-shadow: 0 4px 20px rgba(0,0,0,0.1);
        }
        
        .test-info {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 1rem;
        }
        
        .test-title-section h1 {
            font-size: 1.5rem;
            font-weight: 700;
            margin-bottom: 0.5rem;
        }
        
        .test-meta-header {
            display: flex;
            gap: 2rem;
            font-size: 0.9rem;
            opacity: 0.95;
        }
        
        .timer-section {
            text-align: right;
        }
        
        .timer-label {
            font-size: 0.85rem;
            opacity: 0.9;
            margin-bottom: 0.25rem;
        }
        
        .timer-display {
            font-size: 2rem;
            font-weight: 700;
            font-family: 'Courier New', monospace;
            padding: 10px 20px;
            background: rgba(255,255,255,0.2);
            border-radius: 12px;
            backdrop-filter: blur(10px);
            min-width: 150px;
            display: inline-block;
        }
        
        .timer-warning {
            background: rgba(239, 68, 68, 0.3) !important;
            animation: pulse-timer 1s infinite;
        }
        
        @keyframes pulse-timer {
            0%, 100% { transform: scale(1); }
            50% { transform: scale(1.05); }
        }
        
        .container-test {
            max-width: 900px;
            margin: 2rem auto;
            padding: 0 1.5rem;
        }
        
        .instructions-card {
            background: var(--card-bg);
            border-radius: 16px;
            padding: 2rem;
            margin-bottom: 2rem;
            box-shadow: 0 4px 20px rgba(0,0,0,0.08);
            border-left: 4px solid var(--info);
        }
        
        .instructions-card h3 {
            color: var(--info);
            margin-bottom: 1rem;
            font-weight: 600;
        }
        
        .instructions-list {
            list-style: none;
            padding: 0;
        }
        
        .instructions-list li {
            padding: 0.5rem 0;
            padding-left: 2rem;
            position: relative;
        }
        
        .instructions-list li::before {
            content: '✓';
            position: absolute;
            left: 0;
            color: var(--success);
            font-weight: bold;
        }
        
        .question-card {
            background: var(--card-bg);
            border-radius: 16px;
            padding: 2rem;
            margin-bottom: 1.5rem;
            box-shadow: 0 4px 20px rgba(0,0,0,0.08);
            transition: all 0.3s ease;
        }
        
        .question-card:hover {
            box-shadow: 0 8px 30px rgba(0,0,0,0.12);
        }
        
        .question-header {
            display: flex;
            justify-content: space-between;
            align-items: start;
            margin-bottom: 1rem;
            padding-bottom: 1rem;
            border-bottom: 2px solid #e5e7eb;
        }
        
        .question-number {
            background: var(--primary-gradient);
            color: white;
            padding: 8px 16px;
            border-radius: 12px;
            font-weight: 600;
            font-size: 0.9rem;
        }
        
        .question-marks {
            background: rgba(16, 185, 129, 0.1);
            color: var(--success);
            padding: 8px 16px;
            border-radius: 12px;
            font-weight: 600;
            font-size: 0.9rem;
        }
        
        .question-text {
            font-size: 1.05rem;
            line-height: 1.7;
            color: var(--text-primary);
            margin-bottom: 1.5rem;
            font-weight: 500;
        }
        
        .options-container {
            display: flex;
            flex-direction: column;
            gap: 1rem;
        }
        
        .option-label {
            display: flex;
            align-items: start;
            padding: 1rem 1.25rem;
            border: 2px solid #e5e7eb;
            border-radius: 12px;
            cursor: pointer;
            transition: all 0.3s ease;
            background: white;
        }
        
        .option-label:hover {
            border-color: var(--primary-solid);
            background: rgba(102, 126, 234, 0.05);
            transform: translateX(4px);
        }
        
        .option-label input[type="radio"] {
            margin-right: 1rem;
            margin-top: 0.25rem;
            width: 20px;
            height: 20px;
            cursor: pointer;
        }
        
        .option-label input[type="radio"]:checked ~ .option-text {
            color: var(--primary-solid);
            font-weight: 600;
        }
        
        .option-label:has(input:checked) {
            border-color: var(--primary-solid);
            background: rgba(102, 126, 234, 0.1);
        }
        
        .option-text {
            flex: 1;
            line-height: 1.6;
        }
        
        .file-upload-section {
            margin-top: 1rem;
        }
        
        .file-upload-label {
            display: block;
            padding: 1.5rem;
            border: 2px dashed #cbd5e1;
            border-radius: 12px;
            text-align: center;
            cursor: pointer;
            transition: all 0.3s ease;
            background: white;
        }
        
        .file-upload-label:hover {
            border-color: var(--primary-solid);
            background: rgba(102, 126, 234, 0.05);
        }
        
        .file-upload-label i {
            font-size: 2rem;
            color: var(--primary-solid);
            margin-bottom: 0.5rem;
        }
        
        .file-upload-text {
            color: var(--text-secondary);
            font-size: 0.9rem;
        }
        
        .file-upload-input {
            display: none;
        }
        
        .file-selected {
            margin-top: 0.5rem;
            padding: 0.75rem;
            background: rgba(16, 185, 129, 0.1);
            border-radius: 8px;
            color: var(--success);
            font-weight: 500;
            display: none;
        }
        
        .submit-section {
            background: var(--card-bg);
            border-radius: 16px;
            padding: 2rem;
            text-align: center;
            box-shadow: 0 4px 20px rgba(0,0,0,0.08);
            position: sticky;
            bottom: 20px;
        }
        
        .submit-btn {
            background: var(--primary-gradient);
            color: white;
            border: none;
            padding: 1rem 3rem;
            border-radius: 12px;
            font-size: 1.1rem;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.3s ease;
            box-shadow: 0 4px 15px rgba(102, 126, 234, 0.3);
        }
        
        .submit-btn:hover {
            transform: translateY(-2px);
            box-shadow: 0 6px 25px rgba(102, 126, 234, 0.4);
        }
        
        .submit-warning {
            margin-top: 1rem;
            color: var(--text-secondary);
            font-size: 0.9rem;
        }
        
        @media (max-width: 768px) {
            .test-info {
                flex-direction: column;
            }
            
            .timer-section {
                text-align: left;
                width: 100%;
            }
            
            .question-card {
                padding: 1.5rem;
            }
        }
    </style>
</head>

<body>
    <!-- Test Header with Timer -->
    <div class="test-header">
        <div class="container-test">
            <div class="test-info">
                <div class="test-title-section">
                    <h1><?php echo htmlspecialchars($test['title']); ?></h1>
                    <div class="test-meta-header">
                        <span>
                            <i class="fas fa-book"></i>
                            <?php echo htmlspecialchars($test['subject_code']); ?>
                        </span>
                        <span>
                            <i class="fas fa-award"></i>
                            <?php echo $test['total_marks']; ?> Marks
                        </span>
                        <span>
                            <i class="fas fa-question-circle"></i>
                            <?php echo count($mcq_questions) + count($theory_questions); ?> Questions
                        </span>
                    </div>
                </div>
                <div class="timer-section">
                    <div class="timer-label">Time Remaining</div>
                    <div class="timer-display" id="timer">
                        <?php echo $test['time_limit_minutes']; ?>:00
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="container-test">
        <!-- Instructions -->
        <div class="instructions-card">
            <h3><i class="fas fa-info-circle me-2"></i>Test Instructions</h3>
            <ul class="instructions-list">
                <li>You have <strong><?php echo $test['time_limit_minutes']; ?> minutes</strong> to complete this test</li>
                <li>The test will auto-submit when time runs out</li>
                <?php if (!empty($mcq_questions)): ?>
                    <li>For MCQ questions, select the correct option</li>
                <?php endif; ?>
                <?php if (!empty($theory_questions)): ?>
                    <li>For theory questions, upload your answer as PDF, JPG, or PNG</li>
                <?php endif; ?>
                <li>Make sure to click "Submit Test" when you're done</li>
                <li>You cannot attempt this test again after submission</li>
            </ul>
        </div>

        <!-- Test Form -->
        <form method="POST" enctype="multipart/form-data" id="testForm">
            <input type="hidden" name="started_at" value="<?php echo date('Y-m-d H:i:s'); ?>">
            
            <!-- MCQ Questions -->
            <?php if (!empty($mcq_questions)): ?>
                <?php foreach ($mcq_questions as $index => $question): ?>
                    <div class="question-card">
                        <div class="question-header">
                            <span class="question-number">
                                <i class="fas fa-list-check"></i>
                                Question <?php echo $index + 1; ?>
                            </span>
                            <span class="question-marks">
                                <i class="fas fa-star"></i>
                                <?php echo $question['marks']; ?> marks
                            </span>
                        </div>
                        
                        <div class="question-text">
                            <?php echo nl2br(htmlspecialchars($question['question_text'])); ?>
                        </div>
                        
                        <div class="options-container">
                            <?php 
                            $options = ['A' => $question['option_a'], 'B' => $question['option_b'], 
                                       'C' => $question['option_c'], 'D' => $question['option_d']];
                            foreach ($options as $key => $value): 
                            ?>
                                <label class="option-label">
                                    <input type="radio" name="mcq_<?php echo $question['question_id']; ?>" 
                                           value="<?php echo $key; ?>" required>
                                    <span class="option-text">
                                        <strong><?php echo $key; ?>.</strong> 
                                        <?php echo htmlspecialchars($value); ?>
                                    </span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>

            <!-- Theory Questions -->
            <?php if (!empty($theory_questions)): ?>
                <?php 
                $start_index = count($mcq_questions);
                foreach ($theory_questions as $index => $question): 
                    $q_num = $start_index + $index + 1;
                ?>
                    <div class="question-card">
                        <div class="question-header">
                            <span class="question-number">
                                <i class="fas fa-pen"></i>
                                Question <?php echo $q_num; ?> (Theory)
                            </span>
                            <span class="question-marks">
                                <i class="fas fa-star"></i>
                                <?php echo $question['marks']; ?> marks
                            </span>
                        </div>
                        
                        <div class="question-text">
                            <?php echo nl2br(htmlspecialchars($question['question_text'])); ?>
                        </div>
                        
                        <div class="file-upload-section">
                            <label class="file-upload-label" for="theory_<?php echo $question['question_id']; ?>">
                                <i class="fas fa-cloud-upload-alt d-block"></i>
                                <div class="file-upload-text">
                                    <strong>Upload your answer</strong><br>
                                    <small>PDF, JPG, or PNG (Max 10MB)</small>
                                </div>
                            </label>
                            <input type="file" 
                                   class="file-upload-input" 
                                   id="theory_<?php echo $question['question_id']; ?>"
                                   name="theory_<?php echo $question['question_id']; ?>"
                                   accept=".pdf,.jpg,.jpeg,.png"
                                   onchange="showFileName(this)"
                                   required>
                            <div class="file-selected" id="selected_<?php echo $question['question_id']; ?>">
                                <i class="fas fa-check-circle"></i> 
                                <span class="filename"></span>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>

            <!-- Submit Section -->
            <div class="submit-section">
                <button type="submit" name="submit_test" class="submit-btn" onclick="return confirmSubmit()">
                    <i class="fas fa-paper-plane me-2"></i>
                    Submit Test
                </button>
                <div class="submit-warning">
                    <i class="fas fa-exclamation-triangle"></i>
                    Make sure you've answered all questions before submitting
                </div>
            </div>
        </form>
    </div>

    <script>
        // Timer functionality
        const timeLimit = <?php echo $test['time_limit_minutes']; ?> * 60; // in seconds
        let timeRemaining = timeLimit;
        
        function updateTimer() {
            const minutes = Math.floor(timeRemaining / 60);
            const seconds = timeRemaining % 60;
            
            const display = `${minutes.toString().padStart(2, '0')}:${seconds.toString().padStart(2, '0')}`;
            document.getElementById('timer').textContent = display;
            
            // Warning when less than 5 minutes
            if (timeRemaining <= 300) {
                document.getElementById('timer').classList.add('timer-warning');
            }
            
            if (timeRemaining <= 0) {
                // Auto-submit form
                alert('Time is up! Your test will be auto-submitted.');
                document.getElementById('testForm').submit();
                return;
            }
            
            timeRemaining--;
        }
        
        // Start timer
        setInterval(updateTimer, 1000);
        updateTimer();
        
        // File upload feedback
        function showFileName(input) {
            const selectedDiv = document.getElementById('selected_' + input.id.replace('theory_', ''));
            if (input.files && input.files[0]) {
                selectedDiv.style.display = 'block';
                selectedDiv.querySelector('.filename').textContent = input.files[0].name;
            } else {
                selectedDiv.style.display = 'none';
            }
        }
        
        // Confirm before submit
        function confirmSubmit() {
            return confirm('Are you sure you want to submit? You cannot change your answers after submission.');
        }
        
        // Prevent accidental page refresh
        window.addEventListener('beforeunload', function (e) {
            e.preventDefault();
            e.returnValue = '';
        });
        
        // Remove beforeunload when submitting
        document.getElementById('testForm').addEventListener('submit', function() {
            window.removeEventListener('beforeunload', function() {});
        });
    </script>
</body>
</html>