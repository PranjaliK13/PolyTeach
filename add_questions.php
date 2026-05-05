<?php
ini_set('display_errors', 1);
error_reporting(E_ALL);
session_start();

if (!isset($_SESSION['teacher_id'])) {
    header("Location: teacher_login.php");
    exit;
}

$teacher_id = (int)$_SESSION['teacher_id'];
include "../config.php";

$test_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if (!$test_id) {
    header("Location: my_tests.php");
    exit;
}

// Verify test belongs to teacher and fetch details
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

// ── Handle: Add MCQ question ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_mcq'])) {
    $question_text = trim($_POST['question_text'] ?? '');
    $option_a = trim($_POST['option_a'] ?? '');
    $option_b = trim($_POST['option_b'] ?? '');
    $option_c = trim($_POST['option_c'] ?? '');
    $option_d = trim($_POST['option_d'] ?? '');
    $correct_option = strtoupper(trim($_POST['correct_option'] ?? ''));
    $marks = (float)($_POST['marks'] ?? 0);

    if ($question_text && $option_a && $option_b && $option_c && $option_d && in_array($correct_option, ['A', 'B', 'C', 'D'], true) && $marks > 0) {
        $ins = $conn->prepare("INSERT INTO test_mcq_questions (test_id, question_text, option_a, option_b, option_c, option_d, correct_option, marks) VALUES (?,?,?,?,?,?,?,?)");
        $ins->bind_param("issssssd", $test_id, $question_text, $option_a, $option_b, $option_c, $option_d, $correct_option, $marks);
        $ins->execute();
        $_SESSION['success_message'] = "MCQ question added!";
        header("Location: add_questions.php?id=$test_id");
        exit;
    } else {
        $error_message = "Please fill all MCQ fields (including correct option and marks).";
    }
}

// ── Handle: Delete MCQ question ──
if (isset($_GET['delete_mcq'])) {
    $q_id = (int)$_GET['delete_mcq'];
    $del = $conn->prepare("DELETE FROM test_mcq_questions WHERE question_id=? AND test_id=?");
    $del->bind_param("ii", $q_id, $test_id);
    $del->execute();
    $_SESSION['success_message'] = "MCQ question deleted.";
    header("Location: add_questions.php?id=$test_id");
    exit;
}

// ── Handle: Add Theory question ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_theory'])) {
    $question_text = trim($_POST['theory_question_text'] ?? '');
    $marks = (float)($_POST['theory_marks'] ?? 0);

    if ($question_text && $marks > 0) {
        $ins = $conn->prepare("INSERT INTO test_theory_questions (test_id, question_text, marks) VALUES (?,?,?)");
        $ins->bind_param("isd", $test_id, $question_text, $marks);
        $ins->execute();
        $_SESSION['success_message'] = "Theory question added!";
        header("Location: add_questions.php?id=$test_id");
        exit;
    } else {
        $error_message = "Please fill the theory question and marks.";
    }
}

// ── Handle: Delete Theory question ──
if (isset($_GET['delete_theory'])) {
    $q_id = (int)$_GET['delete_theory'];
    $del = $conn->prepare("DELETE FROM test_theory_questions WHERE question_id=? AND test_id=?");
    $del->bind_param("ii", $q_id, $test_id);
    $del->execute();
    $_SESSION['success_message'] = "Theory question deleted.";
    header("Location: add_questions.php?id=$test_id");
    exit;
}

// Get questions
$mcq_questions_stmt = $conn->prepare("SELECT * FROM test_mcq_questions WHERE test_id=? ORDER BY question_id");
$mcq_questions_stmt->bind_param("i", $test_id);
$mcq_questions_stmt->execute();
$mcq_questions = $mcq_questions_stmt->get_result()->fetch_all(MYSQLI_ASSOC);

$theory_questions_stmt = $conn->prepare("SELECT * FROM test_theory_questions WHERE test_id=? ORDER BY question_id");
$theory_questions_stmt->bind_param("i", $test_id);
$theory_questions_stmt->execute();
$theory_questions = $theory_questions_stmt->get_result()->fetch_all(MYSQLI_ASSOC);

$success_message = $_SESSION['success_message'] ?? null;
unset($_SESSION['success_message']);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Add Questions | PolyTeach</title>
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
            --text-primary: #1e293b;
            --text-secondary: #64748b;
            --card-bg: rgba(255,255,255,0.95);
            --shadow: 0 20px 25px -5px rgba(0,0,0,0.1);
        }
        * { font-family:'Inter',sans-serif; margin:0; padding:0; box-sizing:border-box; }
        body { background:linear-gradient(135deg,#f8fafc 0%,#e2e8f0 100%); color:var(--text-primary); min-height:100vh; }

        /* Full-width header bar with centered content */
        .page-header-wrap {
            width: 100%;
            background: var(--primary-gradient);
            color: white;
            box-shadow: var(--shadow);
            position: relative;
            overflow: hidden;
            margin-bottom: 1.5rem;
        }
        .page-header-wrap::before {
            content:'';
            position:absolute; top:0; left:0; right:0; height:4px;
            background:linear-gradient(90deg,transparent,rgba(255,255,255,.5),transparent);
            animation:shimmer 3s infinite;
        }
        @keyframes shimmer { 0%{transform:translateX(-100%)} 100%{transform:translateX(100%)} }

        .container-page {
            max-width: 1240px;
            margin: 0 auto;
            padding: 0 1rem 3rem;
        }

        .page-header {
            padding: 2rem 0;
        }
        .page-header-inner {
            max-width: 1240px;
            margin: 0 auto;
            padding: 0 1rem;
        }

        .nav-btn {
            background:rgba(255,255,255,.2); backdrop-filter:blur(10px);
            border:1px solid rgba(255,255,255,.3); color:white;
            padding:10px 22px; border-radius:50px; text-decoration:none;
            font-weight:500; transition:all .3s; display:inline-flex; align-items:center; gap:8px; margin:.2rem;
        }
        .nav-btn:hover { background:rgba(255,255,255,.9); color:var(--primary-solid); transform:translateY(-2px); }

        .form-card {
            background: var(--card-bg);
            border-radius: 24px;
            padding: 1.75rem;
            box-shadow: var(--shadow);
            margin-bottom: 1.5rem;
        }
        .section-title {
            font-size: 1.25rem;
            font-weight: 700;
            color: var(--text-primary);
            margin-bottom: 1.25rem;
            display: flex;
            align-items: center;
            gap: 0.75rem;
            padding-bottom: 0.75rem;
            border-bottom: 2px solid rgba(102, 126, 234, 0.2);
        }
        .section-title i { color: var(--primary-solid); }

        .alert {
            padding: 1rem 1.25rem;
            border-radius: 12px;
            margin-bottom: 1.25rem;
            display: flex;
            align-items: center;
            gap: .75rem;
        }
        .alert-danger { background: rgba(239, 68, 68, 0.1); border-left: 4px solid var(--danger); color: var(--danger); }
        .alert-success { background: rgba(16, 185, 129, 0.1); border-left: 4px solid var(--success); color: #065f46; }

        .meta-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
            gap: 12px;
            margin-top: 1rem;
        }
        .meta-pill {
            background: rgba(255,255,255,0.16);
            border: 1px solid rgba(255,255,255,0.25);
            border-radius: 16px;
            padding: 12px 14px;
            backdrop-filter: blur(10px);
        }
        .meta-pill .k { font-size: .78rem; opacity: .85; }
        .meta-pill .v { font-weight: 700; margin-top: 2px; }

        .question-item {
            border: 2px solid rgba(229,231,235,1);
            border-radius: 16px;
            padding: 1rem 1rem;
            margin-bottom: .85rem;
            transition: all .2s ease;
            background: white;
        }
        .question-item:hover { border-color: var(--primary-solid); transform: translateY(-1px); }
        .question-item-header {
            display:flex;
            justify-content:space-between;
            align-items:center;
            gap: 12px;
            margin-bottom: .6rem;
            flex-wrap: wrap;
        }
        .question-num {
            background: rgba(102,126,234,.12);
            color: var(--primary-solid);
            font-weight: 800;
            padding: 4px 10px;
            border-radius: 999px;
            font-size: .85rem;
        }
        .question-marks-badge {
            background: rgba(16,185,129,.12);
            color: #065f46;
            font-weight: 700;
            padding: 4px 10px;
            border-radius: 999px;
            font-size: .85rem;
        }
        .btn-delete-q {
            background: rgba(239,68,68,.10);
            color: var(--danger);
            border: 1px solid rgba(239,68,68,.25);
            padding: 7px 12px;
            border-radius: 12px;
            text-decoration: none;
            font-weight: 700;
            font-size: .85rem;
            display:inline-flex;
            align-items:center;
            gap: 8px;
            transition: all .2s ease;
        }
        .btn-delete-q:hover { background: rgba(239,68,68,.18); color: var(--danger); }

        .question-text-display { font-size: 1rem; font-weight: 600; line-height: 1.6; color: var(--text-primary); margin-bottom: .75rem; }

        .options-grid {
            display:grid;
            grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
            gap: 10px;
        }
        .option-item {
            border: 1px solid rgba(229,231,235,1);
            border-radius: 12px;
            padding: 10px 12px;
            background: rgba(248,250,252,1);
        }
        .option-item.correct {
            border-color: rgba(16,185,129,.55);
            background: rgba(16,185,129,.08);
        }

        .add-q-form {
            margin-top: 1.25rem;
            border-top: 2px dashed rgba(102,126,234,.25);
            padding-top: 1.25rem;
        }
        .add-q-title { font-weight: 800; margin-bottom: .75rem; color: var(--text-primary); }
        .form-label { font-weight: 700; color: var(--text-primary); }
        .required { color: var(--danger); }
        .form-control, .form-select {
            padding: 12px 14px;
            border: 2px solid #e5e7eb;
            border-radius: 12px;
            font-size: 0.95rem;
            transition: all 0.2s ease;
            background: white;
        }
        .form-control:focus, .form-select:focus {
            border-color: var(--primary-solid);
            box-shadow: 0 0 0 4px rgba(102, 126, 234, 0.1);
            outline: none;
        }
        .form-grid { display:grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 1rem; }

        .correct-options { display:flex; gap: 10px; flex-wrap: wrap; }
        .radio-opt { position:absolute; opacity:0; }
        .correct-opt-label {
            display:inline-flex; align-items:center; justify-content:center;
            min-width: 44px;
            padding: 10px 14px;
            border-radius: 12px;
            border: 2px solid #e5e7eb;
            background: white;
            font-weight: 800;
            cursor: pointer;
            transition: all .2s ease;
        }
        .radio-opt:checked + .correct-opt-label {
            border-color: var(--success);
            background: rgba(16,185,129,.10);
            color: #065f46;
        }

        .actions-row {
            display:flex;
            gap: 10px;
            flex-wrap: wrap;
            justify-content: flex-end;
            margin-top: 1.25rem;
        }
        .btn-primaryish {
            background: var(--primary-gradient);
            color: white;
            border: none;
            padding: 12px 18px;
            border-radius: 12px;
            font-weight: 800;
            text-decoration:none;
            display:inline-flex;
            align-items:center;
            gap: 10px;
            transition: all .2s ease;
        }
        .btn-primaryish:hover { transform: translateY(-1px); color: white; box-shadow: 0 10px 24px rgba(102,126,234,.25); }
        .btn-secondaryish {
            background: #e5e7eb;
            color: var(--text-primary);
            border: none;
            padding: 12px 18px;
            border-radius: 12px;
            font-weight: 800;
            text-decoration:none;
            display:inline-flex;
            align-items:center;
            gap: 10px;
            transition: all .2s ease;
        }
        .btn-secondaryish:hover { background: #d1d5db; color: var(--text-primary); }

        .btn-save {
            background: var(--primary-gradient);
            color: white;
            border: none;
            padding: 12px 18px;
            border-radius: 12px;
            font-weight: 800;
            cursor: pointer;
            display:inline-flex;
            align-items:center;
            gap: 10px;
            transition: all .2s ease;
        }
        .btn-save:hover { transform: translateY(-1px); box-shadow: 0 10px 24px rgba(102,126,234,.25); }

        @media (max-width: 768px) {
            .page-header { padding: 1.25rem 0; }
            .form-card { padding: 1.25rem; border-radius: 20px; }
            .actions-row { justify-content: stretch; }
            .btn-primaryish, .btn-secondaryish { width: 100%; justify-content: center; }
        }
    </style>
</head>
<body>
    <div class="page-header-wrap">
        <div class="page-header">
            <div class="page-header-inner">
                <div class="d-flex justify-content-between align-items-start flex-wrap gap-3">
                <div style="min-width: 260px;">
                    <h1 class="h4 mb-1 fw-bold">
                        <i class="fas fa-question-circle me-2"></i>
                        Add Questions
                    </h1>
                    <div class="opacity-90">Build your test by adding MCQ / theory questions</div>
                </div>
                <div class="d-flex flex-wrap justify-content-end">
                    <a href="teacher_dashboard.php" class="nav-btn"><i class="fas fa-home"></i> Dashboard</a>
                    <a href="my_tests.php" class="nav-btn"><i class="fas fa-arrow-left"></i> My Tests</a>
                </div>
            </div>

            <div class="meta-grid">
                <div class="meta-pill">
                    <div class="k">Test Title</div>
                    <div class="v"><?php echo htmlspecialchars($test['title']); ?></div>
                </div>
                <div class="meta-pill">
                    <div class="k">Subject</div>
                    <div class="v"><?php echo htmlspecialchars(($test['subject_code'] ?? '') . ' - ' . ($test['subject_name'] ?? '')); ?></div>
                </div>
                <div class="meta-pill">
                    <div class="k">Type</div>
                    <div class="v"><?php echo strtoupper(htmlspecialchars($test['test_type'])); ?></div>
                </div>
                <div class="meta-pill">
                    <div class="k">Questions Added</div>
                    <div class="v"><?php echo count($mcq_questions) + count($theory_questions); ?></div>
                </div>
            </div>
            </div>
        </div>
    </div>

    <div class="container-page">

        <?php if (!empty($error_message)): ?>
            <div class="alert alert-danger">
                <i class="fas fa-exclamation-circle"></i>
                <span><?php echo htmlspecialchars($error_message); ?></span>
            </div>
        <?php endif; ?>

        <?php if (!empty($success_message)): ?>
            <div class="alert alert-success">
                <i class="fas fa-check-circle"></i>
                <span><?php echo htmlspecialchars($success_message); ?></span>
            </div>
        <?php endif; ?>

        <?php if ($test['test_type'] === 'mcq' || $test['test_type'] === 'mixed'): ?>
        <div class="form-card">
            <h3 class="section-title">
                <i class="fas fa-list-check"></i>
                MCQ Questions
                <span class="ms-auto" style="background:rgba(102,126,234,.1);padding:3px 12px;border-radius:10px;font-size:.85rem;font-weight:800;">
                    <?php echo count($mcq_questions); ?> question(s)
                </span>
            </h3>

            <?php if (empty($mcq_questions)): ?>
                <p style="color:var(--text-secondary);text-align:center;padding:1.25rem 0;">No MCQ questions added yet.</p>
            <?php else: ?>
                <?php foreach ($mcq_questions as $i => $q): ?>
                <div class="question-item">
                    <div class="question-item-header">
                        <div style="display:flex;gap:.5rem;align-items:center;flex-wrap:wrap;">
                            <span class="question-num">Q<?php echo $i + 1; ?></span>
                            <span class="question-marks-badge"><?php echo htmlspecialchars((string)$q['marks']); ?> mark(s)</span>
                        </div>
                        <a class="btn-delete-q"
                           href="add_questions.php?id=<?php echo $test_id; ?>&delete_mcq=<?php echo (int)$q['question_id']; ?>"
                           onclick="return confirm('Delete this MCQ question?')">
                            <i class="fas fa-trash"></i> Delete
                        </a>
                    </div>
                    <div class="question-text-display"><?php echo nl2br(htmlspecialchars($q['question_text'])); ?></div>
                    <div class="options-grid">
                        <?php foreach (['a','b','c','d'] as $opt): ?>
                        <?php $label = strtoupper($opt); ?>
                        <div class="option-item <?php echo ($label === ($q['correct_option'] ?? '')) ? 'correct' : ''; ?>">
                            <strong><?php echo $label; ?>.</strong>
                            <?php echo htmlspecialchars($q['option_' . $opt] ?? ''); ?>
                            <?php if ($label === ($q['correct_option'] ?? '')): ?> ✓<?php endif; ?>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endforeach; ?>
            <?php endif; ?>

            <div class="add-q-form">
                <div class="add-q-title"><i class="fas fa-plus-circle me-2"></i>Add New MCQ Question</div>
                <form method="POST">
                    <div class="mb-3">
                        <label class="form-label">Question Text <span class="required">*</span></label>
                        <textarea name="question_text" class="form-control" rows="2" required placeholder="Enter your question..."></textarea>
                    </div>
                    <div class="form-grid" style="grid-template-columns:1fr 1fr;">
                        <div>
                            <label class="form-label">Option A <span class="required">*</span></label>
                            <input type="text" name="option_a" class="form-control" required placeholder="Option A">
                        </div>
                        <div>
                            <label class="form-label">Option B <span class="required">*</span></label>
                            <input type="text" name="option_b" class="form-control" required placeholder="Option B">
                        </div>
                        <div>
                            <label class="form-label">Option C <span class="required">*</span></label>
                            <input type="text" name="option_c" class="form-control" required placeholder="Option C">
                        </div>
                        <div>
                            <label class="form-label">Option D <span class="required">*</span></label>
                            <input type="text" name="option_d" class="form-control" required placeholder="Option D">
                        </div>
                    </div>

                    <div class="form-grid" style="grid-template-columns:1fr 1fr;margin-top:.75rem;">
                        <div>
                            <label class="form-label">Correct Option <span class="required">*</span></label>
                            <div class="correct-options">
                                <?php foreach (['A','B','C','D'] as $o): ?>
                                    <div style="position:relative;">
                                        <input type="radio" name="correct_option" value="<?php echo $o; ?>" id="co_<?php echo $o; ?>" class="radio-opt" required>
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

                    <div class="actions-row">
                        <button type="submit" name="add_mcq" class="btn-save">
                            <i class="fas fa-plus"></i> Add MCQ
                        </button>
                    </div>
                </form>
            </div>
        </div>
        <?php endif; ?>

        <?php if ($test['test_type'] === 'theory' || $test['test_type'] === 'mixed'): ?>
        <div class="form-card">
            <h3 class="section-title">
                <i class="fas fa-pen"></i>
                Theory Questions
                <span class="ms-auto" style="background:rgba(102,126,234,.1);padding:3px 12px;border-radius:10px;font-size:.85rem;font-weight:800;">
                    <?php echo count($theory_questions); ?> question(s)
                </span>
            </h3>

            <?php if (empty($theory_questions)): ?>
                <p style="color:var(--text-secondary);text-align:center;padding:1.25rem 0;">No theory questions added yet.</p>
            <?php else: ?>
                <?php foreach ($theory_questions as $i => $q): ?>
                <div class="question-item">
                    <div class="question-item-header">
                        <div style="display:flex;gap:.5rem;align-items:center;flex-wrap:wrap;">
                            <span class="question-num">Q<?php echo $i + 1; ?></span>
                            <span class="question-marks-badge"><?php echo htmlspecialchars((string)$q['marks']); ?> mark(s)</span>
                        </div>
                        <a class="btn-delete-q"
                           href="add_questions.php?id=<?php echo $test_id; ?>&delete_theory=<?php echo (int)$q['question_id']; ?>"
                           onclick="return confirm('Delete this theory question?')">
                            <i class="fas fa-trash"></i> Delete
                        </a>
                    </div>
                    <div class="question-text-display"><?php echo nl2br(htmlspecialchars($q['question_text'])); ?></div>
                </div>
                <?php endforeach; ?>
            <?php endif; ?>

            <div class="add-q-form">
                <div class="add-q-title"><i class="fas fa-plus-circle me-2"></i>Add New Theory Question</div>
                <form method="POST">
                    <div class="mb-3">
                        <label class="form-label">Question Text <span class="required">*</span></label>
                        <textarea name="theory_question_text" class="form-control" rows="2" required placeholder="Enter theory question..."></textarea>
                    </div>
                    <div style="max-width:220px;">
                        <label class="form-label">Marks <span class="required">*</span></label>
                        <input type="number" name="theory_marks" class="form-control" min="0.5" step="0.5" value="5" required>
                    </div>
                    <div class="actions-row">
                        <button type="submit" name="add_theory" class="btn-save">
                            <i class="fas fa-plus"></i> Add Theory
                        </button>
                    </div>
                </form>
            </div>
        </div>
        <?php endif; ?>

        <div class="form-card">
            <h3 class="section-title">
                <i class="fas fa-flag-checkered"></i>
                Finish
            </h3>
            <div style="color:var(--text-secondary);line-height:1.6;">
                You can always edit questions later from <strong>My Tests</strong> → <strong>Edit Questions</strong>.
            </div>
            <div class="actions-row">
                <a class="btn-secondaryish" href="edit_test.php?id=<?php echo $test_id; ?>&tab=questions">
                    <i class="fas fa-pen-to-square"></i> Open Full Editor
                </a>
                <a class="btn-primaryish" href="my_tests.php">
                    <i class="fas fa-check"></i> Done
                </a>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>

