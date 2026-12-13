<?php
define('BOOTSTRAP_API_REQUEST', true);
require_once __DIR__ . '/../includes/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$userId = $GLOBALS['active_user_id'] ?? null;
if (!is_int($userId) || $userId < 1) {
    http_response_code(401);
    echo json_encode(['authenticated' => false]);
    exit;
}

echo json_encode(['authenticated' => true]);
