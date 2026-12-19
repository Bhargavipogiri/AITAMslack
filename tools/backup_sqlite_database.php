<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$projectRoot = dirname(__DIR__);
$databasePath = $projectRoot
    . DIRECTORY_SEPARATOR . 'database'
    . DIRECTORY_SEPARATOR . 'aitamslack.sqlite';
$backupDirectory = $projectRoot . DIRECTORY_SEPARATOR . 'backups';
$backupPath = null;

try {
    if (!is_file($databasePath)) {
        throw new RuntimeException('The active SQLite database was not found.');
    }

    if (
        !is_dir($backupDirectory)
        && !mkdir($backupDirectory, 0750, true)
        && !is_dir($backupDirectory)
    ) {
        throw new RuntimeException('The backup directory could not be created.');
    }

    $source = new PDO(
        'sqlite:' . $databasePath,
        null,
        null,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    $source->exec('PRAGMA busy_timeout = 10000');

    $timestamp = gmdate('Ymd-His');
    $backupPath = $backupDirectory
        . DIRECTORY_SEPARATOR
        . 'aitamslack-' . $timestamp . '.sqlite';
    $suffix = 1;

    while (file_exists($backupPath)) {
        $backupPath = $backupDirectory
            . DIRECTORY_SEPARATOR
            . 'aitamslack-' . $timestamp . '-' . $suffix++ . '.sqlite';
    }

    $source->exec('VACUUM INTO ' . $source->quote($backupPath));

    if (!is_file($backupPath) || filesize($backupPath) === 0) {
        throw new RuntimeException('The backup file is missing or empty.');
    }

    $backup = new PDO(
        'sqlite:' . $backupPath,
        null,
        null,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    $integrity = $backup->query('PRAGMA integrity_check')->fetchColumn();

    if ($integrity !== 'ok') {
        throw new RuntimeException('SQLite integrity check failed for the backup.');
    }

    $tableRowCounts = static function (PDO $connection): array {
        $tables = $connection->query(
            "SELECT name
             FROM sqlite_master
             WHERE type = 'table'
               AND name NOT LIKE 'sqlite_%'
             ORDER BY name"
        )->fetchAll(PDO::FETCH_COLUMN);
        $counts = [];

        foreach ($tables as $table) {
            $identifier = '"' . str_replace('"', '""', (string)$table) . '"';
            $counts[(string)$table] = (int)$connection
                ->query('SELECT COUNT(*) FROM ' . $identifier)
                ->fetchColumn();
        }

        return $counts;
    };

    if ($tableRowCounts($source) !== $tableRowCounts($backup)) {
        throw new RuntimeException(
            'Backup verification failed: table row counts do not match.'
        );
    }

    echo "Backup verified successfully: {$backupPath}" . PHP_EOL;
    echo 'SQLite integrity: ok' . PHP_EOL;
    echo 'Application table row counts match.' . PHP_EOL;
} catch (Throwable $exception) {
    fwrite(
        STDERR,
        'SQLite backup failed: ' . $exception->getMessage() . PHP_EOL
    );
    if ($backupPath !== null) {
        fwrite(STDERR, "Check the incomplete backup file: {$backupPath}" . PHP_EOL);
    }
    exit(1);
}
