<?php
require_once "config.php";

// Admin details
$username = "admin";
$email = "admin@gmail.com";
$full_name = "Pranjali Katole";

// Hash the password (secure)
$password = password_hash("admin123", PASSWORD_DEFAULT);

// Insert query
$sql = "INSERT INTO admin_users (username, email, password, full_name) 
        VALUES ('$username', '$email', '$password', '$full_name')";

if ($conn->query($sql) === TRUE) {
    echo "✅ Admin inserted successfully!";
} else {
    echo "❌ Error: " . $conn->error;
}
?>
