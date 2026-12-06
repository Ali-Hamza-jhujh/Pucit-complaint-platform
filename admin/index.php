<?php
/**
 * Admin Dashboard — PUCIT Complaint Portal
 *
 * Full admin panel with visual analytics, SLA overdue alerts,
 * department/staff assignment, multi-image gallery, two-way comments,
 * CSV/Print export, identity reveal, and immutable audit trail.
 */
require_once __DIR__ . '/../db.php';
require_admin();

$admin_id   = (int)$_SESSION['user_id'];
$admin_name = $_SESSION['user_name'] ?? 'Admin';

$action_msg   = '';
$action_error = '';

if (!empty($_SESSION['flash_action_msg'])) {
    $action_msg = $_SESSION['flash_action_msg'];
    unset($_SESSION['flash_action_msg']);
}
if (!empty($_SESSION['flash_action_error'])) {
    $action_error = $_SESSION['flash_action_error'];
    unset($_SESSION['flash_action_error']);
}

// Helper to preserve active filters on redirect
$build_admin_redirect = function(?int $open_ticket_id = null): string {
    $q_params = $_GET;
    unset($q_params['open_ticket']);
    if ($open_ticket_id !== null && $open_ticket_id > 0) {
        $q_params['open_ticket'] = $open_ticket_id;
    }
    $qs = http_build_query($q_params);
    return 'index.php' . ($qs ? '?' . $qs : '');
};

// ---- Handle POST Actions ----
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $conn && !$conn->connect_error) {
    if (!verify_csrf($_POST['csrf_token'] ?? '')) {
        $_SESSION['flash_action_error'] = 'Security token expired or invalid. Please refresh and try again.';
        header("Location: " . $build_admin_redirect(null));
        exit();
    }

    // 1. Admin Two-Way Comment
    if (isset($_POST['add_admin_comment'])) {
        $cid     = intval($_POST['complaint_id'] ?? 0);
        $message = trim($_POST['comment_message'] ?? '');
        if ($cid > 0 && $message !== '') {
            $chk = $conn->prepare("SELECT user_id, title FROM complaints WHERE id = ? LIMIT 1");
            if ($chk) {
                $chk->bind_param('i', $cid);
                $chk->execute();
                $res = $chk->get_result();
                $c_row = $res ? $res->fetch_assoc() : null;
                $chk->close();

                if ($c_row) {
                    $ins = $conn->prepare("INSERT INTO complaint_comments (complaint_id, user_id, message, is_admin) VALUES (?, ?, ?, 1)");
                    if ($ins) {
                        $ins->bind_param('iis', $cid, $admin_id, $message);
                        if ($ins->execute()) {
                            create_notification((int)$c_row['user_id'], $cid, "Admin Reply on Ticket #{$cid}", "{$admin_name} replied on \"{$c_row['title']}\".", "home.php?view=my&open_ticket={$cid}");
                            $_SESSION['flash_action_msg'] = "Reply posted on Ticket #{$cid}.";
                        }
                        $ins->close();
                    }
                }
            }
        } else {
            $_SESSION['flash_action_error'] = 'Please enter a reply message.';
        }
        header("Location: " . $build_admin_redirect($cid));
        exit();
    }

    // 2. Update Status, Notes, Department & Staff Assignment
    if (isset($_POST['update_status'])) {
        $complaint_id  = intval($_POST['complaint_id'] ?? 0);
        $new_status    = trim($_POST['new_status'] ?? '');
        $notes         = trim($_POST['admin_notes'] ?? '');
        $assigned_dept = trim($_POST['assigned_dept'] ?? 'General Administration');
        $assigned_to   = intval($_POST['assigned_to'] ?? 0);
        $assigned_to_val = ($assigned_to > 0) ? $assigned_to : null;

        $valid_statuses = ['Pending', 'In Review', 'Resolved', 'Dismissed'];
        if ($complaint_id > 0 && in_array($new_status, $valid_statuses, true)) {
            $old_stmt = $conn->prepare("SELECT status, user_id, title FROM complaints WHERE id = ? LIMIT 1");
            $old_stmt->bind_param('i', $complaint_id);
            $old_stmt->execute();
            $old_result = $old_stmt->get_result();
            $old_row = $old_result ? $old_result->fetch_assoc() : null;
            $old_stmt->close();

            if (!$old_row) {
                $_SESSION['flash_action_error'] = "Complaint #{$complaint_id} not found.";
            } else {
                $old_status = $old_row['status'];

                $upd = $conn->prepare("UPDATE complaints SET status = ?, admin_notes = ?, assigned_dept = ?, assigned_to = ? WHERE id = ?");
                $upd->bind_param('sssii', $new_status, $notes, $assigned_dept, $assigned_to_val, $complaint_id);
                if ($upd->execute()) {
                    $log_notes = $notes;
                    if (!empty($assigned_dept)) {
                        $log_notes = ($log_notes !== '' ? $log_notes . "\n" : '') . "[Dept: {$assigned_dept}]";
                    }
                    $log = $conn->prepare("INSERT INTO admin_actions (complaint_id, admin_id, action_type, old_status, new_status, notes) VALUES (?, ?, 'status_change', ?, ?, ?)");
                    $log->bind_param('iisss', $complaint_id, $admin_id, $old_status, $new_status, $log_notes);
                    $log->execute();
                    $log->close();

                    // In-app notification to complainant
                    create_notification((int)$old_row['user_id'], $complaint_id, "Ticket #{$complaint_id}: {$new_status}", "Your complaint \"{$old_row['title']}\" is now {$new_status}.", "home.php?view=my&open_ticket={$complaint_id}");

                    // Email notification to complainant
                    $email_dispatched_to = '';
                    $email_sent = false;
                    $notif_stmt = $conn->prepare("SELECT c.title, u.email, u.name FROM complaints c LEFT JOIN USERS u ON c.user_id = u.id WHERE c.id = ? LIMIT 1");
                    if ($notif_stmt) {
                        $notif_stmt->bind_param('i', $complaint_id);
                        $notif_stmt->execute();
                        $notif_res = $notif_stmt->get_result();
                        if ($notif_row = $notif_res->fetch_assoc()) {
                            $target_email = $notif_row['email'] ?? '';
                            $target_name  = $notif_row['name'] ?? 'User';
                            $ticket_title = $notif_row['title'] ?? 'Ticket';

                            if (!empty($target_email)) {
                                $notif_sub = "PUCIT Portal - Ticket #{$complaint_id} Status: {$new_status}";
                                $notif_msg = "Dear {$target_name},\n\n"
                                           . "Your complaint ticket #{$complaint_id} (\"{$ticket_title}\") has been updated by PUCIT Administration.\n\n"
                                           . "New Status: {$new_status}\n"
                                           . "Assigned Department: {$assigned_dept}\n"
                                           . (!empty($notes) ? "Administrative Remarks / Notes:\n{$notes}\n\n" : "\n")
                                           . "You can view complete ticket details on your portal: " . app_url('home.php?view=my&open_ticket=' . $complaint_id) . "\n\n"
                                           . "Regards,\nPUCIT Administration";
                                $email_sent = send_system_email($target_email, $notif_sub, $notif_msg);
                                $email_dispatched_to = $target_email;
                            }
                        }
                        $notif_stmt->close();
                    }

                    if (!empty($email_dispatched_to) && $email_sent) {
                        $_SESSION['flash_action_msg'] = "Complaint #{$complaint_id} updated to '{$new_status}'. Notification email dispatched to: {$email_dispatched_to}";
                    } elseif (!empty($email_dispatched_to)) {
                        $_SESSION['flash_action_msg'] = "Complaint #{$complaint_id} updated to '{$new_status}'. Notification logged locally (SMTP unavailable) for: {$email_dispatched_to}";
                    } else {
                        $_SESSION['flash_action_msg'] = "Complaint #{$complaint_id} updated to '{$new_status}' successfully.";
                    }
                } else {
                    $_SESSION['flash_action_error'] = "Failed to update complaint: " . htmlspecialchars($conn->error);
                }
                $upd->close();
            }
        } else {
            $_SESSION['flash_action_error'] = "Invalid complaint ID or status.";
        }
        header("Location: " . $build_admin_redirect(null));
        exit();
    }
}

// ---- Fetch Stats & Visual Analytics ----
$stats = ['total' => 0, 'pending' => 0, 'in_review' => 0, 'resolved' => 0, 'dismissed' => 0, 'overdue' => 0];
$avg_res_hours = null;
$avg_rating = null;
$rated_count = 0;
$cat_breakdown = [];

if ($conn && !$conn->connect_error) {
    $res = $conn->query("SELECT
        COUNT(*) AS total,
        SUM(status = 'Pending') AS pending,
        SUM(status = 'In Review') AS in_review,
        SUM(status = 'Resolved') AS resolved,
        SUM(status = 'Dismissed') AS dismissed,
        SUM(status = 'Pending' AND created_at < DATE_SUB(NOW(), INTERVAL 48 HOUR)) AS overdue
        FROM complaints");
    if ($res && $row = $res->fetch_assoc()) {
        $stats = array_merge($stats, array_map('intval', $row));
    }

    $an_res = $conn->query("SELECT
        AVG(CASE WHEN status = 'Resolved' THEN TIMESTAMPDIFF(HOUR, created_at, updated_at) ELSE NULL END) AS avg_hours,
        AVG(resolution_rating) AS avg_rating,
        COUNT(resolution_rating) AS rated_cnt
        FROM complaints");
    if ($an_res && $ar = $an_res->fetch_assoc()) {
        $avg_res_hours = $ar['avg_hours'] !== null ? round((float)$ar['avg_hours'], 1) : null;
        $avg_rating    = $ar['avg_rating'] !== null ? round((float)$ar['avg_rating'], 1) : null;
        $rated_count   = (int)($ar['rated_cnt'] ?? 0);
    }

    $cb_res = $conn->query("SELECT category, COUNT(*) AS cnt FROM complaints GROUP BY category ORDER BY cnt DESC LIMIT 6");
    if ($cb_res) {
        while ($cbr = $cb_res->fetch_assoc()) {
            $cat_breakdown[] = $cbr;
        }
    }
}

$resolution_rate = $stats['total'] > 0 ? round(($stats['resolved'] / $stats['total']) * 100, 1) : 0;

// ---- Filters & Query ----
$filter_status   = trim($_GET['status'] ?? '');
$filter_category = trim($_GET['category'] ?? '');
$filter_dept     = trim($_GET['dept'] ?? '');
$filter_overdue  = isset($_GET['overdue']) && $_GET['overdue'] === '1';
$sort_mode       = trim($_GET['sort'] ?? 'newest');
$search_query    = trim($_GET['q'] ?? '');
$open_ticket_id  = intval($_GET['open_ticket'] ?? 0);

$where_clauses = [];
$bind_types = '';
$bind_values = [];

if ($filter_status !== '') {
    $where_clauses[] = "c.status = ?";
    $bind_types .= 's';
    $bind_values[] = $filter_status;
}
if ($filter_category !== '') {
    $where_clauses[] = "c.category = ?";
    $bind_types .= 's';
    $bind_values[] = $filter_category;
}
if ($filter_dept !== '') {
    $where_clauses[] = "c.assigned_dept = ?";
    $bind_types .= 's';
    $bind_values[] = $filter_dept;
}
if ($filter_overdue) {
    $where_clauses[] = "c.status = 'Pending' AND c.created_at < DATE_SUB(NOW(), INTERVAL 48 HOUR)";
}
if ($search_query !== '') {
    $clean_id = ltrim($search_query, '#');
    $where_clauses[] = "(c.title LIKE ? OR c.description LIKE ? OR c.id = ?)";
    $bind_types .= 'ssi';
    $like = "%{$search_query}%";
    $bind_values[] = $like;
    $bind_values[] = $like;
    $bind_values[] = ctype_digit($clean_id) ? intval($clean_id) : 0;
}

$where_sql = count($where_clauses) > 0 ? 'WHERE ' . implode(' AND ', $where_clauses) : '';

$per_page = 15;
$page = max(1, intval($_GET['page'] ?? 1));
$total_rows = 0;

if ($conn && !$conn->connect_error) {
    $count_sql = "SELECT COUNT(*) FROM complaints c LEFT JOIN USERS u ON c.user_id = u.id {$where_sql}";
    $c_stmt = $conn->prepare($count_sql);
    if ($c_stmt) {
        if (!empty($bind_values)) {
            $c_stmt->bind_param($bind_types, ...$bind_values);
        }
        $c_stmt->execute();
        $c_stmt->bind_result($total_rows);
        $c_stmt->fetch();
        $c_stmt->close();
    }
}

$total_pages = max(1, (int)ceil($total_rows / $per_page));
if ($page > $total_pages) $page = $total_pages;
$offset = ($page - 1) * $per_page;

$order_sql = ($sort_mode === 'votes') ? 'ORDER BY vote_count DESC, c.id DESC' : 'ORDER BY c.id DESC';

$sql = "SELECT c.*,
               u.name AS student_name, u.email AS student_email, u.role AS user_role,
               st.name AS assigned_staff_name,
               (SELECT COUNT(*) FROM complaint_votes v WHERE v.complaint_id = c.id) AS vote_count
        FROM complaints c
        LEFT JOIN USERS u ON c.user_id = u.id
        LEFT JOIN USERS st ON c.assigned_to = st.id
        {$where_sql}
        {$order_sql}
        LIMIT ? OFFSET ?";

$bind_types_paged = $bind_types . 'ii';
$bind_values_paged = array_merge($bind_values, [$per_page, $offset]);

$complaints = [];
$complaint_history = [];
$complaint_images_map = [];
$complaint_comments_map = [];

if ($conn && !$conn->connect_error) {
    $stmt = $conn->prepare($sql);
    if ($stmt) {
        $stmt->bind_param($bind_types_paged, ...$bind_values_paged);
        $stmt->execute();
        $result = $stmt->get_result();
        while ($r = $result->fetch_assoc()) {
            $complaints[] = $r;
        }
        $stmt->close();
    }

    if (!empty($complaints)) {
        $c_ids = array_map(function($c) { return intval($c['id']); }, $complaints);
        $in_clause = implode(',', $c_ids);

        $hist_res = $conn->query("SELECT a.*, u.name AS handler_name, u.role AS handler_role FROM admin_actions a LEFT JOIN USERS u ON a.admin_id = u.id WHERE a.complaint_id IN ({$in_clause}) ORDER BY a.id ASC");
        if ($hist_res) {
            while ($h = $hist_res->fetch_assoc()) {
                $complaint_history[$h['complaint_id']][] = $h;
            }
        }

        $img_res = $conn->query("SELECT id, complaint_id, file_path, original_name FROM complaint_images WHERE complaint_id IN ({$in_clause}) ORDER BY id ASC");
        if ($img_res) {
            while ($ir = $img_res->fetch_assoc()) {
                $complaint_images_map[$ir['complaint_id']][] = $ir;
            }
        }

        $cmt_res = $conn->query("SELECT cm.*, u.name AS author_name, u.role AS author_role FROM complaint_comments cm LEFT JOIN USERS u ON cm.user_id = u.id WHERE cm.complaint_id IN ({$in_clause}) ORDER BY cm.id ASC");
        if ($cmt_res) {
            while ($cm = $cmt_res->fetch_assoc()) {
                $complaint_comments_map[$cm['complaint_id']][] = $cm;
            }
        }
    }
}

$categories = [];
$admin_staff = [];
if ($conn && !$conn->connect_error) {
    $cat_res = $conn->query("SELECT name AS category FROM categories WHERE is_active = 1 UNION SELECT DISTINCT category FROM complaints ORDER BY category ASC");
    if ($cat_res) {
        while ($cr = $cat_res->fetch_assoc()) {
            if (!empty($cr['category'])) $categories[] = $cr['category'];
        }
    }
    $adm_res = $conn->query("SELECT id, name FROM USERS WHERE role = 'admin' AND is_active = 1 ORDER BY name ASC");
    if ($adm_res) {
        while ($ar = $adm_res->fetch_assoc()) {
            $admin_staff[] = $ar;
        }
    }
}
$departments = get_departments();

$export_qs = http_build_query(array_filter([
    'type'     => 'complaints',
    'status'   => $filter_status,
    'category' => $filter_category,
    'dept'     => $filter_dept,
    'overdue'  => $filter_overdue ? '1' : '',
    'q'        => $search_query,
], function($v) { return $v !== ''; }));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Dashboard — PUCIT Complaint Portal</title>
    <link rel="icon" type="image/svg+xml" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='%230e2a47'><path d='M12 3L1 9L12 15L21 10.09V17H23V9M5 13.18V17.18C5 19.94 8.13 22 12 22C15.87 22 19 19.94 19 17.18V13.18L12 17L5 13.18Z'/></svg>">
    <link rel="stylesheet" href="../style.css?v=<?= filemtime(__DIR__ . '/../style.css') ?>">
</head>
<body>

    <!-- Navigation Bar -->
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
                    <a href="index.php" class="active">Complaints</a>
                    <a href="categories.php">Categories</a>
                    <a href="users.php">Users</a>
                    <a href="notices.php">Notices</a>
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

    <div class="dashboard-container">

        <!-- Stats Cards -->
        <div class="stats-grid" style="margin-top: 24px;">
            <a href="index.php" class="stat-card" style="text-decoration:none; <?= ($filter_status === '' && !$filter_overdue) ? 'border-color:var(--secondary);' : '' ?>">
                <div class="stat-icon total">📋</div>
                <div>
                    <div class="stat-number"><?= $stats['total'] ?></div>
                    <div class="stat-title">Total Complaints</div>
                </div>
            </a>
            <a href="index.php?status=Pending" class="stat-card" style="text-decoration:none; <?= ($filter_status === 'Pending' && !$filter_overdue) ? 'border-color:var(--secondary);' : '' ?>">
                <div class="stat-icon pending">⏳</div>
                <div>
                    <div class="stat-number"><?= $stats['pending'] ?></div>
                    <div class="stat-title">Pending</div>
                </div>
            </a>
            <a href="index.php?status=In+Review" class="stat-card" style="text-decoration:none; <?= $filter_status === 'In Review' ? 'border-color:var(--secondary);' : '' ?>">
                <div class="stat-icon progress">🔍</div>
                <div>
                    <div class="stat-number"><?= $stats['in_review'] ?></div>
                    <div class="stat-title">In Review</div>
                </div>
            </a>
            <a href="index.php?status=Resolved" class="stat-card" style="text-decoration:none; <?= $filter_status === 'Resolved' ? 'border-color:var(--secondary);' : '' ?>">
                <div class="stat-icon resolved">✅</div>
                <div>
                    <div class="stat-number"><?= $stats['resolved'] ?></div>
                    <div class="stat-title">Resolved</div>
                </div>
            </a>
            <a href="index.php?overdue=1" class="stat-card" style="text-decoration:none; <?= $filter_overdue ? 'border-color:#dc2626;' : '' ?>">
                <div class="stat-icon dismissed">⚠️</div>
                <div>
                    <div class="stat-number" style="<?= $stats['overdue'] > 0 ? 'color:#dc2626;' : '' ?>"><?= $stats['overdue'] ?></div>
                    <div class="stat-title">Overdue (&gt;48h)</div>
                </div>
            </a>
        </div>

        <!-- Visual Analytics & SLA Panel -->
        <div class="analytics-grid">
            <div class="panel">
                <div class="panel-header">
                    <h3 class="panel-title"><span>📊 Resolution &amp; SLA Performance</span></h3>
                    <span class="badge badge-resolved"><?= $resolution_rate ?>% Resolved</span>
                </div>
                <div class="panel-body">
                    <div class="kpi-mini-grid">
                        <div class="kpi-mini-card">
                            <div class="kpi-mini-val"><?= $resolution_rate ?>%</div>
                            <div class="kpi-mini-lbl">Resolution Rate</div>
                        </div>
                        <div class="kpi-mini-card">
                            <div class="kpi-mini-val">
                                <?php
                                    if ($avg_res_hours === null) {
                                        echo 'N/A';
                                    } elseif ($avg_res_hours >= 24) {
                                        echo round($avg_res_hours / 24, 1) . 'd';
                                    } else {
                                        echo $avg_res_hours . 'h';
                                    }
                                ?>
                            </div>
                            <div class="kpi-mini-lbl">Avg Resolution Time</div>
                        </div>
                        <div class="kpi-mini-card">
                            <div class="kpi-mini-val">
                                <?= $avg_rating !== null ? $avg_rating . ' ★' : 'N/A' ?>
                            </div>
                            <div class="kpi-mini-lbl">Satisfaction (<?= $rated_count ?>)</div>
                        </div>
                    </div>

                    <!-- Stacked Status Distribution Bar -->
                    <?php if ($stats['total'] > 0): ?>
                        <?php
                            $p_pct = round(($stats['pending'] / $stats['total']) * 100, 1);
                            $r_pct = round(($stats['in_review'] / $stats['total']) * 100, 1);
                            $s_pct = round(($stats['resolved'] / $stats['total']) * 100, 1);
                            $d_pct = max(0, round(100 - $p_pct - $r_pct - $s_pct, 1));
                        ?>
                        <div style="margin-top:16px;">
                            <div style="font-size:12px; font-weight:600; color:var(--text-secondary); margin-bottom:6px;">Status Distribution</div>
                            <div class="stacked-bar">
                                <?php if ($p_pct > 0): ?><div style="width:<?= $p_pct ?>%; background:#f59e0b;" title="Pending: <?= $stats['pending'] ?>"></div><?php endif; ?>
                                <?php if ($r_pct > 0): ?><div style="width:<?= $r_pct ?>%; background:#8b5cf6;" title="In Review: <?= $stats['in_review'] ?>"></div><?php endif; ?>
                                <?php if ($s_pct > 0): ?><div style="width:<?= $s_pct ?>%; background:#10b981;" title="Resolved: <?= $stats['resolved'] ?>"></div><?php endif; ?>
                                <?php if ($d_pct > 0): ?><div style="width:<?= $d_pct ?>%; background:#ef4444;" title="Dismissed: <?= $stats['dismissed'] ?>"></div><?php endif; ?>
                            </div>
                            <div class="stacked-legend">
                                <span><i style="background:#f59e0b;"></i>Pending (<?= $stats['pending'] ?>)</span>
                                <span><i style="background:#8b5cf6;"></i>In Review (<?= $stats['in_review'] ?>)</span>
                                <span><i style="background:#10b981;"></i>Resolved (<?= $stats['resolved'] ?>)</span>
                                <span><i style="background:#ef4444;"></i>Dismissed (<?= $stats['dismissed'] ?>)</span>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <div class="panel">
                <div class="panel-header">
                    <h3 class="panel-title"><span>📈 Top Complaint Categories</span></h3>
                </div>
                <div class="panel-body">
                    <?php if (empty($cat_breakdown)): ?>
                        <div style="font-size:13px; color:var(--text-muted);">No complaint category data yet.</div>
                    <?php else: ?>
                        <?php $max_cat = max(1, (int)$cat_breakdown[0]['cnt']); ?>
                        <div class="cat-chart-list">
                            <?php foreach ($cat_breakdown as $cb): ?>
                                <?php $w = round(((int)$cb['cnt'] / $max_cat) * 100); ?>
                                <div class="cat-chart-row">
                                    <div class="cat-chart-label">
                                        <span><?= htmlspecialchars($cb['category']) ?></span>
                                        <strong><?= (int)$cb['cnt'] ?></strong>
                                    </div>
                                    <div class="cat-chart-track">
                                        <div class="cat-chart-fill" style="width:<?= $w ?>%;"></div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- Action Messages -->
        <?php if (!empty($action_msg)): ?>
            <div class="alert alert-success"><span><?= htmlspecialchars($action_msg) ?></span></div>
        <?php endif; ?>
        <?php if (!empty($action_error)): ?>
            <div class="alert alert-danger"><span><?= htmlspecialchars($action_error) ?></span></div>
        <?php endif; ?>

        <!-- Filters & Export Bar -->
        <form method="GET" action="index.php" class="filters-bar no-print">
            <strong style="font-size: 14px; color: var(--text-secondary);">Filter:</strong>
            <select name="status">
                <option value="">All Statuses</option>
                <option value="Pending"   <?= $filter_status === 'Pending'   ? 'selected' : '' ?>>Pending</option>
                <option value="In Review" <?= $filter_status === 'In Review' ? 'selected' : '' ?>>In Review</option>
                <option value="Resolved"  <?= $filter_status === 'Resolved'  ? 'selected' : '' ?>>Resolved</option>
                <option value="Dismissed" <?= $filter_status === 'Dismissed' ? 'selected' : '' ?>>Dismissed</option>
            </select>
            <select name="category">
                <option value="">All Categories</option>
                <?php foreach ($categories as $cat): ?>
                    <option value="<?= htmlspecialchars($cat) ?>" <?= $filter_category === $cat ? 'selected' : '' ?>><?= htmlspecialchars($cat) ?></option>
                <?php endforeach; ?>
            </select>
            <select name="dept">
                <option value="">All Departments</option>
                <?php foreach ($departments as $d): ?>
                    <option value="<?= htmlspecialchars($d) ?>" <?= $filter_dept === $d ? 'selected' : '' ?>><?= htmlspecialchars($d) ?></option>
                <?php endforeach; ?>
            </select>
            <select name="sort" style="min-width:130px;">
                <option value="newest" <?= $sort_mode === 'newest' ? 'selected' : '' ?>>Newest First</option>
                <option value="votes"  <?= $sort_mode === 'votes'  ? 'selected' : '' ?>>Most Affected</option>
            </select>
            <input type="text" name="q" placeholder="Search title or #ID..." value="<?= htmlspecialchars($search_query) ?>">
            <label style="font-size:13px; display:flex; align-items:center; gap:5px; cursor:pointer;">
                <input type="checkbox" name="overdue" value="1" <?= $filter_overdue ? 'checked' : '' ?>>
                <span>Overdue only</span>
            </label>
            <button type="submit" class="btn btn-primary btn-sm">Apply</button>
            <a href="index.php" class="btn btn-outline btn-sm">Clear</a>
            <div style="margin-left:auto; display:flex; gap:8px;">
                <a href="export.php?<?= htmlspecialchars($export_qs) ?>" class="btn btn-outline btn-sm">⬇ Export CSV</a>
                <button type="button" class="btn btn-outline btn-sm" onclick="window.print()">🖨 Print Report</button>
            </div>
        </form>

        <!-- Complaints Table -->
        <div class="panel">
            <div class="panel-header">
                <h3 class="panel-title">
                    <svg width="18" height="18" style="width:18px;height:18px;" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2" />
                    </svg>
                    <span>All Complaints</span>
                </h3>
                <span style="font-size: 13px; color: var(--text-secondary);"><?= $total_rows ?> results</span>
            </div>
            <div class="panel-body" style="padding: 0;">
                <?php if (empty($complaints)): ?>
                    <div class="empty-state">
                        <h4>No complaints found</h4>
                        <p style="font-size: 13px; margin-top: 4px;">Try adjusting your filters or search query.</p>
                    </div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="complaints-table">
                            <thead>
                                <tr>
                                    <th>#ID</th>
                                    <th>Subject</th>
                                    <th>Department / Category</th>
                                    <th>Priority</th>
                                    <th>Status</th>
                                    <th>Votes</th>
                                    <th>Filed By</th>
                                    <th>Date</th>
                                    <th class="no-print">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($complaints as $c): ?>
                                    <?php $is_overdue = ($c['status'] === 'Pending' && strtotime($c['created_at']) < (time() - 48 * 3600)); ?>
                                    <tr>
                                        <td><strong>#<?= $c['id'] ?></strong></td>
                                        <td>
                                            <?= htmlspecialchars(mb_strimwidth($c['title'], 0, 50, '...')) ?>
                                            <?php if ((int)($c['reopen_count'] ?? 0) > 0): ?>
                                                <span class="badge badge-pending" style="font-size:10px; margin-left:4px;">Reopened (<?= (int)$c['reopen_count'] ?>)</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <div style="font-size:12px; font-weight:600; color:var(--primary);"><?= htmlspecialchars($c['assigned_dept'] ?: default_dept_for_category($c['category'])) ?></div>
                                            <small style="color:var(--text-secondary);"><?= htmlspecialchars($c['category']) ?></small>
                                            <?php if (!empty($c['assigned_staff_name'])): ?>
                                                <div style="font-size:11px; color:var(--info);">👤 <?= htmlspecialchars($c['assigned_staff_name']) ?></div>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php
                                                $prio = strtolower($c['priority'] ?? 'medium');
                                                $prio_class = 'badge-medium';
                                                if ($prio === 'high') $prio_class = 'badge-high';
                                                if ($prio === 'low') $prio_class = 'badge-low';
                                            ?>
                                            <span class="badge <?= $prio_class ?>"><?= htmlspecialchars($c['priority']) ?></span>
                                        </td>
                                        <td>
                                            <?php
                                                $sv = strtolower($c['status'] ?? 'pending');
                                                $bc = 'badge-pending';
                                                if ($sv === 'in review') $bc = 'badge-progress';
                                                if ($sv === 'resolved') $bc = 'badge-resolved';
                                                if ($sv === 'dismissed') $bc = 'badge-high';
                                            ?>
                                            <span class="badge <?= $bc ?>"><?= htmlspecialchars($c['status']) ?></span>
                                            <?php if ($is_overdue): ?>
                                                <div style="margin-top:3px;"><span class="badge badge-overdue">⚠ Overdue</span></div>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <span class="badge badge-low">👍 <?= (int)($c['vote_count'] ?? 0) ?></span>
                                        </td>
                                        <td>
                                            <div style="display: flex; flex-direction: column; gap: 4px;">
                                                <span style="font-weight: 600; font-size: 13px; color: var(--text-primary);">
                                                    <?= htmlspecialchars($c['student_name'] ?? 'Unknown') ?>
                                                    <?= $c['is_anonymous'] ? ' 🔒' : '' ?>
                                                </span>
                                                <div>
                                                    <?php if (($c['user_role'] ?? 'student') === 'teacher'): ?>
                                                        <span class="badge badge-role-teacher">Teacher</span>
                                                    <?php elseif (($c['user_role'] ?? '') === 'admin'): ?>
                                                        <span class="badge badge-role-admin">Admin</span>
                                                    <?php else: ?>
                                                        <span class="badge badge-role-student">Student</span>
                                                    <?php endif; ?>
                                                </div>
                                            </div>
                                        </td>
                                        <td>
                                            <div style="font-size: 12px; line-height: 1.4;">
                                                <div><span style="color: var(--text-muted);">Filed:</span> <?= date('M d, Y', strtotime($c['created_at'])) ?></div>
                                                <?php if ($c['status'] === 'Resolved' && !empty($c['updated_at'])): ?>
                                                    <div style="color: #065f46; font-weight: 600; font-size: 11px; margin-top: 2px;">✓ <?= date('M d, Y', strtotime($c['updated_at'])) ?></div>
                                                <?php elseif (!empty($c['updated_at']) && $c['updated_at'] !== $c['created_at']): ?>
                                                    <div style="color: #0284c7; font-size: 11px; margin-top: 2px;">↻ <?= date('M d, Y', strtotime($c['updated_at'])) ?></div>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                        <td class="no-print">
                                            <button type="button" class="btn btn-outline btn-sm" onclick="openDetail(<?= $c['id'] ?>)">View</button>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <?php if ($total_pages > 1): ?>
                    <div class="pagination no-print">
                        <div>
                            Showing page <strong><?= $page ?></strong> of <strong><?= $total_pages ?></strong> (<?= $total_rows ?> total)
                        </div>
                        <div class="pagination-controls">
                            <?php
                                $query_params = $_GET;
                                unset($query_params['page'], $query_params['open_ticket']);
                                $qs = http_build_query($query_params);
                                $base_url = 'index.php?' . ($qs ? $qs . '&' : '');
                            ?>
                            <?php if ($page > 1): ?>
                                <a href="<?= $base_url ?>page=<?= $page - 1 ?>" class="btn btn-outline btn-sm">&laquo; Previous</a>
                            <?php endif; ?>
                            <?php if ($page < $total_pages): ?>
                                <a href="<?= $base_url ?>page=<?= $page + 1 ?>" class="btn btn-outline btn-sm">Next &raquo;</a>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>

        <div class="site-copy" style="margin-top: 40px; margin-bottom: 20px;">
            &copy; <?= date("Y") ?> PUCIT — Admin Portal
        </div>
    </div>

    <!-- Detail Modals -->
    <?php foreach ($complaints as $c): ?>
    <?php
        $ticket_imgs = $complaint_images_map[$c['id']] ?? [];
        if (empty($ticket_imgs) && !empty($c['image_path'])) {
            $ticket_imgs[] = ['id' => 0, 'file_path' => $c['image_path'], 'original_name' => 'Attachment'];
        }
        $ticket_comments = $complaint_comments_map[$c['id']] ?? [];
        $cur_dept = $c['assigned_dept'] ?: default_dept_for_category($c['category']);
        $is_overdue_m = ($c['status'] === 'Pending' && strtotime($c['created_at']) < (time() - 48 * 3600));
    ?>
    <div class="detail-modal" id="modal-<?= $c['id'] ?>">
        <div class="detail-card">
            <button class="btn-close-modal" onclick="closeDetail(<?= $c['id'] ?>)">&times;</button>
            <h3>Complaint #<?= $c['id'] ?> — <?= htmlspecialchars($c['title']) ?></h3>

            <div class="detail-row">
                <div class="detail-label">Category &amp; Department</div>
                <div class="detail-value">
                    <?= htmlspecialchars($c['category']) ?>
                    <span class="badge badge-low" style="margin-left:6px;"><?= htmlspecialchars($cur_dept) ?></span>
                    <span class="badge badge-low" style="margin-left:4px;">👍 <?= (int)($c['vote_count'] ?? 0) ?> affected</span>
                </div>
            </div>

            <div class="detail-row">
                <div class="detail-label">Status &amp; Priority</div>
                <div class="detail-value" style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                    <?php
                        $sv2 = strtolower($c['status'] ?? 'pending');
                        $bc2 = 'badge-pending';
                        if ($sv2 === 'in review') $bc2 = 'badge-progress';
                        if ($sv2 === 'resolved') $bc2 = 'badge-resolved';
                        if ($sv2 === 'dismissed') $bc2 = 'badge-high';
                    ?>
                    <span class="badge <?= $bc2 ?>"><?= htmlspecialchars($c['status']) ?></span>
                    <span class="badge badge-low"><?= htmlspecialchars($c['priority']) ?></span>
                    <?php if ($is_overdue_m): ?>
                        <span class="badge badge-overdue">⚠ Overdue (&gt;48h)</span>
                    <?php endif; ?>
                </div>
            </div>

            <div class="detail-row">
                <div class="detail-label">Description</div>
                <div class="detail-value" style="white-space:pre-wrap;"><?= htmlspecialchars($c['description']) ?></div>
            </div>

            <div class="detail-row">
                <div class="detail-label">Filed On</div>
                <div class="detail-value"><?= date('F d, Y — h:i A', strtotime($c['created_at'])) ?></div>
            </div>

            <?php if (!empty($ticket_imgs)): ?>
            <div class="detail-row">
                <div class="detail-label">Attached Evidence (<?= count($ticket_imgs) ?>)</div>
                <div class="img-gallery">
                    <?php foreach ($ticket_imgs as $ti): ?>
                        <a href="<?= htmlspecialchars('../' . ltrim($ti['file_path'], '/')) ?>" target="_blank" rel="noopener" title="Click to view full image">
                            <img src="<?= htmlspecialchars('../' . ltrim($ti['file_path'], '/')) ?>" alt="Complaint image" class="complaint-img-thumb">
                        </a>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>

            <?php if (!empty($c['resolution_rating'])): ?>
                <div class="rating-box">
                    <div style="font-weight:700; font-size:13.5px; color:var(--primary);">
                        Complainant Satisfaction Rating:
                        <span style="color:#d97706; letter-spacing:2px; margin-left:4px;">
                            <?= str_repeat('★', (int)$c['resolution_rating']) . str_repeat('☆', 5 - (int)$c['resolution_rating']) ?>
                        </span>
                        (<?= (int)$c['resolution_rating'] ?>/5)
                    </div>
                    <?php if (!empty($c['resolution_feedback'])): ?>
                        <div style="font-size:13px; color:var(--text-secondary); margin-top:4px;">"<?= htmlspecialchars($c['resolution_feedback']) ?>"</div>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <!-- Identity Reveal (Admin Only) -->
            <div class="identity-reveal">
                <h4>🔓 Complainant Identity (Admin Eyes Only)</h4>
                <div class="detail-row">
                    <div class="detail-label">Full Name &amp; Role</div>
                    <div class="detail-value">
                        <strong><?= htmlspecialchars($c['student_name'] ?? 'Unknown') ?></strong>
                        <span class="badge <?= ($c['user_role'] ?? 'student') === 'teacher' ? 'badge-role-teacher' : (($c['user_role'] ?? '') === 'admin' ? 'badge-role-admin' : 'badge-role-student') ?>" style="margin-left:6px;">
                            <?= ucfirst(htmlspecialchars($c['user_role'] ?? 'student')) ?>
                        </span>
                    </div>
                </div>
                <div class="detail-row" style="margin-bottom:4px;">
                    <div class="detail-label">Official Email</div>
                    <div class="detail-value"><?= htmlspecialchars($c['student_email'] ?? 'N/A') ?> (User #<?= $c['user_id'] ?>)</div>
                </div>
                <?php if ($c['is_anonymous']): ?>
                    <small style="color: #b45309;">⚠ Submitted anonymously — hidden from public feed.</small>
                <?php endif; ?>
            </div>

            <!-- Two-Way Follow-up Thread -->
            <div class="comments-section">
                <div class="detail-label" style="margin-bottom:8px;">💬 Follow-up Thread (<?= count($ticket_comments) ?>)</div>
                <?php if (empty($ticket_comments)): ?>
                    <div style="font-size:12.5px; color:var(--text-muted); padding:6px 0;">No follow-up replies yet.</div>
                <?php else: ?>
                    <div class="comments-list">
                        <?php foreach ($ticket_comments as $cm): ?>
                            <?php $cm_is_admin = ((int)$cm['is_admin'] === 1 || ($cm['author_role'] ?? '') === 'admin'); ?>
                            <div class="comment-bubble <?= $cm_is_admin ? 'comment-admin' : 'comment-user' ?>">
                                <div class="comment-meta">
                                    <strong><?= $cm_is_admin ? 'Admin (' . htmlspecialchars($cm['author_name'] ?? 'Staff') . ')' : htmlspecialchars($cm['author_name'] ?? 'Complainant') . ' (Complainant)' ?></strong>
                                    <span><?= date('M d, h:i A', strtotime($cm['created_at'])) ?></span>
                                </div>
                                <div class="comment-text"><?= nl2br(htmlspecialchars($cm['message'])) ?></div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <form method="POST" action="index.php<?= !empty($_SERVER['QUERY_STRING']) ? '?' . htmlspecialchars($_SERVER['QUERY_STRING']) : '' ?>" style="margin-top:10px; display:flex; gap:8px;">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
                    <input type="hidden" name="complaint_id" value="<?= $c['id'] ?>">
                    <input type="text" name="comment_message" class="form-control" style="padding:8px 12px; flex:1;" placeholder="Ask complainant for clarification or post update..." required>
                    <button type="submit" name="add_admin_comment" class="btn btn-outline btn-sm">Reply</button>
                </form>
            </div>

            <!-- Audit Trail -->
            <?php $hist_items = $complaint_history[$c['id']] ?? []; ?>
            <details class="ticket-history-dropdown" <?= !empty($hist_items) ? 'open' : '' ?>>
                <summary class="history-dropdown-summary">
                    <div class="history-dropdown-title">
                        <svg width="17" height="17" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" />
                        </svg>
                        <span>Audit Trail &amp; Status History</span>
                    </div>
                    <div class="history-dropdown-meta">
                        <span class="history-count-badge"><?= count($hist_items) ?> <?= count($hist_items) === 1 ? 'update' : 'updates' ?></span>
                        <svg class="history-chevron" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7" />
                        </svg>
                    </div>
                </summary>
                <div class="history-dropdown-body">
                    <div class="timeline-container">
                        <?php if (!empty($hist_items)): ?>
                            <?php foreach (array_reverse($hist_items) as $h): ?>
                                <?php
                                    $h_st = strtolower($h['new_status'] ?? '');
                                    $dot_cls = 'timeline-dot-pending';
                                    $badge_h = 'badge-pending';
                                    if ($h_st === 'in review') { $dot_cls = 'timeline-dot-progress'; $badge_h = 'badge-progress'; }
                                    elseif ($h_st === 'resolved') { $dot_cls = 'timeline-dot-resolved'; $badge_h = 'badge-resolved'; }
                                    elseif ($h_st === 'dismissed') { $dot_cls = 'timeline-dot-dismissed'; $badge_h = 'badge-high'; }
                                ?>
                                <div class="timeline-item">
                                    <div class="timeline-dot <?= $dot_cls ?>"></div>
                                    <div class="timeline-content">
                                        <div class="timeline-header">
                                            <div class="timeline-status-change">
                                                <span class="badge <?= $badge_h ?>"><?= htmlspecialchars($h['new_status']) ?></span>
                                                <?php if (!empty($h['old_status']) && $h['old_status'] !== $h['new_status']): ?>
                                                    <span class="timeline-status-arrow">← from <?= htmlspecialchars($h['old_status']) ?></span>
                                                <?php endif; ?>
                                            </div>
                                            <div class="timeline-time"><?= date('M d, Y · h:i A', strtotime($h['created_at'])) ?></div>
                                        </div>
                                        <div class="timeline-handler">
                                            <span class="timeline-handler-icon">
                                                <?= ($h['action_type'] === 'reopened') ? '🔄 Complainant Reopened' : '🏛️ PUCIT Administration' ?>
                                            </span>
                                            <?php if (!empty($h['handler_name'])): ?>
                                                <span class="timeline-handler-name">(<?= htmlspecialchars($h['handler_name']) ?>)</span>
                                            <?php endif; ?>
                                        </div>
                                        <?php if (!empty($h['notes'])): ?>
                                            <div class="timeline-notes">
                                                <div class="timeline-notes-label">Remarks:</div>
                                                <div class="timeline-notes-text"><?= nl2br(htmlspecialchars($h['notes'])) ?></div>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                        <div class="timeline-item timeline-item-origin">
                            <div class="timeline-dot timeline-dot-origin"></div>
                            <div class="timeline-content">
                                <div class="timeline-header">
                                    <div class="timeline-status-change">
                                        <span class="badge badge-pending">Pending</span>
                                        <span class="timeline-status-arrow">Initial Submission</span>
                                    </div>
                                    <div class="timeline-time"><?= date('M d, Y · h:i A', strtotime($c['created_at'])) ?></div>
                                </div>
                                <div class="timeline-handler">
                                    <span class="timeline-handler-icon"><?= (($c['user_role'] ?? 'student') === 'teacher') ? '👨‍🏫 Teacher' : '📝 Student' ?></span>
                                    <span class="timeline-handler-name">Ticket Lodged</span>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </details>

            <!-- Status, Department & Staff Assignment Form -->
            <form method="POST" action="index.php<?= !empty($_SERVER['QUERY_STRING']) ? '?' . htmlspecialchars($_SERVER['QUERY_STRING']) : '' ?>" class="action-form">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
                <input type="hidden" name="complaint_id" value="<?= $c['id'] ?>">

                <div style="display:grid; grid-template-columns:1fr 1fr; gap:10px;">
                    <div>
                        <div class="detail-label" style="margin-bottom:6px;">Assigned Department</div>
                        <select name="assigned_dept">
                            <?php foreach ($departments as $d): ?>
                                <option value="<?= htmlspecialchars($d) ?>" <?= $cur_dept === $d ? 'selected' : '' ?>><?= htmlspecialchars($d) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <div class="detail-label" style="margin-bottom:6px;">Assigned Admin / Staff</div>
                        <select name="assigned_to">
                            <option value="0">Unassigned</option>
                            <?php foreach ($admin_staff as $st): ?>
                                <option value="<?= (int)$st['id'] ?>" <?= (int)($c['assigned_to'] ?? 0) === (int)$st['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($st['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="detail-label" style="margin-bottom: 6px;">Update Status</div>
                <select name="new_status">
                    <option value="Pending"    <?= $c['status'] === 'Pending'    ? 'selected' : '' ?>>Pending</option>
                    <option value="In Review"  <?= $c['status'] === 'In Review'  ? 'selected' : '' ?>>In Review</option>
                    <option value="Resolved"   <?= $c['status'] === 'Resolved'   ? 'selected' : '' ?>>Resolved</option>
                    <option value="Dismissed"  <?= $c['status'] === 'Dismissed'  ? 'selected' : '' ?>>Dismissed</option>
                </select>
                <div class="detail-label" style="margin-bottom: 6px;">Admin Notes</div>
                <textarea name="admin_notes" rows="3" placeholder="Add resolution notes, follow-up actions, etc."><?= htmlspecialchars($c['admin_notes'] ?? '') ?></textarea>
                <button type="submit" name="update_status" class="btn btn-primary btn-sm">Save Changes</button>
            </form>
        </div>
    </div>
    <?php endforeach; ?>

<script>
function openDetail(id) {
    var modal = document.getElementById('modal-' + id);
    if (modal) {
        modal.classList.add('open');
        document.body.style.overflow = 'hidden';
    }
}
function closeDetail(id) {
    var modal = document.getElementById('modal-' + id);
    if (modal) {
        modal.classList.remove('open');
        document.body.style.overflow = '';
    }
}
document.querySelectorAll('.detail-modal').forEach(function(modal) {
    modal.addEventListener('click', function(e) {
        if (e.target === modal) {
            modal.classList.remove('open');
            document.body.style.overflow = '';
        }
    });
});
document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') {
        document.querySelectorAll('.detail-modal.open').forEach(function(m) {
            m.classList.remove('open');
        });
        document.body.style.overflow = '';
    }
});
<?php if ($open_ticket_id > 0): ?>
document.addEventListener('DOMContentLoaded', function() {
    openDetail(<?= $open_ticket_id ?>);
});
<?php endif; ?>
</script>

</body>
</html>
