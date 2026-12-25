<?php

namespace Tests\Concerns;

use App\Models\Blog;
use App\Models\Course;
use App\Models\ElibraryResource;
use App\Models\LectureVideo;
use App\Models\MockTest;
use App\Models\Role;
use App\Models\User;
use Illuminate\Testing\TestResponse;

trait RbacTestHelpers
{
    protected function makeStaff(string $role, array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'role' => $role,
            'is_active' => true,
            'permissions' => [],
            'permission_denies' => [],
        ], $attributes));
    }

    protected function makeSuperAdmin(array $attributes = []): User
    {
        return $this->makeStaff('super_admin', $attributes);
    }

    protected function makeCustomRole(string $key, array $permissions, array $attributes = []): Role
    {
        return Role::create(array_merge([
            'key' => $key,
            'name' => ucfirst(str_replace('_', ' ', $key)),
            'description' => 'Test role ' . $key,
            'permissions' => $permissions,
            'data_scope' => 'all',
            'is_system' => false,
            'is_active' => true,
        ], $attributes));
    }

    protected function adminSession(User $user): self
    {
        return $this->withSession([
            'admin_user' => [
                'email' => $user->email,
                'role_key' => $user->role,
                'permissions' => [],
            ],
        ]);
    }

    protected function makeCourse(string $slug, ?int $createdBy = null, array $attributes = []): Course
    {
        return Course::create(array_merge([
            'slug' => $slug,
            'title' => ucfirst(str_replace('-', ' ', $slug)),
            'price' => 'Free',
            'is_active' => true,
            'created_by' => $createdBy,
        ], $attributes));
    }

    protected function makeBlog(string $slug, ?int $createdBy = null, array $attributes = []): Blog
    {
        return Blog::create(array_merge([
            'slug' => $slug,
            'title' => ucfirst(str_replace('-', ' ', $slug)),
            'category' => 'MDCAT Preparation',
            'is_published' => true,
            'created_by' => $createdBy,
        ], $attributes));
    }

    protected function makeMockTest(string $slug, ?int $createdBy = null, array $attributes = []): MockTest
    {
        return MockTest::create(array_merge([
            'slug' => $slug,
            'title' => ucfirst(str_replace('-', ' ', $slug)),
            'category' => 'mdcat',
            'category_name' => 'MDCAT',
            'duration_minutes' => 30,
            'total_questions' => 0,
            'marks_per_question' => 1,
            'passing_percentage' => 50,
            'is_active' => true,
            'created_by' => $createdBy,
        ], $attributes));
    }

    protected function makeResource(string $slug, ?int $createdBy = null, array $attributes = []): ElibraryResource
    {
        return ElibraryResource::create(array_merge([
            'slug' => $slug,
            'title' => ucfirst(str_replace('-', ' ', $slug)),
            'category' => 'mdcat',
            'exam_category' => 'mdcat',
            'category_name' => 'MDCAT',
            'is_active' => true,
            'created_by' => $createdBy,
        ], $attributes));
    }

    protected function makeLecture(int $courseId, int $createdBy, array $attributes = []): LectureVideo
    {
        return LectureVideo::create(array_merge([
            'course_id' => $courseId,
            'created_by' => $createdBy,
            'title' => 'Lecture ' . uniqid(),
            'original_path' => 'originals/test-' . uniqid() . '.mp4',
            'status' => 'queued',
            'progress' => 0,
        ], $attributes));
    }

    protected function assertRedirectedToDashboardWithError(TestResponse $response): void
    {
        $response->assertRedirect(route('admin.dashboard'));
        $response->assertSessionHas('error');
    }
}
