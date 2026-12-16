<?php

namespace DrJermy\DbPull\Tests;

use DrJermy\DbPull\Drivers\Driver;
use DrJermy\DbPull\Drivers\MysqlDriver;
use DrJermy\DbPull\Drivers\PostgresDriver;
use Illuminate\Process\Factory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase as UnitTestCase;

class DriverTest extends UnitTestCase
{
    private const PASSWORD = 'hunter2';

    public static function drivers(): array
    {
        return [
            'mysql' => [new MysqlDriver],
            'pgsql' => [new PostgresDriver],
        ];
    }

    /**
     * The password must never reach a command line: argv is world-readable,
     * so anything here would sit in `ps` for the length of a dump.
     */
    #[DataProvider('drivers')]
    public function test_no_command_carries_the_password(Driver $driver): void
    {
        foreach ($this->commandsFor($driver) as $label => $command) {
            $argv = implode(' ', $command);

            $this->assertStringNotContainsString(self::PASSWORD, $argv, "{$label} leaks the password");
            $this->assertStringNotContainsString('password', $argv, "{$label} still passes a password flag");
        }
    }

    #[DataProvider('drivers')]
    public function test_the_password_travels_in_the_environment(Driver $driver): void
    {
        $env = $driver->environment(self::PASSWORD);

        $this->assertCount(1, $env);
        $this->assertContains(self::PASSWORD, $env);
        $this->assertContains(array_key_first($env), ['MYSQL_PWD', 'PGPASSWORD']);
    }

    #[DataProvider('drivers')]
    public function test_an_empty_password_sets_no_variable(Driver $driver): void
    {
        $this->assertSame([], $driver->environment(''));
    }

    #[DataProvider('drivers')]
    public function test_every_command_is_a_non_empty_argument_list(Driver $driver): void
    {
        foreach ($this->commandsFor($driver) as $label => $command) {
            $this->assertNotEmpty($command, "{$label} produced no command");
            $this->assertContainsOnlyString($command, "{$label} has non-string arguments");
        }
    }

    #[DataProvider('drivers')]
    public function test_the_local_port_is_honoured(Driver $driver): void
    {
        $onDefault = $driver->localConnectionString('myapp', 'root');
        $onCustom = $driver->localConnectionString('myapp', 'root', 5433);

        $this->assertStringContainsString('5433', $onCustom);
        $this->assertStringNotContainsString('5433', $onDefault);
    }

    #[DataProvider('drivers')]
    public function test_reset_targets_the_named_database(Driver $driver): void
    {
        $reset = implode(' ', $driver->resetCommand($driver->localConnectionString('myapp', 'root')));

        $this->assertStringContainsString('myapp', $reset);
    }

    public function test_postgres_keeps_the_structure_of_excluded_tables(): void
    {
        $driver = new PostgresDriver;
        $command = $driver->dumpCommand($driver->remoteConnectionString('host', 'user', 'main'), '/tmp/d', ['cache']);

        $this->assertContains('--exclude-table-data=cache', $command);
    }

    public function test_postgres_restores_without_settings_a_stock_server_rejects(): void
    {
        $sql = implode("\n", [
            'CREATE TABLE public.wines (id bigint NOT NULL, label_box json);',
            'ALTER TABLE ONLY public.wines ALTER COLUMN label_box SET (pg_attver=2015990224);',
            "COMMENT ON TABLE public.wines IS 'SET (pg_attver=1); stays in data';",
        ]);

        $filtered = (new Factory)->input($sql)->run(['sed', PostgresDriver::UNPORTABLE_SETTINGS_FILTER])->throw()->output();

        $this->assertStringContainsString('CREATE TABLE public.wines', $filtered);
        $this->assertStringNotContainsString('pg_attver=2015990224', $filtered);
        $this->assertStringContainsString("stays in data';", $filtered);
    }

    public function test_postgres_restore_fails_when_pg_restore_does(): void
    {
        $command = (new PostgresDriver)->restoreCommand('postgres://root@127.0.0.1/myapp', '/tmp/dump.dump');

        $this->assertSame(['sh', '-c'], array_slice($command, 0, 2));
        $this->assertStringStartsWith('set -o pipefail;', $command[2]);
        $this->assertContains('/tmp/dump.dump', $command);
        $this->assertStringNotContainsString('/tmp/dump.dump', $command[2]);
    }

    public function test_mysql_ignores_excluded_tables_by_their_qualified_name(): void
    {
        $driver = new MysqlDriver;
        $command = $driver->dumpCommand($driver->remoteConnectionString('host', 'user', 'main'), '/tmp/d', ['cache']);

        $this->assertContains('--ignore-table=main.cache', $command);
    }

    protected function tearDown(): void
    {
        MysqlDriver::$gtidSupported = null;
    }

    public function test_mysql_dumps_leave_out_gtid_state(): void
    {
        MysqlDriver::$gtidSupported = true;
        $driver = new MysqlDriver;
        $connection = $driver->remoteConnectionString('host', 'user', 'main');

        $this->assertContains('--set-gtid-purged=OFF', $driver->dumpCommand($connection, '/tmp/d'));
        $this->assertContains('--set-gtid-purged=OFF', $driver->structureCommand($connection, ['cache']));
    }

    public function test_mariadb_dumps_skip_the_gtid_flag(): void
    {
        MysqlDriver::$gtidSupported = false;
        $driver = new MysqlDriver;
        $connection = $driver->remoteConnectionString('host', 'user', 'main');

        $this->assertNotContains('--set-gtid-purged=OFF', $driver->dumpCommand($connection, '/tmp/d'));
        $this->assertNotContains('--set-gtid-purged=OFF', $driver->structureCommand($connection, ['cache']));
    }

    public function test_mysql_dumps_the_structure_of_excluded_tables_without_rows(): void
    {
        $driver = new MysqlDriver;
        $command = $driver->structureCommand($driver->remoteConnectionString('host', 'user', 'main'), ['cache']);

        $this->assertContains('--no-data', $command);
        $this->assertSame('cache', end($command));
    }

    /**
     * @return array<string, array<int, string>>
     */
    private function commandsFor(Driver $driver): array
    {
        $remote = $driver->remoteConnectionString('prod.example.com', 'laravel', 'main');
        $local = $driver->localConnectionString('myapp', 'root');
        $file = '/tmp/dump'.$driver->dumpExtension();

        return [
            'remote dump' => $driver->dumpCommand($remote, $file),
            'local dump' => $driver->dumpCommand($local, $file),
            'restore' => $driver->restoreCommand($local, $file),
            'reset' => $driver->resetCommand($local),
        ];
    }
}
