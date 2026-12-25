<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\StudentAvatarService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Concerns\RbacTestHelpers;
use Tests\TestCase;

class StudentAvatarTest extends TestCase
{
    use RefreshDatabase;
    use RbacTestHelpers;

    protected const PNG_1X1 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';
    protected const JPEG_1X1 = '/9j/4AAQSkZJRgABAQEAYABgAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=';
    protected const WEBP_1X1 = 'UklGRiQAAABXRUJQVlA4IBgAAAAwAQCdASoBAAEAAwA0JaQAA3AA/vuUAAA=';

    /** @var array<int, string> */
    protected array $createdFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->createdFiles as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }

        parent::tearDown();
    }

    protected function makeStudent(string $email = null, array $overrides = []): User
    {
        return User::factory()->create(array_merge([
            'name' => 'Avatar Student',
            'email' => $email ?: 'avatar-' . Str::lower(Str::random(8)) . '@example.com',
            'phone' => '03001234567',
            'target_exam' => 'mdcat',
            'role' => 'student',
            'is_active' => true,
            'avatar' => 'student/img/icons/avatar.png',
            'password' => Hash::make('StudentPass123!'),
        ], $overrides));
    }

    protected function imageUpload(string $filename, string $bytes, string $mime = null): UploadedFile
    {
        $file = UploadedFile::fake()->createWithContent($filename, base64_decode($bytes));
        if ($mime) {
            $file = $file->mimeType($mime);
        }
        return $file;
    }

    protected function trackAvatar(?string $relative): void
    {
        if ($relative && str_starts_with($relative, 'uploads/avatars/')) {
            $this->createdFiles[] = public_path($relative);
        }
    }

    public function test_settings_page_shows_avatar_upload_and_only_shows_remove_for_custom_avatar(): void
    {
        $student = $this->makeStudent();

        $this->actingAs($student)
            ->get(route('student.settings'))
            ->assertOk()
            ->assertSee('Profile Photo')
            ->assertSee(route('student.avatar.update'))
            ->assertSee('name="avatar"', false)
            ->assertSee('accept="image/jpeg,image/png,image/webp"', false)
            ->assertSee('Default Photo')
            ->assertSee('student/img/icons/avatar.png')
            ->assertDontSee('Remove Photo');

        $student->forceFill(['avatar' => 'uploads/avatars/existing-custom.png'])->save();

        $this->actingAs($student)
            ->get(route('student.settings'))
            ->assertOk()
            ->assertSee('Custom Photo')
            ->assertSee('Remove Photo')
            ->assertSee(route('student.avatar.destroy'))
            ->assertSee('name="_method" value="DELETE"', false);
    }

    public function test_student_can_upload_replace_and_remove_own_avatar_with_safe_filename(): void
    {
        $student = $this->makeStudent();

        $this->actingAs($student)
            ->withSession(['user' => [
                'id' => $student->id,
                'name' => $student->name,
                'email' => $student->email,
                'avatar' => 'student/img/icons/avatar.png',
            ]])
            ->from(route('student.settings'))
            ->post(route('student.avatar.update'), [
                'avatar' => $this->imageUpload('my photo.PNG', self::PNG_1X1, 'image/png'),
            ])
            ->assertRedirect(route('student.settings'))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Profile photo updated.');

        $student->refresh();
        $firstAvatar = $student->avatar;
        $this->assertMatchesRegularExpression('#^uploads/avatars/avatar-' . $student->id . '-[a-z0-9]{32}\.png$#', (string) $firstAvatar);
        $this->assertFileExists(public_path($firstAvatar));
        $this->trackAvatar($firstAvatar);
        $this->assertSame($firstAvatar, session('user.avatar'));
        $this->assertSame(self::PNG_1X1, base64_encode(file_get_contents(public_path($firstAvatar))));

        $this->actingAs($student)
            ->withSession(['user' => [
                'id' => $student->id,
                'name' => $student->name,
                'email' => $student->email,
                'avatar' => $firstAvatar,
            ]])
            ->from(route('student.settings'))
            ->post(route('student.avatar.update'), [
                'avatar' => $this->imageUpload('replacement.jpg', self::JPEG_1X1, 'image/jpeg'),
            ])
            ->assertRedirect(route('student.settings'))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Profile photo updated.');

        $student->refresh();
        $secondAvatar = $student->avatar;
        $this->assertNotSame($firstAvatar, $secondAvatar);
        $this->assertMatchesRegularExpression('#^uploads/avatars/avatar-' . $student->id . '-[a-z0-9]{32}\.jpg$#', (string) $secondAvatar);
        $this->assertFileDoesNotExist(public_path($firstAvatar));
        $this->assertFileExists(public_path($secondAvatar));
        $this->trackAvatar($secondAvatar);

        $this->actingAs($student)
            ->from(route('student.settings'))
            ->delete(route('student.avatar.destroy'))
            ->assertRedirect(route('student.settings'))
            ->assertSessionHas('success', 'Profile photo removed.');

        $student->refresh();
        $this->assertNull($student->avatar);
        $this->assertFileDoesNotExist(public_path($secondAvatar));
        $this->assertFileExists(public_path(StudentAvatarService::DEFAULT_AVATAR));
    }

    public function test_avatar_upload_accepts_webp_and_removal_preserves_shared_and_default_files(): void
    {
        $studentA = $this->makeStudent('owner-a@example.com');
        $studentB = $this->makeStudent('owner-b@example.com');

        $this->actingAs($studentA)
            ->from(route('student.settings'))
            ->post(route('student.avatar.update'), [
                'avatar' => $this->imageUpload('photo.webp', self::WEBP_1X1, 'image/webp'),
            ])
            ->assertRedirect(route('student.settings'))
            ->assertSessionHasNoErrors();

        $studentA->refresh();
        $avatarPath = $studentA->avatar;
        $this->assertStringEndsWith('.webp', (string) $avatarPath);
        $this->assertFileExists(public_path($avatarPath));
        $this->trackAvatar($avatarPath);

        $studentB->forceFill(['avatar' => $avatarPath])->save();

        $this->actingAs($studentA)
            ->from(route('student.settings'))
            ->delete(route('student.avatar.destroy'))
            ->assertRedirect(route('student.settings'))
            ->assertSessionHas('success', 'Profile photo removed.');

        $studentA->refresh();
        $studentB->refresh();
        $this->assertNull($studentA->avatar);
        $this->assertSame($avatarPath, $studentB->avatar);
        $this->assertFileExists(public_path($avatarPath), 'Shared avatar file must not be deleted while another student references it');
        $this->assertFileExists(public_path(StudentAvatarService::DEFAULT_AVATAR));
    }

    public function test_invalid_spoofed_svg_and_oversized_files_are_rejected_without_changes(): void
    {
        $student = $this->makeStudent();
        $original = $student->avatar;

        $invalidFiles = [
            'fake.png' => ['bytes' => base64_encode('<?php echo "not an image"; ?>'), 'mime' => 'image/png'],
            'vector.svg' => ['bytes' => base64_encode('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'), 'mime' => 'image/svg+xml'],
            'empty.jpg' => ['bytes' => base64_encode(''), 'mime' => 'image/jpeg'],
        ];

        foreach ($invalidFiles as $name => $info) {
            $this->actingAs($student)
                ->from(route('student.settings'))
                ->post(route('student.avatar.update'), [
                    'avatar' => $this->imageUpload($name, $info['bytes'], $info['mime']),
                ])
                ->assertRedirect(route('student.settings'))
                ->assertSessionHasErrors('avatar');

            $student->refresh();
            $this->assertSame($original, $student->avatar, 'Rejected upload must not change avatar for ' . $name);
        }

        $this->actingAs($student)
            ->from(route('student.settings'))
            ->post(route('student.avatar.update'), [
                'avatar' => UploadedFile::fake()->create('too-large.png', 2049, 'image/png'),
            ])
            ->assertRedirect(route('student.settings'))
            ->assertSessionHasErrors('avatar');

        $student->refresh();
        $this->assertSame($original, $student->avatar);
        $uploaded = glob(public_path('uploads/avatars/avatar-' . $student->id . '-*')) ?: [];
        $this->assertCount(0, $uploaded);
    }

    public function test_service_rejects_php_disguised_as_image_and_sanitizes_traversal_filename(): void
    {
        $student = $this->makeStudent();
        $service = app(StudentAvatarService::class);

        $spoofed = UploadedFile::fake()->createWithContent('avatar.png', '<?php phpinfo(); ?>')->mimeType('image/png');
        try {
            $service->replace($student, $spoofed);
            $this->fail('Service must reject non-image bytes even with .png extension');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('JPEG, PNG and WebP', $e->getMessage());
        }
        $this->assertSame('student/img/icons/avatar.png', $student->fresh()->avatar);

        $result = $this->actingAs($student)
            ->from(route('student.settings'))
            ->post(route('student.avatar.update'), [
                'avatar' => $this->imageUpload('../../evil-shell.php.png', self::PNG_1X1, 'image/png'),
            ]);

        $result->assertRedirect(route('student.settings'))->assertSessionHasNoErrors();
        $avatar = $student->fresh()->avatar;
        $this->trackAvatar($avatar);
        $this->assertMatchesRegularExpression('#^uploads/avatars/avatar-' . $student->id . '-[a-z0-9]{32}\.png$#', (string) $avatar);
        $this->assertStringNotContainsString('..', (string) $avatar);
        $this->assertStringNotContainsString('php', (string) $avatar);
        $this->assertFileExists(public_path($avatar));
        $this->assertSame(realpath(public_path('uploads/avatars')), realpath(dirname(public_path($avatar))));
    }

    public function test_guest_non_student_inactive_and_other_students_are_isolated(): void
    {
        $student = $this->makeStudent('owner-safe@example.com');
        $other = $this->makeStudent('other-safe@example.com');
        $admin = $this->makeSuperAdmin(['email' => 'avatar-admin@example.com']);

        $this->post(route('student.avatar.update'), [
            'avatar' => $this->imageUpload('photo.png', self::PNG_1X1, 'image/png'),
        ])->assertRedirect(route('login'));

        $this->actingAs($admin)
            ->post(route('student.avatar.update'), [
                'avatar' => $this->imageUpload('photo.png', self::PNG_1X1, 'image/png'),
            ])->assertForbidden();

        $inactive = $this->makeStudent('inactive-avatar@example.com', ['is_active' => false]);
        $this->actingAs($inactive)
            ->post(route('student.avatar.update'), [
                'avatar' => $this->imageUpload('photo.png', self::PNG_1X1, 'image/png'),
            ])->assertRedirect(route('login'));

        $this->actingAs($other)
            ->withSession(['user' => [
                'id' => $other->id,
                'name' => $other->name,
                'email' => $other->email,
                'avatar' => 'student/img/icons/avatar.png',
            ]])
            ->from(route('student.settings'))
            ->post(route('student.avatar.update'), [
                'avatar' => $this->imageUpload('other.png', self::PNG_1X1, 'image/png'),
            ])
            ->assertRedirect(route('student.settings'))
            ->assertSessionHasNoErrors();

        $other->refresh();
        $this->assertStringStartsWith('uploads/avatars/avatar-' . $other->id . '-', (string) $other->avatar);
        $this->trackAvatar($other->avatar);
        $this->assertFileExists(public_path($other->avatar));
        $this->assertSame('student/img/icons/avatar.png', $student->fresh()->avatar);
        $this->assertSame('student/img/icons/avatar.png', $inactive->fresh()->avatar);
        $this->assertNull($admin->fresh()->avatar);
    }

    public function test_replacing_avatar_only_deletes_previous_dedicated_avatar_and_keeps_unrelated_files(): void
    {
        $student = $this->makeStudent();
        $unrelatedRelative = 'uploads/blogs/unrelated-' . Str::lower(Str::random(8)) . '.png';
        File::ensureDirectoryExists(dirname(public_path($unrelatedRelative)));
        file_put_contents(public_path($unrelatedRelative), base64_decode(self::PNG_1X1));
        $this->createdFiles[] = public_path($unrelatedRelative);

        $oldAvatar = 'uploads/avatars/avatar-' . $student->id . '-' . Str::lower(Str::random(32)) . '.png';
        File::ensureDirectoryExists(dirname(public_path($oldAvatar)));
        file_put_contents(public_path($oldAvatar), base64_decode(self::PNG_1X1));
        $this->trackAvatar($oldAvatar);
        $student->forceFill(['avatar' => $oldAvatar])->save();

        $this->actingAs($student)
            ->from(route('student.settings'))
            ->post(route('student.avatar.update'), [
                'avatar' => $this->imageUpload('fresh.png', self::PNG_1X1, 'image/png'),
            ])
            ->assertRedirect(route('student.settings'))
            ->assertSessionHasNoErrors();

        $student->refresh();
        $this->trackAvatar($student->avatar);
        $this->assertNotSame($oldAvatar, $student->avatar);
        $this->assertFileDoesNotExist(public_path($oldAvatar));
        $this->assertFileExists(public_path($student->avatar));
        $this->assertFileExists(public_path($unrelatedRelative));
    }
}
