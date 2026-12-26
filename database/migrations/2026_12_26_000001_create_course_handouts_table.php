<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('course_handouts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('course_id')->constrained('courses')->cascadeOnDelete();
            $table->string('file_name');
            $table->string('disk', 32)->default('learning');
            $table->string('path');
            $table->string('original_name')->nullable();
            $table->string('mime', 120)->nullable();
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['course_id', 'file_name']);
            $table->index('file_name');
        });

        $this->backfillFromCurricula();
    }

    public function down(): void
    {
        Schema::dropIfExists('course_handouts');
    }

    private function backfillFromCurricula(): void
    {
        $pattern = '/^[A-Za-z0-9][A-Za-z0-9._-]*\.(pdf|docx?|pptx?|zip)$/i';
        $now = now();

        DB::table('courses')->select('id', 'curriculum')->orderBy('id')->chunkById(100, function ($courses) use ($pattern, $now) {
            foreach ($courses as $course) {
                $curriculum = json_decode((string) $course->curriculum, true);
                if (! is_array($curriculum)) {
                    continue;
                }

                $files = [];
                $walk = function ($value) use (&$walk, &$files, $pattern) {
                    if (is_array($value)) {
                        foreach ($value as $item) {
                            $walk($item);
                        }
                        return;
                    }

                    if (! is_string($value)) {
                        return;
                    }

                    if (! preg_match('~(?:course-handouts/|course-handout/|uploads/courses/handouts/)([^"\'?#\s]+)~i', $value, $match)) {
                        return;
                    }

                    $name = basename(str_replace('\\', '/', $match[1]));
                    if (preg_match($pattern, $name)) {
                        $files[$name] = true;
                    }
                };
                $walk($curriculum);

                foreach (array_keys($files) as $fileName) {
                    $privatePath = storage_path('app/learning/handouts/' . $fileName);
                    $legacyPath = public_path('uploads/courses/handouts/' . $fileName);
                    $disk = null;
                    $path = null;
                    $size = null;

                    if (is_file($privatePath)) {
                        $disk = 'learning';
                        $path = 'handouts/' . $fileName;
                        $size = filesize($privatePath);
                    } elseif (is_file($legacyPath)) {
                        $disk = 'legacy';
                        $path = 'uploads/courses/handouts/' . $fileName;
                        $size = filesize($legacyPath);
                    }

                    if (! $disk || ! $path) {
                        continue;
                    }

                    DB::table('course_handouts')->insertOrIgnore([
                        'course_id' => $course->id,
                        'file_name' => $fileName,
                        'disk' => $disk,
                        'path' => $path,
                        'original_name' => $fileName,
                        'mime' => null,
                        'size_bytes' => $size !== false ? (int) $size : null,
                        'uploaded_by' => null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            }
        });
    }
};
