<?php

declare(strict_types=1);

function quoteIdentifier(string $identifier): string
{
    return '"' . str_replace('"', '""', $identifier) . '"';
}

function mysqlIdentifier(string $identifier): string
{
    return '`' . str_replace('`', '``', $identifier) . '`';
}

function sqliteType(string $mysqlType): string
{
    $type = strtolower($mysqlType);

    if (str_contains($type, 'bigint')
        || str_contains($type, 'int')
        || str_contains($type, 'tinyint')
        || str_contains($type, 'smallint')
        || str_contains($type, 'mediumint')
    ) {
        return 'INTEGER';
    }

    if (str_contains($type, 'decimal')
        || str_contains($type, 'float')
        || str_contains($type, 'double')
    ) {
        return 'REAL';
    }

    if (str_contains($type, 'blob')
        || str_contains($type, 'binary')
    ) {
        return 'BLOB';
    }

    return 'TEXT';
}

function sqliteDefault(mixed $default): string
{
    if ($default === null) {
        return '';
    }

    $value = (string)$default;
    if (preg_match('/current_timestamp/i', $value) === 1) {
        return ' DEFAULT CURRENT_TIMESTAMP';
    }

    return ' DEFAULT ' . (new PDO('sqlite::memory:'))->quote($value);
}

function createSqliteTable(
    PDO $sqlite,
    string $table,
    array $columns,
    array $foreignKeys
): void {
    $definitions = [];
    $primaryColumns = [];
    $autoIncrementColumn = null;

    foreach ($columns as $column) {
        $name = (string)$column['Field'];
        $definition = quoteIdentifier($name) . ' ' . sqliteType((string)$column['Type']);
        $isPrimary = (string)$column['Key'] === 'PRI';
        $isAutoIncrement = stripos((string)$column['Extra'], 'auto_increment') !== false;

        if ($isPrimary && $isAutoIncrement) {
            $definition .= ' PRIMARY KEY AUTOINCREMENT';
            $autoIncrementColumn = $name;
        } else {
            if ((string)$column['Null'] === 'NO') {
                $definition .= ' NOT NULL';
            }
            $definition .= sqliteDefault($column['Default']);
        }

        $definitions[] = $definition;
        if ($isPrimary) {
            $primaryColumns[] = $name;
        }
    }

    if ($autoIncrementColumn === null && $primaryColumns !== []) {
        $definitions[] = 'PRIMARY KEY (' . implode(
            ', ',
            array_map(static fn(string $name): string => quoteIdentifier($name), $primaryColumns)
        ) . ')';
    }

    foreach ($foreignKeys as $foreignKey) {
        $definitions[] = sprintf(
            'FOREIGN KEY (%s) REFERENCES %s (%s) ON DELETE %s ON UPDATE %s',
            implode(', ', array_map(
                static fn(string $name): string => quoteIdentifier($name),
                $foreignKey['columns']
            )),
            quoteIdentifier($foreignKey['referenced_table']),
            implode(', ', array_map(
                static fn(string $name): string => quoteIdentifier($name),
                $foreignKey['referenced_columns']
            )),
            $foreignKey['delete_rule'],
            $foreignKey['update_rule']
        );
    }

    $sqlite->exec(
        'CREATE TABLE ' . quoteIdentifier($table) . ' (' . implode(', ', $definitions) . ')'
    );
}

function createIndexStatements(PDO $mysql, string $table): array
{
    $statement = $mysql->query('SHOW INDEX FROM ' . mysqlIdentifier($table));
    $indexes = [];

    foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $index) {
        $keyName = (string)$index['Key_name'];
        if ($keyName === 'PRIMARY') {
            continue;
        }

        $indexes[$keyName][] = [
            'column' => (string)$index['Column_name'],
            'sequence' => (int)$index['Seq_in_index'],
            'unique' => (int)$index['Non_unique'] === 0,
        ];
    }

    $statements = [];
    foreach ($indexes as $keyName => $parts) {
        usort($parts, static fn(array $a, array $b): int => $a['sequence'] <=> $b['sequence']);
        $unique = $parts[0]['unique'] ? 'UNIQUE ' : '';
        $indexName = 'idx_' . $table . '_' . $keyName;
        $columns = implode(
            ', ',
            array_map(
                static fn(array $part): string => quoteIdentifier($part['column']),
                $parts
            )
        );
        $statements[] = sprintf(
            'CREATE %sINDEX %s ON %s (%s)',
            $unique,
            quoteIdentifier($indexName),
            quoteIdentifier($table),
            $columns
        );
    }

    return $statements;
}

function createForeignKeyDefinitions(PDO $mysql, string $table): array
{
    $statement = $mysql->prepare(
        'SELECT
            kcu.CONSTRAINT_NAME,
            kcu.COLUMN_NAME,
            kcu.REFERENCED_TABLE_NAME,
            kcu.REFERENCED_COLUMN_NAME,
            kcu.ORDINAL_POSITION,
            rc.DELETE_RULE,
            rc.UPDATE_RULE
         FROM information_schema.KEY_COLUMN_USAGE kcu
         INNER JOIN information_schema.REFERENTIAL_CONSTRAINTS rc
            ON rc.CONSTRAINT_SCHEMA = kcu.CONSTRAINT_SCHEMA
           AND rc.CONSTRAINT_NAME = kcu.CONSTRAINT_NAME
         WHERE kcu.TABLE_SCHEMA = DATABASE()
           AND kcu.TABLE_NAME = :table
           AND kcu.REFERENCED_TABLE_NAME IS NOT NULL
         ORDER BY kcu.CONSTRAINT_NAME, kcu.ORDINAL_POSITION'
    );
    $statement->execute([':table' => $table]);

    $constraints = [];
    foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $name = (string)$row['CONSTRAINT_NAME'];
        $constraints[$name]['columns'][] = (string)$row['COLUMN_NAME'];
        $constraints[$name]['referenced_table'] = (string)$row['REFERENCED_TABLE_NAME'];
        $constraints[$name]['referenced_columns'][] = (string)$row['REFERENCED_COLUMN_NAME'];
        $constraints[$name]['delete_rule'] = (string)$row['DELETE_RULE'];
        $constraints[$name]['update_rule'] = (string)$row['UPDATE_RULE'];
    }

    return array_values($constraints);
}

function copyTable(PDO $mysql, PDO $sqlite, string $table): int
{
    $source = $mysql->query('SELECT * FROM ' . mysqlIdentifier($table));
    $rowCount = 0;

    foreach ($source as $row) {
        if ($rowCount === 0) {
            $columns = array_keys($row);
            $placeholders = [];
            foreach ($columns as $index => $column) {
                $placeholders[] = ':p' . $index;
            }

            $insertSql = sprintf(
                'INSERT INTO %s (%s) VALUES (%s)',
                quoteIdentifier($table),
                implode(', ', array_map(
                    static fn(string $column): string => quoteIdentifier($column),
                    $columns
                )),
                implode(', ', $placeholders)
            );
            $insert = $sqlite->prepare($insertSql);
        }

        $values = [];
        foreach (array_values($row) as $index => $value) {
            $values[':p' . $index] = $value;
        }
        $insert->execute($values);
        $rowCount++;
    }

    return $rowCount;
}

function createSourceTables(PDO $sqlite): void
{
    $sqlite->exec(
        'CREATE TABLE "college_source_documents" (
            "id" INTEGER PRIMARY KEY AUTOINCREMENT,
            "source_key" TEXT NOT NULL UNIQUE,
            "category" TEXT NOT NULL,
            "source_url" TEXT NOT NULL,
            "page_title" TEXT NOT NULL DEFAULT \'\',
            "source_type" TEXT NOT NULL,
            "status" TEXT NOT NULL DEFAULT \'UNAVAILABLE\',
            "retrieved_at" TEXT DEFAULT NULL,
            "last_modified" TEXT DEFAULT NULL,
            "error_code" TEXT DEFAULT NULL
        )'
    );
    $sqlite->exec(
        'CREATE INDEX "idx_college_source_category_status"
         ON "college_source_documents" ("category", "status", "retrieved_at")'
    );
    $sqlite->exec(
        'CREATE TABLE "college_source_chunks" (
            "id" INTEGER PRIMARY KEY AUTOINCREMENT,
            "document_id" INTEGER NOT NULL,
            "chunk_number" INTEGER NOT NULL,
            "chunk_text" TEXT NOT NULL,
            UNIQUE ("document_id", "chunk_number"),
            FOREIGN KEY ("document_id")
                REFERENCES "college_source_documents" ("id")
                ON DELETE CASCADE
        )'
    );
    $sqlite->exec(
        'CREATE INDEX "idx_college_source_chunk_document"
         ON "college_source_chunks" ("document_id")'
    );
}

$sqlitePath = __DIR__ . '/../database/aitamslack.sqlite';
$temporaryPath = $sqlitePath . '.tmp';

try {
    if (file_exists($temporaryPath)) {
        unlink($temporaryPath);
    }

    $mysql = new PDO(
        'mysql:host=127.0.0.1;dbname=aitamslack;charset=utf8mb4',
        'root',
        '',
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );
    $sqlite = new PDO('sqlite:' . $temporaryPath, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $sqlite->exec('PRAGMA foreign_keys = OFF');
    $sqlite->exec('PRAGMA journal_mode = DELETE');

    $tables = $mysql->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    $indexStatements = [];
    $rowCounts = [];

    foreach ($tables as $table) {
        $columns = $mysql->query('SHOW COLUMNS FROM ' . mysqlIdentifier($table))
            ->fetchAll(PDO::FETCH_ASSOC);
        $foreignKeys = createForeignKeyDefinitions($mysql, (string)$table);
        createSqliteTable($sqlite, (string)$table, $columns, $foreignKeys);
        $indexStatements = array_merge(
            $indexStatements,
            createIndexStatements($mysql, (string)$table)
        );
    }

    foreach ($tables as $table) {
        $rowCounts[(string)$table] = copyTable($mysql, $sqlite, (string)$table);
    }

    if (!in_array('college_source_documents', $tables, true)) {
        createSourceTables($sqlite);
    }

    foreach ($indexStatements as $indexStatement) {
        $sqlite->exec($indexStatement);
    }

    $sqlite->exec('PRAGMA foreign_keys = ON');
    $foreignKeyErrors = $sqlite->query('PRAGMA foreign_key_check')->fetchAll();
    if ($foreignKeyErrors !== []) {
        throw new RuntimeException('SQLite foreign-key validation failed.');
    }

    $integrity = $sqlite->query('PRAGMA integrity_check')->fetchColumn();
    if ($integrity !== 'ok') {
        throw new RuntimeException('SQLite integrity check failed: ' . $integrity);
    }

    $sqlite = null;
    if (file_exists($sqlitePath)) {
        unlink($sqlitePath);
    }
    rename($temporaryPath, $sqlitePath);

    echo 'Created SQLite database: ' . $sqlitePath . PHP_EOL;
    foreach ($rowCounts as $table => $count) {
        echo sprintf("  %s: %d rows\n", $table, $count);
    }
} catch (Throwable $exception) {
    if (file_exists($temporaryPath)) {
        unlink($temporaryPath);
    }
    fwrite(STDERR, 'SQLite database creation failed: ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}
