<?php
/**
 * reset_password.php
 * Self-Service 6-Digit OTP Password Reset Portal
 */
require_once "db.php";

if (is_logged_in()) {
    header("Location: " . (($_SESSION['user_role'] ?? '') === 'admin' ? 'admin/index.php' : 'home.php'));
    exit();
}

$ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
$error = "";
$success = "";

if (isset($_GET['change_email'])) {
    unset($_SESSION['reset_email'], $_SESSION['dev_reset_otp'], $_SESSION['reset_email_sent']);
    header("Location: reset_password.php");
    exit();
}

$reset_email      = $_SESSION['reset_email'] ?? '';
$dev_reset_otp    = $_SESSION['dev_reset_otp'] ?? '';
$reset_email_sent = $_SESSION['reset_email_sent'] ?? null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = $_POST['csrf_token'] ?? '';

    if (!verify_csrf($csrf)) {
        $error = "Security token expired or invalid. Please refresh and try again.";
    } elseif (isset($_POST['send_reset_otp'])) {
        $target_email = trim($_POST['email'] ?? '');
        if (!check_rate_limit($ip, 'reset_attempt', 5, 3600)) {
            $error = "Too many password reset requests. Please wait before trying again.";
        } elseif (empty($target_email) || !filter_var($target_email, FILTER_VALIDATE_EMAIL)) {
            $error = "Please enter a valid university email address.";
        } elseif (!$conn || $conn->connect_error) {
            $error = "Database connection error. Please ensure MySQL is active.";
        } else {
            $stmt = $conn->prepare("SELECT id, name, is_active FROM USERS WHERE email = ? LIMIT 1");
            if ($stmt) {
                $stmt->bind_param('s', $target_email);
                $stmt->execute();
                $res = $stmt->get_result();
                $user = $res ? $res->fetch_assoc() : null;
                $stmt->close();

                if (!$user) {
                    increment_rate_limit($ip, 'reset_attempt');
                    $error = "No account found with that email address.";
                } elseif ((int)($user['is_active'] ?? 1) === 0) {
                    $error = "This account is suspended. Please contact PUCIT administration.";
                } else {
                    increment_rate_limit($ip, 'reset_attempt');
                    $otp        = (string)random_int(100000, 999999);
                    $expires_at = date('Y-m-d H:i:s', time() + 900);

                    $upd = $conn->prepare("UPDATE USERS SET reset_otp = ?, reset_otp_expires_at = ? WHERE id = ?");
                    if ($upd) {
                        $upd->bind_param('ssi', $otp, $expires_at, $user['id']);
                        $upd->execute();
                        $upd->close();
                    }

                    $subject = "PUCIT Portal - Password Reset OTP";
                    $body = "Dear {$user['name']},\n\n"
                          . "Your 6-digit password reset verification code is:\n\n"
                          . "    {$otp}\n\n"
                          . "This code will expire in 15 minutes.\n"
                          . "If you did not request a password reset, please ignore this message.\n\n"
                          . "Regards,\nPUCIT Administration";
                    $sent = send_system_email($target_email, $subject, $body);

                    $_SESSION['reset_email']      = $target_email;
                    $_SESSION['dev_reset_otp']    = $otp;
                    $_SESSION['reset_email_sent'] = $sent;

                    $reset_email      = $target_email;
                    $dev_reset_otp    = $otp;
                    $reset_email_sent = $sent;
                    $success = "A 6-digit password reset OTP has been generated for " . htmlspecialchars($target_email) . ".";
                }
            }
        }
    } elseif (isset($_POST['resend_reset_otp']) && !empty($reset_email)) {
        if (!check_rate_limit($ip, 'reset_attempt', 5, 3600)) {
            $error = "Please wait before requesting another reset code.";
        } elseif ($conn && !$conn->connect_error) {
            $otp        = (string)random_int(100000, 999999);
            $expires_at = date('Y-m-d H:i:s', time() + 900);
            $upd = $conn->prepare("UPDATE USERS SET reset_otp = ?, reset_otp_expires_at = ? WHERE email = ? AND is_active = 1");
            if ($upd) {
                $upd->bind_param('sss', $otp, $expires_at, $reset_email);
                $upd->execute();
                $affected = $upd->affected_rows;
                $upd->close();

                if ($affected > 0) {
                    increment_rate_limit($ip, 'reset_attempt');
                    $subject = "PUCIT Portal - New Password Reset OTP";
                    $body = "Your new 6-digit password reset verification code is: {$otp}\n\nThis code expires in 15 minutes.\n\nRegards,\nPUCIT Administration";
                    $sent = send_system_email($reset_email, $subject, $body);

                    $_SESSION['dev_reset_otp']    = $otp;
                    $_SESSION['reset_email_sent'] = $sent;
                    $dev_reset_otp    = $otp;
                    $reset_email_sent = $sent;
                    $success = "A fresh 6-digit reset code has been generated.";
                } else {
                    $error = "Unable to resend OTP for this account.";
                }
            }
        }
    } elseif (isset($_POST['complete_reset']) && !empty($reset_email)) {
        $code     = trim($_POST['otp_code'] ?? '');
        $new_pass = $_POST['new_password'] ?? '';
        $c_pass   = $_POST['confirm_password'] ?? '';

        if (!check_rate_limit($ip, 'reset_verify_attempt', 6, 600)) {
            $error = "Too many failed attempts. Please wait 10 minutes before trying again.";
        } elseif (empty($code) || strlen($code) !== 6 || !ctype_digit($code)) {
            $error = "Please enter a valid 6-digit OTP code.";
        } elseif (strlen($new_pass) < 6) {
            $error = "New password must be at least 6 characters long.";
        } elseif ($new_pass !== $c_pass) {
            $error = "New password and confirmation do not match.";
        } elseif (!$conn || $conn->connect_error) {
            $error = "Database connection error.";
        } else {
            $stmt = $conn->prepare("SELECT id, reset_otp, reset_otp_expires_at FROM USERS WHERE email = ? AND is_active = 1 LIMIT 1");
            if ($stmt) {
                $stmt->bind_param('s', $reset_email);
                $stmt->execute();
                $res = $stmt->get_result();
                $user = $res ? $res->fetch_assoc() : null;
                $stmt->close();

                if (!$user || empty($user['reset_otp'])) {
                    $error = "No active password reset OTP found. Please request a new code.";
                } elseif (!empty($user['reset_otp_expires_at']) && strtotime($user['reset_otp_expires_at']) < time()) {
                    $error = "Your reset OTP has expired. Please click 'Resend OTP' below.";
                } elseif (hash_equals((string)$user['reset_otp'], $code)) {
                    $hash = password_hash($new_pass, PASSWORD_DEFAULT);
                    $upd = $conn->prepare("UPDATE USERS SET password = ?, reset_otp = NULL, reset_otp_expires_at = NULL, password_reset_requested = 0, reset_requested_at = NULL, is_verified = 1 WHERE id = ?");
                    if ($upd) {
                        $upd->bind_param('si', $hash, $user['id']);
                        $upd->execute();
                        $upd->close();
                    }
                    unset($_SESSION['reset_email'], $_SESSION['dev_reset_otp'], $_SESSION['reset_email_sent']);
                    header("Location: login.php?password_reset=1");
                    exit();
                } else {
                    increment_rate_limit($ip, 'reset_verify_attempt');
                    $error = "Invalid OTP code. Please try again.";
                }
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reset Password — PUCIT Complaint Portal</title>
    <link rel="icon" type="image/svg+xml" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='%230e2a47'><path d='M12 3L1 9L12 15L21 10.09V17H23V9M5 13.18V17.18C5 19.94 8.13 22 12 22C15.87 22 19 19.94 19 17.18V13.18L12 17L5 13.18Z'/></svg>">
    <link rel="stylesheet" href="style.css?v=<?= filemtime(__DIR__ . '/style.css') ?>">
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
            <h1 class="brand-title">PUCIT Portal</h1>
            <p class="brand-subtitle">Punjab University College of Information Technology</p>
            <h2 class="auth-card-title">Self-Service Password Reset</h2>
            <p class="auth-card-desc">
                <?php if (empty($reset_email)): ?>
                    Enter your official university email to receive a 6-digit reset OTP
                <?php else: ?>
                    Enter the 6-digit OTP sent to <strong style="color:var(--primary);"><?= htmlspecialchars($reset_email) ?></strong>
                <?php endif; ?>
            </p>
        </div>

        <?php if (!empty($error)): ?>
            <div class="alert alert-danger"><span><?= htmlspecialchars($error) ?></span></div>
        <?php endif; ?>
        <?php if (!empty($success)): ?>
            <div class="alert alert-success"><span><?= htmlspecialchars($success) ?></span></div>
        <?php endif; ?>

        <?php if (APP_ENV === 'development' && !empty($reset_email) && !empty($dev_reset_otp)): ?>
            <div class="alert alert-info" style="font-size:13px; margin-bottom:18px; display:block;">
                💡 <strong>Development Mode Reset OTP:</strong>
                <?= $reset_email_sent === false ? 'Logged locally to <code>logs/emails.log</code>.' : 'Emailed and mirrored here for local testing:' ?>
                <div style="margin-top:6px; font-size:18px; font-weight:800; letter-spacing:4px; color:var(--primary);">
                    <?= htmlspecialchars($dev_reset_otp) ?>
                </div>
            </div>
        <?php endif; ?>

        <?php if (empty($reset_email)): ?>
            <form method="POST" action="reset_password.php">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
                <div class="form-group">
                    <label class="form-label" for="email">Registered University Email</label>
                    <input type="email" name="email" id="email" class="form-control" style="padding-left:14px;" placeholder="e.g. bsef22m001@pucit.edu.pk" required autofocus>
                </div>
                <button type="submit" name="send_reset_otp" class="btn btn-primary btn-block">Send 6-Digit Reset OTP</button>
            </form>
        <?php else: ?>
            <form method="POST" action="reset_password.php" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
                <div class="form-group">
                    <label class="form-label" for="otp_code">6-Digit OTP Code</label>
                    <input type="text" name="otp_code" id="otp_code" class="form-control" style="padding-left:14px; letter-spacing:4px; font-weight:700; font-size:18px; text-align:center;" maxlength="6" inputmode="numeric" pattern="\d{6}" placeholder="e.g. 482910" required autofocus>
                </div>
                <div class="form-group">
                    <label class="form-label" for="new_password">New Password</label>
                    <div class="input-container">
                        <input type="password" name="new_password" id="new_password" class="form-control" style="padding-left:14px;" placeholder="Minimum 6 characters" required>
                        <button type="button" class="toggle-password" onclick="togglePassVisibility('new_password', this)" title="Show/Hide Password">
                            <svg width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" /><path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z" /></svg>
                        </button>
                    </div>
                </div>
                <div class="form-group">
                    <label class="form-label" for="confirm_password">Confirm New Password</label>
                    <div class="input-container">
                        <input type="password" name="confirm_password" id="confirm_password" class="form-control" style="padding-left:14px;" placeholder="Re-enter new password" required>
                        <button type="button" class="toggle-password" onclick="togglePassVisibility('confirm_password', this)" title="Show/Hide Password">
                            <svg width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" /><path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z" /></svg>
                        </button>
                    </div>
                </div>
                <button type="submit" name="complete_reset" class="btn btn-primary btn-block">Reset Password &amp; Sign In</button>
            </form>

            <form method="POST" action="reset_password.php" style="margin-top:14px; text-align:center;">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
                <button type="submit" name="resend_reset_otp" style="background:none; border:none; color:var(--secondary); font-weight:600; cursor:pointer; text-decoration:underline; font-size:13px;">
                    Didn't receive the OTP? Resend code
                </button>
            </form>
        <?php endif; ?>

        <div class="auth-footer">
            <?php if (!empty($reset_email)): ?>
                <a href="reset_password.php?change_email=1">Use a different email</a> &middot;
            <?php endif; ?>
            <a href="login.php">Back to Sign In</a>
        </div>
    </div>

    <div class="site-copy">
        &copy; <?= date("Y") ?> PUCIT - Punjab University College of Information Technology
    </div>
</div>

<script>
function togglePassVisibility(inputId, btn) {
    const input = document.getElementById(inputId);
    if (input.type === "password") {
        input.type = "text";
        btn.style.color = "var(--secondary)";
    } else {
        input.type = "password";
        btn.style.color = "var(--text-muted)";
    }
}
</script>
</body>
</html>
