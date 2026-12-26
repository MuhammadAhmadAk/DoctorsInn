<?php

namespace App\Support;

/**
 * Read-only metadata describing migration prerequisites, schema targets and known risks.
 * This catalog never executes migrations; it only informs doctorinn:migration-preflight.
 */
class MigrationPreflightCatalog
{
    /**
     * @return array<string, array<string, mixed>>
     */
    public static function all(): array
    {
        $migrations = [
            '2014_10_12_000000_create_users_table' => [
                'summary' => 'Creates users table.',
                'creates' => ['users'],
                'adds_columns' => ['users' => ['id', 'name', 'email', 'role', 'password']],
                'idempotent' => false,
                'note' => 'Baseline Schema::create without hasTable guard.',
            ],
            '2014_10_12_100000_create_password_reset_tokens_table' => [
                'summary' => 'Creates password_reset_tokens table.',
                'creates' => ['password_reset_tokens'],
                'idempotent' => false,
                'note' => 'Baseline Schema::create without hasTable guard.',
            ],
            '2019_08_19_000000_create_failed_jobs_table' => [
                'summary' => 'Creates failed_jobs table.',
                'creates' => ['failed_jobs'],
                'idempotent' => false,
                'note' => 'Baseline Schema::create without hasTable guard.',
            ],
            '2019_08_19_000001_create_jobs_table' => [
                'summary' => 'Creates jobs table.',
                'creates' => ['jobs'],
                'idempotent' => false,
                'note' => 'Baseline Schema::create without hasTable guard.',
            ],
            '2019_12_14_000001_create_personal_access_tokens_table' => [
                'summary' => 'Creates personal_access_tokens table.',
                'creates' => ['personal_access_tokens'],
                'idempotent' => false,
                'note' => 'Baseline Schema::create without hasTable guard.',
            ],
            '2026_11_05_000001_add_google_auth_and_profile_fields_to_users_table' => [
                'summary' => 'Adds Google OAuth and profile columns to users.',
                'requires' => ['users'],
                'adds_columns' => ['users' => ['google_id', 'target_exam']],
                'columns_guarded' => true,
                'idempotent' => true,
                'note' => 'Column additions are hasColumn-guarded; MySQL MODIFY statement is wrapped in try/catch.',
            ],
            '2026_11_11_000001_create_site_contents_table' => [
                'summary' => 'Creates site_contents table.',
                'creates' => ['site_contents'],
                'idempotent' => false,
                'note' => 'Baseline Schema::create without hasTable guard.',
            ],
            '2026_11_11_000002_create_courses_table' => [
                'summary' => 'Creates courses table.',
                'creates' => ['courses'],
                'adds_columns' => ['courses' => ['id', 'slug', 'title', 'is_active']],
                'idempotent' => false,
                'note' => 'Baseline Schema::create without hasTable guard.',
            ],
            '2026_11_11_000003_create_blogs_table' => [
                'summary' => 'Creates blogs table.',
                'creates' => ['blogs'],
                'adds_columns' => ['blogs' => ['id', 'title', 'is_published']],
                'idempotent' => false,
                'note' => 'Baseline Schema::create without hasTable guard.',
            ],
            '2026_11_11_000004_create_instructors_table' => [
                'summary' => 'Creates instructors table.',
                'creates' => ['instructors'],
                'idempotent' => false,
                'note' => 'Baseline Schema::create without hasTable guard.',
            ],
            '2026_11_11_000005_create_testimonials_table' => [
                'summary' => 'Creates testimonials table.',
                'creates' => ['testimonials'],
                'idempotent' => false,
                'note' => 'Baseline Schema::create without hasTable guard.',
            ],
            '2026_11_11_000006_create_faqs_table' => [
                'summary' => 'Creates faqs table.',
                'creates' => ['faqs'],
                'idempotent' => false,
                'note' => 'Baseline Schema::create without hasTable guard.',
            ],
            '2026_11_11_000007_create_mock_tests_table' => [
                'summary' => 'Creates mock_tests table.',
                'creates' => ['mock_tests'],
                'adds_columns' => ['mock_tests' => ['id']],
                'idempotent' => false,
                'note' => 'Baseline Schema::create without hasTable guard.',
            ],
            '2026_11_11_000008_create_elibrary_resources_table' => [
                'summary' => 'Creates elibrary_resources table.',
                'creates' => ['elibrary_resources'],
                'adds_columns' => ['elibrary_resources' => ['id']],
                'idempotent' => false,
                'note' => 'Baseline Schema::create without hasTable guard.',
            ],
            '2026_11_13_000001_create_lecture_videos_table' => [
                'summary' => 'Creates lecture_videos table.',
                'requires' => ['courses'],
                'creates' => ['lecture_videos'],
                'adds_columns' => ['lecture_videos' => ['id', 'course_id']],
                'idempotent' => false,
                'note' => 'Schema::create without hasTable guard.',
            ],
            '2026_11_13_000002_create_lecture_progress_table' => [
                'summary' => 'Creates lecture_progress table.',
                'requires' => ['users', 'courses', 'lecture_videos'],
                'creates' => ['lecture_progress'],
                'idempotent' => false,
                'note' => 'Schema::create without hasTable guard.',
            ],
            '2026_11_14_000001_create_test_attempts_table' => [
                'summary' => 'Creates test_attempts table.',
                'requires' => ['mock_tests'],
                'creates' => ['test_attempts'],
                'idempotent' => false,
                'note' => 'Schema::create without hasTable guard.',
            ],
            '2026_11_14_000002_create_notifications_table' => [
                'summary' => 'Creates notifications table.',
                'creates' => ['notifications'],
                'idempotent' => false,
                'note' => 'Schema::create without hasTable guard.',
            ],
            '2026_11_14_000003_convert_elibrary_downloads_to_integer' => [
                'summary' => 'Converts elibrary_resources.downloads values to integers.',
                'idempotent' => true,
                'note' => 'Skips when elibrary_resources is missing; rewrites downloads values and alters column type on MySQL only.',
                'data_warning' => 'Rewrites elibrary_resources.downloads from labels like "1k"/"2m" to integers; down() restores VARCHAR only on MySQL and cannot restore original labels.',
            ],
            '2026_11_14_000004_create_mock_test_questions_table' => [
                'summary' => 'Creates mock_test_questions table.',
                'requires' => ['mock_tests'],
                'creates' => ['mock_test_questions'],
                'idempotent' => false,
                'note' => 'Schema::create without hasTable guard.',
            ],
            '2026_11_14_000005_create_orders_table' => [
                'summary' => 'Creates orders table.',
                'requires' => ['users', 'courses'],
                'creates' => ['orders'],
                'adds_columns' => ['orders' => ['id', 'user_id', 'course_id', 'amount', 'status']],
                'idempotent' => false,
                'note' => 'Schema::create without hasTable guard.',
            ],
            '2026_11_14_000006_create_enrollments_table' => [
                'summary' => 'Creates enrollments table.',
                'requires' => ['users', 'courses', 'orders'],
                'creates' => ['enrollments'],
                'adds_columns' => ['enrollments' => ['id', 'user_id', 'course_id', 'status', 'notes']],
                'idempotent' => false,
                'note' => 'Schema::create without hasTable guard.',
            ],
            '2026_11_14_000007_add_access_fields_to_users_table' => [
                'summary' => 'Adds permissions and is_active columns to users.',
                'requires' => ['users'],
                'adds_columns' => ['users' => ['permissions', 'is_active']],
                'columns_guarded' => false,
                'idempotent' => false,
                'note' => 'Unguarded Schema::table add columns; re-running raises duplicate column errors.',
            ],
            '2026_11_14_000008_backfill_existing_enrollments' => [
                'summary' => 'Backfills enrollments for legacy open-access students.',
                'requires' => ['users.role', 'courses.is_active', 'enrollments.user_id', 'enrollments.course_id', 'enrollments.notes'],
                'idempotent' => true,
                'note' => 'Uses insertOrIgnore with the unique user_id/course_id index; safe to retry but writes many rows.',
                'irreversible' => true,
                'destructive_note' => 'down() deletes every enrollment whose notes equal "Migrated from open access"; migrated access cannot be restored by re-running without re-creating rows.',
                'data_warning' => 'Creates the cartesian product of all student users × active courses; down() removes ENTIRE rows matching notes="Migrated from open access", not only backfilled columns.',
            ],
            '2026_11_15_000001_create_course_reviews_table' => [
                'summary' => 'Creates course_reviews table.',
                'requires' => ['users', 'courses'],
                'creates' => ['course_reviews'],
                'idempotent' => false,
                'note' => 'Schema::create without hasTable guard.',
            ],
            '2026_12_24_000001_upgrade_rbac_roles_and_permissions' => [
                'summary' => 'Upgrades RBAC roles, permissions and content ownership columns.',
                'requires' => ['users', 'users.permissions', 'users.is_active'],
                'creates' => ['roles'],
                'creates_guarded' => true,
                'creates_columns_guarded' => true,
                'adds_columns' => [
                    'users' => ['permission_denies', 'data_scope', 'last_login_at'],
                    'courses' => ['created_by'],
                    'mock_tests' => ['created_by'],
                    'blogs' => ['created_by'],
                    'elibrary_resources' => ['created_by'],
                    'lecture_videos' => ['created_by'],
                ],
                'columns_guarded' => true,
                'idempotent' => true,
                'note' => 'Table/column creation is guarded; role conversion skips users with permission_denies; system roles are upserted.',
                'irreversible' => true,
                'destructive_note' => 'down() collapses granular grants into legacy sections, converts super_admin to admin and drops the roles table; granular RBAC configuration cannot be reconstructed exactly.',
                'data_warning' => 'Promotes one active legacy admin to super_admin, clears legacy admin permission arrays, and rewrites user grants/denies from legacy sections.',
            ],
            '2026_12_24_000002_create_sales_agent_and_coupon_tables' => [
                'summary' => 'Creates sales agent, coupon, payout, usage and commission tables and extends orders.',
                'requires' => ['users', 'orders', 'orders.amount'],
                'creates' => ['sales_agents', 'coupons', 'sales_payouts', 'coupon_usages', 'commissions'],
                'creates_guarded' => false,
                'adds_columns' => [
                    'orders' => ['original_amount', 'discount_amount', 'coupon_id', 'coupon_code', 'sales_agent_id'],
                    'commissions' => ['id', 'sales_agent_id', 'order_id', 'status', 'commission_amount'],
                ],
                'columns_guarded' => false,
                'idempotent' => false,
                'note' => 'Schema::create is unguarded; orders columns are hasColumn-guarded but orders indexes and MySQL FKs are added unconditionally, so partial re-runs can fail on duplicate indexes/tables.',
                'irreversible' => true,
                'destructive_note' => 'down() drops sales_agents, coupons, sales_payouts, coupon_usages, commissions plus order attribution columns; all sales/commission history is lost.',
                'data_warning' => 'Backfills orders.original_amount from orders.amount and adds coupon/sales-agent attribution columns and foreign keys (skipped on SQLite).',
                'sqlite_note' => 'SQLite skips orders coupon_id/sales_agent_id foreign keys because the migration guards FK creation with driver !== sqlite.',
            ],
            '2026_12_25_000003_add_commission_adjustments_ledger' => [
                'summary' => 'Adds commission_adjustments ledger and reversed_from_status column.',
                'requires' => ['commissions', 'commissions.status', 'sales_agents', 'sales_payouts', 'users'],
                'creates' => ['commission_adjustments'],
                'creates_guarded' => true,
                'adds_columns' => ['commissions' => ['reversed_from_status']],
                'columns_guarded' => true,
                'idempotent' => true,
                'note' => 'Guarded with hasTable/hasColumn; only adds reversed_from_status.',
            ],
            '2026_12_25_000004_remove_commission_reversal_ledger' => [
                'summary' => 'Removes commission reversal ledger and reversal columns.',
                'requires' => [],
                'up_drops_tables' => ['commission_adjustments'],
                'up_drops_columns' => ['commissions' => ['reversed_from_status', 'reversed_by', 'reversed_at', 'reversal_reason']],
                'idempotent' => true,
                'destructive' => true,
                'irreversible' => true,
                'note' => 'dropIfExists/hasColumn-guarded and returns safely when commissions is absent; on SQLite returns before dropping commissions columns.',
                'destructive_note' => 'PERMANENT DATA LOSS: up() drops commission_adjustments and, on MySQL/MariaDB, commissions reversal columns (reversed_from_status, reversed_by, reversed_at, reversal_reason). down() recreates empty schema only; reversal/adjustment data cannot be restored.',
                'data_warning' => 'Reversal ledger rows and reversal audit fields are permanently lost after up(); do not reintroduce the old commission reversal model.',
                'sqlite_note' => 'On SQLite up() drops commission_adjustments then returns before dropping commissions reversal columns (FK limitation).',
            ],
            '2026_12_25_000005_add_deleted_at_to_users_table' => [
                'summary' => 'Adds soft-delete deleted_at column to users.',
                'requires' => ['users'],
                'adds_columns' => ['users' => ['deleted_at']],
                'columns_guarded' => true,
                'idempotent' => true,
                'note' => 'hasColumn-guarded; down() drops deleted_at and its index.',
            ],
            '2026_12_25_000006_create_announcements_tables' => [
                'summary' => 'Creates announcements and announcement_reads tables.',
                'requires' => ['users', 'courses'],
                'creates' => ['announcements', 'announcement_reads'],
                'creates_guarded' => false,
                'idempotent' => false,
                'note' => 'Schema::create without hasTable guard; re-run raises duplicate table errors.',
            ],
            '2026_12_25_000007_create_audit_logs_table' => [
                'summary' => 'Creates audit_logs table.',
                'requires' => ['users'],
                'creates' => ['audit_logs'],
                'creates_guarded' => false,
                'idempotent' => false,
                'note' => 'Schema::create without hasTable guard; re-run raises duplicate table errors.',
            ],
            '2026_12_25_000008_create_admin_two_factor_credentials_table' => [
                'summary' => 'Creates admin_two_factor_credentials table.',
                'requires' => ['users'],
                'creates' => ['admin_two_factor_credentials'],
                'creates_guarded' => false,
                'idempotent' => false,
                'note' => 'Schema::create without hasTable guard; re-run raises duplicate table errors.',
            ],
            '2026_12_25_000009_add_session_epoch_to_users_table' => [
                'summary' => 'Adds session_epoch column to users.',
                'requires' => ['users'],
                'adds_columns' => ['users' => ['session_epoch']],
                'columns_guarded' => false,
                'idempotent' => false,
                'note' => 'Unguarded Schema::table add column; re-running raises a duplicate column error.',
            ],
            '2026_12_25_000010_add_publishing_seo_fields_to_blogs_table' => [
                'summary' => 'Adds publishing/SEO fields to blogs and creates slug redirects table.',
                'requires' => ['blogs', 'blogs.is_published'],
                'creates' => ['blog_slug_redirects'],
                'creates_guarded' => true,
                'adds_columns' => [
                    'blogs' => ['status', 'published_at', 'archived_at', 'seo_title', 'meta_description', 'canonical_url'],
                ],
                'columns_guarded' => true,
                'idempotent' => true,
                'note' => 'hasTable/hasColumn-guarded; visibility index creation is wrapped in try/catch.',
                'data_warning' => 'Backfills blogs.status=draft for unpublished rows and published_at for published rows; down() drops blog_slug_redirects and added columns.',
            ],
            '2026_12_25_000011_create_certificates_table' => [
                'summary' => 'Creates certificates table.',
                'requires' => ['users', 'courses'],
                'creates' => ['certificates'],
                'creates_guarded' => true,
                'idempotent' => true,
                'note' => 'hasTable-guarded creation.',
            ],
            '2026_12_25_000012_create_lecture_subtitles_table' => [
                'summary' => 'Creates lecture_subtitles table.',
                'requires' => ['lecture_videos', 'users'],
                'creates' => ['lecture_subtitles'],
                'creates_guarded' => true,
                'idempotent' => true,
                'note' => 'hasTable-guarded creation.',
            ],
            '2026_12_26_000002_drop_admin_two_factor_credentials_table' => [
                'summary' => 'Drops obsolete admin_two_factor_credentials table after Admin 2FA removal.',
                'up_drops_tables' => ['admin_two_factor_credentials'],
                'idempotent' => true,
                'note' => 'Uses Schema::dropIfExists.',
            ],
        ];

        ksort($migrations);

        return $migrations;
    }

    /**
     * Final tables and columns that must exist after every catalogued migration has run.
     *
     * @return array{tables: array<string, string>, columns: array<string, string>}
     */
    public static function finalTargets(): array
    {
        $tables = [];
        $columns = [];

        foreach (self::all() as $name => $meta) {
            foreach (($meta['creates'] ?? []) as $table) {
                $tables[$table] = $name;
            }

            foreach (($meta['adds_columns'] ?? []) as $table => $cols) {
                foreach ($cols as $column) {
                    $columns[$table . '.' . $column] = $name;
                }
            }

            foreach (($meta['up_drops_tables'] ?? []) as $table) {
                unset($tables[$table]);
                foreach (array_keys($columns) as $key) {
                    if (str_starts_with($key, $table . '.')) {
                        unset($columns[$key]);
                    }
                }
            }

            foreach (($meta['up_drops_columns'] ?? []) as $table => $cols) {
                foreach ($cols as $column) {
                    unset($columns[$table . '.' . $column]);
                }
            }

            foreach (($meta['up_drops_tables'] ?? []) as $droppedTable) {
                unset($tables[$droppedTable]);
            }
        }

        return ['tables' => $tables, 'columns' => $columns];
    }

    public static function creatorForTable(string $table): ?string
    {
        foreach (self::all() as $name => $meta) {
            if (in_array($table, ($meta['creates'] ?? []), true)) {
                return $name;
            }
        }

        return null;
    }

    public static function creatorForColumn(string $table, string $column): ?string
    {
        foreach (self::all() as $name => $meta) {
            if (in_array($column, ($meta['adds_columns'][$table] ?? []), true)) {
                return $name;
            }
        }

        return null;
    }

    public static function order(string $migration): ?int
    {
        $index = array_search($migration, array_keys(self::all()), true);

        return $index === false ? null : $index;
    }
}
