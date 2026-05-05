<?php
error_reporting(E_ALL);
ini_set('display_errors', 1);
session_start();

$conn = new mysqli("localhost", "root", "root", "polyteach_db");
if ($conn->connect_error) {
    die("Database connection failed: " . $conn->connect_error);
}

$error = "";

if (isset($_POST['login'])) {
    $email    = trim(strtolower($_POST['email']));
    $password = $_POST['password'];

    $stmt = $conn->prepare("SELECT teacher_id, full_name, email, password FROM teachers WHERE email = ? LIMIT 1");
    if ($stmt) {
        $stmt->bind_param("s", $email);
        $stmt->execute();
        $result = $stmt->get_result();
        if ($result->num_rows === 1) {
            $row = $result->fetch_assoc();
            if ($password === $row['password']) {
                $_SESSION['teacher_id']   = $row['teacher_id'];
                $_SESSION['teacher_name'] = $row['full_name'];
                $_SESSION['user_role']    = 'teacher';
                header("Location: teacher_dashboard.php");
                exit;
            } else {
                $error = "Invalid email or password";
            }
        } else {
            $error = "No teacher account found";
        }
        $stmt->close();
    }
}

if (isset($_GET['msg'])) {
    $error = htmlspecialchars($_GET['msg']);
}

$conn->close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Teacher Portal | PolyTeach</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
<link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@300;400;500;600;700&family=Playfair+Display:wght@700&display=swap" rel="stylesheet">
<style>
/* ══════════════════════════════════════════
   POLYTEACH COLOUR PALETTE
   Lilac Blue  #B7C3E8
   Solid Blue  #BEA2D7
   Sailing     #4569AD
   Dive        #1F3F74
   Deep Sea    #14366D
   Night Time  #081F44
══════════════════════════════════════════ */
:root {
    --lilac:         #B7C3E8;
    --solid:         #BEA2D7;
    --sailing:       #4569AD;
    --dive:          #1F3F74;
    --deepsea:       #14366D;
    --night:         #081F44;

    --primary:       #4569AD;
    --primary-dark:  #081F44;

    --bg:            #f2f5fb;
    --card-bg:       #ffffff;
    --text-primary:  #0d1b3e;
    --text-secondary:#5a6e99;
    --border:        rgba(69,105,173,0.15);
    --danger:        #f43f5e;
    --warning:       #f59e0b;
    --amber:         #f59e0b;
    --emerald:       #10b981;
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
    background: linear-gradient(145deg, var(--night) 0%, var(--dive) 55%, var(--sailing) 100%);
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
    background: rgba(183,195,232,0.07);
    border-radius: 50%;
    top: -100px; right: -120px;
}
.left-panel::after {
    content: '';
    position: absolute;
    width: 260px; height: 260px;
    background: rgba(190,162,215,0.06);
    border-radius: 50%;
    bottom: -80px; left: -60px;
}
/* extra lilac orb */
.left-panel .orb {
    position: absolute;
    width: 180px; height: 180px;
    background: radial-gradient(circle, rgba(183,195,232,0.12) 0%, transparent 70%);
    border-radius: 50%;
    top: 42%; left: 20%;
    pointer-events: none;
    animation: orbFloat 6s ease-in-out infinite;
}
@keyframes orbFloat {
    0%,100% { transform: translateY(0) scale(1); opacity: .7; }
    50%      { transform: translateY(-14px) scale(1.08); opacity: 1; }
}
/* top shimmer line */
.left-panel .shimmer {
    position: absolute;
    top: 0; left: 0; right: 0;
    height: 3px;
    background: linear-gradient(90deg, transparent, rgba(183,195,232,0.8), transparent);
    animation: shimmer 3s infinite;
}
@keyframes shimmer { 0%{transform:translateX(-100%)} 100%{transform:translateX(100%)} }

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
    border: 2px solid rgba(183,195,232,0.25);
    box-shadow: 0 4px 20px rgba(0,0,0,0.25);
}
.brand-name {
    font-family: 'Playfair Display', serif;
    font-size: 24px;
    color: white;
    letter-spacing: 0.3px;
}

.panel-hero { z-index: 2; }
.panel-hero h2 {
    font-family: 'Playfair Display', serif;
    font-size: 38px;
    color: white;
    line-height: 1.25;
    margin-bottom: 16px;
}
.panel-hero p {
    font-size: 15px;
    color: rgba(183,195,232,0.65);
    line-height: 1.7;
    max-width: 340px;
}

/* role badge */
.role-badge {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    background: rgba(183,195,232,0.12);
    border: 1px solid rgba(183,195,232,0.22);
    color: var(--lilac);
    font-size: 11px;
    font-weight: 700;
    padding: 5px 14px;
    border-radius: 20px;
    margin-bottom: 18px;
    letter-spacing: .5px;
    text-transform: uppercase;
}

.panel-stats {
    display: flex;
    gap: 20px;
    z-index: 2;
}
.stat-item {
    background: rgba(183,195,232,0.10);
    border: 1px solid rgba(183,195,232,0.18);
    border-radius: 16px;
    padding: 16px 20px;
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
    color: rgba(183,195,232,0.55);
    margin-top: 4px;
}

/* floating card decoration */
.float-card {
    position: absolute;
    background: rgba(183,195,232,0.10);
    border: 1px solid rgba(183,195,232,0.18);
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
    50%       { transform: translateY(-10px); }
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

.login-heading { margin-bottom: 32px; }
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
    background: rgba(69,105,173,0.06);
    border: 1px solid rgba(69,105,173,0.18);
    color: var(--sailing);
    border-radius: 12px;
    padding: 12px 16px;
    font-size: 13px;
    margin-bottom: 20px;
    text-align: center;
}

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
    box-shadow: 0 2px 8px rgba(20,54,109,0.07);
    margin-bottom: 20px;
    cursor: pointer;
}
.google-btn:hover {
    border-color: var(--sailing);
    box-shadow: 0 4px 18px rgba(69,105,173,0.15);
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
    color: var(--text-secondary);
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
    border-color: var(--sailing);
    box-shadow: 0 0 0 3px rgba(69,105,173,0.10);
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
.toggle-password:hover { color: var(--sailing); }

/* Submit */
.btn-login {
    width: 100%;
    padding: 13px;
    background: linear-gradient(135deg, var(--sailing) 0%, var(--night) 100%);
    border: none;
    border-radius: 12px;
    color: white;
    font-size: 15px;
    font-weight: 600;
    font-family: 'DM Sans', sans-serif;
    cursor: pointer;
    transition: all 0.3s ease;
    box-shadow: 0 4px 18px rgba(69,105,173,0.30);
    margin-top: 4px;
}
.btn-login:hover {
    transform: translateY(-2px);
    box-shadow: 0 8px 28px rgba(69,105,173,0.42);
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
.footer-link:hover { color: var(--sailing); }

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
    <div class="shimmer"></div>
    <div class="orb"></div>

    <a href="../index.php" class="brand">
        <img src="logo.jpeg" alt="PolyTeach" class="brand-logo">
        <span class="brand-name">PolyTeach</span>
    </a>

    <div class="panel-hero">
        <div class="role-badge"><i class="fa-solid fa-chalkboard-teacher"></i> Teacher Portal</div>
        <h2>Teach Smarter,<br>Inspire More.</h2>
        <p>Your all-in-one platform to manage classes, share materials, create tests, and track student progress — built for polytechnic educators.</p>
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

    <div class="float-card card1">
        <i class="fa-solid fa-star"></i>
        <span>Live Class Insights</span>
    </div>
    <div class="float-card card2">
        <i class="fa-solid fa-bolt"></i>
        <span>Instant Grade Reports</span>
    </div>
</div>

<!-- ── RIGHT PANEL ── -->
<div class="right-panel">
    <div class="login-box">

        <div class="login-heading">
            <h1>Welcome back 👋</h1>
            <p>Sign in to your teacher account</p>
        </div>

        <?php if (!empty($error)): ?>
            <div class="alert-error">
                <i class="fa-solid fa-circle-exclamation"></i>
                <?= $error ?>
            </div>
        <?php endif; ?>

        <?php if (isset($_GET['show_register'])): ?>
            <div class="alert-register">
                <i class="fa-solid fa-info-circle me-1"></i>
                No teacher account found. Contact admin to register.
            </div>
        <?php endif; ?>

        <!-- Google Login -->
        <a href="teacher-google-login.php" class="google-btn">
            <img src="https://developers.google.com/identity/images/g-logo.png" alt="Google" class="google-icon">
            Continue with Google
        </a>

        <div class="divider"><span>or sign in with email</span></div>

        <!-- Email Login -->
        <form method="POST" autocomplete="off">
            <div class="form-group">
                <label>Email Address</label>
                <div class="input-wrapper">
                    <i class="fa-solid fa-envelope input-icon"></i>
                    <input type="email" name="email" class="form-input"
                           placeholder="teacher@example.com" required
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

            <button type="submit" name="login" class="btn-login">
                <i class="fa-solid fa-arrow-right-to-bracket me-2"></i>Sign In
            </button>
        </form>

        <div class="footer-row">
            <a href="forgot-password.php?role=teacher" class="footer-link">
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