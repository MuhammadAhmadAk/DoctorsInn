<?php

use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\Backend\AdminAnnouncementController;
use App\Http\Controllers\Backend\AdminAuditLogController;
use App\Http\Controllers\Backend\AdminBlogController;
use App\Http\Controllers\Backend\AdminCertificateController;
use App\Http\Controllers\Backend\AdminController;
use App\Http\Controllers\Backend\AdminEnrollmentController;
use App\Http\Controllers\Backend\AdminHandoutController;
use App\Http\Controllers\Backend\AdminLectureController;
use App\Http\Controllers\Backend\AdminOrderController;
use App\Http\Controllers\Backend\AdminReviewController;
use App\Http\Controllers\Backend\AdminStaffController;
use App\Http\Controllers\Backend\AdminStudentController;
use App\Http\Controllers\Backend\AdminTwoFactorController;
use App\Http\Controllers\CertificateVerificationController;
use App\Http\Controllers\CheckoutController;
use App\Http\Controllers\CourseReviewController;
use App\Http\Controllers\LectureStreamController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\PaymentReceiptController;
use App\Http\Controllers\RouteController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\SafepayWebhookController;
use App\Http\Controllers\SeoController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "web" middleware group. Make something great!
|
*/

// Home
Route::get('/', [RouteController::class, 'Frontend_Home'])->name('home');

// Public Website Search & SEO endpoints
Route::get('/search', [SearchController::class, 'index'])->name('search');
Route::get('/sitemap.xml', [SeoController::class, 'sitemap'])->name('sitemap');
Route::get('/robots.txt', [SeoController::class, 'robots'])->name('robots');

// Public certificate verification (noindex)
Route::get('/verify-certificate/{reference?}', [CertificateVerificationController::class, 'verify'])
    ->where('reference', '[A-Za-z0-9-]+')
    ->name('certificates.verify');

// Static Pages
Route::get('/about', [RouteController::class, 'Frontend_About'])->name('about');
Route::get('/faq', [RouteController::class, 'Frontend_Faq'])->name('faq');
Route::get('/contact', [RouteController::class, 'Frontend_Contact'])->name('contact');
Route::post('/contact', [RouteController::class, 'Frontend_ContactSubmit'])->name('contact.send')->middleware('throttle:5,1');
Route::get('/privacy-policy', [RouteController::class, 'Frontend_PrivacyPolicy'])->name('privacy-policy');
Route::get('/terms-conditions', [RouteController::class, 'Frontend_TermsConditions'])->name('terms-conditions');
Route::get('/error', [RouteController::class, 'Frontend_Error'])->name('error');
Route::get('/e-library', [RouteController::class, 'Frontend_ELibrary'])->name('e-library');
Route::get('/e-library/download/{slug}', [RouteController::class, 'Frontend_DownloadResource'])->middleware('student.active')->name('e-library.download');
Route::get('/course-handouts/{file}', [RouteController::class, 'Frontend_DownloadHandout'])->middleware('student.active')->name('course.handout');

// Online Mock Tests & MCQs
Route::get('/tests', [RouteController::class, 'Frontend_Tests'])->name('tests');
Route::get('/test/{slug}', [RouteController::class, 'Frontend_TakeTest'])->middleware('student.active')->name('test.take');
Route::post('/test/{slug}/submit', [RouteController::class, 'Frontend_SubmitTest'])->middleware(['student.active', 'throttle:10,1'])->name('test.submit');
Route::get('/test/result/{attempt}', [RouteController::class, 'Frontend_TestResult'])->middleware('student.active')->name('test.result');

// Blog
Route::get('/blog', [RouteController::class, 'Frontend_Blog'])->name('blog');
Route::get('/blog/{slug}', [RouteController::class, 'Frontend_BlogDetails'])->name('blog-details');
Route::get('/blog-details/{slug?}', function ($slug = null) {
    return $slug
        ? redirect()->route('blog-details', $slug, 301)
        : redirect()->route('blog');
});

// Courses
Route::get('/course', [RouteController::class, 'Frontend_Course'])->name('course');
Route::get('/courses/{slug}', [RouteController::class, 'Frontend_CourseDetails'])->name('course-details');
Route::post('/courses/{slug}/reviews', [CourseReviewController::class, 'store'])
    ->middleware(['student.active', 'throttle:6,1'])
    ->name('courses.review.store');
Route::get('/course-details/{slug?}', function ($slug = null) {
    return $slug
        ? redirect()->route('course-details', $slug, 301)
        : redirect()->route('course');
});
Route::get('/my-courses/{slug?}', [RouteController::class, 'Frontend_MyCourses'])->middleware('student.active')->name('my-courses');
Route::get('/cart', [RouteController::class, 'Frontend_Cart'])->name('cart');

// Enrollment checkout (Safepay: EasyPaisa / JazzCash / card)
Route::get('/checkout', [CheckoutController::class, 'show'])->middleware('student.active')->name('checkout');
Route::post('/checkout/{slug}/coupon', [CheckoutController::class, 'applyCoupon'])
    ->middleware(['student.active', 'auth', 'throttle:12,1'])
    ->name('checkout.coupon');
Route::post('/checkout/{slug}', [CheckoutController::class, 'pay'])
    ->middleware(['student.active', 'auth', 'throttle:10,1'])
    ->name('checkout.pay');
Route::post('/courses/{slug}/enroll', [CheckoutController::class, 'enrollFree'])
    ->middleware(['student.active', 'auth', 'throttle:10,1'])
    ->name('courses.enroll');
Route::get('/checkout/return/{reference}', [CheckoutController::class, 'callback'])
    ->middleware(['student.active', 'auth'])
    ->name('checkout.callback');
Route::get('/checkout/cancel/{reference}', [CheckoutController::class, 'cancel'])
    ->middleware(['student.active', 'auth'])
    ->name('checkout.cancel');
Route::post('/checkout/status/{reference}', [CheckoutController::class, 'status'])
    ->middleware(['student.active', 'auth', 'throttle:12,1'])
    ->name('checkout.status');
Route::post('/webhooks/safepay', [SafepayWebhookController::class, 'handle'])->name('webhooks.safepay');

// Authentication
use App\Http\Controllers\Auth\StudentAuthController;

Route::get('/login', [StudentAuthController::class, 'showLoginForm'])->name('login');
Route::post('/login', [StudentAuthController::class, 'login'])->middleware('throttle:5,1')->name('login.submit');
Route::get('/register', [StudentAuthController::class, 'showRegisterForm'])->name('register');
Route::post('/register', [StudentAuthController::class, 'register'])->middleware('throttle:5,1')->name('register.submit');
Route::match(['get', 'post'], '/logout', [StudentAuthController::class, 'logout'])->name('logout');

// Google OAuth
Route::get('/auth/google', [StudentAuthController::class, 'redirectToGoogle'])->name('auth.google');
Route::get('/auth/google/callback', [StudentAuthController::class, 'handleGoogleCallback'])->name('auth.google.callback');

// Password Reset Flow
Route::get('/forgot-password', [PasswordResetController::class, 'showForgotForm'])->name('forgot-password');
Route::post('/forgot-password', [PasswordResetController::class, 'sendCode'])->middleware('throttle:5,1')->name('forgot-password.submit');
Route::get('/verify-code', [PasswordResetController::class, 'showVerifyForm'])->name('verify-code');
Route::post('/verify-code', [PasswordResetController::class, 'verifyCode'])->middleware('throttle:6,1')->name('verify-code.submit');
Route::get('/reset-password', [PasswordResetController::class, 'showResetForm'])->name('reset-password');
Route::post('/reset-password', [PasswordResetController::class, 'resetPassword'])->middleware('throttle:5,1')->name('reset-password.submit');

// User Account & Student LMS Portal
use App\Http\Controllers\Student\StudentAccountController;
use App\Http\Controllers\Student\StudentDashboardController;
use App\Http\Controllers\Student\OrderHistoryController;
use App\Http\Controllers\Student\StudentAnnouncementController;
use App\Http\Controllers\Student\StudentCertificateController;

Route::prefix('student')->name('student.')->middleware('student.active')->group(function () {
    Route::get('/dashboard', [StudentDashboardController::class, 'dashboard'])->name('dashboard');
    Route::get('/courses', [StudentDashboardController::class, 'courses'])->name('courses');
    Route::get('/classroom/{slug?}', [StudentDashboardController::class, 'classroom'])->name('classroom');
    Route::get('/tests', [StudentDashboardController::class, 'tests'])->name('tests');
    Route::get('/elibrary', [StudentDashboardController::class, 'elibrary'])->name('elibrary');
    Route::get('/analytics', [StudentDashboardController::class, 'analytics'])->name('analytics');
    Route::get('/settings', [StudentDashboardController::class, 'settings'])->name('settings');
    Route::post('/settings', [StudentDashboardController::class, 'updateSettings'])->name('settings.update');
    Route::post('/settings/avatar', [\App\Http\Controllers\Student\StudentAvatarController::class, 'store'])
        ->middleware(['auth', 'throttle:20,1'])
        ->name('avatar.update');
    Route::delete('/settings/avatar', [\App\Http\Controllers\Student\StudentAvatarController::class, 'destroy'])
        ->middleware(['auth', 'throttle:20,1'])
        ->name('avatar.destroy');

    // Student-controlled account closure (confirmation page + DELETE submit only)
    Route::get('/account/delete', [StudentAccountController::class, 'confirm'])
        ->middleware('auth')
        ->name('account.confirm');
    Route::delete('/account', [StudentAccountController::class, 'destroy'])
        ->middleware('auth')
        ->name('account.destroy');

    // Student announcements (visible audience enforced server-side)
    Route::get('/announcements', [StudentAnnouncementController::class, 'index'])
        ->middleware('auth')
        ->name('announcements');
    Route::get('/announcements/{announcement}', [StudentAnnouncementController::class, 'show'])
        ->middleware('auth')
        ->name('announcements.show');

    // Student order history (owner-only)
    Route::get('/orders', [OrderHistoryController::class, 'index'])
        ->middleware('auth')
        ->name('orders');
    Route::get('/orders/{reference}', [OrderHistoryController::class, 'show'])
        ->middleware('auth')
        ->name('orders.show');

    // Payment receipts (owner-only, paid orders only)
    Route::get('/receipts/{reference}', [PaymentReceiptController::class, 'student'])
        ->middleware('auth')
        ->name('receipt');
    Route::get('/receipts/{reference}/download', [PaymentReceiptController::class, 'studentDownload'])
        ->middleware('auth')
        ->name('receipt.download');

    // Course completion certificates (owner-only; issuance is server-evaluated)
    Route::middleware('auth')->group(function () {
        Route::get('/certificates', [StudentCertificateController::class, 'index'])->name('certificates.index');
        Route::post('/certificates/{course}/claim', [StudentCertificateController::class, 'issue'])->name('certificates.issue');
        Route::get('/certificates/{certificate}', [StudentCertificateController::class, 'show'])->name('certificates.show');
        Route::get('/certificates/{certificate}/download', [StudentCertificateController::class, 'download'])->name('certificates.download');
    });

    // Secure lecture playback sessions & watch progress
    Route::post('/lectures/{video}/playback-url', [LectureStreamController::class, 'playbackUrl'])->name('lectures.url');
    Route::post('/lectures/{video}/progress', [LectureStreamController::class, 'saveProgress'])->name('lectures.progress');
});

// Signed delivery for lectures. Segments/playlists come from HLS; `source` is
// the direct-progress fallback used when FFmpeg is not installed.
Route::get('/media/lectures/{video}/source', [LectureStreamController::class, 'streamOriginal'])
    ->middleware(['signed', 'throttle:1200,1'])
    ->name('lectures.original');

Route::get('/media/lectures/{video}/subtitles/{subtitle}', [LectureStreamController::class, 'streamSubtitle'])
    ->middleware(['signed', 'throttle:1200,1'])
    ->name('lectures.subtitle');

Route::get('/media/lectures/{video}/{file}', [LectureStreamController::class, 'stream'])
    ->where('file', '.*')
    ->middleware(['signed', 'throttle:1200,1'])
    ->name('lectures.hls');

Route::get('/dashboard', function () {
    return redirect()->route('student.dashboard');
})->middleware('student.active')->name('dashboard');

Route::match(['get', 'post'], '/profile', [RouteController::class, 'Frontend_Profile'])
    ->middleware('student.active')
    ->name('profile');
Route::get('/notifications', [NotificationController::class, 'index'])->middleware('student.active')->name('notifications');
Route::post('/notifications/read-all', [NotificationController::class, 'markAllRead'])->middleware('student.active')->name('notifications.readAll');
Route::post('/notifications/{notification}/read', [NotificationController::class, 'markRead'])->middleware('student.active')->name('notifications.read');
Route::delete('/notifications/{notification}', [NotificationController::class, 'destroy'])->middleware('student.active')->name('notifications.destroy');

// Restricted Sales Agent Dashboard
use App\Http\Controllers\AgentDashboardController;

Route::prefix('agent')->name('agent.')->middleware(['agent.auth'])->group(function () {
    Route::get('/', fn () => redirect()->route('agent.dashboard'));
    Route::get('/dashboard', [AgentDashboardController::class, 'index'])->name('dashboard');
});

// Admin Panel Routes
use App\Http\Controllers\Backend\AdminRoleController;
use App\Http\Controllers\Backend\AdminSalesController;
use App\Http\Controllers\Backend\CmsController;

Route::prefix('admin')->name('admin.')->group(function () {
    // Guest Admin Auth
    Route::get('/login', [AdminController::class, 'showLoginForm'])->name('login');
    Route::post('/login', [AdminController::class, 'login'])->middleware('throttle:5,1')->name('login.submit');
    Route::post('/logout', [AdminController::class, 'logout'])->middleware('admin.auth')->name('logout');

    // Pending two-factor authentication challenge / first-time enrollment
    Route::get('/two-factor/challenge', [AdminTwoFactorController::class, 'showChallenge'])->name('2fa.challenge');
    Route::post('/two-factor/challenge', [AdminTwoFactorController::class, 'verifyChallenge'])->middleware('throttle:10,1')->name('2fa.challenge.verify');
    Route::get('/two-factor/setup', [AdminTwoFactorController::class, 'showPendingSetup'])->name('2fa.setup');
    Route::post('/two-factor/setup', [AdminTwoFactorController::class, 'completePendingSetup'])->middleware('throttle:10,1')->name('2fa.setup.complete');

    // Protected Admin Studio Routes
    Route::middleware(['admin.auth'])->group(function () {
        Route::get('/', [AdminController::class, 'dashboard'])->name('dashboard');
        Route::get('/dashboard', [AdminController::class, 'dashboard'])->name('dashboard.index');

        // Account security & TOTP two-factor self-service (own account only)
        Route::get('/account/security', [AdminTwoFactorController::class, 'settings'])->name('security');
        Route::post('/account/security/2fa/setup', [AdminTwoFactorController::class, 'startEnroll'])->name('security.2fa.setup');
        Route::post('/account/security/2fa/confirm', [AdminTwoFactorController::class, 'confirmEnroll'])->middleware('throttle:10,1')->name('security.2fa.confirm');
        Route::post('/account/security/2fa/disable', [AdminTwoFactorController::class, 'disable'])->middleware('throttle:10,1')->name('security.2fa.disable');

        // Announcements management
        Route::get('/announcements', [AdminAnnouncementController::class, 'index'])->middleware('admin.permission:announcements.view')->name('announcements');
        Route::get('/announcements/create', [AdminAnnouncementController::class, 'create'])->middleware('admin.permission:announcements.create')->name('announcements.create');
        Route::post('/announcements', [AdminAnnouncementController::class, 'store'])->middleware('admin.permission:announcements.create')->name('announcements.store');
        Route::get('/announcements/{announcement}/edit', [AdminAnnouncementController::class, 'edit'])->middleware('admin.permission:announcements.edit')->name('announcements.edit');
        Route::match(['put', 'post'], '/announcements/{announcement}', [AdminAnnouncementController::class, 'update'])->middleware('admin.permission:announcements.edit')->name('announcements.update');
        Route::post('/announcements/{announcement}/publish', [AdminAnnouncementController::class, 'publish'])->middleware('admin.permission:announcements.publish')->name('announcements.publish');
        Route::post('/announcements/{announcement}/unpublish', [AdminAnnouncementController::class, 'unpublish'])->middleware('admin.permission:announcements.publish')->name('announcements.unpublish');
        Route::post('/announcements/{announcement}/archive', [AdminAnnouncementController::class, 'archive'])->middleware('admin.permission:announcements.archive')->name('announcements.archive');
        Route::delete('/announcements/{announcement}', [AdminAnnouncementController::class, 'destroy'])->middleware('admin.permission:announcements.delete')->name('announcements.delete');

        // Dedicated order ledger views (read-only; no manual payment mutation)
        Route::get('/orders', [AdminOrderController::class, 'index'])->middleware('admin.permission:orders.view')->name('orders');
        Route::get('/orders/{reference}', [AdminOrderController::class, 'show'])->middleware('admin.permission:orders.view')->name('orders.show');
        Route::get('/orders/{reference}/receipt', [AdminOrderController::class, 'receipt'])->middleware('admin.permission:orders.view')->name('orders.receipt');
        Route::get('/orders/{reference}/receipt/download', [AdminOrderController::class, 'downloadReceipt'])->middleware('admin.permission:orders.view')->name('orders.receipt.download');
        Route::post('/orders/{reference}/retry-confirmation-email', [AdminOrderController::class, 'retryConfirmationEmail'])->middleware('admin.permission:orders.view')->name('orders.retry-confirmation-email');

        // Centralized administrative audit trail (append-only)
        Route::get('/audit-logs', [AdminAuditLogController::class, 'index'])->middleware('admin.permission:audit_logs.view')->name('audit-logs');
        Route::get('/audit-logs/{auditLog}', [AdminAuditLogController::class, 'show'])->middleware('admin.permission:audit_logs.view')->name('audit-logs.show');

        // Complete Website Content & Images CMS
        Route::get('/cms', [CmsController::class, 'index'])->middleware('admin.permission:cms.view')->name('cms');
        Route::middleware('admin.permission:cms.edit')->group(function () {
            Route::post('/cms/section', [CmsController::class, 'updateSection'])->name('cms.section.update');
            Route::post('/cms/instructors', [CmsController::class, 'saveInstructor'])->name('cms.instructors.save');
            Route::post('/cms/testimonials', [CmsController::class, 'saveTestimonial'])->name('cms.testimonials.save');
            Route::post('/cms/faqs', [CmsController::class, 'saveFaq'])->name('cms.faqs.save');
        });
        Route::middleware('admin.permission:cms.delete')->group(function () {
            Route::delete('/cms/instructors/{id}', [CmsController::class, 'deleteInstructor'])->name('cms.instructors.delete');
            Route::delete('/cms/testimonials/{id}', [CmsController::class, 'deleteTestimonial'])->name('cms.testimonials.delete');
            Route::delete('/cms/faqs/{id}', [CmsController::class, 'deleteFaq'])->name('cms.faqs.delete');
        });

        // Courses, Lectures & Student Reviews
        Route::get('/courses', [AdminController::class, 'courses'])->middleware('admin.permission:courses.view')->name('courses');
        Route::get('/courses/create', [AdminController::class, 'createCourse'])->middleware('admin.permission:courses.create')->name('courses.create');
        Route::get('/courses/{slug}/edit', [AdminController::class, 'editCourse'])->middleware('admin.permission:courses.edit')->name('courses.edit');
        Route::post('/courses', [AdminController::class, 'storeCourse'])->middleware('admin.permission:courses.create|courses.edit')->name('courses.store');
        Route::delete('/courses/{slug}', [AdminController::class, 'deleteCourse'])->middleware('admin.permission:courses.delete')->name('courses.delete');
        Route::post('/courses/upload-resource', [AdminController::class, 'uploadCourseResource'])->middleware('admin.permission:courses.edit')->name('courses.uploadResource');

        // Course handout ownership mapping (B1 course-specific access)
        Route::get('/handouts', [AdminHandoutController::class, 'index'])->middleware('admin.permission:courses.view')->name('handouts');
        Route::post('/handouts/assign', [AdminHandoutController::class, 'assign'])->middleware('admin.permission:courses.edit')->name('handouts.assign');
        Route::delete('/handouts/{handout}', [AdminHandoutController::class, 'destroy'])->middleware('admin.permission:courses.edit')->name('handouts.destroy');

        // Lecture video library, processing status & secure preview
        Route::post('/lectures', [AdminLectureController::class, 'store'])->middleware('admin.permission:courses.edit')->name('lectures.store');
        Route::get('/lectures/{video}/status', [AdminLectureController::class, 'status'])->middleware('admin.permission:courses.view|courses.edit')->name('lectures.status');
        Route::get('/lectures/{video}/preview-url', [LectureStreamController::class, 'adminPlaybackUrl'])->middleware('admin.permission:courses.view')->name('lectures.preview');
        Route::post('/lectures/{video}/retry', [AdminLectureController::class, 'retry'])->middleware('admin.permission:courses.edit')->name('lectures.retry');
        Route::delete('/lectures/{video}', [AdminLectureController::class, 'destroy'])->middleware('admin.permission:courses.delete')->name('lectures.destroy');

        // Lecture subtitle tracks (granular course RBAC + record scope enforced in controller)
        Route::post('/lectures/{video}/subtitles', [AdminLectureController::class, 'storeSubtitle'])->middleware('admin.permission:courses.edit')->name('lectures.subtitles.store');
        Route::match(['put', 'post'], '/lectures/{video}/subtitles/{subtitle}', [AdminLectureController::class, 'updateSubtitle'])->middleware('admin.permission:courses.edit')->name('lectures.subtitles.update');
        Route::delete('/lectures/{video}/subtitles/{subtitle}', [AdminLectureController::class, 'destroySubtitle'])->middleware('admin.permission:courses.edit')->name('lectures.subtitles.destroy');

        // Course completion certificates (view/manage via existing courses RBAC)
        Route::get('/certificates', [AdminCertificateController::class, 'index'])->middleware('admin.permission:courses.view')->name('certificates');
        Route::post('/certificates/{certificate}/revoke', [AdminCertificateController::class, 'revoke'])->middleware('admin.permission:courses.edit')->name('certificates.revoke');
        Route::post('/certificates/{certificate}/restore', [AdminCertificateController::class, 'restore'])->middleware('admin.permission:courses.edit')->name('certificates.restore');

        // Course Reviews Management
        Route::get('/reviews', [AdminReviewController::class, 'index'])->middleware('admin.permission:courses.view')->name('reviews');
        Route::post('/reviews/{review}/toggle', [AdminReviewController::class, 'toggleStatus'])->middleware('admin.permission:courses.approve')->name('reviews.toggle');
        Route::delete('/reviews/{review}', [AdminReviewController::class, 'destroy'])->middleware('admin.permission:courses.delete')->name('reviews.delete');

        Route::get('/tests', [AdminController::class, 'tests'])->middleware('admin.permission:tests.view')->name('tests');
        Route::post('/tests', [AdminController::class, 'storeTest'])->middleware('admin.permission:tests.create|tests.edit')->name('tests.store');
        Route::delete('/tests/{slug}', [AdminController::class, 'deleteTest'])->middleware('admin.permission:tests.delete')->name('tests.delete');
        Route::get('/tests/{slug}/questions', [AdminController::class, 'testQuestions'])->middleware('admin.permission:tests.view')->name('tests.questions');
        Route::post('/tests/{slug}/questions', [AdminController::class, 'storeQuestion'])->middleware('admin.permission:tests.edit')->name('tests.questions.store');
        Route::match(['put', 'post'], '/tests/{slug}/questions/{question}', [AdminController::class, 'updateQuestion'])->middleware('admin.permission:tests.edit')->name('tests.questions.update');
        Route::delete('/tests/{slug}/questions/{question}', [AdminController::class, 'deleteQuestion'])->middleware('admin.permission:tests.delete')->name('tests.questions.destroy');

        Route::get('/elibrary', [AdminController::class, 'elibrary'])->middleware('admin.permission:library.view')->name('elibrary');
        Route::post('/elibrary', [AdminController::class, 'storeResource'])->middleware('admin.permission:library.create|library.edit')->name('elibrary.store');
        Route::delete('/elibrary/{slug}', [AdminController::class, 'deleteResource'])->middleware('admin.permission:library.delete')->name('elibrary.delete');

        Route::get('/blogs', [AdminBlogController::class, 'index'])->middleware('admin.permission:blogs.view')->name('blogs');
        Route::get('/blogs/create', [AdminBlogController::class, 'create'])->middleware('admin.permission:blogs.create')->name('blogs.create');
        Route::post('/blogs', [AdminBlogController::class, 'store'])->middleware('admin.permission:blogs.create|blogs.edit')->name('blogs.store');
        Route::get('/blogs/{slug}/edit', [AdminBlogController::class, 'edit'])->middleware('admin.permission:blogs.edit')->name('blogs.edit');
        Route::match(['put', 'patch'], '/blogs/{slug}', [AdminBlogController::class, 'update'])->middleware('admin.permission:blogs.edit')->name('blogs.update');
        Route::get('/blogs/{slug}/preview', [AdminBlogController::class, 'preview'])->middleware('admin.permission:blogs.view')->name('blogs.preview');
        Route::post('/blogs/{slug}/publish', [AdminBlogController::class, 'publish'])->middleware('admin.permission:blogs.edit')->name('blogs.publish');
        Route::post('/blogs/{slug}/unpublish', [AdminBlogController::class, 'unpublish'])->middleware('admin.permission:blogs.edit')->name('blogs.unpublish');
        Route::post('/blogs/{slug}/archive', [AdminBlogController::class, 'archive'])->middleware('admin.permission:blogs.edit')->name('blogs.archive');
        Route::post('/blogs/{slug}/schedule', [AdminBlogController::class, 'schedule'])->middleware('admin.permission:blogs.edit')->name('blogs.schedule');
        Route::delete('/blogs/{slug}', [AdminBlogController::class, 'destroy'])->middleware('admin.permission:blogs.delete')->name('blogs.delete');

        Route::get('/students', [AdminController::class, 'students'])->middleware('admin.permission:students.view')->name('students');
        Route::get('/students/{student}', [AdminStudentController::class, 'show'])->middleware('admin.permission:students.view')->name('students.show');
        Route::post('/students/{student}/status', [AdminStudentController::class, 'updateStatus'])->middleware('admin.permission:student_management.edit')->name('students.status');
        Route::post('/students/{student}/logout-sessions', [AdminStudentController::class, 'revokeSessions'])->middleware('admin.permission:student_management.manage_sessions')->name('students.logout-sessions');

        // Enrollments, manual access & payment orders
        Route::get('/enrollments', [AdminEnrollmentController::class, 'index'])->middleware('admin.permission:enrollments.view')->name('enrollments');
        Route::get('/enrollments/receipts/{reference}', [AdminEnrollmentController::class, 'receipt'])->middleware('admin.permission:enrollments.view')->name('enrollments.receipt');
        Route::get('/enrollments/receipts/{reference}/download', [AdminEnrollmentController::class, 'downloadReceipt'])->middleware('admin.permission:enrollments.view')->name('enrollments.receipt.download');
        Route::post('/enrollments', [AdminEnrollmentController::class, 'store'])->middleware('admin.permission:enrollments.create')->name('enrollments.store');
        Route::post('/enrollments/{enrollment}/revoke', [AdminEnrollmentController::class, 'revoke'])->middleware('admin.permission:enrollments.revoke')->name('enrollments.revoke');
        Route::post('/enrollments/{enrollment}/restore', [AdminEnrollmentController::class, 'restore'])->middleware('admin.permission:enrollments.restore')->name('enrollments.restore');

        // Staff accounts
        Route::get('/staff-access', [AdminStaffController::class, 'index'])->middleware('admin.permission:staff.view')->name('staff');
        Route::post('/staff-access', [AdminStaffController::class, 'store'])->middleware('admin.permission:staff.create')->name('staff.store');
        Route::match(['put', 'post'], '/staff-access/{staff}', [AdminStaffController::class, 'update'])->middleware('admin.permission:staff.edit')->name('staff.update');
        Route::delete('/staff-access/{staff}', [AdminStaffController::class, 'destroy'])->middleware('admin.permission:staff.delete')->name('staff.destroy');

        // Roles & permission matrix
        Route::get('/roles', [AdminRoleController::class, 'index'])->middleware('admin.permission:roles.view')->name('roles');
        Route::post('/roles', [AdminRoleController::class, 'store'])->middleware('admin.permission:roles.create')->name('roles.store');
        Route::post('/roles/{role}/duplicate', [AdminRoleController::class, 'duplicate'])->middleware('admin.permission:roles.create')->name('roles.duplicate');
        Route::match(['put', 'post'], '/roles/{role}', [AdminRoleController::class, 'update'])->middleware('admin.permission:roles.edit')->name('roles.update');
        Route::post('/roles/{role}/toggle', [AdminRoleController::class, 'toggle'])->middleware('admin.permission:roles.edit')->name('roles.toggle');
        Route::delete('/roles/{role}', [AdminRoleController::class, 'destroy'])->middleware('admin.permission:roles.delete')->name('roles.destroy');

        // Sales agents, coupons, commissions, payouts & reports
        Route::middleware('admin.permission:sales_agents.view|coupons.view|sales_reports.view|commissions.view')->group(function () {
            Route::get('/sales', [AdminSalesController::class, 'index'])->name('sales.index');
            Route::get('/sales/reports', [AdminSalesController::class, 'reports'])
                ->middleware('admin.permission:sales_reports.view')->name('sales.reports');
            Route::get('/sales/commissions', [AdminSalesController::class, 'commissions'])
                ->middleware('admin.permission:commissions.view')->name('sales.commissions');
        });
        Route::get('/sales/agents/{agent}', [AdminSalesController::class, 'showAgent'])
            ->middleware('admin.permission:sales_agents.view')->name('sales.agents.show');
        Route::post('/sales/agents', [AdminSalesController::class, 'storeAgent'])
            ->middleware('admin.permission:sales_agents.create')->name('sales.agents.store');
        Route::match(['put', 'post'], '/sales/agents/{agent}', [AdminSalesController::class, 'updateAgent'])
            ->middleware('admin.permission:sales_agents.edit')->name('sales.agents.update');
        Route::post('/sales/agents/{agent}/toggle', [AdminSalesController::class, 'toggleAgent'])
            ->middleware('admin.permission:sales_agents.activate')->name('sales.agents.toggle');

        Route::get('/sales/coupons', [AdminSalesController::class, 'coupons'])
            ->middleware('admin.permission:coupons.view')->name('sales.coupons');
        Route::middleware('admin.permission:coupons.manage')->group(function () {
            Route::post('/sales/coupons', [AdminSalesController::class, 'storeCoupon'])->name('sales.coupons.store');
            Route::match(['put', 'post'], '/sales/coupons/{coupon}', [AdminSalesController::class, 'updateCoupon'])->name('sales.coupons.update');
            Route::post('/sales/coupons/{coupon}/toggle', [AdminSalesController::class, 'toggleCoupon'])->name('sales.coupons.toggle');
        });

        Route::post('/sales/commissions/{commission}/approve', [AdminSalesController::class, 'approveCommission'])
            ->middleware('admin.permission:commissions.approve')->name('sales.commissions.approve');
        Route::post('/sales/commissions/{commission}/reject', [AdminSalesController::class, 'rejectCommission'])
            ->middleware('admin.permission:commissions.approve')->name('sales.commissions.reject');
        Route::post('/sales/payouts', [AdminSalesController::class, 'storePayout'])
            ->middleware('admin.permission:commissions.payout')->name('sales.payouts.store');

        Route::get('/settings', [AdminController::class, 'settings'])->middleware('admin.permission:settings.view')->name('settings');
        Route::post('/settings', [AdminController::class, 'saveSettings'])->middleware('admin.permission:settings.edit')->name('settings.save');
    });
});
