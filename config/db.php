<?php

$host = 'sql113.infinityfree.com';
$port = 3306;
$dbname = 'if0_43688347_aitamslack';
$username = 'if0_43668347';
$password = 'yajmen1729';
$charset = 'utf8mb4';

$dsn = "mysql:host={$host};port={$port};dbname={$dbname};charset={$charset}";

$options = [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
];

try {
    $pdo = new PDO($dsn, $username, $password, $options);
} catch (PDOException $e) {
    error_log('Database Connection Failed: ' . $e->getMessage());

    if (basename((string)($_SERVER['SCRIPT_NAME'] ?? '')) === 'answer-replies.php') {
        $action = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST'
            ? ($_POST['action'] ?? '')
            : ($_GET['action'] ?? '');
        $message = match ($action) {
            'create', 'edit' => 'Your reply could not be saved. Please try again.',
            'delete' => 'Unable to delete the reply. Please try again.',
            default => 'Unable to load replies.',
        };

        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => $message]);
        exit;
    }

    die('Database connection error. Please ensure MySQL is running in XAMPP.');
}
