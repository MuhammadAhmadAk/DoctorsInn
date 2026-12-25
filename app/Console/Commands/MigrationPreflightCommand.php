<?php

namespace App\Console\Commands;

use App\Support\MigrationPreflightCatalog;
use Illuminate\Console\Command;
use Illuminate\Database\Migrations\DatabaseMigrationRepository;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Database\Schema\Builder as SchemaBuilder;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Throwable;

class MigrationPreflightCommand extends Command
{
    protected $signature = 'doctorinn:migration-preflight';

    protected $description = 'Read-only preflight inspection for pending migrations, schema prerequisites and data-loss risks.';

    public const EXIT_PASS = 0;

    public const EXIT_WARNING = 1;

    public const EXIT_BLOCKED = 2;

    private bool $hasWarning = false;

    private bool $hasBlocked = false;

    public function handle(): int
    {
        $this->hasWarning = false;
        $this->hasBlocked = false;

        $this->line('DoctorInn migration preflight (read-only)');
        $this->line('Credentials are never displayed by this command.');

        try {
            $connectionName = (string) config('database.default');
            $connection = DB::connection($connectionName);
            $driver = $connection->getDriverName();
            $databaseName = $connection->getDatabaseName();

            $this->line('Environment: ' . app()->environment());
            $this->line("Database connection: {$connectionName} (driver: {$driver}, database: {$databaseName})");

            if (! in_array($driver, ['sqlite', 'mysql', 'mariadb'], true)) {
                $this->emit('NOT VERIFIED', "Unsupported database driver '{$driver}'; migration repository and schema inspection skipped.");

                return $this->finish(self::EXIT_BLOCKED);
            }

            $schema = $connection->getSchemaBuilder();
            $repository = new DatabaseMigrationRepository($this->laravel['db'], 'migrations');
            $migrator = new Migrator($repository, $this->laravel['db'], new Filesystem());
            $files = $migrator->getMigrationFiles([database_path('migrations')]);
            $fileNames = array_keys($files);
            $catalog = MigrationPreflightCatalog::all();

            $ran = [];
            if (! $repository->repositoryExists()) {
                $this->emit('WARNING', 'Migration repository table is missing; all ' . count($fileNames) . ' migration(s) are treated as pending (fresh or uninitialized database).');
            } else {
                $ran = $repository->getRan();
                $batches = $repository->getMigrationBatches();
                $latestBatch = $batches === [] ? 0 : max($batches);
                $this->emit('PASS', 'Migration repository exists: ' . count($ran) . ' migration(s) recorded, latest batch ' . $latestBatch . '.');
            }

            $pending = array_values(array_diff($fileNames, $ran));
            $orphaned = array_values(array_diff($ran, $fileNames));

            if ($orphaned !== []) {
                $this->emit('WARNING', 'Migration table contains ' . count($orphaned) . ' entry(ies) with no matching file: ' . implode(', ', $orphaned));
            }

            if ($pending === []) {
                $this->emit('PASS', 'No pending migrations.');
            } else {
                $this->emit('WARNING', 'Pending migrations: ' . count($pending) . ' — a verified restorable backup and staging approval are required before execution (not established by this command).');
                foreach ($pending as $name) {
                    $this->line('  - ' . $name);
                }
            }

            $this->checkPendingPrerequisites($pending, $fileNames, $pending, $schema, $catalog);
            $this->checkPendingConflicts($pending, $schema, $catalog);
            $this->checkRequiredSchema($pending, $schema);
            $this->checkNonIdempotent($pending, $ran, $catalog);
            $this->checkDestructiveAndIrreversible($pending, $ran, $schema, $catalog);
            $this->checkDataWarnings($pending, $ran, $catalog);
            $this->checkForeignKeyAndIndexIntrospection($schema, $driver);
            $this->checkDialectNotes($driver, $pending);
            $this->checkApprovals();

            return $this->finish();
        } catch (Throwable $e) {
            $this->emit('BLOCKED', 'Migration preflight could not inspect the database: ' . class_basename($e) . ' (details suppressed to avoid credential exposure).');

            return $this->finish(self::EXIT_BLOCKED);
        }
    }

    /**
     * @param  array<int, string>  $pending
     * @param  array<int, string>  $fileOrder
     * @param  array<int, string>  $pendingOrder
     * @param  array<string, array<string, mixed>>  $catalog
     */
    private function checkPendingPrerequisites(array $pending, array $fileOrder, array $pendingOrder, SchemaBuilder $schema, array $catalog): void
    {
        if ($pending === []) {
            return;
        }

        $pendingSet = array_flip($pendingOrder);
        $position = array_flip($fileOrder);
        $checked = 0;
        $expectedPending = 0;
        $missing = 0;
        $reportedMissingTables = [];

        foreach ($pending as $name) {
            $meta = $catalog[$name] ?? null;
            if ($meta === null) {
                $this->emit('WARNING', "Pending migration {$name} is not in the preflight catalog; review its up()/down() manually (risk NOT VERIFIED).");
                continue;
            }

            foreach (($meta['requires'] ?? []) as $requirement) {
                $checked++;
                [$table, $column] = array_pad(explode('.', (string) $requirement, 2), 2, null);
                $tableExists = $schema->hasTable($table);

                if (! $tableExists) {
                    $key = $name . '|' . $table;
                    if (isset($reportedMissingTables[$key])) {
                        continue;
                    }
                    $reportedMissingTables[$key] = true;
                    $creator = MigrationPreflightCatalog::creatorForTable($table);

                    if ($this->isEarlierPending($creator, $name, $pendingSet, $position)) {
                        $expectedPending++;

                        continue;
                    }

                    $missing++;
                    $this->emit('BLOCKED', "Pending migration {$name} is missing prerequisite table '{$table}'. " . $this->creatorExplanation($creator, $pendingSet, $position));

                    continue;
                }

                if ($column === null || $schema->hasColumn($table, $column)) {
                    continue;
                }

                $creator = MigrationPreflightCatalog::creatorForColumn($table, $column);
                if ($this->isEarlierPending($creator, $name, $pendingSet, $position)) {
                    $expectedPending++;

                    continue;
                }

                $missing++;
                $this->emit('BLOCKED', "Pending migration {$name} is missing prerequisite column '{$table}.{$column}'. " . $this->creatorExplanation($creator, $pendingSet, $position));
            }
        }

        if ($missing === 0) {
            $this->emit('PASS', "Pending migration prerequisites satisfied ({$checked} checked; {$expectedPending} will be created by earlier pending migrations).");
        }
    }

    /**
     * @param  array<int, string>  $pending
     * @param  array<string, array<string, mixed>>  $catalog
     */
    private function checkPendingConflicts(array $pending, SchemaBuilder $schema, array $catalog): void
    {
        if ($pending === []) {
            return;
        }

        $blocking = 0;
        $guarded = 0;

        foreach ($pending as $name) {
            $meta = $catalog[$name] ?? null;
            if ($meta === null) {
                continue;
            }

            foreach (($meta['creates'] ?? []) as $table) {
                if (! $schema->hasTable($table)) {
                    continue;
                }

                if (! empty($meta['creates_guarded'])) {
                    $guarded++;
                    $this->emit('WARNING', "Pending migration {$name}: table '{$table}' already exists but creation is guarded; it will be skipped (verify partial state).");
                } else {
                    $blocking++;
                    $this->emit('BLOCKED', "Pending migration {$name} would fail: table '{$table}' already exists and Schema::create is not guarded (duplicate table).");
                }
            }

            foreach (($meta['adds_columns'] ?? []) as $table => $columns) {
                if (! $schema->hasTable($table)) {
                    continue;
                }

                foreach ($columns as $column) {
                    if (! $schema->hasColumn($table, $column)) {
                        continue;
                    }

                    if (! empty($meta['columns_guarded'])) {
                        $guarded++;
                        $this->emit('WARNING', "Pending migration {$name}: column '{$table}.{$column}' already exists but is guarded; it will be skipped (verify partial state).");
                    } else {
                        $blocking++;
                        $this->emit('BLOCKED', "Pending migration {$name} would fail: column '{$table}.{$column}' already exists and the add is not guarded (duplicate column).");
                    }
                }
            }
        }

        if ($blocking === 0 && $guarded === 0) {
            $this->emit('PASS', 'Pending migration schema conflicts: none detected.');
        }
    }

    /**
     * @param  array<int, string>  $pending
     */
    private function checkRequiredSchema(array $pending, SchemaBuilder $schema): void
    {
        $targets = MigrationPreflightCatalog::finalTargets();
        $pendingSet = array_flip($pending);

        $totalTables = count($targets['tables']);
        $presentTables = 0;
        $expectedTables = 0;
        $missingTables = [];

        foreach ($targets['tables'] as $table => $creator) {
            if ($schema->hasTable($table)) {
                $presentTables++;

                continue;
            }

            if (isset($pendingSet[$creator])) {
                $expectedTables++;

                continue;
            }

            $missingTables[] = "table '{$table}' (creator {$creator} is not pending)";
        }

        $totalColumns = count($targets['columns']);
        $presentColumns = 0;
        $expectedColumns = 0;
        $missingColumns = [];

        foreach ($targets['columns'] as $key => $creator) {
            [$table, $column] = explode('.', $key, 2);

            if (! $schema->hasTable($table)) {
                $tableCreator = MigrationPreflightCatalog::creatorForTable($table);

                if ($tableCreator !== null && isset($pendingSet[$tableCreator])) {
                    $expectedColumns++;

                    continue;
                }

                if ($tableCreator === null) {
                    $missingColumns[] = "column '{$key}' (table and creator missing)";
                }

                // Missing table with a ran creator is already reported as a blocking table drift.
                continue;
            }

            if ($schema->hasColumn($table, $column)) {
                $presentColumns++;

                continue;
            }

            if (isset($pendingSet[$creator])) {
                $expectedColumns++;

                continue;
            }

            $missingColumns[] = "column '{$key}' (creator {$creator} is not pending)";
        }

        if ($missingTables === [] && $missingColumns === []) {
            $this->emit('PASS', "Required tables: {$presentTables}/{$totalTables} present" . ($expectedTables > 0 ? " ({$expectedTables} pending creation)" : '') . '.');
            $this->emit('PASS', "Required columns: {$presentColumns}/{$totalColumns} present" . ($expectedColumns > 0 ? " ({$expectedColumns} pending creation)" : '') . '.');

            return;
        }

        foreach ($missingTables as $detail) {
            $this->emit('BLOCKED', "Required schema drift: {$detail}.");
        }

        foreach ($missingColumns as $detail) {
            $this->emit('BLOCKED', "Required schema drift: {$detail}.");
        }
    }

    /**
     * @param  array<int, string>  $pending
     * @param  array<int, string>  $ran
     * @param  array<string, array<string, mixed>>  $catalog
     */
    private function checkNonIdempotent(array $pending, array $ran, array $catalog): void
    {
        $entries = array_filter($catalog, fn (array $meta) => empty($meta['idempotent']));
        if ($entries === []) {
            return;
        }

        $this->line('');
        $this->line('Known non-idempotent migrations:');

        foreach ($entries as $name => $meta) {
            $note = (string) ($meta['note'] ?? 'Re-running can fail on partially applied schema.');

            if (in_array($name, $pending, true)) {
                $this->emit('WARNING', "Pending non-idempotent migration {$name}: {$note}");

                continue;
            }

            if (in_array($name, $ran, true)) {
                $this->emit('NOT VERIFIED', "Non-idempotent migration {$name} is already recorded as ran; re-run safety is not verified (do not re-run manually).");
            }
        }
    }

    /**
     * @param  array<int, string>  $pending
     * @param  array<int, string>  $ran
     * @param  array<string, array<string, mixed>>  $catalog
     */
    private function checkDestructiveAndIrreversible(array $pending, array $ran, SchemaBuilder $schema, array $catalog): void
    {
        $entries = array_filter($catalog, fn (array $meta) => ! empty($meta['destructive']) || ! empty($meta['irreversible']));
        if ($entries === []) {
            return;
        }

        $this->line('');
        $this->line('Known destructive or irreversible migrations:');

        foreach ($entries as $name => $meta) {
            $note = (string) ($meta['destructive_note'] ?? $meta['data_warning'] ?? 'Data loss possible.');
            $isPending = in_array($name, $pending, true);

            if ($isPending) {
                if (! empty($meta['destructive'])) {
                    $targetPresent = $this->destructiveTargetsPresent($meta, $schema);
                    $action = 'Take a verified restorable backup, rehearse on an isolated MySQL/MariaDB staging copy and obtain owner approval before executing.';

                    if ($targetPresent) {
                        $this->emit('BLOCKED', "Pending destructive migration {$name}: {$note} {$action}");
                    } else {
                        $this->emit('WARNING', "Pending destructive migration {$name}: {$note} No existing target data detected, but backup and owner approval are still required.");
                    }
                } else {
                    $this->emit('WARNING', "Pending migration {$name} has irreversible/lossy rollback: {$note}");
                }

                continue;
            }

            if (in_array($name, $ran, true)) {
                $this->emit('NOT VERIFIED', "Historical data-loss/rollback warning for applied migration {$name}: {$note}");
            }
        }
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function destructiveTargetsPresent(array $meta, SchemaBuilder $schema): bool
    {
        foreach (($meta['up_drops_tables'] ?? []) as $table) {
            if ($schema->hasTable($table)) {
                return true;
            }
        }

        foreach (($meta['up_drops_columns'] ?? []) as $table => $columns) {
            if (! $schema->hasTable($table)) {
                continue;
            }
            foreach ($columns as $column) {
                if ($schema->hasColumn($table, $column)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  array<int, string>  $pending
     * @param  array<int, string>  $ran
     * @param  array<string, array<string, mixed>>  $catalog
     */
    private function checkDataWarnings(array $pending, array $ran, array $catalog): void
    {
        $entries = array_filter($catalog, fn (array $meta) => ! empty($meta['data_warning']));
        if ($entries === []) {
            return;
        }

        $this->line('');
        $this->line('Data preservation warnings:');

        foreach ($entries as $name => $meta) {
            $warning = (string) $meta['data_warning'];

            if (in_array($name, $pending, true)) {
                $this->emit('WARNING', "Data preservation warning for pending migration {$name}: {$warning}");
            } elseif (in_array($name, $ran, true)) {
                $this->emit('NOT VERIFIED', "Historical data preservation note for applied migration {$name}: {$warning}");
            }
        }
    }

    private function checkForeignKeyAndIndexIntrospection(SchemaBuilder $schema, string $driver): void
    {
        $this->line('');
        $this->line('Foreign-key and index inspection:');

        $targets = MigrationPreflightCatalog::finalTargets();
        $foreignKeys = 0;
        $indexes = 0;
        $failures = [];

        foreach (array_keys($targets['tables']) as $table) {
            if (! $schema->hasTable($table)) {
                continue;
            }

            try {
                $foreignKeys += count($schema->getForeignKeys($table));
                $indexes += count($schema->getIndexes($table));
            } catch (Throwable $e) {
                $failures[] = $table . ' (' . class_basename($e) . ')';
            }
        }

        if ($failures !== []) {
            $this->emit('NOT VERIFIED', "Foreign-key/index introspection unavailable for: " . implode(', ', $failures) . '.');

            return;
        }

        $this->emit('PASS', "Foreign-key and index introspection available on {$driver}: {$foreignKeys} foreign key(s) and {$indexes} index(es) found across existing required tables.");
    }

    /**
     * @param  array<int, string>  $pending
     */
    private function checkDialectNotes(string $driver, array $pending): void
    {
        $this->line('');
        $this->line('Database engine notes:');

        if ($driver === 'sqlite') {
            $this->emit('NOT VERIFIED', 'SQLite is supported for isolated tests only; results do not prove MySQL/MariaDB compatibility.');
            $this->emit('NOT VERIFIED', 'SQLite differences: after() column positioning is ignored; MySQL-only ALTER TABLE ... MODIFY statements in 2026_11_05_000001 and 2026_11_14_000003 are skipped/fail-safe; 2026_12_25_000004 returns before dropping commissions reversal columns after dropping commission_adjustments; dropping FK columns requires table rebuild.');

            return;
        }

        $this->emit('NOT VERIFIED', 'MySQL/MariaDB migration execution was not performed by this read-only preflight.');
        $this->emit('NOT VERIFIED', 'MySQL/MariaDB differences: DDL statements can implicitly commit (partial-schema risk on failure); dropping FK columns requires dropping the foreign key first (handled for commissions.reversed_by in 2026_12_25_000004); index names are per-table; enforce foreign_key_checks/engine expectations during staging rehearsal.');

        if ($pending !== []) {
            $this->emit('WARNING', 'Pending migrations on MySQL/MariaDB: a failed statement can leave a partially applied schema; verify backup/restore and rehearse in isolated staging before production.');
        }
    }

    private function checkApprovals(): void
    {
        $this->line('');
        $this->line('Backup and staging approvals:');
        $this->emit('NOT VERIFIED', 'Backup verification: this command cannot establish that a backup exists or is restorable. Create and restore-test a backup independently before running migrations.');
        $this->emit('NOT VERIFIED', 'Staging rehearsal and owner authorization: not verified. Destructive migration 2026_12_25_000004_remove_commission_reversal_ledger requires explicit owner approval and an authorized isolated MySQL/MariaDB staging rehearsal.');
    }

    /**
     * @param  array<string, int>  $pendingSet
     * @param  array<string, int>  $position
     */
    private function isEarlierPending(?string $creator, string $current, array $pendingSet, array $position): bool
    {
        if ($creator === null || $creator === $current || ! isset($pendingSet[$creator])) {
            return false;
        }

        return ($position[$creator] ?? PHP_INT_MAX) < ($position[$current] ?? PHP_INT_MAX);
    }

    /**
     * @param  array<string, int>  $pendingSet
     * @param  array<string, int>  $position
     */
    private function creatorExplanation(?string $creator, array $pendingSet, array $position): string
    {
        if ($creator === null) {
            return 'No catalogued migration creates it.';
        }

        if (isset($pendingSet[$creator])) {
            return "Creator migration {$creator} has not run yet.";
        }

        return "Creator migration {$creator} is already recorded as ran; schema appears drifted.";
    }

    private function emit(string $status, string $message): void
    {
        $this->line("[{$status}] {$message}");

        if ($status === 'BLOCKED') {
            $this->hasBlocked = true;
        } elseif ($status === 'WARNING') {
            $this->hasWarning = true;
        }
    }

    private function finish(?int $forcedExit = null): int
    {
        $this->line('');
        $this->line('Read-only guarantee: no migrations were executed; no tables, columns, indexes or records were created, updated or deleted; no backup files were written.');

        if ($forcedExit !== null) {
            return $forcedExit;
        }

        if ($this->hasBlocked) {
            return self::EXIT_BLOCKED;
        }

        if ($this->hasWarning) {
            return self::EXIT_WARNING;
        }

        return self::EXIT_PASS;
    }
}
