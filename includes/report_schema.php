<?php

function ensureUserReportsGuestSchema(PDO $pdo): void
{
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
        throw new RuntimeException('Guest report schema migration currently supports SQLite only.');
    }

    $tableInfo = $pdo->query('PRAGMA table_info(user_reports)')->fetchAll(PDO::FETCH_ASSOC);
    if ($tableInfo === []) {
        throw new RuntimeException('The user_reports table does not exist.');
    }

    $columns = [];
    foreach ($tableInfo as $column) {
        $columns[$column['name']] = $column;
    }

    if (!isset($columns['user_id'])) {
        throw new RuntimeException('The user_reports table does not have a user_id column.');
    }

    $hasReporterEmail = isset($columns['reporter_email']);
    $userIdIsRequired = !empty($columns['user_id']['notnull']);
    if ($hasReporterEmail && !$userIdIsRequired) {
        return;
    }

    $objects = $pdo->query(
        "SELECT sql FROM sqlite_master
         WHERE tbl_name = 'user_reports'
           AND type IN ('index', 'trigger')
           AND sql IS NOT NULL"
    )->fetchAll(PDO::FETCH_COLUMN);

    $pdo->beginTransaction();
    try {
        if ($userIdIsRequired) {
            $reporterEmailExpression = $hasReporterEmail ? 'reporter_email' : 'NULL';
            $pdo->exec("
                CREATE TABLE user_reports_guest_compat (
                    report_id INTEGER PRIMARY KEY AUTOINCREMENT,
                    user_id INTEGER NULL,
                    report_type TEXT NOT NULL,
                    subject TEXT NOT NULL,
                    description TEXT NOT NULL,
                    priority TEXT NOT NULL DEFAULT 'normal',
                    status TEXT NOT NULL DEFAULT 'Pending',
                    admin_notes TEXT,
                    reviewed_by INTEGER,
                    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    reporter_email TEXT NULL
                )
            ");
            $pdo->exec("
                INSERT INTO user_reports_guest_compat (
                    report_id, user_id, report_type, subject, description,
                    priority, status, admin_notes, reviewed_by, created_at,
                    updated_at, reporter_email
                )
                SELECT
                    report_id, user_id, report_type, subject, description,
                    priority, status, admin_notes, reviewed_by, created_at,
                    updated_at, {$reporterEmailExpression}
                FROM user_reports
            ");
            $pdo->exec('DROP TABLE user_reports');
            $pdo->exec('ALTER TABLE user_reports_guest_compat RENAME TO user_reports');
        } elseif (!$hasReporterEmail) {
            $pdo->exec('ALTER TABLE user_reports ADD COLUMN reporter_email TEXT NULL');
        }

        foreach ($objects as $sql) {
            $pdo->exec($sql);
        }

        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}
