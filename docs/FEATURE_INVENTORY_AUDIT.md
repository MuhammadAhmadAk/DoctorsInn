# DoctorsInnElite — Complete System Feature Inventory & Discovery Audit

**Project:** DoctorsInnElite  
**Repository:** `C:\xampp\htdocs\DoctorsInn` (branch `main`, HEAD `2ec3779`, 184 commits)  
**Stack:** Laravel 10 · PHP 8.2 · MySQL · Blade · Bootstrap 5 · Vanilla JS · Video.js (HLS)  
**Audit mode:** READ-ONLY (no source, DB, config, dependency or production changes)  
**Audit date:** 2026-12-24  
**Evidence basis:** Static inspection of all routes, controllers, models, services, middleware, commands, jobs, mailables, configs, migrations, views, JS and tests; existing automated suite previously executed in this session (`php artisan test` → 31 tests passed, 95 assertions). No live runtime/payment/email/FFmpeg actions were triggered during this audit. Claims sourced only from existing project documentation are explicitly labelled, never treated as proof of implementation.

**Status vocabulary (one primary status per feature):**
`IMPLEMENTED` · `PARTIALLY IMPLEMENTED` · `UI ONLY` · `BACKEND ONLY` · `INACCESSIBLE` · `PLANNED` · `NOT IMPLEMENTED` · `UNVERIFIED`

---

## 1. Executive Summary

DoctorsInnElite is a working Laravel 10 medical-entrance LMS with three surfaces built on one server: a **public website**, a **student study portal**, and an **Admin Studio**. The web product — catalog, checkout + Safepay payments, enrollments, HLS lecture streaming with signed URLs, mock test engine, analytics, e-library, notifications, CMS and staff permissions — is substantially built and coherent end-to-end at the source level.

| Metric | Value |
|---|---|
| Features inventoried | **159** across 10 modules |
| Implemented | **118 (74.2%)** |
| Partially implemented | **11 (6.9%)** |
| UI only (hardcoded data behind real UI) | **1 (0.6%)** |
| Not implemented | **21 (13.2%)** |
| Planned (documented, not built) | **8 (5.0%)** |
| Backend only / Inaccessible / Unverified-as-status | **0 / 0 / 0** (unverified aspects are noted in remarks and §9) |
| HTTP routes | 117 web routes (`routes/web.php`); only stub API route `GET /api/user` |
| Controllers / Models / Services | 16 files (15 + base) / 17 / 8 |
| Migrations / Tables | 25 migrations · 21 application tables |
| Blade views / Test files | 62 / 6 files (31 test methods, 95 assertions) |

**Headline findings**
- **Core LMS delivery is real and complete in code**: auth incl. Google OAuth and 6-digit reset, catalog + CMS, 3-tier curriculum builder, private HLS video pipeline with signed playback, MCQ test engine with explanations/analytics, e-library, Safepay checkout + verified webhook + order lifecycle, enrollment administration, staff roles/permissions, notifications, responsive UI, and a 31-test guard suite.
- **Biggest product gaps are post-purchase experience and lifecycle**: no payment receipt email, no student order history, no dedicated admin orders screen, no enrollment expiry enforcement, no announcements authoring (dashboard announcements are hardcoded), no student management edit/deactivate, no account deletion, no blog editing, no self-serve student avatar.
- **Mobile is plan-only**: the 20-screen Flutter plan and `/api/v1/*` contract in `docs/mobile-app-plan.md` have **zero** API implementation. This is the largest planned workstream (backlog P0-1, P0-2).
- **Highest-risk findings are defects, not missing features** (kept separately in Appendix A, excluded from the feature backlog per audit rules): the orphan-media cleanup command plucks a non-existent column (`file_path` vs `original_path`) which on `--delete` would delete **all** original lecture uploads; open-redirect vectors in auth redirect handling; e-library/course-handout files directly reachable under `public/uploads/` bypassing login; Safepay tracker reconciliation skips the amount check when tracker amount is null and never checks currency; guest/student reviews are auto-approved bypassing moderation.
- **Two payment-related points are externally blocked, not code-blocked**: wallet methods (EasyPaisa/JazzCash/Raast) await Safepay merchant capability enablement; live money movement awaits production keys. Sandbox card flow is integrated and webhook is verified (per project docs).

**Recommended development order:** (1) close the DEF register before any production go-live; (2) P0 features — Mobile API v1 Auth/Foundation → Mobile API v1 Content/Playback/Attempts → Payment receipts & order history → Admin announcements + real dashboard feed → Account deletion → Wallet verification; (3) P1 — enrollment expiry, search, certificates, admin student/orders management, audit log, 2FA, blog editing, SEO pack, scheduling, avatar, exam integrity; (4) P2/P3 enhancements. Mobile screens build in parallel once P0-1/P0-2 contracts are frozen.

---

## 2. Repository and Architecture Overview

### 2.1 Runtime topology

```
Browser (Blade + Bootstrap 5 + vanilla JS + Video.js hls.js)
        │  session cookie (students), separate admin_user session (staff)
        ▼
Laravel 10 (PHP 8.2) ── routes/web.php (117 routes) ── routes/api.php (1 stub route)
        │
        ├── RouteController            public pages (home/about/faq/contact/course/blog/tests/elibrary/profile)
        ├── Auth\*Controller           student login/register/google/reset
        ├── Student\StudentDashboard   portal pages + metrics
        ├── CheckoutController ──► PaymentService ──► SafepayService ──► Safepay API (hosted checkout)
        │        ▲ webhook: SafepayWebhookController (HMAC-SHA512)
        ├── LectureStreamController ──► LectureStreamService (signed HLS/MP4 URLs, enrollment gate)
        │        ▲ background: AdminLectureController → lectures:process {id} (detached CLI, FFmpeg)
        ├── Backend\*Controller        Admin Studio (CMS, courses, tests, library, blogs, students,
        │                              enrollments, staff, reviews, settings, lectures)
        ├── SiteContentService         cache-first CMS payloads (Cache keys cms_*_v1, TTL configurable)
        └── NotificationController     in-app notification feed
        │
        ▼
MySQL (21 app tables) · private disk storage/app/lectures (originals + HLS) · public/uploads (media/e-library/handouts)
External: Brevo SMTP · Google OAuth (Socialite) · Safepay · FFmpeg/ffprobe
```

### 2.2 Architectural decisions observed

| Decision | Evidence |
|---|---|
| Admin uses a **custom session guard** (`admin_user`), not Laravel Auth; `admin.auth` re-checks DB `role` + `is_active` every request; `admin.permission:<key>` reads session snapshot | `app/Http/Middleware/AdminAuthMiddleware.php`, `AdminPermissionMiddleware.php`, `config/staff.php` |
| Student auth uses standard session guard + `Auth::user()`; portal controllers guard inside actions | `StudentAuthController`, `StudentDashboardController` |
| Video pipeline is **workerless**: upload stores original on private disk, `ProcessLectureCommand` runs FFmpeg HLS ladder detached; falls back to serving original when FFmpeg/HLS absent | `AdminLectureController`, `ProcessLectureCommand`, `VideoProcessingService`, `config/video.php`, `ProcessLectureVideoJob` (fallback) |
| Playback auth = **signed URLs** (`URL::temporarySignedRoute`, 180 min TTL, `signed` + `throttle:1200,1`) plus enrollment check cached 5 min | `LectureStreamController`, `LectureStreamService`, `routes/web.php` |
| CMS is **cache-first** with explicit `flushCache()` on every write | `SiteContentService`, model `Concerns` |
| Payments are local-order-first: `orders` row (pending) → Safepay tracker/passport → hosted redirect → authoritative tracker re-fetch on callback/status/webhook | `CheckoutController`, `SafepayService`, `PaymentService`, `SafepayWebhookController` |
| Access gating is hybrid: catalogs public; test-taking and e-library download require login; paid playback requires enrollment | routes + controllers |
| Domain metrics centralized in one service | `StudentMetricsService` (stats, subjectReadiness, streak/ledger, actionPlan) |

### 2.3 Module map

| Module | Primary code | Primary tables |
|---|---|---|
| A Public Website | `RouteController`, `CourseReviewController`, frontend views | `site_contents`, `courses`, `blogs`, `faqs`, `instructors`, `testimonials`, `mock_tests`, `elibrary_resources`, `course_reviews` |
| B Auth & Accounts | `StudentAuthController`, `PasswordResetController` | `users`, `password_reset_tokens` |
| C Student Portal | `StudentDashboardController`, `LectureStreamController`, `NotificationController` | `enrollments`, `lecture_progress`, `test_attempts`, `notifications`, `elibrary_resources` |
| D Course & Curriculum | `AdminController` (courses/handouts), `AdminLectureController`, `AdminReviewController` | `courses`, `lecture_videos`, `course_reviews` |
| E Practice Tests | `AdminController` (tests), `RouteController` (take/submit/result), `StudentMetricsService` | `mock_tests`, `mock_test_questions`, `test_attempts` |
| F E-Library | `AdminController` (elibrary), `RouteController` | `elibrary_resources` |
| G Commerce | `CheckoutController`, `SafepayWebhookController`, `AdminEnrollmentController` | `orders`, `enrollments`, `notifications` |
| H Admin Studio | `Backend\*`, `CmsController`, `AdminStaffController` | `users` (staff), `site_contents`, all content tables |
| I Backend/Infra | Services, middleware, commands, configs, tests | framework tables + 21 app tables |
| J Mobile Prep | `docs/mobile-app-plan.md` + `routes/api.php` stub | (planned `device_tokens`) |

---

## 3. Complete Module Inventory

Legend: **User** = G Guest · S Student · A Admin/Staff · Sy System. Every row carries exactly one status from §1 vocabulary. Backend cells show `Route name → handler symbol`. DB cells use table names only.

### Module A — Public Website

| ID | Feature | User | Status | Frontend | Backend | DB | Workflow | Evidence & Remarks |
|---|---|---|---|---|---|---|---|---|
| A1 | Homepage (hero, about, features, process, courses, instructors, promo, testimonials, blog) | G | IMPLEMENTED | `frontend/index.blade.php` + `components/*` | `RouteController@Frontend_Home` (`home`) | `site_contents`, `courses`, `instructors`, `testimonials`, `blogs` | Composed CMS payload + latest active courses/blogs | Counter numbers in about strip are static Blade values; courses slider has category tabs + sparse-layout JS |
| A2 | About page | G | IMPLEMENTED | `frontend/pages/about.blade.php` | `RouteController@Frontend_About` (`about`) | `site_contents`, `instructors`, `testimonials` | Static sections + DB team/testimonials | Counter figures also static |
| A3 | FAQ page | G | IMPLEMENTED | `frontend/pages/faq.blade.php` | `RouteController@Frontend_Faq` (`faq`) | `faqs` | `<details>` accordion from DB | CMS-managed |
| A4 | Contact page + inquiry form | G | IMPLEMENTED | `frontend/pages/contact.blade.php` | `Frontend_Contact` GET, `Frontend_ContactSubmit` POST (`contact.send`, throttle 5/min) | `site_contents` | Form → validation → `ContactInquiryMail` → Brevo to configured contact email; rate-limited | `ContactFormTest` (5 tests). Actual **inbox receipt** unconfirmed (domain MX/mailbox pending per project docs) |
| A5 | Privacy Policy & Terms | G | IMPLEMENTED | `privacy-policy.blade.php`, `terms-conditions.blade.php` | `Frontend_PrivacyPolicy`, `Frontend_TermsConditions` | — | Static legal text | Not CMS-editable; content is hardcoded Blade |
| A6 | Error page | G | IMPLEMENTED | `frontend/pages/error.blade.php` | `Frontend_Error` (`error`) | — | Static page | Keeps site chrome per project UI rules |
| A7 | Course catalog | G | IMPLEMENTED | `pages/courses/course.blade.php`, `components/course-card` | `Frontend_Course` (`course`) | `courses` | Active courses with category filter + pagination JS | No keyword search (A20); pricing via `Course::priceLabel()/priceInPaisa()` |
| A8 | Course details | G | IMPLEMENTED | `pages/courses/course-details.blade.php` | `Frontend_CourseDetails` (`course-details`) | `courses`, `course_reviews` | Curriculum (3-tier or legacy), reviews, rating, CTA to checkout/login | Unknown slug falls back to first course when any exist (DEF-9) |
| A9 | Course reviews submit + display | G/S | IMPLEMENTED | Review form in course-details | `CourseReviewController@store` (`courses.review.store`, throttle 6/min) | `course_reviews`, `courses` | Guest (name/email) or logged-in student submits rating+comment → saved `approved` → average rating recalculated → cache flush | Auto-approval bypasses moderation (DEF-5); no duplicate/one-per-user rule |
| A10 | Practice Tests catalog | G | IMPLEMENTED | `pages/tests/index.blade.php` | `Frontend_Tests` (`tests`) | `mock_tests`, `mock_test_questions` | Public list w/ category filter (MDCAT/NUMS/Army-AMC); tests with 0 questions hidden; Start CTA gated to login | Public naming is “Practice Tests” |
| A11 | Take-test runner | S | IMPLEMENTED | `pages/tests/take-test.blade.php`, `public/frontend/js/main.js` | `TakeTest` GET (`test.take`), `SubmitTest` POST (`test.submit`) | `mock_tests`, `mock_test_questions`, `test_attempts` | Login guard → questions rendered with answers stripped → JS timer/auto-submit + palette → POST → scoring | `MockTestTest` (5 tests). `submit` route has no throttle; time is client-reported (E15) |
| A12 | Test result page | S | IMPLEMENTED | `pages/tests/test-result.blade.php` | `Frontend_TestResult` (`test.result`) | `test_attempts` | Owner-only result: score circle, pass/fail, per-question explanation, subject tags | 403 for other users; data from stored `breakdown`/`subject_stats` |
| A13 | E-Library catalog | G | IMPLEMENTED | `pages/elibrary.blade.php`, `components/elibrary-card` | `Frontend_ELibrary` (`e-library`) | `elibrary_resources` | Category filter (mdcat/nums/army/past-papers/notes), guest “LOGIN TO DOWNLOAD” notice | `config/elibrary.php` |
| A14 | E-Library download | G/S | IMPLEMENTED | Elibrary cards | `Frontend_DownloadResource` (`e-library.download`) | `elibrary_resources` | Login gate → path resolve → counter increment → file download | Files live in `public/uploads/elibrary/` and are directly URL-reachable (DEF-3) |
| A15 | Blog list w/ filters | G | IMPLEMENTED | `pages/blog.blade.php` | `Frontend_Blog` (`blog`) | `blogs` | Category/tag/search filtering over cached blog array, recent posts, tags | Client-side filter against cache |
| A16 | Blog details | G | IMPLEMENTED | `pages/blog-details.blade.php` | `Frontend_BlogDetails` (`blog-details`) | `blogs` | Article + prev/next + related sidebar | Unknown slug falls back to first blog (DEF-9) |
| A17 | Legacy URL redirects | G | IMPLEMENTED | — | Closures `/blog-details/{slug?}`, `/course-details/{slug?}`; `/my-courses/{slug?}`; `/cart` redirect | — | 301 to canonical routes | `/cart` simply redirects to course catalog (no cart entity exists) |
| A18 | Header/footer/nav/responsive layout | G | IMPLEMENTED | `layouts/frontend.blade.php`, `header`, `auth`, `footer`; `style.css` | View composer/cached settings | `site_contents` | Brand nav, mobile menu (hamburger <1200px), user dropdown, footer from CMS | Fluid typography/breakpoints tiers 2026-11-17; `?v=N` cache-busting rule for assets |
| A19 | SEO meta tags | G | PARTIALLY IMPLEMENTED | Layout `<head>` | Per-page title/description/keywords passed from `RouteController` | `site_contents` | Meta description + keywords per page; robots meta `INDEX,FOLLOW` | No canonical/OG/Twitter tags; `public/robots.txt` allows everything; no sitemap (see A20, I19) |
| A20 | Public site search | G | NOT IMPLEMENTED | — | — | — | — | No course/test/e-library keyword search; only blog JS filter and admin filters |

### Module B — Student Authentication & Accounts

| ID | Feature | User | Status | Frontend | Backend | DB | Workflow | Evidence & Remarks |
|---|---|---|---|---|---|---|---|---|
| B1 | Student registration | G | IMPLEMENTED | `authentication/register.blade.php` | `StudentAuthController@register` (`register.submit`, throttle 5/min) | `users` | Validate name/email/phone/target_exam/password(confirmed, min 6) → create `role=student, is_active=true` → auto-login → dashboard | `AuthGateTest`; email marked verified immediately (no verification mail) |
| B2 | Student login | G | IMPLEMENTED | `authentication/login.blade.php` | `StudentAuthController@login` (`login.submit`, throttle 5/min) | `users` | DB credentials → Google-only accounts get clear message → session regenerate → intended/redirect target | `AuthGateTest`; student `is_active` not checked at login (B11) |
| B3 | Google Sign-In | G | IMPLEMENTED | Google button in login/register views | `redirectToGoogle` (`auth.google`), `handleGoogleCallback` (`auth.google.callback`) | `users` | Socialite redirect → callback → find-or-create/link user → login | Dev OAuth client configured; **publish/consent production mode pending**; provider errors surfaced (DEF-7) |
| B4 | Logout | S/A | IMPLEMENTED | Nav logout forms | `StudentAuthController@logout` (`logout`, get+post), `AdminController@logout` | — | Invalidate session + regenerate token | GET logout allowed by design |
| B5 | Forgot password — send code | G | IMPLEMENTED | `authentication/forgot-password.blade.php` | `PasswordResetController@sendCode` (`forgot-password.submit`, throttle 5/min) | `users`, `password_reset_tokens` | Always-generic response; Google-only accounts told to use Google sign-in; random 6-digit code hashed w/ TTL; branded mailable | `PasswordResetCodeMail`; dev fallback when mail log/local. `AuthGateTest` covers parts; live inbox delivery unverified (§9) |
| B6 | Verify reset code | G | IMPLEMENTED | `authentication/verify-code.blade.php` | `PasswordResetController@verifyCode` (`verify-code.submit`, throttle 6/min) | `password_reset_tokens` | Session-gated code check with TTL recheck | `AuthGateTest` |
| B7 | Reset password | G | IMPLEMENTED | `authentication/reset-password.blade.php` | `PasswordResetController@resetPassword` (`reset-password.submit`, throttle 5/min) | `users`, `password_reset_tokens` | Session-authorized reset (min 8 confirmed) → hash update → delete token → redirect login | `AuthGateTest` |
| B8 | Google-only messaging in recovery | G | IMPLEMENTED | Forgot-password view | `PasswordResetController` | `users` | Detects null password / google_id → explains to sign in with Google | Added in `216fdbf`; no email sent to Google-only accounts |
| B9 | Session & redirect handling | G/S/A | IMPLEMENTED | Login/register/checkout links | Controllers + `redirect`/`auth_redirect` params | — | Stores intended URL, redirects after auth; admin separate session key | Open-redirect validation gap for external hosts (DEF-2) |
| B10 | Legacy `/profile` page | S | IMPLEMENTED | `authentication/profile.blade.php`, `profile-page.js` | `RouteController@Frontend_Profile` (`profile`, get+post) | `users` | Legacy profile page rendered with course list | **No auth guard** and duplicates `/student/settings` (DEF-8); kept for compatibility |
| B11 | Account state enforcement | A/Sy | PARTIALLY IMPLEMENTED | Admin login rejects inactive staff | `AdminController@login` checks `is_active !== false`; `AdminAuthMiddleware` re-checks per request | `users.is_active` | Staff deactivated immediately lose access; students not checked on login | Student login/portal never tests `is_active`; no UI to deactivate students (H12) |
| B12 | Self-serve account deletion | S | NOT IMPLEMENTED | — | — | — | — | Required for Play/App Store releases (mobile plan §5); GDPR-style erasure not present |
| B13 | Email verification | S | NOT IMPLEMENTED | — | — | `users.email_verified_at` (column exists, set on create) | Registration trusts the email | No verification mail/route; password reset uses session proof instead of email link |

### Module C — Student Study Hub

| ID | Feature | User | Status | Frontend | Backend | DB | Workflow | Evidence & Remarks |
|---|---|---|---|---|---|---|---|---|
| C1 | Dashboard overview & KPIs | S | IMPLEMENTED | `student/dashboard.blade.php` | `StudentDashboardController@dashboard` | `enrollments`, `lecture_progress`, `test_attempts`, `courses` | Greeting, stats (enrolled, progress, tests, average), subject readiness, recent test history (3), courses, tests, resources | Stats merged from `StudentMetricsService` + `getStudentData()` |
| C2 | Dashboard announcements | S | UI ONLY | Dashboard announcements cards | Hardcoded array of 2 items in `StudentDashboardController@dashboard` | — | Rendered as static “Live Strategy Session / NUMS diagnostic paper” cards | No `notifications` query, no admin authoring (H17); data is not editable |
| C3 | Exam countdown | S | IMPLEMENTED | Dashboard countdown strip | `StudentDashboardController@dashboard` | — | Days remaining computed and displayed | Exam date **hardcoded** to `2026-08-25`; after that date behavior needs configuration |
| C4 | My Courses | S | IMPLEMENTED | `student/courses.blade.php` | `StudentDashboardController@courses` | `enrollments`, `courses`, `lecture_progress` | Lists active enrollments with progress % and classroom link | Login guard inside controller |
| C5 | Classroom curriculum (3-tier) | S | IMPLEMENTED | `student/classroom.blade.php` | `StudentDashboardController@classroom` | `courses`, `lecture_videos`, `lecture_progress`, `enrollments` | Module → chapter → topic tree, progress ticks, lecture selection | Supports legacy 2-tier payload; enrollment access enforced |
| C6 | Classroom quiz studio | S | IMPLEMENTED | `student/classroom.blade.php` | `lecture-player.js`, `main.js` | — | In-classroom interactive quiz/handout affordances wired to lecture data | No dedicated quiz DB table; uses lecture/module content fields |
| C7 | Video player (HLS + signed URL + resume) | S | IMPLEMENTED | `student/classroom.blade.php`, `public/frontend/js/lecture-player.js` | `LectureStreamController@playbackUrl` POST (`student.lectures.url`) | `lecture_videos`, `lecture_progress` | Play click → POST playback-url → signed master/MP4 URL + `resume_seconds` → Video.js plays → progress events | Falls back to signed original when HLS absent; admin preview uses `adminPlaybackUrl` |
| C8 | Watch progress & completion | S | IMPLEMENTED | Player progress bar | `LectureStreamController@saveProgress` POST (`student.lectures.progress`), `LectureStreamService` | `lecture_progress` | Autosave position on pause/end/waiting/playing; percent computed; complete at threshold (config 90% or near end) | Body posts `position_seconds`, `duration_seconds` |
| C9 | Practice tests hub | S | IMPLEMENTED | `student/tests.blade.php` | `StudentDashboardController@tests` | `mock_tests`, `test_attempts` | Available tests + attempt history + CTA to take test | Filters active tests |
| C10 | Attempt history | S | IMPLEMENTED | `student/tests.blade.php`, dashboard recent list | `StudentDashboardController@tests`, `StudentMetricsService@recentAttempts` | `test_attempts` | Chronological attempts with score/status/result link | Pagination/limits applied on lists |
| C11 | Results & explanations | S | IMPLEMENTED | `pages/tests/test-result.blade.php` | `Frontend_TestResult` | `test_attempts` | Per-question chosen vs correct + explanation + subject tags | Explanations only exposed post-submission |
| C12 | Subject-wise analytics & action plan | S | IMPLEMENTED | `student/analytics.blade.php` | `StudentDashboardController@analytics`, `StudentMetricsService` | `test_attempts` | Subject readiness from aggregated `subject_stats`, weak-area plan (improve/steady/practice) | Analytics derives from stored attempt JSON |
| C13 | Study streak | S | IMPLEMENTED | `student/analytics.blade.php` / dashboard | `StudentMetricsService` (`studyLedger`, `studyStreak`) | `test_attempts` | Consecutive active days computed from attempt dates | Protected helpers; unit coverage limited |
| C14 | E-Library (student page) | S | IMPLEMENTED | `student/elibrary.blade.php` | `StudentDashboardController@elibrary` | `elibrary_resources` | Category cards + download links | Downloads route through public download handler |
| C15 | Notifications center | S | IMPLEMENTED | `frontend/pages/notifications.blade.php`, `student/` nav badge | `NotificationController@index`, `markRead`, `markAllRead`, `destroy` | `notifications` | Filter unread/type, counts, read single/all, delete; owner-checked | Routes are outside `auth` middleware group but controller guards; no tests |
| C16 | Notification producers | Sy | PARTIALLY IMPLEMENTED | Notification cards | `EnrollmentService`, `RouteController@SubmitTest` (result), admin revoke/restore | `notifications` | Enrollment, revoke, restore, test-result notifications created | `announcement` and `system` types in `Notification::TYPES` have **no producer/admin UI**; empty state must exist |
| C17 | Student settings | S | IMPLEMENTED | `student/settings.blade.php` | `StudentDashboardController@settings` GET, `updateSettings` POST | `users` | Update name/phone/target_exam/password (min 6, confirmed); session display sync | Password change does **not** require current password (DEF-6); `target_exam` not whitelisted (stored lowercase) |
| C18 | Student avatar / profile photo upload | S | NOT IMPLEMENTED | Default avatar in header/sidebar only | — | `users.avatar` (Google URL or default) | — | `getStudentData()` returns stored avatar or default PNG; no upload route/UI |
| C19 | Portal navigation / responsive layout | S | IMPLEMENTED | `student/layouts/*`, `student-portal.css` | View composer/student data injection | — | Sidebar + navbar with user menu; responsive tiers verified previously | Icons from FA subset; no overflow previously verified 320–1440 |

### Module D — Course & Curriculum Management

| ID | Feature | User | Status | Frontend | Backend | DB | Workflow | Evidence & Remarks |
|---|---|---|---|---|---|---|---|---|
| D1 | Course CRUD | A | IMPLEMENTED | `backend/courses/index.blade.php`, `create.blade.php` | `AdminController@courses`, `createCourse`, `editCourse`, `storeCourse` (`courses.*`), `deleteCourse` | `courses` | Create/edit form (slug, category, price, summary, thumbnail) → validate → save → delete with dependent cleanup | Permission `courses`; slug uniqueness handled |
| D2 | 3-tier curriculum builder | A | IMPLEMENTED | `backend/courses/create.blade.php` + `admin.js` | `storeCourse` JSON/array curriculum validation | `courses.curriculum` (JSON) | Modules → chapters → topics builder stored as JSON; reorder/add/remove in UI | Public/classroom render 3-tier when chapters exist |
| D3 | Legacy 2-tier curriculum compatibility | Sy | IMPLEMENTED | Course details/classroom rendering | `Course::toFrontendArray()` normalizes both shapes | `courses.curriculum` | Legacy `modules[].topics[]` still renders if no chapters key | Backward compatibility for older seeded data |
| D4 | Topic duration autofill | A | IMPLEMENTED | Builder rows | `AdminLectureController`/course payload JS | `courses.curriculum` | Lecture duration written into topic duration when video linked | Commit note `e12a840` |
| D5 | Handout upload | A | IMPLEMENTED | Builder handout control | `AdminController@uploadCourseResource` POST (`courses.uploadResource`) | `courses` (curriculum/handout path) | Upload handout → stored under `public/uploads/courses/handouts/` → path attached | Files directly reachable publicly (DEF-3); student-facing surfacing depends on classroom rendering and was not runtime-verified in this audit |
| D6 | Course image upload/optimization | A | IMPLEMENTED | Course create form | `AdminController@storeCourse`, `ImageOptimizerService` | `courses` | Image validated/optimized → stored in public uploads | Used for thumbnails/hero images |
| D7 | Lecture upload | A | IMPLEMENTED | Lecture uploader in builder | `AdminLectureController@store` POST (`lectures.store`) | `lecture_videos` | Validates video mime/size → stores original on **private** `lectures` disk → creates record (processing pending) | Returns lecture payload + status |
| D8 | Video processing pipeline (FFmpeg → HLS) | Sy | IMPLEMENTED | Status polling UI | `ProcessLectureCommand` (`lectures:process {id}`), `VideoProcessingService`, `ProcessLectureVideoJob` fallback | `lecture_videos` | Detached CLI → FFprobe → 5-rung HLS ladder, 6s segments, EBU R128 loudnorm → master playlist | **Workerless FPM spawn path not re-verified at runtime in this audit** (project docs state only CLI/tinker exercised post-change) |
| D9 | HLS quality ladder | A/Sy | IMPLEMENTED | Player quality selector | `config/video.php` (`renditions` 240/360/480/720/1080p, presets/bitrates) | `lecture_videos` | Master playlist references per-rung playlists rewritten to signed segment URLs | Segment duration 6s; threads 4; preset superfast |
| D10 | Lecture status / polling / retry / delete / preview | A | IMPLEMENTED | Builder lecture rows, player preview | `AdminLectureController@status`, `retry`, `destroy`; `LectureStreamController@adminPlaybackUrl` | `lecture_videos` | Polls processing state; retry resets; delete removes files+record; preview URL signed | Guards prevent double processing |
| D11 | Secure streaming authorization | Sy | IMPLEMENTED | Player | `LectureStreamController@stream` (`lectures.hls`), `streamOriginal` (`lectures.original`); `LectureStreamService` | `lecture_videos`, `enrollments` | Signed URL + expiry + enrollment gate (cached 5 min) + traversal-safe resolver + playlist URI rewrite | `signed` middleware + `throttle:1200,1`; no dedicated tests (gap) |
| D12 | Lecture progress records | Sy | IMPLEMENTED | Dashboard progress rings | `saveProgress` stores per-user per-lecture position/percent/completed | `lecture_progress` | Upsert per user+lecture; drives dashboard/course progress | Unique key per user+lecture |
| D13 | Orphan media cleanup command | Sy | PARTIALLY IMPLEMENTED | — (CLI only) | `CleanupOrphanMediaCommand` (`php artisan` dry-run + `--delete`) | `lecture_videos` | Scans HLS/original folders for files not referenced by DB; deletes orphans with flag | **DEF-1 data-loss bug**: plucks `file_path` but column is `original_path`; not scheduled |
| D14 | Course reviews moderation | A | IMPLEMENTED | `backend/reviews/index.blade.php` | `AdminReviewController@index`, `toggleStatus`, `destroy` | `course_reviews` | Search/course filter, approve/hide toggle, delete, rating recalculation | Moderation exists but submission auto-approves (DEF-5) |
| D15 | Course completion & certificates | S/Sy | NOT IMPLEMENTED | — | — | — | — | Only lecture-level completion exists; no course-complete rule, no certificate generation/download |

### Module E — Practice Test Engine

| ID | Feature | User | Status | Frontend | Backend | DB | Workflow | Evidence & Remarks |
|---|---|---|---|---|---|---|---|---|
| E1 | Test creation & management | A | IMPLEMENTED | `backend/tests/index.blade.php` | `AdminController@tests`, `storeTest`, `deleteTest` | `mock_tests` | Create test meta (title, slug, category, duration, marks/pass, active) → list → delete | Permission `tests` |
| E2 | MCQ question bank CRUD | A | IMPLEMENTED | `backend/tests/questions.blade.php` | `AdminController@testQuestions`, `storeQuestion`, `updateQuestion`, `deleteQuestion` | `mock_test_questions` | Per-test question list + create/edit/delete with 4 options, correct option, explanation, subject | Question order field managed |
| E3 | Subjects & options | A | IMPLEMENTED | Question form | `storeQuestion`/`updateQuestion` validation | `mock_test_questions` | Subject label + options A–D + correct option A–D | Subjects feed analytics buckets |
| E4 | Correct answers & explanations storage | Sy | IMPLEMENTED | Question form | Same as E2 | `mock_test_questions` | `correct_option`, `explanation` persisted | Never rendered to students pre-submit (E5) |
| E5 | Answer-key protection | S/Sy | IMPLEMENTED | Take-test view | `RouteController@TakeTest` / `SubmitTest` | `mock_test_questions` | Take-test payload strips correct option/explanation; explanations only in result view | Verified by source + `MockTestTest` coverage |
| E6 | Timer & auto-submit | S | IMPLEMENTED | `take-test.blade.php`, `main.js` | `SubmitTest` | `mock_tests`, `test_attempts` | Server passes duration; JS countdown; on expiry auto-submits form | Client-clock based (E15) |
| E7 | Question navigation | S | IMPLEMENTED | Palette + prev/next in runner | `main.js` | — | Jump between questions, mark palette state, preserve local answers | Includes state-overlap bug fix commit `2e3f542` |
| E8 | Submission & auto-scoring | S | IMPLEMENTED | Submit button + confirm | `RouteController@SubmitTest` (POST) | `test_attempts`, `mock_test_questions` | Compare selected vs correct, compute score/percent/passed, per-subject stats, store breakdown | `MockTestTest` scoring parity tests; no throttle / no server start token |
| E9 | Result generation | S | IMPLEMENTED | `test-result.blade.php` | `Frontend_TestResult` | `test_attempts` | Score circle, pass/fail badge, breakdown w/ explanations, subject pills, retake CTA | Owner-only access |
| E10 | Attempt history | S | IMPLEMENTED | Student tests page | `StudentDashboardController@tests`, metrics recent attempts | `test_attempts` | List attempts with date, score, result link | Used by analytics too |
| E11 | Subject-wise performance stats | S | IMPLEMENTED | Analytics + result page | `StudentMetricsService@subjectReadiness` | `test_attempts` | Aggregates `subject_stats` JSON into readiness %, strong/weak buckets | Subject bucketing helper in service |
| E12 | Admin examination statistics | A | IMPLEMENTED | `backend/dashboard.blade.php`, tests page | `AdminController@dashboard` counts/attempts, tests stats | `test_attempts`, `mock_tests`, `mock_test_questions` | Total attempts, recent attempts, pass-rate/question-bank figures | Part of dashboard cards |
| E13 | Test categories | A/S | IMPLEMENTED | Test forms + public filters | `config/tests.php` (all/mdcat/nums/army) | `mock_tests.category` | Category chips on catalog & student page | Static config whitelist |
| E14 | Multiple attempts / retakes | S | IMPLEMENTED | Retake CTA | `SubmitTest` always inserts new `TestAttempt` | `test_attempts` | One attempt = one row; no per-test attempt limit | Analytics naturally includes retakes |
| E15 | Server-side time enforcement / attempt integrity | Sy | NOT IMPLEMENTED | — | — | — | — | `time_spent_seconds` accepted from client; no server attempt-start token/deadline validation; submit route unthrottled |

### Module F — E-Library

| ID | Feature | User | Status | Frontend | Backend | DB | Workflow | Evidence & Remarks |
|---|---|---|---|---|---|---|---|---|
| F1 | Resource admin list/upload/delete | A | IMPLEMENTED | `backend/elibrary/index.blade.php` | `AdminController@elibrary`, `storeResource`, `deleteResource` | `elibrary_resources` | Upload PDF/Office/ZIP (≤20MB), fill title/category/subject/desc, list, delete | Permission `library` |
| F2 | Categories & subjects | A/S | IMPLEMENTED | Admin form + public category chips | `config/elibrary.php` (all/mdcat/nums/army/past-papers/notes) | `elibrary_resources.category`, `subject` | Whitelisted categories; free-text subject | Labels mapped in views |
| F3 | File metadata autofill | A | IMPLEMENTED | Admin upload form | `AdminController@storeResource` | `elibrary_resources.pages`, `file_size` | Detects page count/size/title hints from uploaded file | Commit `5322f83`; fallback to manual values |
| F4 | Download authorization | G/S | IMPLEMENTED | Download links | `RouteController@Frontend_DownloadResource` (`e-library.download`) | `elibrary_resources` | Guest blocked with notice; logged-in download served; path resolved from DB | Direct static file URL bypasses gate (DEF-3) |
| F5 | Download counters | Sy | IMPLEMENTED | Card label “downloads” | Same handler increments count | `elibrary_resources.download_count` | Increment on each served download; formatted label (k+ ≥1000) | — |
| F6 | Student access restrictions | S | PARTIALLY IMPLEMENTED | Login notice | Download handler checks `Auth` only | `elibrary_resources` | Any authenticated student can download any resource | No enrollment/program-based restriction; public folder bypass (DEF-3) |
| F7 | Public catalog filters | G | IMPLEMENTED | Category tabs | `Frontend_ELibrary` filtered cached collection | `elibrary_resources` | Filter by category + counts | — |
| F8 | Resource search | G | NOT IMPLEMENTED | — | — | — | — | No keyword search in public/student library |

### Module G — Commerce & Payments

| ID | Feature | User | Status | Frontend | Backend | DB | Workflow | Evidence & Remarks |
|---|---|---|---|---|---|---|---|---|
| G1 | Checkout page | G/S | IMPLEMENTED | `pages/courses/checkout.blade.php`, `checkout-page.js` | `CheckoutController@show` (`checkout`) | `courses`, `orders` | Summary (course, price), name/email/phone form; pay button disabled when gateway unconfigured; login handoff | Free courses show enroll action instead |
| G2 | Safepay tracker/passport/hosted redirect | G/S | IMPLEMENTED | Pay button redirect | `CheckoutController@pay` (`checkout.pay`, auth, throttle 10/min), `SafepayService` | `orders` | auth → validate → reuse pending order or create → Safepay tracker → passport/auth → redirect to hosted URL | `SAFEPAY_*` env (values not reproduced); sandbox verified per project docs; **wallet enablement pending** (G18) |
| G3 | Payment status polling | S | IMPLEMENTED | `checkout-page.js` polling | `CheckoutController@status` (POST, auth, throttle 12/min) | `orders` | Poll order status → reconcile tracker if still pending | Returns `{state, redirect}` |
| G4 | Safepay webhook | Sy | IMPLEMENTED | — | `SafepayWebhookController@handle` (`webhooks.safepay`, CSRF-exempt) | `orders`, `enrollments` | HMAC-SHA512 signature check → parse payload → re-fetch tracker → `PaymentService@applyTracker` | Forged signature rejected 400; valid always 200; test `EnrollmentPaymentTest` |
| G5 | Order lifecycle | Sy | IMPLEMENTED | Checkout status UI | `PaymentService`, `SafepayService` | `orders` | pending → paid/failed/cancelled + timestamps, gateway state, failure_reason; paid → enroll | **DEF-4**: amount check skipped if tracker amount null; currency not checked; no payment-attempt expiry job |
| G6 | Free enrollment | S | IMPLEMENTED | Course details CTA | `CheckoutController@enrollFree` (`courses.enroll`, auth, throttle 10/min) | `enrollments`, `notifications` | Free course → enroll immediately → notification → classroom | Tested in `EnrollmentPaymentTest` |
| G7 | Paid enrollment | S | IMPLEMENTED | — | `PaymentService` on `TRACKER_ENDED` | `enrollments`, `orders` | Verified paid tracker → enroll (source `safepay`, order link) → notification | Tested |
| G8 | Manual admin enrollment | A | IMPLEMENTED | `backend/enrollments/index.blade.php` | `AdminEnrollmentController@store` (`enrollments.store`) | `enrollments` | Search student + course → create manual enrollment → notify | Permission `enrollments` |
| G9 | Revoke/restore enrollment | A | IMPLEMENTED | Enrollments table actions | `AdminEnrollmentController@revoke`, `restore` | `enrollments`, `notifications` | Revoke blocks access (reason saved) → restore re-enables → both notify | Tested |
| G10 | Enrollment access gating | Sy | IMPLEMENTED | Classroom/player lock states | `LectureStreamService`, `StudentDashboardController` | `enrollments` | Paid course lecture playback requires active enrollment; cache invalidation on change | Cache key `lecture-access:{userId}:{courseId}` 5 min |
| G11 | Enrollment notifications | Sy | IMPLEMENTED | Notification feed | `EnrollmentService` | `notifications` | Creates `course` type notification on enroll/revoke/restore | Producer verified in source |
| G12 | Receipt/invoice email | S | NOT IMPLEMENTED | — | — | — | — | No payment confirmation email or downloadable receipt |
| G13 | Student order history | S | NOT IMPLEMENTED | — | — | `orders` | — | No student-facing orders/payments page |
| G14 | Admin orders overview | A | PARTIALLY IMPLEMENTED | Recent orders table inside `backend/enrollments/index.blade.php` | `AdminEnrollmentController@index` | `orders` | Shows only a short recent list (limit 12) alongside enrollments | No dedicated orders route/filter/search/detail/status action/receipt resend |
| G15 | Coupons / discount codes | A/S | NOT IMPLEMENTED | — | — | — | — | No discount entity or checkout field |
| G16 | Enrollment expiry enforcement | Sy | NOT IMPLEMENTED | — | — | `enrollments` (expiry-ish metadata exists) | — | No expiry rule in access checks, no expiry command/notification |
| G17 | Refund workflow | A/S | NOT IMPLEMENTED | — | — | `orders` | — | No refund state, action or gateway refund call |
| G18 | Wallet methods (EasyPaisa/JazzCash/Raast) | S | PARTIALLY IMPLEMENTED | Checkout copy/method display driven by config | `SafepayService` intent/payment-method config; `config/services.php` | `orders` | Code can request Safepay intent/payment methods; sandbox account only exposes card (`RAAST=false` per project docs) | Client requirement; blocked on Safepay merchant capability enablement + verification, not code rewrite |

### Module H — Admin Studio

| ID | Feature | User | Status | Frontend | Backend | DB | Workflow | Evidence & Remarks |
|---|---|---|---|---|---|---|---|---|
| H1 | Admin login/logout | A | IMPLEMENTED | `backend/auth/login.blade.php` | `AdminController@showLoginForm`, `login` (throttle 5/min), `logout` | `users` (staff roles) | DB credentials + role in `config/staff.php` + `is_active !== false` → session regenerate → `admin_user` session → dashboard | Default dev admin password change pending (ops) |
| H2 | Admin guard & permission middleware | A | IMPLEMENTED | Sidebar hides links by permission | `AdminAuthMiddleware`, `AdminPermissionMiddleware` (`admin.auth`, `admin.permission:*`) | `users` | Per-request DB revalidation of role/active; permission snapshot in session | Permissions: cms, courses, tests, library, blogs, students, enrollments, settings, staff |
| H3 | Dashboard & analytics | A | IMPLEMENTED | `backend/dashboard.blade.php` + `admin.js` | `AdminController@dashboard` | `users`, `test_attempts`, `courses`, `mock_tests`, `elibrary_resources`, `blogs` | Totals, 7-month attempts/students chart, exam distribution, recent attempts, content counts | Exam distribution from student `target_exam` |
| H4 | CMS manager | A | IMPLEMENTED | `backend/cms/index.blade.php` | `CmsController@index`, `updateSection`, instructors/testimonials/faqs save/delete | `site_contents`, `instructors`, `testimonials`, `faqs` | Section tabs (hero, about, features, process, promo, sections, general, contact, footer) form save + image upload → cache flush | Permission `cms` |
| H5 | Homepage content management | A | IMPLEMENTED | CMS tabs | `CmsController@updateSection` (`cms.section.update`) | `site_contents` | Edits hero/about/features/etc. consumed by `Frontend_Home` | Cache-first payload |
| H6 | Course management | A | IMPLEMENTED | `backend/courses/index.blade.php` | `AdminController@courses`, `createCourse`, `editCourse`, `storeCourse`, `deleteCourse` | `courses` | List/search/create/edit/delete | See D1 |
| H7 | Curriculum builder | A | IMPLEMENTED | `backend/courses/create.blade.php` | `storeCourse` + `admin.js` builder | `courses.curriculum` | 3-tier module/chapter/topic authoring, lecture attach, handouts | See D2–D5 |
| H8 | Lecture management | A | IMPLEMENTED | Builder + status UI | `AdminLectureController@store`, `status`, `retry`, `destroy`, `adminPlaybackUrl` | `lecture_videos` | Upload → poll → preview signed → retry/delete | See D7–D10 |
| H9 | Test & MCQ management | A | IMPLEMENTED | `backend/tests/*` | `AdminController@tests`, `storeTest`, `deleteTest`, `testQuestions`, `storeQuestion`, `updateQuestion`, `deleteQuestion` | `mock_tests`, `mock_test_questions` | Full CRUD | See E1–E4 |
| H10 | E-Library management | A | IMPLEMENTED | `backend/elibrary/index.blade.php` | `AdminController@elibrary`, `storeResource`, `deleteResource` | `elibrary_resources` | Upload/list/delete | See F1–F3 |
| H11 | Blog management | A | PARTIALLY IMPLEMENTED | `backend/blogs/index.blade.php` | `AdminController@blogs`, `storeBlog`, `deleteBlog` | `blogs` | Create (title, slug, category, excerpt, body, cover) + delete | No edit/update route, no author/tags picker (stored fixed/default); no draft/publish state UI |
| H12 | Student management | A | PARTIALLY IMPLEMENTED | `backend/students/index.blade.php` | `AdminController@students` | `users`, `test_attempts`, `enrollments` | Search/list students with attempts/enrollment stats | View-only: no edit, deactivate, password reset, or detail page |
| H13 | Enrollment management | A | IMPLEMENTED | `backend/enrollments/index.blade.php` | `AdminEnrollmentController@index`, `store`, `revoke`, `restore` | `enrollments`, `orders` | Search/filter list, manual enroll, revoke/restore | Orders portion limited (G14) |
| H14 | Staff access management | A | IMPLEMENTED | `backend/staff/index.blade.php` | `AdminStaffController@index`, `store`, `update`, `destroy` | `users` | Create staff with role, edit role/permissions/active, delete | Self-lockout guards and last-admin checks in controller |
| H15 | Site settings | A | PARTIALLY IMPLEMENTED | `backend/settings/index.blade.php` | `AdminController@settings`, `saveSettings` (`settings.*`) | `site_contents` | Edits a small key set (site name, contact phone, WhatsApp, contact email, address) | Other branding/contact values live in CMS manager instead; two overlapping settings surfaces |
| H16 | Course reviews moderation | A | IMPLEMENTED | `backend/reviews/index.blade.php` | `AdminReviewController@index`, `toggleStatus`, `destroy` | `course_reviews` | List/search/course filter, approve/hide, delete | Submission auto-approval undermines it (DEF-5) |
| H17 | Announcement sender | A | NOT IMPLEMENTED | — | — | `notifications` (`type=announcement` supported) | — | No composer, route, audience targeting, or student-dashboard feed integration |
| H18 | Admin audit log | A | NOT IMPLEMENTED | — | — | — | — | No admin action logging |
| H19 | Admin 2FA | A | NOT IMPLEMENTED | — | — | — | — | Password-only admin auth; login throttle 5/min only |
| H20 | Admin panel responsive mobile layout | A | IMPLEMENTED | `backend/layouts/*`, `admin.css`, `admin.js` | — | — | Sidebar toggle + responsive tables/forms; previously verified 14 pages × 15 widths | ?v=time() asset busting on admin.css |

### Module I — Backend & Infrastructure

| ID | Feature | User | Status | Frontend | Backend | DB | Workflow | Evidence & Remarks |
|---|---|---|---|---|---|---|---|---|
| I1 | Routing & middleware | Sy | IMPLEMENTED | — | `routes/web.php` (117 routes), `routes/api.php` (1), `VerifyCsrfToken` except webhooks | — | Public/student/admin/signed route groups; throttles on auth/checkout/review/contact | Missing throttle on test submit & lecture progress (DEF-10) |
| I2 | Controllers | Sy | IMPLEMENTED | — | 15 controllers + base under `app/Http/Controllers` | — | Thin controllers delegating to services | Enumerated in §17 |
| I3 | Models & relationships | Sy | IMPLEMENTED | — | 17 models under `app/Models` | all app tables | Eloquent relations, JSON casts, Course pricing helpers, frontend serializers | `Course::toFrontendArray`, `Notification::isUnread` |
| I4 | Services & business logic | Sy | IMPLEMENTED | — | 8 services: Enrollment, ImageOptimizer, LectureStream, Payment, Safepay, SiteContent, StudentMetrics, VideoProcessing | — | Business rules concentrated in services; checkout, streaming, metrics reuse | Test scoring still inside controller (not extracted) |
| I5 | Migrations & database schema | Sy | IMPLEMENTED | — | 25 migrations | 21 app tables + framework tables | Full schema for users/staff, CMS, courses/lectures/progress, tests/attempts, orders/enrollments, reviews, notifications | `EnrollmentPaymentTest` uses RefreshDatabase sqlite memory |
| I6 | Queue job fallback | Sy | IMPLEMENTED | — | `ProcessLectureVideoJob` | `jobs` table | Fallback dispatch path when queue available; primary path is detached CLI | Workerless architecture; job unused in normal flow |
| I7 | Artisan commands | Sy | IMPLEMENTED | — | `lectures:process`, `lectures:cleanup-orphans` (name as registered), `inspire` | `lecture_videos` | CLI entry points for video processing & cleanup | Cleanup defect DEF-1 |
| I8 | Private lecture storage | Sy | IMPLEMENTED | — | `config/filesystems.php` `lectures` disk; `LectureStreamService` | — | Originals + HLS under `storage/app/lectures/{originals,hls}`; served only through signed controller | Correct place for protected media |
| I9 | Public uploads storage | Sy | IMPLEMENTED | — | `public/uploads/{...}` via controllers | — | Storefront images, e-library docs, course handouts | Direct URL exposure (DEF-3) |
| I10 | Transactional email (Brevo SMTP) | Sy | IMPLEMENTED | Blade mail templates + text parts | `ContactInquiryMail`, `PasswordResetCodeMail`, `config/mail.php` | — | Contact inquiries + password reset codes sent through Brevo SMTP | DNS auth records verified per docs; **live inbox delivery retest pending** |
| I11 | Google OAuth (Socialite) | Sy | IMPLEMENTED | Login/register Google buttons | `StudentAuthController` redirect/callback; `config/services.php` | `users.google_id` | OAuth consent → callback → find-or-create/link user | App in testing mode; publish pending |
| I12 | Safepay client | Sy | IMPLEMENTED | Hosted checkout redirect | `SafepayService` (tracker, passport, reporter) | `orders` | Creates tracker, authenticates, redirects, verifies webhook signature | Keys in dev .env; production keys pending (ops) |
| I13 | FFmpeg pipeline | Sy | IMPLEMENTED | — | `VideoProcessingService`, `config/video.php` | `lecture_videos` | Detects binaries; builds HLS; marks ready/failed; fallback when missing | Workerless detached process; timeout 14400s |
| I14 | Caching layer | Sy | IMPLEMENTED | — | `SiteContentService` (cms_* keys, TTL), `LectureStreamService` access cache, model `Concerns::flushCache` | `cache` store | Cache-first CMS + enrollment access cache; flush on writes | TTL `CMS_CACHE_TTL` default 3600 min 60 |
| I15 | Scheduled tasks | Sy | NOT IMPLEMENTED | — | `app/Console/Kernel.php` `schedule()` body empty (only commented inspire) | — | — | No cron for cleanup, expiry, or orphan sweep; requires cron entry on host |
| I16 | JSON API for mobile | Sy | NOT IMPLEMENTED | — | `routes/api.php`: only `GET /api/user` behind `auth:sanctum` | `personal_access_tokens` (Sanctum installed) | — | Full `/api/v1/*` plan exists only as documentation |
| I17 | Health check endpoint | Sy | NOT IMPLEMENTED | — | — | — | — | No `/health`/status probe route |
| I18 | CI pipeline | Sy | NOT IMPLEMENTED | — | — | — | — | Tests run manually; no GitHub Actions workflow in repo |
| I19 | Sitemap generation | Sy | NOT IMPLEMENTED | — | — | — | — | No sitemap.xml route/generation |
| I20 | Automated test suite | Sy | IMPLEMENTED | — | `tests/Feature/*`, `tests/Unit/*` (6 files, 31 methods, 95 assertions) | sqlite in-memory | Auth gate, contact form, enrollment/payment, mock test, examples | Passed previously this session; gaps listed in §17.4 |
| I21 | Config/env onboarding reference | Sy | PARTIALLY IMPLEMENTED | — | 18 config files including `staff.php`, `tests.php`, `elibrary.php`, `video.php` | — | Config-driven roles/categories/video ladder | `.env.example` missing SAFEPAY/WHATSAPP/LECTURE/FFMPEG keys (DEF-11) |

### Module J — Mobile Application Preparation

| ID | Feature | User | Status | Frontend | Backend | DB | Workflow | Evidence & Remarks |
|---|---|---|---|---|---|---|---|---|
| J1 | Mobile build plan document | Sy | IMPLEMENTED | — | `docs/mobile-app-plan.md` | — | 20-screen Flutter plan, `/api/v1/*` endpoint contract, build order, open decisions | Planning artifact only (2026-11-19); Flutter locked; native-only; no code |
| J2 | API auth endpoints (login/register/google/me/logout + 3-step reset) | Sy | PLANNED | — | planned `routes/api.php` v1 | `device_tokens` (new) | Sanctum token issue/revoke, Google `id_token` verify, reset token flow | Plan §1.1 |
| J3 | API catalog & student endpoints (`/home`, `/me/dashboard`, `/courses*`, `/tests*`, `/elibrary*`, `/me/*`) | Sy | PLANNED | — | planned API controllers + API Resources | existing tables | Server-composed payloads and resources | Plan §2.1–2.3 |
| J4 | Playback & progress API twins | Sy | PLANNED | Flutter video player | planned `/lectures/{id}/playback-url|progress`; service extraction | `lecture_progress` | Reuse `LectureStreamService` via extracted `LecturePlaybackService` | Plan §2.4 |
| J5 | Attempt submission API + shared scoring service | Sy | PLANNED | Flutter runner | planned `POST /tests/{slug}/attempts`; extract `TestScoringService` | `test_attempts` | Idempotent `client_attempt_id`, server scoring parity | Plan §2.5 |
| J6 | Flutter app (20 screens) | S | PLANNED | Flutter routes (splash→login→home→courses→classroom→player→tests→runner→result→review→library→PDF→profile→notifications→static) | — | — | Riverpod/go_router/dio/Video.js-equivalent HLS stack | Plan §3 |
| J7 | FCM push & device tokens | Sy | PLANNED | Flutter notification handling | planned `POST /me/device-tokens`, server push triggers | `device_tokens` (new) | Token register/revoke on login/logout; server-side triggers on content events | Plan §4 |
| J8 | Offline cache & offline downloads | S | PLANNED | — | — | local app storage | Deferred to Phase 3 (online streaming + progress sync in v1) | Plan §3.4 |
| J9 | Account deletion (store requirement) | S | NOT IMPLEMENTED | — | — | `users` | — | Required before store review (Apple) — Apple requires in-app deletion path |
| J10 | Store release preparation | Sy | PLANNED | — | — | — | Store assets, privacy page, data-safety form, Codemagic iOS builds, contract tests | Plan §5 |

---

## 4. Public Website Features

**Implemented (18/20):** Home (dynamic hero/about/counters strip/features/process/course slider with category tabs/team/promo/testimonials/blog), About, FAQ, Contact + throttle-limited inquiry mail, Privacy Policy, Terms & Conditions, Error page, Course catalog, Course details + rating summary, Course review submission/display, Practice Tests catalog with categories, Take-test runner (login-gated), Test result page (owner-only), E-Library catalog, E-Library download (login-gated), Blog list with client-side category/tag/search filter, Blog details with prev/next/related, Legacy URL redirects, responsive header/footer navigation with auth-aware menus (the 18th item is the navigation/layout row A18; A19–A20 are partial/absent).

**Partially implemented:** SEO metadata — per-page title/meta description/keywords exist and `robots` is `INDEX,FOLLOW`, but there is no canonical, Open Graph/Twitter card data, no sitemap, and `robots.txt` allows all crawling (A19, I19).

**Not implemented:** Public site search across courses/tests/e-library (A20). Only blog list filtering is client-side over cached data.

**Access/behaviour notes:**
- Contact form email acceptance is verified at the application layer (`ContactInquiryMail` → Brevo SMTP); the customer-facing inbox receipt depends on the domain mailbox/MX which project docs mark as pending.
- Public course/blog detail routes silently show the first item for unknown slugs (DEF-9).
- Course handouts and e-library files sit under `public/uploads/`, so their URLs can bypass the login/enrollment gates (DEF-3).
- Counters on the home/about “fun fact” strip are static presentation values, not derived from data.
- Site is online-only by design: no map, address block, or “visit us” section exists.

---

## 5. Student Portal Features

**Implemented core learning loop:** dashboard (stats, countdown, subject readiness, recent attempts, course cards, tests, resources), My Courses with progress, classroom with 3-tier curriculum and lecture progress ticks, inline quiz studio, signed HLS video playback with resume and progress autosave, completion tracking per lecture, tests hub with attempt history, results with explanations, subject-wise analytics and action plan, study streak, student e-library with login-gated download, notification center with filters/read/delete, settings for profile fields and password, responsive portal navigation.

**Partial / UI-only:**
- **Dashboard announcements are UI only** — two hardcoded cards in `StudentDashboardController@dashboard`; the `notifications` table and `announcement` type are not wired to the dashboard.
- **Notification producers are partial** — enroll/revoke/restore/test-result notifications are created; `announcement` and `system` types have no producer or admin UI.
- **Video pipeline caveat** — code path is implemented, but the workerless upload-process route through a real HTTP/FPM request was not exercised by the prior project work (only CLI/tinker). Treat end-to-end production upload as unverified runtime until tested once on dev.
- **Handout visibility** — handouts are uploaded via the course builder endpoint; the student-facing surfacing path was not runtime-verified in this audit.

**Not implemented:** student avatar upload (default/Google avatar only), self-serve account deletion, email verification for registration.

**Behavior details & limitations (evidence):**
- Settings password update requires only `min:6|confirmed` and does **not** ask for the current password (DEF-6). `target_exam` is free text max 30 and stored lowercase; header/display uppercases it.
- Exam countdown date is hardcoded (`Carbon::create(2026, 8, 25)` in dashboard); it needs configuration before/after that date.
- Lecture progress completion threshold comes from `config/video.php` (`completion_threshold` 90 and near-end tolerance).
- Classroom enrollment authorization cache key `lecture-access:{userId}:{courseId}` TTL 5 min is invalidated by enrollment service on changes.
- Notifications routes are outside the `auth` middleware group; the controller performs the auth/ownership checks (no automated coverage for ownership).
- Legacy `/profile` page exists without an auth guard and duplicates `/student/settings` (DEF-8).

---

## 6. Admin Studio Features

**Implemented:** Admin authentication (custom `admin_user` session; DB-only, throttle 5/min, session regenerate, `is_active` and role re-checked on each request), role/permission middleware and sidebar gating, dashboard analytics (students, attempts, downloads, exam distribution, 7-month chart, recent attempts, content counts), CMS manager (9 sections + instructors/testimonials/FAQs with image uploads and cache flush), course CRUD + curriculum builder + handouts, lecture upload/status/retry/delete/signed preview, tests + MCQ bank CRUD, e-library management, enrollment management (manual enroll/revoke/restore), staff access management (roles from `config/staff.php`), course review moderation, settings, responsive admin layout.

**Partially implemented:**
- **Blog management** — create/delete only; no edit/update route, author/tags pickers, cover media management beyond upload, or draft/publish states (H11).
- **Student management** — read-only directory with search and attempt/enrollment stats; no edit, deactivate, password reset, or student detail page (H12).
- **Site settings** — only 5 keys editable; overlapping with CMS general/contact tabs (H15).
- **Orders** — only a 12-row recent orders table inside the enrollments page; no dedicated orders screen, search, status transition, or receipt resend (G14).

**Not implemented:** announcement composer/broadcast (H17), admin audit log (H18), admin 2FA (H19), dedicated orders management (G14), student order history/receipts (G12–G13), refunds (G17), coupons (G15), enrollment expiry admin (G16), blog editing (H11), mobile-ready API.

**Guardrails observed:** `AdminStaffController` contains self-lockout/last-admin protections; permission middleware blocks routes even if UI hides links; staff management can create staff-only roles (instructor: courses/tests/enrollments by default; staff: students/enrollments/library by default; admin: all — `config/staff.php`).

---

## 7. Backend and Database Inventory

### 7.1 Application code map

| Layer | Count | Files / symbols |
|---|---|---|
| Routes | 117 web + 1 api | `routes/web.php`, `routes/api.php` |
| Controllers | 16 files (15 + base) | `Auth/PasswordResetController`, `Auth/StudentAuthController`, `Backend/AdminController`, `Backend/AdminEnrollmentController`, `Backend/AdminLectureController`, `Backend/AdminReviewController`, `Backend/AdminStaffController`, `Backend/CmsController`, `CheckoutController`, `CourseReviewController`, `LectureStreamController`, `NotificationController`, `RouteController`, `SafepayWebhookController`, `Student/StudentDashboardController` |
| Models | 17 + Concerns | `Blog`, `Course`, `CourseReview`, `ElibraryResource`, `Enrollment`, `Faq`, `Instructor`, `LectureProgress`, `LectureVideo`, `MockTest`, `MockTestQuestion`, `Notification`, `Order`, `SiteContent`, `TestAttempt`, `Testimonial`, `User` |
| Services | 8 | `EnrollmentService`, `ImageOptimizerService`, `LectureStreamService`, `PaymentService`, `SafepayService`, `SiteContentService`, `StudentMetricsService`, `VideoProcessingService` |
| Middleware | 2 custom | `AdminAuthMiddleware`, `AdminPermissionMiddleware` |
| Commands | 2 app commands | `ProcessLectureCommand`, `CleanupOrphanMediaCommand` (`app/Console/Kernel.php` schedule empty) |
| Jobs | 1 | `ProcessLectureVideoJob` (fallback) |
| Mailables | 2 | `ContactInquiryMail`, `PasswordResetCodeMail` (+ text views) |
| Config | 18 files | including `staff.php`, `tests.php`, `elibrary.php`, `video.php`, `services.php`, `cache.php` |
| Views | 62 Blade | frontend (public/auth/courses/tests/student), backend (14 admin page groups), emails, layouts, components |
| Frontend JS | 13 project files | `main.js`, `lecture-player.js`, `checkout-page.js`, `course-pagination.js`, `course-portal.js`, `profile-page.js`, `profile-header.js`, `preloader.js`, vendor bundle, `app.min.js`, `backend/js/admin.js` |
| Seeders | 4 | `DatabaseSeeder`, `DemoContentSeeder` (5 courses, 5 tests × 15 MCQs, 5 e-library files), `SiteCmsSeeder`, `TestimonialSeeder` |

### 7.2 Database tables (from 25 migrations)

| Area | Tables |
|---|---|
| Identity/auth | `users` (+ google/profile/access fields), `password_reset_tokens`, `personal_access_tokens` |
| Framework | `jobs`, `failed_jobs` (plus Laravel cache/sessions tables as configured) |
| CMS/content | `site_contents`, `blogs`, `instructors`, `testimonials`, `faqs` |
| Courses/video | `courses`, `lecture_videos`, `lecture_progress`, `course_reviews` |
| Practice tests | `mock_tests`, `mock_test_questions`, `test_attempts` |
| Library | `elibrary_resources` (downloads converted to integer) |
| Commerce | `orders`, `enrollments` (backfill migration included) |
| Engagement | `notifications` |
| Planned (not migrated) | `device_tokens` (mobile plan) |

Key schema behaviours verified in code: `courses.curriculum` JSON (mixed 2/3-tier), `lecture_videos` processing status + paths, `lecture_progress` unique per user+lecture, `orders` holds gateway id/tracker/amount/state timestamps/failure reason, `enrollments` holds source/status/revoked metadata, `users` holds role/permissions JSON/is_active/google_id/avatar/target_exam.

### 7.3 Background processing

- Upload → store original on private `lectures` disk → spawn detached `php artisan lectures:process {lecture}` → FFprobe/FFmpeg builds HLS 240–1080p (6s segments, loudnorm −16 LUFS) → status row updated; no FFmpeg → ready with original-only fallback.
- `lectures:cleanup-orphans` exists with dry-run default and `--delete`; it is **not scheduled** and carries the data-loss defect DEF-1.
- `ProcessLectureVideoJob` remains as a queue fallback, but the runtime relies on the detached command; queue driver/worker not required.
- `schedule()` is empty — no cron-driven housekeeping exists.

### 7.4 Caching & sessions

- CMS cache keys: `cms_site_settings_v1`, `cms_home_payload_v1`, `cms_courses_all_v1`, `cms_blogs_all_v1`, `cms_tests_all_v1`, `cms_elibrary_all_v1`, `cms_faqs_all_v1`; TTL env `CMS_CACHE_TTL` (default 3600, min 60); every CMS write calls `flushCache()`.
- Lecture access cache: `lecture-access:{userId}:{courseId}` (5 min).
- Students use Laravel session guard; admins use separate session key `admin_user`.

---

## 8. Third-Party Integrations

| Integration | Purpose | Config surface | Code | Status | Notes / Limits |
|---|---|---|---|---|---|
| **Safepay** (hosted checkout, tracker/passport/reporter) | Course payments (cards; wallets pending) | `config/services.php` + `.env` (`SAFEPAY_*`, environment) | `SafepayService`, `CheckoutController`, `SafepayWebhookController` | IMPLEMENTED (sandbox verified per docs) | Live keys + production env + webhook dashboard registration pending; wallet capability `RAAST=false` on sandbox (G18) |
| **Brevo SMTP** | Contact form + password reset code emails | `config/mail.php` + `.env` | Mailables | IMPLEMENTED | DNS auth records verified per docs; inbox delivery retest + mailbox MX pending |
| **Google OAuth (Laravel Socialite)** | Sign in / sign up with Google | `config/services.php` + `.env` | `StudentAuthController` | IMPLEMENTED | App in testing mode; publish/consent screen pending; Google-only accounts guided in reset flow |
| **FFmpeg / FFprobe** | HLS transcoding & probing | `config/video.php` + `.env` (`FFMPEG_*`) | `VideoProcessingService`, `ProcessLectureCommand` | IMPLEMENTED | Graceful fallback to original MP4 if binaries missing; workerless spawn path runtime-unverified in this audit |
| **WhatsApp contact link** | Support/contact CTA driven by CMS/service config | `site_contents`/settings | Layout/footer views | IMPLEMENTED | Link-only integration (no WhatsApp Business API) |
| **Hostinger/Dev hosting & CDN** | Delivery, immutable static caching | deployment side | `?v=N` asset busting in 5 layouts | IMPLEMENTED | `style.css` versioned via `filemtime`; unchanged assets must bump `?v` manually |
| **GitHub** | Source hosting | git remote | — | IMPLEMENTED | PAT rotation pending per go-live checklist (not reproduced here) |
| **Firebase Cloud Messaging** | Planned push | — | — | PLANNED | Mobile plan Phase 3; no project/config/data yet |
| **Codemagic** | Planned iOS CI | — | — | PLANNED | Mobile plan Phase 4 |

No credentials, tokens, or secret values are reproduced in this report; all are held in `.env` outside version control (with the known `.env.example` gap DEF-11).

---

## 9. Complete End-to-End Workflow Analysis

Each workflow is traced as **UI → Route → Middleware → Controller → Service → DB/External → Response/UI**. “Verified” below means verified at source level plus any existing automated tests; runtime-only claims from project docs are labelled.

### W1. Visitor → Registration → Student Account
`GET /register` → view → `POST /register` (throttle 5/min) → `StudentAuthController@register` validation → `users` create (`role=student`, `is_active=true`) → `Auth::login` → redirect → portal dashboard.
**Stages:** registration complete; login complete; Google signup complete; logout complete; account state for students not enforced (B11); email verification absent (B13); account deletion absent (B12).
**Tests:** `AuthGateTest` covers gate/register/login behaviors.
**Unverified runtime:** Google consent screen in production mode; inbox receipt for reset mail.

### W2. Student → Course Catalog → Checkout → Payment → Enrollment
`GET /course` → `GET /courses/{slug}` → (free) `POST /courses/{slug}/enroll` → `EnrollmentService` → notification; (paid) `POST /checkout/{slug}` (auth, throttle) → `PaymentService@findOrCreatePendingOrder` → `SafepayService@createTracker/passport` → redirect to Safepay → browser return `GET /checkout/return/{reference}` and/or polling `POST /checkout/status/{reference}` → tracker re-fetch → `applyTracker` → `TRACKER_ENDED` → order paid, `EnrollmentService@enroll` → notification → classroom unlocked. Webhook `POST /webhooks/safepay` independently reconciles (signature verified first).
**Stages:** order creation complete; gateway redirect complete; polling complete; webhook complete; enroll on paid complete; manual enrollment complete; revoke/restore complete; receipts/order history absent (G12–G14); coupons absent (G15); expiry absent (G16); refunds absent (G17); wallet methods pending external enablement (G18); amount/currency validation gaps (DEF-4).
**Tests:** `EnrollmentPaymentTest` (10 tests) covers order/enroll/webhook/access cases.
**Unverified runtime:** real sandbox card payment was exercised earlier per project docs; **production payment not possible without live keys**, and wallet flows unverified.

### W3. Student → My Courses → Classroom → Lecture Playback
`GET /student/courses` → enrolled list → `GET /student/classroom/{slug}` (enrollment check) → lecture select → JS `POST /student/lectures/{id}/playback-url` → `LectureStreamController@playbackUrl` → `LectureStreamService` (enrollment + signed HLS/MP4 URL + `resume_seconds`) → Video.js loads signed playlist → segments requested via signed `/media/lectures/{video}/{file}` → `stream` verifies signature/expiry → traversal-safe file serve → JS posts `POST /student/lectures/{id}/progress` on state changes → `LectureProgress` upsert → dashboard/course rings update.
**Stages:** enrollment gating complete; signed URL complete; HLS ladder complete; fallback original complete; progress/resume/complete complete; progress route not throttled (DEF-10); no tests for signed access/traversal (test gap).
**Unverified runtime:** workerless FPM spawn for new uploads; this audit performed no playback/transcode actions.

### W4. Student → Practice Test → Submission → Result → Analytics
`GET /tests` → `GET /test/{slug}` login guard → questions rendered with answers stripped → JS timer + palette + auto-submit → `POST /test/{slug}/submit` → `RouteController@SubmitTest` scoring → `TestAttempt` (score, percent, passed, breakdown, subject_stats) → result page `GET /test/result/{attempt}` owner-gated → analytics `GET /student/analytics` via `StudentMetricsService` (readiness, streak, action plan).
**Stages:** all stages complete; answer-key protection complete; submit route unthrottled and time client-trusted (E15/DEF-10); no server-side attempt window.
**Tests:** `MockTestTest` (5 tests).

### W5. Student → E-Library → Resource Access → Download
`GET /e-library` → category filter → guest sees login notice; logged-in clicks download → `GET /e-library/download/{slug}` → login check → DB resource path resolution → `download_count` increment → file download from `public/uploads/elibrary/`.
**Stages:** catalog complete; login gate complete; counter complete; no enrollment-level restriction (by design; F6 partial); **direct file URL bypass exists** (DEF-3); no search (F8).

### W6. Admin → Course Builder → Curriculum → Lecture Publishing
`admin.auth` + `admin.permission:courses` → `GET /admin/courses/create|{slug}/edit` → builder UI → `POST /admin/courses` → course saved with JSON curriculum → handout uploads via `POST /admin/courses/upload-resource` → `POST /admin/lectures` (multipart video) → `AdminLectureController@store` validates & stores on private disk → record queued/pending → JS polls `GET /admin/lectures/{id}/status` → detached `lectures:process` running → FFmpeg HLS output → status ready → preview `GET /admin/lectures/{id}/preview-url` → signed playback. Delete/retry supported.
**Stages:** builder complete; lecture storage complete; status/preview/retry/delete complete; cleanup command partial + defective (D13/DEF-1); no admin UI for cleanup; no schedule.
**Unverified runtime:** detached process start in production PHP-FPM environment (only CLI/tinker exercised post-workerless change per docs).

### W7. Admin → Test Creation → MCQ Management → Examination
`admin.permission:tests` → `GET /admin/tests` → `POST /admin/tests` create → `GET /admin/tests/{slug}/questions` → add/edit/delete questions with options/correct/explanation/subject → student sees test if active and has ≥1 question → takes test (W4).
**Stages:** complete end-to-end.
**Tests:** `MockTestTest` partially.

### W8. Admin → Student Management → Enrollment Administration
`admin.permission:students` → `GET /admin/students` (search + stats, read-only) → `admin.permission:enrollments` → `GET /admin/enrollments` (list + recent orders) → `POST /admin/enrollments` manual enroll → `POST .../revoke` → `POST .../restore` → student notified; access cache invalidated.
**Stages:** enrollment admin complete; student admin view-only (H12); orders oversight partial (G14); no audit log (H18).
**Tests:** `EnrollmentPaymentTest` covers revoke/restore access behavior.

### W9. Admin → CMS → Public Website Updates
`admin.permission:cms` → `GET /admin/cms` tabs → `POST /admin/cms/section` with text/image uploads → `SiteContentService` writes + flushes cache → public pages consume cached payloads → instructors/testimonials/faqs CRUD same pattern. Settings page edits a separate small key set.
**Stages:** complete; static legal pages and dashboard announcements are not CMS-managed; counter strip is static.
**Tests:** none for CMS.

### W10. Student → Password Recovery → Email Code → Password Reset
`GET /forgot-password` → `POST /forgot-password` (throttle 5/min) → generic outcome; existing non-Google account gets random 6-digit code (hashed, TTL) emailed via `PasswordResetCodeMail` (Brevo) / dev log fallback; Google-only gets explanatory message instead → `GET /verify-code` (session token) → `POST /verify-code` (throttle 6/min) → `GET /reset-password` → `POST /reset-password` (throttle 5/min) → password hash updated, token consumed → login.
**Stages:** all code stages complete; branded email template complete (`216fdbf`); **live inbox receipt unverified** (resend/retest pending per project docs; Brevo domain auth verified).
**Tests:** `AuthGateTest` covers recovery gates/validation partially.

### 9.1 Workflow completion summary

| Workflow | Code-complete | Partial / gaps | Runtime-unverified |
|---|---|---|---|
| W1 Registration | Yes (email verify + account deletion absent) | Student account state enforcement | Google production consent |
| W2 Checkout→Enrollment | Yes | Receipts/orders/coupons/expiry/refunds; wallets blocked externally; amount-currency DEF | Production payment; wallets |
| W3 Classroom→Playback | Yes | Progress throttle; no signed-access tests | Workerless FPM pipeline spawn |
| W4 Test→Result→Analytics | Yes | Server-side time enforcement | — |
| W5 E-Library download | Yes | Search absent; enrollment scope; direct URL bypass DEF | — |
| W6 Course builder→Lecture publish | Yes | Cleanup command defect; no schedule; handouts access DEF | FPM detached processing |
| W7 Test creation→Exam | Yes | — | — |
| W8 Student/Enrollment admin | Yes | Student edit/deactivate absent; orders partial | — |
| W9 CMS→Website | Yes | Static legal/counter content; no CMS tests | — |
| W10 Password recovery | Yes | — | Final inbox delivery |

---

## 10. Existing Features Status Matrix

| Module | IMPLEMENTED | PARTIALLY IMPLEMENTED | UI ONLY | NOT IMPLEMENTED | PLANNED | Total |
|---|---:|---:|---:|---:|---:|---:|
| A Public Website | 18 | 1 | 0 | 1 | 0 | 20 |
| B Auth & Accounts | 10 | 1 | 0 | 2 | 0 | 13 |
| C Student Study Hub | 16 | 1 | 1 | 1 | 0 | 19 |
| D Course & Curriculum | 13 | 1 | 0 | 1 | 0 | 15 |
| E Practice Test Engine | 14 | 0 | 0 | 1 | 0 | 15 |
| F E-Library | 6 | 1 | 0 | 1 | 0 | 8 |
| G Commerce & Payments | 11 | 2 | 0 | 5 | 0 | 18 |
| H Admin Studio | 14 | 3 | 0 | 3 | 0 | 20 |
| I Backend & Infrastructure | 15 | 1 | 0 | 5 | 0 | 21 |
| J Mobile Preparation | 1 | 0 | 0 | 1 | 8 | 10 |
| **Total** | **118** | **11** | **1** | **21** | **8** | **159** |

---

## 11. Partially Implemented Features

| ID | Feature | What exists | What is missing / limited | Evidence |
|---|---|---|---|---|
| A19 | SEO meta | Per-page title/description/keywords + robots meta | Canonical, OG/Twitter, sitemap, robots policy | layouts `header.blade.php`/`auth.blade.php`, `public/robots.txt` |
| B11 | Student account state | `users.is_active`, enforced for staff | Student login/portal ignores `is_active`; no admin toggle | `AdminController@login`, `AdminAuthMiddleware`, `StudentAuthController` |
| C16 | Notification producers | Enrollment/revoke/restore + result notifications; types list incl. `announcement`,`system` | No producer/admin UI for announcement/system | `Notification::TYPES`, `EnrollmentService`, `SubmitTest` |
| D13 | Orphan media cleanup | Command with dry-run/`--delete` | Column mismatch would delete valid originals (DEF-1); CLI-only; unscheduled | `CleanupOrphanMediaCommand` (`pluck('file_path')` vs `original_path`) |
| F6 | E-Library restrictions | Login gate, counter | Any logged-in user; direct URL bypass (DEF-3) | `Frontend_DownloadResource`, `public/uploads/elibrary/` |
| G14 | Admin orders overview | Recent 12 orders in enrollments page | No dedicated screen, filters, state actions, receipt resend | `AdminEnrollmentController@index` |
| G18 | Wallet payments | Safepay intent/method configurable; sandbox card flow | Wallet visibility/verification blocked by Safepay merchant capabilities (`RAAST=false`) | `SafepayService`, project go-live notes |
| H11 | Blog management | Create + delete | No edit, author/tags, draft/publish | `AdminController@blogs/storeBlog/deleteBlog` |
| H12 | Student management | Search/list + stats | No edit/deactivate/reset/detail | `AdminController@students` |
| H15 | Site settings | 5 editable keys | Other branding/contact in CMS; two surfaces | `AdminController@settings/saveSettings` |
| I21 | Config/env onboarding | 18 config files including new domain configs | `.env.example` missing SAFEPAY/WHATSAPP/LECTURE/FFMPEG keys (DEF-11) | `.env.example` |

---

## 12. Missing Features

Categorised per audit rules. Nothing below is invented as a client requirement unless marked category A.

### A. Client requirement not implemented (or externally pending)
1. **EasyPaisa / JazzCash / Raast wallet methods at checkout** — client asked for wallet payments; Safepay gateway integration is built, but sandbox account capabilities lack Raast (`RAAST=false`), so wallets cannot be enabled/verified yet. Needs Safepay merchant enablement, then method verification and checkout copy confirmation (G18).
2. **Mobile app (native Flutter)** — client initiative 2026-11-19; plan documented, zero implementation (J2–J10).
3. **Operational receipts tied to client requirements:** a monitored contact mailbox (MX) so the implemented contact form reaches an inbox; production publish of the Google OAuth app; live Safepay keys and webhook registration. (Setup items, not code gaps.)

### B. Planned feature not yet developed (from project documentation)
1. Mobile API v1 auth endpoints (login/register/google/me/logout + 3-step reset with reset token).
2. Mobile API v1 catalog/student endpoints (`/home`, `/me/dashboard`, `/courses*`, `/tests*`, `/elibrary*`, `/me/*`).
3. Mobile playback/progress API twins and `LecturePlaybackService` extraction.
4. Mobile attempt submission API with shared `TestScoringService` and idempotent `client_attempt_id`.
5. Flutter client (20 screens, Riverpod/go_router/dio/HLS player/PDF viewer).
6. FCM device tokens (`device_tokens` table) and push triggers.
7. Offline cache/download layer (deferred Phase 3 in plan).
8. Store release preparation (assets, privacy page, data-safety, Codemagic iOS builds, contract tests).
9. Go-live checklist operations: Safepay dashboard webhook registration, sandbox→live key rotation, GitHub PAT + SSH password rotation, admin default password change, Google OAuth publish, mailbox/MX.

### C. New functionality apparently required by the product but absent
1. Payment receipt email / invoice download.
2. Student order/payment history page.
3. Dedicated admin orders management (filters, state view, resend receipt).
4. Enrollment expiry enforcement + expiry communication.
5. Coupons / discount codes.
6. Refund workflow.
7. Course completion rule + certificates.
8. Search across courses, tests and e-library.
9. Admin announcement composer + real student dashboard announcement feed.
10. Admin student actions: edit, deactivate, reset password, student detail.
11. Student avatar upload.
12. Blog editing + author/tags + draft/publish state.
13. Admin audit log and admin 2FA.
14. Self-serve account deletion (store requirement).
15. Email verification / change-email flow.
16. Server-side exam integrity (attempt token, server deadline, submit throttle).
17. SEO package: sitemap.xml, robots policy, canonical/OG/Twitter meta.
18. Scheduled housekeeping (orphan cleanup, expiry, stale sessions) wired to the scheduler.
19. Health-check endpoint and CI pipeline.
20. Lecture captions/subtitles/notes attachments.
21. Admin-configurable exam countdown date and real platform statistics on home/about.

### Documented as completed but not independently confirmable in this audit
- **Workerless lecture processing on a real HTTP upload** (code complete; docs note only CLI/tinker was exercised after the change).
- **Password-reset and contact email reaching recipient inboxes** (Brevo accepts + domain auth verified; final inbox retest/MX pending per project docs).
- **Production Safepay money movement and wallet methods** (sandbox card flow verified earlier per docs; live keys & wallet capability pending).
- **Production Google OAuth consent** (dev testing mode; publish pending).
- **Handout surfacing in the student classroom** (upload verified in code; student runtime path not verified here).
- **No live runtime/browser checks were performed during this audit** (read-only static audit + prior test run/report evidence); every “IMPLEMENTED” row is supported by source evidence and, where available, tests.

---

## 13. Planned but Undeveloped Features

These come only from `docs/mobile-app-plan.md` (status line: “planning only (2026-11-19). No code written yet.”), `PROJECT_ROADMAP.md` go-live checklist and project history notes. No client-requirement document beyond these mentions mobile or the following.

| Plan item | Source | Current state | Dependencies before build |
|---|---|---|---|
| `/api/v1` auth (Sanctum tokens, 3-step reset) | mobile plan §1.1 | Not started (`routes/api.php` stub only) | Sanctum already installed (`HasApiTokens`) |
| API shared infra: v1 prefix, JSON errors, API Resources, throttles | §1.2 | Not started | — |
| `device_tokens` table | §1.2 | Not migrated | Firebase project |
| Home/dashboard/catalog/my-content APIs | §2.1–2.3 | Not started | Services reuse (`StudentMetricsService`, `SiteContentService`) |
| Playback/progress API and `LecturePlaybackService` extraction | §2.4 | Not started | `LectureStreamService` exists |
| Attempt submission API + `TestScoringService` extraction | §2.5 | Not started | `SubmitTest` scoring exists in controller |
| 20 Flutter screens | §3.2 | Not started | APIs + design tokens + Google/Firebase configs |
| FCM + push triggers + admin announcement push | §4 | Not started | Firebase project, `device_tokens` |
| Offline layer (cache + queued progress + video downloads) | §3.4 / §4 | Not started (explicitly deferred) | App core stable |
| Contract tests, widget/integration tests, store assets, Codemagic iOS | §5 | Not started | API + app |
| Go-live ops checklist (webhook dashboard registration, live keys, rotations, OAuth publish, admin password, MX) | `PROJECT_ROADMAP.md` | Pending | Provider dashboards/credentials |

**Open decisions blocking Phase 4 (from plan §7):** payments model (A companion-only recommended / B IAP / C hybrid), Android/iOS Google OAuth client IDs, Firebase project, package id (`pk.doctorsinnelite.app` suggested), offline video in v1 (recommendation: no).

---

## 14. Backend-Only and UI-Only Functionality

### UI ONLY (1)
| ID | Feature | UI | Why not implemented |
|---|---|---|---|
| C2 | Dashboard announcements | Two announcement cards rendered on student dashboard | Content is a hardcoded PHP array in `StudentDashboardController@dashboard`; no DB read, no admin authoring, no audience targeting |

### Backend-only / CLI-only surfaces (status carried in module tables, not counted as BACKEND ONLY status)
- `lectures:cleanup-orphans` — Artisan command with no admin UI (D13; defective — see Appendix A).
- `ProcessLectureVideoJob` — queue fallback path, not reachable from any UI flow (I6; primary path is detached command).
- `lectures:process` — internal Artisan entry invoked by detached spawn, not admin-facing (I7).
- `GET /api/user` — Sanctum stub route, unused by any client (I16).
- Cache keys / internal service helpers (I14) — infrastructure, intentionally UI-less.

No feature was classified **INACCESSIBLE** or **BACKEND ONLY** as a primary status: every user-facing backend capability has a reachable route/UI, and the CLI-only items above are operational tooling by design. Legacy `/profile` is reachable (but unguarded — DEF-8).

---

## 15. Mobile App Readiness

**Plan status:** documented only (`docs/mobile-app-plan.md`, 2026-11-19). Decision locked: Flutter, native-only, no webview; thin client against new `/api/v1` (Sanctum tokens); website/admin unchanged.

**Readiness assessment**

| Plan area | Planning | Implementation | Readiness notes |
|---|---|---|---|
| Auth endpoints (login/register/google/me/logout, 3-step reset) | Defined | **None** | `HasApiTokens` on User + Sanctum installed; session-based controllers must be wrapped/extracted; Google `id_token` verification (tokeninfo/lib) not written |
| Shared response infra (v1 prefix, JSON errors, Resources, throttle) | Defined | **None** | `routes/api.php` is a 1-route stub; no API Resources; no exception rendering force-JSON config |
| Read APIs (home, catalog, my content) | Defined | **None** | All underlying data/services exist (`StudentMetricsService`, `SiteContentService`, `Course::toFrontendArray`, `ElibraryResource`, `MockTest`); controllers return Blade, not JSON |
| Video playback/progress API | Defined | **None** | `LectureStreamService`/`LectureStreamController` logic reusable; extraction into `LecturePlaybackService` not done; signed URLs are already bearer-independent |
| Attempt submission API + scoring extraction | Defined | **None** | Scoring exists inside `RouteController@SubmitTest`; idempotency (`client_attempt_id`) not built; no server attempt token (also affects web integrity) |
| Push/FCM (`device_tokens`, triggers) | Defined (Phase 3) | **None** | No table migration, no Firebase project, no token endpoints |
| Flutter app (20 screens) | Defined | **None** | No Flutter project in repo |
| Offline cache/downloads | Deferred | **None** | Explicitly out of v1 |
| Account deletion (store requirement) | Called out in plan §5 | **None** | Must exist in app + API before App Store submission |
| Payments model | Open decision A/B/C | **None in API** | Plan recommendation A: companion app, purchases on website; no IAP |
| Existing reusable assets | Listed (§8) | Available | Sanctum, HLS signing, enrollment checks, progress logic, test data model, notifications model, reset flow, brand tokens |

**Conclusion:** mobile readiness is **planning-stage (0% implementation)**. Every server capability the plan needs exists somewhere in the web stack, but none is exposed as JSON and none is shaped as a versioned API contract. The fastest honest path is P0-1 → P0-2 (API) in parallel with the Flutter shell; the API can reuse services without touching the website’s runtime behavior if extraction is done carefully.

---

## 16. Client Requirements Coverage

Requirement set derived from `docs/PROJECT_COMPLETION_REPORT.md` (client-facing requirements → features mapping), `PROJECT_ROADMAP.md` and project history. Only requirements documented there are counted; nothing new is invented.

| # | Client requirement (as documented) | Status | Coverage notes |
|---|---|---|---|
| R1 | Public website with admin-editable content (home, about, FAQ, contact, policies, blog) | IMPLEMENTED | CMS covers home/about/FAQ/contact/footer/branding; Privacy/Terms remain static Blade |
| R2 | Student registration/login incl. Google Sign-In | IMPLEMENTED | Google production publish pending (ops) |
| R3 | Password recovery via email verification code | IMPLEMENTED (code) / pending inbox verification | Google-only accounts guided; delivery retest pending |
| R4 | Course catalog, details, pricing, curriculum | IMPLEMENTED | 3-tier builder; catalog search absent |
| R5 | Video lectures with secure streaming (HLS) & resume/progress | IMPLEMENTED | Signed HLS + fallback original; workerless FPM runtime unverified in audit |
| R6 | Course enrollment access control (free/paid/manual/revoke) | IMPLEMENTED | Access cache 5 min; expiry not implemented |
| R7 | Online payments via Safepay supporting card + EasyPaisa/JazzCash | PARTIAL | Gateway/webhook/order flow implemented & sandbox-verified; wallet methods blocked on Safepay enablement |
| R8 | Practice tests (MDCAT/NUMS/Army-AMC) with MCQ bank, timer, results, explanations | IMPLEMENTED | Server-side time integrity absent |
| R9 | Subject-wise performance analytics & study plan | IMPLEMENTED | Derived from attempts |
| R10 | E-Library with categories and login-gated downloads | IMPLEMENTED | Direct URL bypass and no search (defects/gaps) |
| R11 | Blog publishing and public blog pages | IMPLEMENTED (public) / admin create+delete only | No edit UI in admin |
| R12 | Student dashboard with continue-learning, stats, announcements | PARTIAL | Core stats/courses/tests real; announcements hardcoded |
| R13 | In-app notifications | IMPLEMENTED | No announcement sender |
| R14 | Admin Studio: courses, lectures, tests, library, blogs, students, enrollments, reviews, CMS, settings | IMPLEMENTED (with partial pages H11/H12/H15) | Orders management partial |
| R15 | Staff accounts, roles and granular permissions | IMPLEMENTED | `config/staff.php` roles/permissions |
| R16 | Responsive mobile-friendly public + portal + admin UI | IMPLEMENTED | Prior responsive QA 320–1440 clean; regression checks recommended after future edits |
| R17 | Branded password-reset email + Brevo SMTP | IMPLEMENTED | DNS auth verified; inbox retest pending |
| R18 | Mobile app (Android/iOS) as a native Flutter client | NOT STARTED | Planning only; all `/api/v1` work pending |
| R19 | Operational go-live readiness (live Safepay keys, webhook registration, Google OAuth publish, secret rotation, admin password, mailbox) | PENDING (ops) | Documented checklist; no code blocker except wallet capability |
| R20 | Review moderation before publication | PARTIAL | Moderation UI exists; submissions auto-approve (DEF-5) |

**Coverage result:** of 20 documented requirements/initiatives, 13 are implemented, 4 are partial/dependent on external enablement, 1 is operationally pending, and 2 (mobile app; wallet verification) remain incomplete. The web LMS is delivery-complete in code; the follow-through items are receipts/orders, announcements, moderation enforcement, SEO integrity, and the mobile API.

---

## 17. Evidence and Source File References

### 17.1 Repositories docs consulted
`docs/PROJECT_INDEX.md` (architecture graph, route/service/data/test maps, findings), `docs/PROJECT_COMPLETION_REPORT.md` (client requirements ↔ features, timeline, open items), `docs/mobile-app-plan.md` (full 216 lines), `PROJECT_HISTORY.md` (commit timeline), `PROJECT_ROADMAP.md` (phases + go-live checklist), `PROJECT_WORK_HISTORY.md` (implementation log), plus project memory notes (treated as leads only; every material claim re-checked against source except runtime-only historical facts, which are labelled).

### 17.2 Routes
- `routes/web.php` (245 lines, fully read): public, checkout/webhook, auth/recovery, `student.*` prefix, signed `/media/lectures/*`, `/dashboard`, `/profile`, notifications, `admin.*` prefix with `admin.auth` + `admin.permission:*`.
- `routes/api.php`: only `GET /api/user` (`auth:sanctum`).

### 17.3 Backend source inspected
- **Controllers:** `app/Http/Controllers/Auth/{StudentAuthController,PasswordResetController}.php`; `app/Http/Controllers/Student/StudentDashboardController.php`; `app/Http/Controllers/{RouteController,CheckoutController,SafepayWebhookController,LectureStreamController,CourseReviewController,NotificationController}.php`; `app/Http/Controllers/Backend/{AdminController,AdminEnrollmentController,AdminLectureController,AdminReviewController,AdminStaffController,CmsController}.php`.
- **Models:** all 17 in `app/Models/` (key reads: `Course`, `Notification`, `LectureVideo`, `LectureProgress`, `Order`, `Enrollment`, `TestAttempt`, `User` + Concerns cache trait).
- **Services:** `app/Services/{EnrollmentService,LectureStreamService,PaymentService,SafepayService,StudentMetricsService,SiteContentService,VideoProcessingService,ImageOptimizerService}.php`.
- **Middleware:** `app/Http/Middleware/{AdminAuthMiddleware,AdminPermissionMiddleware}.php`, `VerifyCsrfToken.php`.
- **Commands/Jobs/Mail:** `app/Console/Commands/{ProcessLectureCommand,CleanupOrphanMediaCommand}.php`, `app/Console/Kernel.php`, `app/Jobs/ProcessLectureVideoJob.php`, `app/Mail/{ContactInquiryMail,PasswordResetCodeMail}.php`.
- **Config:** `config/{staff,tests,elibrary,video,services,cache,filesystems,mail,session}.php` etc. (18 files).
- **Migrations/Seeders/Factories:** all 25 files under `database/migrations/`, 4 seeders, `UserFactory`.
- **Tests:** `tests/Feature/{AuthGateTest,ContactFormTest,EnrollmentPaymentTest,MockTestTest,ExampleTest}.php`, `tests/Unit/ExampleTest.php` (31 methods, 95 assertions; previously run this session: all passing).

### 17.4 Test coverage map (existing evidence)

| Suite | Methods | Covers |
|---|---:|---|
| `EnrollmentPaymentTest` | 10 | Checkout/enroll/revoke/restore/access + webhook/payment behaviors |
| `AuthGateTest` | 9 | Auth guards, login/register, recovery gates |
| `ContactFormTest` | 5 | Contact validation + mail dispatch |
| `MockTestTest` | 5 | Test access, scoring, result/review data |
| Example feature/unit | 2 | Framework sanity |

**Not covered by automated tests (gaps):** password-reset end-to-end, lecture signed access and path traversal, notification ownership, course reviews, admin staff/CMS/permissions, cleanup command, checkout amount/currency validation, blog/public filters.

### 17.5 Frontend source inspected
- Public: `resources/views/frontend/index.blade.php`; `pages/{about,faq,contact,privacy-policy,terms-conditions,error,elibrary,blog,blog-details,notifications}.blade.php`; `pages/courses/{course,course-details,checkout}.blade.php`; `pages/tests/{index,take-test,test-result}.blade.php`; `pages/authentication/{login,register,forgot-password,verify-code,reset-password,profile}.blade.php`; `components/{course-card,course-promo-cards,elibrary-card,team-section}.blade.php`; `layouts/{frontend,header,auth,footer}`.
- Student: `resources/views/student/{dashboard,courses,classroom,tests,elibrary,analytics,settings}.blade.php` + layouts.
- Admin: `resources/views/backend/{auth/login,dashboard,cms/index,courses/index,courses/create,enrollments/index,lectures embedded,tests/index,tests/questions,elibrary/index,blogs/index,students/index,staff/index,reviews/index,settings/index}.blade.php` + layouts.
- JS: `public/frontend/js/{main,lecture-player,checkout-page,course-pagination,course-portal,profile-page,profile-header,preloader,app.min}.js`; `public/backend/js/admin.js`; CSS `public/frontend/css/style.css`, `public/student/css/student-portal.css`, `public/backend/css/admin.css`.
- SEO/infra files: `public/robots.txt` (empty `Disallow:` → all allowed), `.env.example`, `composer.json` (Laravel 10, Sanctum ^3.2, Socialite), `docs/mobile-app-plan.md`.

### 17.6 Counts derived from the repo
117 routes (`php artisan route:list --json`) · 16 controller files · 17 models · 8 services · 25 migrations · 62 Blade views · 6 test files.

---

## 18. Recommended Feature Development Backlog

Backlog contains **feature work only** (per audit rules). Ordinary defects and security fixes are **not** here — see Appendix A. Complexity is Low / Medium / High. Fields: Business purpose, Target user, Frontend work, Backend work, DB impact, Dependencies.

### P0 — Essential missing product functionality

| ID | Feature | Business purpose | Target user | Required frontend | Required backend | DB impact | Dependencies | Complexity |
|---|---|---|---|---|---|---|---|---|
| P0-1 | **Mobile API v1 — Foundation & Auth** (Sanctum tokens; `/api/v1/auth/login│register│google│me│logout`; 3-step forgot/verify/reset with reset token; JSON error normalization; API Resources base; device-token registration endpoint) | Unblocks the Flutter client and any third-party client; enables app distribution | Mobile students (Flutter) | None (contract doc only) | New `routes/api.php` v1 group + throttle config; API auth controllers; Google `id_token` verification; force-JSON exception handling; FormRequest validation; API Resources | New `device_tokens` table (for P0 follow-through); Sanctum token table already exists | Open decisions: package id, Google OAuth client IDs, Firebase project | High |
| P0-2 | **Mobile API v1 — Catalog, My Content, Playback & Attempts** (`/home`, `/me/dashboard`, `/courses`, `/courses/{slug}`, `/tests`, `/tests/{slug}`, `/tests/{slug}/questions`, `/elibrary`, `/elibrary/{slug}/download`, `/me/courses`, `/me/courses/{slug}`, `/me/tests`, `/me/attempts`, `/me/attempts/{id}`, `/me/profile`, `/me/password`, `/me/notifications*`, `/lectures/{id}/playback-url`, `/lectures/{id}/progress`, `POST /tests/{slug}/attempts` idempotent) | Parity of every web student capability in the native app | Mobile students | Flutter screens consume JSON; contract tests | API controllers reusing services; extract `LecturePlaybackService` and `TestScoringService` from web controllers; idempotency key on attempts | None new (uses existing tables) | P0-1 | High |
| P0-3 | **Payment receipts & student order history** (paid receipt email on webhook-confirmed order + “My Orders” in student portal with status, amount, date, invoice/receipt download; resend action) | Trust, support reduction, payment proof for students/parents | Students, Admin | Student portal orders page + status badges + download link; receipt email template | New mailable on `TRACKER_ENDED`; `/student/orders` routes; receipt data endpoint; resend endpoint (throttled) | Optional `order_ref`/receipt metadata column or computed reference | Existing `orders` model; Brevo SMTP | Medium |
| P0-4 | **Admin announcements + real dashboard announcement feed** (composer with title/message/url/type, audience: all / enrolled course / exam target; student dashboard reads live notifications; schedule or immediate) | Replace hardcoded dashboard notices; real communication channel; prerequisite for push announcements | Admin, Students | Admin announcements page (list/create/delete); dashboard announcements block bound to notifications | Announcement controller + routes + permission (`cms` or new `announcements` key); `Notification` bulk create; query integration in dashboard; unread badge | Uses `notifications`; optional `audiences` JSON or `meta` column | Existing `Notification` model + notification center | Low–Medium |
| P0-5 | **Self-serve account deletion** (request → confirm password → delete/anonymize; revoke tokens, cancel open orders, handle enrollments) | Play Store / App Store compliance and privacy expectation | Students | Settings danger-zone confirmation modal | Deletion endpoint/service; token revocation; transaction handling for orders/enrollments/anonymization; audit record | Soft-delete/anonymize flags on `users` (new columns) or hard delete with FK policy | Needed before mobile store submission | Low–Medium |
| P0-6 | **Wallet payment enablement & verification (EasyPaisa/JazzCash/Raast)** | Complete the client’s stated payment acceptance requirement | Checkout students | Checkout method copy/visibility per gateway capabilities; failure messaging | Verify/adjust `SafepayService` intent flow once capabilities enabled; add capability-driven method display; test webhook/intent in sandbox | None expected | **External:** Safepay merchant enablement + live/production keys; go-live ops | Low (code) + external |

### P1 — Important product features

| ID | Feature | Business purpose | Target user | Required frontend | Required backend | DB impact | Dependencies | Complexity |
|---|---|---|---|---|---|---|---|---|
| P1-1 | Enrollment expiry enforcement (per enrollment expiry date; access checks + expiry notifications + admin date control) | Time-boxed batches, fair access control | Admin, Students | Admin expiry date field/actions; student expiry display | Expiry rule in `EnrollmentService`/access cache; scheduled command + notification | Use `enrollments` expiry column (verify/add migration if absent) | Scheduled tasks (P1-10) | Medium |
| P1-2 | Site-wide search (courses, tests, e-library; public + portal) | Discoverability and reduced bounce | Guests, Students | Search inputs on catalogs/portal; result sections | Search queries + pagination endpoints (or query params on existing routes) | Indexes if needed (course title/slug, resource title) | — | Medium |
| P1-3 | Course completion & certificates (rule: all required lectures completed; certificate PDF with student name/course/date/verifiable reference) | Motivation and credential value; shareable proof | Students | Course completion state + certificate download button | Completion service; certificate generator (dompdf/Blade); verification route; notification | New `certificates` table (user, course, number, issued_at) | Lecture completion exists; PDF library choice | High |
| P1-4 | Admin student management actions (detail view, edit basics, deactivate/reactivate with login enforcement, password reset trigger) | Support operations and abuse control | Admin | Student detail page, edit modal, deactivate toggle, reset-password action | Controller actions + `is_active` enforcement on student login/portal; session invalidation | Uses `users` fields | B11 enforcement | Medium |
| P1-5 | Dedicated admin orders management (list/search/filter by state/date/course/student, order detail, gateway payload view, resend receipt, mark failed/cancelled where appropriate) | Financial operations and reconciliation | Admin | Orders page with filters + detail drawer/modal | `AdminOrderController` + routes + permission (`enrollments` or new `orders`) | None new | P0-3 receipts | Medium |
| P1-6 | Admin audit log (who changed what: courses, tests, enrollments, staff, CMS, settings, orders) | Accountability and incident forensics | Admin/Super-admin | Audit log viewer with filters | Observer/event-based logger; permission `staff`/`settings`; retention | New `admin_audit_logs` table | — | Medium |
| P1-7 | Admin 2FA (TOTP or email-code second factor on admin login) | Protect high-privilege studio | Admin | 2FA setup + challenge screen in admin login | TOTP secret/recovery codes; middleware step; reset by super-admin | New columns on `users` or `admin_two_factors` table | Email infra or authenticator app | Medium |
| P1-8 | Blog editing + metadata (update route, author/tags pickers, draft/published state, cover image replace) | Content team can correct/iterate articles | Admin | Edit form (reuse builder UI), tag chips, publish toggle | `updateBlog` + state handling; validation | `blogs` fields already exist | — | Low–Medium |
| P1-9 | SEO pack (dynamic `sitemap.xml` for courses/blogs/tests; sane `robots.txt`; canonical + Open Graph/Twitter tags per page) | Organic acquisition and correct link previews | Guests/search engines | Layout meta partials per page; OG image fallback | Sitemap controller + route; meta variables | None | Existing content tables | Low |
| P1-10 | Scheduled housekeeping (register Laravel scheduler entries: orphan cleanup, enrollment expiry, stale pending orders, failed job pruning; document cron entry) | Operational hygiene and cost control | System/Admin | None | `Console\Kernel::schedule()` entries; host cron entry documentation | None | P1-1, DEF-1 fix (Appendix A) | Low |
| P1-11 | Student avatar upload (image validation/downscale; remove avatar) | Personalization, profile completeness | Students | Settings uploader with preview | Upload endpoint using `ImageOptimizerService`/storage; update `users.avatar` | Uses `users.avatar` | — | Low |
| P1-12 | Server-side exam integrity (server attempt-start record with deadline; reject late submissions; throttle submit; validate question set snapshot) | Prevent cheating/duplicate submissions and protect scoring fairness | Students (anti-abuse), Admin | Minimal (runner already sends answers; add attempt token hidden field or JSON) | Attempt start endpoint/token; deadline check on submit; throttle; server computes `time_spent_seconds` | Add `started_at`/`expires_at`/token columns on `test_attempts` (migration) | Existing scoring flow | Medium |

### P2 — Enhancements and improvements

| ID | Feature | Business purpose | Target user | Required frontend | Required backend | DB impact | Dependencies | Complexity |
|---|---|---|---|---|---|---|---|---|
| P2-1 | Coupons / discount codes (fixed/percent, per course, usage limits, expiry, checkout apply) | Promotions and sales campaigns | Admin, Students | Admin coupon CRUD; checkout coupon field + price preview | Coupon validation & application service; order stores coupon snapshot | New `coupons` + optional `coupon_id` on `orders` | Checkout flow, P0-3 for receipt accuracy | High |
| P2-2 | Lecture captions/subtitles & attachments (WebVTT tracks or downloadable notes per lecture) | Accessibility and study material richness | Students, Admin | Player caption toggle; classroom download links | Track upload/storage on private disk; signed delivery; admin upload UI | New `lecture_tracks`/attachment columns | Storage + player | High |
| P2-3 | CI pipeline & API contract tests (GitHub Actions: PHPUnit on push/PR; Pest/PHPUnit API contract suite for v1: auth, answer-stripping, scoring parity, idempotent submit, playback enrollment) | Regression safety and mobile contract enforcement | Dev/System | None | CI workflow file; expanded test suite (password reset, signed access/traversal, notification ownership, reviews, admin staff/CMS, cleanup command) | None | P0-1/P0-2 for API tests | Low–Medium |
| P2-4 | Health check & monitoring endpoint (`/health`: DB, cache, storage writable, ffmpeg availability; structured app logging) | Uptime monitoring and fast incident triage | System/Admin | None | Route + checks + auth/private toggle; log channels | None | — | Low |
| P2-5 | Push notification triggers (FCM) — new lecture in enrolled course, new test published, result available, announcement broadcast | Re-engagement and timely communication | Mobile/Web students | Flutter FCM handler + notification routing (per mobile plan §4) | Device-token register/revoke endpoints; queue-safe push dispatch on content events; admin announcement push | Uses `device_tokens` (from P0-1) | Firebase project, P0-1/P0-4 | Medium |
| P2-6 | Email verification & email change flow | Deliverability, account recovery accuracy | Students | Verify prompt + change-email form | Signed verification links, resend throttle, email change confirmation | Uses `users.email_verified_at` | Brevo SMTP | Medium |
| P2-7 | Admin analytics expansion (revenue chart, order funnel, course performance, coupon usage, retention cohorts) | Business decision support | Admin | New dashboard widgets/charts | Aggregate queries/services (cached) | None new (may add indexes) | P1-5 orders data | Medium |
| P2-8 | Refund & failed-payment retry UX (admin-initiated refund record, Safepay refund call if API supports, revoke enrollment; student retry-payment from orders page) | Complete the commerce lifecycle | Admin, Students | Refund action + status on order detail; retry pay CTA | PaymentService refund method + gateway call; order state + notification | `orders.refunded_at/refund_reason` columns | Safepay refund support confirmation, P1-5 | Medium–High |
| P2-9 | Related-course recommendations & continue-learning polish (dashboard “next lecture”, related courses by category) | Engagement and navigation | Students | Dashboard/course detail widgets | Aggregation queries from enrollments/progress | None | — | Low–Medium |

### P3 — Future expansion

| ID | Feature | Business purpose | Target user | Required frontend | Required backend | DB impact | Dependencies | Complexity |
|---|---|---|---|---|---|---|---|---|
| P3-1 | Subscription plans / bundles (multi-course packages, recurring billing) | Higher LTV, flexible pricing | Students, Admin | Pricing/plan pages, checkout plan selection | Plan/entitlement model, expiry/renewal jobs, gateway recurring support | New `plans`, `subscriptions` tables + enrollment derivation | Payments + P1-1 expiry | High |
| P3-2 | Live classes / webinars (scheduled sessions, reminders, attendance) | Premium engagement; already hinted in hardcoded dashboard card | Students, Admin | Session schedule/join UI; student calendar/reminders | Session model, notifications/push reminders, join-link issuance (third-party provider) | New `live_sessions` table | Push/notifications, external webinar tool | High |
| P3-3 | Referral program (referral code/link, reward on paid enrollment or discount) | Organic growth | Students | Referral dashboard + share links | Referral tracking + reward rules + coupon integration | New `referrals` table | P2-1 coupons | Medium |
| P3-4 | Multi-language / Urdu interface (localized UI strings, RTL support) | Local audience accessibility | Students, Guests | Translation layer + RTL CSS audit per tier | Lang files, locale middleware/session, translated email templates | Optional localized content columns | — | High |
| P3-5 | Offline video downloads in mobile app (downloadable renditions, expiry, revocation) | Students with unreliable internet | Mobile students | Flutter download manager + offline player | Rendition download tokens, storage/bandwidth limits, DRM-lite/expiring files | Download token/entitlement records | Mobile API v1, video pipeline | High |
| P3-6 | AI study assistant / smart practice (doubt answering, adaptive quizzes from question bank) | Differentiation and learning outcomes | Students | Chat/assistant UI + adaptive quiz screens | LLM integration + prompt/token guardrails + usage metering; question-bank selection logic | New attempt/analytics fields or `ai_interactions` table | External LLM API budget + moderation policy | High |
| P3-7 | Advanced proctoring / anti-cheat (webcam snapshots, tab-switch logging, randomized questions) | Exam integrity at scale | Admin, Students | Runner capture UI + warnings | Server-side event logging, anomaly flags, question shuffle | New `attempt_events` table | P1-12, privacy policy update | High |
| P3-8 | Parent / institution dashboards (progress sharing, bulk enrollments) | Institutional sales channel | Parents/Institutions, Admin | Separate dashboard + export views | Roles/relationships, bulk enrollment APIs, scoped reporting | New org/relationship tables | Roles expansion, audit | High |

---

## 19. Final Coverage Statistics

### 19.1 Status distribution

| Status | Count | Share |
|---|---:|---:|
| IMPLEMENTED | 118 | 74.2% |
| PARTIALLY IMPLEMENTED | 11 | 6.9% |
| UI ONLY | 1 | 0.6% |
| NOT IMPLEMENTED | 21 | 13.2% |
| PLANNED | 8 | 5.0% |
| BACKEND ONLY | 0 | 0.0% |
| INACCESSIBLE | 0 | 0.0% |
| UNVERIFIED (as primary status) | 0 | 0.0% |
| **Total inventoried features** | **159** | **100%** |

### 19.2 Coverage by module

| Module | Features | IMPLEMENTED | PARTIAL | UI ONLY | NOT IMPLEMENTED | PLANNED |
|---|---:|---:|---:|---:|---:|---:|
| A Public Website | 20 | 18 | 1 | 0 | 1 | 0 |
| B Auth & Accounts | 13 | 10 | 1 | 0 | 2 | 0 |
| C Student Study Hub | 19 | 16 | 1 | 1 | 1 | 0 |
| D Course & Curriculum | 15 | 13 | 1 | 0 | 1 | 0 |
| E Practice Test Engine | 15 | 14 | 0 | 0 | 1 | 0 |
| F E-Library | 8 | 6 | 1 | 0 | 1 | 0 |
| G Commerce & Payments | 18 | 11 | 2 | 0 | 5 | 0 |
| H Admin Studio | 20 | 14 | 3 | 0 | 3 | 0 |
| I Backend & Infrastructure | 21 | 15 | 1 | 0 | 5 | 0 |
| J Mobile Preparation | 10 | 1 | 0 | 0 | 1 | 8 |
| **Total** | **159** | **118** | **11** | **1** | **21** | **8** |

### 19.3 Evidence coverage

| Artifact | Inspected | Count |
|---|---|---|
| Web routes | Yes — all | 117 |
| API routes | Yes — all | 1 |
| Controller files | Yes — all | 16 |
| Eloquent models | Yes — all | 17 |
| Services | Yes — all | 8 |
| Middleware (custom) | Yes — all | 2 |
| Migrations | Yes — all | 25 |
| Config files | Key domain configs + listing of all | 18 |
| Artisan commands / jobs / mailables | Yes — all | 2 / 1 / 2 |
| Seeders | Yes — all | 4 |
| Blade views | Inventory + targeted reads | 62 |
| Frontend/backend JS | Targeted reads of interactive flows | 13 project files |
| Test files | Yes — all (31 methods / 95 assertions, previously run: 31 passed) | 6 |
| Project docs | `PROJECT_INDEX`, `PROJECT_COMPLETION_REPORT`, `mobile-app-plan`, `PROJECT_HISTORY`, `PROJECT_ROADMAP`, `PROJECT_WORK_HISTORY` | 6 |
| Live runtime actions (payments/email/FFmpeg/browser) | **None performed (read-only audit)** | 0 |

### 19.4 Audit compliance statement

- **Application source code:** not modified. Only permitted new file created: `docs/FEATURE_INVENTORY_AUDIT.md`.
- **Database:** no migrations created/run, no data changed.
- **Dependencies & config:** no package installs/upgrades; `.env` and config untouched.
- **External side effects:** no payments, emails, uploads, deletions, destructive Artisan commands, commits, pushes, or deployments were performed.
- **Unverified items** are explicitly listed in §12→“Documented as completed but not independently confirmable” and §9; nothing untested was classified as verified.

---

## Appendix A — Defect & Security Findings Register (separate from feature backlog)

> Per audit rules, these are defect/security items, **not** feature-backlog items. They were identified during source inspection and are recorded here for a separate remediation phase; this audit did not fix them. Referenced by ID elsewhere in this report.

| ID | Severity | Finding | Evidence | Impact | Suggested remediation (for later phase) |
|---|---|---|---|---|---|
| DEF-1 | **Critical (data loss)** | Orphan-media cleanup plucks `file_path`, but the lecture column is `original_path`; with `--delete` every original lecture upload would be treated as unreferenced and deleted | `app/Console/Commands/CleanupOrphanMediaCommand.php` (`$dbLectures->pluck('file_path')...`) vs `lecture_videos.original_path` | Irreversible loss of all original lecture videos on `--delete` | Correct the column name, add a guarded test with fixture rows, re-verify dry-run output before ever using `--delete` |
| DEF-2 | High | Open redirect: `redirect` / `auth_redirect` request values accepted via `FILTER_VALIDATE_URL`, which permits external hosts | `StudentAuthController` (login/register redirect handling), auth views | Phishing redirect after login | Restrict to same-host relative paths (`url()->previous()` host check or allowlist) |
| DEF-3 | High | Public uploads leak: e-library PDFs (`public/uploads/elibrary/`) and course handouts (`public/uploads/courses/handouts/`) are directly reachable by URL, bypassing login and enrollment gates | `Frontend_DownloadResource`, `AdminController@uploadCourseResource`, directory layout | Unauthenticated content distribution | Move to private disk + signed/streamed delivery (reuse lecture pattern) |
| DEF-4 | High | Payment reconciliation skips amount validation when tracker amount is null and never checks currency | `PaymentService@applyTracker` | Underpayment/currency mismatch could enroll wrongly | Require non-null tracker amount equal to order amount (minor units) and matching currency; fail closed |
| DEF-5 | Medium | Reviews are auto-approved on submission, including guest reviews; moderation page bypassed | `CourseReviewController@store` (`'status' => 'approved'`) | Spam/fake ratings, rating manipulation | Default `pending`, require login or captcha for guests, notify admin |
| DEF-6 | Medium | Password change in settings does not require the current password | `StudentDashboardController@updateSettings` | Session-hijack account takeover of password | Require `current_password` check |
| DEF-7 | Medium | Provider/checkout exception messages may surface raw gateway text to users | `CheckoutController`, `StudentAuthController@handleGoogleCallback` | Info disclosure / confusing UX | Map to safe user-facing messages and log details internally |
| DEF-8 | Medium | Legacy `/profile` page has no auth guard and duplicates `/student/settings` | `routes/web.php` (`RouteController@Frontend_Profile`) | Unnecessary exposure; inconsistent state updates | Redirect authenticated users to settings; gate or retire |
| DEF-9 | Low | Course/blog unknown slugs silently render the first record | `RouteController@Frontend_CourseDetails`, `Frontend_BlogDetails` | Wrong-content SEO/UX | Return 404 for unknown slugs |
| DEF-10 | Low | No throttle on test submit and lecture progress POSTs | `routes/web.php` (`test.submit`, `student.lectures.progress`) | Spam/abuse/large writes | Add per-user throttles |
| DEF-11 | Low | `robots.txt` allows all crawling; no sitemap; missing `.env.example` SAFEPAY/WHATSAPP/LECTURE/FFMPEG keys; empty scheduler | `public/robots.txt`, `routes/*`, `.env.example`, `app/Console/Kernel.php` | SEO hygiene; onboarding friction; no housekeeping | Covered by P1-9/P1-10/I21; robots policy decision required |
| DEF-12 | Low | Dashboard exam date and announcement cards are hardcoded configuration | `StudentDashboardController@dashboard` (`Carbon::create(2026, 8, 25)`, announcements array) | Date passes and stale announcements | Config/DB-driven values (P0-4) |

---

## Appendix B — Unverified Workflows & Open Operational Items

| Item | Why unverified | How to verify next (when authorized) |
|---|---|---|
| Contact form reaching a monitored inbox | Brevo accepts the mail; domain MX/mailbox pending | Create mailbox / MX, submit form on dev, confirm inbox receipt |
| Password reset email final inbox delivery | Brevo domain auth verified per docs; resend/inbox retest pending | Trigger reset on dev with real mailbox, confirm code mail arrives & flow completes |
| Production Safepay payment | Sandbox card flow verified earlier per docs; live keys not enabled | Complete go-live checklist; perform low-value live test under owner approval |
| Wallet methods (EasyPaisa/JazzCash/Raast) | Safepay sandbox account exposes cards only (`RAAST=false`) | Request capability enablement from Safepay; re-run checkout matrix |
| Workerless lecture processing on HTTP upload | Project docs note only CLI/tinker exercised after the workerless change; this audit ran no uploads | Upload a short test lecture through admin on dev and confirm detached processing + playback |
| Google OAuth production sign-in | App in testing mode (dev) | Publish OAuth consent screen; test with a non-test Google account |
| Student handout visibility in classroom | Upload endpoint verified in code; student runtime rendering not verified | Upload a handout on dev and inspect classroom per curriculum shape |
| Full browser regression after recent perf commits (`2ec3779` etc.) | No browser/runtime checks in this read-only audit | Run responsive QA harness/screenshots on dev after deploy |

*End of report.*
