<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\CourseHandout;
use App\Services\AuditLogger;
use App\Services\CourseHandoutService;
use App\Services\PermissionService;
use Illuminate\Http\Request;

class AdminHandoutController extends Controller
{
    public function __construct(
        protected PermissionService $rbac,
        protected AuditLogger $audit,
        protected CourseHandoutService $handouts
    ) {
    }

    public function index()
    {
        $actor = $this->rbac->actingAdmin();
        $courseQuery = Course::query();
        $this->rbac->scopeQuery($courseQuery, $actor);
        $courses = $courseQuery->orderBy('title')->get();
        $courseIds = $courses->pluck('id')->all();

        $mappings = CourseHandout::query()
            ->with(['course', 'uploader'])
            ->whereIn('course_id', $courseIds)
            ->orderBy('file_name')
            ->orderBy('course_id')
            ->get();

        $files = $this->handouts->diskFiles()
            ->map(fn ($meta, $name) => array_merge(['file_name' => $name], $meta))
            ->values();

        $mappedNames = $mappings->pluck('file_name')->unique()->all();
        $unmappedFiles = $files->reject(fn ($file) => in_array($file['file_name'], $mappedNames, true))->values();
        $existingNames = $files->pluck('file_name')->all();

        return view('backend.handouts.index', compact(
            'courses', 'mappings', 'unmappedFiles', 'existingNames', 'files'
        ));
    }

    public function assign(Request $request)
    {
        $data = $request->validate([
            'file_name' => 'required|string|max:255',
            'course_id' => 'required|integer|exists:courses,id',
        ]);

        $fileName = $this->handouts->normalizeFileName($data['file_name']);
        if (! $fileName) {
            return back()->with('error', 'Invalid handout filename.');
        }

        if (! $this->handouts->findOnDisk($fileName)) {
            return back()->with('error', 'Handout file was not found in private or legacy handout storage.');
        }

        $course = Course::findOrFail((int) $data['course_id']);
        $actor = $this->rbac->actingAdmin();
        abort_unless($course && $this->rbac->canAccessRecord($course, $actor), 403, 'You do not have access to this course.');

        $existing = CourseHandout::query()
            ->where('course_id', $course->id)
            ->where('file_name', $fileName)
            ->first();
        $before = $existing ? $this->snapshot($existing) : [];

        $mapping = $this->handouts->assign($course, $fileName, $actor);
        if (! $mapping) {
            return back()->with('error', 'Unable to map this handout.');
        }

        $this->audit->record('course.handout_mapped', $mapping, $before, $this->snapshot($mapping), [
            'course_id' => $course->id,
            'file_name' => $fileName,
        ]);

        return back()->with('success', 'Handout assigned to "' . $course->title . '".');
    }

    public function destroy(CourseHandout $handout)
    {
        $course = $handout->course;
        $actor = $this->rbac->actingAdmin();
        abort_unless($course && $this->rbac->canAccessRecord($course, $actor), 403, 'You do not have access to this handout mapping.');

        $before = $this->snapshot($handout);
        $target = ['type' => 'CourseHandout', 'id' => (int) $handout->id];
        $handout->delete();

        $this->audit->record('course.handout_unmapped', $target, $before, [], [
            'course_id' => $course->id,
            'file_name' => $before['file_name'] ?? null,
        ]);

        return back()->with('success', 'Handout mapping removed. The stored file was preserved.');
    }

    protected function snapshot(CourseHandout $handout): array
    {
        return [
            'course_id' => (int) $handout->course_id,
            'file_name' => $handout->file_name,
            'disk' => $handout->disk,
            'path' => $handout->path,
        ];
    }
}
