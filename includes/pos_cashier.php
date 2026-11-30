<?php
declare(strict_types=1);

/** Resolve the POS operator from the authenticated staff account. */
function pos_active_cashier(PDO $conn): array
{
    $stmt = $conn->prepare("SELECT u.id, u.username, u.full_name, r.role_name
        FROM users u JOIN roles r ON r.id = u.role_id
        WHERE u.id = ? AND u.status = 'Active' AND u.is_archived = 0
          AND u.deleted_at IS NULL AND r.role_name IN ('Cashier','Admin')");
    $stmt->execute([(int)($_SESSION['u_id'] ?? 0)]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user) {
        unset($_SESSION['pos_active_cashier']);
        throw new RuntimeException('Sign in with an active staff account.');
    }
    $_SESSION['pos_active_cashier'] = [
        'id' => (int)$user['id'], 'username' => $user['username'],
        'full_name' => $user['full_name'], 'role' => $user['role_name']
    ];
    return $user;
}
