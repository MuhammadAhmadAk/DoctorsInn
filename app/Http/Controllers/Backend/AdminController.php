<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Models\Blog;
use App\Models\Course;
use App\Models\ElibraryResource;
use App\Models\MockTest;
use App\Models\MockTestQuestion;
use App\Models\SiteContent;
use App\Models\TestAttempt;
use App\Models\User;
use App\Services\AdminSessionService;
use App\Services\AuditLogger;
use App\Services\CourseHandoutService;
use App\Services\PermissionService;
use App\Services\SiteContentService;
use App\Services\TwoFactorService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class AdminController extends Controller
{
    public function __construct(
        protected PermissionService $rbac,
        protected AuditLogger $audit,
        protected AdminSessionService $adminSession,
        protected CourseHandoutService $handouts
    ) {
    }

    /**
     * Show Admin Login Page
     */
    public function showLoginForm()
    {
        if (session()->has('admin_user')) {
            return redirect()->route('admin.dashboard');
        }

        return view('backend.auth.login');
    }

    /**
     * Handle Admin Login
     */
    public function login(Request $request)
    {
        $this->rbac->flushCache();

        $request->validate([
            'email' => 'required|email',
            'password' => 'required|string',
        ]);

        $email = trim(strtolower($request->email));
        $password = $request->password;

        // Database-only authentication (no fallback credentials).
        $isAuthenticated = false;
        $user = null;
        $role = null;

        try {
            $user = \App\Models\User::where('email', $email)->first();
            if (
                $user
                && $user->role !== 'sales_agent'
                && ! $user->isDeletedAccount()
                && $this->rbac->isActiveStaff($user)
                && \Illuminate\Support\Facades\Hash::check($password, $user->password)
            ) {
                $isAuthenticated = true;
                $role = $this->rbac->role($user->role);
            }
        } catch (\Throwable $e) {
            $isAuthenticated = false;
        }

        if ($isAuthenticated && $user) {
            $twoFactor = app(TwoFactorService::class);
            $hasConfirmed = $twoFactor->hasConfirmed($user);

            if (! $twoFactor->isDisabled() && ($hasConfirmed || $twoFactor->isRequired())) {
                $request->session()->regenerate();
                $request->session()->forget('admin_user');
                $purpose = $hasConfirmed ? 'challenge' : 'setup';
                session(['admin_2fa_pending' => $this->adminSession->pendingPayload($user, $purpose)]);

                return redirect()->route($purpose === 'setup' ? 'admin.2fa.setup' : 'admin.2fa.challenge')
                    ->with('success', 'Password verified. Complete two-factor authentication to continue.');
            }

            $this->adminSession->establish($request, $user, false, false);
            $this->audit->recordFor($user, 'admin.login', $user, [], [
                'two_factor' => false,
            ], [], $request);

            return redirect()->intended(route('admin.dashboard'))->with('success', 'Authentication successful. Welcome to DoctorsInn Admin Studio!');
        }

        $this->audit->recordFor(null, 'admin.login_failed', null, [], [], [
            'email' => $email,
        ], $request);

        return back()
            ->withInput($request->only('email'))
            ->with('error', 'Invalid admin credentials. Please verify your email and password.');
    }

    /**
     * Admin Logout
     */
    public function logout(Request $request)
    {
        $actor = $this->rbac->actingAdmin();
        $this->audit->recordFor($actor, 'admin.logout', $actor, [], [], [], $request);

        $this->adminSession->clear($request);
        $request->session()->regenerate();
        $request->session()->regenerateToken();

        return redirect()->route('admin.login')->with('success', 'You have been securely signed out of the Admin Studio.');
    }

    /**
     * Admin Dashboard Overview
     */
    public function dashboard()
    {
        $actor = $this->rbac->actingAdmin();
        $fullScope = $actor && $this->rbac->hasFullDataScope($actor);

        $canViewCourses = $actor && $this->rbac->can($actor, 'courses.view');
        $canViewTests = $actor && $this->rbac->can($actor, 'tests.view');
        $canViewLibrary = $actor && $this->rbac->can($actor, 'library.view');
        $canViewStudents = $actor && $this->rbac->can($actor, 'students.view');

        $courses = [];
        if ($canViewCourses) {
            $courseQuery = Course::query()->where('is_active', true);
            $this->rbac->scopeQuery($courseQuery, $actor);
            $courses = $courseQuery
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get()
                ->mapWithKeys(fn ($c) => [$c->slug => $c->toFrontendArray()])
                ->toArray();
        }

        $hasAttempts = Schema::hasTable('test_attempts');

        $months = collect();
        for ($i = 6; $i >= 0; $i--) {
            $months->push(now()->startOfMonth()->subMonths($i));
        }

        $totalStudents = 0;
        $examDistribution = ['mdcat' => 0, 'nums' => 0, 'army' => 0];
        $studentSeries = array_fill(0, $months->count(), 0);

        if ($canViewStudents) {
            $studentBase = User::query()->where('role', 'student');
            if (! $fullScope) {
                $studentBase->whereHas('enrollments.course', function ($courseQuery) use ($actor) {
                    $this->rbac->scopeQuery($courseQuery, $actor);
                });
            }

            $totalStudents = (clone $studentBase)->count();

            $examCounts = (clone $studentBase)
                ->selectRaw('LOWER(COALESCE(target_exam, ?)) as exam, COUNT(*) as total', ['mdcat'])
                ->groupBy('exam')
                ->pluck('total', 'exam')
                ->toArray();

            $examBuckets = ['mdcat' => 0, 'nums' => 0, 'army' => 0];
            foreach ($examCounts as $exam => $count) {
                $key = 'mdcat';
                if (str_contains((string) $exam, 'nums')) {
                    $key = 'nums';
                } elseif (str_contains((string) $exam, 'army') || str_contains((string) $exam, 'amc')) {
                    $key = 'army';
                }
                $examBuckets[$key] += (int) $count;
            }
            $examTotal = array_sum($examBuckets);
            foreach ($examBuckets as $key => $count) {
                $examDistribution[$key] = $examTotal > 0 ? (int) round(($count / $examTotal) * 100) : 0;
            }

            $studentSeries = $months->map(function ($month) use ($studentBase) {
                return (clone $studentBase)
                    ->whereBetween('created_at', [$month, $month->copy()->endOfMonth()])
                    ->count();
            })->all();
        }

        $totalAttempts = 0;
        $attemptSeries = array_fill(0, $months->count(), 0);
        $recentAttempts = collect();

        if ($canViewTests && $hasAttempts) {
            $attemptBase = TestAttempt::query();
            if (! $fullScope) {
                $attemptBase->whereHas('mockTest', function ($testQuery) use ($actor) {
                    $this->rbac->scopeQuery($testQuery, $actor);
                });
            }

            $totalAttempts = (clone $attemptBase)->count();

            $attemptSeries = $months->map(function ($month) use ($attemptBase) {
                return (clone $attemptBase)
                    ->whereBetween('created_at', [$month, $month->copy()->endOfMonth()])
                    ->count();
            })->all();

            if ($canViewStudents) {
                $recentQuery = (clone $attemptBase)->with('user');
                if (! $fullScope) {
                    $recentQuery->whereHas('user', function ($userQuery) use ($actor) {
                        $userQuery->where('role', 'student')
                            ->whereHas('enrollments.course', function ($courseQuery) use ($actor) {
                                $this->rbac->scopeQuery($courseQuery, $actor);
                            });
                    });
                }
                $recentAttempts = $recentQuery->orderByDesc('created_at')->limit(4)->get();
            }
        }

        $totalDownloads = 0;
        if ($canViewLibrary) {
            $resourceQuery = ElibraryResource::query();
            $this->rbac->scopeQuery($resourceQuery, $actor);
            $totalDownloads = (int) $resourceQuery->sum('downloads');
        }

        $chartData = [
            'labels' => $months->map(fn ($m) => $m->format('M'))->all(),
            'attempts' => $attemptSeries,
            'students' => $studentSeries,
            'exam_distribution' => array_values($examDistribution),
            'exam_labels' => ['MDCAT', 'NUMS', 'Army/AMC'],
        ];

        $tests = [];
        $resources = [];
        $blogs = [];

        return view('backend.dashboard', compact(
            'courses', 'tests', 'resources', 'blogs',
            'totalStudents', 'totalAttempts', 'totalDownloads',
            'recentAttempts', 'examDistribution', 'chartData',
            'canViewCourses', 'canViewTests', 'canViewLibrary', 'canViewStudents'
        ));
    }

    /**
     * Manage Courses & Batches (Direct from Database)
     */
    public function courses()
    {
        $query = Course::query();
        $this->rbac->scopeQuery($query);

        $courses = $query
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->mapWithKeys(fn ($c) => [$c->slug => $c->toFrontendArray()])
            ->toArray();

        return view('backend.courses.index', compact('courses'));
    }

    /**
     * Show Form to Add New Course (Multi-Subject Structure)
     */
    public function createCourse()
    {
        return view('backend.courses.create', ['maxUploadMb' => $this->uploadLimitMb()]);
    }

    /**
     * Show Form to Edit Existing Course & Curriculum
     */
    public function editCourse($slug)
    {
        $course = Course::where('slug', $slug)->first();
        if (!$course) {
            return redirect()->route('admin.courses')->with('error', 'Course not found in database.');
        }
        abort_unless($this->rbac->canAccessRecord($course), 403, 'You do not have access to this course.');
        return view('backend.courses.create', ['course' => $course, 'maxUploadMb' => $this->uploadLimitMb()]);
    }

    /**
     * Effective PHP upload limit in megabytes.
     */
    protected function uploadLimitMb(): float
    {
        $toBytes = static function (string $value): int {
            $value = trim($value);
            if ($value === '' || $value === '-1') {
                return 0;
            }
            $unit = strtolower(substr($value, -1));
            $number = (float) $value;

            return (int) match ($unit) {
                'g' => $number * 1073741824,
                'm' => $number * 1048576,
                'k' => $number * 1024,
                default => $number,
            };
        };

        $upload = $toBytes((string) ini_get('upload_max_filesize'));
        $post = $toBytes((string) ini_get('post_max_size'));
        $bytes = $upload > 0 ? $upload : $post;
        if ($post > 0) {
            $bytes = $bytes > 0 ? min($bytes, $post) : $post;
        }

        return round(max(1, $bytes) / 1048576, 1);
    }

    /**
     * Store or Update Course (Persisted to DB + Cache Flushed)
     */
    public function storeCourse(Request $request)
    {
        $request->validate([
            'title' => 'required|string|max:255',
            'category' => 'required|string',
            'price' => 'required',
            'duration' => 'required|string',
            'thumbnail' => 'nullable|image|mimes:jpeg,png,jpg,webp,avif,gif|max:8192',
        ]);

        $slug = $request->input('slug') ?: Str::slug($request->title);
        $catMap = [
            'mdcat' => 'MDCAT',
            'nums' => 'NUMS',
            'army' => 'Army / AMC',
            'past_papers' => 'FLPs / Past Papers',
        ];
        $category = strtolower($request->category);

        $imagePath = $request->input('existing_image');
        if ($request->hasFile('thumbnail')) {
            $imagePath = SiteContentService::uploadImage($request->file('thumbnail'), 'courses');
        }

        // Process Curriculum / Modules JSON
        $curriculum = null;
        if ($request->filled('curriculum_json')) {
            $decoded = json_decode($request->input('curriculum_json'), true);
            if (is_array($decoded)) {
                $curriculum = $decoded;
            }
        } elseif ($request->filled('curriculum')) {
            $curriculum = is_array($request->curriculum) ? $request->curriculum : json_decode($request->curriculum, true);
        }

        // Calculate dynamic lecture and quiz counts from modules hierarchy
        $totalTopics = 0;
        $totalQuizzes = 0;
        $totalModules = is_array($curriculum) ? count($curriculum) : 0;
        if (is_array($curriculum)) {
            foreach ($curriculum as $mod) {
                if (!empty($mod['chapters']) && is_array($mod['chapters'])) {
                    foreach ($mod['chapters'] as $ch) {
                        if (!empty($ch['topics']) && is_array($ch['topics'])) {
                            foreach ($ch['topics'] as $top) {
                                if (!empty($top['isQuiz']) || ($top['type'] ?? '') === 'quiz') {
                                    $totalQuizzes++;
                                } else {
                                    $totalTopics++;
                                }
                            }
                        }
                    }
                }
            }
        }

        $lessonsBadge = $request->input('lessons');
        if (empty($lessonsBadge) && ($totalTopics > 0 || $totalQuizzes > 0)) {
            $lessonsBadge = "{$totalTopics} Lectures • {$totalQuizzes} Quizzes";
        } elseif (empty($lessonsBadge)) {
            $lessonsBadge = "{$totalModules} Modules";
        }

        $existing = Course::where('slug', $slug)->first();
        $actor = $this->rbac->actingAdmin();
        if ($existing) {
            abort_unless(
                $actor && $this->rbac->can($actor, 'courses.edit') && $this->rbac->canAccessRecord($existing, $actor),
                403,
                'You are not authorized to edit this course.'
            );
        } else {
            abort_unless(
                $actor && $this->rbac->can($actor, 'courses.create'),
                403,
                'You are not authorized to create a course.'
            );
        }

        $finalImage = $imagePath ?: ($existing ? $existing->image : 'frontend/img/course/course1-1.jpg');
        $uploadedPath = $request->hasFile('thumbnail') ? $imagePath : null;
        $before = $existing ? $this->courseSnapshot($existing) : [];

        $payload = [
            'title' => $request->title,
            'category' => $category,
            'category_name' => $catMap[$category] ?? strtoupper($category),
            'price' => $request->price,
            'original_price' => $request->input('original_price'),
            'duration' => $request->duration,
            'lessons' => $lessonsBadge,
            'students' => $request->input('students', '500+ Students'),
            'instructor' => $request->input('instructor', 'DoctorsInn Medical Faculty Panel'),
            'success_badge' => $request->input('success_badge', '300+ Qualifiers in Top Medical Colleges'),
            'overview' => $request->input('overview', 'Structured medical entry test preparation batch.'),
            'image' => $finalImage,
            'detail_image' => $finalImage,
            'curriculum' => $curriculum,
            'is_featured' => true,
            'is_active' => true,
        ];

        try {
            $course = DB::transaction(function () use ($existing, $payload, $slug, $actor, $before) {
                if ($existing) {
                    $existing->fill($payload)->save();
                    $this->audit->record('course.updated', $existing, $before, $this->courseSnapshot($existing));
                    $saved = $existing;
                } else {
                    $payload['slug'] = $slug;
                    $payload['created_by'] = $actor?->id;
                    $saved = Course::create($payload);
                    $this->audit->record('course.created', $saved, [], $this->courseSnapshot($saved));
                }

                $this->handouts->syncFromCurriculum($saved, $actor);

                return $saved;
            });
        } catch (\Throwable $e) {
            if ($uploadedPath) {
                SiteContentService::deleteImage($uploadedPath);
            }
            throw $e;
        }

        SiteContentService::flushCache();

        return redirect()->route('admin.courses')->with('success', 'Course "' . $request->title . '" and 3-Tier Curriculum saved successfully!');
    }

    public function deleteCourse($slug)
    {
        $course = Course::where('slug', $slug)->first();
        if ($course) {
            abort_unless($this->rbac->canAccessRecord($course), 403, 'You do not have access to this course.');
            $before = $this->courseSnapshot($course);
            $target = ['type' => 'Course', 'id' => (int) $course->id];
            DB::transaction(function () use ($course, $before, $target) {
                $course->delete();
                $this->audit->record('course.deleted', $target, $before, [], ['slug' => $course->slug]);
            });
        }
        SiteContentService::flushCache();
        return redirect()->route('admin.courses')->with('success', 'Course permanently removed from database.');
    }

    protected function courseSnapshot(Course $course): array
    {
        return [
            'title' => $course->title,
            'slug' => $course->slug,
            'category' => $course->category,
            'price' => $course->price,
            'is_active' => (bool) $course->is_active,
        ];
    }

    /**
     * Handle Direct Course Resource / PDF Notes Upload
     */
    public function uploadCourseResource(Request $request)
    {
        $request->validate([
            'resource' => 'required|file|mimes:pdf,doc,docx,zip,ppt,pptx|max:102400',
            'course_id' => 'nullable|integer|exists:courses,id',
        ]);

        if (!$request->hasFile('resource') || !$request->file('resource')->isValid()) {
            return response()->json(['success' => false, 'message' => 'Invalid or missing document file.'], 400);
        }

        $file = $request->file('resource');
        $allowed = ['pdf', 'doc', 'docx', 'zip', 'ppt', 'pptx'];
        $originalExt = strtolower($file->getClientOriginalExtension() ?: '');
        $extension = in_array($originalExt, $allowed, true) ? $originalExt : strtolower((string) $file->guessExtension());
        if (! in_array($extension, $allowed, true)) {
            $extension = 'pdf';
        }

        $originalName = pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME);
        $safeBase = Str::slug($originalName) ?: 'handout';
        $filename = $safeBase . '-' . time() . '-' . Str::random(10) . '.' . $extension;

        $actor = $this->rbac->actingAdmin();
        $mappedCourse = null;
        if ($request->filled('course_id')) {
            $mappedCourse = Course::find((int) $request->input('course_id'));
            abort_unless(
                $mappedCourse && $actor && $this->rbac->canAccessRecord($mappedCourse, $actor),
                403,
                'You are not authorized to upload handouts for this course.'
            );
        }

        $stored = Storage::disk('learning')->putFileAs('handouts', $file, $filename);
        if (! $stored) {
            return response()->json(['success' => false, 'message' => 'Unable to store the handout securely.'], 500);
        }

        $relativePath = 'handouts/' . $filename;
        $fileSizeBytes = (int) Storage::disk('learning')->size($relativePath);
        $formattedSize = round($fileSizeBytes / 1024, 1) . ' KB';
        $secureUrl = route('course.handout', ['file' => $filename]);

        $mapping = $mappedCourse
            ? $this->handouts->assign($mappedCourse, $filename, $actor, [
                'original_name' => $file->getClientOriginalName(),
            ])
            : null;

        $this->audit->record('course.handout_uploaded', $mapping ?: 'CourseHandout', [], [
            'filename' => $filename,
            'original_name' => $file->getClientOriginalName(),
            'size_bytes' => $fileSizeBytes,
            'course_id' => $mappedCourse?->id,
        ], [
            'storage' => 'learning',
        ]);

        return response()->json([
            'success' => true,
            'url' => $secureUrl,
            'relative_url' => $secureUrl,
            'file' => $filename,
            'filename' => $file->getClientOriginalName(),
            'size' => $formattedSize,
        ]);
    }

    /**
     * Manage Mock Tests & Questions
     */
    public function tests()
    {
        $query = MockTest::query()->with('questionBank');
        $this->rbac->scopeQuery($query);

        $tests = $query
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->mapWithKeys(fn ($t) => [$t->slug => $t->toFrontendArray()])
            ->toArray();

        $actor = $this->rbac->actingAdmin();
        $fullScope = $actor && $this->rbac->hasFullDataScope($actor);
        $attemptQuery = TestAttempt::query();
        if (! $fullScope) {
            $attemptQuery->whereHas('mockTest', function ($testQuery) use ($actor) {
                $this->rbac->scopeQuery($testQuery, $actor);
            });
        }

        $attemptCounts = (clone $attemptQuery)
            ->whereNotNull('mock_test_id')
            ->selectRaw('mock_test_id, count(*) as total')
            ->groupBy('mock_test_id')
            ->pluck('total', 'mock_test_id');

        $totalAttempts = (int) (clone $attemptQuery)->count();
        $passingRate = $totalAttempts > 0
            ? round((clone $attemptQuery)->where('passed', true)->count() / $totalAttempts * 100, 1)
            : 0.0;
        $questionBankSize = array_sum(array_map(fn ($t) => count($t['questions'] ?? []), $tests));

        return view('backend.tests.index', compact('tests', 'attemptCounts', 'totalAttempts', 'passingRate', 'questionBankSize'));
    }

    public function storeTest(Request $request)
    {
        $request->validate([
            'title' => 'required|string|max:255',
            'category' => 'required|string|max:50',
            'duration_minutes' => 'required|integer|min:1',
            'passing_percentage' => 'required|integer|min:1|max:100',
        ]);

        $slug = $request->input('slug') ?: Str::slug($request->title);
        $catMap = ['mdcat' => 'MDCAT', 'nums' => 'NUMS', 'army' => 'Army / AMC'];
        $category = strtolower($request->category);

        $existing = MockTest::where('slug', $slug)->first();
        $actor = $this->rbac->actingAdmin();
        if ($existing) {
            abort_unless(
                $actor && $this->rbac->can($actor, 'tests.edit') && $this->rbac->canAccessRecord($existing, $actor),
                403,
                'You are not authorized to edit this mock test.'
            );
        } else {
            abort_unless(
                $actor && $this->rbac->can($actor, 'tests.create'),
                403,
                'You are not authorized to create a mock test.'
            );
        }

        $payload = [
            'title' => $request->title,
            'category' => $category,
            'category_name' => $catMap[$category] ?? strtoupper($category),
            'badge' => $request->input('badge', 'High Yield'),
            'duration_minutes' => (int) $request->duration_minutes,
            'passing_percentage' => (int) $request->passing_percentage,
            'marks_per_question' => (int) $request->input('marks_per_question', 1),
            'difficulty' => $request->input('difficulty', 'Medium'),
            'description' => $request->input('description', 'Medical mock test practice session.'),
            'is_active' => true,
        ];

        $before = $existing ? $this->testSnapshot($existing) : [];
        if ($existing) {
            DB::transaction(function () use ($existing, $payload, $before) {
                $existing->fill($payload)->save();
                $this->audit->record('test.updated', $existing, $before, $this->testSnapshot($existing));
            });
            $test = $existing;
        } else {
            $payload['slug'] = $slug;
            $payload['created_by'] = $actor?->id;
            $test = DB::transaction(function () use ($payload) {
                $test = MockTest::create($payload);
                $this->audit->record('test.created', $test, [], $this->testSnapshot($test));
                return $test;
            });
        }

        return redirect()
            ->route('admin.tests.questions', $test->slug)
            ->with('success', 'Mock test "' . $test->title . '" saved. Add its MCQs below.');
    }

    protected function testSnapshot(MockTest $test): array
    {
        return [
            'title' => $test->title,
            'slug' => $test->slug,
            'category' => $test->category,
            'duration_minutes' => (int) $test->duration_minutes,
            'passing_percentage' => (int) $test->passing_percentage,
            'is_active' => (bool) $test->is_active,
            'total_questions' => (int) $test->total_questions,
        ];
    }

    public function testQuestions(string $slug)
    {
        $test = MockTest::where('slug', $slug)->firstOrFail();
        abort_unless($this->rbac->canAccessRecord($test), 403, 'You do not have access to this mock test.');
        $questions = $test->questionBank()->get();

        $editing = null;
        if ($editId = request('edit')) {
            $editing = $questions->firstWhere('id', (int) $editId);
        }

        return view('backend.tests.questions', compact('test', 'questions', 'editing'));
    }

    public function storeQuestion(Request $request, string $slug)
    {
        $test = MockTest::where('slug', $slug)->firstOrFail();
        abort_unless($this->rbac->canAccessRecord($test), 403, 'You do not have access to this mock test.');
        $data = $this->validatedQuestion($request);
        $data['sort_order'] = $request->filled('sort_order')
            ? (int) $request->input('sort_order')
            : (int) $test->questionBank()->max('sort_order') + 1;

        DB::transaction(function () use ($test, $data) {
            $question = $test->questionBank()->create($data);
            $this->syncQuestionCount($test);
            $this->audit->record('test.question_created', $question, [], $this->questionSnapshot($question), [
                'test_id' => $test->id,
                'test_slug' => $test->slug,
            ]);
        });

        return redirect()
            ->route('admin.tests.questions', $test->slug)
            ->with('success', 'MCQ added to "' . $test->title . '".');
    }

    public function updateQuestion(Request $request, string $slug, MockTestQuestion $question)
    {
        $test = MockTest::where('slug', $slug)->firstOrFail();
        abort_unless($question->mock_test_id === $test->id, 404);
        abort_unless($this->rbac->canAccessRecord($test), 403, 'You do not have access to this mock test.');

        $data = $this->validatedQuestion($request);
        $data['sort_order'] = $request->filled('sort_order')
            ? (int) $request->input('sort_order')
            : $question->sort_order;

        $before = $this->questionSnapshot($question);
        DB::transaction(function () use ($question, $data, $test, $before) {
            $question->update($data);
            $this->syncQuestionCount($test);
            $this->audit->record('test.question_updated', $question, $before, $this->questionSnapshot($question), [
                'test_id' => $test->id,
                'test_slug' => $test->slug,
            ]);
        });

        return redirect()
            ->route('admin.tests.questions', $test->slug)
            ->with('success', 'MCQ updated.');
    }

    public function deleteQuestion(string $slug, MockTestQuestion $question)
    {
        $test = MockTest::where('slug', $slug)->firstOrFail();
        abort_unless($question->mock_test_id === $test->id, 404);
        abort_unless($this->rbac->canAccessRecord($test), 403, 'You do not have access to this mock test.');

        $before = $this->questionSnapshot($question);
        $target = ['type' => 'MockTestQuestion', 'id' => (int) $question->id];
        DB::transaction(function () use ($question, $test, $before, $target) {
            $question->delete();
            $this->syncQuestionCount($test);
            $this->audit->record('test.question_deleted', $target, $before, [], [
                'test_id' => $test->id,
                'test_slug' => $test->slug,
            ]);
        });

        return redirect()
            ->route('admin.tests.questions', $test->slug)
            ->with('success', 'MCQ deleted.');
    }

    protected function questionSnapshot(MockTestQuestion $question): array
    {
        return [
            'subject' => $question->subject,
            'question' => $question->question,
            'correct_option' => $question->correct_option,
            'sort_order' => (int) $question->sort_order,
            'is_active' => (bool) $question->is_active,
        ];
    }

    protected function validatedQuestion(Request $request): array
    {
        $data = $request->validate([
            'subject' => ['nullable', 'string', 'max:80'],
            'question' => ['required', 'string', 'max:2000'],
            'options' => ['required', 'array'],
            'options.A' => ['required', 'string', 'max:500'],
            'options.B' => ['required', 'string', 'max:500'],
            'options.C' => ['required', 'string', 'max:500'],
            'options.D' => ['required', 'string', 'max:500'],
            'correct_option' => ['required', 'in:A,B,C,D'],
            'explanation' => ['nullable', 'string', 'max:2000'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
        ]);

        return [
            'subject' => trim((string) ($data['subject'] ?? '')) ?: 'General',
            'question' => $data['question'],
            'options' => [
                'A' => $data['options']['A'],
                'B' => $data['options']['B'],
                'C' => $data['options']['C'],
                'D' => $data['options']['D'],
            ],
            'correct_option' => $data['correct_option'],
            'explanation' => $data['explanation'] ?? null,
            'is_active' => true,
        ];
    }

    protected function syncQuestionCount(MockTest $test): void
    {
        $test->forceFill(['total_questions' => $test->questionBank()->count()])->save();
    }

    public function deleteTest($slug)
    {
        $test = MockTest::where('slug', $slug)->first();
        if ($test) {
            abort_unless($this->rbac->canAccessRecord($test), 403, 'You do not have access to this mock test.');
            $before = $this->testSnapshot($test);
            $target = ['type' => 'MockTest', 'id' => (int) $test->id];
            DB::transaction(function () use ($test, $before, $target) {
                $test->delete();
                $this->audit->record('test.deleted', $target, $before, [], ['slug' => $test->slug]);
            });
        }
        SiteContentService::flushCache();
        return redirect()->route('admin.tests')->with('success', 'Mock test deleted.');
    }

    /**
     * Manage E-Library Vault
     */
    public function elibrary()
    {
        $query = ElibraryResource::query();
        $this->rbac->scopeQuery($query);
        $resources = $query
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->map(fn ($r) => $r->toFrontendArray())
            ->values()
            ->all();

        return view('backend.elibrary.index', compact('resources'));
    }

    public function storeResource(Request $request)
    {
        $request->validate([
            'title' => 'required|string|max:255',
            'category' => 'required|string|max:60',
            'subject' => 'nullable|string|max:80',
            'file' => 'nullable|file|max:20480|mimes:pdf,doc,docx,ppt,pptx,zip',
        ]);

        $slug = $request->input('slug') ?: Str::slug($request->title);

        $existing = ElibraryResource::where('slug', $slug)->first();
        $actor = $this->rbac->actingAdmin();
        if ($existing) {
            abort_unless(
                $actor && $this->rbac->can($actor, 'library.edit') && $this->rbac->canAccessRecord($existing, $actor),
                403,
                'You are not authorized to edit this resource.'
            );
        } else {
            abort_unless(
                $actor && $this->rbac->can($actor, 'library.create'),
                403,
                'You are not authorized to create a resource.'
            );
        }

        $data = [
            'title' => $request->title,
            'category' => strtolower($request->category),
            'exam_category' => strtolower($request->input('exam_category', $request->category)),
            'category_name' => ucwords(str_replace('-', ' ', $request->category)),
            'subject' => $request->input('subject', 'All Subjects'),
            'badge' => $request->input('badge', 'Free PDF'),
            'pages' => $request->input('pages') ?: 'N/A',
            'size' => $request->input('size') ?: '3.5 MB',
            'description' => $request->input('description', 'Official study guide and notes.'),
            'file_name' => $slug . '.pdf',
            'is_active' => true,
        ];

        $oldPrivatePath = null;
        $newPrivatePath = null;
        if ($request->hasFile('file')) {
            $file = $request->file('file');
            $allowed = ['pdf', 'doc', 'docx', 'ppt', 'pptx', 'zip'];
            $originalExt = strtolower($file->getClientOriginalExtension() ?: '');
            $extension = in_array($originalExt, $allowed, true) ? $originalExt : strtolower((string) $file->guessExtension());
            if (! in_array($extension, $allowed, true)) {
                $extension = 'pdf';
            }

            $storedName = $slug . '-' . Str::lower(Str::random(12)) . '.' . $extension;
            $stored = Storage::disk('learning')->putFileAs('elibrary', $file, $storedName);
            if (! $stored) {
                return back()->withInput()->with('error', 'Unable to store the resource file securely.');
            }
            $newPrivatePath = 'elibrary/' . $storedName;

            $sizeBytes = (int) $file->getSize();
            $absolute = Storage::disk('learning')->path('elibrary/' . $storedName);

            $data['file_name'] = $file->getClientOriginalName();
            $data['file_path'] = 'learning:' . $newPrivatePath;
            $data['format'] = strtoupper($extension);
            $data['size'] = $this->humanFileSize($sizeBytes);

            $detectedPages = $this->detectPageCount($absolute, $extension);
            if ($detectedPages) {
                $data['pages'] = $detectedPages . ' Pages';
            }

            if ($existing && str_starts_with((string) $existing->file_path, 'learning:elibrary/')) {
                $oldPrivatePath = substr((string) $existing->file_path, strlen('learning:'));
            }
        }

        $before = $existing ? $this->resourceSnapshot($existing) : [];
        try {
            $resource = DB::transaction(function () use ($existing, $data, $slug, $actor, $before) {
                if ($existing) {
                    $existing->fill($data)->save();
                    $this->audit->record('library_resource.updated', $existing, $before, $this->resourceSnapshot($existing));
                    return $existing;
                }
                $data['slug'] = $slug;
                $data['created_by'] = $actor?->id;
                $resource = ElibraryResource::create($data);
                $this->audit->record('library_resource.created', $resource, [], $this->resourceSnapshot($resource));
                return $resource;
            });
        } catch (\Throwable $e) {
            if ($newPrivatePath !== null && $newPrivatePath !== $oldPrivatePath) {
                Storage::disk('learning')->delete($newPrivatePath);
            }
            throw $e;
        }

        if ($oldPrivatePath !== null && $oldPrivatePath !== $newPrivatePath) {
            Storage::disk('learning')->delete($oldPrivatePath);
        }

        SiteContentService::flushCache();

        return redirect()->route('admin.elibrary')->with('success', 'Resource "' . $request->title . '" published!');
    }

    protected function resourceSnapshot(ElibraryResource $resource): array
    {
        return [
            'title' => $resource->title,
            'slug' => $resource->slug,
            'category' => $resource->category,
            'exam_category' => $resource->exam_category,
            'format' => $resource->format,
            'size' => $resource->size,
            'pages' => $resource->pages,
            'is_active' => (bool) $resource->is_active,
            'has_file' => ! empty($resource->file_path),
        ];
    }

    public function deleteResource($slug)
    {
        $resource = ElibraryResource::where('slug', $slug)->first();

        if ($resource) {
            abort_unless($this->rbac->canAccessRecord($resource), 403, 'You do not have access to this resource.');
            $path = (string) $resource->file_path;
            $before = $this->resourceSnapshot($resource);
            $target = ['type' => 'ElibraryResource', 'id' => (int) $resource->id];

            DB::transaction(function () use ($resource, $before, $target) {
                $resource->delete();
                $this->audit->record('library_resource.deleted', $target, $before, [], ['slug' => $resource->slug]);
            });

            if (str_starts_with($path, 'learning:elibrary/')) {
                Storage::disk('learning')->delete(substr($path, strlen('learning:')));
            } elseif ($path !== '' && str_starts_with(str_replace('\\', '/', $path), 'uploads/elibrary/')) {
                $absolute = public_path($path);
                if (is_file($absolute)) {
                    @unlink($absolute);
                }
            }
        }

        SiteContentService::flushCache();

        return redirect()->route('admin.elibrary')->with('success', 'E-Library resource deleted.');
    }

    protected function detectPageCount(string $absolutePath, string $extension): ?int
    {
        if ($extension === 'pdf') {
            $content = @file_get_contents($absolutePath);
            if ($content === false) {
                return null;
            }

            preg_match_all('/\/Type\s*\/Page(?![s])/', $content, $pageObjects);
            $pages = count($pageObjects[0]);

            if ($pages === 0 && preg_match_all('/\/Count\s+(\d+)/', $content, $counts)) {
                $pages = $counts[1] ? (int) max(array_map('intval', $counts[1])) : 0;
            }

            return $pages > 0 ? $pages : null;
        }

        if (in_array($extension, ['docx', 'pptx', 'zip'], true) && class_exists(\ZipArchive::class)) {
            $zip = new \ZipArchive();
            if ($zip->open($absolutePath) === true) {
                $appXml = $zip->getFromName('docProps/app.xml');
                $zip->close();

                if ($appXml !== false) {
                    if (preg_match('/<Pages>(\d+)<\/Pages>/', $appXml, $match) && (int) $match[1] > 0) {
                        return (int) $match[1];
                    }
                    if (preg_match('/<Slides>(\d+)<\/Slides>/', $appXml, $match) && (int) $match[1] > 0) {
                        return (int) $match[1];
                    }
                }
            }
        }

        return null;
    }

    protected function humanFileSize(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes . ' B';
        }
        if ($bytes < 1048576) {
            return round($bytes / 1024, 1) . ' KB';
        }

        return round($bytes / 1048576, 1) . ' MB';
    }

    /**
     * Manage Blog & Articles
     */
    public function blogs()
    {
        $query = Blog::query();
        $this->rbac->scopeQuery($query);

        $blogs = $query
            ->where('is_published', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->mapWithKeys(fn ($b) => [$b->slug => $b->toFrontendArray()])
            ->toArray();

        return view('backend.blogs.index', compact('blogs'));
    }

    public function storeBlog(Request $request)
    {
        $request->validate([
            'title' => 'required|string|max:255',
            'category' => 'required|string|max:80',
            'short_description' => 'nullable|string',
            'content' => 'nullable|string',
            'image_file' => 'nullable|image|mimes:jpeg,png,jpg,webp,avif,gif|max:8192',
        ]);

        $slug = $request->input('slug') ?: Str::slug($request->title);
        $existing = Blog::where('slug', $slug)->first();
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

        $imagePath = $request->input('existing_image');
        if ($request->hasFile('image_file')) {
            $imagePath = SiteContentService::uploadImage($request->file('image_file'), 'blogs');
        }

        $rawBody = trim(strip_tags((string) $request->input('content', 'Medical preparation article.')));
        $paragraphs = array_values(array_filter(array_map('trim', preg_split("/\r\n|\n|\r/", $rawBody) ?: [])));
        if (empty($paragraphs)) {
            $paragraphs = ['Medical entry test preparation guide by DoctorsInn Academic Faculty.'];
        }

        $uploadedPath = $request->hasFile('image_file') ? $imagePath : null;
        $before = $existing ? $this->legacyBlogSnapshot($existing) : [];

        $payload = [
            'title' => $request->title,
            'category' => $request->category,
            'short_description' => $request->input('short_description') ?: Str::limit($rawBody, 140),
            'content' => $paragraphs,
            'image' => $imagePath ?: 'frontend/img/blog/blog_1_1.jpg',
            'read_time' => $request->input('read_time', '5 min read'),
            'author' => [
                'name' => $request->input('author_name', 'DoctorsInn Academic Team'),
                'designation' => 'Senior Medical Mentors',
                'image' => 'frontend/img/blog/blog-author.jpg',
                'bio' => 'DoctorsInn provides high-yield MDCAT, NUMS & AMC entry test preparation, comprehensive mock series, and personalized mentorship across Pakistan.',
            ],
            'tags' => ['MDCAT', 'Preparation'],
            'date_day' => date('d'),
            'date_month' => date('M'),
            'date_year' => date('Y'),
            'is_published' => true,
        ];

        try {
            DB::transaction(function () use ($existing, $payload, $slug, $actor, $before) {
                if ($existing) {
                    $existing->fill($payload)->save();
                    $this->audit->record('blog.updated', $existing, $before, $this->legacyBlogSnapshot($existing));
                } else {
                    $payload['slug'] = $slug;
                    $payload['created_by'] = $actor?->id;
                    $blog = Blog::create($payload);
                    $this->audit->record('blog.created', $blog, [], $this->legacyBlogSnapshot($blog));
                }
            });
        } catch (\Throwable $e) {
            if ($uploadedPath) {
                SiteContentService::deleteImage($uploadedPath);
            }
            throw $e;
        }

        SiteContentService::flushCache();

        return redirect()->route('admin.blogs')->with('success', 'Article "' . $request->title . '" saved and published!');
    }

    protected function legacyBlogSnapshot(Blog $blog): array
    {
        return [
            'title' => $blog->title,
            'slug' => $blog->slug,
            'category' => $blog->category,
            'is_published' => (bool) $blog->is_published,
            'status' => $blog->status,
        ];
    }

    public function deleteBlog($slug)
    {
        $blog = Blog::where('slug', $slug)->first();
        if ($blog) {
            abort_unless($this->rbac->canAccessRecord($blog), 403, 'You do not have access to this article.');
            $before = $this->legacyBlogSnapshot($blog);
            $target = ['type' => 'Blog', 'id' => (int) $blog->id];
            DB::transaction(function () use ($blog, $before, $target) {
                $blog->delete();
                $this->audit->record('blog.deleted', $target, $before, [], ['slug' => $blog->slug]);
            });
        }
        SiteContentService::flushCache();
        return redirect()->route('admin.blogs')->with('success', 'Article deleted.');
    }

    /**
     * Manage Enrolled Students
     */
    public function students(Request $request)
    {
        $search = trim((string) $request->query('search', ''));
        $hasAttempts = Schema::hasTable('test_attempts');

        $actor = $this->rbac->actingAdmin();
        $fullScope = $actor && $this->rbac->hasFullDataScope($actor);
        $studentScope = function ($query) use ($actor) {
            $query->whereHas('enrollments.course', function ($courseQuery) use ($actor) {
                $this->rbac->scopeQuery($courseQuery, $actor);
            });
        };

        $baseQuery = User::query()->where('role', 'student');
        if (! $fullScope) {
            $studentScope($baseQuery);
        }

        $query = clone $baseQuery;

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', '%' . $search . '%')
                    ->orWhere('email', 'like', '%' . $search . '%');
            });
        }

        if ($hasAttempts) {
            $query->withCount('testAttempts')
                ->withAvg('testAttempts', 'percentage')
                ->withMax('testAttempts', 'percentage');
        }

        $students = $query->orderByDesc('created_at')->paginate(15)->withQueryString();

        $attemptBase = TestAttempt::query();
        if (! $fullScope) {
            $attemptBase->whereHas('user', function ($userQuery) use ($actor) {
                $userQuery->whereHas('enrollments.course', function ($courseQuery) use ($actor) {
                    $this->rbac->scopeQuery($courseQuery, $actor);
                });
            });
        }

        $totals = [
            'students' => (clone $baseQuery)->count(),
            'attempts' => $hasAttempts ? (clone $attemptBase)->count() : 0,
            'avg_score' => $hasAttempts ? round((float) (clone $attemptBase)->avg('percentage'), 1) : 0.0,
            'active_today' => $hasAttempts ? (clone $attemptBase)->whereDate('created_at', today())->distinct('user_id')->count('user_id') : 0,
        ];

        return view('backend.students.index', compact('students', 'totals', 'search'));
    }

    /**
     * Portal Settings
     */
    public function settings()
    {
        $cms = SiteContentService::getSettings();
        return view('backend.settings.index', compact('cms'));
    }

    public function saveSettings(Request $request)
    {
        $keys = [
            'site_name', 'contact_phone_1', 'whatsapp_number',
            'contact_email_1', 'contact_address',
        ];

        DB::transaction(function () use ($request, $keys) {
            $existing = SiteContent::query()->whereIn('key', $keys)->get()->keyBy('key');
            $before = [];
            $after = [];

            foreach ($keys as $k) {
                if (! $request->has($k)) {
                    continue;
                }
                $record = $existing->get($k);
                if (! $record) {
                    continue;
                }
                $value = trim((string) $request->input($k));
                $before[$k] = $record->value;
                $record->update(['value' => $value]);
                $after[$k] = $value;
            }

            if ($before !== [] || $after !== []) {
                $this->audit->record('settings.updated', 'SiteSettings', $before, $after);
            }
        });

        SiteContentService::flushCache();

        return redirect()->route('admin.settings')->with('success', 'Platform & Academy Settings saved and synced live!');
    }
}
