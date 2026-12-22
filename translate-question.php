<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/groq_moderator.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed.']);
    exit;
}

$title    = trim((string) ($_POST['title'] ?? ''));
$body     = trim((string) ($_POST['body'] ?? ''));
$category = trim((string) ($_POST['category'] ?? 'Academics'));

if ($title === '' && $body === '') {
    http_response_code(422);
    echo json_encode(['ok' => false, 'error' => 'Please enter a question to translate and check.']);
    exit;
}

$result = gmTranslateAndModerate($category, $title, $body);

if (!$result['ok']) {
    http_response_code(503);
    echo json_encode($result, JSON_UNESCAPED_UNICODE);
    exit;
}

echo json_encode($result, JSON_UNESCAPED_UNICODE);
