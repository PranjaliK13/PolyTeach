<?php
session_start();
require_once __DIR__ . "/../config.php";

if (isset($_SESSION['admin_name'])) {
    header("Location: dashboard.php");
    exit;
}

$err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = mysqli_real_escape_string($conn, trim($_POST['email'] ?? ''));
    $password = trim($_POST['password'] ?? '');

    if ($username === '' || $password === '') {
        $err = "Please enter email and password.";
    } else {
        $sql = "SELECT admin_id, admin_name, password FROM admin WHERE username = '$username' LIMIT 1";
        $res = mysqli_query($conn, $sql);
        if ($res && mysqli_num_rows($res) === 1) {
            $row = mysqli_fetch_assoc($res);
            if ($password === $row['password']) {
                $_SESSION['admin_id']   = $row['admin_id'];
                $_SESSION['admin_name'] = $row['admin_name'];
                header("Location: dashboard.php");
                exit;
            } else {
                $err = "Invalid credentials.";
            }
        } else {
            $err = "Invalid credentials.";
        }
    }
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <title>Admin Login - PolyTeach</title>
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <style>
    body{font-family:Arial,Helvetica,sans-serif;background:#f5f7fb;display:flex;align-items:center;justify-content:center;height:100vh;margin:0}
    .card{background:#fff;padding:24px;border-radius:8px;box-shadow:0 6px 18px rgba(0,0,0,0.08);width:360px}
    h2{margin:0 0 12px;font-size:20px;color:#333}
    .input{width:100%;padding:10px;margin:8px 0;border:1px solid #ddd;border-radius:4px}
    .btn{width:100%;padding:10px;background:#1E88E5;color:#fff;border:none;border-radius:4px;cursor:pointer}
    .err{color:#b00020;margin:8px 0}
    .muted{font-size:13px;color:#666;margin-top:10px}
  </style>
</head>
<body>
  <div class="card">
    <h2>Admin Login</h2>

    <?php if ($err): ?>
      <div class="err"><?=htmlspecialchars($err)?></div>
    <?php endif; ?>

    <form method="post" action="">
      <input class="input" type="email" name="email" placeholder="Email" required>
      <input class="input" type="password" name="password" placeholder="Password" required>
      <button class="btn" type="submit">Sign in</button>
    </form>

    <div class="muted">Use the admin account you seeded in DB (change password later).</div>
  </div>
</body>
</html>
