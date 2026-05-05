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

$test_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if (!$test_id) {
    header("Location: my_tests.php");
    exit;
}

// Verify test belongs to teacher
$test_sql = "
SELECT t.*, sm.subject_name, sm.subject_code
FROM tests t
JOIN subjects_master sm ON t.subject_id = sm.subject_id
WHERE t.test_id = ? AND t.teacher_id = ?";
$stmt = $conn->prepare($test_sql);
$stmt->bind_param("ii", $test_id, $teacher_id);
$stmt->execute();
$test = $stmt->get_result()->fetch_assoc();

if (!$test) {
    die("Test not found or you don't have permission.");
}

// Get all subjects for dropdown
$subjects_sql = "SELECT subject_id, subject_code, subject_name FROM subjects_master ORDER BY subject_name";
$subjects = $conn->query($subjects_sql)->fetch_all(MYSQLI_ASSOC);

// ── Handle: Update test details ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_test'])) {
    $subject_id       = (int)$_POST['subject_id'];
    $semester         = (int)$_POST['semester'];
    $unit             = trim($_POST['unit']);
    $test_type        = $_POST['test_type'];
    $title            = trim($_POST['title']);
    $description      = trim($_POST['description']);
    $total_marks      = (int)$_POST['total_marks'];
    $passing_marks    = !empty($_POST['passing_marks']) ? (int)$_POST['passing_marks'] : null;
    $available_from   = $_POST['available_from'];
    $always_available = isset($_POST['always_available']);
    $available_till   = $always_available ? '2099-12-31 23:59:59' : $_POST['available_till'];
    $time_limit_minutes = (int)$_POST['time_limit_minutes'];
    $allow_cross_checking = isset($_POST['allow_cross_checking']) ? 1 : 0;
    $show_correct_answers = isset($_POST['show_correct_answers']) ? 1 : 0;
    $status           = $_POST['status'];

    if (!$subject_id) {
        $error_message = "Please select a valid subject from the list.";
    } else {
        $upd = $conn->prepare("UPDATE tests SET
            subject_id=?, semester=?, unit=?, test_type=?, title=?, description=?,
            total_marks=?, passing_marks=?, available_from=?, available_till=?,
            time_limit_minutes=?, allow_cross_checking=?, show_correct_answers=?, status=?
            WHERE test_id=? AND teacher_id=?");
        $upd->bind_param(
            "iissssiissiissii",
            $subject_id, $semester, $unit, $test_type, $title, $description,
            $total_marks, $passing_marks, $available_from, $available_till,
            $time_limit_minutes, $allow_cross_checking, $show_correct_answers, $status,
            $test_id, $teacher_id
        );
        if ($upd->execute()) {
            $_SESSION['success_message'] = "Test details updated successfully!";
            header("Location: edit_test.php?id=$test_id&tab=details");
            exit;
        } else {
            $error_message = "Error updating test: " . $conn->error;
        }
    }
}

// ── Handle: Add MCQ question ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_mcq'])) {
    $question_text = trim($_POST['question_text']);
    $option_a = trim($_POST['option_a']);
    $option_b = trim($_POST['option_b']);
    $option_c = trim($_POST['option_c']);
    $option_d = trim($_POST['option_d']);
    $correct_option = $_POST['correct_option'];
    $marks = (float)$_POST['marks'];

    if ($question_text && $option_a && $option_b && $option_c && $option_d) {
        $ins = $conn->prepare("INSERT INTO test_mcq_questions (test_id, question_text, option_a, option_b, option_c, option_d, correct_option, marks) VALUES (?,?,?,?,?,?,?,?)");
        $ins->bind_param("issssssd", $test_id, $question_text, $option_a, $option_b, $option_c, $option_d, $correct_option, $marks);
        $ins->execute();
        $_SESSION['success_message'] = "MCQ question added!";
        header("Location: edit_test.php?id=$test_id&tab=questions");
        exit;
    } else {
        $error_message = "Please fill all question fields.";
    }
}

// ── Handle: Delete MCQ question ──
if (isset($_GET['delete_mcq'])) {
    $q_id = (int)$_GET['delete_mcq'];
    $del = $conn->prepare("DELETE FROM test_mcq_questions WHERE question_id=? AND test_id=?");
    $del->bind_param("ii", $q_id, $test_id);
    $del->execute();
    $_SESSION['success_message'] = "Question deleted.";
    header("Location: edit_test.php?id=$test_id&tab=questions");
    exit;
}

// ── Handle: Add Theory question ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_theory'])) {
    $question_text = trim($_POST['theory_question_text']);
    $marks = (float)$_POST['theory_marks'];
    if ($question_text) {
        $ins = $conn->prepare("INSERT INTO test_theory_questions (test_id, question_text, marks) VALUES (?,?,?)");
        $ins->bind_param("isd", $test_id, $question_text, $marks);
        $ins->execute();
        $_SESSION['success_message'] = "Theory question added!";
        header("Location: edit_test.php?id=$test_id&tab=questions");
        exit;
    }
}

// ── Handle: Delete Theory question ──
if (isset($_GET['delete_theory'])) {
    $q_id = (int)$_GET['delete_theory'];
    $del = $conn->prepare("DELETE FROM test_theory_questions WHERE question_id=? AND test_id=?");
    $del->bind_param("ii", $q_id, $test_id);
    $del->execute();
    $_SESSION['success_message'] = "Theory question deleted.";
    header("Location: edit_test.php?id=$test_id&tab=questions");
    exit;
}

// Reload test after any update
$stmt = $conn->prepare($test_sql);
$stmt->bind_param("ii", $test_id, $teacher_id);
$stmt->execute();
$test = $stmt->get_result()->fetch_assoc();

// Get questions
$mcq_questions = $conn->prepare("SELECT * FROM test_mcq_questions WHERE test_id=? ORDER BY question_id");
$mcq_questions->bind_param("i", $test_id);
$mcq_questions->execute();
$mcq_questions = $mcq_questions->get_result()->fetch_all(MYSQLI_ASSOC);

$theory_questions = $conn->prepare("SELECT * FROM test_theory_questions WHERE test_id=? ORDER BY question_id");
$theory_questions->bind_param("i", $test_id);
$theory_questions->execute();
$theory_questions = $theory_questions->get_result()->fetch_all(MYSQLI_ASSOC);

$active_tab = isset($_GET['tab']) ? $_GET['tab'] : 'details';

// Check if always_available
$is_always_available = (strpos($test['available_till'], '2099') !== false);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Edit Test | PolyTeach</title>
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
            --card-bg: rgba(255,255,255,0.95);
            --shadow: 0 20px 25px -5px rgba(0,0,0,0.1);
        }
        * { font-family:'Inter',sans-serif; margin:0; padding:0; box-sizing:border-box; }
        body { background:linear-gradient(135deg,#f8fafc 0%,#e2e8f0 100%); color:var(--text-primary); min-height:100vh; }

        .page-header {
            background: var(--primary-gradient);
            color: white; padding: 2rem; border-radius: 24px;
            margin-bottom: 2rem; box-shadow: var(--shadow); position: relative; overflow: hidden;
        }
        .page-header::before {
            content:''; position:absolute; top:0; left:0; right:0; height:4px;
            background:linear-gradient(90deg,transparent,rgba(255,255,255,.5),transparent);
            animation:shimmer 3s infinite;
        }
        @keyframes shimmer { 0%{transform:translateX(-100%)} 100%{transform:translateX(100%)} }

        .nav-btn {
            background:rgba(255,255,255,.2); backdrop-filter:blur(10px);
            border:1px solid rgba(255,255,255,.3); color:white;
            padding:10px 22px; border-radius:50px; text-decoration:none;
            font-weight:500; transition:all .3s; display:inline-flex; align-items:center; gap:8px; margin:.2rem;
        }
        .nav-btn:hover { background:rgba(255,255,255,.9); color:var(--primary-solid); transform:translateY(-2px); }

        .container-edit { max-width:960px; margin:0 auto; padding:0 1rem 3rem; }

        /* Tabs */
        .tab-nav {
            display:flex; gap:.5rem; margin-bottom:2rem;
            background:var(--card-bg); padding:.75rem; border-radius:16px;
            box-shadow:var(--shadow); flex-wrap:wrap;
        }
        .tab-btn {
            padding:10px 24px; border-radius:12px; border:none; font-weight:600;
            font-size:.95rem; cursor:pointer; transition:all .3s;
            background:rgba(102,126,234,.08); color:var(--text-primary);
            display:inline-flex; align-items:center; gap:.5rem;
        }
        .tab-btn:hover { background:rgba(102,126,234,.18); }
        .tab-btn.active { background:var(--primary-gradient); color:white; }

        /* Cards */
        .form-card { background:var(--card-bg); border-radius:20px; padding:2rem; box-shadow:var(--shadow); margin-bottom:1.5rem; }
        .section-title {
            font-size:1.2rem; font-weight:700; color:var(--text-primary);
            margin-bottom:1.5rem; display:flex; align-items:center; gap:.75rem;
            padding-bottom:.75rem; border-bottom:2px solid rgba(102,126,234,.15);
        }
        .section-title i { color:var(--primary-solid); }

        .form-label { font-weight:600; color:var(--text-primary); margin-bottom:.5rem; display:block; }
        .required { color:var(--danger); }
        .form-control, .form-select {
            padding:11px 15px; border:2px solid #e5e7eb; border-radius:12px;
            font-size:.95rem; transition:all .3s; background:white; width:100%;
        }
        .form-control:focus, .form-select:focus {
            border-color:var(--primary-solid); box-shadow:0 0 0 4px rgba(102,126,234,.1); outline:none;
        }
        .form-text { font-size:.82rem; color:var(--text-secondary); margin-top:.4rem; }
        .form-grid { display:grid; grid-template-columns:repeat(auto-fit,minmax(230px,1fr)); gap:1.25rem; }

        /* Test type selector */
        .test-type-selector { display:grid; grid-template-columns:repeat(3,1fr); gap:1rem; margin-top:.5rem; }
        .type-option { position:relative; }
        .type-option input[type="radio"] { position:absolute; opacity:0; }
        .type-label {
            display:block; padding:1.25rem 1rem; border:2px solid #e5e7eb;
            border-radius:14px; text-align:center; cursor:pointer; transition:all .3s; background:white;
        }
        .type-label:hover { border-color:var(--primary-solid); background:rgba(102,126,234,.05); }
        .type-option input[type="radio"]:checked ~ .type-label { border-color:var(--primary-solid); background:var(--primary-gradient); color:white; }
        .type-icon { font-size:1.8rem; margin-bottom:.4rem; display:block; }
        .type-name { font-weight:600; font-size:.9rem; }

        /* Checkboxes */
        .checkbox-group { display:flex; flex-direction:column; gap:.75rem; }
        .checkbox-item {
            display:flex; align-items:start; padding:.9rem 1rem;
            background:rgba(102,126,234,.05); border-radius:12px; cursor:pointer; transition:all .3s;
        }
        .checkbox-item:hover { background:rgba(102,126,234,.1); }
        .checkbox-item input[type="checkbox"] { width:20px; height:20px; margin-right:1rem; margin-top:.15rem; cursor:pointer; }
        .checkbox-label { flex:1; }
        .checkbox-title { font-weight:600; color:var(--text-primary); margin-bottom:.2rem; }
        .checkbox-desc { font-size:.82rem; color:var(--text-secondary); }

        /* Status selector */
        .status-selector { display:grid; grid-template-columns:repeat(2,1fr); gap:1rem; }
        .status-option { position:relative; }
        .status-option input[type="radio"] { position:absolute; opacity:0; }
        .status-label {
            display:block; padding:1rem; border:2px solid #e5e7eb; border-radius:12px;
            cursor:pointer; transition:all .3s; background:white; text-align:center;
        }
        .status-label:hover { border-color:var(--primary-solid); }
        .status-option input[type="radio"]:checked ~ .status-label { border-color:var(--success); background:rgba(16,185,129,.1); }
        .status-option input[type="radio"]:checked ~ .status-label.draft-lbl { border-color:var(--warning); background:rgba(245,158,11,.1); }

        /* Always available */
        .always-available-toggle {
            display:flex; align-items:center; gap:.75rem; margin-bottom:.5rem;
            padding:.6rem 1rem; background:rgba(16,185,129,.06); border:2px solid transparent;
            border-radius:12px; cursor:pointer; transition:all .3s; user-select:none;
        }
        .always-available-toggle:hover { border-color:var(--success); background:rgba(16,185,129,.1); }
        .always-available-toggle input[type="checkbox"] { width:18px; height:18px; accent-color:var(--success); flex-shrink:0; }
        .always-available-toggle.active { border-color:var(--success); background:rgba(16,185,129,.1); }
        .always-available-toggle .toggle-text strong { color:var(--success); }
        .always-available-toggle .toggle-text small { display:block; color:var(--text-secondary); font-size:.8rem; margin-top:1px; }

        /* Subject search */
        .subject-search-wrapper { position:relative; }
        .subject-search-input {
            width:100%; padding:11px 42px 11px 15px; border:2px solid #e5e7eb;
            border-radius:12px; font-size:.95rem; transition:all .3s; background:white;
        }
        .subject-search-input:focus { border-color:var(--primary-solid); box-shadow:0 0 0 4px rgba(102,126,234,.1); outline:none; }
        .subject-search-input.selected { border-color:var(--success); background:rgba(16,185,129,.04); }
        .subject-toggle-btn {
            position:absolute; right:8px; top:50%; transform:translateY(-50%);
            background:none; border:none; cursor:pointer; color:var(--text-secondary); font-size:.95rem;
            padding:4px 6px; border-radius:6px; transition:all .2s;
        }
        .subject-toggle-btn:hover { color:var(--primary-solid); background:rgba(102,126,234,.1); }
        .subject-clear-btn {
            position:absolute; right:36px; top:50%; transform:translateY(-50%);
            background:none; border:none; cursor:pointer; color:var(--danger);
            font-size:.82rem; padding:4px 6px; border-radius:6px; display:none; transition:all .2s;
        }
        .subject-clear-btn:hover { background:rgba(239,68,68,.1); }
        .subject-dropdown {
            position:absolute; top:calc(100% + 5px); left:0; right:0;
            background:white; border:2px solid var(--primary-solid); border-radius:12px;
            box-shadow:0 10px 40px rgba(0,0,0,.15); z-index:999; max-height:250px; overflow-y:auto; display:none;
        }
        .subject-dropdown.open { display:block; }
        .subject-option {
            padding:9px 15px; cursor:pointer; font-size:.88rem;
            border-bottom:1px solid #f1f5f9; transition:background .15s; line-height:1.4;
        }
        .subject-option:last-child { border-bottom:none; }
        .subject-option:hover, .subject-option.highlighted { background:rgba(102,126,234,.08); color:var(--primary-solid); }
        .subject-option .subject-code { font-weight:700; color:var(--primary-solid); margin-right:5px; }
        .subject-no-results { padding:.9rem 15px; color:var(--text-secondary); font-size:.88rem; text-align:center; }

        /* Buttons */
        .btn-save {
            background:var(--primary-gradient); color:white; border:none;
            padding:13px 30px; border-radius:12px; font-weight:600; font-size:.95rem;
            cursor:pointer; transition:all .3s; display:inline-flex; align-items:center; gap:.5rem;
        }
        .btn-save:hover { transform:translateY(-2px); box-shadow:0 8px 25px rgba(102,126,234,.3); }
        .btn-cancel {
            background:#e5e7eb; color:var(--text-primary); border:none;
            padding:13px 28px; border-radius:12px; font-weight:600; font-size:.95rem;
            cursor:pointer; transition:all .3s; text-decoration:none;
            display:inline-flex; align-items:center; gap:.5rem;
        }
        .btn-cancel:hover { background:#d1d5db; }
        .submit-section {
            display:flex; gap:1rem; justify-content:flex-end; margin-top:1.5rem;
            padding-top:1.5rem; border-top:2px solid #e5e7eb; flex-wrap:wrap;
        }

        /* Questions list */
        .question-item {
            background:white; border:2px solid #e5e7eb; border-radius:14px;
            padding:1.25rem; margin-bottom:1rem; transition:all .3s;
        }
        .question-item:hover { border-color:var(--primary-solid); }
        .question-item-header {
            display:flex; justify-content:space-between; align-items:start; gap:1rem; margin-bottom:.75rem;
        }
        .question-num {
            background:var(--primary-gradient); color:white; padding:5px 13px;
            border-radius:10px; font-weight:600; font-size:.85rem; white-space:nowrap;
        }
        .question-marks-badge {
            background:rgba(16,185,129,.1); color:var(--success);
            padding:5px 13px; border-radius:10px; font-weight:600; font-size:.85rem; white-space:nowrap;
        }
        .question-text-display { font-size:1rem; font-weight:500; line-height:1.6; color:var(--text-primary); margin-bottom:.75rem; }
        .options-grid { display:grid; grid-template-columns:1fr 1fr; gap:.5rem; }
        .option-item {
            padding:.6rem .9rem; border-radius:8px; font-size:.88rem;
            border:1px solid #e5e7eb; background:#f8fafc;
        }
        .option-item.correct { background:rgba(16,185,129,.1); border-color:var(--success); color:var(--success); font-weight:600; }
        .btn-delete-q {
            background:rgba(239,68,68,.1); color:var(--danger); border:none;
            padding:7px 14px; border-radius:9px; font-size:.85rem; font-weight:600;
            cursor:pointer; transition:all .3s; white-space:nowrap;
            display:inline-flex; align-items:center; gap:.4rem;
        }
        .btn-delete-q:hover { background:var(--danger); color:white; }

        /* Add question form */
        .add-q-form {
            background:rgba(102,126,234,.04); border:2px dashed rgba(102,126,234,.25);
            border-radius:16px; padding:1.5rem; margin-top:1.5rem;
        }
        .add-q-title { font-size:1rem; font-weight:700; color:var(--primary-solid); margin-bottom:1rem; }
        .correct-options { display:grid; grid-template-columns:repeat(4,1fr); gap:.5rem; margin-top:.5rem; }
        .correct-opt-label {
            display:block; padding:.7rem; border:2px solid #e5e7eb; border-radius:10px;
            text-align:center; cursor:pointer; font-weight:600; font-size:.88rem; transition:all .3s;
        }
        .correct-opt-label:hover { border-color:var(--success); background:rgba(16,185,129,.06); }
        input[type="radio"]:checked + .correct-opt-label { border-color:var(--success); background:rgba(16,185,129,.12); color:var(--success); }
        .radio-opt { position:absolute; opacity:0; }

        .alert {
            padding:1rem 1.5rem; border-radius:12px; margin-bottom:1.25rem;
            display:flex; align-items:center; gap:1rem;
        }
        .alert-success { background:rgba(16,185,129,.1); border-left:4px solid var(--success); color:var(--success); }
        .alert-danger  { background:rgba(239,68,68,.1);  border-left:4px solid var(--danger);  color:var(--danger); }

        @media(max-width:768px) {
            .test-type-selector { grid-template-columns:1fr; }
            .status-selector { grid-template-columns:1fr; }
            .options-grid { grid-template-columns:1fr; }
            .correct-options { grid-template-columns:repeat(2,1fr); }
        }
    </style>
</head>
<body>
<div class="container-edit">

    <!-- Header -->
    <div class="page-header">
        <div class="row align-items-center">
            <div class="col-md-8">
                <h1 class="h3 mb-2 fw-bold">
                    <i class="fas fa-edit me-3"></i>Edit Test
                </h1>
                <p class="mb-0 opacity-90"><?php echo htmlspecialchars($test['title']); ?></p>
            </div>
            <div class="col-md-4 text-md-end mt-3 mt-md-0">
                <a href="teacher_dashboard.php" class="nav-btn"><i class="fas fa-home"></i> Dashboard</a>
                <a href="my_tests.php" class="nav-btn"><i class="fas fa-arrow-left"></i> My Tests</a>
            </div>
        </div>
    </div>

    <?php if (isset($_SESSION['success_message'])): ?>
    <div class="alert alert-success">
        <i class="fas fa-check-circle"></i>
        <span><?php echo $_SESSION['success_message']; unset($_SESSION['success_message']); ?></span>
    </div>
    <?php endif; ?>
    <?php if (isset($error_message)): ?>
    <div class="alert alert-danger">
        <i class="fas fa-exclamation-circle"></i>
        <span><?php echo $error_message; ?></span>
    </div>
    <?php endif; ?>

    <!-- Tab Navigation -->
    <div class="tab-nav">
        <button class="tab-btn <?php echo $active_tab === 'details' ? 'active' : ''; ?>"
                onclick="switchTab('details')">
            <i class="fas fa-info-circle"></i> Test Details
        </button>
        <button class="tab-btn <?php echo $active_tab === 'questions' ? 'active' : ''; ?>"
                onclick="switchTab('questions')">
            <i class="fas fa-question-circle"></i>
            Questions
            <span style="background:rgba(255,255,255,.25);padding:2px 8px;border-radius:10px;font-size:.75rem;">
                <?php echo count($mcq_questions) + count($theory_questions); ?>
            </span>
        </button>
    </div>

    <!-- ═══ TAB: DETAILS ═══ -->
    <div id="tab-details" <?php echo $active_tab !== 'details' ? 'style="display:none"' : ''; ?>>
        <form method="POST" id="editTestForm">
            <div class="form-card">
                <h3 class="section-title"><i class="fas fa-info-circle"></i> Basic Information</h3>

                <div class="mb-3">
                    <label class="form-label">Test Title <span class="required">*</span></label>
                    <input type="text" name="title" class="form-control" required
                           value="<?php echo htmlspecialchars($test['title']); ?>">
                </div>
                <div class="mb-3">
                    <label class="form-label">Description</label>
                    <textarea name="description" class="form-control" rows="3"><?php echo htmlspecialchars($test['description'] ?? ''); ?></textarea>
                </div>

                <div class="form-grid">
                    <!-- Searchable Subject -->
                    <div class="mb-3">
                        <label class="form-label">Subject <span class="required">*</span></label>
                        <input type="hidden" name="subject_id" id="subject_id_input" value="<?php echo $test['subject_id']; ?>">
                        <div class="subject-search-wrapper">
                            <input type="text" id="subjectSearchBox" class="subject-search-input selected"
                                   value="<?php echo htmlspecialchars($test['subject_code'] . ' - ' . $test['subject_name']); ?>"
                                   autocomplete="off">
                            <button type="button" class="subject-clear-btn" id="subjectClearBtn" style="display:block;" title="Clear">
                                <i class="fas fa-times"></i>
                            </button>
                            <button type="button" class="subject-toggle-btn" id="subjectToggleBtn">
                                <i class="fas fa-chevron-down" id="subjectChevron"></i>
                            </button>
                            <div class="subject-dropdown" id="subjectDropdown">
                                <?php foreach ($subjects as $s): ?>
                                <div class="subject-option"
                                     data-id="<?php echo $s['subject_id']; ?>"
                                     data-label="<?php echo htmlspecialchars($s['subject_code'].' - '.$s['subject_name']); ?>">
                                    <span class="subject-code"><?php echo htmlspecialchars($s['subject_code']); ?></span>
                                    <?php echo htmlspecialchars($s['subject_name']); ?>
                                </div>
                                <?php endforeach; ?>
                                <div class="subject-no-results" id="subjectNoResults" style="display:none;">No subject found.</div>
                            </div>
                        </div>
                        <div class="form-text" id="subjectHint" style="color:var(--success);">✓ Subject selected.</div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label">Semester <span class="required">*</span></label>
                        <select name="semester" class="form-select" required>
                            <?php for($i=1;$i<=6;$i++): ?>
                            <option value="<?php echo $i; ?>" <?php echo $test['semester']==$i?'selected':''; ?>>Semester <?php echo $i; ?></option>
                            <?php endfor; ?>
                        </select>
                    </div>

                    <div class="mb-3">
                        <label class="form-label">Unit / Chapter</label>
                        <input type="text" name="unit" class="form-control"
                               value="<?php echo htmlspecialchars($test['unit'] ?? ''); ?>">
                    </div>
                </div>
            </div>

            <!-- Test Type -->
            <div class="form-card">
                <h3 class="section-title"><i class="fas fa-layer-group"></i> Test Type</h3>
                <div class="test-type-selector">
                    <div class="type-option">
                        <input type="radio" name="test_type" value="mcq" id="type_mcq" <?php echo $test['test_type']==='mcq'?'checked':''; ?>>
                        <label for="type_mcq" class="type-label">
                            <i class="fas fa-list-check type-icon"></i>
                            <span class="type-name">MCQ Only</span>
                        </label>
                    </div>
                    <div class="type-option">
                        <input type="radio" name="test_type" value="theory" id="type_theory" <?php echo $test['test_type']==='theory'?'checked':''; ?>>
                        <label for="type_theory" class="type-label">
                            <i class="fas fa-pen type-icon"></i>
                            <span class="type-name">Theory Only</span>
                        </label>
                    </div>
                    <div class="type-option">
                        <input type="radio" name="test_type" value="mixed" id="type_mixed" <?php echo $test['test_type']==='mixed'?'checked':''; ?>>
                        <label for="type_mixed" class="type-label">
                            <i class="fas fa-layer-group type-icon"></i>
                            <span class="type-name">Mixed</span>
                        </label>
                    </div>
                </div>
            </div>

            <!-- Marks -->
            <div class="form-card">
                <h3 class="section-title"><i class="fas fa-award"></i> Marks Configuration</h3>
                <div class="form-grid">
                    <div class="mb-3">
                        <label class="form-label">Total Marks <span class="required">*</span></label>
                        <input type="number" name="total_marks" class="form-control" min="1" required
                               value="<?php echo $test['total_marks']; ?>">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Passing Marks (Optional)</label>
                        <input type="number" name="passing_marks" class="form-control" min="0"
                               value="<?php echo $test['passing_marks'] ?? ''; ?>"
                               placeholder="Leave empty if not required">
                        <div class="form-text">Leave empty to hide Pass/Fail result from students</div>
                    </div>
                </div>
            </div>

            <!-- Schedule -->
            <div class="form-card">
                <h3 class="section-title"><i class="fas fa-calendar-alt"></i> Schedule & Timing</h3>
                <div class="form-grid" style="grid-template-columns:1fr 1fr;gap:1.5rem;">
                    <div class="mb-0">
                        <label class="form-label">Available From <span class="required">*</span></label>
                        <input type="datetime-local" name="available_from" class="form-control" required
                               value="<?php echo date('Y-m-d\TH:i', strtotime($test['available_from'])); ?>">
                    </div>
                    <div class="mb-0">
                        <label class="form-label">Available Till <span id="till_req" <?php echo $is_always_available?'style="display:none"':''; ?>>*</span></label>
                        <label class="always-available-toggle <?php echo $is_always_available?'active':''; ?>" id="alwaysAvailableToggle">
                            <input type="checkbox" name="always_available" id="alwaysAvailableCheck" value="1" <?php echo $is_always_available?'checked':''; ?>>
                            <div class="toggle-text">
                                <strong><i class="fas fa-infinity me-1"></i> Always Available</strong>
                                <small>No deadline — students can attempt anytime</small>
                            </div>
                        </label>
                        <div id="availableTillWrapper" <?php echo $is_always_available?'style="display:none"':''; ?>>
                            <input type="datetime-local" name="available_till" id="available_till_input" class="form-control"
                                   value="<?php echo $is_always_available ? '' : date('Y-m-d\TH:i', strtotime($test['available_till'])); ?>"
                                   <?php echo $is_always_available?'':'required'; ?>>
                        </div>
                    </div>
                </div>
                <div class="mt-3" style="max-width:300px;">
                    <label class="form-label">Time Limit (Minutes) <span class="required">*</span></label>
                    <input type="number" name="time_limit_minutes" class="form-control" min="1" required
                           value="<?php echo $test['time_limit_minutes']; ?>">
                    <div class="form-text">How long students have once they start</div>
                </div>
            </div>

            <!-- Settings -->
            <div class="form-card">
                <h3 class="section-title"><i class="fas fa-cog"></i> Additional Settings</h3>
                <div class="checkbox-group">
                    <label class="checkbox-item">
                        <input type="checkbox" name="show_correct_answers" value="1"
                               <?php echo $test['show_correct_answers']?'checked':''; ?>>
                        <div class="checkbox-label">
                            <div class="checkbox-title">Show Correct Answers</div>
                            <div class="checkbox-desc">Students see correct answers after submission</div>
                        </div>
                    </label>
                    <label class="checkbox-item">
                        <input type="checkbox" name="allow_cross_checking" value="1"
                               <?php echo $test['allow_cross_checking']?'checked':''; ?>>
                        <div class="checkbox-label">
                            <div class="checkbox-title">Enable Cross-Checking</div>
                            <div class="checkbox-desc">Theory answers verified by another teacher</div>
                        </div>
                    </label>
                </div>
            </div>

            <!-- Status -->
            <div class="form-card">
                <h3 class="section-title"><i class="fas fa-toggle-on"></i> Test Status</h3>
                <div class="status-selector">
                    <div class="status-option">
                        <input type="radio" name="status" value="draft" id="s_draft" <?php echo $test['status']==='draft'?'checked':''; ?>>
                        <label for="s_draft" class="status-label draft-lbl">
                            <i class="fas fa-file-alt d-block mb-2" style="font-size:1.4rem;"></i>
                            <strong>Draft</strong>
                            <div style="font-size:.82rem;margin-top:.3rem;opacity:.8;">Not visible to students</div>
                        </label>
                    </div>
                    <div class="status-option">
                        <input type="radio" name="status" value="active" id="s_active" <?php echo $test['status']==='active'?'checked':''; ?>>
                        <label for="s_active" class="status-label">
                            <i class="fas fa-check-circle d-block mb-2" style="font-size:1.4rem;"></i>
                            <strong>Active</strong>
                            <div style="font-size:.82rem;margin-top:.3rem;opacity:.8;">Students can see & attempt</div>
                        </label>
                    </div>
                </div>
            </div>

            <div class="submit-section">
                <a href="my_tests.php" class="btn-cancel"><i class="fas fa-times"></i> Cancel</a>
                <button type="submit" name="update_test" class="btn-save" id="submitDetailsBtn">
                    <i class="fas fa-save"></i> Save Changes
                </button>
            </div>
        </form>
    </div>

    <!-- ═══ TAB: QUESTIONS ═══ -->
    <div id="tab-questions" <?php echo $active_tab !== 'questions' ? 'style="display:none"' : ''; ?>>

        <!-- MCQ Questions -->
        <?php if ($test['test_type'] === 'mcq' || $test['test_type'] === 'mixed'): ?>
        <div class="form-card">
            <h3 class="section-title">
                <i class="fas fa-list-check"></i>
                MCQ Questions
                <span style="background:rgba(102,126,234,.1);padding:3px 12px;border-radius:10px;font-size:.8rem;">
                    <?php echo count($mcq_questions); ?> question(s)
                </span>
            </h3>

            <?php if (empty($mcq_questions)): ?>
                <p style="color:var(--text-secondary);text-align:center;padding:1.5rem;">No MCQ questions added yet.</p>
            <?php else: ?>
                <?php foreach ($mcq_questions as $i => $q): ?>
                <div class="question-item">
                    <div class="question-item-header">
                        <div style="display:flex;gap:.5rem;align-items:center;flex-wrap:wrap;">
                            <span class="question-num">Q<?php echo $i+1; ?></span>
                            <span class="question-marks-badge"><?php echo $q['marks']; ?> mark(s)</span>
                        </div>
                        <a href="?id=<?php echo $test_id; ?>&delete_mcq=<?php echo $q['question_id']; ?>&tab=questions"
                           class="btn-delete-q"
                           onclick="return confirm('Delete this question?')">
                            <i class="fas fa-trash"></i> Delete
                        </a>
                    </div>
                    <div class="question-text-display"><?php echo htmlspecialchars($q['question_text']); ?></div>
                    <div class="options-grid">
                        <?php foreach(['a','b','c','d'] as $opt): ?>
                        <div class="option-item <?php echo strtoupper($opt)===$q['correct_option']?'correct':''; ?>">
                            <strong><?php echo strtoupper($opt); ?>.</strong>
                            <?php echo htmlspecialchars($q['option_'.strtolower($opt)]); ?>
                            <?php if(strtoupper($opt)===$q['correct_option']): ?> ✓<?php endif; ?>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endforeach; ?>
            <?php endif; ?>

            <!-- Add MCQ Form -->
            <div class="add-q-form">
                <div class="add-q-title"><i class="fas fa-plus-circle me-2"></i>Add New MCQ Question</div>
                <form method="POST">
                    <div class="mb-3">
                        <label class="form-label">Question Text <span class="required">*</span></label>
                        <textarea name="question_text" class="form-control" rows="2" required placeholder="Enter your question..."></textarea>
                    </div>
                    <div class="form-grid" style="grid-template-columns:1fr 1fr;">
                        <div class="mb-2">
                            <label class="form-label">Option A <span class="required">*</span></label>
                            <input type="text" name="option_a" class="form-control" required placeholder="Option A">
                        </div>
                        <div class="mb-2">
                            <label class="form-label">Option B <span class="required">*</span></label>
                            <input type="text" name="option_b" class="form-control" required placeholder="Option B">
                        </div>
                        <div class="mb-2">
                            <label class="form-label">Option C <span class="required">*</span></label>
                            <input type="text" name="option_c" class="form-control" required placeholder="Option C">
                        </div>
                        <div class="mb-2">
                            <label class="form-label">Option D <span class="required">*</span></label>
                            <input type="text" name="option_d" class="form-control" required placeholder="Option D">
                        </div>
                    </div>
                    <div class="form-grid" style="grid-template-columns:1fr 1fr;margin-top:.5rem;">
                        <div>
                            <label class="form-label">Correct Option <span class="required">*</span></label>
                            <div class="correct-options">
                                <?php foreach(['A','B','C','D'] as $o): ?>
                                <div style="position:relative;">
                                    <input type="radio" name="correct_option" value="<?php echo $o; ?>"
                                           id="co_<?php echo $o; ?>" class="radio-opt" required>
                                    <label for="co_<?php echo $o; ?>" class="correct-opt-label"><?php echo $o; ?></label>
                                </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                        <div>
                            <label class="form-label">Marks <span class="required">*</span></label>
                            <input type="number" name="marks" class="form-control" min="0.5" step="0.5" value="1" required>
                        </div>
                    </div>
                    <div class="submit-section" style="margin-top:1rem;">
                        <button type="submit" name="add_mcq" class="btn-save">
                            <i class="fas fa-plus"></i> Add Question
                        </button>
                    </div>
                </form>
            </div>
        </div>
        <?php endif; ?>

        <!-- Theory Questions -->
        <?php if ($test['test_type'] === 'theory' || $test['test_type'] === 'mixed'): ?>
        <div class="form-card">
            <h3 class="section-title">
                <i class="fas fa-pen"></i>
                Theory Questions
                <span style="background:rgba(102,126,234,.1);padding:3px 12px;border-radius:10px;font-size:.8rem;">
                    <?php echo count($theory_questions); ?> question(s)
                </span>
            </h3>

            <?php if (empty($theory_questions)): ?>
                <p style="color:var(--text-secondary);text-align:center;padding:1.5rem;">No theory questions added yet.</p>
            <?php else: ?>
                <?php foreach ($theory_questions as $i => $q): ?>
                <div class="question-item">
                    <div class="question-item-header">
                        <div style="display:flex;gap:.5rem;align-items:center;flex-wrap:wrap;">
                            <span class="question-num">Q<?php echo $i+1; ?></span>
                            <span class="question-marks-badge"><?php echo $q['marks']; ?> mark(s)</span>
                        </div>
                        <a href="?id=<?php echo $test_id; ?>&delete_theory=<?php echo $q['question_id']; ?>&tab=questions"
                           class="btn-delete-q"
                           onclick="return confirm('Delete this question?')">
                            <i class="fas fa-trash"></i> Delete
                        </a>
                    </div>
                    <div class="question-text-display"><?php echo htmlspecialchars($q['question_text']); ?></div>
                </div>
                <?php endforeach; ?>
            <?php endif; ?>

            <!-- Add Theory Form -->
            <div class="add-q-form">
                <div class="add-q-title"><i class="fas fa-plus-circle me-2"></i>Add New Theory Question</div>
                <form method="POST">
                    <div class="mb-3">
                        <label class="form-label">Question Text <span class="required">*</span></label>
                        <textarea name="theory_question_text" class="form-control" rows="2" required placeholder="Enter theory question..."></textarea>
                    </div>
                    <div style="max-width:200px;">
                        <label class="form-label">Marks <span class="required">*</span></label>
                        <input type="number" name="theory_marks" class="form-control" min="1" step="0.5" value="5" required>
                    </div>
                    <div class="submit-section" style="margin-top:1rem;">
                        <button type="submit" name="add_theory" class="btn-save">
                            <i class="fas fa-plus"></i> Add Question
                        </button>
                    </div>
                </form>
            </div>
        </div>
        <?php endif; ?>
    </div>

</div><!-- end container -->

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
// ── Tab switching ──
function switchTab(tab) {
    document.getElementById('tab-details').style.display   = tab === 'details'   ? '' : 'none';
    document.getElementById('tab-questions').style.display = tab === 'questions' ? '' : 'none';
    document.querySelectorAll('.tab-btn').forEach((b, i) => {
        b.classList.toggle('active', (i === 0 && tab === 'details') || (i === 1 && tab === 'questions'));
    });
    history.replaceState(null, '', '?id=<?php echo $test_id; ?>&tab=' + tab);
}

// ── Always Available toggle ──
const alwaysCheck  = document.getElementById('alwaysAvailableCheck');
const tillWrapper  = document.getElementById('availableTillWrapper');
const tillInput    = document.getElementById('available_till_input');
const tillReq      = document.getElementById('till_req');
const toggleLabel  = document.getElementById('alwaysAvailableToggle');

alwaysCheck.addEventListener('change', () => {
    if (alwaysCheck.checked) {
        tillWrapper.style.display = 'none';
        tillInput.removeAttribute('required');
        tillReq.style.display = 'none';
        toggleLabel.classList.add('active');
    } else {
        tillWrapper.style.display = '';
        tillInput.setAttribute('required', 'required');
        tillReq.style.display = '';
        toggleLabel.classList.remove('active');
    }
});

// ── Searchable Subject Dropdown ──
const searchBox   = document.getElementById('subjectSearchBox');
const dropdown    = document.getElementById('subjectDropdown');
const hiddenInput = document.getElementById('subject_id_input');
const clearBtn    = document.getElementById('subjectClearBtn');
const toggleBtn   = document.getElementById('subjectToggleBtn');
const chevron     = document.getElementById('subjectChevron');
const noResults   = document.getElementById('subjectNoResults');
const allOptions  = Array.from(document.querySelectorAll('.subject-option'));
const hint        = document.getElementById('subjectHint');

let isSelected = (hiddenInput.value !== '');
let dropdownOpen = false;

function openDropdown() {
    dropdown.classList.add('open');
    chevron.classList.replace('fa-chevron-down','fa-chevron-up');
    dropdownOpen = true;
}
function closeDropdown() {
    dropdown.classList.remove('open');
    chevron.classList.replace('fa-chevron-up','fa-chevron-down');
    dropdownOpen = false;
}
function filterOptions(q) {
    q = q.toLowerCase().trim();
    let any = false;
    allOptions.forEach(o => {
        const show = !q || o.getAttribute('data-label').toLowerCase().includes(q);
        o.style.display = show ? '' : 'none';
        if (show) any = true;
    });
    noResults.style.display = any ? 'none' : 'block';
}
function selectSubject(id, label) {
    hiddenInput.value = id;
    searchBox.value   = label;
    isSelected = true;
    searchBox.classList.add('selected');
    clearBtn.style.display = 'block';
    hint.textContent = '✓ Subject selected.';
    hint.style.color = 'var(--success)';
    closeDropdown();
    filterOptions('');
}
function clearSelection() {
    hiddenInput.value = '';
    searchBox.value   = '';
    isSelected = false;
    searchBox.classList.remove('selected');
    clearBtn.style.display = 'none';
    hint.textContent = 'Type to search, then click a subject to select.';
    hint.style.color = '';
    filterOptions('');
}

searchBox.addEventListener('input', () => {
    if (isSelected) clearSelection();
    filterOptions(searchBox.value);
    openDropdown();
});
searchBox.addEventListener('focus', () => {
    filterOptions(searchBox.value);
    openDropdown();
});
toggleBtn.addEventListener('click', e => {
    e.stopPropagation();
    dropdownOpen ? closeDropdown() : (filterOptions(searchBox.value), openDropdown(), searchBox.focus());
});
clearBtn.addEventListener('click', e => {
    e.stopPropagation();
    clearSelection();
    searchBox.focus();
});
allOptions.forEach(o => {
    o.addEventListener('mousedown', e => {
        e.preventDefault();
        selectSubject(o.getAttribute('data-id'), o.getAttribute('data-label'));
    });
});
document.addEventListener('click', e => {
    if (!e.target.closest('.subject-search-wrapper')) closeDropdown();
});

// Validate on submit
document.getElementById('editTestForm').addEventListener('submit', e => {
    if (!hiddenInput.value) {
        e.preventDefault();
        searchBox.style.borderColor = 'var(--danger)';
        searchBox.focus();
        hint.textContent = '⚠ Please select a subject from the list.';
        hint.style.color = 'var(--danger)';
        openDropdown();
    }
});
</script>
</body>
</html>