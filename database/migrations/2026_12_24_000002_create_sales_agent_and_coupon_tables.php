<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_agents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->decimal('commission_rate', 5, 2)->default(0);
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['is_active', 'created_at']);
        });

        Schema::create('coupons', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sales_agent_id')->constrained('sales_agents')->restrictOnDelete();
            $table->string('code', 40)->unique();
            $table->string('discount_type', 20);
            $table->decimal('value', 12, 2);
            $table->decimal('min_order_amount', 12, 2)->nullable();
            $table->decimal('max_discount_amount', 12, 2)->nullable();
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->unsignedInteger('usage_limit')->nullable();
            $table->unsignedInteger('per_student_limit')->nullable()->default(1);
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['sales_agent_id', 'is_active']);
            $table->index(['is_active', 'starts_at', 'expires_at']);
        });

        Schema::create('sales_payouts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sales_agent_id')->constrained('sales_agents')->restrictOnDelete();
            $table->unsignedInteger('amount');
            $table->string('method', 30);
            $table->string('transaction_reference', 120)->nullable();
            $table->date('payout_date');
            $table->text('notes')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['sales_agent_id', 'payout_date']);
        });

        Schema::create('coupon_usages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('coupon_id')->constrained('coupons')->restrictOnDelete();
            $table->foreignId('order_id')->unique()->constrained('orders')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('sales_agent_id')->nullable()->constrained('sales_agents')->nullOnDelete();
            $table->string('status', 20)->default('reserved');
            $table->unsignedInteger('original_amount');
            $table->unsignedInteger('discount_amount')->default(0);
            $table->unsignedInteger('final_amount');
            $table->timestamp('redeemed_at')->nullable();
            $table->timestamp('released_at')->nullable();
            $table->timestamps();

            $table->index(['coupon_id', 'status', 'created_at']);
            $table->index(['coupon_id', 'user_id', 'status']);
            $table->index(['sales_agent_id', 'status']);
        });

        Schema::create('commissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sales_agent_id')->constrained('sales_agents')->restrictOnDelete();
            $table->foreignId('coupon_id')->nullable()->constrained('coupons')->nullOnDelete();
            $table->foreignId('order_id')->unique()->constrained('orders')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('payment_reference', 80)->nullable();
            $table->decimal('commission_rate', 5, 2);
            $table->unsignedInteger('basis_amount');
            $table->unsignedInteger('commission_amount');
            $table->string('status', 20)->default('pending');
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('rejection_reason', 255)->nullable();
            $table->foreignId('payout_id')->nullable()->constrained('sales_payouts')->nullOnDelete();
            $table->timestamp('paid_at')->nullable();
            $table->foreignId('reversed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reversed_at')->nullable();
            $table->string('reversal_reason', 255)->nullable();
            $table->timestamps();

            $table->index(['sales_agent_id', 'status']);
            $table->index(['status', 'created_at']);
            $table->index(['coupon_id', 'status']);
            $table->index('payout_id');
        });

        $driver = DB::connection()->getDriverName();

        Schema::table('orders', function (Blueprint $table) use ($driver) {
            if (! Schema::hasColumn('orders', 'original_amount')) {
                $table->unsignedInteger('original_amount')->nullable();
            }
            if (! Schema::hasColumn('orders', 'discount_amount')) {
                $table->unsignedInteger('discount_amount')->default(0);
            }
            if (! Schema::hasColumn('orders', 'coupon_id')) {
                $table->unsignedBigInteger('coupon_id')->nullable();
            }
            if (! Schema::hasColumn('orders', 'coupon_code')) {
                $table->string('coupon_code', 40)->nullable();
            }
            if (! Schema::hasColumn('orders', 'sales_agent_id')) {
                $table->unsignedBigInteger('sales_agent_id')->nullable();
            }

            $table->index('coupon_id');
            $table->index('sales_agent_id');

            if ($driver !== 'sqlite') {
                $table->foreign('coupon_id')->references('id')->on('coupons')->nullOnDelete();
                $table->foreign('sales_agent_id')->references('id')->on('sales_agents')->nullOnDelete();
            }
        });

        DB::table('orders')->whereNull('original_amount')->update([
            'original_amount' => DB::raw('amount'),
        ]);
    }

    public function down(): void
    {
        $driver = DB::connection()->getDriverName();

        if (Schema::hasTable('orders')) {
            Schema::table('orders', function (Blueprint $table) use ($driver) {
                if ($driver !== 'sqlite') {
                    $table->dropForeign(['coupon_id']);
                    $table->dropForeign(['sales_agent_id']);
                }
                $table->dropIndex(['coupon_id']);
                $table->dropIndex(['sales_agent_id']);
                $table->dropColumn(['original_amount', 'discount_amount', 'coupon_id', 'coupon_code', 'sales_agent_id']);
            });
        }

        Schema::dropIfExists('commissions');
        Schema::dropIfExists('coupon_usages');
        Schema::dropIfExists('sales_payouts');
        Schema::dropIfExists('coupons');
        Schema::dropIfExists('sales_agents');
    }
};
