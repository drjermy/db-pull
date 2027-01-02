<?php

namespace DrJermy\DbPull\Tests;

use DrJermy\DbPull\Commands\PullDatabase;
use DrJermy\DbPull\Drivers\MysqlDriver;
use Illuminate\Console\OutputStyle;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Laravel\Prompts\Key;
use Laravel\Prompts\Prompt;
use ReflectionClass;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

class PullDatabaseTest extends TestCase
{
    private string $dumpPath;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        // db:pull refuses to run anywhere but local.
        $app['env'] = 'local';

        $this->dumpPath = sys_get_temp_dir().'/db-pull-test-'.uniqid();

        $app['config']->set('db-pull.driver', 'mysql');
        $app['config']->set('db-pull.dump_path', $this->dumpPath);
        $app['config']->set('db-pull.cloud.server', 'prod.example.com');
        $app['config']->set('db-pull.cloud.password', 'secret');
        $app['config']->set('db-pull.cloud.database', 'main');
    }

    protected function tearDown(): void
    {
        if (is_dir($this->dumpPath)) {
            array_map('unlink', glob($this->dumpPath.'/*') ?: []);
            rmdir($this->dumpPath);
        }

        parent::tearDown();
    }

    /**
     * The whole point of --dump-only: the local database must be left alone,
     * so the dump must be the only thing that runs.
     */
    public function test_dump_only_runs_the_dump_and_nothing_else(): void
    {
        Process::fake();

        $this->artisan('db:pull', ['--dump-only' => true])->assertSuccessful();

        Process::assertRanTimes(fn (PendingProcess $process) => $this->binary($process) === 'mysqldump', 1);
        Process::assertNotRan(fn (PendingProcess $process) => $this->binary($process) === 'mysql');
    }

    public function test_dump_only_keeps_the_file_and_says_where_it_is(): void
    {
        Process::fake();

        $this->artisan('db:pull', ['--dump-only' => true])
            ->expectsOutputToContain('Dump saved to:')
            ->expectsOutputToContain('unsanitized production data')
            ->assertSuccessful();
    }

    public function test_dump_only_reports_a_failed_dump_instead_of_claiming_success(): void
    {
        Process::fake(['*' => Process::result(errorOutput: 'could not connect', exitCode: 1)]);

        $this->artisan('db:pull', ['--dump-only' => true])->assertFailed();
    }

    public function test_excluded_mysql_tables_keep_their_structure_and_missing_ones_are_skipped(): void
    {
        config()->set('db-pull.exclude_data', ['cache', 'telescope_entries']);
        Process::fake([
            '*SHOW TABLES*' => Process::result("cache\nusers\n"),
            '*--no-data*' => Process::result('CREATE TABLE `cache`'),
            '*' => Process::result(),
        ]);

        $this->artisan('db:pull', ['--dump-only' => true])->assertSuccessful();

        Process::assertRan(fn (PendingProcess $process) => in_array('--ignore-table=main.telescope_entries', (array) $process->command, true));
        Process::assertRan(function (PendingProcess $process) {
            $command = (array) $process->command;

            return in_array('--no-data', $command, true)
                && in_array('cache', $command, true)
                && ! in_array('telescope_entries', $command, true);
        });
        $this->assertStringContainsString('CREATE TABLE `cache`', file_get_contents(glob($this->dumpPath.'/*.sql')[0]));
    }

    public function test_a_failed_structure_dump_leaves_no_dump_file_behind(): void
    {
        config()->set('db-pull.exclude_data', ['cache']);
        Process::fake([
            '*SHOW TABLES*' => Process::result('cache'),
            '*--no-data*' => Process::result(errorOutput: 'gone away', exitCode: 1),
            '*' => Process::result(),
        ]);
        $this->artisan('db:pull', ['--dump-only' => true])->assertFailed();

        $this->assertSame([], glob($this->dumpPath.'/*'));
    }

    public function test_it_refuses_to_run_outside_local(): void
    {
        Process::fake();
        $this->app['env'] = 'production';

        $this->artisan('db:pull', ['--dump-only' => true])->assertFailed();

        Process::assertNothingRan();
    }

    public function test_it_stops_when_the_production_credentials_are_missing(): void
    {
        Process::fake();
        config()->set('db-pull.cloud.password', null);

        $this->artisan('db:pull', ['--dump-only' => true])->assertFailed();

        Process::assertNothingRan();
    }

    /**
     * The prompt lives behind db:pull's wizard, which artisan tests can't drive:
     * the command only runs when the app env is "local", and that same env
     * switch turns off the prompt fallback expectsConfirmation() relies on.
     * So drive the helper itself with faked key presses.
     */
    public function test_it_deletes_every_dump_but_the_one_being_kept(): void
    {
        [$keep, $old] = $this->makeDumps();

        $this->offerToDeleteOlderDumps($keep, ['y', Key::ENTER]);

        $this->assertFileExists($keep);
        $this->assertFileDoesNotExist($old);
    }

    public function test_it_keeps_the_older_dumps_when_declined(): void
    {
        [$keep, $old] = $this->makeDumps();

        $this->offerToDeleteOlderDumps($keep, [Key::ENTER]);

        $this->assertFileExists($keep);
        $this->assertFileExists($old);
    }

    /**
     * Run as a script or a scheduler would: nothing may wait for an answer.
     */
    public function test_an_unattended_pull_keeps_its_dump_and_deletes_only_its_own_expired_ones(): void
    {
        Process::fake();
        config()->set('db-pull.sanitize.enabled', false);
        mkdir($this->dumpPath, 0755, true);

        $age = function (string $name, int $days): string {
            touch($path = $this->dumpPath.'/'.$name, now()->subDays($days)->getTimestamp());

            return $path;
        };
        $expired = $age('dump-2020-01-01-000000.sql', 31);
        $recent = $age('dump-2020-01-02-000000.sql', 29);
        $byHand = $age('local-before-125-2020-01-01-000000.sql', 31);

        $this->artisan('db:pull', ['--force' => true, '--keep-dump' => true, '--no-interaction' => true])
            ->expectsOutputToContain('Deleted 1 dump file(s) more than 30 days old.')
            ->assertSuccessful();

        $this->assertFileDoesNotExist($expired);
        $this->assertFileExists($recent);
        $this->assertFileExists($byHand);
    }

    public function test_every_dump_is_kept_without_a_number_of_days(): void
    {
        Process::fake();
        config()->set('db-pull.keep_days', null);
        mkdir($this->dumpPath, 0755, true);
        touch($old = $this->dumpPath.'/dump-2020-01-01-000000.sql', now()->subYear()->getTimestamp());

        $this->artisan('db:pull', ['--dump-only' => true])->assertSuccessful();

        $this->assertFileExists($old);
    }

    public function test_a_pull_sanitizes_by_default(): void
    {
        $this->assertSame('user1@example.com', $this->emailAfter('pullFromProduction', ['y', Key::ENTER, Key::ENTER, 'n', Key::ENTER]));
    }

    public function test_a_pull_leaves_the_data_alone_when_sanitizing_is_declined(): void
    {
        $this->assertSame('real@person.test', $this->emailAfter('pullFromProduction', ['y', Key::ENTER, 'n', Key::ENTER, 'n', Key::ENTER]));
    }

    public function test_restoring_a_dump_asks_too(): void
    {
        $this->makeDumps();

        $this->assertSame('real@person.test', $this->emailAfter('restoreFromDump', [Key::ENTER, 'y', Key::ENTER, 'n', Key::ENTER, 'n', Key::ENTER]));
    }

    public function test_force_sanitizes_without_asking(): void
    {
        $this->assertSame('user1@example.com', $this->emailAfter('pullFromProduction', ['n', Key::ENTER], ['--force' => true]));
    }

    public function test_nothing_is_asked_when_sanitizing_is_switched_off(): void
    {
        config()->set('db-pull.sanitize.enabled', false);

        $this->assertSame('real@person.test', $this->emailAfter('pullFromProduction', ['y', Key::ENTER, 'n', Key::ENTER]));
        Prompt::assertStrippedOutputDoesntContain('Sanitize the data?');
    }

    /**
     * @param  array<int, string>  $keys
     * @param  array<string, bool>  $options
     */
    private function emailAfter(string $method, array $keys, array $options = []): string
    {
        Process::fake();
        config()->set('db-pull.sanitize.columns', ['email' => 'fake_email']);
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('email');
        });
        DB::table('users')->insert(['email' => 'real@person.test']);

        Prompt::fake($keys);

        $command = new PullDatabase;
        $command->setLaravel($this->app);
        $input = new ArrayInput(['--keep-dump' => true, ...$options], $command->getDefinition());
        $command->setInput($input);
        $command->setOutput(new OutputStyle($input, new BufferedOutput));

        $reflection = new ReflectionClass($command);
        $reflection->getProperty('driver')->setValue($command, new MysqlDriver);
        $this->assertSame(0, $reflection->getMethod($method)->invoke($command));

        return DB::table('users')->value('email');
    }

    /**
     * @return array{string, string}
     */
    private function makeDumps(): array
    {
        mkdir($this->dumpPath, 0755, true);

        $keep = $this->dumpPath.'/dump-2026-01-02-030405.sql';
        $old = $this->dumpPath.'/dump-2020-01-01-000000.sql';
        touch($keep);
        touch($old);

        return [$keep, $old];
    }

    /**
     * @param  array<int, string>  $keys
     */
    private function offerToDeleteOlderDumps(string $keep, array $keys): void
    {
        Prompt::fake($keys);

        $command = new PullDatabase;
        $reflection = new ReflectionClass($command);
        $reflection->getProperty('driver')->setValue($command, new MysqlDriver);
        $reflection->getMethod('offerToDeleteOlderDumps')->invoke($command, $keep);
    }

    private function binary(PendingProcess $process): string
    {
        return ((array) $process->command)[0] ?? '';
    }
}
