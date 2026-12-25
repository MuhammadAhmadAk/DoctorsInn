<?php

namespace Tests\Feature;

use App\Models\LectureVideo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\Concerns\RbacTestHelpers;
use Tests\TestCase;

class AdminLectureDeletionErrorTest extends TestCase
{
    use RefreshDatabase;
    use RbacTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(LectureVideo::diskName());
    }

    protected function makeReadyLecture($course, $creator, array $overrides = []): LectureVideo
    {
        return $this->makeLecture($course->id, $creator->id, array_merge([
            'status' => 'ready',
            'progress' => 100,
            'original_path' => 'originals/delete-' . uniqid() . '.mp4',
            'processed_at' => now(),
        ], $overrides));
    }

    public function test_successful_deletion_removes_media_and_database_record(): void
    {
        $admin = $this->makeSuperAdmin(['email' => 'delete-success-admin@example.com']);
        $course = $this->makeCourse('delete-success-course', $admin->id);
        $lecture = $this->makeReadyLecture($course, $admin, [
            'original_path' => 'originals/delete-success.mp4',
        ]);
        $disk = Storage::disk(LectureVideo::diskName());
        $disk->put($lecture->original_path, 'original-video');
        $disk->put('hls/' . $lecture->id . '/master.m3u8', '#EXTM3U');

        $this->adminSession($admin)
            ->deleteJson(route('admin.lectures.destroy', $lecture))
            ->assertOk()
            ->assertJson([
                'success' => true,
                'message' => 'Lecture video and all associated media files permanently deleted.',
            ]);

        $this->assertDatabaseMissing('lecture_videos', ['id' => $lecture->id]);
        $disk->assertMissing($lecture->original_path);
        $disk->assertMissing('hls/' . $lecture->id . '/master.m3u8');
    }

    public function test_deletion_failure_returns_safe_message_and_logs_technical_context(): void
    {
        $admin = $this->makeSuperAdmin(['email' => 'delete-failure-admin@example.com']);
        $course = $this->makeCourse('delete-failure-course', $admin->id);
        $lecture = $this->makeReadyLecture($course, $admin, [
            'original_path' => 'originals/delete-failure.mp4',
        ]);
        $disk = Storage::disk(LectureVideo::diskName());
        $disk->put($lecture->original_path, 'original-video');

        Log::spy();
        Storage::shouldReceive('disk')->andThrow(new RuntimeException('INTERNAL_SECRET_MARKER_9f2'));

        $response = $this->adminSession($admin)
            ->deleteJson(route('admin.lectures.destroy', $lecture));

        $response->assertStatus(500)
            ->assertJson([
                'success' => false,
                'message' => 'Unable to delete the lecture video. Please try again or contact support.',
            ]);
        $this->assertStringNotContainsString('INTERNAL_SECRET_MARKER_9f2', $response->getContent());
        $this->assertDatabaseHas('lecture_videos', ['id' => $lecture->id]);

        Log::shouldHaveReceived('error')
            ->once()
            ->withArgs(function (string $message, array $context) use ($lecture, $admin): bool {
                return $message === 'Failed to delete lecture video'
                    && (int) ($context['lecture_video_id'] ?? 0) === $lecture->id
                    && (int) ($context['actor_admin_id'] ?? 0) === $admin->id
                    && ($context['actor_email'] ?? null) === $admin->email
                    && str_contains((string) ($context['error'] ?? ''), 'INTERNAL_SECRET_MARKER_9f2');
            });
    }
}
