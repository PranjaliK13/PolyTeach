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

// Get all subjects
$subjects_sql = "SELECT subject_id, subject_code, subject_name FROM subjects_master ORDER BY subject_name";
$subjects = $conn->query($subjects_sql)->fetch_all(MYSQLI_ASSOC);

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_test'])) {
    $subject_id = (int)$_POST['subject_id'];
    $semester = (int)$_POST['semester'];
    $unit = trim($_POST['unit']);
    $test_type = $_POST['test_type'];
    $title = trim($_POST['title']);
    $description = trim($_POST['description']);
    $total_marks = (int)$_POST['total_marks'];
    $passing_marks = !empty($_POST['passing_marks']) ? (int)$_POST['passing_marks'] : null;
    $available_from = $_POST['available_from'];
    // If "always available" checked, set available_till far in future
    $always_available = isset($_POST['always_available']) ? true : false;
    $available_till = $always_available ? '2099-12-31 23:59:59' : $_POST['available_till'];
    $time_limit_minutes = (int)$_POST['time_limit_minutes'];
    $allow_cross_checking = isset($_POST['allow_cross_checking']) ? 1 : 0;
    $show_correct_answers = isset($_POST['show_correct_answers']) ? 1 : 0;
    $status = $_POST['status'];

    // Validate: subject must be selected from list
    if (!$subject_id) {
        $error_message = "Please select a valid subject from the list.";
    } else {
        $insert_sql = "INSERT INTO tests (
            teacher_id, subject_id, semester, unit, test_type, title, description,
            total_marks, passing_marks, available_from, available_till, time_limit_minutes,
            allow_cross_checking, show_correct_answers, status
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
        
        $stmt = $conn->prepare($insert_sql);
        $stmt->bind_param("iiissssiissiiss", 
            $teacher_id, $subject_id, $semester, $unit, $test_type, $title, $description,
            $total_marks, $passing_marks, $available_from, $available_till, $time_limit_minutes,
            $allow_cross_checking, $show_correct_answers, $status
        );
        
        if ($stmt->execute()) {
            $test_id = $conn->insert_id;
            $_SESSION['success_message'] = "Test created successfully!";
            header("Location: add_questions.php?id=$test_id");
            exit;
        } else {
            $error_message = "Error creating test: " . $conn->error;
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Create Test | PolyTeach</title>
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
        
        .container-form {
            max-width: 900px;
            margin: 0 auto;
            padding: 0 1rem 2rem;
        }
        
        .form-card {
            background: var(--card-bg);
            border-radius: 24px;
            padding: 2rem;
            box-shadow: var(--shadow);
            margin-bottom: 2rem;
        }
        
        .form-section {
            margin-bottom: 2rem;
        }
        
        .form-section:last-child {
            margin-bottom: 0;
        }
        
        .section-title {
            font-size: 1.3rem;
            font-weight: 700;
            color: var(--text-primary);
            margin-bottom: 1.5rem;
            display: flex;
            align-items: center;
            gap: 0.75rem;
            padding-bottom: 0.75rem;
            border-bottom: 2px solid rgba(102, 126, 234, 0.2);
        }
        
        .section-title i {
            color: var(--primary-solid);
        }
        
        .form-label {
            font-weight: 600;
            color: var(--text-primary);
            margin-bottom: 0.5rem;
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }
        
        .form-label .required {
            color: var(--danger);
        }
        
        .form-control, .form-select {
            padding: 12px 16px;
            border: 2px solid #e5e7eb;
            border-radius: 12px;
            font-size: 0.95rem;
            transition: all 0.3s ease;
            background: white;
        }
        
        .form-control:focus, .form-select:focus {
            border-color: var(--primary-solid);
            box-shadow: 0 0 0 4px rgba(102, 126, 234, 0.1);
            outline: none;
        }
        
        .form-text {
            font-size: 0.85rem;
            color: var(--text-secondary);
            margin-top: 0.5rem;
        }
        
        .form-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
            gap: 1.5rem;
        }
        
        .test-type-selector {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
            gap: 1rem;
            margin-top: 0.5rem;
        }
        
        .type-option {
            position: relative;
        }
        
        .type-option input[type="radio"] {
            position: absolute;
            opacity: 0;
        }
        
        .type-label {
            display: block;
            padding: 1.5rem 1rem;
            border: 2px solid #e5e7eb;
            border-radius: 16px;
            text-align: center;
            cursor: pointer;
            transition: all 0.3s ease;
            background: white;
        }
        
        .type-label:hover {
            border-color: var(--primary-solid);
            background: rgba(102, 126, 234, 0.05);
            transform: translateY(-2px);
        }
        
        .type-option input[type="radio"]:checked ~ .type-label {
            border-color: var(--primary-solid);
            background: var(--primary-gradient);
            color: white;
        }
        
        .type-icon {
            font-size: 2rem;
            margin-bottom: 0.5rem;
            display: block;
        }
        
        .type-name {
            font-weight: 600;
            font-size: 0.95rem;
        }
        
        .checkbox-group {
            display: flex;
            flex-direction: column;
            gap: 1rem;
            margin-top: 1rem;
        }
        
        .checkbox-item {
            display: flex;
            align-items: start;
            padding: 1rem;
            background: rgba(102, 126, 234, 0.05);
            border-radius: 12px;
            cursor: pointer;
            transition: all 0.3s ease;
        }
        
        .checkbox-item:hover {
            background: rgba(102, 126, 234, 0.1);
        }
        
        .checkbox-item input[type="checkbox"] {
            width: 20px;
            height: 20px;
            margin-right: 1rem;
            margin-top: 0.25rem;
            cursor: pointer;
        }
        
        .checkbox-label {
            flex: 1;
        }
        
        .checkbox-title {
            font-weight: 600;
            color: var(--text-primary);
            margin-bottom: 0.25rem;
        }
        
        .checkbox-desc {
            font-size: 0.85rem;
            color: var(--text-secondary);
        }
        
        .status-selector {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 1rem;
            margin-top: 0.5rem;
        }
        
        .status-option {
            position: relative;
        }
        
        .status-option input[type="radio"] {
            position: absolute;
            opacity: 0;
        }
        
        .status-label {
            display: block;
            padding: 1rem;
            border: 2px solid #e5e7eb;
            border-radius: 12px;
            cursor: pointer;
            transition: all 0.3s ease;
            background: white;
            text-align: center;
        }
        
        .status-label:hover {
            border-color: var(--primary-solid);
            background: rgba(102, 126, 234, 0.05);
        }
        
        .status-option input[type="radio"]:checked ~ .status-label {
            border-color: var(--success);
            background: rgba(16, 185, 129, 0.1);
        }
        
        .status-option input[type="radio"]:checked ~ .status-label.draft {
            border-color: var(--warning);
            background: rgba(245, 158, 11, 0.1);
        }
        
        .submit-section {
            display: flex;
            gap: 1rem;
            justify-content: flex-end;
            margin-top: 2rem;
            padding-top: 2rem;
            border-top: 2px solid #e5e7eb;
            flex-wrap: wrap;
        }
        
        .btn-submit {
            background: var(--primary-gradient);
            color: white;
            border: none;
            padding: 14px 32px;
            border-radius: 12px;
            font-weight: 600;
            font-size: 1rem;
            cursor: pointer;
            transition: all 0.3s ease;
            display: inline-flex;
            align-items: center;
            gap: 0.5rem;
        }
        
        .btn-submit:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 25px rgba(102, 126, 234, 0.3);
        }
        
        .btn-cancel {
            background: #e5e7eb;
            color: var(--text-primary);
            border: none;
            padding: 14px 32px;
            border-radius: 12px;
            font-weight: 600;
            font-size: 1rem;
            cursor: pointer;
            transition: all 0.3s ease;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 0.5rem;
        }
        
        .btn-cancel:hover {
            background: #d1d5db;
        }
        
        .alert {
            padding: 1rem 1.5rem;
            border-radius: 12px;
            margin-bottom: 1.5rem;
            display: flex;
            align-items: center;
            gap: 1rem;
        }
        
        .alert-danger {
            background: rgba(239, 68, 68, 0.1);
            border-left: 4px solid var(--danger);
            color: var(--danger);
        }

        /* ── CHANGE 1: Searchable Subject Dropdown ── */
        .subject-search-wrapper {
            position: relative;
        }

        .subject-search-input {
            width: 100%;
            padding: 12px 40px 12px 16px;
            border: 2px solid #e5e7eb;
            border-radius: 12px;
            font-size: 0.95rem;
            transition: all 0.3s ease;
            background: white;
            cursor: text;
        }

        .subject-search-input:focus {
            border-color: var(--primary-solid);
            box-shadow: 0 0 0 4px rgba(102, 126, 234, 0.1);
            outline: none;
        }

        .subject-search-input.selected {
            border-color: var(--success);
            background: rgba(16, 185, 129, 0.04);
            padding-right: 70px;
        }

        .subject-toggle-btn {
            position: absolute;
            right: 10px;
            top: 50%;
            transform: translateY(-50%);
            background: none;
            border: none;
            cursor: pointer;
            color: var(--text-secondary);
            font-size: 1rem;
            padding: 4px 6px;
            border-radius: 6px;
            transition: all 0.2s;
            display: flex;
            align-items: center;
            gap: 4px;
        }

        .subject-toggle-btn:hover {
            color: var(--primary-solid);
            background: rgba(102, 126, 234, 0.1);
        }

        .subject-clear-btn {
            position: absolute;
            right: 40px;
            top: 50%;
            transform: translateY(-50%);
            background: none;
            border: none;
            cursor: pointer;
            color: var(--danger);
            font-size: 0.85rem;
            padding: 4px 6px;
            border-radius: 6px;
            display: none;
            transition: all 0.2s;
        }

        .subject-clear-btn:hover {
            background: rgba(239, 68, 68, 0.1);
        }

        .subject-dropdown {
            position: absolute;
            top: calc(100% + 6px);
            left: 0;
            right: 0;
            background: white;
            border: 2px solid var(--primary-solid);
            border-radius: 12px;
            box-shadow: 0 10px 40px rgba(0,0,0,0.15);
            z-index: 999;
            max-height: 260px;
            overflow-y: auto;
            display: none;
        }

        .subject-dropdown.open {
            display: block;
        }

        .subject-option {
            padding: 10px 16px;
            cursor: pointer;
            font-size: 0.9rem;
            border-bottom: 1px solid #f1f5f9;
            transition: background 0.15s;
            line-height: 1.4;
        }

        .subject-option:last-child {
            border-bottom: none;
        }

        .subject-option:hover, .subject-option.highlighted {
            background: rgba(102, 126, 234, 0.08);
            color: var(--primary-solid);
        }

        .subject-option .subject-code {
            font-weight: 700;
            color: var(--primary-solid);
            margin-right: 6px;
        }

        .subject-no-results {
            padding: 1rem 16px;
            color: var(--text-secondary);
            font-size: 0.9rem;
            text-align: center;
        }

        /* ── CHANGE 2: Always Available toggle ── */
        .always-available-toggle {
            display: flex;
            align-items: center;
            gap: 0.75rem;
            margin-bottom: 0.5rem;
            padding: 0.6rem 1rem;
            background: rgba(16, 185, 129, 0.06);
            border: 2px solid transparent;
            border-radius: 12px;
            cursor: pointer;
            transition: all 0.3s;
            user-select: none;
        }

        .always-available-toggle:hover {
            border-color: var(--success);
            background: rgba(16, 185, 129, 0.1);
        }

        .always-available-toggle input[type="checkbox"] {
            width: 18px;
            height: 18px;
            accent-color: var(--success);
            cursor: pointer;
            flex-shrink: 0;
        }

        .always-available-toggle.active {
            border-color: var(--success);
            background: rgba(16, 185, 129, 0.1);
        }

        .always-available-toggle .toggle-text strong {
            color: var(--success);
        }

        .always-available-toggle .toggle-text small {
            display: block;
            color: var(--text-secondary);
            font-size: 0.8rem;
            margin-top: 1px;
        }

        @media (max-width: 768px) {
            .page-header { padding: 1.5rem; }
            .container-form { padding: 0 0.75rem 2rem; }
            .form-card { padding: 1.5rem; }
            .form-grid { grid-template-columns: 1fr; }
            .test-type-selector { grid-template-columns: 1fr; }
            .status-selector { grid-template-columns: 1fr; }
            .submit-section { flex-direction: column-reverse; }
            .btn-submit, .btn-cancel { width: 100%; justify-content: center; }
            .page-header h1 { font-size: 1.5rem !important; }
        }
        
        @media (max-width: 576px) {
            .back-btn, .btn-dashboard { width: 100%; justify-content: center; margin: 0.25rem 0; }
            .section-title { font-size: 1.1rem; }
        }
    </style>
</head>

<body>
    <div class="container-form">
        <!-- Header -->
        <div class="page-header">
            <div class="row align-items-center">
                <div class="col-md-8">
                    <h1 class="h3 mb-2 fw-bold">
                        <i class="fas fa-plus-circle me-3"></i>
                        Create New Test
                    </h1>
                    <p class="mb-0 opacity-90">Set up a new exam for your students</p>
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

        <?php if (isset($error_message)): ?>
        <div class="alert alert-danger">
            <i class="fas fa-exclamation-circle"></i>
            <span><?php echo $error_message; ?></span>
        </div>
        <?php endif; ?>

        <!-- Form -->
        <form method="POST" class="form-card" id="createTestForm">
            <!-- Basic Information -->
            <div class="form-section">
                <h3 class="section-title">
                    <i class="fas fa-info-circle"></i>
                    Basic Information
                </h3>
                
                <div class="mb-3">
                    <label class="form-label">
                        Test Title <span class="required">*</span>
                    </label>
                    <input type="text" name="title" class="form-control" 
                           placeholder="e.g., Mid-Term Exam - Data Structures" required>
                    <div class="form-text">Choose a clear, descriptive title for your test</div>
                </div>

                <div class="mb-3">
                    <label class="form-label">Description</label>
                    <textarea name="description" class="form-control" rows="3" 
                              placeholder="Optional description or instructions for students"></textarea>
                </div>

                <div class="form-grid">
                    <!-- CHANGE 1: Searchable Subject Field -->
                    <div class="mb-3">
                        <label class="form-label">
                            Subject <span class="required">*</span>
                        </label>
                        <!-- Hidden actual value sent to PHP -->
                        <input type="hidden" name="subject_id" id="subject_id_input" value="">
                        <div class="subject-search-wrapper">
                            <input type="text"
                                   id="subjectSearchBox"
                                   class="subject-search-input"
                                   placeholder="Type to search subject..."
                                   autocomplete="off">
                            <!-- Clear button (shown only when selected) -->
                            <button type="button" class="subject-clear-btn" id="subjectClearBtn" title="Clear selection">
                                <i class="fas fa-times"></i>
                            </button>
                            <!-- Toggle list button -->
                            <button type="button" class="subject-toggle-btn" id="subjectToggleBtn" title="Show list">
                                <i class="fas fa-chevron-down" id="subjectChevron"></i>
                            </button>
                            <!-- Dropdown list -->
                            <div class="subject-dropdown" id="subjectDropdown">
                                <?php foreach ($subjects as $subject): ?>
                                    <div class="subject-option"
                                         data-id="<?php echo $subject['subject_id']; ?>"
                                         data-label="<?php echo htmlspecialchars($subject['subject_code'] . ' - ' . $subject['subject_name']); ?>">
                                        <span class="subject-code"><?php echo htmlspecialchars($subject['subject_code']); ?></span>
                                        <?php echo htmlspecialchars($subject['subject_name']); ?>
                                    </div>
                                <?php endforeach; ?>
                                <div class="subject-no-results" id="subjectNoResults" style="display:none;">
                                    No subject found. Please select from the list.
                                </div>
                            </div>
                        </div>
                        <div class="form-text" id="subjectHint">Type to search, then click a subject from the list to select it.</div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label">
                            Semester <span class="required">*</span>
                        </label>
                        <select name="semester" class="form-select" required>
                            <option value="">Select Semester</option>
                            <?php for($i = 1; $i <= 6; $i++): ?>
                                <option value="<?php echo $i; ?>">Semester <?php echo $i; ?></option>
                            <?php endfor; ?>
                        </select>
                    </div>

                    <div class="mb-3">
                        <label class="form-label">Unit/Chapter</label>
                        <input type="text" name="unit" class="form-control" 
                               placeholder="e.g., Unit 1, Chapter 3">
                    </div>
                </div>
            </div>

            <!-- Test Type -->
            <div class="form-section">
                <h3 class="section-title">
                    <i class="fas fa-layer-group"></i>
                    Test Type
                </h3>
                
                <div class="test-type-selector">
                    <div class="type-option">
                        <input type="radio" name="test_type" value="mcq" id="type_mcq" required>
                        <label for="type_mcq" class="type-label">
                            <i class="fas fa-list-check type-icon"></i>
                            <span class="type-name">MCQ Only</span>
                        </label>
                    </div>
                    <div class="type-option">
                        <input type="radio" name="test_type" value="theory" id="type_theory">
                        <label for="type_theory" class="type-label">
                            <i class="fas fa-pen type-icon"></i>
                            <span class="type-name">Theory Only</span>
                        </label>
                    </div>
                    <div class="type-option">
                        <input type="radio" name="test_type" value="mixed" id="type_mixed">
                        <label for="type_mixed" class="type-label">
                            <i class="fas fa-layer-group type-icon"></i>
                            <span class="type-name">Mixed</span>
                        </label>
                    </div>
                </div>
            </div>

            <!-- Marks Configuration -->
            <div class="form-section">
                <h3 class="section-title">
                    <i class="fas fa-award"></i>
                    Marks Configuration
                </h3>
                
                <div class="form-grid">
                    <div class="mb-3">
                        <label class="form-label">
                            Total Marks <span class="required">*</span>
                        </label>
                        <input type="number" name="total_marks" class="form-control" 
                               min="1" placeholder="e.g., 50" required>
                    </div>

                    <div class="mb-3">
                        <label class="form-label">Passing Marks (Optional)</label>
                        <input type="number" name="passing_marks" class="form-control" 
                               min="0" placeholder="e.g., 25">
                        <div class="form-text">Leave empty if not applicable</div>
                    </div>
                </div>
            </div>

            <!-- Schedule -->
            <div class="form-section">
                <h3 class="section-title">
                    <i class="fas fa-calendar-alt"></i>
                    Schedule & Timing
                </h3>
                
                <!-- Row 1: Available From + Available Till side by side -->
                <div class="form-grid" style="grid-template-columns: 1fr 1fr; gap: 1.5rem;">
                    <div class="mb-0">
                        <label class="form-label">
                            Available From <span class="required">*</span>
                        </label>
                        <input type="datetime-local" name="available_from" class="form-control" required>
                    </div>

                    <!-- CHANGE 2: Available Till with Always Available toggle -->
                    <div class="mb-0">
                        <label class="form-label">
                            Available Till <span class="required" id="available_till_required">*</span>
                        </label>
                        <!-- Always Available checkbox -->
                        <label class="always-available-toggle" id="alwaysAvailableToggle">
                            <input type="checkbox" name="always_available" id="alwaysAvailableCheck" value="1">
                            <div class="toggle-text">
                                <strong><i class="fas fa-infinity me-1"></i> Always Available</strong>
                                <small>No deadline — students can attempt anytime</small>
                            </div>
                        </label>
                        <!-- DateTime field (hidden when Always Available is checked) -->
                        <div id="availableTillWrapper">
                            <input type="datetime-local" name="available_till" id="available_till_input" class="form-control">
                        </div>
                    </div>
                </div>

                <!-- Row 2: Time Limit alone -->
                <div class="mt-3" style="max-width: 300px;">
                    <label class="form-label">
                        Time Limit (Minutes) <span class="required">*</span>
                    </label>
                    <input type="number" name="time_limit_minutes" class="form-control" 
                           min="1" placeholder="e.g., 60" required>
                    <div class="form-text">How long students have once they start</div>
                </div>
            </div>

            <!-- Settings -->
            <div class="form-section">
                <h3 class="section-title">
                    <i class="fas fa-cog"></i>
                    Additional Settings
                </h3>
                
                <div class="checkbox-group">
                    <label class="checkbox-item">
                        <input type="checkbox" name="show_correct_answers" value="1" checked>
                        <div class="checkbox-label">
                            <div class="checkbox-title">Show Correct Answers</div>
                            <div class="checkbox-desc">Students can see correct answers after submission (recommended for MCQ)</div>
                        </div>
                    </label>

                    <label class="checkbox-item">
                        <input type="checkbox" name="allow_cross_checking" value="1">
                        <div class="checkbox-label">
                            <div class="checkbox-title">Enable Cross-Checking</div>
                            <div class="checkbox-desc">Theory answers require verification from another teacher (ensures fairness)</div>
                        </div>
                    </label>
                </div>
            </div>

            <!-- Status -->
            <div class="form-section">
                <h3 class="section-title">
                    <i class="fas fa-toggle-on"></i>
                    Test Status
                </h3>
                
                <div class="status-selector">
                    <div class="status-option">
                        <input type="radio" name="status" value="draft" id="status_draft" checked>
                        <label for="status_draft" class="status-label draft">
                            <i class="fas fa-file-alt d-block mb-2" style="font-size: 1.5rem;"></i>
                            <strong>Save as Draft</strong>
                            <div style="font-size: 0.85rem; margin-top: 0.5rem; opacity: 0.8;">Not visible to students yet</div>
                        </label>
                    </div>
                    <div class="status-option">
                        <input type="radio" name="status" value="active" id="status_active">
                        <label for="status_active" class="status-label">
                            <i class="fas fa-check-circle d-block mb-2" style="font-size: 1.5rem;"></i>
                            <strong>Publish Now</strong>
                            <div style="font-size: 0.85rem; margin-top: 0.5rem; opacity: 0.8;">Make immediately available</div>
                        </label>
                    </div>
                </div>
            </div>

            <!-- Submit -->
            <div class="submit-section">
                <a href="my_tests.php" class="btn-cancel">
                    <i class="fas fa-times"></i>
                    Cancel
                </a>
                <button type="submit" name="create_test" class="btn-submit" id="submitBtn">
                    <i class="fas fa-arrow-right"></i>
                    Create & Add Questions
                </button>
            </div>
        </form>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        // ── Default datetimes ──
        const now = new Date();
        const tomorrow = new Date(now.getTime() + 24 * 60 * 60 * 1000);
        const nextWeek = new Date(now.getTime() + 7 * 24 * 60 * 60 * 1000);
        
        const formatDateTime = (date) => {
            const y = date.getFullYear();
            const mo = String(date.getMonth() + 1).padStart(2, '0');
            const d = String(date.getDate()).padStart(2, '0');
            const h = String(date.getHours()).padStart(2, '0');
            const mi = String(date.getMinutes()).padStart(2, '0');
            return `${y}-${mo}-${d}T${h}:${mi}`;
        };
        
        document.querySelector('input[name="available_from"]').value = formatDateTime(tomorrow);
        document.getElementById('available_till_input').value = formatDateTime(nextWeek);


        // ════════════════════════════════════════════
        // CHANGE 1: Searchable Subject Dropdown Logic
        // ════════════════════════════════════════════
        const searchBox      = document.getElementById('subjectSearchBox');
        const dropdown       = document.getElementById('subjectDropdown');
        const hiddenInput    = document.getElementById('subject_id_input');
        const clearBtn       = document.getElementById('subjectClearBtn');
        const toggleBtn      = document.getElementById('subjectToggleBtn');
        const chevron        = document.getElementById('subjectChevron');
        const noResults      = document.getElementById('subjectNoResults');
        const allOptions     = Array.from(document.querySelectorAll('.subject-option'));
        const subjectHint    = document.getElementById('subjectHint');

        let isSelected = false;   // true once user picks from list
        let dropdownOpen = false;

        function openDropdown() {
            dropdown.classList.add('open');
            chevron.classList.replace('fa-chevron-down', 'fa-chevron-up');
            dropdownOpen = true;
        }

        function closeDropdown() {
            dropdown.classList.remove('open');
            chevron.classList.replace('fa-chevron-up', 'fa-chevron-down');
            dropdownOpen = false;
        }

        function filterOptions(query) {
            const q = query.toLowerCase().trim();
            let anyVisible = false;
            allOptions.forEach(opt => {
                const label = opt.getAttribute('data-label').toLowerCase();
                const show = !q || label.includes(q);
                opt.style.display = show ? '' : 'none';
                if (show) anyVisible = true;
            });
            noResults.style.display = anyVisible ? 'none' : 'block';
        }

        function selectSubject(id, label) {
            hiddenInput.value = id;
            searchBox.value   = label;
            isSelected        = true;
            searchBox.classList.add('selected');
            clearBtn.style.display = 'block';
            subjectHint.textContent = '✓ Subject selected.';
            subjectHint.style.color = 'var(--success)';
            closeDropdown();
            filterOptions(''); // reset filter
        }

        function clearSelection() {
            hiddenInput.value = '';
            searchBox.value   = '';
            isSelected        = false;
            searchBox.classList.remove('selected');
            clearBtn.style.display = 'none';
            subjectHint.textContent = 'Type to search, then click a subject from the list to select it.';
            subjectHint.style.color = '';
            filterOptions('');
        }

        // Typing filters but does NOT select
        searchBox.addEventListener('input', () => {
            if (isSelected) {
                // User started typing after selection → clear selection, re-filter
                clearSelection();
            }
            filterOptions(searchBox.value);
            openDropdown();
        });

        searchBox.addEventListener('focus', () => {
            filterOptions(searchBox.value);
            openDropdown();
        });

        // Toggle button opens/closes list
        toggleBtn.addEventListener('click', (e) => {
            e.stopPropagation();
            if (dropdownOpen) {
                closeDropdown();
            } else {
                filterOptions(searchBox.value);
                openDropdown();
                searchBox.focus();
            }
        });

        // Clear button
        clearBtn.addEventListener('click', (e) => {
            e.stopPropagation();
            clearSelection();
            searchBox.focus();
        });

        // Clicking an option selects it
        allOptions.forEach(opt => {
            opt.addEventListener('mousedown', (e) => {
                e.preventDefault(); // prevent blur before click
                selectSubject(opt.getAttribute('data-id'), opt.getAttribute('data-label'));
            });
        });

        // Close when clicking outside
        document.addEventListener('click', (e) => {
            if (!e.target.closest('.subject-search-wrapper')) {
                closeDropdown();
            }
        });

        // Form submit: validate subject is selected from list
        document.getElementById('createTestForm').addEventListener('submit', (e) => {
            if (!hiddenInput.value) {
                e.preventDefault();
                searchBox.style.borderColor = 'var(--danger)';
                searchBox.focus();
                subjectHint.textContent = '⚠ Please select a subject from the list.';
                subjectHint.style.color = 'var(--danger)';
                openDropdown();
            }
        });


        // ════════════════════════════════════════════
        // CHANGE 2: Always Available Toggle Logic
        // ════════════════════════════════════════════
        const alwaysCheck      = document.getElementById('alwaysAvailableCheck');
        const tillWrapper      = document.getElementById('availableTillWrapper');
        const tillInput        = document.getElementById('available_till_input');
        const tillRequired     = document.getElementById('available_till_required');
        const toggleLabel      = document.getElementById('alwaysAvailableToggle');

        alwaysCheck.addEventListener('change', () => {
            if (alwaysCheck.checked) {
                tillWrapper.style.display = 'none';
                tillInput.removeAttribute('required');
                tillRequired.style.display = 'none';
                toggleLabel.classList.add('active');
            } else {
                tillWrapper.style.display = 'block';
                tillInput.setAttribute('required', 'required');
                tillRequired.style.display = '';
                toggleLabel.classList.remove('active');
            }
        });
    </script>
</body>
</html>