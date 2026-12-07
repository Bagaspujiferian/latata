<?php

namespace App\Services\Backup;

use App\Contracts\DatabaseDumperInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDO;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

class MySqlDatabaseDumper implements DatabaseDumperInterface
{
    public function dump(): string
    {
        $connectionName = (string) config('database.default', 'mysql');
        /** @var array<string, mixed> $connectionConfig */
        $connectionConfig = (array) config("database.connections.{$connectionName}", []);
        $driver = strtolower((string) ($connectionConfig['driver'] ?? ''));

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $binaryDump = $this->tryMysqldumpBinary($connectionConfig);
            if ($binaryDump !== null) {
                return $binaryDump;
            }
        }

        return $this->dumpViaPdo($connectionName, $driver);
    }

    /**
     * Attempt native mysqldump execution with MYSQL_PWD injected via process environment (never CLI args).
     *
     * @param  array<string, mixed>  $connectionConfig
     */
    private function tryMysqldumpBinary(array $connectionConfig): ?string
    {
        $binary = trim((string) config('nexatrade.backup.mysqldump_binary', 'mysqldump'));
        $database = trim((string) ($connectionConfig['database'] ?? ''));

        if ($binary === '' || $database === '') {
            return null;
        }

        $host = trim((string) ($connectionConfig['host'] ?? '127.0.0.1'));
        $port = trim((string) ($connectionConfig['port'] ?? '3306'));
        $username = trim((string) ($connectionConfig['username'] ?? 'root'));
        $password = (string) ($connectionConfig['password'] ?? '');

        $command = [
            $binary,
            '--single-transaction',
            '--quick',
            '--routines',
            '--triggers',
            '--skip-lock-tables',
            "--host={$host}",
            "--port={$port}",
            "--user={$username}",
            $database,
        ];

        $env = $password !== '' ? ['MYSQL_PWD' => $password] : [];

        try {
            $process = new Process($command, null, $env);
            $process->setTimeout(120);
            $process->run();

            if ($process->isSuccessful()) {
                $output = $process->getOutput();
                if (trim($output) !== '') {
                    return $output;
                }
            }

            Log::info('[NexaTrade][Backup][MySqlDumper] Falling back to portable PDO snapshot because mysqldump did not succeed.', [
                'binary' => $binary,
                'exit_code' => $process->getExitCode(),
            ]);
        } catch (Throwable $e) {
            Log::info('[NexaTrade][Backup][MySqlDumper] Falling back to portable PDO snapshot after process exception.', [
                'binary' => $binary,
                'error' => $e->getMessage(),
            ]);
        }

        return null;
    }

    /**
     * Portable pure-PHP PDO snapshot exporting DDL (SHOW CREATE TABLE) and DML (INSERT INTO) across Windows, Docker, and CI.
     */
    private function dumpViaPdo(string $connectionName, string $driver): string
    {
        $connection = DB::connection($connectionName);
        $pdo = $connection->getPdo();
        $databaseName = (string) ($connection->getDatabaseName() ?: $connectionName);
        $isMySql = in_array($driver, ['mysql', 'mariadb'], true);

        $lines = [
            '-- NexaTrade Enterprise Engine Portable PDO SQL Snapshot',
            "-- Connection: {$connectionName} ({$driver}) | Database: {$databaseName}",
            '-- Generated At: '.now()->toIso8601String(),
            '',
        ];

        if ($isMySql) {
            $lines[] = 'SET NAMES utf8mb4;';
            $lines[] = 'SET FOREIGN_KEY_CHECKS=0;';
            $lines[] = '';
        }

        $tables = $this->listTables($pdo, $isMySql);

        foreach ($tables as $table) {
            $escapedTable = str_replace('`', '``', $table);
            $createSql = $this->fetchCreateTableSql($pdo, $table, $isMySql);

            $lines[] = "-- Table structure for `{$escapedTable}`";
            $lines[] = "DROP TABLE IF EXISTS `{$escapedTable}`;";
            if ($createSql !== '') {
                $lines[] = rtrim($createSql, ';').';';
            }
            $lines[] = '';

            $stmt = $pdo->query("SELECT * FROM `{$escapedTable}`");
            if ($stmt === false) {
                throw new RuntimeException("Gagal membaca data tabel `{$table}` saat backup PDO.");
            }

            $batch = [];
            $columnsSql = '';

            while (is_array($row = $stmt->fetch(PDO::FETCH_ASSOC))) {
                if ($columnsSql === '') {
                    $colNames = array_map(
                        static fn (string $col): string => '`'.str_replace('`', '``', $col).'`',
                        array_keys($row),
                    );
                    $columnsSql = implode(', ', $colNames);
                }

                $formattedValues = [];
                foreach ($row as $value) {
                    $formattedValues[] = $this->formatSqlValue($pdo, $value);
                }

                $batch[] = '('.implode(', ', $formattedValues).')';

                if (count($batch) >= 100) {
                    $lines[] = "INSERT INTO `{$escapedTable}` ({$columnsSql}) VALUES\n".implode(",\n", $batch).';';
                    $batch = [];
                }
            }

            if ($batch !== []) {
                $lines[] = "INSERT INTO `{$escapedTable}` ({$columnsSql}) VALUES\n".implode(",\n", $batch).';';
            }

            $lines[] = '';
        }

        if ($isMySql) {
            $lines[] = 'SET FOREIGN_KEY_CHECKS=1;';
            $lines[] = '';
        }

        return implode("\n", $lines);
    }

    /**
     * @return list<string>
     */
    private function listTables(PDO $pdo, bool $isMySql): array
    {
        $query = $isMySql
            ? "SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'"
            : "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name";

        $stmt = $pdo->query($query);
        if ($stmt === false) {
            throw new RuntimeException('Gagal mengambil daftar tabel database untuk backup.');
        }

        $tables = [];
        while (is_array($row = $stmt->fetch(PDO::FETCH_NUM))) {
            $tableName = trim((string) ($row[0] ?? ''));
            if ($tableName !== '') {
                $tables[] = $tableName;
            }
        }

        sort($tables);

        return $tables;
    }

    private function fetchCreateTableSql(PDO $pdo, string $table, bool $isMySql): string
    {
        if ($isMySql) {
            $escaped = str_replace('`', '``', $table);
            $stmt = $pdo->query("SHOW CREATE TABLE `{$escaped}`");
            if ($stmt === false) {
                return '';
            }
            $row = $stmt->fetch(PDO::FETCH_NUM);

            return is_array($row) ? (string) ($row[1] ?? '') : '';
        }

        $stmt = $pdo->prepare("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = :name");
        $stmt->execute([':name' => $table]);
        $row = $stmt->fetch(PDO::FETCH_NUM);

        return is_array($row) ? (string) ($row[0] ?? '') : '';
    }

    private function formatSqlValue(PDO $pdo, mixed $value): string
    {
        if ($value === null) {
            return 'NULL';
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        $quoted = $pdo->quote((string) $value);

        return $quoted !== false ? $quoted : "'".addslashes((string) $value)."'";
    }
}
