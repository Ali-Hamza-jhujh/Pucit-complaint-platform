<?php
require_once __DIR__ . '/../db.php';

// Security check: Lock down setup if an admin already exists
$admin_exists = false;
if ($conn && !$conn->connect_error) {
    $check_admin = $conn->query("SELECT id FROM USERS WHERE role = 'admin' LIMIT 1");
    if ($check_admin && $check_admin->num_rows > 0) {
        $admin_exists = true;
    }
}

// If an admin already exists, only an authenticated admin can access or setup is locked
if ($admin_exists && (!is_logged_in() || ($_SESSION['user_role'] ?? '') !== 'admin')) {
    http_response_code(403);
    die('<!DOCTYPE html><html><head><title>Setup Locked</title><link rel="stylesheet" href="../style.css"></head><body><div class="auth-wrapper"><div class="auth-card" style="text-align:center;"><h2>🔒 Setup Locked</h2><p style="margin-top:12px;color:var(--text-secondary);">An administrator account already exists. For security reasons, this setup page has been locked.</p><div style="margin-top:20px;"><a href="../login.php" class="btn btn-primary btn-sm">Proceed to Login</a></div></div></div></body></html>');
}

$success = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf     = $_POST['csrf_token'] ?? '';
    $name     = trim($_POST['name'] ?? '');
    $email    = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';
    $c_pass   = $_POST['c_password'] ?? '';

    if (!verify_csrf($csrf)) {
        $error = 'Security token expired or invalid. Please refresh and try again.';
    } elseif (empty($name) || empty($email) || empty($password) || empty($c_pass)) {
        $error = 'All fields are required.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Invalid email address.';
    } elseif (strlen($password) < 6) {
        $error = 'Password must be at least 6 characters long.';
    } elseif ($password !== $c_pass) {
        $error = 'Passwords do not match.';
    } elseif (!$conn || $conn->connect_error) {
        $error = 'Database connection error. Please ensure MySQL is active.';
    } else {
        // Check if user already exists
        $stmt = $conn->prepare('SELECT id FROM USERS WHERE email = ? LIMIT 1');
        if ($stmt) {
            $stmt->bind_param('s', $email);
            $stmt->execute();
            $stmt->store_result();
            if ($stmt->num_rows > 0) {
                $error = 'User with this email already exists.';
            } else {
                $hash = password_hash($password, PASSWORD_DEFAULT);
                $ins = $conn->prepare("INSERT INTO USERS (name, email, password, role, is_active, is_verified) VALUES (?, ?, ?, 'admin', 1, 1)");
                if ($ins) {
                    $ins->bind_param('sss', $name, $email, $hash);
                    if ($ins->execute()) {
                        $success = 'Admin account created successfully. You can now sign in at the Login portal.';
                    } else {
                        $error = 'Database insert error: ' . htmlspecialchars($conn->error);
                    }
                    $ins->close();
                } else {
                    $error = 'Preparation error: ' . htmlspecialchars($conn->error);
                }
            }
            $stmt->close();
        } else {
            $error = 'Database error: ' . htmlspecialchars($conn->error);
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Create Admin User — PUCIT Complaint Portal</title>
    <link rel="stylesheet" href="../style.css?v=<?= filemtime(__DIR__ . '/../style.css') ?>">
</head>
<body>
<div class="auth-wrapper">
    <div class="auth-card">
        <div class="brand-header">
            <div class="brand-badge">
                <svg width="34" height="34" style="width: 34px; height: 34px; display: block;" fill="currentColor" viewBox="0 0 24 24">
                    <path d="M12 3L1 9L12 15L21 10.09V17H23V9M5 13.18V17.18C5 19.94 8.13 22 12 22C15.87 22 19 19.94 19 17.18V13.18L12 17L5 13.18Z" />
                </svg>
            </div>
            <h1 class="brand-title">PUCIT Admin Setup</h1>
            <p class="brand-subtitle">Punjab University College of Information Technology</p>
            <h2 class="auth-card-title">Create Administrator Account</h2>
        </div>

        <?php if (!empty($error)): ?>
            <div class="alert alert-danger"><span><?= htmlspecialchars($error) ?></span></div>
        <?php elseif (!empty($success)): ?>
            <div class="alert alert-success"><span><?= htmlspecialchars($success) ?></span></div>
        <?php endif; ?>

        <form method="POST" action="setup.php">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
            <div class="form-group">
                <label class="form-label" for="name">Full Name</label>
                <input type="text" name="name" id="name" class="form-control" style="padding-left:14px;" required>
            </div>
            <div class="form-group">
                <label class="form-label" for="email">Admin Email</label>
                <input type="email" name="email" id="email" class="form-control" style="padding-left:14px;" required>
            </div>
            <div class="form-group">
                <label class="form-label" for="password">Password</label>
                <input type="password" name="password" id="password" class="form-control" style="padding-left:14px;" placeholder="Minimum 6 characters" required>
            </div>
            <div class="form-group">
                <label class="form-label" for="c_password">Confirm Password</label>
                <input type="password" name="c_password" id="c_password" class="form-control" style="padding-left:14px;" required>
            </div>
            <button type="submit" class="btn btn-primary btn-block">Create Admin Account</button>
        </form>

        <div class="auth-footer">
            <a href="<?= $admin_exists ? 'index.php' : '../login.php' ?>"><?= $admin_exists ? 'Back to Admin Dashboard' : 'Proceed to Login' ?></a>
        </div>
    </div>
</div>
</body>
</html>
