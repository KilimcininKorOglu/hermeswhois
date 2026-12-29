<?php

/**
 * Brings the database to the current schema: runs the files of migrations/ that it did not run before, in order.
 *
 * Usage: php migrate.php. It reads the DB_* settings, and the container runs it before Apache starts. After an
 * error it stops with exit code 1, and the next run continues with the statement that failed.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/config.php';

// A container can start before its database, so the first connection may take this long.
const MIGRATION_CONNECT_SECONDS = 60;
// A change of a table with millions of rows takes minutes.
const MIGRATION_STATEMENT_SECONDS = 3600;
// Errors of a statement that a stopped run completed but could not record: the table, column or key exists or is gone.
const MIGRATION_DONE_ERRORS = [1050, 1060, 1061, 1091];

function migration_connect(): mysqli
{
    $end = time() + MIGRATION_CONNECT_SECONDS;

    while (true) {
        try {
            return db_connect(MIGRATION_STATEMENT_SECONDS);
        } catch (mysqli_sql_exception $e) {
            if (time() >= $end) {
                throw $e;
            }

            sleep(2);
        }
    }
}

/**
 * Lets only one run work on this database. MySQL allows 64 characters in the name, and one server can hold many sites.
 */
function lock_migrations(mysqli $conn): void
{
    global $db_name;

    // PHP makes the hash, because MySQL 9 has no MD5() any more.
    $lock = 'migrate-' . md5($db_name);
    $seconds = MIGRATION_STATEMENT_SECONDS - 60;
    $stmt = $conn->prepare('SELECT GET_LOCK(?, ?)');
    $stmt->bind_param('si', $lock, $seconds);
    $stmt->execute();

    if ((int) $stmt->get_result()->fetch_row()[0] !== 1) {
        throw new RuntimeException('Another migration is still running');
    }
}

/**
 * Splits a file into its statements. A statement ends with a semicolon at the end of a line.
 */
function migration_statements(string $sql): array
{
    $sql = preg_replace('/^--.*$/m', '', $sql);

    return array_values(array_filter(array_map('trim', preg_split('/;[ \t]*$/m', $sql))));
}

/**
 * Tells if a database holds the table, or the column when $name is table.column.
 */
function schema_has(mysqli $conn, string $name): bool
{
    [$table, $column] = explode('.', $name) + [1 => ''];
    $stmt = $conn->prepare("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND (? = '' OR column_name = ?)");
    $stmt->execute([$table, $column, $column]);

    return $stmt->get_result()->fetch_row()[0] > 0;
}

/**
 * Records the changes that a database got by hand, before this script existed. The first line of a file names their proof.
 */
function adopt_existing_schema(mysqli $conn, array $files): void
{
    foreach ($files as $file) {
        if (preg_match('/^-- applied when exists: (\S+)/', file_get_contents($file), $match) && schema_has($conn, $match[1])) {
            save_migration($conn, basename($file), 'done', 0);
            echo basename($file), ": already in the database\n";
        }
    }
}

function save_migration(mysqli $conn, string $name, string $state, int $statements): void
{
    $conn->prepare('REPLACE INTO schema_migrations (name, state, statements) VALUES (?, ?, ?)')->execute([$name, $state, $statements]);
}

/**
 * Runs the statements of one file from $start on. $interrupted means that a stopped run may have completed the first one.
 */
function run_migration(mysqli $conn, string $file, int $start, bool $interrupted): void
{
    $name = basename($file);
    save_migration($conn, $name, 'running', $start);

    foreach (array_slice(migration_statements(file_get_contents($file)), $start) as $index => $statement) {
        try {
            $conn->query($statement);
        } catch (mysqli_sql_exception $e) {
            if ($index > 0 || !$interrupted || !in_array($e->getCode(), MIGRATION_DONE_ERRORS, true)) {
                save_migration($conn, $name, 'failed', $start + $index);
                throw $e;
            }
        }

        save_migration($conn, $name, 'running', $start + $index + 1);
    }

    save_migration($conn, $name, 'done', 0);
    echo $name, ": done\n";
}

function migrate(): void
{
    $conn = migration_connect();
    lock_migrations($conn);
    $conn->query("CREATE TABLE IF NOT EXISTS schema_migrations (name varchar(100) NOT NULL PRIMARY KEY, state varchar(10) NOT NULL, statements int NOT NULL, updated_at datetime NOT NULL DEFAULT current_timestamp()) ENGINE=InnoDB DEFAULT CHARSET=ascii");

    $files = glob(__DIR__ . '/migrations/*.sql');

    if ($files === [] || $files === false) {
        throw new RuntimeException('The folder migrations is missing');
    }

    if ($conn->query('SELECT COUNT(*) FROM schema_migrations')->fetch_row()[0] == 0) {
        $conn->begin_transaction();
        adopt_existing_schema($conn, $files);
        $conn->commit();
    }

    $known = array_column($conn->query('SELECT name, state, statements FROM schema_migrations')->fetch_all(MYSQLI_ASSOC), null, 'name');

    foreach ($files as $file) {
        $record = $known[basename($file)] ?? ['state' => 'new', 'statements' => 0];

        if ($record['state'] !== 'done') {
            run_migration($conn, $file, (int) $record['statements'], $record['state'] === 'running');
        }
    }
}

try {
    migrate();
    echo "The database schema is current.\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Migration failed: ' . $e->getMessage() . "\n");
    exit(1);
}
