<?php

namespace Tests\Feature;

use App\Console\Commands\MigrationPreflightCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\TestCase;

class MigrationPreflightCommandTest extends TestCase
{
    use RefreshDatabase;

    private function runPreflight(): array
    {
        $this->withoutMockingConsoleOutput();

        $command = $this->app->make(MigrationPreflightCommand::class);
        $command->setLaravel($this->app);
        $tester = new CommandTester($command);
        $exitCode = $tester->execute([]);

        return [$exitCode, $tester->getDisplay(true)];
    }

    private function markPending(string $migration): void
    {
        DB::table('migrations')->where('migration', $migration)->delete();
    }

    private function expectedMigrationCount(): int
    {
        return count(glob(database_path('migrations/*.php')) ?: []);
    }

    private function databaseSnapshot(): array
    {
        $schema = DB::select("SELECT type, name, tbl_name, sql FROM sqlite_master WHERE name NOT LIKE 'sqlite_%' ORDER BY type, name");
        $tables = DB::select("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name");
        $rows = [];

        foreach ($tables as $table) {
            $rows[$table->name] = array_map(
                fn ($row) => (array) $row,
                DB::table($table->name)->get()->all()
            );
        }

        return [
            'schema' => array_map(fn ($row) => (array) $row, $schema),
            'rows' => $rows,
        ];
    }

    public function test_fully_migrated_sqlite_database_passes_read_only_preflight(): void
    {
        [$exitCode, $output] = $this->runPreflight();

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString('No pending migrations.', $output);
        $this->assertStringContainsString('[PASS] Migration repository exists: ' . $this->expectedMigrationCount() . ' migration(s) recorded', $output);
        $this->assertStringContainsString('SQLite is supported for isolated tests only', $output);
        $this->assertStringContainsString('Read-only guarantee: no migrations were executed', $output);
    }

    public function test_it_identifies_pending_migrations(): void
    {
        $migration = '2026_12_25_000005_add_deleted_at_to_users_table';
        $this->markPending($migration);

        [$exitCode, $output] = $this->runPreflight();

        $this->assertSame(1, $exitCode, $output);
        $this->assertStringContainsString('[WARNING] Pending migrations: 1', $output);
        $this->assertStringContainsString($migration, $output);
        $this->assertStringContainsString('already exists but is guarded', $output);
    }

    public function test_it_identifies_known_destructive_migrations(): void
    {
        $migration = '2026_12_25_000004_remove_commission_reversal_ledger';
        $this->markPending($migration);

        [$exitCode, $output] = $this->runPreflight();

        $this->assertSame(2, $exitCode, $output);
        $this->assertStringContainsString("Pending destructive migration {$migration}", $output);
        $this->assertStringContainsString('PERMANENT DATA LOSS', $output);
        $this->assertStringContainsString('Take a verified restorable backup', $output);
    }

    public function test_it_detects_missing_migration_prerequisites(): void
    {
        $migration = '2026_12_25_000003_add_commission_adjustments_ledger';
        $this->markPending($migration);
        Schema::dropIfExists('commissions');

        [$exitCode, $output] = $this->runPreflight();

        $this->assertSame(2, $exitCode, $output);
        $this->assertStringContainsString("Pending migration {$migration} is missing prerequisite table 'commissions'", $output);
        $this->assertStringContainsString('Required schema drift', $output);
    }

    public function test_it_reports_non_idempotent_migration_risks(): void
    {
        $migration = '2026_12_25_000009_add_session_epoch_to_users_table';
        $this->markPending($migration);

        [$exitCode, $output] = $this->runPreflight();

        $this->assertSame(2, $exitCode, $output);
        $this->assertStringContainsString("Pending non-idempotent migration {$migration}", $output);
        $this->assertStringContainsString("column 'users.session_epoch' already exists", $output);
        $this->assertStringContainsString('add is not guarded', $output);
    }

    public function test_it_does_not_mutate_database_schema_or_records(): void
    {
        $before = $this->databaseSnapshot();

        [$exitCode, $output] = $this->runPreflight();

        $after = $this->databaseSnapshot();

        $this->assertSame(0, $exitCode, $output);
        $this->assertSame($before, $after);
        $this->assertSame($this->expectedMigrationCount(), DB::table('migrations')->count());
        $this->assertStringContainsString('no tables, columns, indexes or records were created, updated or deleted', $output);
    }

    public function test_it_returns_meaningful_exit_codes_for_pass_warning_and_blocked(): void
    {
        [$passExit] = $this->runPreflight();
        $this->assertSame(0, $passExit);

        $this->markPending('2026_12_25_000005_add_deleted_at_to_users_table');
        [$warningExit] = $this->runPreflight();
        $this->assertSame(1, $warningExit);

        $this->markPending('2026_12_25_000009_add_session_epoch_to_users_table');
        [$blockedExit] = $this->runPreflight();
        $this->assertSame(2, $blockedExit);
    }

    public function test_it_handles_unsupported_database_driver_gracefully(): void
    {
        config([
            'database.connections.unsupported' => [
                'driver' => 'pgsql',
                'database' => 'unsupported_preflight',
            ],
            'database.default' => 'unsupported',
        ]);

        [$exitCode, $output] = $this->runPreflight();

        $this->assertSame(2, $exitCode, $output);
        $this->assertStringContainsString("[NOT VERIFIED] Unsupported database driver 'pgsql'", $output);
        $this->assertStringContainsString('unsupported_preflight', $output);
        $this->assertStringContainsString('Read-only guarantee: no migrations were executed', $output);
    }
}
