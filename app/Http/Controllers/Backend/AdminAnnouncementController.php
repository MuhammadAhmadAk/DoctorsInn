<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Models\Announcement;
use App\Models\Course;
use App\Services\AuditLogger;
use App\Services\PermissionService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AdminAnnouncementController extends Controller
{
    public function __construct(
        protected PermissionService $rbac,
        protected AuditLogger $audit
    ) {
    }

    public function index(Request $request)
    {
        $search = trim((string) $request->query('search', ''));
        $statusFilter = (string) $request->query('status', '');

        $actor = $this->rbac->actingAdmin();
        $base = Announcement::query();
        $this->rbac->scopeQuery($base, $actor);

        $query = (clone $base)->with(['course', 'creator', 'updater']);

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', '%' . $search . '%')
                    ->orWhere('content', 'like', '%' . $search . '%');
            });
        }

        $now = now();
        if ($statusFilter === Announcement::STATUS_DRAFT) {
            $query->where('status', Announcement::STATUS_DRAFT);
        } elseif ($statusFilter === Announcement::STATUS_SCHEDULED) {
            $query->where(function ($q) use ($now) {
                $q->where('status', Announcement::STATUS_SCHEDULED)
                    ->orWhere(function ($future) use ($now) {
                        $future->where('status', Announcement::STATUS_PUBLISHED)
                            ->where('published_at', '>', $now);
                    });
            });
        } elseif ($statusFilter === Announcement::STATUS_PUBLISHED) {
            $query->where('status', Announcement::STATUS_PUBLISHED)
                ->whereNotNull('published_at')
                ->where('published_at', '<=', $now)
                ->where(function ($q) use ($now) {
                    $q->whereNull('expires_at')->orWhere('expires_at', '>', $now);
                });
        } elseif ($statusFilter === Announcement::STATUS_ARCHIVED) {
            $query->where('status', Announcement::STATUS_ARCHIVED);
        } elseif ($statusFilter === 'expired') {
            $query->where('status', Announcement::STATUS_PUBLISHED)
                ->whereNotNull('expires_at')
                ->where('expires_at', '<=', $now);
        }

        $announcements = $query->latest('created_at')->latest('id')->paginate(15)->withQueryString();

        $counts = [
            'all' => (clone $base)->count(),
            'draft' => (clone $base)->where('status', Announcement::STATUS_DRAFT)->count(),
            'published' => (clone $base)->where('status', Announcement::STATUS_PUBLISHED)
                ->whereNotNull('published_at')->where('published_at', '<=', $now)
                ->where(function ($q) use ($now) {
                    $q->whereNull('expires_at')->orWhere('expires_at', '>', $now);
                })->count(),
            'archived' => (clone $base)->where('status', Announcement::STATUS_ARCHIVED)->count(),
        ];

        return view('backend.announcements.index', compact(
            'announcements',
            'search',
            'statusFilter',
            'counts'
        ));
    }

    public function create()
    {
        $courses = $this->availableCourses();
        $announcement = new Announcement([
            'status' => Announcement::STATUS_DRAFT,
            'audience_type' => Announcement::AUDIENCE_ALL,
        ]);

        return view('backend.announcements.form', compact('announcement', 'courses'));
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        $courseId = $this->resolveCourseId($data);

        $payload = [
            'title' => trim($data['title']),
            'content' => trim($data['content']),
            'audience_type' => $data['audience_type'],
            'course_id' => $courseId,
            'status' => $data['status'],
            'published_at' => $this->resolvePublishedAt($data),
            'expires_at' => ! empty($data['expires_at']) ? Carbon::parse($data['expires_at']) : null,
            'created_by' => $this->rbac->actingAdmin()?->id,
            'updated_by' => $this->rbac->actingAdmin()?->id,
        ];

        if ($payload['status'] === Announcement::STATUS_PUBLISHED && $payload['published_at'] && $payload['published_at']->isFuture()) {
            $payload['status'] = Announcement::STATUS_SCHEDULED;
        }

        if ($payload['status'] === Announcement::STATUS_SCHEDULED && ! $payload['published_at']) {
            return back()->withInput()->with('error', 'Scheduled announcements need a future publication date.');
        }

        $announcement = DB::transaction(function () use ($payload) {
            $announcement = Announcement::create($payload);

            $this->audit->record('announcement.created', $announcement, [], $this->snapshot($announcement), [
                'title' => $announcement->title,
            ]);

            return $announcement;
        });

        return redirect()->route('admin.announcements')
            ->with('success', 'Announcement "' . $announcement->title . '" saved.');
    }

    public function edit(Announcement $announcement)
    {
        $this->authorizeAnnouncement($announcement);
        $courses = $this->availableCourses();
        $announcement->loadMissing('course');

        return view('backend.announcements.form', compact('announcement', 'courses'));
    }

    public function update(Request $request, Announcement $announcement)
    {
        $this->authorizeAnnouncement($announcement);

        $data = $this->validated($request);
        $courseId = $this->resolveCourseId($data);
        $before = $this->snapshot($announcement);

        $payload = [
            'title' => trim($data['title']),
            'content' => trim($data['content']),
            'audience_type' => $data['audience_type'],
            'course_id' => $courseId,
            'status' => $data['status'],
            'published_at' => $this->resolvePublishedAt($data),
            'expires_at' => ! empty($data['expires_at']) ? Carbon::parse($data['expires_at']) : null,
            'updated_by' => $this->rbac->actingAdmin()?->id,
        ];

        if ($payload['status'] === Announcement::STATUS_PUBLISHED && $payload['published_at'] && $payload['published_at']->isFuture()) {
            $payload['status'] = Announcement::STATUS_SCHEDULED;
        }

        if ($payload['status'] === Announcement::STATUS_SCHEDULED && ! $payload['published_at']) {
            return back()->withInput()->with('error', 'Scheduled announcements need a future publication date.');
        }

        DB::transaction(function () use ($announcement, $payload, $before) {
            $announcement->fill($payload)->save();

            $this->audit->record('announcement.updated', $announcement, $before, $this->snapshot($announcement), [
                'title' => $announcement->title,
            ]);
        });

        return redirect()->route('admin.announcements')
            ->with('success', 'Announcement updated.');
    }

    public function publish(Announcement $announcement)
    {
        $this->authorizeAnnouncement($announcement);

        if ($announcement->expires_at && $announcement->expires_at->isPast()) {
            return back()->with('error', 'This announcement already has an expiry date in the past. Update the expiry before publishing.');
        }

        $before = $this->snapshot($announcement);
        DB::transaction(function () use ($announcement, $before) {
            $announcement->status = Announcement::STATUS_PUBLISHED;
            $announcement->published_at = now();
            $announcement->updated_by = $this->rbac->actingAdmin()?->id;
            $announcement->save();

            $this->audit->record('announcement.published', $announcement, $before, $this->snapshot($announcement));
        });

        return back()->with('success', 'Announcement published.');
    }

    public function unpublish(Announcement $announcement)
    {
        $this->authorizeAnnouncement($announcement);

        $before = $this->snapshot($announcement);
        DB::transaction(function () use ($announcement, $before) {
            $announcement->status = Announcement::STATUS_DRAFT;
            $announcement->published_at = null;
            $announcement->updated_by = $this->rbac->actingAdmin()?->id;
            $announcement->save();

            $this->audit->record('announcement.unpublished', $announcement, $before, $this->snapshot($announcement));
        });

        return back()->with('success', 'Announcement unpublished and returned to drafts.');
    }

    public function archive(Announcement $announcement)
    {
        $this->authorizeAnnouncement($announcement);

        $before = $this->snapshot($announcement);
        DB::transaction(function () use ($announcement, $before) {
            $announcement->status = Announcement::STATUS_ARCHIVED;
            $announcement->updated_by = $this->rbac->actingAdmin()?->id;
            $announcement->save();

            $this->audit->record('announcement.archived', $announcement, $before, $this->snapshot($announcement));
        });

        return back()->with('success', 'Announcement archived.');
    }

    public function destroy(Announcement $announcement)
    {
        $this->authorizeAnnouncement($announcement);

        $snapshot = $this->snapshot($announcement);
        $id = $announcement->id;
        $title = $announcement->title;
        DB::transaction(function () use ($announcement, $snapshot, $id, $title) {
            $announcement->delete();

            $this->audit->record('announcement.deleted', ['type' => 'Announcement', 'id' => $id], $snapshot, [], [
                'title' => $title,
            ]);
        });

        return redirect()->route('admin.announcements')->with('success', 'Announcement deleted.');
    }

    protected function validated(Request $request): array
    {
        $data = $request->validate([
            'title' => 'required|string|max:180',
            'content' => 'required|string|max:50000',
            'audience_type' => ['required', Rule::in([Announcement::AUDIENCE_ALL, Announcement::AUDIENCE_COURSE])],
            'course_id' => 'nullable|integer|exists:courses,id',
            'status' => ['required', Rule::in([
                Announcement::STATUS_DRAFT,
                Announcement::STATUS_SCHEDULED,
                Announcement::STATUS_PUBLISHED,
                Announcement::STATUS_ARCHIVED,
            ])],
            'published_at' => 'nullable|date',
            'expires_at' => 'nullable|date',
        ]);

        if ($data['audience_type'] === Announcement::AUDIENCE_COURSE && empty($data['course_id'])) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'course_id' => 'Select a course for course-specific announcements.',
            ]);
        }

        $publishedAt = ! empty($data['published_at']) ? Carbon::parse($data['published_at']) : null;
        $expiresAt = ! empty($data['expires_at']) ? Carbon::parse($data['expires_at']) : null;

        if ($data['status'] === Announcement::STATUS_SCHEDULED) {
            if (! $publishedAt) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'published_at' => 'Scheduled announcements require a publication date.',
                ]);
            }
            if (! $publishedAt->isFuture()) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'published_at' => 'Scheduled announcements must have a future publication date.',
                ]);
            }
        }

        if ($expiresAt && $publishedAt && $expiresAt->lte($publishedAt)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'expires_at' => 'Expiry date must be after the publication date.',
            ]);
        }

        if ($expiresAt && $data['status'] === Announcement::STATUS_PUBLISHED && $expiresAt->isPast()) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'expires_at' => 'Expiry date must be in the future for a published announcement.',
            ]);
        }

        return $data;
    }

    protected function resolveCourseId(array $data): ?int
    {
        if ($data['audience_type'] !== Announcement::AUDIENCE_COURSE) {
            return null;
        }

        $course = Course::query()->findOrFail($data['course_id']);
        abort_unless($this->rbac->canAccessRecord($course), 403, 'You do not have access to that course.');

        return (int) $course->id;
    }

    protected function resolvePublishedAt(array $data): ?Carbon
    {
        if (! empty($data['published_at'])) {
            return Carbon::parse($data['published_at']);
        }

        if ($data['status'] === Announcement::STATUS_PUBLISHED) {
            return now();
        }

        return null;
    }

    protected function authorizeAnnouncement(Announcement $announcement): void
    {
        abort_unless($this->rbac->canAccessRecord($announcement), 403, 'You do not have access to this announcement.');
    }

    protected function availableCourses()
    {
        $query = Course::query()->orderBy('title');
        $this->rbac->scopeQuery($query, $this->rbac->actingAdmin());

        return $query->get(['id', 'title']);
    }

    protected function snapshot(Announcement $announcement): array
    {
        return [
            'title' => $announcement->title,
            'status' => $announcement->status,
            'audience_type' => $announcement->audience_type,
            'course_id' => $announcement->course_id,
            'published_at' => $announcement->published_at?->toDateTimeString(),
            'expires_at' => $announcement->expires_at?->toDateTimeString(),
        ];
    }
}
