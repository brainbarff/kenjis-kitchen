<?php
/**
 * Cashier POS Authentication API
 * POST /modules/pos/cashier_auth_api.php?action=login|current|logout
 */
header('Content-Type: application/json; charset=UTF-8');
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");

require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once ROOT_PATH . '/config/db.php';
require_once ROOT_PATH . '/includes/pos_cashier.php';
require_role(['admin', 'cashier']);

if (($_GET['action'] ?? '') !== 'current' || $_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'msg' => 'Sign out of the staff account to change cashiers.']);
    exit;
}
try {
    pos_active_cashier($conn);
    echo json_encode(['ok' => true, 'authenticated' => true, 'cashier' => $_SESSION['pos_active_cashier']]);
} catch (RuntimeException $e) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'authenticated' => false]);
}
