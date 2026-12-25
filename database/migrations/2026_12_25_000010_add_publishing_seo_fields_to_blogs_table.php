<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('blogs')) {
            $hasStatus = Schema::hasColumn('blogs', 'status');
            $hasPublishedAt = Schema::hasColumn('blogs', 'published_at');
            $hasArchivedAt = Schema::hasColumn('blogs', 'archived_at');
            $hasSeoTitle = Schema::hasColumn('blogs', 'seo_title');
            $hasMetaDescription = Schema::hasColumn('blogs', 'meta_description');
            $hasCanonicalUrl = Schema::hasColumn('blogs', 'canonical_url');

            Schema::table('blogs', function (Blueprint $table) use (
                $hasStatus,
                $hasPublishedAt,
                $hasArchivedAt,
                $hasSeoTitle,
                $hasMetaDescription,
                $hasCanonicalUrl
            ) {
                if (! $hasStatus) {
                    $table->string('status', 20)->default('published')->after('is_published');
                }
                if (! $hasPublishedAt) {
                    $table->timestamp('published_at')->nullable()->after('status');
                }
                if (! $hasArchivedAt) {
                    $table->timestamp('archived_at')->nullable()->after('published_at');
                }
                if (! $hasSeoTitle) {
                    $table->string('seo_title', 255)->nullable()->after('read_time');
                }
                if (! $hasMetaDescription) {
                    $table->string('meta_description', 500)->nullable()->after('seo_title');
                }
                if (! $hasCanonicalUrl) {
                    $table->string('canonical_url', 2048)->nullable()->after('meta_description');
                }
            });

            try {
                Schema::table('blogs', function (Blueprint $table) {
                    $table->index(['is_published', 'status', 'published_at'], 'idx_blogs_visibility');
                });
            } catch (\Throwable $e) {
                // Index already exists (safe re-run after a partial deployment).
            }

            if (! $hasStatus) {
                // Legacy unpublished rows must stay drafts after the lifecycle column is introduced.
                DB::table('blogs')
                    ->where('is_published', false)
                    ->update(['status' => 'draft']);
            }

            if (! $hasPublishedAt) {
                // Existing published records were already live; seed their display/publish timestamp.
                DB::table('blogs')
                    ->where('is_published', true)
                    ->whereNull('published_at')
                    ->update(['published_at' => DB::raw('COALESCE(created_at, CURRENT_TIMESTAMP)')]);
            }
        }

        if (! Schema::hasTable('blog_slug_redirects')) {
            Schema::create('blog_slug_redirects', function (Blueprint $table) {
                $table->id();
                $table->foreignId('blog_id')->constrained('blogs')->cascadeOnDelete();
                $table->string('old_slug', 160)->unique();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('blog_slug_redirects');

        if (Schema::hasTable('blogs')) {
            try {
                Schema::table('blogs', function (Blueprint $table) {
                    $table->dropIndex('idx_blogs_visibility');
                });
            } catch (\Throwable $e) {
                // Index may not exist on a partially migrated schema.
            }

            $columns = array_values(array_filter(
                ['status', 'published_at', 'archived_at', 'seo_title', 'meta_description', 'canonical_url'],
                fn (string $column) => Schema::hasColumn('blogs', $column)
            ));

            if ($columns !== []) {
                Schema::table('blogs', function (Blueprint $table) use ($columns) {
                    $table->dropColumn($columns);
                });
            }
        }
    }
};
