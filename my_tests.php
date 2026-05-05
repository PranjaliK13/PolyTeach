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

// Handle test deletion
if (isset($_GET['delete'])) {
    $test_id = (int)$_GET['delete'];
    $delete_sql = "DELETE FROM tests WHERE test_id = ? AND teacher_id = ?";
    $stmt = $conn->prepare($delete_sql);
    $stmt->bind_param("ii", $test_id, $teacher_id);
    if ($stmt->execute()) {
        $_SESSION['success_message'] = "Test deleted successfully!";
    }
    header("Location: my_tests.php");
    exit;
}

// Handle status change
if (isset($_GET['toggle_status'])) {
    $test_id = (int)$_GET['toggle_status'];
    $toggle_sql = "UPDATE tests SET status = CASE WHEN status = 'active' THEN 'draft' ELSE 'active' END WHERE test_id = ? AND teacher_id = ?";
    $stmt = $conn->prepare($toggle_sql);
    $stmt->bind_param("ii", $test_id, $teacher_id);
    $stmt->execute();
    header("Location: my_tests.php");
    exit;
}

// Get filters
$filter_status = isset($_GET['status']) ? $_GET['status'] : 'all';
$filter_type = isset($_GET['type']) ? $_GET['type'] : 'all';
$search_query = isset($_GET['search']) ? trim($_GET['search']) : '';

// Fetch tests
$sql = "
SELECT 
    t.*,
    sm.subject_name,
    sm.subject_code,
    (SELECT COUNT(*) FROM test_mcq_questions WHERE test_id = t.test_id) AS mcq_count,
    (SELECT COUNT(*) FROM test_theory_questions WHERE test_id = t.test_id) AS theory_count,
    (SELECT COUNT(*) FROM test_attempts WHERE test_id = t.test_id) AS attempt_count,
    (SELECT COUNT(*) FROM test_attempts WHERE test_id = t.test_id AND attempt_status IN ('submitted', 'checked')) AS pending_check_count
FROM tests t
JOIN subjects_master sm ON t.subject_id = sm.subject_id
WHERE t.teacher_id = ?";

$params = [$teacher_id];
$types = "i";

if ($filter_status !== 'all') {
    $sql .= " AND t.status = ?";
    $params[] = $filter_status;
    $types .= "s";
}

if ($filter_type !== 'all') {
    $sql .= " AND t.test_type = ?";
    $params[] = $filter_type;
    $types .= "s";
}

if (!empty($search_query)) {
    $sql .= " AND (t.title LIKE ? OR sm.subject_name LIKE ?)";
    $like_param = "%$search_query%";
    $params[] = $like_param;
    $params[] = $like_param;
    $types .= "ss";
}

$sql .= " ORDER BY t.created_at DESC";

$stmt = $conn->prepare($sql);
$stmt->bind_param($types, ...$params);
$stmt->execute();
$tests = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

// Count by status
$status_counts = ['all' => 0, 'active' => 0, 'draft' => 0, 'expired' => 0];
$now = new DateTime();
foreach ($tests as $test) {
    $deadline = new DateTime($test['available_till']);
    $is_expired = ($now > $deadline);
    $status_counts['all']++;
    if ($is_expired) {
        $status_counts['expired']++;
    } elseif (isset($status_counts[$test['status']])) {
        $status_counts[$test['status']]++;
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Tests | PolyTeach</title>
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
        
        .btn-create, .btn-dashboard {
            background: rgba(255,255,255,0.2);
            backdrop-filter: blur(10px);
            border: 1px solid rgba(255,255,255,0.3);
            color: white;
            padding: 12px 24px;
            border-radius: 50px;
            text-decoration: none;
            font-weight: 600;
            transition: all 0.3s ease;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            margin: 0.25rem;
        }
        
        .btn-create:hover, .btn-dashboard:hover {
            background: rgba(255,255,255,0.9);
            color: var(--primary-solid);
            transform: translateY(-2px);
        }
        
        .container-tests {
            max-width: 1400px;
            margin: 0 auto;
            padding: 0 1rem 2rem;
        }
        
        .filters-section {
            background: var(--card-bg);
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
        
        .search-filter-grid {
            display: grid;
            grid-template-columns: 1fr auto;
            gap: 1rem;
        }
        
        .search-box {
            position: relative;
        }
        
        .search-input {
            width: 100%;
            padding: 12px 20px 12px 50px;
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
            border: 2px solid transparent;
            border-radius: 50px;
            font-size: 0.95rem;
            background: rgba(255,255,255,0.8);
            cursor: pointer;
            transition: all 0.3s ease;
            min-width: 150px;
        }
        
        .filter-select:focus {
            outline: none;
            border-color: var(--primary-solid);
        }
        
        .tests-table {
            background: var(--card-bg);
            border-radius: 20px;
            padding: 1.5rem;
            box-shadow: var(--shadow);
            overflow-x: auto;
        }
        
        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 900px;
        }
        
        thead {
            background: rgba(102, 126, 234, 0.05);
        }
        
        th {
            padding: 1rem;
            text-align: left;
            font-weight: 600;
            color: var(--text-primary);
            font-size: 0.85rem;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            white-space: nowrap;
        }
        
        td {
            padding: 1.25rem 1rem;
            border-bottom: 1px solid #e5e7eb;
        }
        
        tbody tr {
            transition: all 0.3s ease;
        }
        
        tbody tr:hover {
            background: rgba(102, 126, 234, 0.05);
        }
        
        .test-title {
            font-weight: 600;
            color: var(--text-primary);
            margin-bottom: 0.25rem;
        }
        
        .test-subject {
            font-size: 0.85rem;
            color: var(--text-secondary);
        }
        
        .test-type-badge {
            display: inline-block;
            padding: 6px 12px;
            border-radius: 12px;
            font-size: 0.75rem;
            font-weight: 600;
            white-space: nowrap;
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
        
        .status-badge {
            display: inline-block;
            padding: 6px 14px;
            border-radius: 20px;
            font-size: 0.75rem;
            font-weight: 600;
            text-transform: uppercase;
            white-space: nowrap;
        }
        
        .status-active {
            background: linear-gradient(135deg, #10b981, #059669);
            color: white;
        }
        
        .status-draft {
            background: linear-gradient(135deg, #f59e0b, #d97706);
            color: white;
        }
        
        .status-expired {
            background: linear-gradient(135deg, #6b7280, #4b5563);
            color: white;
        }
        
        .stats-cell {
            display: flex;
            gap: 1rem;
            font-size: 0.85rem;
            flex-wrap: wrap;
        }
        
        .stat-item {
            display: flex;
            align-items: center;
            gap: 0.25rem;
            color: var(--text-secondary);
            white-space: nowrap;
        }
        
        .stat-value {
            font-weight: 600;
            color: var(--text-primary);
        }
        
        .actions-cell {
            display: flex;
            gap: 0.5rem;
            flex-wrap: wrap;
        }
        
        .btn-action {
            padding: 8px 12px;
            border-radius: 8px;
            border: none;
            cursor: pointer;
            transition: all 0.3s ease;
            font-size: 0.85rem;
            font-weight: 500;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 0.5rem;
            white-space: nowrap;
        }
        
        .btn-view {
            background: rgba(59, 130, 246, 0.1);
            color: #3b82f6;
        }
        
        .btn-view:hover {
            background: #3b82f6;
            color: white;
        }
        
        .btn-edit {
            background: rgba(102, 126, 234, 0.1);
            color: var(--primary-solid);
        }
        
        .btn-edit:hover {
            background: var(--primary-solid);
            color: white;
        }
        
        .btn-check {
            background: rgba(139, 92, 246, 0.1);
            color: #8b5cf6;
            position: relative;
        }
        
        .btn-check:hover {
            background: #8b5cf6;
            color: white;
        }
        
        .pending-badge {
            position: absolute;
            top: -8px;
            right: -8px;
            background: var(--danger);
            color: white;
            border-radius: 10px;
            padding: 2px 6px;
            font-size: 0.7rem;
            font-weight: 700;
        }
        
        .btn-toggle {
            background: rgba(245, 158, 11, 0.1);
            color: var(--warning);
        }
        
        .btn-toggle:hover {
            background: var(--warning);
            color: white;
        }
        
        .btn-delete {
            background: rgba(239, 68, 68, 0.1);
            color: var(--danger);
        }
        
        .btn-delete:hover {
            background: var(--danger);
            color: white;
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
        
        @media (max-width: 992px) {
            .page-header {
                padding: 1.5rem;
            }
            
            .container-tests {
                padding: 0 0.75rem 2rem;
            }
        }
        
        @media (max-width: 768px) {
            .search-filter-grid {
                grid-template-columns: 1fr;
            }
            
            .filter-pills {
                justify-content: center;
            }
            
            .tests-table {
                padding: 1rem;
            }
            
            .page-header h1 {
                font-size: 1.5rem !important;
            }
            
            .page-header p {
                font-size: 0.9rem;
            }
        }
        
        @media (max-width: 576px) {
            .btn-create, .btn-dashboard {
                width: 100%;
                justify-content: center;
                margin: 0.25rem 0;
            }
            
            .filter-pill {
                font-size: 0.8rem;
                padding: 8px 16px;
            }
            
            .actions-cell {
                flex-direction: column;
            }
            
            .btn-action {
                width: 100%;
                justify-content: center;
            }
        }
    </style>
</head>

<body>
    <div class="container-tests">
        <!-- Header -->
        <div class="page-header">
            <div class="row align-items-center">
                <div class="col-md-8">
                    <h1 class="h3 mb-2 fw-bold">
                        <i class="fas fa-clipboard-list me-3"></i>
                        My Tests
                    </h1>
                    <p class="mb-0 opacity-90">Manage your created tests and check submissions</p>
                </div>
                <div class="col-md-4 text-md-end mt-3 mt-md-0">
                    <a href="teacher_dashboard.php" class="btn-dashboard">
                        <i class="fas fa-home"></i>
                        Dashboard
                    </a>
                    <a href="create_test.php" class="btn-create">
                        <i class="fas fa-plus-circle"></i>
                        Create New Test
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

        <!-- Filters -->
        <div class="filters-section">
            <div class="filter-pills">
                <a href="?" class="filter-pill <?php echo $filter_status === 'all' ? 'active' : ''; ?>">
                    <i class="fas fa-list"></i>
                    All Tests
                    <span class="badge"><?php echo $status_counts['all']; ?></span>
                </a>
                <a href="?status=active" class="filter-pill <?php echo $filter_status === 'active' ? 'active' : ''; ?>">
                    <i class="fas fa-check-circle"></i>
                    Active
                    <span class="badge"><?php echo $status_counts['active']; ?></span>
                </a>
                <a href="?status=draft" class="filter-pill <?php echo $filter_status === 'draft' ? 'active' : ''; ?>">
                    <i class="fas fa-file-alt"></i>
                    Drafts
                    <span class="badge"><?php echo $status_counts['draft']; ?></span>
                </a>
            </div>

            <form method="GET" class="search-filter-grid">
                <div class="search-box">
                    <i class="fas fa-search search-icon"></i>
                    <input type="text" name="search" class="search-input" 
                           placeholder="Search tests..." 
                           value="<?php echo htmlspecialchars($search_query); ?>">
                </div>
                
                <select name="type" class="filter-select" onchange="this.form.submit()">
                    <option value="all">All Types</option>
                    <option value="mcq" <?php echo $filter_type === 'mcq' ? 'selected' : ''; ?>>MCQ</option>
                    <option value="theory" <?php echo $filter_type === 'theory' ? 'selected' : ''; ?>>Theory</option>
                    <option value="mixed" <?php echo $filter_type === 'mixed' ? 'selected' : ''; ?>>Mixed</option>
                </select>
            </form>
        </div>

        <!-- Tests Table -->
        <?php if (empty($tests)): ?>
            <div class="no-tests">
                <i class="fas fa-clipboard-list"></i>
                <h3 class="fw-bold mb-3">No tests found</h3>
                <p class="lead mb-4">Create your first test to get started</p>
                <a href="create_test.php" class="btn-create">
                    <i class="fas fa-plus-circle"></i>
                    Create New Test
                </a>
            </div>
        <?php else: ?>
            <div class="tests-table">
                <table>
                    <thead>
                        <tr>
                            <th>Test Details</th>
                            <th>Type</th>
                            <th>Status</th>
                            <th>Questions</th>
                            <th>Attempts</th>
                            <th>Deadline</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($tests as $test): 
                            $now = new DateTime();
                            $deadline = new DateTime($test['available_till']);
                            $is_expired = ($now > $deadline);
                        ?>
                        <tr>
                            <td>
                                <div class="test-title"><?php echo htmlspecialchars($test['title']); ?></div>
                                <div class="test-subject">
                                    <?php echo htmlspecialchars($test['subject_code']); ?> • 
                                    Semester <?php echo $test['semester']; ?>
                                    <?php if ($test['unit']): ?>
                                        • <?php echo htmlspecialchars($test['unit']); ?>
                                    <?php endif; ?>
                                </div>
                            </td>
                            
                            <td>
                                <span class="test-type-badge type-<?php echo $test['test_type']; ?>">
                                    <?php 
                                    if ($test['test_type'] === 'mcq') echo 'MCQ';
                                    elseif ($test['test_type'] === 'theory') echo 'Theory';
                                    else echo 'Mixed';
                                    ?>
                                </span>
                            </td>
                            
                            <td>
                                <span class="status-badge status-<?php echo $is_expired ? 'expired' : $test['status']; ?>">
                                    <?php echo $is_expired ? 'Expired' : ucfirst($test['status']); ?>
                                </span>
                            </td>
                            
                            <td>
                                <div class="stats-cell">
                                    <?php if ($test['mcq_count'] > 0): ?>
                                    <div class="stat-item">
                                        <i class="fas fa-list-check"></i>
                                        <span class="stat-value"><?php echo $test['mcq_count']; ?></span> MCQ
                                    </div>
                                    <?php endif; ?>
                                    <?php if ($test['theory_count'] > 0): ?>
                                    <div class="stat-item">
                                        <i class="fas fa-pen"></i>
                                        <span class="stat-value"><?php echo $test['theory_count']; ?></span> Theory
                                    </div>
                                    <?php endif; ?>
                                </div>
                            </td>
                            
                            <td>
                                <div class="stat-item">
                                    <i class="fas fa-users"></i>
                                    <span class="stat-value"><?php echo $test['attempt_count']; ?></span> students
                                </div>
                            </td>
                            
                            <td>
                                <div style="font-size: 0.85rem;">
                                    <?php echo date('M j, Y', strtotime($test['available_till'])); ?>
                                </div>
                            </td>
                            
                            <td>
                                <div class="actions-cell">
                                    <a href="test_results.php?id=<?php echo $test['test_id']; ?>" 
                                       class="btn-action btn-view" title="View Results">
                                        <i class="fas fa-chart-bar"></i>
                                    </a>
                                    
                                    <a href="edit_test.php?id=<?php echo $test['test_id']; ?>&tab=details" 
       class="btn-action btn-edit" title="Edit Test Details & Timing">
        <i class="fas fa-edit"></i> Edit
    </a>
    <a href="edit_test.php?id=<?php echo $test['test_id']; ?>&tab=questions" 
       class="btn-action" style="background:rgba(16,185,129,0.1);color:#10b981;" title="Edit Questions">
        <i class="fas fa-question-circle"></i>
    </a>
                                    
                                    <?php if (($test['test_type'] === 'theory' || $test['test_type'] === 'mixed') && $test['pending_check_count'] > 0): ?>
                                    <a href="check_theory.php?id=<?php echo $test['test_id']; ?>" 
                                       class="btn-action btn-check" title="Check Theory Answers">
                                        <i class="fas fa-clipboard-check"></i>
                                        <span class="pending-badge"><?php echo $test['pending_check_count']; ?></span>
                                    </a>
                                    <?php endif; ?>
                                    
                                    <a href="?toggle_status=<?php echo $test['test_id']; ?>" 
                                       class="btn-action btn-toggle" 
                                       title="<?php echo $test['status'] === 'active' ? 'Set as Draft' : 'Publish'; ?>"
                                       onclick="return confirm('Change test status?')">
                                        <i class="fas fa-<?php echo $test['status'] === 'active' ? 'pause' : 'play'; ?>"></i>
                                    </a>
                                    
                                    <a href="?delete=<?php echo $test['test_id']; ?>" 
                                       class="btn-action btn-delete" title="Delete Test"
                                       onclick="return confirm('Delete this test? This cannot be undone!')">
                                        <i class="fas fa-trash"></i>
                                    </a>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>