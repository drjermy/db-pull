<?php

namespace DrJermy\DbPull\Drivers;

class PostgresDriver implements Driver
{
    public const DEFAULT_PORT = 5432;

    public function dumpCommand(string $connectionString, string $dumpFile, array $excludeData = []): array
    {
        return [
            'pg_dump',
            '--no-owner',
            '--no-acl',
            '-Fc',
            ...array_map(fn (string $table) => '--exclude-table-data='.$table, $excludeData),
            $connectionString,
            '-f',
            $dumpFile,
        ];
    }

    /**
     * Column settings that only some managed Postgres builds recognise. Their
     * dumps write them as `ALTER TABLE ... SET (pg_attver=...)` inside the
     * CREATE TABLE entry, so a stock server rejects that table whole.
     */
    public const UNPORTABLE_SETTINGS_FILTER = '/ SET (pg_attver=[0-9]*);$/d';

    /**
     * pg_restore can't skip a column setting, so the dump goes through SQL:
     * pg_restore prints it, sed drops the unportable settings, psql runs it.
     * The dump file and connection reach the script as arguments, never
     * spliced into it, and pipefail keeps a failed pg_restore from passing.
     */
    public function restoreCommand(string $connectionString, string $dumpFile): array
    {
        return [
            'sh',
            '-c',
            'set -o pipefail; pg_restore --no-owner --no-acl -f - "$1" | sed "$2" | psql -X -q -v ON_ERROR_STOP=1 "$3"',
            'sh',
            $dumpFile,
            self::UNPORTABLE_SETTINGS_FILTER,
            $connectionString,
        ];
    }

    public function resetCommand(string $connectionString): array
    {
        return [
            'psql',
            $connectionString,
            '-c',
            'DROP SCHEMA public CASCADE; CREATE SCHEMA public;',
        ];
    }

    public function remoteConnectionString(string $server, string $username, string $database): string
    {
        return "postgres://{$username}@{$server}/{$database}";
    }

    public function localConnectionString(string $database, string $username, ?int $port = null): string
    {
        $port ??= self::DEFAULT_PORT;

        return "postgres://{$username}@127.0.0.1:{$port}/{$database}";
    }

    /**
     * @return array<string, string>
     */
    public function environment(string $password): array
    {
        return $password === '' ? [] : ['PGPASSWORD' => $password];
    }

    public function dumpExtension(): string
    {
        return '.dump';
    }
}
