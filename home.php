<?php
// db.php handles: config, hardened session, DB connection, schema, auth & domain helpers
require_once "db.php";

// Ensure user is authenticated
require_login();

$user_id    = (int)($_SESSION["user_id"] ?? 0);
$user_name  = $_SESSION["user_name"] ?? "Student";
$user_email = $_SESSION["user_email"] ?? "";
$user_role  = $_SESSION["user_role"] ?? "student";

$complaint_msg   = "";
$complaint_error = "";

// Flash messages (Post/Redirect/Get pattern)
if (isset($_GET['submitted'])) {
    $sub_id = intval($_GET['submitted']);
    $complaint_msg = $_SESSION['flash_complaint_msg'] ?? "Your complaint #{$sub_id} has been submitted successfully to PUCIT Administration.";
    unset($_SESSION['flash_complaint_msg']);
}
if (!empty($_SESSION['flash_complaint_msg'])) {
    $complaint_msg = $_SESSION['flash_complaint_msg'];
    unset($_SESSION['flash_complaint_msg']);
}
if (!empty($_SESSION['flash_complaint_error'])) {
    $complaint_error = $_SESSION['flash_complaint_error'];
    unset($_SESSION['flash_complaint_error']);
}

// Helper to build redirect URL preserving active filters
$build_home_redirect = function(?int $open_ticket_id = null): string {
    $allowed = ['view', 'status', 'category', 'q', 'sort', 'page'];
    $params = [];
    foreach ($allowed as $k) {
        if (isset($_POST['ret_' . $k]) && $_POST['ret_' . $k] !== '') {
            $params[$k] = $_POST['ret_' . $k];
        } elseif (isset($_GET[$k]) && $_GET[$k] !== '') {
            $params[$k] = $_GET[$k];
        }
    }
    if ($open_ticket_id !== null && $open_ticket_id > 0) {
        $params['open_ticket'] = $open_ticket_id;
    }
    $qs = http_build_query($params);
    return 'home.php' . ($qs ? '?' . $qs : '');
};

// ---- Handle POST Actions ----
if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $csrf = $_POST["csrf_token"] ?? "";

    // 1. Toggle Upvote ("Affected Too")
    if (isset($_POST["toggle_vote"])) {
        $cid = intval($_POST["complaint_id"] ?? 0);
        if (!verify_csrf($csrf)) {
            $_SESSION['flash_complaint_error'] = "Security validation failed. Please refresh and try again.";
        } elseif ($cid > 0 && $conn && !$conn->connect_error) {
            $chk = $conn->prepare("SELECT id FROM complaints WHERE id = ? LIMIT 1");
            $exists = false;
            if ($chk) {
                $chk->bind_param("i", $cid);
                $chk->execute();
                $chk->store_result();
                $exists = $chk->num_rows > 0;
                $chk->close();
            }
            if ($exists) {
                $v_chk = $conn->prepare("SELECT id FROM complaint_votes WHERE complaint_id = ? AND user_id = ? LIMIT 1");
                $already = false;
                if ($v_chk) {
                    $v_chk->bind_param("ii", $cid, $user_id);
                    $v_chk->execute();
                    $v_chk->store_result();
                    $already = $v_chk->num_rows > 0;
                    $v_chk->close();
                }
                if ($already) {
                    $del = $conn->prepare("DELETE FROM complaint_votes WHERE complaint_id = ? AND user_id = ?");
                    if ($del) {
                        $del->bind_param("ii", $cid, $user_id);
                        $del->execute();
                        $del->close();
                    }
                } else {
                    $ins = $conn->prepare("INSERT IGNORE INTO complaint_votes (complaint_id, user_id) VALUES (?, ?)");
                    if ($ins) {
                        $ins->bind_param("ii", $cid, $user_id);
                        $ins->execute();
                        $ins->close();
                    }
                }
            }
        }
        $open_after = !empty($_POST['from_modal']) ? $cid : null;
        header("Location: " . $build_home_redirect($open_after));
        exit();
    }

    // 2. Withdraw Pending Complaint
    if (isset($_POST["withdraw_complaint"])) {
        $del_id = intval($_POST["complaint_id"] ?? 0);
        if (!verify_csrf($csrf)) {
            $_SESSION['flash_complaint_error'] = "Security validation failed. Please refresh and try again.";
        } elseif ($del_id > 0 && $conn && !$conn->connect_error) {
            $chk = $conn->prepare("SELECT status, image_path FROM complaints WHERE id = ? AND user_id = ? LIMIT 1");
            if ($chk) {
                $chk->bind_param("ii", $del_id, $user_id);
                $chk->execute();
                $chk_res = $chk->get_result();
                if ($row = $chk_res->fetch_assoc()) {
                    if ($row['status'] === 'Pending') {
                        // Collect all attached files before cascade delete
                        $files_to_remove = [];
                        if (!empty($row['image_path'])) {
                            $files_to_remove[] = $row['image_path'];
                        }
                        $img_q = $conn->prepare("SELECT file_path FROM complaint_images WHERE complaint_id = ?");
                        if ($img_q) {
                            $img_q->bind_param("i", $del_id);
                            $img_q->execute();
                            $img_res = $img_q->get_result();
                            while ($ir = $img_res->fetch_assoc()) {
                                $files_to_remove[] = $ir['file_path'];
                            }
                            $img_q->close();
                        }

                        $del = $conn->prepare("DELETE FROM complaints WHERE id = ? AND user_id = ? AND status = 'Pending'");
                        if ($del) {
                            $del->bind_param("ii", $del_id, $user_id);
                            if ($del->execute() && $del->affected_rows > 0) {
                                foreach (array_unique($files_to_remove) as $fp) {
                                    $full = __DIR__ . '/' . ltrim($fp, '/');
                                    if (is_file($full)) @unlink($full);
                                }
                                $_SESSION['flash_complaint_msg'] = "Complaint #{$del_id} has been withdrawn.";
                            } else {
                                $_SESSION['flash_complaint_error'] = "Could not withdraw complaint #{$del_id}.";
                            }
                            $del->close();
                        }
                    } else {
                        $_SESSION['flash_complaint_error'] = "Only 'Pending' complaints can be withdrawn.";
                    }
                } else {
                    $_SESSION['flash_complaint_error'] = "Complaint not found or access denied.";
                }
                $chk->close();
            }
        }
        header("Location: " . $build_home_redirect(null));
        exit();
    }

    // 3. Edit Pending Complaint
    if (isset($_POST["edit_complaint"])) {
        $cid         = intval($_POST["complaint_id"] ?? 0);
        $title       = trim($_POST["title"] ?? "");
        $category    = trim($_POST["category"] ?? "");
        $priority    = trim($_POST["priority"] ?? "Medium");
        $description = trim($_POST["description"] ?? "");
        $isAnonymous = isset($_POST["anonymous"]) ? 1 : 0;
        $valid_priorities = ['Low', 'Medium', 'High'];

        if (!verify_csrf($csrf)) {
            $_SESSION['flash_complaint_error'] = "Security validation failed. Please refresh and try again.";
        } elseif ($cid <= 0 || empty($title) || empty($category) || empty($description)) {
            $_SESSION['flash_complaint_error'] = "All required complaint fields must be filled in.";
        } elseif (strlen($title) > 200) {
            $_SESSION['flash_complaint_error'] = "Complaint title must be 200 characters or fewer.";
        } elseif (!in_array($priority, $valid_priorities, true)) {
            $_SESSION['flash_complaint_error'] = "Invalid priority level.";
        } elseif ($conn && !$conn->connect_error) {
            $chk = $conn->prepare("SELECT status, image_path FROM complaints WHERE id = ? AND user_id = ? LIMIT 1");
            if ($chk) {
                $chk->bind_param("ii", $cid, $user_id);
                $chk->execute();
                $chk_res = $chk->get_result();
                $existing = $chk_res ? $chk_res->fetch_assoc() : null;
                $chk->close();

                if (!$existing) {
                    $_SESSION['flash_complaint_error'] = "Complaint not found or access denied.";
                } elseif ($existing['status'] !== 'Pending') {
                    $_SESSION['flash_complaint_error'] = "Only 'Pending' complaints can be edited.";
                } else {
                    // Remove selected images if requested
                    $remove_ids = array_filter(array_map('intval', $_POST['remove_image_ids'] ?? []));
                    if (!empty($remove_ids)) {
                        foreach ($remove_ids as $rid) {
                            $rq = $conn->prepare("SELECT file_path FROM complaint_images WHERE id = ? AND complaint_id = ? LIMIT 1");
                            if ($rq) {
                                $rq->bind_param("ii", $rid, $cid);
                                $rq->execute();
                                $rq->bind_result($rfp);
                                if ($rq->fetch() && $rfp) {
                                    $full = __DIR__ . '/' . ltrim($rfp, '/');
                                    if (is_file($full)) @unlink($full);
                                }
                                $rq->close();
                            }
                            $rd = $conn->prepare("DELETE FROM complaint_images WHERE id = ? AND complaint_id = ?");
                            if ($rd) {
                                $rd->bind_param("ii", $rid, $cid);
                                $rd->execute();
                                $rd->close();
                            }
                        }
                    }

                    // Count remaining images
                    $cnt_q = $conn->prepare("SELECT COUNT(*) FROM complaint_images WHERE complaint_id = ?");
                    $existing_img_count = 0;
                    if ($cnt_q) {
                        $cnt_q->bind_param("i", $cid);
                        $cnt_q->execute();
                        $cnt_q->bind_result($existing_img_count);
                        $cnt_q->fetch();
                        $cnt_q->close();
                    }

                    // Process newly added images (cap total at 4)
                    $remaining_slots = max(0, 4 - (int)$existing_img_count);
                    $upload_res = ['files' => [], 'error' => ''];
                    if (isset($_FILES['images'])) {
                        if ($remaining_slots === 0) {
                            $has_new = false;
                            foreach ((array)($_FILES['images']['error'] ?? []) as $er) {
                                if ($er !== UPLOAD_ERR_NO_FILE) { $has_new = true; break; }
                            }
                            if ($has_new) {
                                $upload_res['error'] = "This complaint already has the maximum of 4 images.";
                            }
                        } else {
                            $upload_res = process_uploaded_images($_FILES['images'], $remaining_slots);
                        }
                    }

                    if (!empty($upload_res['error'])) {
                        $_SESSION['flash_complaint_error'] = $upload_res['error'];
                    } else {
                        foreach ($upload_res['files'] as $f) {
                            $img_stmt = $conn->prepare("INSERT INTO complaint_images (complaint_id, file_path, original_name, file_size, mime_type) VALUES (?, ?, ?, ?, ?)");
                            if ($img_stmt) {
                                $img_stmt->bind_param("issis", $cid, $f['file_path'], $f['original_name'], $f['file_size'], $f['mime_type']);
                                $img_stmt->execute();
                                $img_stmt->close();
                            }
                        }

                        // Sync primary image_path to first remaining image (preserve legacy image_path if none in complaint_images)
                        $first_img = null;
                        $fq = $conn->prepare("SELECT file_path FROM complaint_images WHERE complaint_id = ? ORDER BY id ASC LIMIT 1");
                        if ($fq) {
                            $fq->bind_param("i", $cid);
                            $fq->execute();
                            $fq->bind_result($first_img);
                            $fq->fetch();
                            $fq->close();
                        }
                        if ($first_img === null && !empty($existing['image_path']) && empty($remove_ids) && (int)$existing_img_count === 0) {
                            $first_img = $existing['image_path'];
                        }

                        // Lookup category_id and default department
                        $category_id = null;
                        $cat_stmt = $conn->prepare("SELECT id FROM categories WHERE name = ? LIMIT 1");
                        if ($cat_stmt) {
                            $cat_stmt->bind_param("s", $category);
                            $cat_stmt->execute();
                            $cat_stmt->bind_result($found_cid);
                            if ($cat_stmt->fetch()) $category_id = $found_cid;
                            $cat_stmt->close();
                        }
                        $dept = default_dept_for_category($category);

                        $upd = $conn->prepare("UPDATE complaints SET title = ?, category_id = ?, category = ?, priority = ?, description = ?, is_anonymous = ?, image_path = ?, assigned_dept = ? WHERE id = ? AND user_id = ? AND status = 'Pending'");
                        if ($upd) {
                            $upd->bind_param("sisssissii", $title, $category_id, $category, $priority, $description, $isAnonymous, $first_img, $dept, $cid, $user_id);
                            if ($upd->execute()) {
                                $_SESSION['flash_complaint_msg'] = "Complaint #{$cid} updated successfully.";
                            } else {
                                $_SESSION['flash_complaint_error'] = "Failed to update complaint: " . htmlspecialchars($conn->error);
                            }
                            $upd->close();
                        }
                    }
                }
            }
        }
        header("Location: " . $build_home_redirect($cid));
        exit();
    }

    // 4. Add Follow-up Comment (Two-Way Thread)
    if (isset($_POST["add_comment"])) {
        $cid     = intval($_POST["complaint_id"] ?? 0);
        $message = trim($_POST["comment_message"] ?? "");
        if (!verify_csrf($csrf)) {
            $_SESSION['flash_complaint_error'] = "Security validation failed.";
        } elseif ($cid <= 0 || $message === '') {
            $_SESSION['flash_complaint_error'] = "Please enter a reply message.";
        } elseif ($conn && !$conn->connect_error) {
            $chk = $conn->prepare("SELECT title, user_id, assigned_to FROM complaints WHERE id = ? LIMIT 1");
            if ($chk) {
                $chk->bind_param("i", $cid);
                $chk->execute();
                $res = $chk->get_result();
                $c_row = $res ? $res->fetch_assoc() : null;
                $chk->close();

                if ($c_row && ((int)$c_row['user_id'] === $user_id || $user_role === 'admin')) {
                    $is_admin_reply = ($user_role === 'admin') ? 1 : 0;
                    $ins = $conn->prepare("INSERT INTO complaint_comments (complaint_id, user_id, message, is_admin) VALUES (?, ?, ?, ?)");
                    if ($ins) {
                        $ins->bind_param("iisi", $cid, $user_id, $message, $is_admin_reply);
                        if ($ins->execute()) {
                            if ($is_admin_reply) {
                                create_notification((int)$c_row['user_id'], $cid, "New Reply on Ticket #{$cid}", "Administration replied on \"{$c_row['title']}\".", "home.php?view=my&open_ticket={$cid}");
                            } else {
                                if (!empty($c_row['assigned_to'])) {
                                    create_notification((int)$c_row['assigned_to'], $cid, "Follow-up on Ticket #{$cid}", "Complainant replied on \"{$c_row['title']}\".", "admin/index.php?open_ticket={$cid}");
                                } else {
                                    notify_all_admins($cid, "Follow-up on Ticket #{$cid}", "Complainant replied on \"{$c_row['title']}\".", "admin/index.php?open_ticket={$cid}");
                                }
                            }
                            $_SESSION['flash_complaint_msg'] = "Your reply on ticket #{$cid} has been posted.";
                        }
                        $ins->close();
                    }
                } else {
                    $_SESSION['flash_complaint_error'] = "Only the ticket owner or administration can reply to this ticket.";
                }
            }
        }
        header("Location: " . $build_home_redirect($cid));
        exit();
    }

    // 5. Rate Resolved Complaint
    if (isset($_POST["rate_resolution"])) {
        $cid      = intval($_POST["complaint_id"] ?? 0);
        $rating   = intval($_POST["rating"] ?? 0);
        $feedback = trim($_POST["feedback"] ?? "");

        if (!verify_csrf($csrf)) {
            $_SESSION['flash_complaint_error'] = "Security validation failed.";
        } elseif ($cid <= 0 || $rating < 1 || $rating > 5) {
            $_SESSION['flash_complaint_error'] = "Please select a rating between 1 and 5 stars.";
        } elseif ($conn && !$conn->connect_error) {
            $feedback = mb_strimwidth($feedback, 0, 500, '');
            $upd = $conn->prepare("UPDATE complaints SET resolution_rating = ?, resolution_feedback = ? WHERE id = ? AND user_id = ? AND status = 'Resolved'");
            if ($upd) {
                $upd->bind_param("isii", $rating, $feedback, $cid, $user_id);
                $upd->execute();
                if ($upd->affected_rows > 0) {
                    $_SESSION['flash_complaint_msg'] = "Thank you for rating the resolution of Ticket #{$cid} ({$rating}/5)!";
                } else {
                    $_SESSION['flash_complaint_error'] = "Only your resolved tickets can be rated.";
                }
                $upd->close();
            }
        }
        header("Location: " . $build_home_redirect($cid));
        exit();
    }

    // 6. Reopen Resolved Complaint
    if (isset($_POST["reopen_complaint"])) {
        $cid    = intval($_POST["complaint_id"] ?? 0);
        $reason = trim($_POST["reopen_reason"] ?? "");

        if (!verify_csrf($csrf)) {
            $_SESSION['flash_complaint_error'] = "Security validation failed.";
        } elseif ($cid <= 0 || $reason === '') {
            $_SESSION['flash_complaint_error'] = "Please provide a reason for reopening the ticket.";
        } elseif ($conn && !$conn->connect_error) {
            $chk = $conn->prepare("SELECT title, status, assigned_to FROM complaints WHERE id = ? AND user_id = ? LIMIT 1");
            if ($chk) {
                $chk->bind_param("ii", $cid, $user_id);
                $chk->execute();
                $res = $chk->get_result();
                $c_row = $res ? $res->fetch_assoc() : null;
                $chk->close();

                if ($c_row && $c_row['status'] === 'Resolved') {
                    $upd = $conn->prepare("UPDATE complaints SET status = 'Pending', reopen_count = reopen_count + 1 WHERE id = ? AND user_id = ?");
                    if ($upd) {
                        $upd->bind_param("ii", $cid, $user_id);
                        if ($upd->execute()) {
                            $log = $conn->prepare("INSERT INTO admin_actions (complaint_id, admin_id, action_type, old_status, new_status, notes) VALUES (?, ?, 'reopened', 'Resolved', 'Pending', ?)");
                            if ($log) {
                                $log->bind_param("iis", $cid, $user_id, $reason);
                                $log->execute();
                                $log->close();
                            }
                            if (!empty($c_row['assigned_to'])) {
                                create_notification((int)$c_row['assigned_to'], $cid, "Ticket #{$cid} Reopened", "Complainant reopened \"{$c_row['title']}\": {$reason}", "admin/index.php?open_ticket={$cid}");
                            } else {
                                notify_all_admins($cid, "Ticket #{$cid} Reopened", "Complainant reopened \"{$c_row['title']}\": {$reason}", "admin/index.php?open_ticket={$cid}");
                            }
                            send_system_email(SUPPORT_EMAIL, "PUCIT Portal - Ticket #{$cid} Reopened", "Ticket #{$cid} (\"{$c_row['title']}\") was reopened by {$user_name}.\n\nReason:\n{$reason}\n\nView: " . app_url("admin/index.php?open_ticket={$cid}"));
                            $_SESSION['flash_complaint_msg'] = "Ticket #{$cid} has been reopened and returned to Pending queue.";
                        }
                        $upd->close();
                    }
                } else {
                    $_SESSION['flash_complaint_error'] = "Only your resolved tickets can be reopened.";
                }
            }
        }
        header("Location: " . $build_home_redirect($cid));
        exit();
    }

    // 7. Submit New Complaint (with Multi-Image support)
    if (isset($_POST["submit_complaint"])) {
        $title = trim($_POST["title"] ?? "");
        $category = trim($_POST["category"] ?? "");
        $priority = trim($_POST["priority"] ?? "Medium");
        $description = trim($_POST["description"] ?? "");
        $valid_priorities = ['Low', 'Medium', 'High'];

        if (!verify_csrf($csrf)) {
            $complaint_error = "Security validation failed. Please refresh the page and try again.";
        } elseif (!check_rate_limit('user_' . $user_id, 'submit_complaint', 10, 3600)) {
            $complaint_error = "You have submitted too many complaints recently. Please wait before submitting another.";
        } elseif (empty($title) || empty($category) || empty($description)) {
            $complaint_error = "Please fill in all complaint details.";
        } elseif (strlen($title) > 200) {
            $complaint_error = "Complaint title must be 200 characters or fewer.";
        } elseif (!in_array($priority, $valid_priorities, true)) {
            $complaint_error = "Invalid priority selected.";
        } elseif (!$conn || $conn->connect_error) {
            $complaint_error = "Database connection error. Please try again later.";
        } else {
            // Handle optional multi-image upload (max 4 images)
            $upload_res = ['files' => [], 'error' => ''];
            if (isset($_FILES['images'])) {
                $upload_res = process_uploaded_images($_FILES['images'], 4);
            } elseif (isset($_FILES['image'])) {
                $upload_res = process_uploaded_images($_FILES['image'], 1);
            }

            if (!empty($upload_res['error'])) {
                $complaint_error = $upload_res['error'];
            }

            $uploaded_files = $upload_res['files'];
            $image_path = !empty($uploaded_files) ? $uploaded_files[0]['file_path'] : null;
            $isAnonymous = isset($_POST['anonymous']) ? 1 : 0;

            if (empty($complaint_error)) {
                $category_id = null;
                $cat_stmt = $conn->prepare("SELECT id FROM categories WHERE name = ? LIMIT 1");
                if ($cat_stmt) {
                    $cat_stmt->bind_param("s", $category);
                    $cat_stmt->execute();
                    $cat_stmt->bind_result($found_cid);
                    if ($cat_stmt->fetch()) {
                        $category_id = $found_cid;
                    }
                    $cat_stmt->close();
                }

                $assigned_dept = default_dept_for_category($category);

                $ins = $conn->prepare("INSERT INTO complaints (user_id, user_name, title, category_id, category, description, priority, status, image_path, is_anonymous, assigned_dept) VALUES (?, ?, ?, ?, ?, ?, ?, 'Pending', ?, ?, ?)");
                if ($ins) {
                    $ins->bind_param("ississssis", $user_id, $user_name, $title, $category_id, $category, $description, $priority, $image_path, $isAnonymous, $assigned_dept);
                    if ($ins->execute()) {
                        $complaint_id = $ins->insert_id;
                        increment_rate_limit('user_' . $user_id, 'submit_complaint');

                        foreach ($uploaded_files as $uf) {
                            $img_stmt = $conn->prepare("INSERT INTO complaint_images (complaint_id, file_path, original_name, file_size, mime_type) VALUES (?, ?, ?, ?, ?)");
                            if ($img_stmt) {
                                $img_stmt->bind_param("issis", $complaint_id, $uf['file_path'], $uf['original_name'], $uf['file_size'], $uf['mime_type']);
                                $img_stmt->execute();
                                $img_stmt->close();
                            }
                        }

                        // In-app admin notification bell
                        notify_all_admins($complaint_id, "New Ticket #{$complaint_id} ({$priority})", "{$title} — {$category}", "admin/index.php?open_ticket={$complaint_id}");

                        // Dispatch email alert to Administration
                        $user_role_label = ($user_role === 'teacher') ? 'Teacher / Faculty' : 'Student';
                        $admin_sub = "PUCIT Portal - New Complaint Lodged (#{$complaint_id})";
                        $admin_msg = "A new complaint has been lodged on the PUCIT Complaint Portal.\n\n"
                                   . "Ticket ID: #{$complaint_id}\n"
                                   . "Subject: {$title}\n"
                                   . "Category: {$category}\n"
                                   . "Department: {$assigned_dept}\n"
                                   . "Priority: {$priority}\n"
                                   . "Complainant Role: {$user_role_label}\n"
                                   . "Submitted By: " . ($isAnonymous ? "Anonymous (Identity Protected in Public Feed)" : $user_name . " ({$user_email})") . "\n\n"
                                   . "Description:\n{$description}\n\n"
                                   . "Review on Admin Panel: " . app_url("admin/index.php?open_ticket={$complaint_id}");
                        send_system_email(SUPPORT_EMAIL, $admin_sub, $admin_msg);

                        if (!empty($user_email)) {
                            $user_sub = "PUCIT Portal - Complaint Received (Ticket #{$complaint_id})";
                            $user_msg = "Dear {$user_name},\n\n"
                                      . "Your complaint has been successfully recorded by PUCIT Administration.\n\n"
                                      . "Ticket ID: #{$complaint_id}\n"
                                      . "Subject: {$title}\n"
                                      . "Category: {$category}\n"
                                      . "Assigned Department: {$assigned_dept}\n"
                                      . "Status: Pending Review\n\n"
                                      . "You can track the progress of your grievance at: " . app_url('home.php') . "\n\n"
                                      . "Regards,\nPUCIT Administration";
                            send_system_email($user_email, $user_sub, $user_msg);
                        }

                        $_SESSION['flash_complaint_msg'] = "Your complaint #{$complaint_id} has been submitted successfully to PUCIT Administration.";
                        $ins->close();
                        header("Location: home.php?submitted={$complaint_id}");
                        exit();
                    } else {
                        $complaint_error = "Error submitting complaint: " . htmlspecialchars($conn->error);
                    }
                    $ins->close();
                } else {
                    $complaint_error = "Statement preparation error: " . htmlspecialchars($conn->error);
                }
            }
        }
    }
}

// ---- Fetch Stats, Notices, Complaints, Images, Comments ----
$total_count = 0;
$pending_count = 0;
$progress_count = 0;
$resolved_count = 0;
$dismissed_count = 0;
$complaints_list = [];
$pinned_notices = [];
$complaint_images_map = [];
$complaint_comments_map = [];
$complaint_history = [];
$categories_list = [];

$view_scope = trim($_GET['view'] ?? 'my');
if ($view_scope !== 'all') {
    $view_scope = 'my';
}

$filter_status   = trim($_GET['status'] ?? '');
$filter_category = trim($_GET['category'] ?? '');
$search_query    = trim($_GET['q'] ?? '');
$sort_mode       = trim($_GET['sort'] ?? 'newest');
$open_ticket_id  = intval($_GET['open_ticket'] ?? 0);
$valid_statuses  = ['Pending', 'In Review', 'Resolved', 'Dismissed'];

if ($conn && !$conn->connect_error) {
    // Active pinned campus notices
    $n_res = $conn->query("SELECT id, title, message, notice_type, created_at FROM campus_notices WHERE is_active = 1 ORDER BY id DESC LIMIT 5");
    if ($n_res) {
        while ($nr = $n_res->fetch_assoc()) {
            $pinned_notices[] = $nr;
        }
    }

    // Stats query
    $scope_condition = ($view_scope === 'my') ? "WHERE user_id = " . intval($user_id) : "WHERE 1=1";
    $st = $conn->query("SELECT
        COUNT(*) as total,
        SUM(CASE WHEN status = 'Pending' THEN 1 ELSE 0 END) as pending,
        SUM(CASE WHEN status = 'In Review' THEN 1 ELSE 0 END) as in_review,
        SUM(CASE WHEN status = 'Resolved' THEN 1 ELSE 0 END) as resolved,
        SUM(CASE WHEN status = 'Dismissed' THEN 1 ELSE 0 END) as dismissed
        FROM complaints {$scope_condition}");

    if ($st && $row = $st->fetch_assoc()) {
        $total_count     = (int)($row["total"] ?? 0);
        $pending_count   = (int)($row["pending"] ?? 0);
        $progress_count  = (int)($row["in_review"] ?? 0);
        $resolved_count  = (int)($row["resolved"] ?? 0);
        $dismissed_count = (int)($row["dismissed"] ?? 0);
    }

    // Build filter clause
    $where = [];
    $bind_types = '';
    $bind_params = [];

    if ($view_scope === 'my') {
        $where[] = "c.user_id = ?";
        $bind_types .= 'i';
        $bind_params[] = $user_id;
    }

    if ($filter_status !== '' && in_array($filter_status, $valid_statuses)) {
        $where[] = "c.status = ?";
        $bind_types .= 's';
        $bind_params[] = $filter_status;
    }

    if ($filter_category !== '') {
        $where[] = "c.category = ?";
        $bind_types .= 's';
        $bind_params[] = $filter_category;
    }

    if ($search_query !== '') {
        $clean_id = ltrim($search_query, '#');
        if (ctype_digit($clean_id)) {
            $where[] = "(c.title LIKE ? OR c.description LIKE ? OR c.id = ?)";
            $bind_types .= 'ssi';
            $like = "%{$search_query}%";
            $bind_params[] = $like;
            $bind_params[] = $like;
            $bind_params[] = intval($clean_id);
        } else {
            $where[] = "(c.title LIKE ? OR c.description LIKE ?)";
            $bind_types .= 'ss';
            $like = "%{$search_query}%";
            $bind_params[] = $like;
            $bind_params[] = $like;
        }
    }

    $where_sql = count($where) > 0 ? "WHERE " . implode(" AND ", $where) : "";

    // Pagination calculation
    $per_page = 10;
    $page = max(1, intval($_GET['page'] ?? 1));
    $cnt_stmt = $conn->prepare("SELECT COUNT(*) AS cnt FROM complaints c LEFT JOIN USERS u ON c.user_id = u.id " . $where_sql);
    $total_filtered = 0;
    if ($cnt_stmt) {
        if (!empty($bind_params)) {
            $cnt_stmt->bind_param($bind_types, ...$bind_params);
        }
        $cnt_stmt->execute();
        $cnt_res = $cnt_stmt->get_result();
        if ($cr = $cnt_res->fetch_assoc()) {
            $total_filtered = (int)$cr['cnt'];
        }
        $cnt_stmt->close();
    }
    $total_pages = max(1, (int)ceil($total_filtered / $per_page));
    if ($page > $total_pages) $page = $total_pages;
    $offset = ($page - 1) * $per_page;

    $order_sql = ($sort_mode === 'votes') ? "ORDER BY vote_count DESC, c.id DESC" : "ORDER BY c.id DESC";

    $sql = "SELECT c.*, u.role AS complainant_role, u.name AS complainant_name,
                   a.name AS assigned_staff_name,
                   (SELECT COUNT(*) FROM complaint_votes v WHERE v.complaint_id = c.id) AS vote_count,
                   (SELECT COUNT(*) FROM complaint_votes v2 WHERE v2.complaint_id = c.id AND v2.user_id = ?) AS user_voted
            FROM complaints c
            LEFT JOIN USERS u ON c.user_id = u.id
            LEFT JOIN USERS a ON c.assigned_to = a.id
            {$where_sql}
            {$order_sql}
            LIMIT ? OFFSET ?";

    $stmt = $conn->prepare($sql);
    if ($stmt) {
        $limit_types = 'i' . $bind_types . 'ii';
        $limit_params = array_merge([$user_id], $bind_params, [$per_page, $offset]);
        $stmt->bind_param($limit_types, ...$limit_params);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($r = $res->fetch_assoc()) {
            $complaints_list[] = $r;
        }
        $stmt->close();
    }

    if (!empty($complaints_list)) {
        $c_ids = array_map(function($c) { return intval($c['id']); }, $complaints_list);
        $in_clause = implode(',', $c_ids);

        // Action history
        $hist_sql = "SELECT a.*, u.name AS handler_name, u.role AS handler_role
                     FROM admin_actions a
                     LEFT JOIN USERS u ON a.admin_id = u.id
                     WHERE a.complaint_id IN ({$in_clause})
                     ORDER BY a.id ASC";
        $hist_res = $conn->query($hist_sql);
        if ($hist_res) {
            while ($h = $hist_res->fetch_assoc()) {
                $complaint_history[$h['complaint_id']][] = $h;
            }
        }

        // Multi-images
        $img_res = $conn->query("SELECT id, complaint_id, file_path, original_name FROM complaint_images WHERE complaint_id IN ({$in_clause}) ORDER BY id ASC");
        if ($img_res) {
            while ($ir = $img_res->fetch_assoc()) {
                $complaint_images_map[$ir['complaint_id']][] = $ir;
            }
        }

        // Comments thread
        $cmt_res = $conn->query("SELECT cm.*, u.name AS author_name, u.role AS author_role
                                 FROM complaint_comments cm
                                 LEFT JOIN USERS u ON cm.user_id = u.id
                                 WHERE cm.complaint_id IN ({$in_clause})
                                 ORDER BY cm.id ASC");
        if ($cmt_res) {
            while ($cm = $cmt_res->fetch_assoc()) {
                $complaint_comments_map[$cm['complaint_id']][] = $cm;
            }
        }
    }

    // Active categories
    $cat_res = $conn->query("SELECT id, name FROM categories WHERE is_active = 1 ORDER BY sort_order ASC, name ASC");
    if ($cat_res) {
        while ($cat = $cat_res->fetch_assoc()) {
            $categories_list[] = $cat;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>PUCIT Complaint Platform - Home Dashboard</title>
    <link rel="icon" type="image/svg+xml" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='%230e2a47'><path d='M12 3L1 9L12 15L21 10.09V17H23V9M5 13.18V17.18C5 19.94 8.13 22 12 22C15.87 22 19 19.94 19 17.18V13.18L12 17L5 13.18Z'/></svg>">
    <link rel="stylesheet" href="style.css?v=<?= filemtime(__DIR__ . '/style.css') ?>">
</head>
<body>

    <!-- Main Navigation Bar -->
    <nav class="navbar">
        <div class="nav-container">
            <a href="home.php" class="nav-brand">
                <div class="nav-logo-icon">
                    <svg width="24" height="24" style="width: 24px; height: 24px;" fill="currentColor" viewBox="0 0 24 24">
                        <path d="M12 3L1 9L12 15L21 10.09V17H23V9M5 13.18V17.18C5 19.94 8.13 22 12 22C15.87 22 19 19.94 19 17.18V13.18L12 17L5 13.18Z" />
                    </svg>
                </div>
                <div>
                    <div class="nav-title-text">PUCIT Complaint Portal</div>
                    <div class="nav-subtitle-text"><?= $user_role === 'teacher' ? 'Faculty Portal' : 'Student Grievance System' ?></div>
                </div>
            </a>

            <div class="nav-actions">
                <?php if ($user_role === 'admin'): ?>
                    <a href="admin/index.php" class="btn btn-nav" style="border-color: rgba(245, 158, 11, 0.45); color: #fbbf24 !important;" title="Access Administrative Dashboard">
                        <svg width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z" />
                        </svg>
                        <span>Admin Panel</span>
                    </a>
                <?php endif; ?>
                <?= render_notification_bell($user_id, '') ?>
                <a href="profile.php" class="btn btn-nav" title="Manage your profile and security">
                    <svg width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z" />
                    </svg>
                    <span>Profile</span>
                </a>
                <div class="user-profile-badge">
                    <div class="user-avatar"><?= strtoupper(substr($user_name, 0, 1)) ?></div>
                    <span><?= htmlspecialchars($user_name) ?></span>
                </div>
                <a href="logout.php" class="btn btn-logout" title="Sign out">
                    <svg width="15" height="15" style="width: 15px; height: 15px;" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1" />
                    </svg>
                    <span>Logout</span>
                </a>
            </div>
        </div>
    </nav>

    <div class="dashboard-container">

        <!-- Hero Welcome -->
        <div class="hero-welcome">
            <div class="hero-text">
                <h1>Welcome back, <?= htmlspecialchars($user_name) ?>! 👋</h1>
                <p>Welcome to the official PUCIT Grievance &amp; Complaint Redressal Platform. Report facility issues, computer lab problems, or academic inquiries directly to college administration.</p>
            </div>
            <a href="#new-complaint" class="btn btn-accent">
                <svg width="18" height="18" style="width: 18px; height: 18px;" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4" />
                </svg>
                <span>File New Complaint</span>
            </a>
        </div>

        <!-- Pinned Campus Notices -->
        <?php if (!empty($pinned_notices)): ?>
            <div class="campus-notices-stack">
                <?php foreach ($pinned_notices as $pn): ?>
                    <div class="campus-notice campus-notice-<?= htmlspecialchars($pn['notice_type']) ?>">
                        <div class="campus-notice-icon">
                            <?= $pn['notice_type'] === 'warning' ? '⚠️' : ($pn['notice_type'] === 'success' ? '✅' : '📢') ?>
                        </div>
                        <div style="flex:1;">
                            <div style="font-weight:700; font-size:14px;">
                                <?= htmlspecialchars($pn['title']) ?>
                                <span style="font-weight:500; font-size:11.5px; opacity:0.75; margin-left:6px;">• <?= date('M d, Y', strtotime($pn['created_at'])) ?></span>
                            </div>
                            <div style="font-size:13px; margin-top:2px;"><?= htmlspecialchars($pn['message']) ?></div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <!-- Quick Stats Cards -->
        <div class="stats-grid">
            <a href="home.php?view=<?= urlencode($view_scope) ?>" class="stat-card" style="text-decoration:none; <?= $filter_status === '' ? 'border-color:var(--secondary);' : '' ?>">
                <div class="stat-icon total">📋</div>
                <div>
                    <div class="stat-number"><?= $total_count ?></div>
                    <div class="stat-title"><?= $view_scope === 'my' ? 'My Total Lodged' : 'Campus Total' ?></div>
                </div>
            </a>

            <a href="home.php?view=<?= urlencode($view_scope) ?>&status=Pending" class="stat-card" style="text-decoration:none; <?= $filter_status === 'Pending' ? 'border-color:var(--secondary);' : '' ?>">
                <div class="stat-icon pending">⏳</div>
                <div>
                    <div class="stat-number"><?= $pending_count ?></div>
                    <div class="stat-title">Pending Review</div>
                </div>
            </a>

            <a href="home.php?view=<?= urlencode($view_scope) ?>&status=In+Review" class="stat-card" style="text-decoration:none; <?= $filter_status === 'In Review' ? 'border-color:var(--secondary);' : '' ?>">
                <div class="stat-icon progress">⚙️</div>
                <div>
                    <div class="stat-number"><?= $progress_count ?></div>
                    <div class="stat-title">In Review</div>
                </div>
            </a>

            <a href="home.php?view=<?= urlencode($view_scope) ?>&status=Resolved" class="stat-card" style="text-decoration:none; <?= $filter_status === 'Resolved' ? 'border-color:var(--secondary);' : '' ?>">
                <div class="stat-icon resolved">✅</div>
                <div>
                    <div class="stat-number"><?= $resolved_count ?></div>
                    <div class="stat-title">Resolved</div>
                </div>
            </a>

            <?php if ($dismissed_count > 0): ?>
            <a href="home.php?view=<?= urlencode($view_scope) ?>&status=Dismissed" class="stat-card" style="text-decoration:none; <?= $filter_status === 'Dismissed' ? 'border-color:var(--secondary);' : '' ?>">
                <div class="stat-icon dismissed">🚫</div>
                <div>
                    <div class="stat-number"><?= $dismissed_count ?></div>
                    <div class="stat-title">Dismissed</div>
                </div>
            </a>
            <?php endif; ?>
        </div>

        <!-- View Scope Tabs -->
        <div style="display: flex; gap: 8px; margin-bottom: 20px; flex-wrap: wrap; align-items: center;">
            <a href="home.php?view=my" class="btn <?= $view_scope === 'my' ? 'btn-primary' : 'btn-outline' ?> btn-sm" style="display: inline-flex; align-items: center; gap: 6px; font-weight: 600;">
                <span>📋</span>
                <span>My Complaints</span>
            </a>
            <a href="home.php?view=all" class="btn <?= $view_scope === 'all' ? 'btn-primary' : 'btn-outline' ?> btn-sm" style="display: inline-flex; align-items: center; gap: 6px; font-weight: 600;">
                <span>🌐</span>
                <span>Campus Grievances &amp; Resolutions</span>
            </a>
        </div>

        <?php if (!empty($complaint_msg)): ?>
            <div class="alert alert-success"><span><?= htmlspecialchars($complaint_msg) ?></span></div>
        <?php endif; ?>
        <?php if (!empty($complaint_error)): ?>
            <div class="alert alert-danger"><span><?= htmlspecialchars($complaint_error) ?></span></div>
        <?php endif; ?>

        <!-- Main Content Area -->
        <div class="dashboard-grid">
            <!-- Left: Complaints History -->
            <div class="panel">
                <div class="panel-header">
                    <h3 class="panel-title">
                        <svg width="18" height="18" style="width: 18px; height: 18px;" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2" />
                        </svg>
                        <span><?= $view_scope === 'my' ? 'My Complaint Tickets' : 'Campus Grievance Feed & Resolutions' ?></span>
                    </h3>
                    <span style="font-size: 13px; color: var(--text-secondary);"><?= $total_filtered ?> entries</span>
                </div>

                <!-- Filters Bar -->
                <form method="GET" action="home.php" class="table-filter-header">
                    <input type="hidden" name="view" value="<?= htmlspecialchars($view_scope) ?>">
                    <select name="status" class="filter-input-select">
                        <option value="">All Statuses</option>
                        <option value="Pending"   <?= $filter_status === 'Pending'   ? 'selected' : '' ?>>Pending</option>
                        <option value="In Review" <?= $filter_status === 'In Review' ? 'selected' : '' ?>>In Review</option>
                        <option value="Resolved"  <?= $filter_status === 'Resolved'  ? 'selected' : '' ?>>Resolved</option>
                        <option value="Dismissed" <?= $filter_status === 'Dismissed' ? 'selected' : '' ?>>Dismissed</option>
                    </select>
                    <select name="category" class="filter-input-select">
                        <option value="">All Categories</option>
                        <?php foreach ($categories_list as $cat): ?>
                            <option value="<?= htmlspecialchars($cat['name']) ?>" <?= $filter_category === $cat['name'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($cat['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <select name="sort" class="filter-input-select" style="min-width:130px;">
                        <option value="newest" <?= $sort_mode === 'newest' ? 'selected' : '' ?>>Newest First</option>
                        <option value="votes"  <?= $sort_mode === 'votes'  ? 'selected' : '' ?>>Most Affected</option>
                    </select>
                    <div class="filter-search-wrap">
                        <svg class="filter-search-icon" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                        </svg>
                        <input type="text" name="q" class="filter-input-text" placeholder="Search #ID, subject, or description..." value="<?= htmlspecialchars($search_query) ?>">
                    </div>
                    <button type="submit" class="btn btn-primary btn-sm">Filter</button>
                    <a href="home.php?view=<?= urlencode($view_scope) ?>" class="btn btn-outline btn-sm">Clear</a>
                </form>

                <div class="panel-body">
                    <?php if (empty($complaints_list)): ?>
                        <div class="empty-state">
                            <svg width="48" height="48" style="width: 48px; height: 48px;" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                            </svg>
                            <h4>No complaints found</h4>
                            <p style="font-size: 13px; margin-top: 4px;">Try adjusting your filters or use the form on the right to file a new grievance.</p>
                        </div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="complaints-table">
                                <thead>
                                    <tr>
                                        <th>Ticket #</th>
                                        <th>Subject</th>
                                        <th>Category</th>
                                        <th>Priority</th>
                                        <th>Status</th>
                                        <?php if ($view_scope === 'all'): ?>
                                            <th>Filed By</th>
                                        <?php endif; ?>
                                        <th>Affected</th>
                                        <th>Date</th>
                                        <th>Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($complaints_list as $c): ?>
                                        <?php $is_overdue = ($c['status'] === 'Pending' && strtotime($c['created_at']) < (time() - 48 * 3600)); ?>
                                        <tr>
                                            <td><strong>#<?= $c["id"] ?></strong></td>
                                            <td>
                                                <?= htmlspecialchars($c["title"]) ?>
                                                <?php if ((int)($c['reopen_count'] ?? 0) > 0): ?>
                                                    <span class="badge badge-pending" style="font-size:10px; margin-left:4px;">Reopened</span>
                                                <?php endif; ?>
                                            </td>
                                            <td><small><?= htmlspecialchars($c["category"]) ?></small></td>
                                            <td>
                                                <?php
                                                    $prio = strtolower($c["priority"] ?? "medium");
                                                    $prio_class = "badge-medium";
                                                    if ($prio === "high") $prio_class = "badge-high";
                                                    if ($prio === "low") $prio_class = "badge-low";
                                                ?>
                                                <span class="badge <?= $prio_class ?>"><?= htmlspecialchars($c["priority"]) ?></span>
                                            </td>
                                            <td>
                                                <?php
                                                    $st_val = strtolower($c["status"] ?? "pending");
                                                    $badge_cls = "badge-pending";
                                                    if ($st_val === "in review") $badge_cls = "badge-progress";
                                                    if ($st_val === "resolved") $badge_cls = "badge-resolved";
                                                    if ($st_val === "dismissed") $badge_cls = "badge-high";
                                                ?>
                                                <span class="badge <?= $badge_cls ?>"><?= htmlspecialchars($c["status"]) ?></span>
                                                <?php if ($is_overdue): ?>
                                                    <div style="margin-top:3px;"><span class="badge badge-overdue">⚠ Overdue &gt;48h</span></div>
                                                <?php endif; ?>
                                            </td>
                                            <?php if ($view_scope === 'all'): ?>
                                                <td>
                                                    <?php if ((int)$c["user_id"] === $user_id): ?>
                                                        <?php if ($user_role === 'teacher'): ?>
                                                            <span class="badge badge-role-teacher">You (Teacher)</span>
                                                        <?php else: ?>
                                                            <span class="badge badge-role-student">You</span>
                                                        <?php endif; ?>
                                                    <?php elseif ((int)($c['is_anonymous'] ?? 1) === 0): ?>
                                                        <div style="display:flex; flex-direction:column; gap:2px;">
                                                            <span style="font-weight:600; font-size:12.5px; color:var(--text-primary);"><?= htmlspecialchars($c['complainant_name'] ?? 'PUCIT Member') ?></span>
                                                            <?php if (($c['complainant_role'] ?? 'student') === 'teacher'): ?>
                                                                <span class="badge badge-role-teacher" style="width:fit-content;">Teacher</span>
                                                            <?php else: ?>
                                                                <span class="badge badge-role-student" style="width:fit-content;">Student</span>
                                                            <?php endif; ?>
                                                        </div>
                                                    <?php else: ?>
                                                        <?php if (($c['complainant_role'] ?? 'student') === 'teacher'): ?>
                                                            <span class="badge badge-role-teacher">Teacher / Faculty</span>
                                                        <?php else: ?>
                                                            <small style="color: var(--text-muted);">PUCIT Student</small>
                                                        <?php endif; ?>
                                                    <?php endif; ?>
                                                </td>
                                            <?php endif; ?>
                                            <td>
                                                <form method="POST" action="home.php" style="margin:0;">
                                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
                                                    <input type="hidden" name="complaint_id" value="<?= $c['id'] ?>">
                                                    <input type="hidden" name="ret_view" value="<?= htmlspecialchars($view_scope) ?>">
                                                    <input type="hidden" name="ret_status" value="<?= htmlspecialchars($filter_status) ?>">
                                                    <input type="hidden" name="ret_category" value="<?= htmlspecialchars($filter_category) ?>">
                                                    <input type="hidden" name="ret_q" value="<?= htmlspecialchars($search_query) ?>">
                                                    <input type="hidden" name="ret_sort" value="<?= htmlspecialchars($sort_mode) ?>">
                                                    <input type="hidden" name="ret_page" value="<?= $page ?>">
                                                    <button type="submit" name="toggle_vote" class="btn-vote <?= !empty($c['user_voted']) ? 'voted' : '' ?>" title="Click if you are also affected by this issue">
                                                        <span>👍</span>
                                                        <span><?= (int)($c['vote_count'] ?? 0) ?></span>
                                                    </button>
                                                </form>
                                            </td>
                                            <td>
                                                <div style="font-size: 12px; line-height: 1.4;">
                                                    <div><span style="color: var(--text-muted);">Filed:</span> <?= date("M d, Y", strtotime($c["created_at"])) ?></div>
                                                    <?php if ($c["status"] === 'Resolved' && !empty($c['updated_at'])): ?>
                                                        <div style="color: #065f46; font-weight: 600; font-size: 11px; margin-top: 2px;">
                                                            ✓ <?= date("M d, Y", strtotime($c["updated_at"])) ?>
                                                        </div>
                                                    <?php elseif (!empty($c['updated_at']) && $c['updated_at'] !== $c['created_at']): ?>
                                                        <div style="color: #0284c7; font-size: 11px; margin-top: 2px;">
                                                            ↻ <?= date("M d, Y", strtotime($c["updated_at"])) ?>
                                                        </div>
                                                    <?php endif; ?>
                                                </div>
                                            </td>
                                            <td>
                                                <button type="button" class="btn btn-outline btn-sm" onclick="openDetail(<?= $c['id'] ?>)">View</button>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>

                        <?php if ($total_pages > 1): ?>
                        <div class="pagination">
                            <div>
                                Page <strong><?= $page ?></strong> of <strong><?= $total_pages ?></strong>
                            </div>
                            <div class="pagination-controls">
                                <?php
                                    $p_params = $_GET;
                                    unset($p_params['page'], $p_params['open_ticket']);
                                    $p_qs = http_build_query($p_params);
                                    $p_base = 'home.php?' . ($p_qs ? $p_qs . '&' : '');
                                ?>
                                <?php if ($page > 1): ?>
                                    <a href="<?= $p_base ?>page=<?= $page - 1 ?>" class="btn btn-outline btn-sm">&laquo; Prev</a>
                                <?php endif; ?>
                                <?php if ($page < $total_pages): ?>
                                    <a href="<?= $p_base ?>page=<?= $page + 1 ?>" class="btn btn-outline btn-sm">Next &raquo;</a>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Right: Submit Form -->
            <div class="panel" id="new-complaint">
                <div class="panel-header">
                    <h3 class="panel-title">
                        <svg width="18" height="18" style="width: 18px; height: 18px;" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z" />
                        </svg>
                        <span>File a Complaint</span>
                    </h3>
                </div>
                <div class="panel-body">
                    <?php if (!$conn || $conn->connect_error): ?>
                        <div class="alert alert-danger">
                            <span>Database connection unavailable. Please ensure MySQL is running.</span>
                        </div>
                    <?php endif; ?>

                    <?php if (!empty($complaint_msg)): ?>
                        <div class="alert alert-success">
                            <span><?= htmlspecialchars($complaint_msg) ?></span>
                        </div>
                    <?php endif; ?>

                    <?php if (!empty($complaint_error)): ?>
                        <div class="alert alert-danger">
                            <span><?= htmlspecialchars($complaint_error) ?></span>
                        </div>
                    <?php endif; ?>

                    <form method="POST" action="home.php" enctype="multipart/form-data">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
                        <div class="form-group">
                            <label class="form-label" for="category">Department / Category</label>
                            <select name="category" id="category" class="form-select" required>
                                <option value="" disabled selected>Select category...</option>
                                <?php foreach ($categories_list as $cat): ?>
                                    <option value="<?= htmlspecialchars($cat['name']) ?>"><?= htmlspecialchars($cat['name']) ?></option>
                                <?php endforeach; ?>
                                <?php if (empty($categories_list)): ?>
                                    <option value="Other / General">Other / General</option>
                                <?php endif; ?>
                            </select>
                        </div>

                        <div class="form-group">
                            <label class="form-label" for="priority">Priority Level</label>
                            <select name="priority" id="priority" class="form-select">
                                <option value="Low">Low - Normal Request</option>
                                <option value="Medium" selected>Medium - Standard Issue</option>
                                <option value="High">High - Urgent / Exam Impacting</option>
                            </select>
                        </div>

                        <div class="form-group">
                            <label class="form-label" for="title">Complaint Subject / Title</label>
                            <input type="text" name="title" id="title" class="form-control" style="padding-left: 14px;" maxlength="200" placeholder="e.g. Lab 4 PC-12 Not Working" required>
                        </div>

                        <div class="form-group">
                            <label class="form-label" for="description">Detailed Description</label>
                            <textarea name="description" id="description" class="form-control" rows="4" style="padding-left: 14px; resize: vertical;" placeholder="Provide details like room number, error message, or issue specifics..." required></textarea>
                        </div>

                        <div class="form-group">
                            <label class="form-label" for="images">Attach Evidence Photos (optional, up to 4)</label>
                            <input type="file" name="images[]" id="images" class="form-control" style="padding-left: 14px;" accept=".jpg,.jpeg,.png,.webp" multiple>
                            <small style="color: var(--text-muted); font-size: 12px;">JPG, PNG or WebP — max 4 images, 5 MB each</small>
                        </div>

                        <div class="form-group">
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" name="anonymous" id="anonymous" value="1" checked>
                                <label class="form-check-label" for="anonymous">Submit anonymously (identity protected from public view)</label>
                            </div>
                        </div>
                        <button type="submit" name="submit_complaint" class="btn btn-primary btn-block">
                            <span>Submit Complaint</span>
                            <svg width="18" height="18" style="width: 18px; height: 18px;" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M14 5l7 7m0 0l-7 7m7-7H3" />
                            </svg>
                        </button>
                    </form>
                </div>
            </div>
        </div>

        <div class="site-copy" style="margin-top: 40px; margin-bottom: 20px;">
            &copy; <?= date("Y") ?> PUCIT (Punjab University College of Information Technology) — Student Grievance Redressal System.
        </div>
    </div>

    <!-- Complaint Detail Modals -->
    <?php foreach ($complaints_list as $c): ?>
    <?php
        $is_owner = ((int)$c['user_id'] === $user_id);
        $ticket_imgs = $complaint_images_map[$c['id']] ?? [];
        if (empty($ticket_imgs) && !empty($c['image_path'])) {
            $ticket_imgs[] = ['id' => 0, 'file_path' => $c['image_path'], 'original_name' => 'Attachment'];
        }
        $ticket_comments = $complaint_comments_map[$c['id']] ?? [];
        $is_overdue_m = ($c['status'] === 'Pending' && strtotime($c['created_at']) < (time() - 48 * 3600));
    ?>
    <div class="detail-modal" id="modal-<?= $c['id'] ?>">
        <div class="detail-card">
            <button class="btn-close-modal" onclick="closeDetail(<?= $c['id'] ?>)">&times;</button>
            <h3>Ticket #<?= $c['id'] ?> — <?= htmlspecialchars($c['title']) ?></h3>

            <!-- Upvote Banner inside Modal -->
            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; padding:10px 14px; background:var(--surface-muted); border:1px solid var(--border); border-radius:var(--radius-md); margin-bottom:16px;">
                <div style="font-size:13px; color:var(--text-secondary);">
                    <strong><?= (int)($c['vote_count'] ?? 0) ?></strong> campus member(s) affected by this issue
                </div>
                <form method="POST" action="home.php" style="margin:0;">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
                    <input type="hidden" name="complaint_id" value="<?= $c['id'] ?>">
                    <input type="hidden" name="from_modal" value="1">
                    <input type="hidden" name="ret_view" value="<?= htmlspecialchars($view_scope) ?>">
                    <input type="hidden" name="ret_status" value="<?= htmlspecialchars($filter_status) ?>">
                    <input type="hidden" name="ret_category" value="<?= htmlspecialchars($filter_category) ?>">
                    <input type="hidden" name="ret_q" value="<?= htmlspecialchars($search_query) ?>">
                    <input type="hidden" name="ret_sort" value="<?= htmlspecialchars($sort_mode) ?>">
                    <input type="hidden" name="ret_page" value="<?= $page ?>">
                    <button type="submit" name="toggle_vote" class="btn-vote <?= !empty($c['user_voted']) ? 'voted' : '' ?>">
                        <span>👍</span>
                        <span><?= !empty($c['user_voted']) ? 'Affected Too (Voted)' : 'Affected Too' ?></span>
                        <span>(<?= (int)($c['vote_count'] ?? 0) ?>)</span>
                    </button>
                </form>
            </div>

            <div class="detail-row">
                <div class="detail-label">Category &amp; Assigned Department</div>
                <div class="detail-value">
                    <?= htmlspecialchars($c['category']) ?>
                    <?php if (!empty($c['assigned_dept'])): ?>
                        <span class="badge badge-low" style="margin-left:6px;"><?= htmlspecialchars($c['assigned_dept']) ?></span>
                    <?php endif; ?>
                    <?php if (!empty($c['assigned_staff_name'])): ?>
                        <small style="color:var(--text-secondary); margin-left:6px;">(Handler: <?= htmlspecialchars($c['assigned_staff_name']) ?>)</small>
                    <?php endif; ?>
                </div>
            </div>

            <div class="detail-row">
                <div class="detail-label">Complainant</div>
                <div class="detail-value">
                    <?php if ($is_owner): ?>
                        <strong>Filed by You (<?= htmlspecialchars($user_name) ?>)</strong>
                        <span class="badge <?= $user_role === 'teacher' ? 'badge-role-teacher' : 'badge-role-student' ?>" style="margin-left: 6px;">
                            <?= $user_role === 'teacher' ? 'Teacher / Faculty' : 'Student' ?>
                        </span>
                    <?php elseif ((int)($c['is_anonymous'] ?? 1) === 0): ?>
                        <strong><?= htmlspecialchars($c['complainant_name'] ?? 'PUCIT Member') ?></strong>
                        <span class="badge <?= ($c['complainant_role'] ?? 'student') === 'teacher' ? 'badge-role-teacher' : 'badge-role-student' ?>" style="margin-left: 6px;">
                            <?= ($c['complainant_role'] ?? 'student') === 'teacher' ? 'PUCIT Faculty / Teacher' : 'PUCIT Student' ?>
                        </span>
                    <?php else: ?>
                        <span class="badge <?= ($c['complainant_role'] ?? 'student') === 'teacher' ? 'badge-role-teacher' : 'badge-role-student' ?>">
                            <?= ($c['complainant_role'] ?? 'student') === 'teacher' ? 'PUCIT Faculty / Teacher' : 'PUCIT Student' ?>
                        </span>
                        <span style="color: var(--text-muted); font-size: 12px; margin-left: 6px;">(Identity Protected)</span>
                    <?php endif; ?>
                </div>
            </div>

            <div class="detail-row">
                <div class="detail-label">Status &amp; Priority</div>
                <div class="detail-value" style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                    <?php
                        $st_v = strtolower($c['status'] ?? 'pending');
                        $badge_c = 'badge-pending';
                        if ($st_v === 'in review') $badge_c = 'badge-progress';
                        if ($st_v === 'resolved') $badge_c = 'badge-resolved';
                        if ($st_v === 'dismissed') $badge_c = 'badge-high';
                    ?>
                    <span class="badge <?= $badge_c ?>"><?= htmlspecialchars($c['status']) ?></span>
                    <span class="badge badge-low">Priority: <?= htmlspecialchars($c['priority']) ?></span>
                    <?php if ($is_overdue_m): ?>
                        <span class="badge badge-overdue">⚠ Overdue (&gt;48h Pending)</span>
                    <?php endif; ?>
                </div>
            </div>

            <div class="detail-row">
                <div class="detail-label">Submission Date</div>
                <div class="detail-value"><?= date('F d, Y — h:i A', strtotime($c['created_at'])) ?></div>
            </div>

            <?php if ($c['status'] === 'Resolved'): ?>
            <div class="detail-row">
                <div class="detail-label">Resolved Date</div>
                <div class="detail-value" style="color: #065f46; font-weight: 600;">
                    ✓ <?= date('F d, Y — h:i A', strtotime($c['updated_at'])) ?>
                </div>
            </div>
            <?php endif; ?>

            <div class="detail-row">
                <div class="detail-label">Description</div>
                <div class="detail-value" style="white-space: pre-wrap;"><?= htmlspecialchars($c['description']) ?></div>
            </div>

            <?php if (!empty($ticket_imgs)): ?>
            <div class="detail-row">
                <div class="detail-label">Attached Evidence (<?= count($ticket_imgs) ?>)</div>
                <div class="img-gallery">
                    <?php foreach ($ticket_imgs as $ti): ?>
                        <a href="<?= htmlspecialchars(ltrim($ti['file_path'], '/')) ?>" target="_blank" rel="noopener" title="Click to view full image">
                            <img src="<?= htmlspecialchars(ltrim($ti['file_path'], '/')) ?>" alt="Attached evidence" class="complaint-img-thumb">
                        </a>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>

            <?php if (!empty($c['admin_notes'])): ?>
            <div class="admin-response-box">
                <h4>
                    <svg width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                    </svg>
                    <span>Administrative Response</span>
                </h4>
                <div style="font-size: 13.5px; color: #166534; white-space: pre-wrap;"><?= htmlspecialchars($c['admin_notes']) ?></div>
            </div>
            <?php endif; ?>

            <!-- Resolution Rating & Reopen Option (For Resolved tickets) -->
            <?php if ($c['status'] === 'Resolved'): ?>
                <div class="rating-box">
                    <?php if (!empty($c['resolution_rating'])): ?>
                        <div style="font-weight:700; font-size:13.5px; color:var(--primary);">
                            Resolution Satisfaction:
                            <span style="color:#d97706; letter-spacing:2px; margin-left:4px;">
                                <?= str_repeat('★', (int)$c['resolution_rating']) . str_repeat('☆', 5 - (int)$c['resolution_rating']) ?>
                            </span>
                            (<?= (int)$c['resolution_rating'] ?>/5)
                        </div>
                        <?php if (!empty($c['resolution_feedback'])): ?>
                            <div style="font-size:13px; color:var(--text-secondary); margin-top:4px;">"<?= htmlspecialchars($c['resolution_feedback']) ?>"</div>
                        <?php endif; ?>
                    <?php elseif ($is_owner): ?>
                        <form method="POST" action="home.php" style="margin:0;">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
                            <input type="hidden" name="complaint_id" value="<?= $c['id'] ?>">
                            <input type="hidden" name="ret_view" value="<?= htmlspecialchars($view_scope) ?>">
                            <div style="font-weight:700; font-size:13.5px; color:var(--primary); margin-bottom:8px;">⭐ Rate This Resolution</div>
                            <div class="star-rating-group">
                                <?php for ($s = 5; $s >= 1; $s--): ?>
                                    <input type="radio" id="star-<?= $c['id'] ?>-<?= $s ?>" name="rating" value="<?= $s ?>" <?= $s === 5 ? 'checked' : '' ?>>
                                    <label for="star-<?= $c['id'] ?>-<?= $s ?>" title="<?= $s ?> stars">★</label>
                                <?php endfor; ?>
                            </div>
                            <input type="text" name="feedback" class="form-control" style="padding-left:12px; margin:8px 0;" maxlength="500" placeholder="Optional feedback about the resolution...">
                            <button type="submit" name="rate_resolution" class="btn btn-primary btn-sm">Submit Rating</button>
                        </form>
                    <?php endif; ?>

                    <?php if ($is_owner): ?>
                        <details style="margin-top:12px; border-top:1px dashed var(--border); padding-top:10px;">
                            <summary style="font-size:12.5px; font-weight:600; color:#b91c1c; cursor:pointer;">Issue not resolved? Reopen this ticket</summary>
                            <form method="POST" action="home.php" style="margin-top:8px;">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
                                <input type="hidden" name="complaint_id" value="<?= $c['id'] ?>">
                                <input type="hidden" name="ret_view" value="<?= htmlspecialchars($view_scope) ?>">
                                <textarea name="reopen_reason" class="form-control" rows="2" style="padding-left:12px; margin-bottom:8px;" placeholder="Explain why this ticket needs to be reopened..." required></textarea>
                                <button type="submit" name="reopen_complaint" class="btn btn-outline btn-sm" style="color:#b91c1c; border-color:#fca5a5;">Reopen Ticket</button>
                            </form>
                        </details>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <!-- Two-Way Follow-up Thread -->
            <div class="comments-section">
                <div class="detail-label" style="margin-bottom:8px;">💬 Discussion &amp; Follow-up Thread (<?= count($ticket_comments) ?>)</div>
                <?php if (empty($ticket_comments)): ?>
                    <div style="font-size:12.5px; color:var(--text-muted); padding:8px 0;">No follow-up messages yet.</div>
                <?php else: ?>
                    <div class="comments-list">
                        <?php foreach ($ticket_comments as $cm): ?>
                            <?php
                                $cm_is_admin = ((int)$cm['is_admin'] === 1 || ($cm['author_role'] ?? '') === 'admin');
                                if ($cm_is_admin) {
                                    $cm_author = 'PUCIT Admin (' . htmlspecialchars($cm['author_name'] ?? 'Staff') . ')';
                                } elseif ((int)$cm['user_id'] === $user_id) {
                                    $cm_author = 'You';
                                } elseif ((int)($c['is_anonymous'] ?? 1) === 1) {
                                    $cm_author = 'Complainant (Anonymous)';
                                } else {
                                    $cm_author = htmlspecialchars($cm['author_name'] ?? 'Complainant');
                                }
                            ?>
                            <div class="comment-bubble <?= $cm_is_admin ? 'comment-admin' : 'comment-user' ?>">
                                <div class="comment-meta">
                                    <strong><?= $cm_author ?></strong>
                                    <span><?= date('M d, h:i A', strtotime($cm['created_at'])) ?></span>
                                </div>
                                <div class="comment-text"><?= nl2br(htmlspecialchars($cm['message'])) ?></div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <?php if ($is_owner && $c['status'] !== 'Dismissed'): ?>
                    <form method="POST" action="home.php" style="margin-top:10px; display:flex; gap:8px;">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
                        <input type="hidden" name="complaint_id" value="<?= $c['id'] ?>">
                        <input type="hidden" name="ret_view" value="<?= htmlspecialchars($view_scope) ?>">
                        <input type="text" name="comment_message" class="form-control" style="padding:8px 12px; flex:1;" placeholder="Write a follow-up reply to administration..." required>
                        <button type="submit" name="add_comment" class="btn btn-primary btn-sm">Send</button>
                    </form>
                <?php endif; ?>
            </div>

            <!-- Status & Action History Dropdown -->
            <?php $hist_items = $complaint_history[$c['id']] ?? []; ?>
            <details class="ticket-history-dropdown" <?= !empty($hist_items) ? 'open' : '' ?>>
                <summary class="history-dropdown-summary">
                    <div class="history-dropdown-title">
                        <svg width="17" height="17" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" />
                        </svg>
                        <span>Status &amp; Action History</span>
                    </div>
                    <div class="history-dropdown-meta">
                        <span class="history-count-badge">
                            <?= count($hist_items) ?> <?= count($hist_items) === 1 ? 'update' : 'updates' ?>
                        </span>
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
                                                <?= ($h['action_type'] === 'reopened') ? '🔄 Complainant Reopened' : ((($h['handler_role'] ?? '') === 'teacher') ? '👨‍🏫 Teacher / Faculty' : '🏛️ PUCIT Administration') ?>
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
                                    <span class="timeline-handler-icon">📝 Complainant</span>
                                    <span class="timeline-handler-name">Ticket Lodged</span>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </details>

            <!-- Owner Pending Actions: Edit & Withdraw -->
            <?php if ($is_owner && $c['status'] === 'Pending'): ?>
                <details style="margin-top: 16px; border: 1px solid var(--border); border-radius: var(--radius-md); padding: 12px 14px; background: var(--surface-muted);">
                    <summary style="cursor:pointer; font-weight:700; font-size:13.5px; color:var(--primary);">✏️ Edit This Pending Complaint</summary>
                    <form method="POST" action="home.php" enctype="multipart/form-data" style="margin-top:12px;">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
                        <input type="hidden" name="complaint_id" value="<?= $c['id'] ?>">
                        <input type="hidden" name="ret_view" value="<?= htmlspecialchars($view_scope) ?>">
                        <div class="form-group" style="margin-bottom:10px;">
                            <label class="form-label">Subject / Title</label>
                            <input type="text" name="title" class="form-control" style="padding-left:12px;" maxlength="200" value="<?= htmlspecialchars($c['title']) ?>" required>
                        </div>
                        <div style="display:grid; grid-template-columns:1fr 1fr; gap:10px; margin-bottom:10px;">
                            <div>
                                <label class="form-label">Category</label>
                                <select name="category" class="form-select" required>
                                    <?php foreach ($categories_list as $cat): ?>
                                        <option value="<?= htmlspecialchars($cat['name']) ?>" <?= $c['category'] === $cat['name'] ? 'selected' : '' ?>><?= htmlspecialchars($cat['name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div>
                                <label class="form-label">Priority</label>
                                <select name="priority" class="form-select">
                                    <option value="Low" <?= $c['priority'] === 'Low' ? 'selected' : '' ?>>Low</option>
                                    <option value="Medium" <?= $c['priority'] === 'Medium' ? 'selected' : '' ?>>Medium</option>
                                    <option value="High" <?= $c['priority'] === 'High' ? 'selected' : '' ?>>High</option>
                                </select>
                            </div>
                        </div>
                        <div class="form-group" style="margin-bottom:10px;">
                            <label class="form-label">Description</label>
                            <textarea name="description" class="form-control" rows="3" style="padding-left:12px;" required><?= htmlspecialchars($c['description']) ?></textarea>
                        </div>
                        <?php if (!empty($ticket_imgs)): ?>
                            <div class="form-group" style="margin-bottom:10px;">
                                <label class="form-label">Remove Existing Images</label>
                                <div style="display:flex; gap:10px; flex-wrap:wrap;">
                                    <?php foreach ($ticket_imgs as $ti): if ((int)$ti['id'] > 0): ?>
                                        <label style="display:flex; align-items:center; gap:4px; font-size:12px;">
                                            <input type="checkbox" name="remove_image_ids[]" value="<?= (int)$ti['id'] ?>">
                                            <span>Remove <?= htmlspecialchars($ti['original_name'] ?: 'Photo') ?></span>
                                        </label>
                                    <?php endif; endforeach; ?>
                                </div>
                            </div>
                        <?php endif; ?>
                        <div class="form-group" style="margin-bottom:10px;">
                            <label class="form-label">Add More Photos (up to 4 total)</label>
                            <input type="file" name="images[]" class="form-control" style="padding-left:12px;" accept=".jpg,.jpeg,.png,.webp" multiple>
                        </div>
                        <div class="form-group" style="margin-bottom:12px;">
                            <label style="font-size:13px; display:flex; align-items:center; gap:6px;">
                                <input type="checkbox" name="anonymous" value="1" <?= !empty($c['is_anonymous']) ? 'checked' : '' ?>>
                                <span>Submit anonymously</span>
                            </label>
                        </div>
                        <button type="submit" name="edit_complaint" class="btn btn-primary btn-sm">Save Changes</button>
                    </form>
                </details>

                <form method="POST" action="home.php" style="margin-top: 14px; display: flex; justify-content: flex-end;" onsubmit="return confirm('Withdraw complaint #<?= $c['id'] ?>? This cannot be undone.');">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
                    <input type="hidden" name="complaint_id" value="<?= $c['id'] ?>">
                    <input type="hidden" name="ret_view" value="<?= htmlspecialchars($view_scope) ?>">
                    <button type="submit" name="withdraw_complaint" class="btn btn-outline btn-sm" style="color: var(--danger); border-color: var(--danger);">
                        Withdraw Pending Complaint
                    </button>
                </form>
            <?php endif; ?>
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
