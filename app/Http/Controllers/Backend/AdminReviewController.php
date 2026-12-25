<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\CourseReview;
use App\Services\AuditLogger;
use App\Services\PermissionService;
use App\Services\SiteContentService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminReviewController extends Controller
{
    public function __construct(
        protected PermissionService $rbac,
        protected AuditLogger $audit
    ) {
    }

    public function index(Request $request)
    {
        $actor = $this->rbac->actingAdmin();
        $canSeeAll = $actor && $this->rbac->hasFullDataScope($actor);

        // 1. Courses breakdown: each course with its review count and average rating
        $courseQuery = Course::query()
            ->withCount(['reviewsList as total_reviews_count'])
            ->withCount(['reviewsList as approved_reviews_count' => fn ($q) => $q->where('status', 'approved')])
            ->withAvg(['reviewsList as avg_rating' => fn ($q) => $q->where('status', 'approved')], 'rating')
            ->orderBy('sort_order')
            ->orderBy('title');

        if (! $canSeeAll) {
            $this->rbac->scopeQuery($courseQuery, $actor);
        }

        $courses = $courseQuery->get();

        $selectedCourseId = $request->query('course_id');
        $selectedStatus   = $request->query('status');
        $searchQuery      = trim((string) $request->query('q'));

        // 2. Reviews query with filters
        $baseQuery = CourseReview::query();
        if (! $canSeeAll) {
            $baseQuery->whereHas('course', function ($courseQuery) use ($actor) {
                $this->rbac->scopeQuery($courseQuery, $actor);
            });
        }

        $query = (clone $baseQuery)->with(['course', 'user'])->latest();

        if ($selectedCourseId) {
            $query->where('course_id', $selectedCourseId);
        }

        if ($selectedStatus && in_array($selectedStatus, ['approved', 'pending', 'rejected'], true)) {
            $query->where('status', $selectedStatus);
        }

        if ($searchQuery !== '') {
            $query->where(function ($q) use ($searchQuery) {
                $q->where('name', 'like', "%{$searchQuery}%")
                  ->orWhere('email', 'like', "%{$searchQuery}%")
                  ->orWhere('comment', 'like', "%{$searchQuery}%");
            });
        }

        $reviews = $query->paginate(15)->withQueryString();

        // 3. Overall KPI stats (data-scoped)
        $totalReviews     = (clone $baseQuery)->count();
        $approvedReviews  = (clone $baseQuery)->where('status', 'approved')->count();
        $overallAvgRating = (clone $baseQuery)->where('status', 'approved')->avg('rating') ?: 5.0;
        $fiveStarCount    = (clone $baseQuery)->where('rating', 5)->count();

        return view('backend.reviews.index', compact(
            'courses',
            'reviews',
            'selectedCourseId',
            'selectedStatus',
            'searchQuery',
            'totalReviews',
            'approvedReviews',
            'overallAvgRating',
            'fiveStarCount'
        ));
    }

    public function toggleStatus(CourseReview $review)
    {
        abort_unless($this->rbac->canAccessCourseRecord($review), 403, 'You do not have access to this review.');

        $newStatus = $review->status === 'approved' ? 'rejected' : 'approved';

        DB::transaction(function () use ($review, $newStatus) {
            $before = [
                'status' => $review->status,
                'course_id' => $review->course_id,
                'rating' => (int) $review->rating,
            ];

            $review->update(['status' => $newStatus]);
            $this->recalculateCourseRating($review->course);

            $this->audit->record('review.status_changed', $review, $before, [
                'status' => $newStatus,
                'course_id' => $review->course_id,
                'rating' => (int) $review->rating,
            ]);
        });

        SiteContentService::flushCache();

        return redirect()->back()->with('success', "Review marked as {$newStatus}.");
    }

    public function destroy(CourseReview $review)
    {
        abort_unless($this->rbac->canAccessCourseRecord($review), 403, 'You do not have access to this review.');

        $course = $review->course;

        DB::transaction(function () use ($review, $course) {
            $before = [
                'status' => $review->status,
                'course_id' => $review->course_id,
                'rating' => (int) $review->rating,
                'name' => $review->name,
            ];

            $review->delete();

            if ($course) {
                $this->recalculateCourseRating($course);
            }

            $this->audit->record('review.deleted', ['type' => 'CourseReview', 'id' => $review->id], $before, [
                'course_id' => $review->course_id,
            ]);
        });

        SiteContentService::flushCache();

        return redirect()->back()->with('success', 'Review deleted successfully.');
    }

    protected function recalculateCourseRating(?Course $course): void
    {
        if (! $course) {
            return;
        }

        $approved = $course->reviewsList()->where('status', 'approved')->get();
        if ($approved->isNotEmpty()) {
            $avgRating = round($approved->avg('rating'), 1);
            $count = $approved->count();
            $course->update([
                'rating'       => (string) $avgRating,
                'rating_count' => $count >= 1000 ? (round($count / 1000, 1) . 'k+') : (string) $count,
            ]);
        } else {
            $course->update([
                'rating'       => '5.0',
                'rating_count' => '0',
            ]);
        }
    }
}
