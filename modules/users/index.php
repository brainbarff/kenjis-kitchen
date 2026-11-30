<?php
require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once ROOT_PATH . '/config/db.php';
require_role('admin');

$page = 'users';
$title = 'User Management';
$heading = 'User Management';
$msg = $_SESSION['users_flash_msg'] ?? '';
$msgIsError = (bool)($_SESSION['users_flash_error'] ?? false);
unset($_SESSION['users_flash_msg'], $_SESSION['users_flash_error']);

$currentAdminId = (int)($_SESSION['u_id'] ?? 0);
$showArchivedStaff = isset($_GET['archived_staff']) && $_GET['archived_staff'] === '1';

function count_other_active_admins(PDO $conn, int $excludeUserId): int
{
    $stmt = $conn->prepare("
        SELECT COUNT(*)
        FROM users u
        JOIN roles r ON r.id = u.role_id
        WHERE r.role_name = 'Admin'
          AND u.status = 'Active'
          AND u.is_archived = 0
          AND u.deleted_at IS NULL
          AND u.id != ?
    ");
    $stmt->execute([$excludeUserId]);
    return (int)$stmt->fetchColumn();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token()) {
        $msg = 'Invalid security token. Please reload the page and try again.';
        $msgIsError = true;
    } else {
        $action = (string)($_POST['action'] ?? '');
        try {
            if (in_array($action, ['add', 'edit'], true)) {
                $fullName = trim((string)($_POST['full_name'] ?? ''));
                $username = trim((string)($_POST['username'] ?? ''));
                $email = trim((string)($_POST['email'] ?? ''));
                $phone = trim((string)($_POST['phone'] ?? ''));
                $roleId = (int)($_POST['role_id'] ?? 0);
                $status = ($_POST['status'] ?? 'Active') === 'Inactive' ? 'Inactive' : 'Active';
                $password = (string)($_POST['password'] ?? '');
                $pinCode = trim((string)($_POST['pin_code'] ?? ''));
                $forcePasswordChange = !empty($_POST['force_password_change']) ? 1 : 0;

                $roleStmt = $conn->prepare("SELECT role_name FROM roles WHERE id = ? AND role_name IN ('Admin','Cashier','Kitchen Staff','Inventory Staff') LIMIT 1");
                $roleStmt->execute([$roleId]);
                $targetRoleName = $roleStmt->fetchColumn();

                if (!$targetRoleName) {
                    throw new RuntimeException('Select one of the four supported staff roles (Admin, Cashier, Kitchen Staff, Inventory Staff).');
                }
                if ($fullName === '' || mb_strlen($fullName) > 100) {
                    throw new RuntimeException('Enter a valid full name (up to 100 characters).');
                }
                if ($username === '' || !preg_match('/^[A-Za-z0-9_.\-]{2,50}$/', $username)) {
                    throw new RuntimeException('Username must be 3–50 characters using letters, numbers, dots, underscores, or hyphens.');
                }
                if ($phone !== '' && !preg_match('/^09[0-9]{9}$/', $phone)) {
                    throw new RuntimeException('Staff mobile number must be 11 digits starting with 09, or left blank.');
                }
                if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    throw new RuntimeException('Enter a valid email address, or leave it blank.');
                }
                if ($pinCode !== '' && !preg_match('/^[0-9]{4}$/', $pinCode)) {
                    throw new RuntimeException('Cashier POS PIN must be exactly 4 numeric digits (e.g. 0000, 1111).');
                }

                if ($action === 'add') {
                    if (strlen($password) < 6) {
                        throw new RuntimeException('Password must be at least 6 characters long.');
                    }
                    $dupStmt = $conn->prepare("SELECT COUNT(*) FROM users WHERE LOWER(username) = LOWER(?)");
                    $dupStmt->execute([$username]);
                    if ((int)$dupStmt->fetchColumn() > 0) {
                        throw new RuntimeException('That username is already in use.');
                    }
                    $hash = password_hash($password, PASSWORD_DEFAULT);
                    $ins = $conn->prepare("INSERT INTO users (full_name, username, email, phone, password, force_password_change, pin_code, role_id, status, is_archived, deleted_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0, NULL)");
                    $ins->execute([$fullName, $username, $email ?: null, $phone ?: null, $hash, $forcePasswordChange, $pinCode !== '' ? password_hash($pinCode, PASSWORD_DEFAULT) : null, $roleId, $status]);
                    $newStaffId = (int)$conn->lastInsertId();
                    log_audit($conn, 'Staff Created', 'user', (string)$newStaffId, "Created staff account @{$username} ({$fullName}), Role: {$targetRoleName}");
                    $msg = 'Staff user created successfully.';
                } else {
                    $id = (int)($_POST['id'] ?? 0);
                    $existingStmt = $conn->prepare("SELECT u.*, r.role_name FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id = ? LIMIT 1");
                    $existingStmt->execute([$id]);
                    $existingUser = $existingStmt->fetch();
                    if (!$existingUser || $existingUser['role_name'] === 'Customer (Online)') {
                        throw new RuntimeException('Staff user account not found.');
                    }
                    if (in_array($existingUser['role_name'], ['Manager', 'Server'], true) && !empty($existingUser['deleted_at'])) {
                        throw new RuntimeException('Retired legacy staff accounts cannot be modified or reactivated here.');
                    }
                    if ($id === $currentAdminId) {
                        if ($status !== 'Active') {
                            throw new RuntimeException('You cannot deactivate your own active administrator account.');
                        }
                        if ($targetRoleName !== 'Admin') {
                            throw new RuntimeException('You cannot remove your own Administrator role.');
                        }
                    }
                    if ($existingUser['role_name'] === 'Admin' && ($status !== 'Active' || $targetRoleName !== 'Admin')) {
                        if (count_other_active_admins($conn, $id) < 1) {
                            throw new RuntimeException('Cannot deactivate or demote the last active Administrator account.');
                        }
                    }
                    $dupStmt = $conn->prepare("SELECT COUNT(*) FROM users WHERE LOWER(username) = LOWER(?) AND id != ?");
                    $dupStmt->execute([$username, $id]);
                    if ((int)$dupStmt->fetchColumn() > 0) {
                        throw new RuntimeException('That username is already in use by another account.');
                    }

                    $storedPin = $pinCode !== '' ? password_hash($pinCode, PASSWORD_DEFAULT) : $existingUser['pin_code'];

                    if ($password !== '') {
                        if (strlen($password) < 6) {
                            throw new RuntimeException('New password must be at least 6 characters long.');
                        }
                        $hash = password_hash($password, PASSWORD_DEFAULT);
                        $upd = $conn->prepare("UPDATE users SET full_name = ?, username = ?, email = ?, phone = ?, password = ?, force_password_change = ?, pin_code = ?, role_id = ?, status = ? WHERE id = ?");
                        $upd->execute([$fullName, $username, $email ?: null, $phone ?: null, $hash, $forcePasswordChange, $storedPin, $roleId, $status, $id]);
                        if ($id !== $currentAdminId) {
                            $conn->prepare("UPDATE user_sessions SET revoked_at = NOW() WHERE user_id = ? AND revoked_at IS NULL")->execute([$id]);
                        }
                    } else {
                        $upd = $conn->prepare("UPDATE users SET full_name = ?, username = ?, email = ?, phone = ?, force_password_change = ?, pin_code = ?, role_id = ?, status = ? WHERE id = ?");
                        $upd->execute([$fullName, $username, $email ?: null, $phone ?: null, $forcePasswordChange, $storedPin, $roleId, $status, $id]);
                    }
                    if ($status !== 'Active') {
                        $conn->prepare("UPDATE user_sessions SET revoked_at = NOW() WHERE user_id = ? AND revoked_at IS NULL")->execute([$id]);
                    }
                    log_audit($conn, 'Staff Updated', 'user', (string)$id, "Updated staff account @{$username} (Role: {$targetRoleName}, Status: {$status})");
                    $msg = 'Staff user updated successfully.';
                }
            } elseif (in_array($action, ['activate_staff', 'deactivate_staff', 'archive_staff', 'restore_staff'], true)) {
                $id = (int)($_POST['id'] ?? 0);
                $stmt = $conn->prepare("SELECT u.*, r.role_name FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id = ? LIMIT 1");
                $stmt->execute([$id]);
                $target = $stmt->fetch();
                if (!$target || $target['role_name'] === 'Customer (Online)') {
                    throw new RuntimeException('Staff account not found.');
                }

                $isLegacyRole = !in_array($target['role_name'], ['Admin', 'Cashier', 'Kitchen Staff', 'Inventory Staff'], true);
                if ($isLegacyRole && in_array($action, ['activate_staff', 'restore_staff'], true)) {
                    throw new RuntimeException('Archived legacy role accounts (' . $target['role_name'] . ') are retired and cannot be reactivated.');
                }

                if (in_array($action, ['deactivate_staff', 'archive_staff'], true)) {
                    if ($id === $currentAdminId) {
                        throw new RuntimeException('You cannot deactivate or archive your own active administrator account.');
                    }
                    if ($target['role_name'] === 'Admin' && count_other_active_admins($conn, $id) < 1) {
                        throw new RuntimeException('Cannot deactivate or archive the last usable Administrator account.');
                    }
                }

                if ($action === 'activate_staff') {
                    if (!empty($target['deleted_at']) || !empty($target['is_archived'])) {
                        throw new RuntimeException('Restore the archived account first before activating it.');
                    }
                    $conn->prepare("UPDATE users SET status = 'Active' WHERE id = ?")->execute([$id]);
                    log_audit($conn, 'Staff Activated', 'user', (string)$id, "Activated staff account @{$target['username']}");
                    $msg = 'Staff account activated.';
                } elseif ($action === 'deactivate_staff') {
                    $conn->prepare("UPDATE users SET status = 'Inactive' WHERE id = ?")->execute([$id]);
                    $conn->prepare("UPDATE user_sessions SET revoked_at = NOW() WHERE user_id = ? AND revoked_at IS NULL")->execute([$id]);
                    log_audit($conn, 'Staff Deactivated', 'user', (string)$id, "Deactivated staff account @{$target['username']}");
                    $msg = 'Staff account deactivated.';
                } elseif ($action === 'archive_staff') {
                    $conn->prepare("UPDATE users SET status = 'Inactive', is_archived = 1, deleted_at = COALESCE(deleted_at, NOW()) WHERE id = ?")->execute([$id]);
                    $conn->prepare("UPDATE user_sessions SET revoked_at = NOW() WHERE user_id = ? AND revoked_at IS NULL")->execute([$id]);
                    log_audit($conn, 'Staff Archived', 'user', (string)$id, "Archived staff account @{$target['username']}");
                    $msg = 'Staff account archived safely (transaction history preserved).';
                } elseif ($action === 'restore_staff') {
                    $conn->prepare("UPDATE users SET deleted_at = NULL, is_archived = 0, status = 'Active' WHERE id = ?")->execute([$id]);
                    log_audit($conn, 'Staff Restored', 'user', (string)$id, "Restored staff account @{$target['username']}");
                    $msg = 'Staff account restored and set to Active.';
                }
            } elseif (in_array($action, ['activate_customer', 'deactivate_customer', 'restore_customer', 'reset_cod'], true)) {
                $id = (int)($_POST['id'] ?? 0);
                $stmt = $conn->prepare("SELECT u.*, r.role_name FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id = ? AND r.role_name = 'Customer (Online)' LIMIT 1");
                $stmt->execute([$id]);
                $customer = $stmt->fetch();
                if (!$customer) {
                    throw new RuntimeException('Online customer account not found.');
                }

                if ($action === 'activate_customer') {
                    $conn->prepare("UPDATE users SET status = 'Active', customer_status = 'Active', is_archived = 0, deleted_at = NULL WHERE id = ?")->execute([$id]);
                    log_audit($conn, 'Customer Activated', 'customer', (string)$id, "Activated customer ID {$id} ({$customer['full_name']})");
                    $msg = 'Customer account marked as Active.';
                } elseif ($action === 'deactivate_customer') {
                    $reason = trim((string)($_POST['reason'] ?? ''));
                    if ($reason === '' || mb_strlen($reason) < 3) {
                        throw new RuntimeException('Please provide a reason for deactivating this customer account (minimum 3 characters).');
                    }
                    if (mb_strlen($reason) > 255) {
                        throw new RuntimeException('Deactivation reason cannot exceed 255 characters.');
                    }
                    $conn->prepare("UPDATE users SET status = 'Inactive', customer_status = 'Inactive' WHERE id = ?")->execute([$id]);
                    $conn->prepare("UPDATE user_sessions SET revoked_at = NOW() WHERE user_id = ? AND revoked_at IS NULL")->execute([$id]);
                    log_audit($conn, 'Customer Deactivated', 'customer', (string)$id, "Deactivated customer ID {$id} ({$customer['full_name']}). Reason: {$reason}");
                    $msg = 'Customer account marked as Inactive.';
                } elseif ($action === 'restore_customer') {
                    $conn->prepare("UPDATE users SET deleted_at = NULL, is_archived = 0, status = 'Active', customer_status = 'Active' WHERE id = ?")->execute([$id]);
                    log_audit($conn, 'Customer Restored', 'customer', (string)$id, "Restored customer ID {$id} ({$customer['full_name']})");
                    $msg = 'Customer account restored and activated.';
                } elseif ($action === 'reset_cod') {
                    $conn->prepare("UPDATE users SET cod_blocked = 0, cod_fail_count = 0 WHERE id = ?")->execute([$id]);
                    if (function_exists('log_audit')) {
                        log_audit($conn, 'Customer COD Unblocked', 'customer', (string)$id, "Admin reset COD fail count and unblocked customer ID {$id} ({$customer['full_name']}).");
                    }
                    $msg = 'Customer COD block lifted and fail count reset to 0.';
                }
            } elseif ($action === 'edit_customer') {
                throw new RuntimeException('Direct editing of customer personal details (name, phone) is disabled. Customer profiles are customer-managed.');
            } elseif ($action === 'archive_customer') {
                throw new RuntimeException('Customer accounts cannot be archived by staff. Customers may manage their own account status.');
            } else {
                throw new RuntimeException('Unsupported user management action.');
            }
        } catch (Throwable $e) {
            $msg = $e->getMessage();
            $msgIsError = true;
        }
    }
}

$edit = null;
if (isset($_GET['edit'])) {
    $stmt = $conn->prepare("SELECT u.*, r.role_name FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id = ? AND r.role_name IN ('Admin','Cashier','Kitchen Staff','Inventory Staff') LIMIT 1");
    $stmt->execute([(int)$_GET['edit']]);
    $edit = $stmt->fetch() ?: null;
}

$roles = $conn->query("SELECT * FROM roles WHERE role_name IN ('Admin','Cashier','Kitchen Staff','Inventory Staff') ORDER BY FIELD(role_name, 'Admin','Cashier','Kitchen Staff','Inventory Staff')")->fetchAll();

$staffPerPage = 10;
if ($showArchivedStaff) {
    $totalStaffUsers = (int)$conn->query("
        SELECT COUNT(*)
        FROM users
        JOIN roles ON roles.id = users.role_id
        WHERE roles.role_name != 'Customer (Online)'
          AND (users.deleted_at IS NOT NULL OR users.is_archived = 1 OR roles.role_name NOT IN ('Admin','Cashier','Kitchen Staff','Inventory Staff'))
    ")->fetchColumn();
    $totalStaffPages = max(1, (int)ceil($totalStaffUsers / $staffPerPage));
    $staffPage = max(1, min((int)($_GET['staff_page'] ?? 1), $totalStaffPages));
    $staffOffset = ($staffPage - 1) * $staffPerPage;

    $staffStmt = $conn->prepare("
        SELECT users.*, roles.role_name
        FROM users
        JOIN roles ON roles.id = users.role_id
        WHERE roles.role_name != 'Customer (Online)'
          AND (users.deleted_at IS NOT NULL OR users.is_archived = 1 OR roles.role_name NOT IN ('Admin','Cashier','Kitchen Staff','Inventory Staff'))
        ORDER BY COALESCE(users.deleted_at, users.created_at) DESC, users.id DESC
        LIMIT :limit OFFSET :offset
    ");
    $staffStmt->bindValue(':limit', $staffPerPage, PDO::PARAM_INT);
    $staffStmt->bindValue(':offset', $staffOffset, PDO::PARAM_INT);
    $staffStmt->execute();
    $users = $staffStmt->fetchAll();
} else {
    $totalStaffUsers = (int)$conn->query("
        SELECT COUNT(*)
        FROM users
        JOIN roles ON roles.id = users.role_id
        WHERE roles.role_name IN ('Admin','Cashier','Kitchen Staff','Inventory Staff')
          AND users.deleted_at IS NULL
          AND users.is_archived = 0
    ")->fetchColumn();
    $totalStaffPages = max(1, (int)ceil($totalStaffUsers / $staffPerPage));
    $staffPage = max(1, min((int)($_GET['staff_page'] ?? 1), $totalStaffPages));
    $staffOffset = ($staffPage - 1) * $staffPerPage;

    $staffStmt = $conn->prepare("
        SELECT users.*, roles.role_name
        FROM users
        JOIN roles ON roles.id = users.role_id
        WHERE roles.role_name IN ('Admin','Cashier','Kitchen Staff','Inventory Staff')
          AND users.deleted_at IS NULL
          AND users.is_archived = 0
        ORDER BY FIELD(roles.role_name, 'Admin','Cashier','Kitchen Staff','Inventory Staff'), users.id ASC
        LIMIT :limit OFFSET :offset
    ");
    $staffStmt->bindValue(':limit', $staffPerPage, PDO::PARAM_INT);
    $staffStmt->bindValue(':offset', $staffOffset, PDO::PARAM_INT);
    $staffStmt->execute();
    $users = $staffStmt->fetchAll();
}

$archivedStaffCount = (int)$conn->query("
    SELECT COUNT(*)
    FROM users
    JOIN roles ON roles.id = users.role_id
    WHERE roles.role_name != 'Customer (Online)'
      AND (users.deleted_at IS NOT NULL OR users.is_archived = 1 OR roles.role_name NOT IN ('Admin','Cashier','Kitchen Staff','Inventory Staff'))
")->fetchColumn();

$customerPerPage = 10;
$totalOnlineCustomers = (int)$conn->query("
    SELECT COUNT(*)
    FROM users
    JOIN roles ON roles.id = users.role_id
    WHERE roles.role_name = 'Customer (Online)'
")->fetchColumn();
$totalCustomerPages = max(1, (int)ceil($totalOnlineCustomers / $customerPerPage));
$customerPage = max(1, min((int)($_GET['customer_page'] ?? 1), $totalCustomerPages));
$customerOffset = ($customerPage - 1) * $customerPerPage;

$onlineCustomersStmt = $conn->prepare("
    SELECT users.id, users.full_name, users.username, users.email, users.phone, users.customer_address,
           users.status, users.customer_status, users.email_verified_at, users.deleted_at, users.created_at,
           users.cod_blocked, users.cod_fail_count,
           roles.role_name,
           COUNT(o.id) AS total_orders
    FROM users
    JOIN roles ON roles.id = users.role_id
    LEFT JOIN orders o ON o.user_id = users.id AND o.order_channel = 'ONLINE'
    WHERE roles.role_name = 'Customer (Online)'
    GROUP BY users.id
    ORDER BY users.created_at DESC, users.id DESC
    LIMIT :limit OFFSET :offset
");
$onlineCustomersStmt->bindValue(':limit', $customerPerPage, PDO::PARAM_INT);
$onlineCustomersStmt->bindValue(':offset', $customerOffset, PDO::PARAM_INT);
$onlineCustomersStmt->execute();
$onlineCustomers = $onlineCustomersStmt->fetchAll();

$buildUsersQuery = static function (array $overrides = []) use ($staffPage, $customerPage, $showArchivedStaff): string {
    $params = array_merge([
        'edit' => isset($_GET['edit']) ? (int)$_GET['edit'] : '',
        'archived_staff' => $showArchivedStaff ? '1' : '',
        'staff_page' => $staffPage,
        'customer_page' => $customerPage,
    ], $overrides);
    $params = array_filter($params, static fn($v) => $v !== '' && $v !== null);
    return '?' . http_build_query($params);
};

include ROOT_PATH . '/includes/header.php';
?>
<style>
.staff-identity {
    display: grid;
    gap: 8px;
    min-width: 150px;
    line-height: 1.45;
    overflow-wrap: anywhere;
}
.staff-identity-meta {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 6px 10px;
    font-size: 13px;
}
.staff-self-badge {
    padding: 3px 9px;
    font-size: 11px;
    line-height: 1.4;
    flex-shrink: 0;
}
.staff-credentials {
    align-items: start;
}
.staff-field-hint {
    margin: 0;
    color: var(--muted);
    font-size: 12px;
    line-height: 1.5;
}
.user-actions-group {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    flex-wrap: nowrap;
    white-space: nowrap;
}
.user-actions-group form {
    margin: 0;
    display: inline-flex;
    flex-shrink: 0;
}
.btn-sm-action {
    min-height: 34px;
    padding: 5px 10px;
    font-size: 12.5px;
    border-radius: 9px;
    white-space: nowrap;
    flex-shrink: 0;
}
.user-modal-backdrop {
    position: fixed;
    inset: 0;
    background: rgba(15, 23, 42, 0.55);
    z-index: 1200;
    display: none;
    align-items: center;
    justify-content: center;
    padding: 18px;
}
.user-modal-backdrop.show {
    display: flex;
}
.user-modal-card {
    background: var(--white);
    border: 1px solid var(--border);
    border-radius: 16px;
    max-width: 520px;
    width: 100%;
    padding: 24px;
    box-shadow: 0 20px 48px rgba(15, 23, 42, 0.22);
    max-height: 90vh;
    overflow-y: auto;
}
.user-detail-grid {
    display: grid;
    grid-template-columns: 140px 1fr;
    gap: 10px 14px;
    margin-top: 14px;
    font-size: 14px;
}
.user-detail-grid dt {
    color: var(--muted);
    font-weight: 600;
}
.user-detail-grid dd {
    margin: 0;
    font-weight: 600;
    word-break: break-word;
}
@media (max-width: 540px) {
    .user-detail-grid {
        grid-template-columns: 1fr;
        gap: 4px;
    }
}

#userDetailModal { background:rgba(20,20,20,.6); }
#userDetailModal .user-modal-card { max-width:620px; padding:28px; }
#userDetailModalTitle { font-size:24px!important; line-height:1.3; color:#242424; }
#userDetailModal .btn { min-height:38px; font-size:14px; }
.account-profile { display:flex; align-items:center; gap:14px; padding:20px 0; margin-top:8px; border-bottom:1px solid #e8e8e3; }
.account-avatar { display:flex; align-items:center; justify-content:center; flex-shrink:0; width:52px; height:52px; border-radius:50%; background:#242424; color:white; font-size:22px; font-weight:700; }
.account-profile h4 { font-size:20px; line-height:1.4; margin:0 0 4px; overflow-wrap:anywhere; }
.account-profile p { margin:0; font-size:14px; color:#66500d; }
#userDetailList { display:block; margin:14px 0 0; }
#userDetailList .account-detail-row { display:grid; grid-template-columns:155px minmax(0,1fr); gap:16px; padding:11px 0; border-bottom:1px solid #efefeb; font-size:15px; line-height:1.6; }
#userDetailList .account-detail-row:last-child { border-bottom:0; }
#userDetailList dt { color:#646464; font-weight:500; }
#userDetailList dd { color:#292929; font-weight:600; overflow-wrap:anywhere; }
#userDetailModal button:focus-visible { outline:2px solid #b48b12; outline-offset:3px; }
@media(max-width:540px) { #userDetailModal .user-modal-card { padding:20px; } #userDetailList .account-detail-row { grid-template-columns:1fr; gap:3px; } #userDetailModalTitle { font-size:22px!important; } }
#staffFormDialog { width:min(590px, 94vw); max-height:90vh; box-sizing:border-box; overflow:auto; margin:auto; padding:clamp(18px,3vw,28px); border:1px solid #e3dccf; border-radius:18px; box-shadow:0 18px 60px rgb(37 30 17 / 22%); color:var(--text); }
.staff-dialog-head { display:flex; justify-content:space-between; align-items:flex-start; gap:16px; border-bottom:1px solid #e8e3d9; margin-bottom:18px; padding-bottom:16px; }
.staff-dialog-head h2 { display:flex; align-items:center; gap:10px; margin:0 0 5px; font-size:1.35rem; }
.staff-dialog-head h2 i { color:#936a0d; }
.staff-dialog-head p { margin:0; color:var(--muted); }
.staff-dialog-close { display:grid; place-items:center; flex:none; width:36px; height:36px; border:1px solid #ded8cb; border-radius:10px; background:#faf8f2; color:var(--text); cursor:pointer; }
.staff-dialog-close:hover { background:#f2ecdf; }
.staff-accounts { width:100%; min-width:720px; table-layout:fixed; }
.staff-accounts th:nth-child(1) { width:28%; }
.staff-accounts th:nth-child(2) { width:19%; }
.staff-accounts th:nth-child(3) { width:16%; }
.staff-accounts th:nth-child(4) { width:15%; }
.staff-accounts .staff-identity { min-width:0; }
.staff-accounts .user-actions-group { flex-wrap:wrap; }
#staffFormDialog::backdrop { background:rgba(20,20,20,.6); }
</style>

<?php if ($msg): ?>
    <div class="alert <?= $msgIsError ? 'alert-danger' : 'alert-success' ?>" style="margin-bottom: 18px;"><?= e($msg) ?></div>
<?php endif; ?>

<div>
    <dialog id="staffFormDialog" aria-labelledby="staffFormTitle">
        <header class="staff-dialog-head">
            <div>
                <h2 id="staffFormTitle"><i class="bi bi-person-plus-fill" aria-hidden="true"></i><?= $edit ? 'Edit Staff User' : 'Add New Staff User' ?></h2>
                <p>Set up staff credentials and role permissions.</p>
            </div>
            <?php if ($edit): ?>
                <a class="staff-dialog-close" aria-label="Close edit form" href="<?= e($buildUsersQuery(['edit' => ''])) ?>"><i class="bi bi-x-lg" aria-hidden="true"></i></a>
            <?php else: ?>
                <button type="button" class="staff-dialog-close" aria-label="Close staff form" onclick="this.closest('dialog').close()"><i class="bi bi-x-lg" aria-hidden="true"></i></button>
            <?php endif; ?>
        </header>
        <form class="form" method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="<?= $edit ? 'edit' : 'add' ?>">
            <?php if ($edit): ?><input type="hidden" name="id" value="<?= e($edit['id']) ?>"><?php endif; ?>
            <div class="field"><label>Full Name</label><input name="full_name" maxlength="100" value="<?= e($edit['full_name'] ?? '') ?>" required></div>
            <div class="field"><label>Username</label><input name="username" maxlength="50" value="<?= e($edit['username'] ?? '') ?>" required></div>
            <div class="grid grid-2" style="gap: 12px;">
                <div class="field"><label>Email (Optional)</label><input type="email" name="email" maxlength="120" value="<?= e($edit['email'] ?? '') ?>"></div>
                <div class="field"><label for="staff-phone">Mobile (Optional)</label><input id="staff-phone" type="tel" name="phone" maxlength="11" pattern="09[0-9]{9}" placeholder="09171234567" value="<?= e($edit['phone'] ?? '') ?>"></div>
            </div>
            <div class="grid grid-2 staff-credentials" style="gap: 12px;">
                <div class="field">
                    <label for="staff-password">Password</label>
                    <input id="staff-password" type="password" name="password" minlength="6" <?= $edit ? 'aria-describedby="staff-password-hint"' : 'required' ?> autocomplete="new-password">
                    <?php if ($edit): ?><p class="staff-field-hint" id="staff-password-hint">Leave blank to keep the current password.</p><?php endif; ?>
                </div>
                <div class="field">
                    <label for="staff-pin">4-Digit POS PIN</label>
                    <input id="staff-pin" type="password" name="pin_code" inputmode="numeric" maxlength="4" pattern="[0-9]{4}" placeholder="4 digits" autocomplete="new-password" aria-describedby="staff-pin-hint">
                    <p class="staff-field-hint" id="staff-pin-hint">For cashier staff POS access only.<?= $edit ? ' Leave blank to keep the current PIN.' : '' ?></p>
                </div>
            </div>
            <div class="grid grid-2" style="gap: 12px;">
                <div class="field">
                    <label>Role</label>
                    <select name="role_id" required>
                        <?php foreach ($roles as $role): ?>
                        <option value="<?= e($role['id']) ?>" <?= ($edit['role_id'] ?? '') == $role['id'] ? 'selected' : '' ?>><?= e($role['role_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="field">
                    <label>Status</label>
                    <select name="status">
                        <option value="Active" <?= ($edit['status'] ?? 'Active') === 'Active' ? 'selected' : '' ?>>Active</option>
                        <option value="Inactive" <?= ($edit['status'] ?? '') === 'Inactive' ? 'selected' : '' ?>>Inactive</option>
                    </select>
                </div>
            </div>
            <div class="field" style="margin-top: 8px; margin-bottom: 12px;">
                <label style="display:flex; align-items:center; gap:8px; cursor:pointer; font-size:0.86rem; font-weight:500;">
                    <input type="checkbox" name="force_password_change" value="1" <?= !empty($edit['force_password_change']) ? 'checked' : '' ?> style="width:auto; margin:0;">
                    Require password change on next login (Temporary Password)
                </label>
            </div>
            <button class="btn btn-primary" type="submit"><i class="bi bi-save"></i><?= $edit ? 'Update Staff User' : 'Save Staff User' ?></button>
        </form>
    </dialog>

    <section class="card">
        <div class="page-head" style="flex-wrap: wrap;">
            <div>
                <h2 style="margin:0;"><?= $showArchivedStaff ? 'Archived Staff Accounts' : 'Staff Accounts' ?></h2>
                <p class="muted" style="margin:4px 0 0;font-size:13px;">Manage active staff roles or view archived staff records.</p>
            </div>
            <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin-left:auto;">
                <?php if ($edit): ?>
                    <a class="btn btn-primary" href="<?= e($buildUsersQuery(['edit' => '', 'add_staff' => 1])) ?>">Add New Staff</a>
                <?php else: ?>
                    <button type="button" class="btn btn-primary" onclick="document.getElementById('staffFormDialog').showModal()">Add New Staff</button>
                <?php endif; ?>
                <?php if ($showArchivedStaff): ?>
                    <a class="btn btn-secondary btn-sm-action" href="<?= e($buildUsersQuery(['archived_staff' => '', 'staff_page' => 1])) ?>"><i class="bi bi-people"></i> Active Staff</a>
                <?php else: ?>
                    <a class="btn btn-secondary btn-sm-action" href="<?= e($buildUsersQuery(['archived_staff' => '1', 'staff_page' => 1])) ?>"><i class="bi bi-archive"></i> Archived (<?= (int)$archivedStaffCount ?>)</a>
                <?php endif; ?>
                <?= render_pagination_controls($staffPage, $totalStaffPages, static fn(int $p) => $buildUsersQuery(['staff_page' => $p])) ?>
            </div>
        </div>
        <div class="table-wrap">
            <table class="staff-accounts">
                <thead><tr><th>Name / Username</th><th>Role</th><th>POS PIN</th><th>Status</th><th>Actions</th></tr></thead>
                <tbody>
                    <?php if (!$users): ?>
                        <tr><td colspan="5" class="muted" style="text-align:center;padding:24px;">No staff accounts found in this view.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($users as $row): ?>
                    <?php
                    $isSupportedRole = in_array($row['role_name'], ['Admin', 'Cashier', 'Kitchen Staff', 'Inventory Staff'], true);
                    $isArchived = !empty($row['deleted_at']) || !empty($row['is_archived']) || !$isSupportedRole;
                    $isSelf = (int)$row['id'] === $currentAdminId;
                    $detailPayload = [
                        'type' => 'Staff Account',
                        'id' => (int)$row['id'],
                        'full_name' => (string)$row['full_name'],
                        'username' => '@' . (string)$row['username'],
                        'role' => (string)$row['role_name'] . ($isSupportedRole ? '' : ' (Retired Legacy Role)'),
                        'status' => $isArchived ? 'Archived (' . (string)$row['status'] . ')' : (string)$row['status'],
                        'email' => (string)($row['email'] ?: '-'),
                        'phone' => (string)($row['phone'] ?: '-'),
                        'address' => (string)($row['customer_address'] ?: '-'),
                        'created_at' => !empty($row['created_at']) ? date('M d, Y h:i A', strtotime($row['created_at'])) : '-',
                        'archived_at' => !empty($row['deleted_at'])
                            ? date('M d, Y h:i A', strtotime($row['deleted_at']))
                            : ($isArchived ? 'Archived (Legacy Role)' : 'Not archived'),
                        'orders' => 'N/A (Staff)',
                    ];
                    ?>
                    <tr>
                        <td>
                            <div class="staff-identity">
                                <strong><?= e($row['full_name']) ?></strong>
                                <div class="staff-identity-meta">
                                    <span class="muted">@<?= e($row['username']) ?></span>
                                    <?php if ($isSelf): ?><span class="badge badge-warning staff-self-badge">You</span><?php endif; ?>
                                </div>
                            </div>
                        </td>
                        <td>
                            <?= e($row['role_name']) ?>
                            <?php if (!$isSupportedRole): ?>
                                <br><small class="muted">Legacy (Retired)</small>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if (!empty($row['pin_code'])): ?>
                                <span class="badge badge-info" style="font-family:monospace; font-size:12px; letter-spacing:2px;">••••</span>
                            <?php else: ?>
                                <span class="muted" style="font-size:12px;">-</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($isArchived): ?>
                                <span class="badge badge-danger">Archived</span>
                            <?php else: ?>
                                <span class="badge <?= $row['status'] === 'Active' ? 'badge-success' : 'badge-muted' ?>"><?= e($row['status']) ?></span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <div class="user-actions-group">
                                <button type="button" class="btn btn-secondary btn-sm-action" title="View User Details" aria-label="View User Details" data-user-detail="<?= e(json_encode($detailPayload)) ?>" onclick="openUserDetailModal(this)">
                                    <i class="bi bi-eye"></i>
                                </button>
                                <?php if (!$isArchived && $isSupportedRole): ?>
                                    <a class="btn btn-secondary btn-sm-action" title="Edit Staff User" aria-label="Edit Staff User" href="<?= e($buildUsersQuery(['edit' => (int)$row['id']])) ?>">
                                        <i class="bi bi-pencil"></i>
                                    </a>
                                    <?php if ($row['status'] === 'Active'): ?>
                                        <?php if (!$isSelf): ?>
                                        <form method="post">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="deactivate_staff">
                                            <input type="hidden" name="id" value="<?= (int)$row['id'] ?>">
                                            <button type="submit" class="btn btn-secondary btn-sm-action" title="Deactivate Staff User" data-confirm="Deactivate staff account @<?= e($row['username']) ?>?">
                                                <i class="bi bi-pause-circle"></i> Deactivate
                                            </button>
                                        </form>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <form method="post">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="activate_staff">
                                            <input type="hidden" name="id" value="<?= (int)$row['id'] ?>">
                                            <button type="submit" class="btn btn-primary btn-sm-action" title="Activate Staff User" data-confirm="Activate staff account @<?= e($row['username']) ?>?">
                                                <i class="bi bi-check-circle"></i> Activate
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                    <?php if (!$isSelf): ?>
                                        <form method="post">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="archive_staff">
                                            <input type="hidden" name="id" value="<?= (int)$row['id'] ?>">
                                            <button type="submit" class="btn btn-danger btn-sm-action" title="Archive Staff User" data-confirm="Archive staff account @<?= e($row['username']) ?>? Historical records will be preserved.">
                                                <i class="bi bi-archive"></i>
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                <?php elseif ($isArchived && $isSupportedRole): ?>
                                    <form method="post">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="restore_staff">
                                        <input type="hidden" name="id" value="<?= (int)$row['id'] ?>">
                                        <button type="submit" class="btn btn-primary btn-sm-action" title="Restore Staff User" data-confirm="Restore archived staff account @<?= e($row['username']) ?> to Active status?">
                                            <i class="bi bi-arrow-counterclockwise"></i> Restore
                                        </button>
                                    </form>
                                <?php else: ?>
                                    <span class="muted" style="font-size:12px;">Retired Role</span>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
</div>

<!-- Online Registered Customers -->
<section class="card" style="margin-top: 24px;">
    <div class="page-head" style="margin-bottom: 16px; flex-wrap: wrap;">
        <div>
            <h2 style="margin:0;"><i class="bi bi-globe" style="color: var(--primary);"></i> Online Registered Customers</h2>
            <p class="muted" style="margin:4px 0 0;font-size:13px;">Customer accounts registered via the online ordering storefront.</p>
        </div>
        <div style="display:flex; align-items:center; gap:12px; flex-wrap:wrap; margin-left:auto;">
            <a class="btn btn-secondary btn-sm-action" href="<?= BASE_URL ?>/modules/admin/customers.php"><i class="bi bi-search"></i> Search Customers</a>
            <span style="font-size: 0.85rem; color: var(--muted); font-weight: 600;"><?= (int)$totalOnlineCustomers ?> registered</span>
            <?= render_pagination_controls($customerPage, $totalCustomerPages, static fn(int $p) => $buildUsersQuery(['customer_page' => $p])) ?>
        </div>
    </div>
    <?php if (empty($onlineCustomers)): ?>
        <div style="text-align:center; padding: 40px; color: var(--muted);">
            <i class="bi bi-people" style="font-size: 2rem; display:block; margin-bottom: 8px;"></i>
            No online customers have registered yet.
        </div>
    <?php else: ?>
    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>Name</th>
                    <th>Email</th>
                    <th>Phone</th>
                    <th>Role</th>
                    <th>Orders</th>
                    <th>Status</th>
                    <th>Registered</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($onlineCustomers as $c): ?>
                <?php
                $isCustArchived = !empty($c['deleted_at']);
                $isCustActive = !$isCustArchived && ($c['status'] === 'Active') && (($c['customer_status'] ?? 'Active') === 'Active');
                $custStatusLabel = $isCustActive ? 'Active' : 'Inactive';
                $custDetailPayload = [
                    'type' => 'Online Customer',
                    'id' => (int)$c['id'],
                    'full_name' => (string)$c['full_name'],
                    'username' => (string)($c['username'] ? '@' . $c['username'] : '-'),
                    'role' => (string)($c['role_name'] ?? 'Customer (Online)'),
                    'status' => $isCustArchived ? 'Inactive (Archived)' : $custStatusLabel,
                    'email' => (string)($c['email'] ?: '-'),
                    'phone' => (string)($c['phone'] ?: '-'),
                    'address' => (string)($c['customer_address'] ?: '-'),
                    'created_at' => !empty($c['created_at']) ? date('M d, Y h:i A', strtotime($c['created_at'])) : '-',
                    'archived_at' => $isCustArchived ? date('M d, Y h:i A', strtotime($c['deleted_at'])) : 'Not archived',
                    'orders' => (int)$c['total_orders'] . ' online order(s)',
                ];
                ?>
                <tr>
                    <td>
                        <strong><?= e($c['full_name']) ?></strong>
                        <?php if ($isCustArchived): ?><br><small class="muted">Archived</small><?php endif; ?>
                    </td>
                    <td><?= e($c['email'] ?? '-') ?></td>
                    <td><?= e($c['phone'] ?? '-') ?></td>
                    <td><?= e($c['role_name'] ?? 'Customer (Online)') ?></td>
                    <td><span class="badge badge-success"><?= (int)$c['total_orders'] ?> orders</span></td>
                    <td>
                        <span class="badge <?= $isCustActive ? 'badge-success' : 'badge-muted' ?>"><?= e($custStatusLabel) ?></span>
                        <?php if (!empty($c['cod_blocked'])): ?>
                            <br><span class="badge badge-danger" style="margin-top:4px;font-size:11px;">COD Blocked (<?= (int)$c['cod_fail_count'] ?> fails)</span>
                        <?php elseif ((int)($c['cod_fail_count'] ?? 0) > 0): ?>
                            <br><span class="badge badge-warning" style="margin-top:4px;font-size:11px;"><?= (int)$c['cod_fail_count'] ?> COD fail(s)</span>
                        <?php endif; ?>
                    </td>
                    <td style="font-size:0.82rem; color:var(--muted);"><?= date('M d, Y', strtotime($c['created_at'])) ?></td>
                    <td>
                        <div class="user-actions-group">
                            <button type="button" class="btn btn-secondary btn-sm-action" title="View Customer Details" aria-label="View Customer Details" data-user-detail="<?= e(json_encode($custDetailPayload)) ?>" onclick="openUserDetailModal(this)">
                                <i class="bi bi-eye"></i>
                            </button>
                            <?php if (!empty($c['cod_blocked']) || (int)($c['cod_fail_count'] ?? 0) > 0): ?>
                                <form method="post">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="reset_cod">
                                    <input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
                                    <button type="submit" class="btn btn-secondary btn-sm-action" title="Reset COD Block & Fail Count" data-confirm="Reset COD fail count and lift COD block for <?= e($c['full_name']) ?>?">
                                        <i class="bi bi-shield-check"></i> Unblock COD
                                    </button>
                                </form>
                            <?php endif; ?>
                            <?php if ($isCustArchived): ?>
                                <form method="post">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="restore_customer">
                                    <input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
                                    <button type="submit" class="btn btn-primary btn-sm-action" title="Restore Customer" data-confirm="Restore and activate customer account for <?= e($c['full_name']) ?>?">
                                        <i class="bi bi-arrow-counterclockwise"></i> Restore
                                    </button>
                                </form>
                            <?php else: ?>
                                <?php if ($isCustActive): ?>
                                    <button type="button" class="btn btn-secondary btn-sm-action" title="Deactivate Customer Account" onclick="openCustomerDeactivateModal(<?= (int)$c['id'] ?>, '<?= e(addslashes($c['full_name'])) ?>')">
                                        <i class="bi bi-pause-circle"></i> Deactivate
                                    </button>
                                <?php else: ?>
                                    <form method="post">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="activate_customer">
                                        <input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
                                        <button type="submit" class="btn btn-primary btn-sm-action" title="Activate Customer Account" data-confirm="Set customer account for <?= e($c['full_name']) ?> to Active?">
                                            <i class="bi bi-check-circle"></i> Activate
                                        </button>
                                    </form>
                                <?php endif; ?>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</section>

<!-- View User Details Modal -->
<div class="user-modal-backdrop" id="userDetailModal" role="dialog" aria-modal="true" aria-labelledby="userDetailModalTitle" onclick="if(event.target===this)closeUserModal('userDetailModal')">
    <div class="user-modal-card">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;">
            <h3 id="userDetailModalTitle" style="margin:0;font-size:20px;">Account Details</h3>
            <button type="button" class="btn btn-secondary btn-sm-action" onclick="closeUserModal('userDetailModal')">Close</button>
        </div>
        <div class="account-profile"><span id="accountProfileAvatar" class="account-avatar" aria-hidden="true"></span><div><h4 id="accountProfileName"></h4><p id="accountProfileType"></p></div></div>
        <dl class="user-detail-grid" id="userDetailList"></dl>
    </div>
</div>

<!-- Deactivate Online Customer Modal -->
<div class="user-modal-backdrop" id="customerDeactivateModal" role="dialog" aria-modal="true" aria-labelledby="customerDeactivateModalTitle" onclick="if(event.target===this)closeUserModal('customerDeactivateModal')">
    <div class="user-modal-card" style="max-width: 480px;">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;margin-bottom:14px;">
            <h3 id="customerDeactivateModalTitle" style="margin:0;font-size:20px;color:var(--text);">Deactivate Customer</h3>
            <button type="button" class="btn btn-secondary btn-sm-action" onclick="closeUserModal('customerDeactivateModal')">Cancel</button>
        </div>
        <p style="margin:0 0 14px;font-size:14px;color:var(--muted);line-height:1.5;">
            You are setting <strong id="deactCustName" style="color:var(--text);"></strong> to <span class="badge badge-muted">Inactive</span>. Their active sessions will be revoked and they will be prevented from placing orders or logging in.
        </p>
        <form class="form" method="post" id="customerDeactivateForm">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="deactivate_customer">
            <input type="hidden" name="id" id="deactCustId">
            <div class="field" style="margin-bottom:16px;">
                <label for="deactCustReason" style="font-weight:600;display:block;margin-bottom:6px;">Reason for Deactivation <span style="color:var(--danger);font-weight:normal;">* (Required)</span></label>
                <textarea name="reason" id="deactCustReason" rows="3" maxlength="255" required placeholder="e.g. Repeated bogus COD orders, abusive remarks, fraudulent identity" style="width:100%;box-sizing:border-box;border-radius:8px;padding:10px 12px;border:1px solid var(--border);font-family:inherit;font-size:14px;resize:vertical;"></textarea>
                <small class="muted" style="display:block;margin-top:4px;font-size:12px;">This reason will be recorded in the permanent audit trail.</small>
            </div>
            <div style="display:flex;justify-content:flex-end;gap:10px;">
                <button type="button" class="btn btn-secondary" onclick="closeUserModal('customerDeactivateModal')">Cancel</button>
                <button type="submit" class="btn btn-danger"><i class="bi bi-pause-circle"></i> Set as Inactive</button>
            </div>
        </form>
    </div>
</div>

<script>
<?php if ($edit || isset($_GET['add_staff']) || ($msgIsError && ($_POST['action'] ?? '') === 'add')): ?>
document.getElementById('staffFormDialog').showModal();
<?php endif; ?>
function openUserDetailModal(btn) {
    var raw = btn ? btn.getAttribute('data-user-detail') : '';
    if (!raw) return;
    try {
        var data = JSON.parse(raw);
        var dl = document.getElementById('userDetailList');
        if (!dl) return;
        document.getElementById('accountProfileName').textContent = data.full_name || 'Account';
        document.getElementById('accountProfileAvatar').textContent = (data.full_name || 'A').trim().charAt(0).toUpperCase();
        document.getElementById('accountProfileType').textContent = (data.type || 'Account') + ' · #' + (data.id || '-');
        document.getElementById('userDetailModalTitle').textContent = data.type === 'Staff Account' ? 'Staff Account Details' : 'Customer Account Details';
        var rows = [
            ['Username', data.username || '-'],
            ['Role', data.role || '-'],
            ['Status', data.status || '-'],
            ['Email', data.email || '-'],
            ['Mobile Phone', data.phone || '-'],
            ['Address', data.address || '-'],
            ['Order History', data.orders || '-'],
            ['Created / Registered', data.created_at || '-'],
            ['Archive State', data.archived_at || '-']
        ];
        dl.innerHTML = rows.map(function (r) {
            var d = document.createElement('div');
            d.textContent = r[1];
            return '<div class="account-detail-row"><dt>' + r[0] + '</dt><dd>' + d.innerHTML + '</dd></div>';
        }).join('');
        document.getElementById('userDetailModal').classList.add('show');
    } catch (_) {}
}

function openCustomerDeactivateModal(id, name) {
    var idInput = document.getElementById('deactCustId');
    var nameSpan = document.getElementById('deactCustName');
    var reasonInput = document.getElementById('deactCustReason');
    if (idInput) idInput.value = id;
    if (nameSpan) nameSpan.textContent = name;
    if (reasonInput) reasonInput.value = '';
    var modal = document.getElementById('customerDeactivateModal');
    if (modal) {
        modal.classList.add('show');
        setTimeout(function() {
            if (reasonInput) reasonInput.focus();
        }, 50);
    }
}

function closeUserModal(id) {
    var el = document.getElementById(id);
    if (el) el.classList.remove('show');
}

document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') {
        closeUserModal('userDetailModal');
        closeUserModal('customerDeactivateModal');
    }
});
</script>
<?php
$auditSearch = is_string($_GET['audit_search'] ?? null) ? trim($_GET['audit_search']) : '';
$auditAction = "CASE a.action WHEN 'Shift Started' THEN 'Shift Open' WHEN 'Shift Closed / Handover' THEN 'Shift Close' WHEN 'qr_payment_verified' THEN 'GCash Payment Verified' WHEN 'qr_payment_rejected' THEN 'GCash Payment Rejected' WHEN 'qr_payment_cancelled' THEN 'GCash Payment Cancelled' WHEN 'delivery_completed' THEN 'Delivery Completed' ELSE REPLACE(a.action,'_',' ') END";
$auditFrom = "FROM (
    SELECT 0 AS source_order,id,user_id,CONVERT(user_role USING utf8mb4) COLLATE utf8mb4_unicode_ci AS user_role,
           CONVERT(action USING utf8mb4) COLLATE utf8mb4_unicode_ci AS action,created_at,
           CONVERT(details USING utf8mb4) COLLATE utf8mb4_unicode_ci AS context,
           CONVERT(target_type USING utf8mb4) COLLATE utf8mb4_unicode_ci AS target_kind,
           CONVERT(target_id USING utf8mb4) COLLATE utf8mb4_unicode_ci AS reference_id,NULL AS quantity FROM audit_logs
    WHERE user_id IS NOT NULL AND user_role IS NOT NULL AND LOWER(user_role) NOT LIKE 'customer%'
    UNION ALL
    SELECT 1,i.id,i.user_id,CONVERT(r.role_name USING utf8mb4) COLLATE utf8mb4_unicode_ci,
           CONCAT(CONVERT(CASE WHEN i.action='Stock In' AND (i.remarks LIKE '% for order %' OR i.remarks LIKE 'Silog egg return %') THEN 'Order stock return' ELSE i.action END USING utf8mb4) COLLATE utf8mb4_unicode_ci, ' - ', COALESCE(CONVERT(m.item_name USING utf8mb4) COLLATE utf8mb4_unicode_ci,'Inventory item')),i.created_at,
           CONVERT(i.remarks USING utf8mb4) COLLATE utf8mb4_unicode_ci,'Menu item',i.menu_item_id,i.quantity
    FROM inventory_logs i JOIN users actor ON actor.id=i.user_id JOIN roles r ON r.id=actor.role_id
    LEFT JOIN menu_items m ON m.id=i.menu_item_id
    WHERE i.action IN ('Stock In','Stock Out','Adjustment') AND LOWER(r.role_name) NOT LIKE 'customer%'
) a LEFT JOIN users u ON u.id=a.user_id
    LEFT JOIN orders related ON a.target_kind='order' AND a.reference_id REGEXP '^[0-9]+$' AND related.id=CAST(a.reference_id AS UNSIGNED)";
$auditParams = [];
if ($auditSearch !== '') {
    $auditFrom .= " WHERE LOCATE(?, CONCAT_WS(' ',CONVERT(u.full_name USING utf8mb4) COLLATE utf8mb4_unicode_ci,
        CONVERT(u.username USING utf8mb4) COLLATE utf8mb4_unicode_ci,a.user_role,$auditAction,a.created_at,a.context,CONVERT(related.order_no USING utf8mb4) COLLATE utf8mb4_unicode_ci)) > 0";
    $auditParams[] = $auditSearch;
}
$countAudit = $conn->prepare("SELECT COUNT(*) $auditFrom");
$countAudit->execute($auditParams);
$auditTotal = (int)$countAudit->fetchColumn();
$auditPages = max(1, (int)ceil($auditTotal / 10));
$auditPage = max(1, min($auditPages, (int)($_GET['audit_page'] ?? 1)));
$auditOffset = ($auditPage - 1) * 10;
$auditStmt = $conn->prepare("SELECT u.full_name,u.username,a.user_role,$auditAction AS action,a.created_at,a.context,a.target_kind,a.reference_id,a.quantity,a.id,a.source_order,related.order_no,related.customer_name
    $auditFrom ORDER BY a.created_at DESC,a.source_order,a.id DESC LIMIT 10 OFFSET $auditOffset");
$auditStmt->execute($auditParams);
$audit = $auditStmt->fetchAll();
?>
<style>
#staff-audit {width:100%;box-sizing:border-box}
.audit-head,.audit-tools,.audit-tools form {display:flex;align-items:center;gap:10px;flex-wrap:wrap}
.audit-head {justify-content:space-between;margin-bottom:16px}
.audit-head h2 {margin:0}
.audit-tools {margin-left:auto;justify-content:flex-end}
.audit-search {display:flex;align-items:center;gap:8px;border:1px solid #dce3ec;border-radius:9px;background:#f8fafc;padding:8px 12px}
#staff-audit .audit-search {width:min(260px,75vw);box-sizing:border-box}
#staff-audit .audit-search:focus-within {border-color:#bb8600;box-shadow:0 0 0 3px #f9eabe}
#staff-audit .audit-search input,#staff-audit .audit-search input:focus-visible {appearance:none;outline:none;box-shadow:none;border:0;background:transparent;font:inherit;font-size:14px;flex:1;min-width:0;width:100%;padding:0}

#staff-audit table {width:100%}
#staff-audit tr[data-event] {cursor:pointer}
#staff-audit tr[data-event]:focus-visible {outline:2px solid #bf8800}
#auditEvent {width:min(510px,92vw);border:0;border-top:4px solid #efb920;border-radius:16px;padding:22px}
#auditEvent::backdrop {background:#201b1599}
#auditEvent header {display:flex;align-items:center;justify-content:space-between;gap:16px;border-bottom:1px solid #ece4d8;padding-bottom:12px}
#auditEvent h2 {font-size:1.14rem;margin:0}
#auditEvent h3 {background:#fff6df;border-radius:9px;padding:12px;font-size:1rem;color:#654900}
#auditEvent dl {display:grid;grid-template-columns:minmax(95px,34%) minmax(0,1fr);gap:10px 16px;font-size:.9rem;line-height:1.5}
#auditEvent dt {color:#695e50}
#auditEvent dd {font-variant-numeric:tabular-nums}

#auditEvent dd {margin:0;text-align:right;overflow-wrap:anywhere}
</style>
<section class="card" id="staff-audit"><div class="audit-head"><div><h2>Staff Audit Trail</h2><small>Showing <?= count($audit) ?> of <?= $auditTotal ?> events</small></div><div class="audit-tools">
<form method="get" action="#staff-audit"><label class="audit-search"><i class="bi bi-search"></i><input aria-label="Search staff activity" type="search" name="audit_search" value="<?= e($auditSearch) ?>" placeholder="Search staff activity"></label>
<?php if ($auditSearch !== ''): ?> <a href="<?= e($buildUsersQuery(['audit_search'=>'','audit_page'=>1])) ?>#staff-audit">Clear</a><?php endif; ?></form>
<?= render_pagination_controls($auditPage,$auditPages,static fn(int $p) => $buildUsersQuery(['audit_page'=>$p,'audit_search'=>$auditSearch]).'#staff-audit') ?>
</div></div><div style="overflow-x:auto"><table class="table"><thead><tr><th>Date &amp; Time</th><th>Staff Name</th><th>Username</th><th>Role</th><th>Action</th></tr></thead><tbody>
<?php foreach ($audit as $entry):
    $event = ['Event record'=>($entry['source_order'] ? 'Inventory #' : 'Audit #').$entry['id'],
        'Date and time'=>$entry['created_at'],'Staff name'=>$entry['full_name'] ?? 'Former staff',
        'Username'=>$entry['username'],'Role'=>$entry['user_role'],'Action'=>ucfirst($entry['action']),
        'Order number'=>$entry['order_no'],'Customer name'=>$entry['customer_name'],
        'Quantity'=>$entry['quantity'] === null ? null : (string)(float)$entry['quantity']];
    $context = trim((string)$entry['context']);
    $action = $entry['action'];
    if ($action === 'GCash Payment Rejected' && preg_match('/^Payment rejected by .+? \(Reason: (.*)\)$/s', $context, $parts)) {
        $event['Rejection reason'] = $parts[1];
    } elseif (str_starts_with($action, 'Order stock return - ') && preg_match('/^(.*?) for order ((?:ORD|ONL)-[\d-]+)$/is', $context, $parts)) {
        $event['Order number'] = $parts[2];
        $event['Return reason'] = $parts[1];
    } elseif (str_starts_with($action, 'Order stock return - ') && preg_match('/^Silog egg return ((?:ORD|ONL)-[\d-]+)$/i', $context, $parts)) {
        $event['Order number'] = $parts[1];
        $event['Return reason'] = 'Eggs reserved for this order were returned to stock.';
    } elseif ($action === 'Shift Open' && preg_match('/^Cashier #\d+ started shift on (.+) with opening cash \x{20B1}([\d,.]+)$/u', $context, $parts)) {
        $event['Terminal'] = $parts[1];
        $event['Opening cash'] = money((float)str_replace(',', '', $parts[2]));
    } elseif ($entry['target_kind'] !== 'staff_request' && !in_array($context, ['Staff sign-in','Staff sign-out'], true)) {
        $event['Activity note'] = $context;
    }
    $hideReference = $entry['source_order'] || in_array($action, ['Login','Logout','Shift Open','Shift Close'], true);
    if (!$hideReference && !$entry['order_no'] && $entry['reference_id'] !== null && $entry['reference_id'] !== '') {
        $label = ucfirst(str_replace('_', ' ', $entry['target_kind'] ?: 'Record')).' ID';
        $event[$label] = $entry['reference_id'];
    }
?><tr tabindex="0" aria-haspopup="dialog" data-event="<?= e(json_encode($event, JSON_INVALID_UTF8_SUBSTITUTE)) ?>"><td><?= e($entry['created_at']) ?></td><td><?= e($entry['full_name'] ?? 'Former staff') ?></td><td><?= e($entry['username'] ?? '') ?></td><td><?= e($entry['user_role']) ?></td><td><?= e(ucfirst($entry['action'])) ?></td></tr><?php endforeach; ?>
<?php if (!$audit): ?><tr><td colspan="5"><?= $auditSearch !== '' ? 'No matching staff activity.' : 'No staff events recorded yet.' ?></td></tr><?php endif; ?></tbody></table></div></section>
<dialog id="auditEvent" aria-labelledby="auditEventTitle"><header><h2 id="auditEventTitle">Staff activity details</h2><button type="button" class="btn btn-secondary" onclick="this.closest('dialog').close()">Close</button></header><h3></h3><dl></dl></dialog>
<script>
document.querySelectorAll('#staff-audit [data-event]').forEach(row => {
    function openEvent() {
        const dialog = document.getElementById('auditEvent');
        const list = dialog.querySelector('dl');
        list.replaceChildren();
        const activity = JSON.parse(row.dataset.event);
        dialog.querySelector('h3').textContent = activity.Action;
        delete activity.Action;
        for (const [label, value] of Object.entries(activity)) {
            if (value === null || value === '') continue;
            const term = document.createElement('dt');
            const detail = document.createElement('dd');
            term.textContent = label;
            detail.textContent = value;
            list.append(term, detail);
        }
        dialog.showModal();
    }
    row.addEventListener('click', openEvent);
    row.addEventListener('keydown', event => {
        if (event.key === 'Enter' || event.key === ' ') { event.preventDefault(); openEvent(); }
    });
});
</script>
<?php include ROOT_PATH . '/includes/footer.php'; ?>
