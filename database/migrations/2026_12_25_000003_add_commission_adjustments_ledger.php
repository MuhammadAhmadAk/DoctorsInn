<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('commissions', 'reversed_from_status')) {
            Schema::table('commissions', function (Blueprint $table) {
                $table->string('reversed_from_status', 20)->nullable()->after('status');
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

    public function down(): void
    {
        Schema::dropIfExists('commission_adjustments');

        if (Schema::hasColumn('commissions', 'reversed_from_status')) {
            Schema::table('commissions', function (Blueprint $table) {
                $table->dropColumn('reversed_from_status');
            });
        }
    }
};
