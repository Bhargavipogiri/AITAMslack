<?php

function sqliteCompatibilitySql(string $sql): string
{
    $sql = preg_replace('/\s+FOR\s+UPDATE\b/i', '', $sql) ?? $sql;
    $sql = preg_replace(
        '/NOW\(\)\s*-\s*INTERVAL\s+(\d+)\s+SECOND/i',
        "datetime('now', '-$1 seconds')",
        $sql
    ) ?? $sql;
    $sql = str_ireplace('NOW()', 'CURRENT_TIMESTAMP', $sql);
    $sql = preg_replace(
        '/CAST\((.*?)\s+AS\s+CHAR\)/i',
        'CAST($1 AS TEXT)',
        $sql
    ) ?? $sql;
    $sql = preg_replace(
        '/\bLEFT\(([^,]+),\s*(\d+)\)/i',
        'substr($1, 1, $2)',
        $sql
    ) ?? $sql;
    $sql = preg_replace(
        '/CONVERT\((.*?)\s+USING\s+utf8mb4\)/i',
        '$1',
        $sql
    ) ?? $sql;
    $sql = preg_replace(
        '/\s+COLLATE\s+utf8mb4_[a-z0-Z_]+/i',
        '',
        $sql
    ) ?? $sql;

    return $sql;
}

class SQLiteCompatPDO extends PDO
{
    public function __construct(
        string $dsn,
        ?string $username = null,
        ?string $password = null,
        array $options = []
    ) {
        parent::__construct($dsn, $username, $password, $options);

        $this->sqliteCreateFunction(
            'CONCAT',
            static function (...$parts): string {
                return implode('', array_map(
                    static fn(mixed $part): string => $part === null ? '' : (string)$part,
                    $parts
                ));
            },
            -1
        );
        $this->sqliteCreateFunction(
            'CONCAT_WS',
            static function ($separator, ...$parts): string {
                return implode(
                    (string)$separator,
                    array_map(
                        static fn(mixed $part): string => $part === null ? '' : (string)$part,
                        $parts
                    )
                );
            },
            -1
        );
        $this->sqliteCreateFunction(
            'LEFT',
            static fn(mixed $text, int $length): string => $length <= 0
                ? ''
                : substr((string)$text, 0, $length),
            2
        );
        $this->sqliteCreateFunction(
            'NOW',
            static fn(): string => gmdate('Y-m-d H:i:s'),
            0
        );
    }

    public function prepare(string $query, array $options = [])
    {
        return parent::prepare(sqliteCompatibilitySql($query), $options);
    }

    public function query(
        string $query,
        ?int $fetchMode = null,
        mixed ...$fetchModeArgs
    ) {
        return parent::query(
            sqliteCompatibilitySql($query),
            $fetchMode,
            ...$fetchModeArgs
        );
    }

    public function exec(string $statement)
    {
        return parent::exec(sqliteCompatibilitySql($statement));
    }
}

$databasePath = __DIR__ . '/../database/aitamslack.sqlite';
$dsn = "sqlite:{$databasePath}";

$options = [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
];

try {
    if (!is_file($databasePath)) {
        throw new RuntimeException('Local SQLite database was not found.');
    }

    $pdo = new SQLiteCompatPDO($dsn, null, null, $options);
    $pdo->exec('PRAGMA foreign_keys = ON');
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

    die('Database connection error. Please create the local SQLite database.');
} catch (RuntimeException $e) {
    error_log('Database Connection Failed: ' . $e->getMessage());
    die('Database connection error. Please create the local SQLite database.');
}
