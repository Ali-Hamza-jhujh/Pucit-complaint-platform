<?php
/**
 * notifications.php
 * Handles marking in-app notifications as read and safely redirecting.
 */
require_once __DIR__ . '/db.php';
require_login();

$user_id = (int)($_SESSION['user_id'] ?? 0);
$fallback = (($_SESSION['user_role'] ?? '') === 'admin') ? 'admin/index.php' : 'home.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && verify_csrf($_POST['csrf_token'] ?? '') && $conn && !$conn->connect_error) {
    if (isset($_POST['mark_all_read'])) {
        $stmt = $conn->prepare("UPDATE notifications SET is_read = 1 WHERE user_id = ? AND is_read = 0");
        if ($stmt) {
            $stmt->bind_param('i', $user_id);
            $stmt->execute();
            $stmt->close();
        }
        $ret = trim($_POST['return_to'] ?? $fallback);
        if ($ret === '' || strpos($ret, '://') !== false || strpos($ret, '//') === 0) {
            $ret = $fallback;
        }
        header("Location: {$ret}");
        exit();
    }

    if (isset($_POST['open_notification'])) {
        $nid = intval($_POST['notif_id'] ?? 0);
        if ($nid > 0) {
            $stmt = $conn->prepare("UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ?");
            if ($stmt) {
                $stmt->bind_param('ii', $nid, $user_id);
                $stmt->execute();
                $stmt->close();
            }
        }
        $target = trim($_POST['target_link'] ?? $fallback);
        if ($target === '' || strpos($target, '://') !== false || strpos($target, '//') === 0) {
            $target = $fallback;
        }
        header("Location: {$target}");
        exit();
    }
}

header("Location: {$fallback}");
exit();
