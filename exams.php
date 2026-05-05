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

// Get student's info
$student_query = "SELECT semester, branch FROM students WHERE student_id = ?";
$stmt = $conn->prepare($student_query);
$stmt->bind_param("i", $student_id);
$stmt->execute();
$student_info = $stmt->get_result()->fetch_assoc();
$student_semester = $student_info['semester'];
$student_branch = $student_info['branch'];

// Get student's branch_id from branch name
$branch_id_query = "SELECT branch_id FROM branches WHERE branch_name = ?";
$stmt = $conn->prepare($branch_id_query);
$stmt->bind_param("s", $student_branch);
$stmt->execute();
$branch_id_result = $stmt->get_result()->fetch_assoc();
$student_branch_id = $branch_id_result ? $branch_id_result['branch_id'] : 0;

// Get filters from URL
// DEFAULT: student's own branch and semester (can be overridden via URL params)
$filter_semester = isset($_GET['semester']) ? (int)$_GET['semester'] : $student_semester;
$filter_branch   = isset($_GET['branch'])   ? (int)$_GET['branch']   : $student_branch_id;
$filter_subject  = isset($_GET['subject'])  ? (int)$_GET['subject']  : 0;
$filter_type     = isset($_GET['type'])     ? $_GET['type']          : 'all';
$search_query    = isset($_GET['search'])   ? trim($_GET['search'])  : '';

// Fetch available tests
$sql = "
SELECT 
    t.*,
    sm.subject_name,
    sm.subject_code,
    teach.full_name AS teacher_name,
    COALESCE(MAX(b.branch_name), 'Multiple Branches') AS branch_name,
    COALESCE(ta.attempt_id, 0) AS has_attempted,
    ta.attempt_status,
    ta.total_marks_obtained,
    ta.percentage,
    ta.submitted_at,
    ta.pass_status,
    CASE 
        WHEN NOW() < t.available_from THEN 'upcoming'
        WHEN NOW() > t.available_till THEN 'expired'
        WHEN ta.attempt_id IS NOT NULL THEN 'attempted'
        ELSE 'available'
    END AS test_status_display,
    (SELECT COUNT(*) FROM test_mcq_questions WHERE test_id = t.test_id) AS mcq_count,
    (SELECT COUNT(*) FROM test_theory_questions WHERE test_id = t.test_id) AS theory_count
FROM tests t
JOIN subjects_master sm ON t.subject_id = sm.subject_id
JOIN teachers teach ON t.teacher_id = teach.teacher_id
LEFT JOIN branch_subjects bs ON sm.subject_id = bs.subject_id AND bs.semester = t.semester
LEFT JOIN branches b ON bs.branch_id = b.branch_id
LEFT JOIN test_attempts ta ON t.test_id = ta.test_id AND ta.student_id = ?
WHERE t.status = 'active'
";

$params = [$student_id];
$types = "i";

// Apply semester filter
if ($filter_semester > 0) {
    $sql .= " AND t.semester = ?";
    $params[] = $filter_semester;
    $types .= "i";
}

// Apply branch filter
if ($filter_branch > 0) {
    $sql .= " AND bs.branch_id = ?";
    $params[] = $filter_branch;
    $types .= "i";
}

// Apply subject filter
if ($filter_subject > 0) {
    $sql .= " AND t.subject_id = ?";
    $params[] = $filter_subject;
    $types .= "i";
}

// Apply type filter
if ($filter_type !== 'all') {
    $sql .= " AND t.test_type = ?";
    $params[] = $filter_type;
    $types .= "s";
}

// Apply search
if (!empty($search_query)) {
    $sql .= " AND (t.title LIKE ? OR sm.subject_name LIKE ?)";
    $like_param = "%$search_query%";
    $params[] = $like_param;
    $params[] = $like_param;
    $types .= "ss";
}

$sql .= " GROUP BY t.test_id, sm.subject_name, sm.subject_code, teach.full_name, 
          ta.attempt_id, ta.attempt_status, ta.total_marks_obtained, ta.percentage, 
          ta.submitted_at, ta.pass_status
          ORDER BY 
    CASE 
        WHEN NOW() BETWEEN t.available_from AND t.available_till AND ta.attempt_id IS NULL THEN 1
        WHEN NOW() < t.available_from THEN 2
        WHEN ta.attempt_id IS NOT NULL THEN 3
        ELSE 4
    END,
    t.available_till ASC";

$stmt = $conn->prepare($sql);
$stmt->bind_param($types, ...$params);
$stmt->execute();
$result = $stmt->get_result();
$tests = [];
while ($row = $result->fetch_assoc()) {
    $tests[] = $row;
}

// Get all branches for filter
$branches_sql = "SELECT branch_id, branch_name FROM branches ORDER BY branch_name";
$branches = $conn->query($branches_sql)->fetch_all(MYSQLI_ASSOC);

// Get all subjects for filter
$subjects_sql = "SELECT subject_id, subject_name, subject_code FROM subjects_master ORDER BY subject_name";
$subjects = $conn->query($subjects_sql)->fetch_all(MYSQLI_ASSOC);

// Count tests by status
$status_counts = [
    'available' => 0,
    'attempted' => 0,
    'upcoming'  => 0,
    'expired'   => 0
];
foreach ($tests as $test) {
    if (isset($status_counts[$test['test_status_display']])) {
        $status_counts[$test['test_status_display']]++;
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Exams & Tests | PolyTeach</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    
    <style>
        :root {
            --primary-gradient: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            --primary-solid: #667eea;
            --secondary: #764ba2;
            --accent: #f093fb;
            --bg-primary: #f8fafc;
            --card-bg: rgba(255, 255, 255, 0.95);
            --text-primary: #1e293b;
            --text-secondary: #64748b;
            --success: #10b981;
            --danger: #ef4444;
            --warning: #f59e0b;
            --info: #3b82f6;
            --shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.1), 0 10px 10px -5px rgba(0, 0, 0, 0.04);
        }
        
        * { font-family: 'Inter', sans-serif; margin: 0; padding: 0; box-sizing: border-box; }
        
        body { 
            background: linear-gradient(135deg, var(--bg-primary) 0%, #e2e8f0 100%);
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
        }
        
        .back-btn:hover {
            background: rgba(255,255,255,0.9);
            color: var(--primary-solid);
            transform: translateY(-2px);
        }
        
        .filter-section {
            background: var(--card-bg);
            backdrop-filter: blur(20px);
            border-radius: 20px;
            padding: 1.5rem;
            margin-bottom: 2rem;
            box-shadow: var(--shadow);
        }
        
        .filter-pills {
            display: flex;
            gap: 0.75rem;
            flex-wrap: wrap;
            margin-bottom: 1.5rem;
        }
        
        .filter-pill {
            padding: 10px 20px;
            border-radius: 50px;
            border: 2px solid transparent;
            background: rgba(102, 126, 234, 0.1);
            color: var(--text-primary);
            text-decoration: none;
            font-weight: 500;
            font-size: 0.9rem;
            transition: all 0.3s ease;
            display: inline-flex;
            align-items: center;
            gap: 8px;
        }
        
        .filter-pill:hover, .filter-pill.active {
            background: var(--primary-solid);
            color: white;
            transform: translateY(-2px);
        }
        
        .filter-pill .badge {
            background: rgba(255,255,255,0.3);
            padding: 2px 8px;
            border-radius: 12px;
            font-size: 0.75rem;
        }
        
        .filters-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 1rem;
            margin-bottom: 1rem;
        }
        
        .search-box {
            position: relative;
            grid-column: 1 / -1;
        }
        
        .search-input {
            width: 100%;
            padding: 14px 20px 14px 50px;
            border: 2px solid transparent;
            border-radius: 50px;
            font-size: 0.95rem;
            background: rgba(255,255,255,0.8);
            transition: all 0.3s ease;
        }
        
        .search-input:focus {
            outline: none;
            border-color: var(--primary-solid);
            box-shadow: 0 0 0 4px rgba(102, 126, 234, 0.1);
            background: white;
        }
        
        .search-icon {
            position: absolute;
            left: 18px;
            top: 50%;
            transform: translateY(-50%);
            color: var(--text-secondary);
        }
        
        .filter-select {
            padding: 14px 20px;
            border: 2px solid transparent;
            border-radius: 50px;
            font-size: 0.95rem;
            background: rgba(255,255,255,0.8);
            width: 100%;
            cursor: pointer;
            transition: all 0.3s ease;
        }
        
        .filter-select:focus {
            outline: none;
            border-color: var(--primary-solid);
        }
        
        .tests-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(360px, 1fr));
            gap: 1.5rem;
        }
        
        .test-card {
            background: var(--card-bg);
            border-radius: 20px;
            padding: 1.5rem;
            box-shadow: var(--shadow);
            transition: all 0.4s ease;
            position: relative;
            overflow: hidden;
        }
        
        .test-card::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            height: 4px;
            background: var(--primary-gradient);
            transform: scaleX(0);
            transition: transform 0.3s ease;
        }
        
        .test-card:hover {
            transform: translateY(-8px);
            box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.25);
        }
        
        .test-card:hover::before {
            transform: scaleX(1);
        }
        
        .test-status-badge {
            position: absolute;
            top: 1rem;
            right: 1rem;
            padding: 6px 14px;
            border-radius: 20px;
            font-size: 0.75rem;
            font-weight: 600;
            text-transform: uppercase;
        }
        
        .status-available {
            background: linear-gradient(135deg, #10b981, #059669);
            color: white;
            animation: pulse-available 2s infinite;
        }
        
        @keyframes pulse-available {
            0%, 100% { box-shadow: 0 0 0 0 rgba(16, 185, 129, 0.4); }
            50% { box-shadow: 0 0 0 8px rgba(16, 185, 129, 0); }
        }
        
        .status-attempted {
            background: linear-gradient(135deg, #3b82f6, #2563eb);
            color: white;
        }
        
        .status-upcoming {
            background: linear-gradient(135deg, #f59e0b, #d97706);
            color: white;
        }
        
        .status-expired {
            background: linear-gradient(135deg, #6b7280, #4b5563);
            color: white;
        }
        
        .test-header {
            margin-bottom: 1rem;
            padding-right: 90px;
        }
        
        .test-type-icon {
            display: inline-block;
            padding: 8px 12px;
            border-radius: 12px;
            font-size: 0.8rem;
            font-weight: 600;
            margin-bottom: 0.75rem;
        }
        
        .type-mcq {
            background: rgba(59, 130, 246, 0.1);
            color: #3b82f6;
        }
        
        .type-theory {
            background: rgba(139, 92, 246, 0.1);
            color: #8b5cf6;
        }
        
        .type-mixed {
            background: rgba(236, 72, 153, 0.1);
            color: #ec4899;
        }
        
        .test-title {
            font-size: 1.15rem;
            font-weight: 700;
            color: var(--text-primary);
            margin-bottom: 0.5rem;
            line-height: 1.4;
        }
        
        .test-subject {
            font-size: 0.9rem;
            color: var(--text-secondary);
            font-weight: 500;
        }
        
        .test-meta {
            display: grid;
            grid-template-columns: repeat(2, 1fr);
            gap: 0.75rem;
            margin: 1.25rem 0;
            padding: 1rem;
            background: rgba(102, 126, 234, 0.05);
            border-radius: 12px;
        }
        
        .meta-item {
            display: flex;
            align-items: center;
            gap: 8px;
            font-size: 0.85rem;
            color: var(--text-secondary);
        }
        
        .meta-item i {
            color: var(--primary-solid);
        }
        
        .meta-value {
            font-weight: 600;
            color: var(--text-primary);
        }
        
        .semester-badge {
            display: inline-block;
            padding: 4px 12px;
            border-radius: 12px;
            font-size: 0.75rem;
            font-weight: 600;
            background: rgba(102, 126, 234, 0.1);
            color: var(--primary-solid);
            margin-bottom: 0.5rem;
        }
        
        .branch-badge {
            display: inline-block;
            padding: 4px 12px;
            border-radius: 12px;
            font-size: 0.75rem;
            font-weight: 600;
            background: rgba(236, 72, 153, 0.1);
            color: #ec4899;
            margin-left: 0.5rem;
        }
        
        .test-timing {
            background: rgba(245, 158, 11, 0.1);
            border-left: 3px solid var(--warning);
            padding: 0.75rem;
            border-radius: 8px;
            margin: 1rem 0;
        }
        
        .timing-item {
            display: flex;
            justify-content: space-between;
            font-size: 0.85rem;
            margin-bottom: 0.5rem;
        }
        
        .timing-item:last-child {
            margin-bottom: 0;
        }
        
        .timing-label {
            color: var(--text-secondary);
            font-weight: 500;
        }
        
        .timing-value {
            font-weight: 600;
            color: var(--text-primary);
        }
        
        .timing-urgent {
            color: var(--danger) !important;
        }
        
        .test-score {
            background: linear-gradient(135deg, rgba(16, 185, 129, 0.1), rgba(5, 150, 105, 0.1));
            border: 2px solid var(--success);
            border-radius: 12px;
            padding: 1rem;
            margin: 1rem 0;
        }
        
        .score-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 0.5rem;
        }
        
        .score-row:last-child {
            margin-bottom: 0;
        }
        
        .score-label {
            font-size: 0.9rem;
            color: var(--text-secondary);
        }
        
        .score-value {
            font-size: 1.25rem;
            font-weight: 700;
            color: var(--success);
        }
        
        .pass-badge, .fail-badge {
            padding: 4px 12px;
            border-radius: 12px;
            font-size: 0.8rem;
            font-weight: 600;
        }
        
        .pass-badge {
            background: var(--success);
            color: white;
        }
        
        .fail-badge {
            background: var(--danger);
            color: white;
        }
        
        .test-actions {
            display: flex;
            gap: 0.75rem;
            margin-top: 1.25rem;
        }
        
        .btn-action {
            flex: 1;
            padding: 12px 20px;
            border: none;
            border-radius: 12px;
            font-weight: 600;
            font-size: 0.9rem;
            cursor: pointer;
            transition: all 0.3s ease;
            text-decoration: none;
            text-align: center;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
        }
        
        .btn-start {
            background: linear-gradient(135deg, var(--success), #059669);
            color: white;
        }
        
        .btn-start:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 20px rgba(16, 185, 129, 0.4);
        }
        
        .btn-view {
            background: linear-gradient(135deg, #3b82f6, #2563eb);
            color: white;
        }
        
        .btn-view:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 20px rgba(59, 130, 246, 0.4);
        }
        
        .btn-disabled {
            background: #e5e7eb;
            color: #9ca3af;
            cursor: not-allowed;
        }
        
        .no-tests {
            text-align: center;
            padding: 4rem 2rem;
            color: var(--text-secondary);
        }
        
        .no-tests i {
            font-size: 4rem;
            opacity: 0.5;
            margin-bottom: 1rem;
        }
        
        @media (max-width: 768px) {
            .tests-grid {
                grid-template-columns: 1fr;
            }
            
            .filters-grid {
                grid-template-columns: 1fr;
            }
        }
    </style>
</head>

<body>
    <div class="container-fluid px-4 py-4">
        <!-- Page Header -->
        <div class="page-header">
            <div class="row align-items-center">
                <div class="col-md-8">
                    <h1 class="h3 mb-2 fw-bold">
                        <i class="fas fa-file-alt me-3"></i>
                        All Exams & Tests
                    </h1>
                    <p class="mb-0 opacity-90">
                        Browse tests across all branches and semesters
                    </p>
                </div>
                <div class="col-md-4 text-md-end mt-3 mt-md-0">
                    <a href="dashboard.php" class="back-btn">
                        <i class="fas fa-arrow-left"></i>
                        Back to Dashboard
                    </a>
                </div>
            </div>
        </div>

        <!-- Filters -->
        <div class="filter-section">
            <!-- Status Filter Pills -->
            <div class="filter-pills">
                <a href="?" class="filter-pill <?php echo !isset($_GET['status']) ? 'active' : ''; ?>">
                    <i class="fas fa-list"></i>
                    All Tests
                    <span class="badge"><?php echo count($tests); ?></span>
                </a>
                <a href="?status=available" class="filter-pill <?php echo (isset($_GET['status']) && $_GET['status'] === 'available') ? 'active' : ''; ?>">
                    <i class="fas fa-clock"></i>
                    Available
                    <span class="badge"><?php echo $status_counts['available']; ?></span>
                </a>
                <a href="?status=attempted" class="filter-pill <?php echo (isset($_GET['status']) && $_GET['status'] === 'attempted') ? 'active' : ''; ?>">
                    <i class="fas fa-check-circle"></i>
                    Attempted
                    <span class="badge"><?php echo $status_counts['attempted']; ?></span>
                </a>
                <a href="?status=upcoming" class="filter-pill <?php echo (isset($_GET['status']) && $_GET['status'] === 'upcoming') ? 'active' : ''; ?>">
                    <i class="fas fa-calendar"></i>
                    Upcoming
                    <span class="badge"><?php echo $status_counts['upcoming']; ?></span>
                </a>
            </div>

            <!-- Filters Grid -->
            <form method="GET" class="filters-grid">
                <div class="search-box">
                    <i class="fas fa-search search-icon"></i>
                    <input type="text" name="search" class="search-input" 
                           placeholder="Search tests..." 
                           value="<?php echo htmlspecialchars($search_query); ?>">
                </div>
                
                <select name="semester" class="filter-select" onchange="this.form.submit()">
                    <option value="0">All Semesters</option>
                    <?php for($i=1; $i<=6; $i++): ?>
                        <option value="<?php echo $i; ?>" <?php echo $filter_semester == $i ? 'selected' : ''; ?>>
                            Semester <?php echo $i; ?>
                        </option>
                    <?php endfor; ?>
                </select>
                
                <select name="branch" class="filter-select" onchange="this.form.submit()">
                    <option value="0">All Branches</option>
                    <?php foreach ($branches as $branch): ?>
                        <option value="<?php echo $branch['branch_id']; ?>" 
                                <?php echo $filter_branch == $branch['branch_id'] ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($branch['branch_name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                
                <select name="subject" class="filter-select" onchange="this.form.submit()">
                    <option value="0">All Subjects</option>
                    <?php foreach ($subjects as $subject): ?>
                        <option value="<?php echo $subject['subject_id']; ?>" 
                                <?php echo $filter_subject == $subject['subject_id'] ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($subject['subject_code']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                
                <select name="type" class="filter-select" onchange="this.form.submit()">
                    <option value="all">All Types</option>
                    <option value="mcq" <?php echo $filter_type === 'mcq' ? 'selected' : ''; ?>>MCQ Only</option>
                    <option value="theory" <?php echo $filter_type === 'theory' ? 'selected' : ''; ?>>Theory Only</option>
                    <option value="mixed" <?php echo $filter_type === 'mixed' ? 'selected' : ''; ?>>Mixed</option>
                </select>
            </form>
        </div>

        <!-- Tests Grid -->
        <?php 
        $filtered_tests = $tests;
        if (isset($_GET['status'])) {
            $filter_status = $_GET['status'];
            $filtered_tests = array_filter($tests, function($test) use ($filter_status) {
                return $test['test_status_display'] === $filter_status;
            });
        }
        ?>
        
        <?php if (empty($filtered_tests)): ?>
            <div class="no-tests">
                <i class="fas fa-clipboard-list"></i>
                <h3 class="fw-bold mb-3">No tests available</h3>
                <p class="lead">No tests match your current filters</p>
            </div>
        <?php else: ?>
            <div class="tests-grid">
                <?php foreach ($filtered_tests as $test): 
                    $test_id = $test['test_id'];
                    $status_display = $test['test_status_display'];
                    
                    $available_till = new DateTime($test['available_till']);
                    $now = new DateTime();
                    $interval = $now->diff($available_till);
                    $days_left = $interval->days;
                    $is_urgent = $days_left <= 2 && $status_display === 'available';
                    
                    $available_till_formatted = date('M j, Y • g:i A', strtotime($test['available_till']));
                ?>
                <div class="test-card">
                    <div class="test-status-badge status-<?php echo $status_display; ?>">
                        <?php 
                        switch($status_display) {
                            case 'available': echo '● Live'; break;
                            case 'attempted': echo '✓ Done'; break;
                            case 'upcoming': echo '⏱ Soon'; break;
                            case 'expired': echo '✕ Closed'; break;
                        }
                        ?>
                    </div>

                    <div class="test-header">
                        <div class="test-type-icon type-<?php echo $test['test_type']; ?>">
                            <?php 
                            if ($test['test_type'] === 'mcq') {
                                echo '<i class="fas fa-list-check"></i> MCQ';
                            } elseif ($test['test_type'] === 'theory') {
                                echo '<i class="fas fa-pen"></i> Theory';
                            } else {
                                echo '<i class="fas fa-layer-group"></i> Mixed';
                            }
                            ?>
                        </div>
                        
                        <div class="semester-badge">
                            <i class="fas fa-graduation-cap"></i> Sem <?php echo $test['semester']; ?>
                        </div>
                        <?php if ($test['branch_name']): ?>
                            <span class="branch-badge">
                                <?php echo htmlspecialchars($test['branch_name']); ?>
                            </span>
                        <?php endif; ?>
                        
                        <h3 class="test-title"><?php echo htmlspecialchars($test['title']); ?></h3>
                        <p class="test-subject">
                            <?php echo htmlspecialchars($test['subject_code']); ?> • 
                            <?php echo htmlspecialchars($test['subject_name']); ?>
                            <?php if ($test['unit']): ?>
                                • <?php echo htmlspecialchars($test['unit']); ?>
                            <?php endif; ?>
                        </p>
                    </div>

                    <div class="test-meta">
                        <div class="meta-item">
                            <i class="fas fa-award"></i>
                            <span>Total: <span class="meta-value"><?php echo $test['total_marks']; ?></span> marks</span>
                        </div>
                        <div class="meta-item">
                            <i class="fas fa-clock"></i>
                            <span><span class="meta-value"><?php echo $test['time_limit_minutes']; ?></span> min</span>
                        </div>
                        <div class="meta-item">
                            <i class="fas fa-user-tie"></i>
                            <span><?php echo htmlspecialchars($test['teacher_name']); ?></span>
                        </div>
                        <div class="meta-item">
                            <i class="fas fa-question-circle"></i>
                            <span>
                                <?php 
                                $q_count = [];
                                if ($test['mcq_count'] > 0) $q_count[] = $test['mcq_count'] . ' MCQ';
                                if ($test['theory_count'] > 0) $q_count[] = $test['theory_count'] . ' Theory';
                                echo implode(' + ', $q_count);
                                ?>
                            </span>
                        </div>
                    </div>

                    <?php if ($status_display === 'available'): ?>
                        <div class="test-timing">
                            <div class="timing-item">
                                <span class="timing-label">Deadline:</span>
                                <span class="timing-value <?php echo $is_urgent ? 'timing-urgent' : ''; ?>">
                                    <?php echo $available_till_formatted; ?>
                                </span>
                            </div>
                            <div class="timing-item">
                                <span class="timing-label">Time Remaining:</span>
                                <span class="timing-value <?php echo $is_urgent ? 'timing-urgent' : ''; ?>">
                                    <?php echo $days_left; ?> day(s)
                                    <?php if ($is_urgent): ?>
                                        <i class="fas fa-exclamation-triangle"></i>
                                    <?php endif; ?>
                                </span>
                            </div>
                        </div>
                    <?php endif; ?>

                    <?php if ($status_display === 'attempted'): ?>
                        <div class="test-score">
                            <div class="score-row">
                                <span class="score-label">Your Score:</span>
                                <span class="score-value">
                                    <?php echo number_format($test['total_marks_obtained'], 1); ?> / <?php echo $test['total_marks']; ?>
                                </span>
                            </div>
                            <div class="score-row">
                                <span class="score-label">Percentage:</span>
                                <span class="score-value">
                                    <?php echo number_format($test['percentage'], 1); ?>%
                                </span>
                            </div>
                            <div class="score-row">
                                <span class="score-label">Result:</span>
                                <?php
                                    $pass_status_display = $test['pass_status'];
                                    if ($test['percentage'] !== null) {
                                        // PASS if percentage > 20, FAIL if percentage <= 20
                                        $pass_status_display = ($test['percentage'] > 20) ? 'pass' : 'fail';
                                    }
                                ?>
                                <?php if ($pass_status_display === 'pass'): ?>
                                    <span class="pass-badge">
                                        <i class="fas fa-check-circle"></i> PASSED
                                    </span>
                                <?php elseif ($pass_status_display === 'fail'): ?>
                                    <span class="fail-badge">
                                        <i class="fas fa-times-circle"></i> FAILED
                                    </span>
                                <?php else: ?>
                                    <span class="timing-label">Checking...</span>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endif; ?>

                    <div class="test-actions">
                     <?php if ($status_display === 'available'): ?>
                     <a href="start_test.php?id=<?php echo $test_id; ?>" class="btn-action btn-start">
                        <i class="fas fa-play-circle"></i>
                     Start Test
                    </a>
                   <?php elseif ($status_display === 'attempted'): ?>
                     <a href="test_result.php?id=<?php echo $test_id; ?>" class="btn-action btn-view">
                       <i class="fas fa-eye"></i>
                      View Result
                     </a>
                   <?php elseif ($status_display === 'upcoming'): ?>
                   <button class="btn-action btn-disabled" disabled>
                    <i class="fas fa-hourglass-start"></i>
                       Not Yet Available
                    </button>
                   <?php else: ?>
                  <button class="btn-action btn-disabled" disabled>
                     <i class="fas fa-ban"></i>
                  Test Expired
                </button>
               <?php endif; ?>
               </div>
                </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>