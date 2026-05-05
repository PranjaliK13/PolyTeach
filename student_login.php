<?php
error_reporting(E_ALL);
ini_set('display_errors', 1);
session_start();

require_once "../config.php";

$error = "";

if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST['login_type']) && $_POST['login_type'] === 'email') {
    $email    = strtolower(trim($_POST['email']));
    $password = trim($_POST['password']);

    $stmt = $conn->prepare("SELECT student_id, full_name, password FROM students WHERE email=? LIMIT 1");
    if (!$stmt) { die("Query prepare failed"); }
    $stmt->bind_param("s", $email);
    $stmt->execute();
    $res = $stmt->get_result();

    if ($res->num_rows === 1) {
        $row = $res->fetch_assoc();
        if ($password === $row['password']) {
            session_regenerate_id(true);
            $_SESSION['student_id']   = $row['student_id'];
            $_SESSION['student_name'] = $row['full_name'];
            $_SESSION['user_role']    = 'student';
            header("Location: dashboard.php");
            exit;
        } else {
            $error = "Invalid email or password";
        }
    } else {
        $error = "No account found with this email";
    }
}

if (isset($_GET['msg'])) {
    $error = htmlspecialchars($_GET['msg']);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Student Portal | PolyTeach</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
<link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@300;400;500;600;700&family=Playfair+Display:wght@700&display=swap" rel="stylesheet">
<style>
:root {
    --primary:       #4b6cb7;
    --primary-dark:  #182848;
    --secondary:     #3a54a2;
    --bg:            #f5f6fa;
    --card-bg:       #ffffff;
    --text-primary:  #1e1e1e;
    --text-secondary:#555555;
    --border:        #e0e0e0;
    --success:       #4caf50;
    --danger:        #e53935;
    --warning:       #FFD700;
    --purple-soft:   #ede9ff;
    --purple-mid:    #c5b8ff;
}

* { box-sizing: border-box; margin: 0; padding: 0; }

body {
    font-family: 'DM Sans', sans-serif;
    min-height: 100vh;
    background: var(--bg);
    display: flex;
    align-items: stretch;
    overflow: hidden;
}

/* ── LEFT PANEL ── */
.left-panel {
    width: 48%;
    background: linear-gradient(145deg, var(--primary-dark) 0%, var(--primary) 60%, #6b8dd6 100%);
    display: flex;
    flex-direction: column;
    justify-content: space-between;
    padding: 48px 52px;
    position: relative;
    overflow: hidden;
}

/* decorative blobs */
.left-panel::before {
    content: '';
    position: absolute;
    width: 380px; height: 380px;
    background: rgba(255,255,255,0.06);
    border-radius: 50%;
    top: -100px; right: -120px;
}
.left-panel::after {
    content: '';
    position: absolute;
    width: 260px; height: 260px;
    background: rgba(255,255,255,0.05);
    border-radius: 50%;
    bottom: -80px; left: -60px;
}

.brand {
    display: flex;
    align-items: center;
    gap: 14px;
    text-decoration: none;
    z-index: 2;
}
.brand-logo {
    width: 46px; height: 46px;
    border-radius: 14px;
    object-fit: cover;
    border: 2px solid rgba(255,255,255,0.3);
    box-shadow: 0 4px 20px rgba(0,0,0,0.2);
}
.brand-name {
    font-family: 'Playfair Display', serif;
    font-size: 24px;
    color: white;
    letter-spacing: 0.3px;
}

.panel-hero {
    z-index: 2;
}
.panel-hero h2 {
    font-family: 'Playfair Display', serif;
    font-size: 38px;
    color: white;
    line-height: 1.25;
    margin-bottom: 16px;
}
.panel-hero p {
    font-size: 15px;
    color: rgba(255,255,255,0.65);
    line-height: 1.7;
    max-width: 340px;
}

.panel-stats {
    display: flex;
    gap: 28px;
    z-index: 2;
}
.stat-item {
    background: rgba(255,255,255,0.1);
    border: 1px solid rgba(255,255,255,0.15);
    border-radius: 16px;
    padding: 16px 22px;
    backdrop-filter: blur(8px);
}
.stat-num {
    font-size: 22px;
    font-weight: 700;
    color: white;
    line-height: 1;
}
.stat-label {
    font-size: 12px;
    color: rgba(255,255,255,0.55);
    margin-top: 4px;
}

/* floating card decoration */
.float-card {
    position: absolute;
    background: rgba(255,255,255,0.1);
    border: 1px solid rgba(255,255,255,0.15);
    border-radius: 16px;
    padding: 14px 18px;
    backdrop-filter: blur(10px);
    display: flex;
    align-items: center;
    gap: 10px;
    z-index: 2;
    animation: floatY 4s ease-in-out infinite;
}
.float-card.card1 { top: 38%; right: 32px; animation-delay: 0s; }
.float-card.card2 { top: 55%; right: 60px; animation-delay: 1.5s; }
.float-card i { color: var(--warning); font-size: 16px; }
.float-card span { color: white; font-size: 13px; font-weight: 500; }

@keyframes floatY {
    0%, 100% { transform: translateY(0); }
    50% { transform: translateY(-10px); }
}

/* ── RIGHT PANEL ── */
.right-panel {
    flex: 1;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 40px 32px;
    background: var(--bg);
    overflow-y: auto;
}

.login-box {
    width: 100%;
    max-width: 400px;
}

.login-heading {
    margin-bottom: 32px;
}
.login-heading h1 {
    font-size: 28px;
    font-weight: 700;
    color: var(--text-primary);
    margin-bottom: 6px;
}
.login-heading p {
    font-size: 14px;
    color: var(--text-secondary);
}

/* Alert */
.alert-error {
    background: #fdecea;
    border: 1px solid #f5c6c6;
    color: var(--danger);
    border-radius: 12px;
    padding: 12px 16px;
    font-size: 14px;
    margin-bottom: 22px;
    display: flex;
    align-items: center;
    gap: 8px;
}
.alert-register {
    background: #fffde7;
    border: 1px solid #ffe082;
    color: #b8860b;
    border-radius: 12px;
    padding: 12px 16px;
    font-size: 13px;
    margin-bottom: 20px;
    text-align: center;
}
.alert-register a { color: var(--primary); font-weight: 600; }

/* Google Button */
.google-btn {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 12px;
    width: 100%;
    padding: 13px 20px;
    background: var(--card-bg);
    border: 1.5px solid var(--border);
    border-radius: 12px;
    color: var(--text-primary);
    font-size: 15px;
    font-weight: 600;
    font-family: 'DM Sans', sans-serif;
    text-decoration: none;
    transition: all 0.25s ease;
    box-shadow: 0 2px 8px rgba(0,0,0,0.06);
    margin-bottom: 20px;
    cursor: pointer;
}
.google-btn:hover {
    border-color: var(--primary);
    box-shadow: 0 4px 18px rgba(75,108,183,0.15);
    transform: translateY(-1px);
    color: var(--text-primary);
}
.google-icon { width: 20px; height: 20px; }

/* Divider */
.divider {
    display: flex;
    align-items: center;
    gap: 12px;
    margin: 20px 0;
}
.divider::before, .divider::after {
    content: '';
    flex: 1;
    height: 1px;
    background: var(--border);
}
.divider span {
    color: #aaa;
    font-size: 12px;
    font-weight: 500;
    white-space: nowrap;
}

/* Form */
.form-group { margin-bottom: 16px; }
.form-group label {
    display: block;
    font-size: 13px;
    font-weight: 600;
    color: var(--text-primary);
    margin-bottom: 7px;
}
.input-wrapper { position: relative; }
.input-icon {
    position: absolute;
    left: 14px; top: 50%;
    transform: translateY(-50%);
    color: #bbb;
    font-size: 14px;
    pointer-events: none;
}
.form-input {
    width: 100%;
    padding: 12px 16px 12px 42px;
    background: var(--card-bg);
    border: 1.5px solid var(--border);
    border-radius: 12px;
    color: var(--text-primary);
    font-size: 14px;
    font-family: 'DM Sans', sans-serif;
    transition: all 0.25s;
    outline: none;
}
.form-input::placeholder { color: #bbb; }
.form-input:focus {
    border-color: var(--primary);
    box-shadow: 0 0 0 3px rgba(75,108,183,0.1);
}

.toggle-password {
    position: absolute;
    right: 13px; top: 50%;
    transform: translateY(-50%);
    color: #bbb;
    cursor: pointer;
    font-size: 14px;
    background: none;
    border: none;
    padding: 0;
    transition: color 0.2s;
}
.toggle-password:hover { color: var(--primary); }

/* Submit */
.btn-login {
    width: 100%;
    padding: 13px;
    background: linear-gradient(135deg, var(--primary) 0%, var(--primary-dark) 100%);
    border: none;
    border-radius: 12px;
    color: white;
    font-size: 15px;
    font-weight: 600;
    font-family: 'DM Sans', sans-serif;
    cursor: pointer;
    transition: all 0.3s ease;
    box-shadow: 0 4px 18px rgba(75,108,183,0.3);
    margin-top: 4px;
}
.btn-login:hover {
    transform: translateY(-2px);
    box-shadow: 0 8px 28px rgba(75,108,183,0.4);
}
.btn-login:active { transform: translateY(0); }

.footer-row {
    display: flex;
    justify-content: center;
    margin-top: 18px;
}
.footer-link {
    font-size: 13px;
    color: var(--text-secondary);
    text-decoration: none;
    transition: color 0.2s;
}
.footer-link:hover { color: var(--primary); }

/* ── RESPONSIVE ── */
@media (max-width: 768px) {
    body { flex-direction: column; overflow: auto; }
    .left-panel {
        width: 100%;
        padding: 36px 28px 40px;
        min-height: auto;
    }
    .panel-hero h2 { font-size: 28px; }
    .float-card { display: none; }
    .panel-stats { flex-wrap: wrap; gap: 12px; }
    .right-panel { padding: 32px 24px 48px; }
}
</style>
</head>
<body>

<!-- ── LEFT PANEL ── -->
<div class="left-panel">
    <a href="../index.php" class="brand">
        <img src="logo.jpeg" alt="PolyTeach" class="brand-logo">
        <span class="brand-name">PolyTeach</span>
    </a>

    <div class="panel-hero">
        <h2>Learn Smarter,<br>Grow Faster.</h2>
        <p>Your all-in-one platform for lectures, materials, tests, and personalized learning — built for polytechnic students.</p>
    </div>

    <div class="panel-stats">
        <div class="stat-item">
            <div class="stat-num">5</div>
            <div class="stat-label">Branches</div>
        </div>
        <div class="stat-item">
            <div class="stat-num">140+</div>
            <div class="stat-label">Subjects</div>
        </div>
        <div class="stat-item">
            <div class="stat-num">6</div>
            <div class="stat-label">Semesters</div>
        </div>
    </div>

    <!-- floating decoration cards -->
    <div class="float-card card1">
        <i class="fa-solid fa-star"></i>
        <span>Test Results Live</span>
    </div>
    <div class="float-card card2">
        <i class="fa-solid fa-bolt"></i>
        <span>Instant Feedback</span>
    </div>
</div>

<!-- ── RIGHT PANEL ── -->
<div class="right-panel">
    <div class="login-box">

        <div class="login-heading">
            <h1>Welcome back 👋</h1>
            <p>Sign in to your student account</p>
        </div>

        <?php if (!empty($error)): ?>
            <div class="alert-error">
                <i class="fa-solid fa-circle-exclamation"></i>
                <?= $error ?>
            </div>
        <?php endif; ?>

        <?php if (isset($_GET['show_register'])): ?>
            <div class="alert-register">
                <i class="fa-solid fa-user-plus me-1"></i>
                Not registered yet? <a href="student_register.php">Create an account</a>
            </div>
        <?php endif; ?>

        <!-- Google Login -->
        <a href="student-google-login.php" class="google-btn">
            <img src="https://developers.google.com/identity/images/g-logo.png" alt="Google" class="google-icon">
            Continue with Google
        </a>

        <div class="divider"><span>or sign in with email</span></div>

        <!-- Email Login -->
        <form method="POST" autocomplete="off">
            <input type="hidden" name="login_type" value="email">

            <div class="form-group">
                <label>Email Address</label>
                <div class="input-wrapper">
                    <i class="fa-solid fa-envelope input-icon"></i>
                    <input type="email" name="email" class="form-input"
                           placeholder="you@example.com" required
                           value="<?= isset($_POST['email']) ? htmlspecialchars($_POST['email']) : '' ?>">
                </div>
            </div>

            <div class="form-group">
                <label>Password</label>
                <div class="input-wrapper">
                    <i class="fa-solid fa-lock input-icon"></i>
                    <input type="password" name="password" id="passwordField"
                           class="form-input" placeholder="Enter your password" required>
                    <button type="button" class="toggle-password" onclick="togglePassword()">
                        <i class="fa-solid fa-eye" id="eyeIcon"></i>
                    </button>
                </div>
            </div>

            <button type="submit" class="btn-login">
                <i class="fa-solid fa-arrow-right-to-bracket me-2"></i>Sign In
            </button>
        </form>

        <div class="footer-row">
            <a href="forgot-password.php?role=student" class="footer-link">
                <i class="fa-solid fa-key me-1"></i>Forgot Password?
            </a>
        </div>

    </div>
</div>

<script>
function togglePassword() {
    const field = document.getElementById('passwordField');
    const icon  = document.getElementById('eyeIcon');
    if (field.type === 'password') {
        field.type = 'text';
        icon.classList.replace('fa-eye', 'fa-eye-slash');
    } else {
        field.type = 'password';
        icon.classList.replace('fa-eye-slash', 'fa-eye');
    }
}
</script>
</body>
</html>