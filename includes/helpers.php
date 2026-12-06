<?php
/**
 * includes/helpers.php
 * Shared domain helpers: departments, in-app notifications, multi-image uploads, CSV export.
 * Loaded automatically by db.php.
 */

if (!defined('APP_NAME')) {
    require_once __DIR__ . '/../config.php';
}

if (!function_exists('get_departments')) {
    function get_departments(): array {
        return [
            'General Administration',
            'IT & Computer Labs',
            'Network & Wi-Fi',
            'Facilities & Maintenance',
            'Academics & Examination',
            'Library Services',
            'Accounts & Finance',
            'Student Affairs & Cafeteria',
        ];
    }
}

if (!function_exists('default_dept_for_category')) {
    function default_dept_for_category(string $category): string {
        $c = strtolower($category);
        if (strpos($c, 'lab') !== false || strpos($c, 'computer') !== false) return 'IT & Computer Labs';
        if (strpos($c, 'wi-fi') !== false || strpos($c, 'wifi') !== false || strpos($c, 'internet') !== false) return 'Network & Wi-Fi';
        if (strpos($c, 'projector') !== false || strpos($c, 'air conditioning') !== false || strpos($c, 'electric') !== false) return 'Facilities & Maintenance';
        if (strpos($c, 'exam') !== false || strpos($c, 'faculty') !== false || strpos($c, 'academic') !== false) return 'Academics & Examination';
        if (strpos($c, 'library') !== false) return 'Library Services';
        if (strpos($c, 'fee') !== false || strpos($c, 'finance') !== false) return 'Accounts & Finance';
        if (strpos($c, 'cafeteria') !== false || strpos($c, 'clean') !== false) return 'Student Affairs & Cafeteria';
        return 'General Administration';
    }
}

if (!function_exists('create_notification')) {
    function create_notification(int $user_id, ?int $complaint_id, string $title, string $message, string $link = 'home.php'): void {
        global $conn;
        if (!$conn || $conn->connect_error || $user_id <= 0) return;

        $title   = mb_strimwidth($title, 0, 155, '...');
        $message = mb_strimwidth($message, 0, 250, '...');
        $stmt = $conn->prepare("INSERT INTO notifications (user_id, complaint_id, title, message, link) VALUES (?, ?, ?, ?, ?)");
        if ($stmt) {
            $stmt->bind_param('iisss', $user_id, $complaint_id, $title, $message, $link);
            @$stmt->execute();
            $stmt->close();
        }
    }
}

if (!function_exists('notify_all_admins')) {
    function notify_all_admins(?int $complaint_id, string $title, string $message, string $link = 'admin/index.php'): void {
        global $conn;
        if (!$conn || $conn->connect_error) return;

        $res = $conn->query("SELECT id FROM USERS WHERE role = 'admin' AND is_active = 1");
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                create_notification((int)$row['id'], $complaint_id, $title, $message, $link);
            }
        }
    }
}

if (!function_exists('count_unread_notifications')) {
    function count_unread_notifications(int $user_id): int {
        global $conn;
        if (!$conn || $conn->connect_error || $user_id <= 0) return 0;

        $stmt = $conn->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0");
        if (!$stmt) return 0;
        $stmt->bind_param('i', $user_id);
        $stmt->execute();
        $stmt->bind_result($cnt);
        $stmt->fetch();
        $stmt->close();
        return (int)($cnt ?? 0);
    }
}

if (!function_exists('get_notifications_for_user')) {
    function get_notifications_for_user(int $user_id, int $limit = 10): array {
        global $conn;
        if (!$conn || $conn->connect_error || $user_id <= 0) return [];

        $items = [];
        $stmt = $conn->prepare("SELECT id, complaint_id, title, message, link, is_read, created_at FROM notifications WHERE user_id = ? ORDER BY is_read ASC, id DESC LIMIT ?");
        if ($stmt) {
            $stmt->bind_param('ii', $user_id, $limit);
            $stmt->execute();
            $res = $stmt->get_result();
            while ($r = $res->fetch_assoc()) {
                $items[] = $r;
            }
            $stmt->close();
        }
        return $items;
    }
}

if (!function_exists('render_notification_bell')) {
    /**
     * Renders the navbar notification bell dropdown and its toggle script.
     * $base_prefix is '' on root pages and '../' inside admin/.
     */
    function render_notification_bell(int $user_id, string $base_prefix = ''): string {
        $unread = count_unread_notifications($user_id);
        $items  = get_notifications_for_user($user_id, 8);
        $csrf   = htmlspecialchars($_SESSION['csrf_token'] ?? '');
        $action = htmlspecialchars($base_prefix . 'notifications.php');
        $return_to = htmlspecialchars($_SERVER['REQUEST_URI'] ?? ($base_prefix . 'home.php'));

        ob_start();
        ?>
        <div class="notif-wrap" id="notif-wrap">
            <button type="button" class="btn-notif" id="notif-bell-btn" onclick="toggleNotifMenu(event)" title="Notifications">
                <svg width="17" height="17" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9" />
                </svg>
                <?php if ($unread > 0): ?>
                    <span class="notif-badge"><?= $unread > 99 ? '99+' : $unread ?></span>
                <?php endif; ?>
            </button>
            <div class="notif-dropdown" id="notif-dropdown">
                <div class="notif-header">
                    <span>Notifications <?= $unread > 0 ? "({$unread} unread)" : '' ?></span>
                    <?php if ($unread > 0): ?>
                        <form method="POST" action="<?= $action ?>" style="margin:0;">
                            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                            <input type="hidden" name="return_to" value="<?= $return_to ?>">
                            <button type="submit" name="mark_all_read" class="notif-mark-all">Mark all read</button>
                        </form>
                    <?php endif; ?>
                </div>
                <div class="notif-list">
                    <?php if (empty($items)): ?>
                        <div class="notif-empty">You're all caught up! No notifications yet.</div>
                    <?php else: ?>
                        <?php foreach ($items as $n): ?>
                            <form method="POST" action="<?= $action ?>" style="margin:0;">
                                <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                                <input type="hidden" name="notif_id" value="<?= (int)$n['id'] ?>">
                                <input type="hidden" name="target_link" value="<?= htmlspecialchars($base_prefix . ltrim($n['link'], '/')) ?>">
                                <button type="submit" name="open_notification" class="notif-item <?= (int)$n['is_read'] === 0 ? 'unread' : '' ?>">
                                    <div class="notif-item-title"><?= htmlspecialchars($n['title']) ?></div>
                                    <div class="notif-item-msg"><?= htmlspecialchars($n['message']) ?></div>
                                    <div class="notif-item-time"><?= date('M d, h:i A', strtotime($n['created_at'])) ?></div>
                                </button>
                            </form>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <script>
        function toggleNotifMenu(e) {
            e.stopPropagation();
            var dd = document.getElementById('notif-dropdown');
            if (dd) dd.classList.toggle('open');
        }
        document.addEventListener('click', function(e) {
            var wrap = document.getElementById('notif-wrap');
            var dd = document.getElementById('notif-dropdown');
            if (wrap && dd && !wrap.contains(e.target)) {
                dd.classList.remove('open');
            }
        });
        </script>
        <?php
        return ob_get_clean();
    }
}

if (!function_exists('process_uploaded_images')) {
    /**
     * Validates and stores up to $max_count uploaded images from a multi-file input.
     * Supports both single-file (`$_FILES['image']`) and multi-file (`$_FILES['images']`).
     */
    function process_uploaded_images(array $files, int $max_count = 4): array {
        $uploaded = [];
        $names = is_array($files['name']) ? $files['name'] : [$files['name']];
        $tmps  = is_array($files['tmp_name']) ? $files['tmp_name'] : [$files['tmp_name']];
        $errs  = is_array($files['error']) ? $files['error'] : [$files['error']];
        $sizes = is_array($files['size']) ? $files['size'] : [$files['size']];

        $selected = 0;
        foreach ($errs as $err) {
            if ($err !== UPLOAD_ERR_NO_FILE) $selected++;
        }
        if ($selected === 0) {
            return ['files' => [], 'error' => ''];
        }
        if ($selected > $max_count) {
            return ['files' => [], 'error' => "You can attach a maximum of {$max_count} images per complaint."];
        }

        if (!is_dir(UPLOAD_DIR)) {
            @mkdir(UPLOAD_DIR, 0775, true);
        }

        for ($i = 0; $i < count($names); $i++) {
            $err = $errs[$i] ?? UPLOAD_ERR_NO_FILE;
            if ($err === UPLOAD_ERR_NO_FILE) continue;
            if ($err !== UPLOAD_ERR_OK) {
                return ['files' => $uploaded, 'error' => 'One of the selected images failed to upload.'];
            }

            $tmp_name  = $tmps[$i];
            $orig_name = basename((string)$names[$i]);
            $file_size = (int)$sizes[$i];
            $mime_type = @mime_content_type($tmp_name) ?: '';
            $ext       = strtolower(pathinfo($orig_name, PATHINFO_EXTENSION));

            if (!in_array($mime_type, ALLOWED_MIME_TYPES, true) || !in_array($ext, ALLOWED_EXTENSIONS, true)) {
                return ['files' => $uploaded, 'error' => "Invalid image type ({$orig_name}). Allowed: jpg, jpeg, png, webp."];
            }
            if ($file_size > UPLOAD_MAX_SIZE) {
                return ['files' => $uploaded, 'error' => "Image '{$orig_name}' exceeds maximum size of " . (UPLOAD_MAX_SIZE / 1024 / 1024) . " MB."];
            }

            $new_name = bin2hex(random_bytes(16)) . '.' . $ext;
            $dest     = UPLOAD_DIR . $new_name;
            if (!move_uploaded_file($tmp_name, $dest)) {
                return ['files' => $uploaded, 'error' => "Failed to store uploaded image '{$orig_name}'."];
            }

            $uploaded[] = [
                'file_path'     => UPLOAD_WEB_PATH . $new_name,
                'original_name' => $orig_name,
                'file_size'     => $file_size,
                'mime_type'     => $mime_type,
            ];
        }

        return ['files' => $uploaded, 'error' => ''];
    }
}

if (!function_exists('csv_safe_cell')) {
    function csv_safe_cell($val): string {
        $s = (string)($val ?? '');
        if ($s !== '' && preg_match('/^[=+\-@\t\r]/', $s)) {
            $s = "'" . $s;
        }
        return $s;
    }
}
