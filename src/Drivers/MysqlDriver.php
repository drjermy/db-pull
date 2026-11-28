<?php

namespace DrJermy\DbPull\Drivers;

class MysqlDriver implements Driver
{
    public const DEFAULT_PORT = 3306;

    /** Whether the local mysqldump takes --set-gtid-purged; null until probed. */
    public static ?bool $gtidSupported = null;

    /**
     * Connection strings for MySQL are stored as JSON-encoded arrays
     * since MySQL CLI tools use separate flags rather than a URI.
     *
     * mysqldump can only skip a table whole, so $excludeData tables lose their
     * structure here too. Append structureCommand()'s output to put it back.
     *
     * @return array<int, string>
     */
    public function dumpCommand(string $connectionString, string $dumpFile, array $excludeData = []): array
    {
        $args = $this->parseConnectionArgs($connectionString);
        $database = $this->extractDatabase($connectionString);

        return array_merge(
            ['mysqldump'],
            $args,
            ['--single-transaction', '--routines', '--triggers', ...$this->gtidArgs(), '--result-file='.$dumpFile],
            array_map(fn (string $table) => "--ignore-table={$database}.{$table}", $excludeData),
        );
    }

    /**
     * @return array<int, string>
     */
    public function listTablesCommand(string $connectionString): array
    {
        return array_merge(['mysql'], $this->parseConnectionArgs($connectionString), ['-N', '-B', '-e', 'SHOW TABLES']);
    }

    /**
     * Print the structure of tables, without rows, to stdout. mysqldump aborts
     * if any named table is missing, so name only ones listTablesCommand() found.
     *
     * @param  array<int, string>  $tables
     * @return array<int, string>
     */
    public function structureCommand(string $connectionString, array $tables): array
    {
        return array_merge(
            ['mysqldump'],
            $this->parseConnectionArgs($connectionString),
            ['--single-transaction', '--no-data', '--triggers', ...$this->gtidArgs()],
            $tables,
        );
    }

    public function restoreCommand(string $connectionString, string $dumpFile): array
    {
        $args = $this->parseConnectionArgs($connectionString);

        return array_merge(
            ['mysql'],
            $args,
            ['-e', "source {$dumpFile}"],
        );
    }

    public function resetCommand(string $connectionString): array
    {
        $database = $this->extractDatabase($connectionString);

        return array_merge(
            ['mysql'],
            $this->parseConnectionArgs($connectionString, withDatabase: false),
            ['-e', "DROP DATABASE IF EXISTS `{$database}`; CREATE DATABASE `{$database}`;"],
        );
    }

    public function remoteConnectionString(string $server, string $username, string $database): string
    {
        return json_encode([
            '--host='.$server,
            '--port='.self::DEFAULT_PORT,
            '--user='.$username,
            $database,
        ]);
    }

    public function localConnectionString(string $database, string $username, ?int $port = null): string
    {
        return json_encode([
            '--host=127.0.0.1',
            '--port='.($port ?? self::DEFAULT_PORT),
            '--user='.$username,
            $database,
        ]);
    }

    /**
     * @return array<string, string>
     */
    public function environment(string $password): array
    {
        return $password === '' ? [] : ['MYSQL_PWD' => $password];
    }

    public function dumpExtension(): string
    {
        return '.sql';
    }

    /**
     * A GTID-enabled source writes SET @@GLOBAL.GTID_PURGED into the dump, which is
     * replica-provisioning state and fails to restore once the target's GTIDs overlap.
     * MariaDB's mysqldump rejects the flag, so probe the local binary once.
     *
     * @return array<int, string>
     */
    private function gtidArgs(): array
    {
        self::$gtidSupported ??= ! str_contains((string) shell_exec('mysqldump --version 2>&1'), 'MariaDB');

        return self::$gtidSupported ? ['--set-gtid-purged=OFF'] : [];
    }

    /**
     * @return array<int, string>
     */
    private function parseConnectionArgs(string $connectionString, bool $withDatabase = true): array
    {
        $args = json_decode($connectionString, true);

        if (! $withDatabase) {
            // Remove the last element (database name) which has no -- prefix
            return array_filter($args, fn (string $arg) => str_starts_with($arg, '--'));
        }

        return $args;
    }

    private function extractDatabase(string $connectionString): string
    {
        $args = json_decode($connectionString, true);

        // Database is the last arg without a -- prefix
        foreach (array_reverse($args) as $arg) {
            if (! str_starts_with($arg, '--')) {
                return $arg;
            }
        }

        return '';
    }
}
