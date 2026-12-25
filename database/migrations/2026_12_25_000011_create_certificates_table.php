<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('certificates')) {
            return;
        }

        Schema::create('certificates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('course_id')->nullable()->constrained('courses')->nullOnDelete();
            $table->string('certificate_number', 64)->unique();
            $table->string('student_name', 191);
            $table->string('course_title', 191);
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('issued_at')->useCurrent();
            $table->string('status', 20)->default('valid');
            $table->timestamp('revoked_at')->nullable();
            $table->string('revoked_reason', 191)->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('lectures_total')->default(0);
            $table->unsignedInteger('lectures_completed')->default(0);
            $table->timestamps();

            $table->unique(['user_id', 'course_id'], 'certificates_user_course_unique');
            $table->index(['course_id', 'status'], 'certificates_course_status_idx');
            $table->index('status', 'certificates_status_idx');
            $table->index('issued_at', 'certificates_issued_at_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('certificates');
    }
};
