<?php

namespace Tests\Feature;

use App\Models\Blog;
use App\Models\BlogSlugRedirect;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Concerns\RbacTestHelpers;
use Tests\TestCase;

class BlogLifecycleTest extends TestCase
{
    use RefreshDatabase;
    use RbacTestHelpers;

    protected const PNG_1X1 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';

    /** @var array<int, string> */
    protected array $uploadedFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->uploadedFiles as $relative) {
            $full = public_path($relative);
            if (is_file($full)) {
                @unlink($full);
            }
        }
        parent::tearDown();
    }

    protected function admin(): \App\Models\User
    {
        return $this->makeSuperAdmin(['email' => 'blog-admin-' . Str::lower(Str::random(6)) . '@example.com']);
    }

    protected function validPngUpload(string $name = 'feature.png'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, base64_decode(self::PNG_1X1));
    }

    public function test_admin_can_create_draft_preview_and_edit_without_publishing(): void
    {
        $admin = $this->admin();

        $this->adminSession($admin)->get(route('admin.blogs.create'))
            ->assertOk()
            ->assertSee('name="_blog_form" value="create"', false)
            ->assertSee('name="seo_title"', false);

        $this->adminSession($admin)->post(route('admin.blogs.store'), [
            '_blog_form' => 'create',
            'title' => 'Draft MDCAT Strategy',
            'slug' => 'draft-mdcat-strategy',
            'category' => 'MDCAT Preparation',
            'short_description' => 'A draft summary for review.',
            'content' => "First draft paragraph.\n\nSecond draft paragraph.",
            'status' => 'draft',
        ])->assertRedirect(route('admin.blogs'))->assertSessionHas('success');

        $blog = Blog::where('slug', 'draft-mdcat-strategy')->firstOrFail();
        $this->assertSame(Blog::STATUS_DRAFT, $blog->status);
        $this->assertFalse($blog->is_published);
        $this->assertNull($blog->published_at);
        $this->assertSame(['First draft paragraph.', 'Second draft paragraph.'], $blog->content);
        $this->assertDatabaseHas('audit_logs', ['action' => 'blog.created', 'target_id' => $blog->id]);

        $this->get(route('blog'))->assertOk()->assertDontSee('Draft MDCAT Strategy');
        $this->get(route('blog-details', $blog->slug))->assertNotFound();

        $this->adminSession($admin)->get(route('admin.blogs.preview', $blog->slug))
            ->assertOk()
            ->assertSee('Preview mode')
            ->assertSee('Draft MDCAT Strategy')
            ->assertSee('First draft paragraph.');

        $this->adminSession($admin)->put(route('admin.blogs.update', $blog->slug), [
            'title' => 'Draft MDCAT Strategy Updated',
            'category' => 'MDCAT Preparation',
        ])->assertRedirect(route('admin.blogs'));

        $blog->refresh();
        $this->assertSame('Draft MDCAT Strategy Updated', $blog->title);
        $this->assertSame(Blog::STATUS_DRAFT, $blog->status);
        $this->assertFalse($blog->is_published);
        $this->assertSame(['First draft paragraph.', 'Second draft paragraph.'], $blog->content);
    }

    public function test_publish_unpublish_schedule_archive_and_publish_again_lifecycle(): void
    {
        $admin = $this->admin();
        $blog = $this->makeBlog('lifecycle-article', $admin->id, [
            'title' => 'Lifecycle Article',
            'status' => Blog::STATUS_DRAFT,
            'is_published' => false,
            'published_at' => null,
        ]);

        $this->adminSession($admin)->post(route('admin.blogs.publish', $blog->slug))
            ->assertRedirect(route('admin.blogs'));
        $blog->refresh();
        $this->assertSame(Blog::STATUS_PUBLISHED, $blog->status);
        $this->assertTrue($blog->is_published);
        $this->assertNotNull($blog->published_at);
        $this->get(route('blog'))->assertOk()->assertSee('Lifecycle Article');
        $this->get(route('blog-details', $blog->slug))->assertOk()->assertSee('Lifecycle Article');

        $this->adminSession($admin)->post(route('admin.blogs.unpublish', $blog->slug))
            ->assertRedirect(route('admin.blogs'));
        $blog->refresh();
        $this->assertSame(Blog::STATUS_DRAFT, $blog->status);
        $this->assertFalse($blog->is_published);
        $this->assertNull($blog->published_at);
        $this->get(route('blog'))->assertOk()->assertDontSee('Lifecycle Article');
        $this->get(route('blog-details', $blog->slug))->assertNotFound();

        $future = now()->addDays(2)->startOfSecond();
        $this->adminSession($admin)->post(route('admin.blogs.schedule', $blog->slug), [
            'published_at' => $future->toDateTimeString(),
        ])->assertRedirect(route('admin.blogs'));
        $blog->refresh();
        $this->assertSame(Blog::STATUS_SCHEDULED, $blog->status);
        $this->assertTrue($blog->is_published);
        $this->assertTrue($blog->published_at->greaterThan(now()));
        $this->get(route('blog'))->assertOk()->assertDontSee('Lifecycle Article');
        $this->get(route('blog-details', $blog->slug))->assertNotFound();

        $this->adminSession($admin)->post(route('admin.blogs.schedule', $blog->slug), [
            'published_at' => now()->subHour()->toDateTimeString(),
        ])->assertSessionHasErrors('published_at');

        $this->adminSession($admin)->post(route('admin.blogs.archive', $blog->slug))
            ->assertRedirect(route('admin.blogs'));
        $blog->refresh();
        $this->assertSame(Blog::STATUS_ARCHIVED, $blog->status);
        $this->assertFalse($blog->is_published);
        $this->assertNotNull($blog->archived_at);
        $this->get(route('blog'))->assertOk()->assertDontSee('Lifecycle Article');
        $this->get(route('blog-details', $blog->slug))->assertNotFound();

        $this->adminSession($admin)->post(route('admin.blogs.publish', $blog->slug))
            ->assertRedirect(route('admin.blogs'));
        $blog->refresh();
        $this->assertSame(Blog::STATUS_PUBLISHED, $blog->status);
        $this->assertTrue($blog->is_published);
        $this->assertNull($blog->archived_at);
        $this->get(route('blog-details', $blog->slug))->assertOk();

        foreach (['blog.published', 'blog.unpublished', 'blog.scheduled', 'blog.archived'] as $action) {
            $this->assertDatabaseHas('audit_logs', ['action' => $action, 'target_id' => $blog->id]);
        }
    }

    public function test_editing_published_post_preserves_publication_state_and_date(): void
    {
        $admin = $this->admin();
        $publishedAt = now()->subDays(2)->startOfSecond();
        $blog = $this->makeBlog('published-keep-state', $admin->id, [
            'title' => 'Published Keep State',
            'content' => ['Original paragraph.'],
            'status' => Blog::STATUS_PUBLISHED,
            'is_published' => true,
            'published_at' => $publishedAt,
        ]);

        $this->adminSession($admin)->put(route('admin.blogs.update', $blog->slug), [
            'title' => 'Published Keep State Edited',
            'category' => 'MDCAT Preparation',
            'short_description' => 'Updated summary without touching publication.',
        ])->assertRedirect(route('admin.blogs'));

        $blog->refresh();
        $this->assertSame('Published Keep State Edited', $blog->title);
        $this->assertSame(Blog::STATUS_PUBLISHED, $blog->status);
        $this->assertTrue($blog->is_published);
        $this->assertSame($publishedAt->toDateTimeString(), $blog->published_at->toDateTimeString());
        $this->assertSame(['Original paragraph.'], $blog->content);

        $this->get(route('blog-details', $blog->slug))
            ->assertOk()
            ->assertSee('Published Keep State Edited')
            ->assertSee('Original paragraph.');
    }

    public function test_slug_change_is_url_safe_creates_301_redirect_and_rejects_create_collision(): void
    {
        $admin = $this->admin();
        $blog = $this->makeBlog('old-slug-article', $admin->id, [
            'title' => 'Old Slug Article',
            'status' => Blog::STATUS_PUBLISHED,
            'is_published' => true,
            'published_at' => now()->subDay(),
        ]);

        $this->adminSession($admin)->put(route('admin.blogs.update', $blog->slug), [
            'title' => 'Old Slug Article',
            'slug' => 'New Slug Article!!',
            'category' => 'MDCAT Preparation',
        ])->assertRedirect(route('admin.blogs'));

        $blog->refresh();
        $this->assertSame('new-slug-article', $blog->slug);
        $this->assertDatabaseHas('blog_slug_redirects', [
            'blog_id' => $blog->id,
            'old_slug' => 'old-slug-article',
        ]);

        $this->get(route('blog-details', 'old-slug-article'))
            ->assertStatus(301)
            ->assertRedirect(route('blog-details', 'new-slug-article'));
        $this->get(route('blog-details', 'new-slug-article'))->assertOk();

        $beforeCount = Blog::count();
        $this->adminSession($admin)->post(route('admin.blogs.store'), [
            '_blog_form' => 'create',
            'title' => 'Collision Article',
            'slug' => 'new-slug-article',
            'category' => 'MDCAT Preparation',
        ])->assertSessionHasErrors('slug');
        $this->assertSame($beforeCount, Blog::count());
        $this->assertSame('Old Slug Article', $blog->fresh()->title);
    }

    public function test_content_sanitization_prevents_stored_xss_and_public_output_is_escaped(): void
    {
        $admin = $this->admin();
        $payload = '<script>alert("xss")</script><p>Hello <b>Medical</b> Students</p><img src=x onerror=alert(2)><iframe src="https://evil.test"></iframe><a href="javascript:alert(3)">Click</a>';

        $this->adminSession($admin)->post(route('admin.blogs.store'), [
            '_blog_form' => 'create',
            'title' => 'XSS <script>alert(1)</script>Title',
            'slug' => 'xss-safe-article',
            'category' => 'Safety',
            'content' => $payload,
            'status' => 'published',
        ])->assertRedirect(route('admin.blogs'));

        $blog = Blog::where('slug', 'xss-safe-article')->firstOrFail();
        $stored = implode(' ', $blog->content);
        $this->assertStringNotContainsString('<script', $stored);
        $this->assertStringNotContainsString('onerror', $stored);
        $this->assertStringNotContainsString('<iframe', $stored);
        $this->assertStringNotContainsString('javascript:', $stored);
        $this->assertStringContainsString('Hello Medical Students', $stored);
        $this->assertStringNotContainsString('<script', (string) $blog->title);

        $this->get(route('blog-details', 'xss-safe-article'))
            ->assertOk()
            ->assertDontSee('<script>alert("xss")</script>', false)
            ->assertDontSee('onerror=alert(2)', false)
            ->assertDontSee('<iframe src="https://evil.test"></iframe>', false)
            ->assertSee('Hello Medical Students');
    }

    public function test_featured_image_validation_safe_extension_and_preservation_on_edit(): void
    {
        $admin = $this->admin();

        $this->adminSession($admin)->post(route('admin.blogs.store'), [
            '_blog_form' => 'create',
            'title' => 'Invalid Image Post',
            'slug' => 'invalid-image-post',
            'category' => 'MDCAT Preparation',
            'content' => 'Body text.',
            'status' => 'draft',
            'image_file' => UploadedFile::fake()->createWithContent('fake.jpg', 'this is not an image'),
        ])->assertSessionHasErrors('image_file');
        $this->assertDatabaseMissing('blogs', ['slug' => 'invalid-image-post']);

        $this->adminSession($admin)->post(route('admin.blogs.store'), [
            '_blog_form' => 'create',
            'title' => 'Valid Image Post',
            'slug' => 'valid-image-post',
            'category' => 'MDCAT Preparation',
            'content' => 'Body text.',
            'status' => 'draft',
            'image_file' => $this->validPngUpload('feature.php'),
        ])->assertRedirect(route('admin.blogs'));

        $blog = Blog::where('slug', 'valid-image-post')->firstOrFail();
        $this->assertStringStartsWith('uploads/blogs/', $blog->image);
        $this->assertStringEndsWith('.png', $blog->image);
        $this->assertStringNotContainsString('.php', $blog->image);
        $this->uploadedFiles[] = $blog->image;
        $this->assertFileExists(public_path($blog->image));

        $this->adminSession($admin)->put(route('admin.blogs.update', $blog->slug), [
            'title' => 'Valid Image Post Updated',
            'category' => 'MDCAT Preparation',
        ])->assertRedirect(route('admin.blogs'));

        $blog->refresh();
        $this->assertSame('Valid Image Post Updated', $blog->title);
        $this->assertStringStartsWith('uploads/blogs/', $blog->image);
        $this->assertFileExists(public_path($blog->image));
    }

    public function test_admin_index_filters_search_and_pagination_show_statuses_and_dates(): void
    {
        $admin = $this->admin();
        $this->makeBlog('published-filter-post', $admin->id, [
            'title' => 'Published Filter Post',
            'status' => Blog::STATUS_PUBLISHED,
            'is_published' => true,
            'published_at' => now()->subDay(),
        ]);
        $this->makeBlog('draft-filter-post', $admin->id, [
            'title' => 'Draft Filter Post',
            'status' => Blog::STATUS_DRAFT,
            'is_published' => false,
        ]);

        $this->adminSession($admin)->get(route('admin.blogs'))
            ->assertOk()
            ->assertSee('Published Filter Post')
            ->assertSee('Draft Filter Post');

        $this->adminSession($admin)->get(route('admin.blogs', ['status' => 'draft']))
            ->assertOk()
            ->assertViewHas('blogs', fn ($blogs) => array_keys($blogs) === ['draft-filter-post']);

        $this->adminSession($admin)->get(route('admin.blogs', ['search' => 'Published Filter']))
            ->assertOk()
            ->assertViewHas('blogs', fn ($blogs) => array_keys($blogs) === ['published-filter-post']);

        $this->adminSession($admin)->get(route('admin.blogs.edit', 'draft-filter-post'))
            ->assertOk()
            ->assertSee('Draft Filter Post');
    }

    public function test_rbac_lifecycle_permissions_and_own_scope_are_enforced(): void
    {
        $this->makeCustomRole('own_blogger', [
            'blogs.view', 'blogs.create', 'blogs.edit', 'blogs.delete',
        ], ['data_scope' => 'own']);
        $owner = $this->makeStaff('own_blogger');
        $other = $this->makeStaff('own_blogger');
        $ownBlog = $this->makeBlog('own-scope-blog', $owner->id, [
            'title' => 'Own Scope Blog',
            'status' => Blog::STATUS_DRAFT,
            'is_published' => false,
        ]);
        $otherBlog = $this->makeBlog('other-scope-blog', $other->id, [
            'title' => 'Other Scope Blog',
            'status' => Blog::STATUS_DRAFT,
            'is_published' => false,
        ]);

        $this->adminSession($owner)->get(route('admin.blogs.edit', $otherBlog->slug))->assertStatus(403);
        $this->adminSession($owner)->get(route('admin.blogs.preview', $otherBlog->slug))->assertStatus(403);
        $this->adminSession($owner)->post(route('admin.blogs.publish', $otherBlog->slug))->assertStatus(403);
        $this->adminSession($owner)->post(route('admin.blogs.archive', $otherBlog->slug))->assertStatus(403);
        $this->assertSame(Blog::STATUS_DRAFT, $otherBlog->fresh()->status);

        $this->adminSession($owner)->post(route('admin.blogs.publish', $ownBlog->slug))
            ->assertRedirect(route('admin.blogs'));
        $this->assertSame(Blog::STATUS_PUBLISHED, $ownBlog->fresh()->status);

        $this->makeCustomRole('blog_viewer_only', ['blogs.view']);
        $viewer = $this->makeStaff('blog_viewer_only');
        $this->adminSession($viewer)->get(route('admin.blogs.create'))
            ->assertRedirect(route('admin.dashboard'))
            ->assertSessionHas('error');
        $this->adminSession($viewer)->get(route('admin.blogs.edit', $ownBlog->slug))
            ->assertRedirect(route('admin.dashboard'))
            ->assertSessionHas('error');
        $this->adminSession($viewer)->postJson(route('admin.blogs.publish', $ownBlog->slug))
            ->assertStatus(403);
    }
}
