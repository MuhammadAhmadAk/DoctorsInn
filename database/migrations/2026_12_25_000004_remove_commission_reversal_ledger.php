<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('commission_adjustments');

        if (! Schema::hasTable('commissions')) {
            return;
        }

        $columns = array_values(array_filter(
            ['reversed_from_status', 'reversed_by', 'reversed_at', 'reversal_reason'],
            fn (string $column) => Schema::hasColumn('commissions', $column)
        ));

        if (! $columns) {
            return;
        }

        // SQLite (used only by the in-memory test runner) cannot drop a column
        // that participates in a foreign key without rebuilding the table.
        if (Schema::getConnection()->getDriverName() === 'sqlite') {
            return;
        }

        if (in_array('reversed_by', $columns, true)) {
            $foreignKeys = Schema::getConnection()->getSchemaBuilder()->getForeignKeys('commissions');
            foreach ($foreignKeys as $foreignKey) {
                if (in_array('reversed_by', (array) ($foreignKey['columns'] ?? []), true)) {
                    Schema::table('commissions', function (Blueprint $table) use ($foreignKey) {
                        $table->dropForeign($foreignKey['name']);
                    });
                }
            }
        }

        Schema::table('commissions', function (Blueprint $table) use ($columns) {
            $table->dropColumn($columns);
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('commissions')
            && Schema::getConnection()->getDriverName() !== 'sqlite') {
            Schema::table('commissions', function (Blueprint $table) {
                if (! Schema::hasColumn('commissions', 'reversed_from_status')) {
                    $table->string('reversed_from_status', 20)->nullable()->after('status');
                }
                if (! Schema::hasColumn('commissions', 'reversed_by')) {
                    $table->foreignId('reversed_by')->nullable()->after('paid_at')->constrained('users')->nullOnDelete();
                }
                if (! Schema::hasColumn('commissions', 'reversed_at')) {
                    $table->timestamp('reversed_at')->nullable()->after('reversed_by');
                }
                if (! Schema::hasColumn('commissions', 'reversal_reason')) {
                    $table->string('reversal_reason', 255)->nullable()->after('reversed_at');
                }
            });
        }

        if (! Schema::hasTable('commission_adjustments')) {
            Schema::create('commission_adjustments', function (Blueprint $table) {
                $table->id();
                $table->foreignId('sales_agent_id')->constrained('sales_agents')->restrictOnDelete();
                $table->foreignId('commission_id')->unique()->constrained('commissions')->restrictOnDelete();
                $table->foreignId('payout_id')->nullable()->constrained('sales_payouts')->nullOnDelete();
                $table->string('type', 20)->default('debit');
                $table->unsignedInteger('amount');
                $table->string('reason', 255);
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['sales_agent_id', 'type']);
            });
        }
    }
};
