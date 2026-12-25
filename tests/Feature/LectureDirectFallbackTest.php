<?php

namespace Tests\Feature;

use App\Http\Controllers\Backend\AdminLectureController;
use App\Models\Enrollment;
use App\Models\LectureVideo;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\LectureSubtitleService;
use App\Services\PermissionService;
use App\Services\VideoProcessingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\Concerns\RbacTestHelpers;
use Tests\TestCase;

class LectureDirectFallbackTest extends TestCase
{
    use RefreshDatabase;
    use RbacTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(LectureVideo::diskName());
    }

    protected function makeStudent(string $email, array $overrides = []): User
    {
        return User::factory()->create(array_merge([
            'name' => 'Direct Fallback Student',
            'email' => $email,
            'role' => 'student',
            'is_active' => true,
            'email_verified_at' => now(),
            'password' => 'StudentPass123!',
        ], $overrides));
    }

    protected function enroll(User $student, $course): Enrollment
    {
        $enrollment = Enrollment::create([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'status' => Enrollment::STATUS_ACTIVE,
            'source' => 'manual',
            'enrolled_at' => now(),
        ]);
        Cache::forget('lecture-access:' . $student->id . ':' . $course->id);
        Cache::forget('lecture-access:' . $student->id . ':0');

        return $enrollment;
    }

    protected function bindBinaryStatus(callable $callback): void
    {
        $processor = \Mockery::mock(VideoProcessingService::class)->makePartial();
        $processor->shouldReceive('binaryStatus')->andReturnUsing($callback);
        $this->app->instance(VideoProcessingService::class, $processor);
    }

    protected function bindRecordingController(): object
    {
        $controller = new class(
            $this->app->make(PermissionService::class),
            $this->app->make(LectureSubtitleService::class),
            $this->app->make(AuditLogger::class)
        ) extends AdminLectureController {
            public array $dispatched = [];

            protected function dispatchProcessing(LectureVideo $video): void
            {
                $this->dispatched[] = $video->id;
            }
        };

        $this->app->instance(AdminLectureController::class, $controller);

        return $controller;
    }

    protected function mp4Box(string $type, string $payload): string
    {
        return pack('N', 8 + strlen($payload)) . $type . $payload;
    }

    protected function minimalMp4Bytes(): string
    {
        return $this->mp4Box('ftyp', 'isom' . pack('N', 0x200) . 'isom' . 'mp41' . 'avc1')
            . $this->mp4Box('moov', 'avc1' . str_repeat("\0", 16))
            . $this->mp4Box('mdat', str_repeat("\0", 32));
    }

    protected function minimalWebmBytes(): string
    {
        return "\x1A\x45\xDF\xA3" . "\x42\x82\x84webm" . 'V_VP9' . str_repeat("\0", 32);
    }

    public function test_upload_with_ffmpeg_available_keeps_the_hls_processing_pipeline(): void
    {
        $admin = $this->makeSuperAdmin(['email' => 'ffmpeg-available-admin@example.com']);
        $course = $this->makeCourse('ffmpeg-available-course', $admin->id);
        $recorder = $this->bindRecordingController();
        $this->bindBinaryStatus(fn () => [
            'ffmpeg' => '/usr/bin/ffmpeg',
            'ffprobe' => '/usr/bin/ffprobe',
        ]);

        $response = $this->adminSession($admin)->postJson(route('admin.lectures.store'), [
            'course_id' => $course->id,
            'title' => 'Pipeline lecture',
            'video' => UploadedFile::fake()->createWithContent('lecture.mp4', $this->minimalMp4Bytes()),
        ]);

        $response->assertCreated()
            ->assertJsonPath('ffmpeg_available', true)
            ->assertJsonPath('lecture.status', 'queued')
            ->assertJsonPath('lecture.ready', false)
            ->assertJsonPath('lecture.hls', false);

        $lecture = LectureVideo::findOrFail($response->json('lecture.id'));
        $this->assertSame('queued', $lecture->status);
        $this->assertSame([$lecture->id], $recorder->dispatched);
        Storage::disk(LectureVideo::diskName())->assertExists($lecture->original_path);
    }

    public function test_upload_without_ffmpeg_allows_verified_mp4_and_serves_signed_stream_to_enrolled_student(): void
    {
        $admin = $this->makeSuperAdmin(['email' => 'direct-mp4-admin@example.com']);
        $course = $this->makeCourse('direct-mp4-course', $admin->id);
        $student = $this->makeStudent('direct-mp4-student@example.com');
        $this->enroll($student, $course);
        $recorder = $this->bindRecordingController();
        $this->bindBinaryStatus(fn () => ['ffmpeg' => null, 'ffprobe' => null]);

        $bytes = $this->minimalMp4Bytes();
        $response = $this->adminSession($admin)->postJson(route('admin.lectures.store'), [
            'course_id' => $course->id,
            'title' => 'Direct MP4 lecture',
            'video' => UploadedFile::fake()->createWithContent('valid.mp4', $bytes),
        ]);

        $response->assertCreated()
            ->assertJsonPath('ffmpeg_available', false)
            ->assertJsonPath('lecture.status', 'ready')
            ->assertJsonPath('lecture.ready', true)
            ->assertJsonPath('lecture.hls', false)
            ->assertJsonPath('lecture.type', 'video/mp4')
            ->assertJsonPath('message', 'Video uploaded and is ready to play directly. Install FFmpeg to enable adaptive HLS.');

        $lecture = LectureVideo::findOrFail($response->json('lecture.id'));
        $this->assertSame('video/mp4', $lecture->mime_type);
        $this->assertSame([], $recorder->dispatched);
        $disk = Storage::disk(LectureVideo::diskName());
        $disk->assertExists($lecture->original_path);
        $this->assertSame($bytes, $disk->get($lecture->original_path));
        $this->flushSession();

        $playback = $this->actingAs($student)
            ->postJson(route('student.lectures.url', $lecture))
            ->assertOk()
            ->assertJsonPath('ready', true)
            ->assertJsonPath('type', 'video/mp4');

        $streamUrl = $playback->json('url');
        $this->assertStringContainsString('/media/lectures/' . $lecture->id . '/source', $streamUrl);

        $stream = $this->actingAs($student)->get($streamUrl);
        $stream->assertOk();
        $stream->assertHeader('content-type', 'video/mp4');
        $stream->assertHeader('accept-ranges', 'bytes');

        $outsider = $this->makeStudent('direct-mp4-outsider@example.com');
        $this->actingAs($outsider)
            ->postJson(route('student.lectures.url', $lecture))
            ->assertForbidden();
    }

    public function test_upload_without_ffmpeg_allows_verified_webm_direct_playback(): void
    {
        $admin = $this->makeSuperAdmin(['email' => 'direct-webm-admin@example.com']);
        $course = $this->makeCourse('direct-webm-course', $admin->id);
        $recorder = $this->bindRecordingController();
        $this->bindBinaryStatus(fn () => ['ffmpeg' => null, 'ffprobe' => null]);

        $response = $this->adminSession($admin)->postJson(route('admin.lectures.store'), [
            'course_id' => $course->id,
            'title' => 'Direct WebM lecture',
            'video' => UploadedFile::fake()->createWithContent('lesson.webm', $this->minimalWebmBytes()),
        ]);

        $response->assertCreated()
            ->assertJsonPath('ffmpeg_available', false)
            ->assertJsonPath('lecture.status', 'ready')
            ->assertJsonPath('lecture.ready', true)
            ->assertJsonPath('lecture.type', 'video/webm');

        $lecture = LectureVideo::findOrFail($response->json('lecture.id'));
        $this->assertSame('video/webm', $lecture->mime_type);
        $this->assertSame([], $recorder->dispatched);
    }

    public function test_upload_without_ffmpeg_fails_closed_for_unsupported_containers(): void
    {
        $admin = $this->makeSuperAdmin(['email' => 'unsupported-container-admin@example.com']);
        $course = $this->makeCourse('unsupported-container-course', $admin->id);
        $student = $this->makeStudent('unsupported-container-student@example.com');
        $this->enroll($student, $course);
        $recorder = $this->bindRecordingController();
        $this->bindBinaryStatus(fn () => ['ffmpeg' => null, 'ffprobe' => null]);

        $cases = [
            ['clip.mov', 'video/quicktime'],
            ['clip.mkv', 'video/x-matroska'],
            ['clip.avi', 'video/x-msvideo'],
            ['clip.qt', 'video/quicktime'],
        ];

        foreach ($cases as [$filename, $mime]) {
            $response = $this->adminSession($admin)->postJson(route('admin.lectures.store'), [
                'course_id' => $course->id,
                'title' => 'Unsupported ' . $filename,
                'video' => UploadedFile::fake()->create($filename, 64, $mime),
            ]);

            $response->assertCreated()
                ->assertJsonPath('ffmpeg_available', false)
                ->assertJsonPath('lecture.status', 'failed')
                ->assertJsonPath('lecture.ready', false)
                ->assertJsonPath('lecture.hls', false);

            $this->assertNotEmpty($response->json('lecture.error'));

            $lecture = LectureVideo::findOrFail($response->json('lecture.id'));
            $this->assertSame('failed', $lecture->status);
            $this->assertSame([], $recorder->dispatched);
            Storage::disk(LectureVideo::diskName())->assertExists($lecture->original_path);

            $this->flushSession();
            $this->actingAs($student)
                ->postJson(route('student.lectures.url', $lecture))
                ->assertStatus(409)
                ->assertJsonPath('ready', false);

            $signed = URL::temporarySignedRoute('lectures.original', now()->addMinutes(5), ['video' => $lecture->id]);
            $this->actingAs($student)->get($signed)->assertNotFound();

            $this->adminSession($admin)
                ->getJson(route('admin.lectures.preview', $lecture))
                ->assertStatus(409)
                ->assertJsonPath('ready', false);
        }
    }

    public function test_upload_without_ffmpeg_rejects_invalid_or_unverifiable_metadata(): void
    {
        $admin = $this->makeSuperAdmin(['email' => 'invalid-metadata-admin@example.com']);
        $course = $this->makeCourse('invalid-metadata-course', $admin->id);
        $recorder = $this->bindRecordingController();
        $this->bindBinaryStatus(fn () => ['ffmpeg' => null, 'ffprobe' => null]);

        $validFtyp = $this->mp4Box('ftyp', 'isom' . pack('N', 0x200) . 'isom' . 'mp41');
        $quicktimeFtyp = $this->mp4Box('ftyp', 'qt  ' . pack('N', 0x200) . 'qt  ');
        $cases = [
            'tiny.mp4' => 'tiny1234',
            'garbage.mp4' => 'not-an-mp4-' . str_repeat('x', 256),
            'no-moov.mp4' => $validFtyp . $this->mp4Box('mdat', str_repeat("\0", 32)),
            'quicktime-as-mp4.mp4' => $quicktimeFtyp
                . $this->mp4Box('moov', 'avc1' . str_repeat("\0", 16))
                . $this->mp4Box('mdat', str_repeat("\0", 32)),
            'matroska-as-webm.webm' => "\x1A\x45\xDF\xA3" . "\x42\x82\x88matroska" . 'V_VP9' . str_repeat("\0", 32),
        ];

        foreach ($cases as $filename => $content) {
            $response = $this->adminSession($admin)->postJson(route('admin.lectures.store'), [
                'course_id' => $course->id,
                'title' => 'Invalid ' . $filename,
                'video' => UploadedFile::fake()->createWithContent($filename, $content),
            ]);

            $response->assertCreated()
                ->assertJsonPath('ffmpeg_available', false)
                ->assertJsonPath('lecture.status', 'failed')
                ->assertJsonPath('lecture.ready', false)
                ->assertJsonPath('lecture.hls', false);

            $this->assertNotEmpty($response->json('lecture.error'));
            $this->assertSame([], $recorder->dispatched);

            $lecture = LectureVideo::findOrFail($response->json('lecture.id'));
            $this->assertSame('failed', $lecture->status);
            Storage::disk(LectureVideo::diskName())->assertExists($lecture->original_path);
        }
    }

    public function test_failed_fallback_stays_failed_without_ffmpeg_and_can_retry_or_be_deleted_afterwards(): void
    {
        $admin = $this->makeSuperAdmin(['email' => 'fallback-retry-admin@example.com']);
        $course = $this->makeCourse('fallback-retry-course', $admin->id);
        $recorder = $this->bindRecordingController();

        $available = false;
        $this->bindBinaryStatus(function () use (&$available) {
            return $available
                ? ['ffmpeg' => '/usr/bin/ffmpeg', 'ffprobe' => '/usr/bin/ffprobe']
                : ['ffmpeg' => null, 'ffprobe' => null];
        });

        $upload = $this->adminSession($admin)->postJson(route('admin.lectures.store'), [
            'course_id' => $course->id,
            'title' => 'Retryable invalid lecture',
            'video' => UploadedFile::fake()->createWithContent('broken.mp4', 'garbage-video-data-' . str_repeat('z', 128)),
        ])->assertCreated()->assertJsonPath('lecture.status', 'failed');

        $lecture = LectureVideo::findOrFail($upload->json('lecture.id'));
        $disk = Storage::disk(LectureVideo::diskName());
        $disk->assertExists($lecture->original_path);

        $this->adminSession($admin)
            ->postJson(route('admin.lectures.retry', $lecture))
            ->assertStatus(422);

        $lecture->refresh();
        $this->assertSame('failed', $lecture->status);
        $this->assertNotEmpty($lecture->error_message);
        $this->assertSame([], $recorder->dispatched);

        $available = true;

        $this->adminSession($admin)
            ->postJson(route('admin.lectures.retry', $lecture))
            ->assertOk()
            ->assertJsonPath('lecture.status', 'queued')
            ->assertJsonPath('lecture.ready', false)
            ->assertJsonPath('lecture.error', null);

        $lecture->refresh();
        $this->assertSame('queued', $lecture->status);
        $this->assertSame([$lecture->id], $recorder->dispatched);

        $available = false;

        $failedUpload = $this->adminSession($admin)->postJson(route('admin.lectures.store'), [
            'course_id' => $course->id,
            'title' => 'Delete failed lecture',
            'video' => UploadedFile::fake()->createWithContent('delete-broken.mp4', 'garbage-video-data-' . str_repeat('y', 128)),
        ])->assertCreated()->assertJsonPath('lecture.status', 'failed');

        $failedLecture = LectureVideo::findOrFail($failedUpload->json('lecture.id'));
        $disk->assertExists($failedLecture->original_path);

        $this->adminSession($admin)
            ->deleteJson(route('admin.lectures.destroy', $failedLecture))
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseMissing('lecture_videos', ['id' => $failedLecture->id]);
        $disk->assertMissing($failedLecture->original_path);
    }
}
