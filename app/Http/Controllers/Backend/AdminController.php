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
use App\Services\PermissionService;
use App\Services\SiteContentService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class AdminController extends Controller
{
    public function __construct(protected PermissionService $rbac)
    {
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
            $request->session()->regenerate();

            session([
                'admin_user' => [
                    'name' => $user->name ?: 'Staff Member',
                    'email' => $email,
                    'role' => $this->rbac->displayRole($user->role),
                    'role_key' => $user->role,
                    'permissions' => $this->rbac->effectivePermissions($user, $role),
                    'is_super_admin' => $this->rbac->isSuperAdmin($user),
                    'data_scope' => $this->rbac->dataScope($user, $role),
                    'avatar' => 'frontend/img/team/team_2_1.jpg',
                    'logged_in_at' => now()->format('M d, Y h:i A'),
                ],
            ]);

            $user->last_login_at = now();
            $user->save();

            return redirect()->intended(route('admin.dashboard'))->with('success', 'Authentication successful. Welcome to DoctorsInn Admin Studio!');
        }

        return back()
            ->withInput($request->only('email'))
            ->with('error', 'Invalid admin credentials. Please verify your email and password.');
    }

    /**
     * Admin Logout
     */
    public function logout(Request $request)
    {
        $request->session()->forget('admin_user');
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

        if ($existing) {
            $existing->fill($payload)->save();
        } else {
            $payload['slug'] = $slug;
            $payload['created_by'] = $actor?->id;
            Course::create($payload);
        }

        SiteContentService::flushCache();

        return redirect()->route('admin.courses')->with('success', 'Course "' . $request->title . '" and 3-Tier Curriculum saved successfully!');
    }

    public function deleteCourse($slug)
    {
        $course = Course::where('slug', $slug)->first();
        if ($course) {
            abort_unless($this->rbac->canAccessRecord($course), 403, 'You do not have access to this course.');
            $course->delete();
        }
        SiteContentService::flushCache();
        return redirect()->route('admin.courses')->with('success', 'Course permanently removed from database.');
    }

    /**
     * Handle Direct Course Resource / PDF Notes Upload
     */
    public function uploadCourseResource(Request $request)
    {
        $request->validate([
            'resource' => 'required|file|mimes:pdf,doc,docx,zip,ppt,pptx|max:102400',
        ]);

        if (!$request->hasFile('resource') || !$request->file('resource')->isValid()) {
            return response()->json(['success' => false, 'message' => 'Invalid or missing document file.'], 400);
        }

        $file = $request->file('resource');
        $targetDir = public_path('uploads/courses/handouts');
        if (!is_dir($targetDir)) {
            mkdir($targetDir, 0755, true);
        }

        $originalName = pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME);
        $safeBase = Str::slug($originalName) ?: 'handout';
        $ext = strtolower($file->getClientOriginalExtension() ?: 'pdf');
        $filename = $safeBase . '-' . time() . '-' . Str::random(6) . '.' . $ext;

        $file->move($targetDir, $filename);

        $relativeUrl = 'uploads/courses/handouts/' . $filename;
        $fullUrl = asset($relativeUrl);
        $fileSizeBytes = file_exists($targetDir . '/' . $filename) ? filesize($targetDir . '/' . $filename) : 0;
        $formattedSize = round($fileSizeBytes / 1024, 1) . ' KB';

        return response()->json([
            'success' => true,
            'url' => $fullUrl,
            'relative_url' => $relativeUrl,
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

        if ($existing) {
            $existing->fill($payload)->save();
            $test = $existing;
        } else {
            $payload['slug'] = $slug;
            $payload['created_by'] = $actor?->id;
            $test = MockTest::create($payload);
        }

        return redirect()
            ->route('admin.tests.questions', $test->slug)
            ->with('success', 'Mock test "' . $test->title . '" saved. Add its MCQs below.');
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

        $test->questionBank()->create($data);
        $this->syncQuestionCount($test);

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

        $question->update($data);
        $this->syncQuestionCount($test);

        return redirect()
            ->route('admin.tests.questions', $test->slug)
            ->with('success', 'MCQ updated.');
    }

    public function deleteQuestion(string $slug, MockTestQuestion $question)
    {
        $test = MockTest::where('slug', $slug)->firstOrFail();
        abort_unless($question->mock_test_id === $test->id, 404);
        abort_unless($this->rbac->canAccessRecord($test), 403, 'You do not have access to this mock test.');

        $question->delete();
        $this->syncQuestionCount($test);

        return redirect()
            ->route('admin.tests.questions', $test->slug)
            ->with('success', 'MCQ deleted.');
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
            $test->delete();
        }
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

        if ($request->hasFile('file')) {
            $file = $request->file('file');
            $dir = public_path('uploads/elibrary');
            if (! is_dir($dir)) {
                mkdir($dir, 0775, true);
            }

            $extension = strtolower($file->getClientOriginalExtension());
            $storedName = $slug . '-' . Str::lower(Str::random(8)) . '.' . $extension;
            $sizeBytes = (int) $file->getSize();
            $file->move($dir, $storedName);

            $absolute = $dir . DIRECTORY_SEPARATOR . $storedName;

            $data['file_name'] = $file->getClientOriginalName();
            $data['file_path'] = 'uploads/elibrary/' . $storedName;
            $data['format'] = strtoupper($extension);
            $data['size'] = $this->humanFileSize($sizeBytes);

            $detectedPages = $this->detectPageCount($absolute, $extension);
            if ($detectedPages) {
                $data['pages'] = $detectedPages . ' Pages';
            }
        }

        if ($existing) {
            $existing->fill($data)->save();
        } else {
            $data['slug'] = $slug;
            $data['created_by'] = $actor?->id;
            ElibraryResource::create($data);
        }

        SiteContentService::flushCache();

        return redirect()->route('admin.elibrary')->with('success', 'Resource "' . $request->title . '" published!');
    }

    public function deleteResource($slug)
    {
        $resource = ElibraryResource::where('slug', $slug)->first();

        if ($resource) {
            abort_unless($this->rbac->canAccessRecord($resource), 403, 'You do not have access to this resource.');
            $path = (string) $resource->file_path;
            if ($path !== '' && str_starts_with(str_replace('\\', '/', $path), 'uploads/elibrary/')) {
                $absolute = public_path($path);
                if (is_file($absolute)) {
                    @unlink($absolute);
                }
            }
            $resource->delete();
        }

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

        if ($existing) {
            $existing->fill($payload)->save();
        } else {
            $payload['slug'] = $slug;
            $payload['created_by'] = $actor?->id;
            Blog::create($payload);
        }

        SiteContentService::flushCache();

        return redirect()->route('admin.blogs')->with('success', 'Article "' . $request->title . '" saved and published!');
    }

    public function deleteBlog($slug)
    {
        $blog = Blog::where('slug', $slug)->first();
        if ($blog) {
            abort_unless($this->rbac->canAccessRecord($blog), 403, 'You do not have access to this article.');
            $blog->delete();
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
        foreach ($keys as $k) {
            if ($request->has($k)) {
                SiteContent::where('key', $k)->update(['value' => trim((string) $request->input($k))]);
            }
        }
        SiteContentService::flushCache();

        return redirect()->route('admin.settings')->with('success', 'Platform & Academy Settings saved and synced live!');
    }
}
