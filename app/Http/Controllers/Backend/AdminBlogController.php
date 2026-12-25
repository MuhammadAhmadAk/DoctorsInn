<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Models\Blog;
use App\Models\BlogSlugRedirect;
use App\Services\AuditLogger;
use App\Services\PermissionService;
use App\Services\SiteContentService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AdminBlogController extends Controller
{
    protected ?string $lastUploadedImage = null;

    public function __construct(
        protected PermissionService $rbac,
        protected AuditLogger $audit
    ) {
    }

    public function index(Request $request)
    {
        $actor = $this->rbac->actingAdmin();
        $query = Blog::query();
        $this->rbac->scopeQuery($query, $actor);

        $search = trim((string) $request->query('search', ''));
        if ($search !== '') {
            $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($search)) . '%';
            $query->where(function ($q) use ($like) {
                foreach (['title', 'slug', 'category'] as $column) {
                    $q->orWhereRaw("LOWER(COALESCE({$column}, '')) LIKE ? ESCAPE '!'", [$like]);
                }
            });
        }

        $status = (string) $request->query('status', '');
        if (in_array($status, Blog::STATUSES, true)) {
            $query->where('status', $status);
        }

        $category = trim((string) $request->query('category', ''));
        if ($category !== '') {
            $query->where('category', $category);
        }

        $paginator = $query
            ->orderBy('sort_order')
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->paginate(15)
            ->withQueryString();

        $blogs = collect($paginator->items())
            ->mapWithKeys(fn ($b) => [$b->slug => $b->toFrontendArray()])
            ->toArray();

        $categories = Blog::query()
            ->when($actor && ! $this->rbac->hasFullDataScope($actor), function ($q) use ($actor) {
                $q->where('created_by', $actor->id);
            })
            ->whereNotNull('category')
            ->distinct()
            ->orderBy('category')
            ->pluck('category')
            ->filter()
            ->values()
            ->toArray();

        return view('backend.blogs.index', compact('blogs', 'paginator', 'categories', 'search', 'status', 'category'));
    }

    public function create()
    {
        return view('backend.blogs.form', [
            'blog' => null,
            'isEdit' => false,
        ]);
    }

    public function edit($slug)
    {
        $blog = $this->findAccessibleBlog($slug);
        abort_unless($this->rbac->can($this->rbac->actingAdmin(), 'blogs.edit') && $this->rbac->canAccessRecord($blog), 403);

        return view('backend.blogs.form', [
            'blog' => $blog,
            'isEdit' => true,
        ]);
    }

    /**
     * Legacy combined endpoint: creates a new article or updates an existing one by slug.
     */
    public function store(Request $request)
    {
        $requestedSlug = $request->filled('slug') ? Str::slug((string) $request->input('slug')) : null;
        if ($requestedSlug === '') {
            $requestedSlug = null;
        }

        $autoSlug = $requestedSlug ?: Str::slug((string) $request->input('title', ''));
        if ($autoSlug === '') {
            $autoSlug = 'post-' . now()->format('YmdHis');
        }
        $autoSlug = Str::limit($autoSlug, 160, '');

        $isCreateForm = $request->input('_blog_form') === 'create';
        $existing = $isCreateForm ? null : Blog::query()->where('slug', $autoSlug)->first();
        $actor = $this->rbac->actingAdmin();

        if ($existing) {
            abort_unless(
                $actor && $this->rbac->can($actor, 'blogs.edit') && $this->rbac->canAccessRecord($existing, $actor),
                403,
                'You are not authorized to edit this article.'
            );
        } else {
            abort_unless(
                $actor && $this->rbac->can($actor, 'blogs.create'),
                403,
                'You are not authorized to create an article.'
            );
        }

        if ($requestedSlug === null) {
            $slug = $this->uniqueGeneratedSlug($autoSlug, $existing?->id);
        } else {
            $slug = $requestedSlug;
            if (! $existing) {
                $this->ensureSlugAvailable($slug, null);
            }
        }

        $isUpdate = $existing !== null;
        $blog = $existing ?? new Blog();
        $this->lastUploadedImage = null;

        try {
            DB::transaction(function () use ($blog, $request, $slug, $isUpdate) {
                $this->applyBlogInput($blog, $request, $slug, $isUpdate, $request->filled('status'));
                $blog->save();

                $this->audit->record(
                    $isUpdate ? 'blog.updated' : 'blog.created',
                    $blog,
                    [],
                    $this->auditSnapshot($blog)
                );
            });
        } catch (\Throwable $e) {
            if ($this->lastUploadedImage) {
                $this->removeNewBlogImage($this->lastUploadedImage);
            }
            throw $e;
        }

        SiteContentService::flushCache();

        return redirect()
            ->route('admin.blogs')
            ->with('success', 'Article "' . $blog->title . '" ' . ($isUpdate ? 'updated' : 'saved') . ' (' . $blog->effectiveStatus() . ').');
    }

    public function update(Request $request, $slug)
    {
        $blog = $this->findAccessibleBlog($slug);
        abort_unless($this->rbac->can($this->rbac->actingAdmin(), 'blogs.edit') && $this->rbac->canAccessRecord($blog), 403);

        $newSlug = $request->filled('slug') ? Str::slug((string) $request->input('slug')) : $blog->slug;
        if ($newSlug === '') {
            $newSlug = $blog->slug;
        }
        $newSlug = Str::limit($newSlug, 160, '');

        if ($newSlug !== $blog->slug) {
            $this->ensureSlugAvailable($newSlug, $blog->id);
        }

        $oldSlug = $blog->slug;
        $before = $this->auditSnapshot($blog);
        $wasPublishedState = [
            'status' => $blog->status,
            'is_published' => (bool) $blog->is_published,
            'published_at' => $blog->published_at?->toIso8601String(),
        ];

        $this->lastUploadedImage = null;
        try {
            DB::transaction(function () use ($blog, $request, $newSlug, $wasPublishedState, $oldSlug, $before) {
                $this->applyBlogInput($blog, $request, $newSlug, true, $request->filled('status'), $wasPublishedState);
                $blog->save();

                if ($oldSlug !== $blog->slug) {
                    BlogSlugRedirect::query()->where('old_slug', $blog->slug)->where('blog_id', '!=', $blog->id)->delete();
                    BlogSlugRedirect::query()->updateOrCreate(
                        ['old_slug' => $oldSlug],
                        ['blog_id' => $blog->id]
                    );
                }

                $this->audit->record('blog.updated', $blog, $before, $this->auditSnapshot($blog));
            });
        } catch (\Throwable $e) {
            if ($this->lastUploadedImage) {
                $this->removeNewBlogImage($this->lastUploadedImage);
            }
            throw $e;
        }

        SiteContentService::flushCache();

        return redirect()
            ->route('admin.blogs')
            ->with('success', 'Article "' . $blog->title . '" updated (' . $blog->effectiveStatus() . ').');
    }

    public function preview($slug)
    {
        $blog = $this->findAccessibleBlog($slug);
        abort_unless($this->rbac->can($this->rbac->actingAdmin(), 'blogs.view') && $this->rbac->canAccessRecord($blog), 403);

        return view('backend.blogs.preview', [
            'blog' => $blog->toFrontendArray(),
            'isPreview' => true,
        ]);
    }

    public function publish(Request $request, $slug)
    {
        $blog = $this->findAccessibleBlog($slug);
        abort_unless($this->rbac->can($this->rbac->actingAdmin(), 'blogs.edit') && $this->rbac->canAccessRecord($blog), 403);

        $before = $this->auditSnapshot($blog);
        $request->validate(['published_at' => ['nullable', 'date']]);
        $publishedAt = $request->filled('published_at') ? Carbon::parse($request->input('published_at')) : now();

        DB::transaction(function () use ($blog, $publishedAt, $before) {
            $blog->fill([
                'status' => Blog::STATUS_PUBLISHED,
                'is_published' => true,
                'published_at' => $publishedAt,
                'archived_at' => null,
            ]);
            $this->syncLegacyDateFields($blog);
            $blog->save();

            $this->audit->record('blog.published', $blog, $before, $this->auditSnapshot($blog));
        });

        SiteContentService::flushCache();

        return redirect()->route('admin.blogs')->with('success', 'Article "' . $blog->title . '" published.');
    }

    public function unpublish($slug)
    {
        $blog = $this->findAccessibleBlog($slug);
        abort_unless($this->rbac->can($this->rbac->actingAdmin(), 'blogs.edit') && $this->rbac->canAccessRecord($blog), 403);

        $before = $this->auditSnapshot($blog);
        DB::transaction(function () use ($blog, $before) {
            $blog->fill([
                'status' => Blog::STATUS_DRAFT,
                'is_published' => false,
                'published_at' => null,
                'archived_at' => null,
            ]);
            $blog->save();

            $this->audit->record('blog.unpublished', $blog, $before, $this->auditSnapshot($blog));
        });

        SiteContentService::flushCache();

        return redirect()->route('admin.blogs')->with('success', 'Article "' . $blog->title . '" moved to draft.');
    }

    public function archive($slug)
    {
        $blog = $this->findAccessibleBlog($slug);
        abort_unless($this->rbac->can($this->rbac->actingAdmin(), 'blogs.edit') && $this->rbac->canAccessRecord($blog), 403);

        $before = $this->auditSnapshot($blog);
        DB::transaction(function () use ($blog, $before) {
            $blog->fill([
                'status' => Blog::STATUS_ARCHIVED,
                'is_published' => false,
                'archived_at' => now(),
            ]);
            $blog->save();

            $this->audit->record('blog.archived', $blog, $before, $this->auditSnapshot($blog));
        });

        SiteContentService::flushCache();

        return redirect()->route('admin.blogs')->with('success', 'Article "' . $blog->title . '" archived.');
    }

    public function schedule(Request $request, $slug)
    {
        $blog = $this->findAccessibleBlog($slug);
        abort_unless($this->rbac->can($this->rbac->actingAdmin(), 'blogs.edit') && $this->rbac->canAccessRecord($blog), 403);

        $validated = $request->validate([
            'published_at' => ['required', 'date', 'after:now'],
        ]);
        $publishedAt = Carbon::parse($validated['published_at']);

        $before = $this->auditSnapshot($blog);
        DB::transaction(function () use ($blog, $publishedAt, $before) {
            $blog->fill([
                'status' => Blog::STATUS_SCHEDULED,
                'is_published' => true,
                'published_at' => $publishedAt,
                'archived_at' => null,
            ]);
            $blog->save();

            $this->audit->record('blog.scheduled', $blog, $before, $this->auditSnapshot($blog));
        });

        SiteContentService::flushCache();

        return redirect()->route('admin.blogs')->with('success', 'Article "' . $blog->title . '" scheduled for ' . $publishedAt->format('M d, Y H:i') . '.');
    }

    public function destroy($slug)
    {
        $blog = Blog::query()->where('slug', $slug)->first();
        if ($blog) {
            abort_unless($this->rbac->canAccessRecord($blog), 403, 'You do not have access to this article.');
            $before = $this->auditSnapshot($blog);
            $title = $blog->title;
            DB::transaction(function () use ($blog, $before) {
                $blog->delete();
                $this->audit->record('blog.deleted', $blog, $before, []);
            });
            SiteContentService::flushCache();

            return redirect()->route('admin.blogs')->with('success', 'Article "' . $title . '" deleted.');
        }

        SiteContentService::flushCache();
        return redirect()->route('admin.blogs')->with('success', 'Article deleted.');
    }

    protected function findAccessibleBlog($slug): Blog
    {
        $blog = Blog::query()->where('slug', $slug)->first();
        if (! $blog) {
            $redirect = BlogSlugRedirect::query()->where('old_slug', $slug)->first();
            if ($redirect && $redirect->blog) {
                $blog = $redirect->blog;
            }
        }
        if (! $blog) {
            abort(404);
        }
        abort_unless($this->rbac->canAccessRecord($blog), 403, 'You do not have access to this article.');

        return $blog;
    }

    protected function applyBlogInput(Blog $blog, Request $request, string $slug, bool $isUpdate, bool $statusProvided, array $existingState = []): void
    {
        $rules = [
            'title' => $isUpdate ? 'sometimes|required|string|max:255' : 'required|string|max:255',
            'slug' => 'nullable|string|max:160',
            'category' => $isUpdate ? 'sometimes|required|string|max:80' : 'required|string|max:80',
            'short_description' => 'nullable|string|max:1000',
            'content' => 'nullable|string|max:100000',
            'read_time' => 'nullable|string|max:50',
            'tags' => 'nullable',
            'author_name' => 'nullable|string|max:120',
            'author_designation' => 'nullable|string|max:120',
            'author_bio' => 'nullable|string|max:500',
            'status' => ['nullable', Rule::in(Blog::STATUSES)],
            'published_at' => ['nullable', 'date'],
            'seo_title' => 'nullable|string|max:255',
            'meta_description' => 'nullable|string|max:500',
            'canonical_url' => ['nullable', 'url:http,https', 'max:2048'],
            'sort_order' => 'nullable|integer|min:0|max:999999',
            'image_file' => 'nullable|file|max:8192',
            'is_published' => 'nullable|boolean',
        ];

        $validated = $request->validate($rules);

        $uploadedPath = null;
        if ($request->hasFile('image_file')) {
            $imageFile = $request->file('image_file');
            $imageInfo = @getimagesize($imageFile->getRealPath());
            $allowedImageTypes = [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF, IMAGETYPE_WEBP, IMAGETYPE_BMP];
            if (defined('IMAGETYPE_AVIF')) {
                $allowedImageTypes[] = IMAGETYPE_AVIF;
            }
            if (! is_array($imageInfo) || empty($imageInfo[2]) || ! in_array((int) $imageInfo[2], $allowedImageTypes, true)) {
                throw ValidationException::withMessages(['image_file' => 'The featured image must be a valid JPEG, PNG, WebP, GIF, BMP or AVIF image.']);
            }

            $uploadedPath = SiteContentService::uploadImage($imageFile, 'blogs');
            if (! $uploadedPath) {
                throw ValidationException::withMessages(['image_file' => 'The featured image could not be saved.']);
            }
            $this->lastUploadedImage = $uploadedPath;
        }

        $title = array_key_exists('title', $validated)
            ? $this->cleanLine((string) $validated['title'], 255)
            : (string) $blog->title;
        if ($title === '') {
            throw ValidationException::withMessages(['title' => 'The title field is required.']);
        }

        $category = array_key_exists('category', $validated)
            ? $this->cleanLine((string) $validated['category'], 80)
            : (string) $blog->category;
        if ($category === '') {
            throw ValidationException::withMessages(['category' => 'The category field is required.']);
        }

        $contentProvided = $request->exists('content');
        $rawContent = $contentProvided ? (string) $request->input('content', '') : '';
        $paragraphs = $contentProvided
            ? $this->sanitizeParagraphs($rawContent)
            : null;
        if ($paragraphs !== null && $paragraphs === []) {
            $paragraphs = ['Medical entry test preparation guide by DoctorsInn Academic Faculty.'];
        }
        if (! $isUpdate && $paragraphs === null) {
            $paragraphs = ['Medical entry test preparation guide by DoctorsInn Academic Faculty.'];
        }

        $shortDescription = null;
        if ($request->exists('short_description')) {
            $shortDescription = $this->cleanLine((string) $request->input('short_description', ''), 500);
        }
        if ($shortDescription === null && ! $isUpdate) {
            $shortDescription = Str::limit(implode(' ', $paragraphs ?? []), 140);
        }
        if ($shortDescription === '' && ! $isUpdate) {
            $shortDescription = Str::limit(implode(' ', $paragraphs ?? []), 140);
        }

        $existingAuthor = is_array($blog->author) ? $blog->author : [];
        $author = array_merge([
            'name' => 'DoctorsInn Academic Team',
            'designation' => 'Senior Medical Mentors',
            'image' => 'frontend/img/blog/blog-author.jpg',
            'bio' => 'DoctorsInn provides high-yield MDCAT, NUMS & AMC entry test preparation, comprehensive mock series, and personalized mentorship across Pakistan.',
        ], $existingAuthor);
        if ($request->filled('author_name')) {
            $author['name'] = $this->cleanLine((string) $request->input('author_name'), 120);
        }
        if ($request->filled('author_designation')) {
            $author['designation'] = $this->cleanLine((string) $request->input('author_designation'), 120);
        }
        if ($request->filled('author_bio')) {
            $author['bio'] = $this->cleanLine((string) $request->input('author_bio'), 500);
        }

        if ($request->exists('tags')) {
            $tags = $this->parseTags($request->input('tags'));
        } elseif ($isUpdate) {
            $tags = is_array($blog->tags) ? $blog->tags : [];
        } else {
            $tags = ['MDCAT', 'Preparation'];
        }

        $seoTitle = $request->exists('seo_title')
            ? ($this->cleanLine((string) $request->input('seo_title', ''), 255) ?: null)
            : ($isUpdate ? $blog->seo_title : null);
        $metaDescription = $request->exists('meta_description')
            ? ($this->cleanLine((string) $request->input('meta_description', ''), 500) ?: null)
            : ($isUpdate ? $blog->meta_description : null);
        $canonicalUrl = $request->exists('canonical_url')
            ? (trim((string) $request->input('canonical_url', '')) ?: null)
            : ($isUpdate ? $blog->canonical_url : null);

        $payload = [
            'slug' => $slug,
            'title' => $title,
            'category' => $category,
            'read_time' => $request->filled('read_time') ? $this->cleanLine((string) $request->input('read_time'), 50) : ($isUpdate ? $blog->read_time : '5 min read'),
            'image' => $uploadedPath ?: ($isUpdate ? $blog->image : 'frontend/img/blog/blog_1_1.jpg'),
            'author' => $author,
            'tags' => $tags,
            'seo_title' => $seoTitle,
            'meta_description' => $metaDescription,
            'canonical_url' => $canonicalUrl,
            'sort_order' => $request->filled('sort_order') ? (int) $request->input('sort_order') : ($isUpdate ? (int) $blog->sort_order : 0),
        ];
        if ($paragraphs !== null) {
            $payload['content'] = $paragraphs;
        }
        if ($shortDescription !== null) {
            $payload['short_description'] = $shortDescription !== '' ? $shortDescription : ($isUpdate ? $blog->short_description : Str::limit(implode(' ', $paragraphs ?? []), 140));
        }

        $this->applyPublishingState($payload, $blog, $request, $isUpdate, $statusProvided, $existingState);

        $blog->fill($payload);
        $this->syncLegacyDateFields($blog);
    }

    protected function applyPublishingState(array &$payload, Blog $blog, Request $request, bool $isUpdate, bool $statusProvided, array $existingState): void
    {
        $requestedStatus = $statusProvided ? (string) $request->input('status') : null;
        if ($requestedStatus === null && $request->filled('is_published')) {
            $requestedStatus = $request->boolean('is_published') ? Blog::STATUS_PUBLISHED : Blog::STATUS_DRAFT;
        }

        if (! $isUpdate) {
            $status = $requestedStatus ?: Blog::STATUS_DRAFT;
            $publishedAtInput = $request->filled('published_at') ? Carbon::parse($request->input('published_at')) : null;

            if ($status === Blog::STATUS_PUBLISHED) {
                $payload['status'] = Blog::STATUS_PUBLISHED;
                $payload['is_published'] = true;
                $payload['published_at'] = $publishedAtInput ?: now();
                $payload['archived_at'] = null;
            } elseif ($status === Blog::STATUS_SCHEDULED) {
                if (! $publishedAtInput) {
                    throw ValidationException::withMessages(['published_at' => 'A future publication date is required for scheduled articles.']);
                }
                if ($publishedAtInput->lte(now())) {
                    throw ValidationException::withMessages(['published_at' => 'The scheduled publication date must be in the future.']);
                }
                $payload['status'] = Blog::STATUS_SCHEDULED;
                $payload['is_published'] = true;
                $payload['published_at'] = $publishedAtInput;
                $payload['archived_at'] = null;
            } elseif ($status === Blog::STATUS_ARCHIVED) {
                $payload['status'] = Blog::STATUS_ARCHIVED;
                $payload['is_published'] = false;
                $payload['published_at'] = null;
                $payload['archived_at'] = now();
            } else {
                $payload['status'] = Blog::STATUS_DRAFT;
                $payload['is_published'] = false;
                $payload['published_at'] = null;
                $payload['archived_at'] = null;
            }

            return;
        }

        // Existing article: preserve publication state unless explicitly changed.
        if ($requestedStatus === null) {
            $payload['status'] = $existingState['status'] ?? $blog->status ?? Blog::STATUS_PUBLISHED;
            $payload['is_published'] = $existingState['is_published'] ?? (bool) $blog->is_published;
            $payload['published_at'] = $existingState['published_at'] ?? $blog->published_at;
            $payload['archived_at'] = $blog->archived_at;
            return;
        }

        $existingPublishedAt = $blog->published_at;
        $publishedAtInput = $request->filled('published_at') ? Carbon::parse($request->input('published_at')) : null;

        if ($requestedStatus === Blog::STATUS_PUBLISHED) {
            $payload['status'] = Blog::STATUS_PUBLISHED;
            $payload['is_published'] = true;
            if ($publishedAtInput !== null) {
                $payload['published_at'] = $publishedAtInput;
            } elseif (($existingState['status'] ?? $blog->status) === Blog::STATUS_PUBLISHED && $existingPublishedAt !== null) {
                $payload['published_at'] = $existingPublishedAt;
            } else {
                $payload['published_at'] = $existingPublishedAt ?: now();
            }
            $payload['archived_at'] = null;
        } elseif ($requestedStatus === Blog::STATUS_SCHEDULED) {
            $publishedAt = $publishedAtInput ?: $existingPublishedAt;
            if (! $publishedAt) {
                throw ValidationException::withMessages(['published_at' => 'A future publication date is required for scheduled articles.']);
            }
            if ($publishedAt->lte(now()) && ($existingState['status'] ?? null) !== Blog::STATUS_SCHEDULED) {
                throw ValidationException::withMessages(['published_at' => 'The scheduled publication date must be in the future.']);
            }
            $payload['status'] = Blog::STATUS_SCHEDULED;
            $payload['is_published'] = true;
            $payload['published_at'] = $publishedAt;
            $payload['archived_at'] = null;
        } elseif ($requestedStatus === Blog::STATUS_ARCHIVED) {
            $payload['status'] = Blog::STATUS_ARCHIVED;
            $payload['is_published'] = false;
            $payload['published_at'] = $existingPublishedAt;
            $payload['archived_at'] = $blog->archived_at ?: now();
        } else {
            $payload['status'] = Blog::STATUS_DRAFT;
            $payload['is_published'] = false;
            $payload['published_at'] = null;
            $payload['archived_at'] = null;
        }
    }

    protected function syncLegacyDateFields(Blog $blog): void
    {
        $date = $blog->published_at ?: ($blog->created_at ?: now());
        $blog->date_day = $date->format('d');
        $blog->date_month = $date->format('M');
        $blog->date_year = $date->format('Y');
    }

    protected function uniqueGeneratedSlug(string $base, ?int $ignoreId = null): string
    {
        $slug = $base;
        $suffix = 2;
        while ($this->slugTaken($slug, $ignoreId)) {
            $slug = Str::limit($base, 150, '') . '-' . $suffix;
            $suffix++;
        }
        return $slug;
    }

    protected function slugTaken(string $slug, ?int $ignoreId = null): bool
    {
        $blogTaken = Blog::query()
            ->where('slug', $slug)
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->exists();
        if ($blogTaken) {
            return true;
        }

        return BlogSlugRedirect::query()
            ->where('old_slug', $slug)
            ->when($ignoreId, fn ($q) => $q->where('blog_id', '!=', $ignoreId))
            ->exists();
    }

    protected function ensureSlugAvailable(string $slug, ?int $ignoreId): void
    {
        if ($this->slugTaken($slug, $ignoreId)) {
            throw ValidationException::withMessages(['slug' => 'This URL slug is already in use.']);
        }
    }

    protected function parseTags($input): array
    {
        if (is_array($input)) {
            $parts = $input;
        } else {
            $parts = preg_split('/,/', (string) $input) ?: [];
        }

        $tags = [];
        foreach ($parts as $part) {
            $tag = $this->cleanLine((string) $part, 40);
            if ($tag !== '' && ! in_array($tag, $tags, true)) {
                $tags[] = $tag;
            }
            if (count($tags) >= 10) {
                break;
            }
        }

        return $tags;
    }

    protected function sanitizeParagraphs(string $raw): array
    {
        $raw = str_replace("\0", '', $raw);
        $raw = preg_replace('#<(script|style|iframe|object|embed|svg|math|template)\b[^>]*>.*?</\1\s*>#is', ' ', $raw) ?? '';
        $raw = preg_replace('#<(script|style|iframe|object|embed|svg|math|template)\b[^>]*/?>#is', ' ', $raw) ?? '';
        $raw = preg_replace('#<br\s*/?>#i', "\n", $raw) ?? '';
        $raw = preg_replace('#</(p|div|li|h[1-6]|blockquote|tr|section|article)>#i', "\n", $raw) ?? '';
        $raw = preg_replace('#<(p|div|li|h[1-6]|blockquote|tr|section|article)\b[^>]*>#i', '', $raw) ?? '';
        $raw = strip_tags($raw);
        $raw = html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $raw = strip_tags($raw);
        $raw = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', '', $raw) ?? '';

        $lines = preg_split("/\r\n|\n|\r/", $raw) ?: [];
        $paragraphs = [];
        foreach ($lines as $line) {
            $line = trim(preg_replace('/\s+/u', ' ', $line) ?? $line);
            if ($line !== '') {
                $paragraphs[] = $line;
            }
            if (count($paragraphs) >= 200) {
                break;
            }
        }

        return $paragraphs;
    }

    protected function cleanLine(string $value, int $max = 255): string
    {
        $value = str_replace("\0", '', $value);
        $value = strip_tags($value);
        $value = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value) ?? $value;
        $value = trim(preg_replace('/\s+/u', ' ', $value) ?? $value);

        return Str::limit($value, $max, '');
    }

    protected function auditSnapshot(Blog $blog): array
    {
        return [
            'title' => $blog->title,
            'slug' => $blog->slug,
            'category' => $blog->category,
            'status' => $blog->effectiveStatus(),
            'is_published' => (bool) $blog->is_published,
            'published_at' => $blog->published_at?->toIso8601String(),
            'seo_title' => $blog->seo_title,
            'meta_description' => $blog->meta_description,
            'canonical_url' => $blog->canonical_url,
            'has_image' => (bool) $blog->image,
        ];
    }

    protected function removeNewBlogImage(?string $path): void
    {
        if (! $path || ! str_starts_with($path, 'uploads/blogs/')) {
            return;
        }
        $relative = ltrim($path, '/');
        $base = realpath(public_path('uploads/blogs'));
        $full = realpath(public_path($relative));
        if ($base && $full && str_starts_with($full, $base . DIRECTORY_SEPARATOR) && is_file($full)) {
            @unlink($full);
        }
    }
}
