<?php
/**
 * Admin — CSV Export Handler
 * Streams filtered complaints or immutable audit logs as an Excel-safe CSV download.
 */
require_once __DIR__ . '/../db.php';
require_admin();

if (!$conn || $conn->connect_error) {
    http_response_code(500);
    die('Database connection unavailable.');
}

$type = trim($_GET['type'] ?? 'complaints');
$out  = fopen('php://output', 'w');

if ($type === 'logs') {
    $filter_complaint = intval($_GET['complaint_id'] ?? 0);
    $filter_admin     = intval($_GET['admin_id'] ?? 0);

    $where = [];
    $bind_types = '';
    $bind_params = [];
    if ($filter_complaint > 0) {
        $where[] = "a.complaint_id = ?";
        $bind_types .= 'i';
        $bind_params[] = $filter_complaint;
    }
    if ($filter_admin > 0) {
        $where[] = "a.admin_id = ?";
        $bind_types .= 'i';
        $bind_params[] = $filter_admin;
    }
    $where_sql = count($where) > 0 ? 'WHERE ' . implode(' AND ', $where) : '';

    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="pucit_audit_logs_' . date('Y-m-d') . '.csv"');
    echo "\xEF\xBB\xBF";

    fputcsv($out, ['Log ID', 'Complaint ID', 'Subject', 'Administrator', 'Admin Email', 'Action Type', 'Old Status', 'New Status', 'Notes', 'Timestamp']);

    $sql = "SELECT a.*, u.name AS admin_name, u.email AS admin_email, c.title AS complaint_title
            FROM admin_actions a
            LEFT JOIN USERS u ON a.admin_id = u.id
            LEFT JOIN complaints c ON a.complaint_id = c.id
            {$where_sql}
            ORDER BY a.id DESC";
    $stmt = $conn->prepare($sql);
    if ($stmt) {
        if (!empty($bind_params)) {
            $stmt->bind_param($bind_types, ...$bind_params);
        }
        $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) {
            fputcsv($out, [
                csv_safe_cell($row['id']),
                csv_safe_cell($row['complaint_id']),
                csv_safe_cell($row['complaint_title'] ?? ''),
                csv_safe_cell($row['admin_name'] ?? ''),
                csv_safe_cell($row['admin_email'] ?? ''),
                csv_safe_cell($row['action_type']),
                csv_safe_cell($row['old_status'] ?? ''),
                csv_safe_cell($row['new_status'] ?? ''),
                csv_safe_cell($row['notes'] ?? ''),
                csv_safe_cell($row['created_at']),
            ]);
        }
        $stmt->close();
    }
    fclose($out);
    exit();
}

// Default: Complaints Export
$filter_status   = trim($_GET['status'] ?? '');
$filter_category = trim($_GET['category'] ?? '');
$filter_dept     = trim($_GET['dept'] ?? '');
$filter_overdue  = isset($_GET['overdue']) && $_GET['overdue'] === '1';
$search_query    = trim($_GET['q'] ?? '');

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

header('Content-Type: text/csv; charset=UTF-8');
header('Content-Disposition: attachment; filename="pucit_complaints_' . date('Y-m-d') . '.csv"');
echo "\xEF\xBB\xBF";

fputcsv($out, [
    'Ticket ID', 'Subject', 'Category', 'Assigned Department', 'Assigned Staff',
    'Priority', 'Status', 'Affected Votes', 'Anonymous', 'Complainant Name',
    'Complainant Email', 'Complainant Role', 'Resolution Rating', 'Resolution Feedback',
    'Reopen Count', 'Admin Notes', 'Created At', 'Updated At'
]);

$sql = "SELECT c.*,
               u.name AS student_name, u.email AS student_email, u.role AS user_role,
               a.name AS assigned_staff_name,
               (SELECT COUNT(*) FROM complaint_votes v WHERE v.complaint_id = c.id) AS vote_count
        FROM complaints c
        LEFT JOIN USERS u ON c.user_id = u.id
        LEFT JOIN USERS a ON c.assigned_to = a.id
        {$where_sql}
        ORDER BY c.id DESC";
$stmt = $conn->prepare($sql);
if ($stmt) {
    if (!empty($bind_values)) {
        $stmt->bind_param($bind_types, ...$bind_values);
    }
    $stmt->execute();
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) {
        fputcsv($out, [
            csv_safe_cell($row['id']),
            csv_safe_cell($row['title']),
            csv_safe_cell($row['category']),
            csv_safe_cell($row['assigned_dept'] ?? 'General Administration'),
            csv_safe_cell($row['assigned_staff_name'] ?? 'Unassigned'),
            csv_safe_cell($row['priority']),
            csv_safe_cell($row['status']),
            csv_safe_cell($row['vote_count'] ?? 0),
            !empty($row['is_anonymous']) ? 'Yes' : 'No',
            csv_safe_cell($row['student_name'] ?? ''),
            csv_safe_cell($row['student_email'] ?? ''),
            csv_safe_cell($row['user_role'] ?? 'student'),
            csv_safe_cell($row['resolution_rating'] ?? ''),
            csv_safe_cell($row['resolution_feedback'] ?? ''),
            csv_safe_cell($row['reopen_count'] ?? 0),
            csv_safe_cell($row['admin_notes'] ?? ''),
            csv_safe_cell($row['created_at']),
            csv_safe_cell($row['updated_at']),
        ]);
    }
    $stmt->close();
}
fclose($out);
exit();
