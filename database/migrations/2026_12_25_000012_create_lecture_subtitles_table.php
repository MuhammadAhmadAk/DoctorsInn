<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('lecture_subtitles')) {
            return;
        }

        Schema::create('lecture_subtitles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lecture_video_id')->constrained('lecture_videos')->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('language_code', 12);
            $table->string('language_label', 80);
            $table->string('original_filename', 255)->nullable();
            $table->string('file_path', 500);
            $table->string('source_format', 8)->default('vtt');
            $table->unsignedBigInteger('size_bytes')->default(0);
            $table->timestamps();

            $table->unique(['lecture_video_id', 'language_code'], 'lecture_subtitles_lecture_language_unique');
            $table->index('file_path', 'lecture_subtitles_file_path_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lecture_subtitles');
    }
};
