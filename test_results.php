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

// Get test ID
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
    die("Test not found or you don't have permission");
}

// Get filters
$filter_status = isset($_GET['filter']) ? $_GET['filter'] : 'all';
$search_query = isset($_GET['search']) ? trim($_GET['search']) : '';

// Pagination
$per_page = 25;
$page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
$offset = ($page - 1) * $per_page;

// Build query with filters
$where_conditions = ["ta.test_id = ?"];
$params = [$test_id];
$types = "i";

if ($filter_status === 'pass') {
    $where_conditions[] = "ta.pass_status = 'pass'";
} elseif ($filter_status === 'fail') {
    $where_conditions[] = "ta.pass_status = 'fail'";
} elseif ($filter_status === 'pending') {
    $where_conditions[] = "(ta.attempt_status != 'checked' AND ta.attempt_status != 'finalized')";
}

if (!empty($search_query)) {
    $where_conditions[] = "(s.full_name LIKE ? OR s.email LIKE ?)";
    $search_param = "%$search_query%";
    $params[] = $search_param;
    $params[] = $search_param;
    $types .= "ss";
}

$where_clause = implode(" AND ", $where_conditions);

// Get total count for pagination
$count_sql = "SELECT COUNT(*) as total FROM test_attempts ta JOIN students s ON ta.student_id = s.student_id WHERE $where_clause";
$stmt = $conn->prepare($count_sql);
$stmt->bind_param($types, ...$params);
$stmt->execute();
$total_records = $stmt->get_result()->fetch_assoc()['total'];
$total_pages = ceil($total_records / $per_page);

// Get all attempts with student details
$attempts_sql = "
SELECT 
    ta.*,
    s.full_name as student_name,
    s.email as student_email,
    s.semester as student_semester
FROM test_attempts ta
JOIN students s ON ta.student_id = s.student_id
WHERE $where_clause
ORDER BY ta.submitted_at DESC
LIMIT ? OFFSET ?";

$params[] = $per_page;
$params[] = $offset;
$types .= "ii";

$stmt = $conn->prepare($attempts_sql);
$stmt->bind_param($types, ...$params);
$stmt->execute();
$attempts = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

// Get all attempts for statistics (without pagination)
$all_attempts_sql = "
SELECT 
    ta.*
FROM test_attempts ta
WHERE ta.test_id = ?";

$stmt = $conn->prepare($all_attempts_sql);
$stmt->bind_param("i", $test_id);
$stmt->execute();
$all_attempts = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

// Calculate statistics
$total_attempts = count($all_attempts);
$completed_attempts = 0;
$pending_attempts = 0;
$passed = 0;
$failed = 0;
$total_marks_sum = 0;
$marks_array = [];

foreach ($all_attempts as $attempt) {
    if ($attempt['attempt_status'] === 'checked' || $attempt['attempt_status'] === 'finalized') {
        $completed_attempts++;
        if ($attempt['total_marks_obtained'] !== null) {
            $marks_array[] = $attempt['total_marks_obtained'];
            $total_marks_sum += $attempt['total_marks_obtained'];
            
            if ($attempt['pass_status'] === 'pass') {
                $passed++;
            } elseif ($attempt['pass_status'] === 'fail') {
                $failed++;
            }
        }
    } else {
        $pending_attempts++;
    }
}

$average_marks = $completed_attempts > 0 ? $total_marks_sum / $completed_attempts : 0;
$highest_marks = !empty($marks_array) ? max($marks_array) : 0;
$lowest_marks = !empty($marks_array) ? min($marks_array) : 0;
$pass_percentage = $total_attempts > 0 ? ($passed / $total_attempts) * 100 : 0;
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Test Results | PolyTeach</title>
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
        
        .back-btn, .btn-dashboard, .btn-refresh {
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
        
        .back-btn:hover, .btn-dashboard:hover, .btn-refresh:hover {
            background: rgba(255,255,255,0.9);
            color: var(--primary-solid);
            transform: translateY(-2px);
        }
        
        .container-results {
            max-width: 1400px;
            margin: 0 auto;
            padding: 0 1rem 2rem;
        }
        
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
            gap: 1.5rem;
            margin-bottom: 2rem;
        }
        
        .stat-card {
            background: var(--card-bg);
            border-radius: 20px;
            padding: 1.75rem;
            box-shadow: var(--shadow);
            transition: all 0.3s ease;
            cursor: pointer;
            position: relative;
            overflow: hidden;
        }
        
        .stat-card::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            height: 3px;
            background: var(--primary-gradient);
            opacity: 0;
            transition: opacity 0.3s ease;
        }
        
        .stat-card:hover {
            transform: translateY(-4px);
            box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.25);
        }
        
        .stat-card:hover::before {
            opacity: 1;
        }
        
        .stat-icon {
            width: 60px;
            height: 60px;
            background: var(--primary-gradient);
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.5rem;
            color: white;
            margin-bottom: 1rem;
        }
        
        .stat-icon.success {
            background: linear-gradient(135deg, var(--success), #059669);
        }
        
        .stat-icon.danger {
            background: linear-gradient(135deg, var(--danger), #dc2626);
        }
        
        .stat-icon.warning {
            background: linear-gradient(135deg, var(--warning), #d97706);
        }
        
        .stat-value {
            font-size: 2.5rem;
            font-weight: 700;
            color: var(--text-primary);
            line-height: 1;
            margin-bottom: 0.5rem;
        }
        
        .stat-label {
            font-size: 0.9rem;
            color: var(--text-secondary);
            font-weight: 500;
        }
        
        .filters-section {
            background: var(--card-bg);
            border-radius: 20px;
            padding: 1.5rem;
            margin-bottom: 2rem;
            box-shadow: var(--shadow);
        }
        
        .filters-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 1.5rem;
            flex-wrap: wrap;
            gap: 1rem;
        }
        
        .filters-title {
            font-size: 1.25rem;
            font-weight: 700;
            color: var(--text-primary);
            display: flex;
            align-items: center;
            gap: 0.75rem;
        }
        
        .filters-title i {
            color: var(--primary-solid);
        }
        
        .btn-export {
            background: var(--primary-gradient);
            color: white;
            padding: 10px 24px;
            border-radius: 12px;
            border: none;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.3s ease;
            display: inline-flex;
            align-items: center;
            gap: 0.5rem;
        }
        
        .btn-export:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 25px rgba(102, 126, 234, 0.3);
        }
        
        .filters-controls {
            display: grid;
            grid-template-columns: 1fr auto auto;
            gap: 1rem;
            align-items: center;
        }
        
        .search-box {
            position: relative;
        }
        
        .search-input {
            width: 100%;
            padding: 12px 20px 12px 50px;
            border: 2px solid #e5e7eb;
            border-radius: 12px;
            font-size: 0.95rem;
            transition: all 0.3s ease;
            background: white;
        }
        
        .search-input:focus {
            outline: none;
            border-color: var(--primary-solid);
            box-shadow: 0 0 0 4px rgba(102, 126, 234, 0.1);
        }
        
        .search-icon {
            position: absolute;
            left: 18px;
            top: 50%;
            transform: translateY(-50%);
            color: var(--text-secondary);
        }
        
        .filter-select {
            padding: 12px 20px;
            border: 2px solid #e5e7eb;
            border-radius: 12px;
            font-size: 0.95rem;
            background: white;
            cursor: pointer;
            transition: all 0.3s ease;
            font-weight: 500;
            min-width: 160px;
        }
        
        .filter-select:focus {
            outline: none;
            border-color: var(--primary-solid);
            box-shadow: 0 0 0 4px rgba(102, 126, 234, 0.1);
        }
        
        .results-table {
            background: var(--card-bg);
            border-radius: 20px;
            padding: 1.5rem;
            box-shadow: var(--shadow);
            overflow-x: auto;
        }
        
        .table-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 1.5rem;
            flex-wrap: wrap;
            gap: 1rem;
        }
        
        .table-title {
            font-size: 1.3rem;
            font-weight: 700;
            color: var(--text-primary);
        }
        
        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 1000px;
        }
        
        thead {
            background: rgba(102, 126, 234, 0.05);
        }
        
        th {
            padding: 1rem 1.25rem;
            text-align: left;
            font-weight: 600;
            color: var(--text-primary);
            font-size: 0.85rem;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            white-space: nowrap;
        }
        
        td {
            padding: 1.25rem;
            border-bottom: 1px solid #e5e7eb;
        }
        
        tbody tr {
            transition: all 0.3s ease;
        }
        
        tbody tr:hover {
            background: rgba(102, 126, 234, 0.05);
        }
        
        .student-info {
            display: flex;
            align-items: center;
            gap: 1rem;
        }
        
        .student-avatar {
            width: 45px;
            height: 45px;
            background: var(--primary-gradient);
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            color: white;
            font-weight: 700;
            font-size: 1rem;
            flex-shrink: 0;
        }
        
        .student-details {
            flex: 1;
            min-width: 150px;
        }
        
        .student-name {
            font-weight: 600;
            color: var(--text-primary);
            word-break: break-word;
        }
        
        .student-email {
            font-size: 0.85rem;
            color: var(--text-secondary);
            word-break: break-word;
        }
        
        .marks-display {
            font-size: 1.25rem;
            font-weight: 700;
            white-space: nowrap;
        }
        
        .marks-display.good {
            color: var(--success);
        }
        
        .marks-display.average {
            color: var(--warning);
        }
        
        .marks-display.poor {
            color: var(--danger);
        }
        
        .percentage-badge {
            display: inline-block;
            padding: 6px 12px;
            border-radius: 12px;
            font-weight: 600;
            font-size: 0.85rem;
            white-space: nowrap;
        }
        
        .percentage-badge.excellent {
            background: rgba(16, 185, 129, 0.1);
            color: var(--success);
        }
        
        .percentage-badge.good {
            background: rgba(59, 130, 246, 0.1);
            color: var(--info);
        }
        
        .percentage-badge.average {
            background: rgba(245, 158, 11, 0.1);
            color: var(--warning);
        }
        
        .percentage-badge.poor {
            background: rgba(239, 68, 68, 0.1);
            color: var(--danger);
        }
        
        .status-badge {
            display: inline-block;
            padding: 6px 14px;
            border-radius: 20px;
            font-size: 0.75rem;
            font-weight: 600;
            text-transform: uppercase;
            white-space: nowrap;
        }
        
        .status-pass {
            background: linear-gradient(135deg, var(--success), #059669);
            color: white;
        }
        
        .status-fail {
            background: linear-gradient(135deg, var(--danger), #dc2626);
            color: white;
        }
        
        .status-pending {
            background: linear-gradient(135deg, var(--warning), #d97706);
            color: white;
        }
        
        .time-display {
            font-size: 0.85rem;
            color: var(--text-secondary);
        }
        
        .pagination-wrapper {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 1.5rem;
            border-top: 2px solid #e5e7eb;
            flex-wrap: wrap;
            gap: 1rem;
        }
        
        .pagination-info {
            color: var(--text-secondary);
            font-size: 0.9rem;
            font-weight: 500;
        }
        
        .pagination {
            display: flex;
            gap: 0.5rem;
            list-style: none;
            margin: 0;
            padding: 0;
            flex-wrap: wrap;
        }
        
        .page-link {
            padding: 0.625rem 1rem;
            border-radius: 10px;
            background: white;
            border: 2px solid #e5e7eb;
            color: var(--text-primary);
            text-decoration: none;
            font-weight: 600;
            font-size: 0.875rem;
            transition: all 0.3s ease;
            display: inline-flex;
            align-items: center;
            gap: 0.5rem;
        }
        
        .page-link:hover {
            background: rgba(102, 126, 234, 0.1);
            border-color: var(--primary-solid);
            color: var(--primary-solid);
            transform: translateY(-2px);
        }
        
        .page-link.active {
            background: var(--primary-gradient);
            color: white;
            border-color: transparent;
        }
        
        .page-link.disabled {
            opacity: 0.5;
            cursor: not-allowed;
            pointer-events: none;
        }
        
        .no-results {
            text-align: center;
            padding: 4rem 2rem;
            color: var(--text-secondary);
        }
        
        .no-results i {
            font-size: 4rem;
            opacity: 0.5;
            margin-bottom: 1rem;
        }
        
        .loading-overlay {
            position: fixed;
            top: 0;
            left: 0;
            right: 0;
            bottom: 0;
            background: rgba(0, 0, 0, 0.5);
            backdrop-filter: blur(4px);
            display: none;
            align-items: center;
            justify-content: center;
            z-index: 9999;
        }
        
        .loading-overlay.active {
            display: flex;
        }
        
        .spinner {
            width: 48px;
            height: 48px;
            border: 4px solid rgba(255,255,255,0.3);
            border-top-color: white;
            border-radius: 50%;
            animation: spin 0.8s linear infinite;
        }
        
        @keyframes spin {
            to { transform: rotate(360deg); }
        }
        
        [data-tooltip] {
            position: relative;
            cursor: help;
        }
        
        [data-tooltip]::after {
            content: attr(data-tooltip);
            position: absolute;
            bottom: 100%;
            left: 50%;
            transform: translateX(-50%) translateY(-8px);
            padding: 0.5rem 0.75rem;
            background: var(--text-primary);
            color: white;
            font-size: 0.8125rem;
            border-radius: 8px;
            white-space: nowrap;
            opacity: 0;
            pointer-events: none;
            transition: opacity 0.2s ease;
            z-index: 100;
        }
        
        [data-tooltip]:hover::after {
            opacity: 1;
        }
        
        @media (max-width: 1200px) {
            .stats-grid {
                grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            }
        }
        
        @media (max-width: 992px) {
            .page-header {
                padding: 1.5rem;
            }
            
            .container-results {
                padding: 0 0.75rem 2rem;
            }
            
            .filters-controls {
                grid-template-columns: 1fr;
            }
            
            .filter-select {
                width: 100%;
            }
        }
        
        @media (max-width: 768px) {
            .stats-grid {
                grid-template-columns: repeat(2, 1fr);
                gap: 1rem;
            }
            
            .stat-card {
                padding: 1.5rem;
            }
            
            .stat-icon {
                width: 50px;
                height: 50px;
                font-size: 1.2rem;
            }
            
            .stat-value {
                font-size: 2rem;
            }
            
            .filters-section {
                padding: 1.25rem;
            }
            
            .pagination-wrapper {
                flex-direction: column;
                align-items: stretch;
            }
            
            .pagination {
                justify-content: center;
            }
            
            .page-header h1 {
                font-size: 1.5rem !important;
            }
            
            .page-header p {
                font-size: 0.9rem;
            }
        }
        
        @media (max-width: 576px) {
            .back-btn, .btn-dashboard, .btn-refresh {
                width: 100%;
                justify-content: center;
                margin: 0.25rem 0;
            }
            
            .stats-grid {
                grid-template-columns: 1fr;
            }
            
            .stat-card {
                padding: 1.25rem;
            }
            
            .stat-value {
                font-size: 1.8rem;
            }
            
            .filters-header {
                flex-direction: column;
                align-items: stretch;
            }
            
            .btn-export {
                width: 100%;
                justify-content: center;
            }
            
            .page-link {
                padding: 0.5rem 0.75rem;
                font-size: 0.8125rem;
            }
        }
    </style>
</head>

<body>
    <div class="loading-overlay" id="loadingOverlay">
        <div class="spinner"></div>
    </div>

    <div class="container-results">
        <div class="page-header">
            <div class="row align-items-center">
                <div class="col-md-8">
                    <h1 class="h3 mb-2 fw-bold">
                        <i class="fas fa-chart-bar me-3"></i>
                        Test Results & Analytics
                    </h1>
                    <p class="mb-0 opacity-90">
                        <?php echo htmlspecialchars($test['title']); ?> • 
                        <?php echo htmlspecialchars($test['subject_code']); ?>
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
                    <button onclick="location.reload()" class="btn-refresh">
                        <i class="fas fa-sync-alt"></i>
                        Refresh
                    </button>
                </div>
            </div>
        </div>

        <div class="stats-grid">
            <div class="stat-card" onclick="window.location.href='?id=<?php echo $test_id; ?>&filter=all'" data-tooltip="View all submissions">
                <div class="stat-icon">
                    <i class="fas fa-users"></i>
                </div>
                <div class="stat-value"><?php echo $total_attempts; ?></div>
                <div class="stat-label">Total Attempts</div>
            </div>

            <div class="stat-card" onclick="window.location.href='?id=<?php echo $test_id; ?>&filter=pass'" data-tooltip="View students who passed">
                <div class="stat-icon success">
                    <i class="fas fa-check-circle"></i>
                </div>
                <div class="stat-value"><?php echo $passed; ?></div>
                <div class="stat-label">Passed</div>
            </div>

            <div class="stat-card" onclick="window.location.href='?id=<?php echo $test_id; ?>&filter=fail'" data-tooltip="View students who failed">
                <div class="stat-icon danger">
                    <i class="fas fa-times-circle"></i>
                </div>
                <div class="stat-value"><?php echo $failed; ?></div>
                <div class="stat-label">Failed</div>
            </div>

            <div class="stat-card" onclick="window.location.href='?id=<?php echo $test_id; ?>&filter=pending'" data-tooltip="View pending submissions">
                <div class="stat-icon warning">
                    <i class="fas fa-hourglass-half"></i>
                </div>
                <div class="stat-value"><?php echo $pending_attempts; ?></div>
                <div class="stat-label">Pending Check</div>
            </div>

            <div class="stat-card" data-tooltip="Average marks across all students">
                <div class="stat-icon">
                    <i class="fas fa-chart-line"></i>
                </div>
                <div class="stat-value"><?php echo number_format($average_marks, 1); ?></div>
                <div class="stat-label">Average Score</div>
            </div>

            <div class="stat-card" data-tooltip="Highest score achieved">
                <div class="stat-icon success">
                    <i class="fas fa-trophy"></i>
                </div>
                <div class="stat-value"><?php echo number_format($highest_marks, 1); ?></div>
                <div class="stat-label">Highest Score</div>
            </div>

            <div class="stat-card" data-tooltip="Percentage of students who passed">
                <div class="stat-icon">
                    <i class="fas fa-percentage"></i>
                </div>
                <div class="stat-value"><?php echo number_format($pass_percentage, 1); ?>%</div>
                <div class="stat-label">Pass Rate</div>
            </div>

            <div class="stat-card" data-tooltip="Total marks for this test">
                <div class="stat-icon">
                    <i class="fas fa-award"></i>
                </div>
                <div class="stat-value"><?php echo $test['total_marks']; ?></div>
                <div class="stat-label">Total Marks</div>
            </div>
        </div>

        <div class="filters-section">
            <div class="filters-header">
                <div class="filters-title">
                    <i class="fas fa-filter"></i>
                    Filter & Search Results
                </div>
                <button onclick="exportToCSV()" class="btn-export">
                    <i class="fas fa-download"></i>
                    Export CSV
                </button>
            </div>
            
            <form method="GET" class="filters-controls">
                <input type="hidden" name="id" value="<?php echo $test_id; ?>">
                
                <div class="search-box">
                    <i class="fas fa-search search-icon"></i>
                    <input type="text" 
                           name="search" 
                           class="search-input" 
                           placeholder="Search by student name or email..." 
                           value="<?php echo htmlspecialchars($search_query); ?>">
                </div>
                
                <select name="filter" class="filter-select" onchange="this.form.submit()">
                    <option value="all" <?php echo $filter_status === 'all' ? 'selected' : ''; ?>>All Students</option>
                    <option value="pass" <?php echo $filter_status === 'pass' ? 'selected' : ''; ?>>Passed Only</option>
                    <option value="fail" <?php echo $filter_status === 'fail' ? 'selected' : ''; ?>>Failed Only</option>
                    <option value="pending" <?php echo $filter_status === 'pending' ? 'selected' : ''; ?>>Pending Check</option>
                </select>
                
                <button type="submit" class="btn-export">
                    <i class="fas fa-search"></i>
                    Search
                </button>
            </form>
        </div>

        <div class="results-table">
            <?php if (empty($attempts)): ?>
                <div class="no-results">
                    <i class="fas fa-inbox"></i>
                    <h3 class="fw-bold mb-3">No Results Found</h3>
                    <p class="lead mb-4">
                        <?php if (!empty($search_query)): ?>
                            No students match your search criteria. Try adjusting your filters.
                        <?php elseif ($filter_status !== 'all'): ?>
                            No students in this category yet.
                        <?php else: ?>
                            Students haven't attempted this test yet.
                        <?php endif; ?>
                    </p>
                    <?php if (!empty($search_query) || $filter_status !== 'all'): ?>
                        <a href="?id=<?php echo $test_id; ?>" class="btn-export">
                            <i class="fas fa-times"></i>
                            Clear Filters
                        </a>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <div class="table-header">
                    <div class="table-title">
                        <i class="fas fa-list me-2"></i>
                        Student-wise Results
                    </div>
                </div>

                <table id="resultsTable">
                    <thead>
                        <tr>
                            <th>Student</th>
                            <th>Submitted At</th>
                            <th>Time Taken</th>
                            <th>Marks Obtained</th>
                            <th>Percentage</th>
                            <th>Status</th>
                            <th>Result</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($attempts as $attempt): 
                            $time_taken = round($attempt['time_taken_seconds'] / 60);
                            $initials = strtoupper(substr($attempt['student_name'], 0, 2));
                            
                            $percentage = $attempt['percentage'] ?? 0;
                            $perc_class = 'poor';
                            if ($percentage >= 75) $perc_class = 'excellent';
                            elseif ($percentage >= 60) $perc_class = 'good';
                            elseif ($percentage >= 40) $perc_class = 'average';
                            
                            $marks_class = 'poor';
                            if ($percentage >= 60) $marks_class = 'good';
                            elseif ($percentage >= 40) $marks_class = 'average';
                        ?>
                        <tr>
                            <td>
                                <div class="student-info">
                                    <div class="student-avatar"><?php echo $initials; ?></div>
                                    <div class="student-details">
                                        <div class="student-name"><?php echo htmlspecialchars($attempt['student_name']); ?></div>
                                        <div class="student-email"><?php echo htmlspecialchars($attempt['student_email']); ?></div>
                                    </div>
                                </div>
                            </td>
                            
                            <td>
                                <div class="time-display">
                                    <i class="fas fa-calendar"></i>
                                    <?php echo date('M j, Y', strtotime($attempt['submitted_at'])); ?>
                                    <br>
                                    <i class="fas fa-clock"></i>
                                    <?php echo date('g:i A', strtotime($attempt['submitted_at'])); ?>
                                </div>
                            </td>
                            
                            <td>
                                <span style="color: var(--text-secondary);">
                                    <i class="fas fa-hourglass-half"></i>
                                    <?php echo $time_taken; ?> min
                                </span>
                            </td>
                            
                            <td>
                                <?php if ($attempt['total_marks_obtained'] !== null): ?>
                                    <div class="marks-display <?php echo $marks_class; ?>">
                                        <?php echo number_format($attempt['total_marks_obtained'], 1); ?> / <?php echo $test['total_marks']; ?>
                                    </div>
                                <?php else: ?>
                                    <span style="color: var(--text-secondary);">Pending</span>
                                <?php endif; ?>
                            </td>
                            
                            <td>
                                <?php if ($attempt['percentage'] !== null): ?>
                                    <span class="percentage-badge <?php echo $perc_class; ?>">
                                        <?php echo number_format($attempt['percentage'], 1); ?>%
                                    </span>
                                <?php else: ?>
                                    <span style="color: var(--text-secondary);">-</span>
                                <?php endif; ?>
                            </td>
                            
                            <td>
                                <span class="status-badge status-<?php echo ($attempt['attempt_status'] === 'checked' || $attempt['attempt_status'] === 'finalized') ? 'pass' : 'pending'; ?>">
                                    <?php 
                                    if ($attempt['attempt_status'] === 'checked' || $attempt['attempt_status'] === 'finalized') {
                                        echo 'Checked';
                                    } else {
                                        echo 'Pending';
                                    }
                                    ?>
                                </span>
                            </td>
                            
                            <td>
                                <?php if ($attempt['pass_status']): ?>
                                    <span class="status-badge status-<?php echo $attempt['pass_status']; ?>">
                                        <i class="fas fa-<?php echo $attempt['pass_status'] === 'pass' ? 'check' : 'times'; ?>"></i>
                                        <?php echo ucfirst($attempt['pass_status']); ?>
                                    </span>
                                <?php else: ?>
                                    <span style="color: var(--text-secondary);">-</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                
                <?php if ($total_pages > 1): ?>
                <div class="pagination-wrapper">
                    <div class="pagination-info">
                        Showing <?php echo $offset + 1; ?> to <?php echo min($offset + $per_page, $total_records); ?> of <?php echo $total_records; ?> results
                    </div>
                    
                    <ul class="pagination">
                        <?php if ($page > 1): ?>
                            <li>
                                <a href="?id=<?php echo $test_id; ?>&page=<?php echo $page - 1; ?>&filter=<?php echo $filter_status; ?>&search=<?php echo urlencode($search_query); ?>" class="page-link">
                                    <i class="fas fa-chevron-left"></i>
                                    Previous
                                </a>
                            </li>
                        <?php endif; ?>
                        
                        <?php
                        $start_page = max(1, $page - 2);
                        $end_page = min($total_pages, $page + 2);
                        
                        if ($start_page > 1): ?>
                            <li>
                                <a href="?id=<?php echo $test_id; ?>&page=1&filter=<?php echo $filter_status; ?>&search=<?php echo urlencode($search_query); ?>" class="page-link">1</a>
                            </li>
                            <?php if ($start_page > 2): ?>
                                <li><span class="page-link disabled">...</span></li>
                            <?php endif; ?>
                        <?php endif; ?>
                        
                        <?php for ($i = $start_page; $i <= $end_page; $i++): ?>
                            <li>
                                <a href="?id=<?php echo $test_id; ?>&page=<?php echo $i; ?>&filter=<?php echo $filter_status; ?>&search=<?php echo urlencode($search_query); ?>" 
                                   class="page-link <?php echo $i === $page ? 'active' : ''; ?>">
                                    <?php echo $i; ?>
                                </a>
                            </li>
                        <?php endfor; ?>
                        
                        <?php if ($end_page < $total_pages): ?>
                            <?php if ($end_page < $total_pages - 1): ?>
                                <li><span class="page-link disabled">...</span></li>
                            <?php endif; ?>
                            <li>
                                <a href="?id=<?php echo $test_id; ?>&page=<?php echo $total_pages; ?>&filter=<?php echo $filter_status; ?>&search=<?php echo urlencode($search_query); ?>" class="page-link"><?php echo $total_pages; ?></a>
                            </li>
                        <?php endif; ?>
                        
                        <?php if ($page < $total_pages): ?>
                            <li>
                                <a href="?id=<?php echo $test_id; ?>&page=<?php echo $page + 1; ?>&filter=<?php echo $filter_status; ?>&search=<?php echo urlencode($search_query); ?>" class="page-link">
                                    Next
                                    <i class="fas fa-chevron-right"></i>
                                </a>
                            </li>
                        <?php endif; ?>
                    </ul>
                </div>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        function exportToCSV() {
            const overlay = document.getElementById('loadingOverlay');
            overlay.classList.add('active');
            
            setTimeout(() => {
                const table = document.getElementById('resultsTable');
                if (!table) {
                    overlay.classList.remove('active');
                    return;
                }
                
                let csv = [];
                
                const headers = [];
                for (let th of table.querySelectorAll('thead th')) {
                    headers.push(th.textContent.trim());
                }
                csv.push(headers.join(','));
                
                for (let row of table.querySelectorAll('tbody tr')) {
                    const rowData = [];
                    const cells = row.querySelectorAll('td');
                    
                    rowData.push('"' + cells[0].querySelector('.student-name').textContent.trim() + '"');
                    rowData.push('"' + cells[1].textContent.trim().replace(/\s+/g, ' ') + '"');
                    rowData.push('"' + cells[2].textContent.trim() + '"');
                    rowData.push('"' + cells[3].textContent.trim() + '"');
                    rowData.push('"' + cells[4].textContent.trim() + '"');
                    rowData.push('"' + cells[5].textContent.trim() + '"');
                    rowData.push('"' + cells[6].textContent.trim() + '"');
                    
                    csv.push(rowData.join(','));
                }
                
                const testName = '<?php echo preg_replace('/[^a-zA-Z0-9]/', '_', $test['title']); ?>';
                const date = new Date().toISOString().split('T')[0];
                const filename = `${testName}_Results_${date}.csv`;
                
                const csvContent = csv.join('\n');
                const blob = new Blob([csvContent], { type: 'text/csv' });
                const url = window.URL.createObjectURL(blob);
                const a = document.createElement('a');
                a.href = url;
                a.download = filename;
                a.click();
                window.URL.revokeObjectURL(url);
                
                overlay.classList.remove('active');
            }, 300);
        }
    </script>
</body>
</html>