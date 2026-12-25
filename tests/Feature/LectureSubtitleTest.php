<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\LectureSubtitle;
use App\Models\LectureVideo;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\Concerns\RbacTestHelpers;
use Tests\TestCase;

class LectureSubtitleTest extends TestCase
{
    use RefreshDatabase;
    use RbacTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(LectureVideo::diskName());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function makeStudent(string $email, array $overrides = []): User
    {
        return User::factory()->create(array_merge([
            'name' => 'Subtitle Student',
            'email' => $email,
            'role' => 'student',
            'is_active' => true,
            'email_verified_at' => now(),
            'password' => 'StudentPass123!',
        ], $overrides));
    }

    protected function makeReadyLecture(Course $course, User $creator, array $overrides = []): LectureVideo
    {
        return $this->makeLecture($course->id, $creator->id, array_merge([
            'status' => 'ready',
            'progress' => 100,
            'original_path' => 'originals/lecture-' . uniqid() . '.mp4',
            'processed_at' => now(),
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

    protected function validVtt(string $text = 'Hello world'): string
    {
        return "WEBVTT\n\n1\n00:00:00.000 --> 00:00:02.500\n" . $text . "\n\n2\n00:00:03.000 --> 00:00:05.000\nSecond line\n";
    }

    protected function validSrt(string $text = 'Urdu line'): string
    {
        return "1\n00:00:01,000 --> 00:00:03,500\n" . $text . "\n\n2\n00:00:04,000 --> 00:00:06,000\nSecond line\n";
    }

    protected function vttUpload(string $filename, string $content): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($filename, $content);
    }

    protected function adminUpload(User $admin, string $uri, array $data)
    {
        return $this->adminSession($admin)
            ->withHeaders(['Accept' => 'application/json'])
            ->post($uri, $data);
    }

    public function test_admin_can_add_vtt_and_srt_tracks_and_student_receives_signed_playback_tracks(): void
    {
        Carbon::setTestNow('2026-12-25 10:00:00');
        $admin = $this->makeSuperAdmin(['email' => 'subtitle-admin@example.com']);
        $student = $this->makeStudent('subtitle-student@example.com');
        $course = $this->makeCourse('subtitle-course', $admin->id, ['title' => 'Subtitle Course']);
        $lecture = $this->makeReadyLecture($course, $admin);
        $this->enroll($student, $course);

        $vttResponse = $this->adminUpload($admin, route('admin.lectures.subtitles.store', $lecture), [
            'language_code' => 'EN',
            'language_label' => 'English',
            'file' => $this->vttUpload('english.vtt', $this->validVtt('Hello <b>world</b>')),
        ]);
        $vttResponse->assertCreated();
        $vttResponse->assertJsonPath('subtitle.language_code', 'en');
        $vttResponse->assertJsonPath('subtitle.language_label', 'English');
        $vttResponse->assertJsonPath('subtitle.source_format', 'vtt');
        $vttResponse->assertJsonCount(1, 'subtitles');

        $english = LectureSubtitle::where('lecture_video_id', $lecture->id)->where('language_code', 'en')->firstOrFail();
        $this->assertSame($admin->id, (int) $english->created_by);
        $this->assertSame('english.vtt', $english->original_filename);
        $this->assertSame('vtt', $english->source_format);
        $this->assertGreaterThan(0, $english->size_bytes);
        $this->assertMatchesRegularExpression('#^subtitles/' . $lecture->id . '/[A-Za-z0-9-]+\.vtt$#', $english->file_path);
        Storage::disk(LectureVideo::diskName())->assertExists($english->file_path);
        $stored = Storage::disk(LectureVideo::diskName())->get($english->file_path);
        $this->assertStringStartsWith("WEBVTT\n\n", $stored);
        $this->assertStringContainsString("00:00:00.000 --> 00:00:02.500\nHello <b>world</b>", $stored);

        $srtResponse = $this->adminUpload($admin, route('admin.lectures.subtitles.store', $lecture), [
            'language_code' => 'UR',
            'language_label' => 'Urdu',
            'file' => $this->vttUpload('urdu.srt', $this->validSrt()),
        ]);
        $srtResponse->assertCreated();
        $srtResponse->assertJsonPath('subtitle.language_code', 'ur');
        $srtResponse->assertJsonPath('subtitle.source_format', 'srt');

        $urdu = LectureSubtitle::where('lecture_video_id', $lecture->id)->where('language_code', 'ur')->firstOrFail();
        $converted = Storage::disk(LectureVideo::diskName())->get($urdu->file_path);
        $this->assertStringStartsWith("WEBVTT\n\n", $converted);
        $this->assertStringContainsString("00:00:01.000 --> 00:00:03.500\nUrdu line", $converted);
        $this->assertStringNotContainsString(',000', $converted);

        // The studio status endpoint exposes current tracks for the modal.
        $status = $this->adminSession($admin)->getJson(route('admin.lectures.status', $lecture));
        $status->assertOk();
        $status->assertJsonCount(2, 'subtitles');

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'lecture.subtitle.created',
            'target_type' => 'LectureSubtitle',
            'target_id' => $english->id,
            'actor_admin_id' => $admin->id,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'lecture.subtitle.created',
            'target_type' => 'LectureSubtitle',
            'target_id' => $urdu->id,
            'actor_admin_id' => $admin->id,
        ]);

        // Duplicate language code on the same lecture is rejected.
        $duplicate = $this->adminUpload($admin, route('admin.lectures.subtitles.store', $lecture), [
            'language_code' => 'en',
            'language_label' => 'English duplicate',
            'file' => $this->vttUpload('duplicate.vtt', $this->validVtt()),
        ]);
        $duplicate->assertStatus(422)->assertJsonValidationErrors('language_code');
        $this->assertSame(2, LectureSubtitle::where('lecture_video_id', $lecture->id)->count());

        // Student playback response includes only signed subtitle URLs and the files stream safely.
        $this->flushSession();
        $playback = $this->actingAs($student)->postJson(route('student.lectures.url', $lecture));
        $playback->assertOk();
        $playback->assertJsonPath('ready', true);
        $playback->assertJsonCount(2, 'subtitles');
        $tracks = $playback->json('subtitles');
        $this->assertSame(['English', 'Urdu'], array_column($tracks, 'language_label'));
        foreach ($tracks as $track) {
            $this->assertSame('text/vtt', $track['type']);
            $this->assertStringContainsString('/media/lectures/' . $lecture->id . '/subtitles/', $track['src']);
            $this->assertStringContainsString('signature=', $track['src']);
        }

        $stream = $this->actingAs($student)->get($tracks[0]['src']);
        $stream->assertOk();
        $this->assertSame('text/vtt; charset=UTF-8', $stream->headers->get('Content-Type'));
        $this->assertSame('nosniff', $stream->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('no-store', (string) $stream->headers->get('Cache-Control'));
        $this->assertStringContainsString('Hello <b>world</b>', $stream->getContent());

        // Admin preview response also exposes signed tracks for the studio preview.
        $preview = $this->adminSession($admin)->getJson(route('admin.lectures.preview', $lecture));
        $preview->assertOk()->assertJsonCount(2, 'subtitles');
    }

    public function test_subtitle_validation_rejects_executables_html_scripts_bad_encoding_and_invalid_formats(): void
    {
        $admin = $this->makeSuperAdmin(['email' => 'validate-admin@example.com']);
        $course = $this->makeCourse('validate-course', $admin->id);
        $lecture = $this->makeReadyLecture($course, $admin);

        $cases = [
            'wrong extension' => ['notes.txt', $this->validVtt()],
            'empty file' => ['empty.vtt', ''],
            'windows executable' => ['evil.vtt', "MZ\x90\x00\x03\x00\x00\x00"],
            'pdf payload' => ['evil.vtt', "%PDF-1.7\n1 0 obj\n<<>>\nendobj\n"],
            'html document' => ['evil.vtt', '<!DOCTYPE html><html><body><script>alert(1)</script></body></html>'],
            'script cue' => ['evil.vtt', $this->validVtt('<script>alert(1)</script>')],
            'image cue' => ['evil.vtt', $this->validVtt('<img src=x onerror=alert(1)>')],
            'javascript cue' => ['evil.vtt', $this->validVtt('javascript:alert(1)')],
            'control characters' => ['evil.vtt', "WEBVTT\n\n00:00:00.000 --> 00:00:02.000\nBad\x01text"],
            'invalid utf8' => ['evil.vtt', "WEBVTT\n\n00:00:00.000 --> 00:00:02.000\n\xC3\x28"],
            'missing vtt header' => ['missing.vtt', "1\n00:00:00,000 --> 00:00:02,000\nNot a VTT file"],
            'bad cue range' => ['range.vtt', "WEBVTT\n\n00:00:05.000 --> 00:00:02.000\nBackwards"],
            'style block' => ['style.vtt', "WEBVTT\n\nSTYLE\n::cue { color: red }\n\n00:00:00.000 --> 00:00:02.000\nHello"],
            'srt mislabeled as vtt' => ['bad.srt', $this->validVtt()],
            'no cue text' => ['notext.vtt', "WEBVTT\n\n00:00:00.000 --> 00:00:02.000\n"],
        ];

        foreach ($cases as $label => [$filename, $content]) {
            $response = $this->adminUpload($admin, route('admin.lectures.subtitles.store', $lecture), [
                'language_code' => 'en',
                'language_label' => 'English',
                'file' => $this->vttUpload($filename, $content),
            ]);
            $response->assertStatus(422, $label)->assertJsonValidationErrors('file');
        }

        $this->assertSame(0, LectureSubtitle::count());
        $this->assertSame([], Storage::disk(LectureVideo::diskName())->allFiles());

        // Language code/label validation.
        $badCode = $this->adminUpload($admin, route('admin.lectures.subtitles.store', $lecture), [
            'language_code' => 'english!',
            'language_label' => 'English',
            'file' => $this->vttUpload('english.vtt', $this->validVtt()),
        ]);
        $badCode->assertStatus(422)->assertJsonValidationErrors('language_code');

        $badLabel = $this->adminUpload($admin, route('admin.lectures.subtitles.store', $lecture), [
            'language_code' => 'en',
            'language_label' => str_repeat('A', 81),
            'file' => $this->vttUpload('english.vtt', $this->validVtt()),
        ]);
        $badLabel->assertStatus(422)->assertJsonValidationErrors('language_label');

        // Size cap.
        config(['video.subtitle_max_kb' => 16]);
        $oversized = $this->adminUpload($admin, route('admin.lectures.subtitles.store', $lecture), [
            'language_code' => 'en',
            'language_label' => 'English',
            'file' => $this->vttUpload('big.vtt', $this->validVtt(str_repeat('A', 17 * 1024))),
        ]);
        $oversized->assertStatus(422)->assertJsonValidationErrors('file');
        config(['video.subtitle_max_kb' => 512]);

        // Cue count limit.
        config(['video.subtitle_max_cues' => 2]);
        $tooManyCues = "WEBVTT\n\n00:00:00.000 --> 00:00:01.000\nOne\n\n00:00:01.000 --> 00:00:02.000\nTwo\n\n00:00:02.000 --> 00:00:03.000\nThree\n";
        $cuesResponse = $this->adminUpload($admin, route('admin.lectures.subtitles.store', $lecture), [
            'language_code' => 'en',
            'language_label' => 'English',
            'file' => $this->vttUpload('cues.vtt', $tooManyCues),
        ]);
        $cuesResponse->assertStatus(422)->assertJsonValidationErrors('file');
        config(['video.subtitle_max_cues' => 5000]);

        $this->assertSame(0, LectureSubtitle::count());
        $this->assertSame([], Storage::disk(LectureVideo::diskName())->allFiles());
    }

    public function test_editing_replacing_and_removing_subtitles_only_cleans_their_own_dedicated_files(): void
    {
        $admin = $this->makeSuperAdmin(['email' => 'cleanup-admin@example.com']);
        $course = $this->makeCourse('cleanup-course', $admin->id);
        $lectureA = $this->makeReadyLecture($course, $admin);
        $lectureB = $this->makeReadyLecture($course, $admin);
        $disk = Storage::disk(LectureVideo::diskName());

        $disk->put('originals/a.mp4', 'original-a');
        $disk->put('hls/' . $lectureA->id . '/master.m3u8', '#EXTM3U');
        $disk->put('originals/b.mp4', 'original-b');
        $disk->put('hls/' . $lectureB->id . '/master.m3u8', '#EXTM3U');

        $english = $this->adminUpload($admin, route('admin.lectures.subtitles.store', $lectureA), [
            'language_code' => 'en',
            'language_label' => 'English',
            'file' => $this->vttUpload('english.vtt', $this->validVtt('First English')),
        ])->assertCreated()->json('subtitle');
        $urdu = $this->adminUpload($admin, route('admin.lectures.subtitles.store', $lectureA), [
            'language_code' => 'ur',
            'language_label' => 'Urdu',
            'file' => $this->vttUpload('urdu.srt', $this->validSrt()),
        ])->assertCreated()->json('subtitle');
        $otherCourseTrack = $this->adminUpload($admin, route('admin.lectures.subtitles.store', $lectureB), [
            'language_code' => 'en',
            'language_label' => 'English',
            'file' => $this->vttUpload('b.vtt', $this->validVtt('Lecture B')),
        ])->assertCreated()->json('subtitle');

        $englishRow = LectureSubtitle::findOrFail($english['id']);
        $urduRow = LectureSubtitle::findOrFail($urdu['id']);
        $otherRow = LectureSubtitle::findOrFail($otherCourseTrack['id']);
        $oldEnglishPath = $englishRow->file_path;

        // Metadata-only edit keeps the existing file.
        $metadata = $this->adminSession($admin)->putJson(
            route('admin.lectures.subtitles.update', [$lectureA, $englishRow]),
            ['language_code' => 'en-US', 'language_label' => 'English (US)']
        );
        $metadata->assertOk();
        $metadata->assertJsonPath('subtitle.language_code', 'en-us');
        $metadata->assertJsonPath('subtitle.language_label', 'English (US)');
        $this->assertSame($oldEnglishPath, $englishRow->fresh()->file_path);
        $disk->assertExists($oldEnglishPath);

        // Language conflict with another track is rejected without changing anything.
        $conflict = $this->adminSession($admin)->putJson(
            route('admin.lectures.subtitles.update', [$lectureA, $englishRow]),
            ['language_code' => 'ur', 'language_label' => 'English (US)']
        );
        $conflict->assertStatus(422)->assertJsonValidationErrors('language_code');
        $this->assertSame($oldEnglishPath, $englishRow->fresh()->file_path);

        // Replacing the file writes a new dedicated path and removes only the old dedication file.
        $replace = $this->adminUpload($admin, route('admin.lectures.subtitles.update', [$lectureA, $englishRow]), [
            'language_code' => 'en-us',
            'language_label' => 'English (US)',
            'file' => $this->vttUpload('english-v2.srt', $this->validSrt('Replaced English')),
        ]);
        $replace->assertOk();
        $replace->assertJsonPath('subtitle.source_format', 'srt');
        $updatedEnglish = $englishRow->fresh();
        $this->assertNotSame($oldEnglishPath, $updatedEnglish->file_path);
        $disk->assertMissing($oldEnglishPath);
        $disk->assertExists($updatedEnglish->file_path);
        $this->assertStringContainsString('Replaced English', $disk->get($updatedEnglish->file_path));
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'lecture.subtitle.replaced',
            'target_type' => 'LectureSubtitle',
            'target_id' => $englishRow->id,
        ]);

        // Unrelated lecture/subtitle/original/HLS files survive replacement.
        $disk->assertExists($urduRow->file_path);
        $disk->assertExists($otherRow->file_path);
        $disk->assertExists('originals/a.mp4');
        $disk->assertExists('originals/b.mp4');
        $disk->assertExists('hls/' . $lectureA->id . '/master.m3u8');
        $disk->assertExists('hls/' . $lectureB->id . '/master.m3u8');

        // Removing one track deletes only its own file.
        $removeEnglish = $this->adminSession($admin)->deleteJson(
            route('admin.lectures.subtitles.destroy', [$lectureA, $englishRow])
        );
        $removeEnglish->assertOk();
        $disk->assertMissing($updatedEnglish->file_path);
        $disk->assertExists($urduRow->file_path);
        $disk->assertExists($otherRow->file_path);
        $disk->assertExists('originals/a.mp4');
        $this->assertDatabaseMissing('lecture_subtitles', ['id' => $englishRow->id]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'lecture.subtitle.deleted',
            'target_type' => 'LectureSubtitle',
            'target_id' => $englishRow->id,
        ]);

        // Removing the final own track cleans up the empty dedicated directory.
        $removeUrdu = $this->adminSession($admin)->deleteJson(
            route('admin.lectures.subtitles.destroy', [$lectureA, $urduRow])
        );
        $removeUrdu->assertOk();
        $disk->assertMissing($urduRow->file_path);
        $this->assertFalse($disk->exists('subtitles/' . $lectureA->id));
        $disk->assertExists($otherRow->file_path);
        $disk->assertExists('originals/a.mp4');
        $disk->assertExists('hls/' . $lectureA->id . '/master.m3u8');
    }

    public function test_deleting_a_lecture_removes_only_its_subtitles_and_keeps_other_media(): void
    {
        $admin = $this->makeSuperAdmin(['email' => 'lecture-delete-admin@example.com']);
        $course = $this->makeCourse('lecture-delete-course', $admin->id);
        $lectureA = $this->makeReadyLecture($course, $admin, ['original_path' => 'originals/delete-a.mp4']);
        $lectureB = $this->makeReadyLecture($course, $admin, ['original_path' => 'originals/keep-b.mp4']);
        $disk = Storage::disk(LectureVideo::diskName());
        $disk->put('originals/delete-a.mp4', 'a');
        $disk->put('originals/keep-b.mp4', 'b');
        $disk->put('hls/' . $lectureA->id . '/master.m3u8', '#EXTM3U');
        $disk->put('hls/' . $lectureB->id . '/master.m3u8', '#EXTM3U');

        $trackA = $this->adminUpload($admin, route('admin.lectures.subtitles.store', $lectureA), [
            'language_code' => 'en',
            'language_label' => 'English',
            'file' => $this->vttUpload('a.vtt', $this->validVtt()),
        ])->assertCreated()->json('subtitle');
        $trackB = $this->adminUpload($admin, route('admin.lectures.subtitles.store', $lectureB), [
            'language_code' => 'en',
            'language_label' => 'English',
            'file' => $this->vttUpload('b.vtt', $this->validVtt()),
        ])->assertCreated()->json('subtitle');

        $rowA = LectureSubtitle::findOrFail($trackA['id']);
        $rowB = LectureSubtitle::findOrFail($trackB['id']);

        $this->adminSession($admin)
            ->deleteJson(route('admin.lectures.destroy', $lectureA))
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertDatabaseMissing('lecture_subtitles', ['id' => $rowA->id]);
        $this->assertDatabaseHas('lecture_subtitles', ['id' => $rowB->id]);
        $disk->assertMissing($rowA->file_path);
        $disk->assertExists($rowB->file_path);
        $disk->assertMissing('originals/delete-a.mp4');
        $disk->assertExists('originals/keep-b.mp4');
        $disk->assertExists('hls/' . $lectureB->id . '/master.m3u8');
        $this->assertNotNull($lectureB->fresh());
    }

    public function test_rbac_scope_and_permissions_are_enforced_for_subtitle_management(): void
    {
        $this->makeCustomRole('subtitle_manager', [
            'courses.view', 'courses.edit', 'courses.delete',
        ], ['data_scope' => 'own']);
        $owner = $this->makeStaff('subtitle_manager', ['email' => 'subtitle-owner@example.com']);
        $other = $this->makeStaff('subtitle_manager', ['email' => 'subtitle-other@example.com']);

        $ownCourse = $this->makeCourse('subtitle-own', $owner->id);
        $otherCourse = $this->makeCourse('subtitle-other', $other->id);
        $legacyCourse = $this->makeCourse('subtitle-legacy', null);
        $ownLecture = $this->makeReadyLecture($ownCourse, $owner);
        $otherLecture = $this->makeReadyLecture($otherCourse, $other);
        $legacyLecture = $this->makeReadyLecture($legacyCourse, $other);

        $ownTrack = $this->adminUpload($owner, route('admin.lectures.subtitles.store', $ownLecture), [
            'language_code' => 'en',
            'language_label' => 'English',
            'file' => $this->vttUpload('own.vtt', $this->validVtt()),
        ]);
        $ownTrack->assertCreated();
        $ownRow = LectureSubtitle::findOrFail($ownTrack->json('subtitle.id'));

        foreach ([$otherLecture, $legacyLecture] as $lecture) {
            $this->adminUpload($owner, route('admin.lectures.subtitles.store', $lecture), [
                'language_code' => 'en',
                'language_label' => 'English',
                'file' => $this->vttUpload('blocked.vtt', $this->validVtt()),
            ])->assertForbidden();
        }

        $otherTrack = LectureSubtitle::create([
            'lecture_video_id' => $otherLecture->id,
            'created_by' => $other->id,
            'language_code' => 'ur',
            'language_label' => 'Urdu',
            'original_filename' => 'other.srt',
            'file_path' => 'subtitles/' . $otherLecture->id . '/other.vtt',
            'source_format' => 'srt',
            'size_bytes' => 10,
        ]);
        Storage::disk(LectureVideo::diskName())->put($otherTrack->file_path, "WEBVTT\n\n00:00:00.000 --> 00:00:01.000\nHi\n");

        $this->adminSession($owner)->putJson(
            route('admin.lectures.subtitles.update', [$otherLecture, $otherTrack]),
            ['language_code' => 'ur', 'language_label' => 'Hijacked']
        )->assertForbidden();
        $this->adminSession($owner)->deleteJson(
            route('admin.lectures.subtitles.destroy', [$otherLecture, $otherTrack])
        )->assertForbidden();
        $this->adminSession($owner)->getJson(route('admin.lectures.preview', $otherLecture))->assertForbidden();
        $this->assertSame('Urdu', $otherTrack->fresh()->language_label);

        // Cross-lecture subtitle ids cannot be managed through an owned lecture either.
        $this->adminSession($owner)->deleteJson(
            route('admin.lectures.subtitles.destroy', [$ownLecture, $otherTrack])
        )->assertNotFound();

        $this->adminSession($owner)
            ->from(route('admin.courses.edit', $ownCourse->slug))
            ->deleteJson(route('admin.lectures.subtitles.destroy', [$ownLecture, $ownRow]))
            ->assertOk();
        $this->assertDatabaseMissing('lecture_subtitles', ['id' => $ownRow->id]);

        // A view-only role cannot mutate subtitles.
        $this->makeCustomRole('subtitle_viewer', ['courses.view']);
        $viewer = $this->makeStaff('subtitle_viewer', ['email' => 'subtitle-viewer@example.com']);
        $this->adminUpload($viewer, route('admin.lectures.subtitles.store', $otherLecture), [
            'language_code' => 'fr',
            'language_label' => 'French',
            'file' => $this->vttUpload('viewer.vtt', $this->validVtt()),
        ])->assertForbidden();
        $this->adminSession($viewer)->deleteJson(
            route('admin.lectures.subtitles.destroy', [$otherLecture, $otherTrack])
        )->assertForbidden();
        $this->assertDatabaseHas('lecture_subtitles', ['id' => $otherTrack->id]);
    }

    public function test_signed_subtitle_stream_requires_signature_lecture_access_matching_ids_and_active_enrollment(): void
    {
        Carbon::setTestNow('2026-12-25 10:00:00');
        $admin = $this->makeSuperAdmin(['email' => 'stream-admin@example.com']);
        $student = $this->makeStudent('stream-student@example.com');
        $otherStudent = $this->makeStudent('no-access-student@example.com');
        $course = $this->makeCourse('stream-course', $admin->id);
        $lecture = $this->makeReadyLecture($course, $admin, ['original_path' => 'originals/stream.mp4']);
        $otherLecture = $this->makeReadyLecture($course, $admin, ['original_path' => 'originals/stream-2.mp4']);
        $enrollment = $this->enroll($student, $course);

        $track = $this->adminUpload($admin, route('admin.lectures.subtitles.store', $lecture), [
            'language_code' => 'en',
            'language_label' => 'English',
            'file' => $this->vttUpload('english.vtt', $this->validVtt('Signed subtitle')),
        ])->assertCreated()->json('subtitle');

        $subtitle = LectureSubtitle::findOrFail($track['id']);
        $this->flushSession();
        $playback = $this->actingAs($student)->postJson(route('student.lectures.url', $lecture));
        $playback->assertOk();
        $signedUrl = $playback->json('subtitles.0.src');

        // Unsigned and tampered URLs are rejected by the signed middleware.
        $this->actingAs($student)->get(route('lectures.subtitle', [$lecture, $subtitle]))->assertForbidden();
        $tampered = preg_replace('/signature=[a-f0-9]+/i', 'signature=deadbeef', $signedUrl);
        $this->actingAs($student)->get($tampered)->assertForbidden();

        // A valid signature does not bypass current enrollment access checks.
        $this->actingAs($otherStudent)->get($signedUrl)->assertForbidden();

        // Expired signatures are rejected.
        $expired = URL::temporarySignedRoute('lectures.subtitle', now()->subMinute(), [
            'video' => $lecture->id,
            'subtitle' => $subtitle->id,
        ]);
        $this->actingAs($student)->get($expired)->assertForbidden();

        // A subtitle cannot be requested through a different lecture's route.
        $mismatch = URL::temporarySignedRoute('lectures.subtitle', now()->addMinutes(10), [
            'video' => $otherLecture->id,
            'subtitle' => $subtitle->id,
        ]);
        $this->actingAs($student)->get($mismatch)->assertNotFound();

        // Valid access still streams correctly and expiration of enrollment revokes access.
        $this->actingAs($student)->get($signedUrl)->assertOk();
        $enrollment->update(['expires_at' => now()->subMinute()]);
        Cache::flush();
        $this->actingAs($student)->get($signedUrl)->assertForbidden();

        // Deleting the track makes its old signed URL unavailable.
        $enrollment->update(['expires_at' => null]);
        Cache::flush();
        $this->adminSession($admin)->deleteJson(
            route('admin.lectures.subtitles.destroy', [$lecture, $subtitle])
        )->assertOk();
        $this->actingAs($student)->get($signedUrl)->assertNotFound();
    }

    public function test_subtitles_require_ready_lectures_and_progress_rejects_non_ready_lectures(): void
    {
        $admin = $this->makeSuperAdmin(['email' => 'ready-admin@example.com']);
        $student = $this->makeStudent('ready-student@example.com');
        $course = $this->makeCourse('ready-course', $admin->id);
        $queued = $this->makeLecture($course->id, $admin->id, [
            'status' => 'queued',
            'original_path' => 'originals/queued.mp4',
        ]);
        $ready = $this->makeReadyLecture($course, $admin);
        $this->enroll($student, $course);

        $blocked = $this->adminUpload($admin, route('admin.lectures.subtitles.store', $queued), [
            'language_code' => 'en',
            'language_label' => 'English',
            'file' => $this->vttUpload('english.vtt', $this->validVtt()),
        ]);
        $blocked->assertStatus(422);
        $this->assertSame(0, LectureSubtitle::count());

        $this->flushSession();
        $progressQueued = $this->actingAs($student)->postJson(route('student.lectures.progress', $queued), [
            'position' => 100,
            'duration' => 100,
        ]);
        $progressQueued->assertStatus(409)->assertJson(['saved' => false]);
        $this->assertDatabaseCount('lecture_progress', 0);

        $progressReady = $this->actingAs($student)->postJson(route('student.lectures.progress', $ready), [
            'position' => 100,
            'duration' => 100,
        ]);
        $progressReady->assertOk()->assertJson(['saved' => true, 'completed' => true]);
        $this->assertDatabaseHas('lecture_progress', [
            'user_id' => $student->id,
            'lecture_video_id' => $ready->id,
            'completed' => true,
        ]);
    }
}
