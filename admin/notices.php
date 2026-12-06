<?php
/**
 * Admin — Pinned Campus Notices
 * PUCIT Complaint Portal
 *
 * Allows administrators to publish, toggle, and remove campus-wide
 * status banners displayed on the Student/Faculty dashboard.
 */
require_once __DIR__ . '/../db.php';
require_admin();

$admin_id   = (int)$_SESSION['user_id'];
$admin_name = $_SESSION['user_name'] ?? 'Admin';
$msg   = '';
$error = '';

if (!empty($_SESSION['flash_notice_msg'])) {
    $msg = $_SESSION['flash_notice_msg'];
    unset($_SESSION['flash_notice_msg']);
}
if (!empty($_SESSION['flash_notice_error'])) {
    $error = $_SESSION['flash_notice_error'];
    unset($_SESSION['flash_notice_error']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $conn && !$conn->connect_error) {
    if (!verify_csrf($_POST['csrf_token'] ?? '')) {
        $_SESSION['flash_notice_error'] = 'Security token expired or invalid. Please refresh and try again.';
    } elseif (isset($_POST['add_notice'])) {
        $title   = trim($_POST['notice_title'] ?? '');
        $message = trim($_POST['notice_message'] ?? '');
        $type    = trim($_POST['notice_type'] ?? 'info');
        if (!in_array($type, ['info', 'warning', 'success'], true)) {
            $type = 'info';
        }
        if ($title === '' || $message === '') {
            $_SESSION['flash_notice_error'] = 'Both title and message are required.';
        } else {
            $stmt = $conn->prepare("INSERT INTO campus_notices (title, message, notice_type, is_active, created_by) VALUES (?, ?, ?, 1, ?)");
            if ($stmt) {
                $stmt->bind_param('sssi', $title, $message, $type, $admin_id);
                if ($stmt->execute()) {
                    $_SESSION['flash_notice_msg'] = "Campus notice published successfully.";
                } else {
                    $_SESSION['flash_notice_error'] = "Failed to publish notice: " . htmlspecialchars($conn->error);
                }
                $stmt->close();
            }
        }
    } elseif (isset($_POST['toggle_notice'])) {
        $nid = intval($_POST['notice_id'] ?? 0);
        if ($nid > 0) {
            $stmt = $conn->prepare("UPDATE campus_notices SET is_active = NOT is_active WHERE id = ?");
            if ($stmt) {
                $stmt->bind_param('i', $nid);
                $stmt->execute();
                $stmt->close();
                $_SESSION['flash_notice_msg'] = "Notice #{$nid} visibility updated.";
            }
        }
    } elseif (isset($_POST['delete_notice'])) {
        $nid = intval($_POST['notice_id'] ?? 0);
        if ($nid > 0) {
            $stmt = $conn->prepare("DELETE FROM campus_notices WHERE id = ?");
            if ($stmt) {
                $stmt->bind_param('i', $nid);
                $stmt->execute();
                $stmt->close();
                $_SESSION['flash_notice_msg'] = "Notice #{$nid} deleted.";
            }
        }
    }

    header("Location: notices.php");
    exit();
}

$notices = [];
if ($conn && !$conn->connect_error) {
    $res = $conn->query("SELECT n.*, u.name AS author_name FROM campus_notices n LEFT JOIN USERS u ON n.created_by = u.id ORDER BY n.is_active DESC, n.id DESC");
    if ($res) {
        while ($r = $res->fetch_assoc()) {
            $notices[] = $r;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Campus Notices — PUCIT Admin</title>
    <link rel="icon" type="image/svg+xml" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='%230e2a47'><path d='M12 3L1 9L12 15L21 10.09V17H23V9M5 13.18V17.18C5 19.94 8.13 22 12 22C15.87 22 19 19.94 19 17.18V13.18L12 17L5 13.18Z'/></svg>">
    <link rel="stylesheet" href="../style.css?v=<?= filemtime(__DIR__ . '/../style.css') ?>">
</head>
<body>

    <nav class="navbar">
        <div class="nav-container">
            <a href="index.php" class="nav-brand">
                <div class="nav-logo-icon">
                    <svg width="24" height="24" style="width:24px;height:24px;" fill="currentColor" viewBox="0 0 24 24">
                        <path d="M12 3L1 9L12 15L21 10.09V17H23V9M5 13.18V17.18C5 19.94 8.13 22 12 22C15.87 22 19 19.94 19 17.18V13.18L12 17L5 13.18Z" />
                    </svg>
                </div>
                <div>
                    <div class="nav-title-text">PUCIT Admin Portal</div>
                    <div class="nav-subtitle-text">Complaint Management System</div>
                </div>
            </a>
            <div class="nav-actions">
                <div class="admin-nav-links">
                    <a href="index.php">Complaints</a>
                    <a href="categories.php">Categories</a>
                    <a href="users.php">Users</a>
                    <a href="notices.php" class="active">Notices</a>
                    <a href="logs.php">Audit Logs</a>
                </div>
                <?= render_notification_bell($admin_id, '../') ?>
                <a href="../home.php" class="btn btn-nav" title="Switch to Student / Faculty Portal">
                    <svg width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M3 12l2-2m0 0l7-7 7 7M5 10v10a1 1 0 001 1h3m10-11l2 2m-2-2v10a1 1 0 01-1 1h-3m-6 0a1 1 0 001-1v-4a1 1 0 011-1h2a1 1 0 011 1v4a1 1 0 001 1m-6 0h6" />
                    </svg>
                    <span>Campus Portal</span>
                </a>
                <div class="user-profile-badge">
                    <div class="user-avatar"><?= strtoupper(substr($admin_name, 0, 1)) ?></div>
                    <span><?= htmlspecialchars($admin_name) ?></span>
                </div>
                <a href="../logout.php" class="btn btn-logout" title="Sign out">
                    <svg width="15" height="15" style="width:15px;height:15px;" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1" />
                    </svg>
                    <span>Logout</span>
                </a>
            </div>
        </div>
    </nav>

    <div class="dashboard-container" style="margin-top: 24px;">

        <?php if (!empty($msg)): ?>
            <div class="alert alert-success"><span><?= htmlspecialchars($msg) ?></span></div>
        <?php endif; ?>
        <?php if (!empty($error)): ?>
            <div class="alert alert-danger"><span><?= htmlspecialchars($error) ?></span></div>
        <?php endif; ?>

        <!-- Publish New Notice -->
        <div class="panel" style="margin-bottom: 24px;">
            <div class="panel-header">
                <h3 class="panel-title"><span>📢 Publish Pinned Campus Notice</span></h3>
            </div>
            <div class="panel-body">
                <form method="POST" action="notices.php">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
                    <div style="display:grid; grid-template-columns: 2fr 1fr; gap:14px; margin-bottom:14px;">
                        <div class="form-group" style="margin-bottom:0;">
                            <label class="form-label" for="notice_title">Notice Headline</label>
                            <input type="text" name="notice_title" id="notice_title" class="form-control" style="padding-left:14px;" maxlength="150" placeholder="e.g. Lab 4 Maintenance Scheduled" required>
                        </div>
                        <div class="form-group" style="margin-bottom:0;">
                            <label class="form-label" for="notice_type">Banner Style</label>
                            <select name="notice_type" id="notice_type" class="form-select">
                                <option value="info">Info (Blue)</option>
                                <option value="warning">Alert / Maintenance (Amber)</option>
                                <option value="success">Resolved / Announcement (Green)</option>
                            </select>
                        </div>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="notice_message">Details</label>
                        <textarea name="notice_message" id="notice_message" class="form-control" rows="2" maxlength="500" style="padding-left:14px;" placeholder="Explain ongoing maintenance or campus-wide updates so students stay informed..." required></textarea>
                    </div>
                    <button type="submit" name="add_notice" class="btn btn-primary btn-sm">Pin Notice to Campus Portal</button>
                </form>
            </div>
        </div>

        <!-- Notices List -->
        <div class="panel">
            <div class="panel-header">
                <h3 class="panel-title"><span>📌 Manage Campus Notices</span></h3>
                <span style="font-size:13px; color:var(--text-secondary);"><?= count($notices) ?> total</span>
            </div>
            <div class="panel-body" style="padding:0;">
                <?php if (empty($notices)): ?>
                    <div class="empty-state">
                        <h4>No campus notices yet</h4>
                        <p style="font-size:13px; margin-top:4px;">Publish a pinned banner above to inform students and faculty.</p>
                    </div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="complaints-table">
                            <thead>
                                <tr>
                                    <th>#ID</th>
                                    <th>Title &amp; Message</th>
                                    <th>Type</th>
                                    <th>Status</th>
                                    <th>Posted By</th>
                                    <th>Date</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($notices as $n): ?>
                                    <tr>
                                        <td><strong>#<?= $n['id'] ?></strong></td>
                                        <td>
                                            <strong><?= htmlspecialchars($n['title']) ?></strong>
                                            <div style="font-size:12.5px; color:var(--text-secondary); margin-top:2px;"><?= htmlspecialchars($n['message']) ?></div>
                                        </td>
                                        <td>
                                            <?php
                                                $t_cls = 'badge-low';
                                                if ($n['notice_type'] === 'warning') $t_cls = 'badge-pending';
                                                if ($n['notice_type'] === 'success') $t_cls = 'badge-resolved';
                                            ?>
                                            <span class="badge <?= $t_cls ?>"><?= ucfirst(htmlspecialchars($n['notice_type'])) ?></span>
                                        </td>
                                        <td>
                                            <span class="badge <?= $n['is_active'] ? 'badge-active' : 'badge-inactive' ?>">
                                                <?= $n['is_active'] ? 'Pinned' : 'Hidden' ?>
                                            </span>
                                        </td>
                                        <td><small><?= htmlspecialchars($n['author_name'] ?? 'Admin') ?></small></td>
                                        <td><small style="color:var(--text-muted);"><?= date('M d, Y', strtotime($n['created_at'])) ?></small></td>
                                        <td>
                                            <div style="display:flex; gap:6px;">
                                                <form method="POST" action="notices.php" style="margin:0;">
                                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
                                                    <input type="hidden" name="notice_id" value="<?= $n['id'] ?>">
                                                    <button type="submit" name="toggle_notice" class="btn btn-outline btn-sm">
                                                        <?= $n['is_active'] ? 'Unpin' : 'Pin' ?>
                                                    </button>
                                                </form>
                                                <form method="POST" action="notices.php" style="margin:0;" onsubmit="return confirm('Delete notice #<?= $n['id'] ?>?');">
                                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
                                                    <input type="hidden" name="notice_id" value="<?= $n['id'] ?>">
                                                    <button type="submit" name="delete_notice" class="btn btn-outline btn-sm" style="color:var(--danger); border-color:var(--danger);">Delete</button>
                                                </form>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="site-copy" style="margin-top: 40px; margin-bottom: 20px;">
            &copy; <?= date("Y") ?> PUCIT — Admin Portal
        </div>
    </div>

</body>
</html>
