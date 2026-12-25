# DoctorsInnElite — Project Index & Architecture Graph

> **Purpose:** single entry point for every future session. Read this first instead of re-exploring the repo.
> **Snapshot date:** 2026-12-24 · **HEAD at review:** `216fdbf` (branch `main`)
> **Companion docs:** [PROJECT_ROADMAP.md](../PROJECT_ROADMAP.md) (phases + go-live checklist) · [PROJECT_WORK_HISTORY.md](../PROJECT_WORK_HISTORY.md) (chronological history) · [docs/mobile-app-plan.md](mobile-app-plan.md) (Flutter API + screens plan)

---

## 1. Project at a glance

| Item | Value |
|---|---|
| Product | DoctorsInnElite — MDCAT / NUMS / Army-AMC prep LMS (Pakistan) |
| Stack | Laravel 10 (PHP 8.1+), Blade, MySQL, Sanctum 3.2 (`HasApiTokens` on User), Socialite (Google), Laravel UI-less custom auth |
| Front-end | Blade + Bootstrap 5 + custom `public/frontend/css/style.css` (CSS variables), Font Awesome 6, native JS modules in `public/frontend/js/` (no Vite build in production pages) |
| Admin | "Admin Studio" at `/admin/*` — session key `admin_user` (separate from student `Auth`), role/permission gates |
| Media | Private `lectures` disk (`storage/app/lectures`), FFmpeg HLS pipeline, signed URL streaming through PHP |
| Payments | Safepay hosted checkout (card live in sandbox; Raast/EasyPaisa/JazzCash pending enablement) |
| Mail | Brevo SMTP (password reset 6-digit code, contact form) |
| Tests | PHPUnit + sqlite `:memory:` — **31 tests / 95 assertions, all passing** (2026-12-24) |
| Platform rule | Online-only — no physical address/map/"Visit us" blocks |
| Deploy | dev subdomain `dev.doctorsinnelite.com` IS the production target. Only after explicit user "deploy karo": commit → `git push origin main` → on server `git pull origin main && php artisan migrate --force && php artisan view:clear && php artisan route:clear && php artisan config:clear` → verify live. Never echo credentials. |

### Directory map

```
app/
  Console/Commands/      CleanupOrphanMediaCommand, ProcessLectureCommand
  Http/Controllers/      RouteController (public+student pages), CheckoutController, CourseReviewController,
                         LectureStreamController, NotificationController, SafepayWebhookController
    Auth/                StudentAuthController, PasswordResetController
    Backend/             AdminController, CmsController, AdminLectureController, AdminEnrollmentController,
                         AdminStaffController, AdminReviewController
    Student/             StudentDashboardController
  Http/Middleware/       AdminAuthMiddleware, AdminPermissionMiddleware (+ Laravel defaults)
  Jobs/                  ProcessLectureVideoJob
  Mail/                  ContactInquiryMail, PasswordResetCodeMail
  Models/                16 Eloquent models (see §5)
  Services/              EnrollmentService, PaymentService, SafepayService, SiteContentService,
                         StudentMetricsService, LectureStreamService, VideoProcessingService, ImageOptimizerService
config/                  staff.php (roles/permissions), video.php (FFmpeg/HLS ladder), tests.php, elibrary.php, services.php
database/migrations/     26 migrations (see §5)
public/frontend/js/      main.js (mock test runner), lecture-player.js, checkout-page.js, profile-*.js, course-*.js, preloader.js
resources/views/         frontend/ (public + auth + student pages), student/ (LMS portal, Bootstrap), backend/ (admin studio)
routes/web.php           117 routes (see §3) · routes/api.php ONLY `GET /api/user` stub
tests/Feature/           AuthGateTest, ContactFormTest, EnrollmentPaymentTest, MockTestTest, ExampleTest
docs/                    PROJECT_INDEX.md (this file), mobile-app-plan.md
```

---

## 2. Architecture graph

```mermaid
flowchart LR
  subgraph Client["Browser (Blade + vanilla JS)"]
    PUB["Public pages<br/>/ /about /faq /blog /course /tests /e-library /contact"]
    AUTH["Auth pages<br/>/login /register /forgot-password /verify-code /reset-password /auth/google"]
    LMS["Student LMS<br/>/student/* (Auth session)"]
    ADM["Admin Studio<br/>/admin/* (admin_user session)"]
  end

  subgraph HTTP["routes/web.php"]
    RC["RouteController"]
    SAC["Auth\\StudentAuthController"]
    PRC["Auth\\PasswordResetController"]
    SDC["Student\\StudentDashboardController"]
    CSC["CheckoutController + SafepayWebhookController"]
    LSC["LectureStreamController"]
    NCC["NotificationController"]
    CRC["CourseReviewController"]
    BAC["Backend\\AdminController + CmsController"]
    BAL["Backend\\AdminLectureController"]
    BAE["Backend\\AdminEnrollmentController + AdminStaffController + AdminReviewController"]
  end

  subgraph SVC["app/Services"]
    SCS["SiteContentService<br/>(cache-first CMS/content)"]
    ENS["EnrollmentService"]
    PAY["PaymentService"]
    SFP["SafepayService"]
    LSS["LectureStreamService"]
    VPS["VideoProcessingService"]
    SMS["StudentMetricsService"]
    IOS["ImageOptimizerService"]
  end

  subgraph Data["Storage"]
    MY[("MySQL<br/>courses, mock_tests, mock_test_questions,<br/>test_attempts, lecture_videos, lecture_progress,<br/>orders, enrollments, notifications, users,<br/>site_contents, blogs, faqs, instructors, testimonials,<br/>elibrary_resources, course_reviews")]
    DISK[("storage/app/lectures<br/>originals/ + hls/{id}/")]
    PUBUP[("public/uploads<br/>cms, courses, elibrary, blogs")]
  end

  subgraph Ext["External"]
    SAFE["Safepay API<br/>tracker + reporter + webhook"]
    GOOG["Google OAuth (Socialite)"]
    BREVO["Brevo SMTP"]
  end

  PUB --> RC
  PUB --> CRC
  AUTH --> SAC --> GOOG
  AUTH --> PRC --> BREVO
  LMS --> SDC --> SMS
  LMS --> LSC --> LSS
  LMS --> SDC --> SCS
  RC --> SCS --> MY
  RC -->|submit/result| MY
  RC -->|download| PUBUP
  CSC --> PAY --> SFP --> SAFE
  CSC --> ENS --> MY
  SAFE -->|webhook| CSC
  ADM --> BAC --> MY
  ADM --> BAC --> IOS --> PUBUP
  ADM --> BAL --> DISK
  BAL -->|detached CLI| VPS --> DISK
  ADM --> BAE --> ENS
  LSS --> MY
  LSC --> DISK
  RC --> BREVO
```

### Key flows

```mermaid
sequenceDiagram
  participant S as Student
  participant C as CheckoutController
  participant P as PaymentService
  participant SF as Safepay
  participant W as Webhook
  S->>C: POST /checkout/{slug}
  C->>P: startCheckout()
  P->>SF: createTracker + passport
  P-->>S: redirect hosted checkout
  S->>C: GET /checkout/return/{reference}
  C->>P: refresh(order) -> fetchTracker
  alt TRACKER_ENDED + amount matches
    P->>P: order=paid
    P->>P: EnrollmentService::enroll() + Notification
  end
  SF->>W: POST /webhooks/safepay (HMAC SHA512)
  W->>P: refresh(order) (verify by reporter API)
```

```mermaid
sequenceDiagram
  participant S as Student player
  participant L as LectureStreamController
  participant V as LectureStreamService
  S->>L: POST /student/lectures/{id}/playback-url
  L->>V: canView (active enrollment / admin) -> signed URL (TTL 180 min)
  S->>L: GET /media/lectures/{id}/master.m3u8?signed
  L->>V: rewritePlaylist -> each .ts URI re-signed
  S->>L: GET /media/lectures/{id}/360p/seg.ts?signed
  S->>L: POST /student/lectures/{id}/progress
  Note: completed when >=90% or within 2s of end
```

---

## 3. Route map (117 routes, `routes/web.php`)

### Public pages & content

| Method | URI | Controller@method | Notes |
|---|---|---|---|
| GET | `/` | RouteController@Frontend_Home | cached home payload (SiteContentService) |
| GET | `/about` `/faq` `/contact` `/privacy-policy` `/terms-conditions` `/error` | RouteController@Frontend_* | static/CMS |
| POST | `/contact` | RouteController@Frontend_ContactSubmit | throttle 5/min, honeypot `website`, mails `contact_email_1` |
| GET | `/e-library` | RouteController@Frontend_ELibrary | categories: mdcat, nums, army, past-papers, notes |
| GET | `/e-library/download/{slug}` | RouteController@Frontend_DownloadResource | **login required only** (not enrollment), increments downloads |
| GET | `/tests` | RouteController@Frontend_Tests | hides tests with 0 questions |
| GET | `/test/{slug}` | RouteController@Frontend_TakeTest | login required |
| POST | `/test/{slug}/submit` | RouteController@Frontend_SubmitTest | scoring, TestAttempt, Notification; **no throttle** |
| GET | `/test/result/{attempt}` | RouteController@Frontend_TestResult | owner check (403) |
| GET | `/blog` `/blog/{slug}` | RouteController@Frontend_Blog(Details) | category/tag/search filters; legacy `/blog-details/{slug?}` 301 |
| GET | `/course` `/courses/{slug}` | RouteController@Frontend_Course(Details) | legacy `/course-details/{slug?}` 301 |
| POST | `/courses/{slug}/reviews` | CourseReviewController@store | throttle 6/min; **guest reviews auto-approved** |
| GET | `/my-courses/{slug?}` `/cart` | RouteController | redirects to classroom / course list |
| GET/POST | `/profile` | RouteController@Frontend_Profile | **legacy, no auth guard** (real profile = `/student/settings`) |
| GET | `/notifications` (+ read-all, read, delete) | NotificationController | auth checked in controller, owner-checked |

### Auth & account

| Method | URI | Controller@method | Notes |
|---|---|---|---|
| GET/POST | `/login` `/register` | StudentAuthController | throttle 5/min POST; `redirect` param accepted |
| GET/POST | `/logout` | StudentAuthController@logout | session invalidate |
| GET | `/auth/google` `/auth/google/callback` | StudentAuthController | Socialite; creates google-only user (password NULL) |
| GET/POST | `/forgot-password` | PasswordResetController@sendCode | throttle 5/min; 6-digit code hashed in `password_reset_tokens`, TTL 15 min; dev mailer shows code on screen |
| GET/POST | `/verify-code` → `/reset-password` | PasswordResetController | session-gated (`password_reset_email`, `password_reset_verified`) |

### Student LMS (`/student/*` — session `Auth`; guest redirected by controller)

| Method | URI | Controller@method |
|---|---|---|
| GET | `/student/dashboard` | StudentDashboardController@dashboard (greeting, continue learning, metrics) |
| GET | `/student/courses` | courses (enrolled) |
| GET | `/student/classroom/{slug?}` | classroom (curriculum + linked lectures + progress) |
| GET | `/student/tests` | tests (available + history) |
| GET | `/student/elibrary` | elibrary |
| GET | `/student/analytics` | analytics (StudentMetricsService) |
| GET/POST | `/student/settings` | settings / updateSettings (name, phone, target_exam, **password w/o current**) |
| POST | `/student/lectures/{video}/playback-url` | LectureStreamController@playbackUrl |
| POST | `/student/lectures/{video}/progress` | LectureStreamController@saveProgress |
| GET | `/media/lectures/{video}/source` | LectureStreamController@streamOriginal (`signed`, throttle 1200/min) |
| GET | `/media/lectures/{video}/{file}` | LectureStreamController@stream (`signed`, HLS playlist rewrite + segments) |

### Checkout & payments

| Method | URI | Controller@method | Middleware |
|---|---|---|---|
| GET | `/checkout?course=` | CheckoutController@show | — |
| POST | `/checkout/{slug}` | CheckoutController@pay | auth, throttle 10/min |
| POST | `/courses/{slug}/enroll` | CheckoutController@enrollFree | auth, throttle 10/min (free only) |
| GET | `/checkout/return/{reference}` | CheckoutController@callback | auth |
| GET | `/checkout/cancel/{reference}` | CheckoutController@cancel | auth |
| POST | `/checkout/status/{reference}` | CheckoutController@status | auth, throttle 12/min |
| POST | `/webhooks/safepay` | SafepayWebhookController@handle | CSRF excluded; HMAC SHA512 verified |

### Admin Studio (`/admin/*`)

- Guest: `GET/POST /admin/login` (throttle 5/min), `/admin/logout`.
- Protected by `admin.auth` (`AdminAuthMiddleware` re-checks DB user: active + role in `config/staff.roles`), then `admin.permission:<perm>`:

| Permission | Routes | Controller |
|---|---|---|
| `cms` | `/admin/cms`, `section`, `instructors`, `testimonials`, `faqs` | CmsController |
| `courses` | `/admin/courses` CRUD + `upload-resource` (handouts), `/admin/lectures` store/status/preview-url/retry/destroy, `/admin/reviews` index/toggle/delete | AdminController, AdminLectureController, AdminReviewController, LectureStreamController@adminPlaybackUrl |
| `tests` | `/admin/tests` CRUD + `/{slug}/questions` MCQ CRUD | AdminController |
| `library` | `/admin/elibrary` list/store/delete | AdminController |
| `blogs` | `/admin/blogs` list/store/delete | AdminController |
| `students` | `/admin/students` (search, attempt stats) | AdminController |
| `enrollments` | `/admin/enrollments` list/manual enroll/revoke/restore | AdminEnrollmentController |
| `staff` | `/admin/staff-access` CRUD (roles: instructor/staff/admin; defaults in `config/staff.php`) | AdminStaffController |
| `settings` | `/admin/settings` save (site_name, phones, whatsapp, email, contact_address) | AdminController |

Role defaults: `admin`=all (bypass), `instructor`=[courses, tests, enrollments], `staff`=[students, enrollments, library].

### API (`routes/api.php`)

Only `GET /api/user` (Sanctum). **The mobile-app API (`/api/v1/*`) is not built yet** — see `docs/mobile-app-plan.md`.

---

## 4. Services & responsibilities

| Service | Responsibility |
|---|---|
| `SiteContentService` | Cache-first reads (`courses`, `blogs`, `tests`, `elibrary_resources`, `faqs`, home payload, settings); `flushCache()` on writes; TTL `CMS_CACHE_TTL` (default 3600, min 60); `uploadImage()` → ImageOptimizerService |
| `EnrollmentService` | `enroll()` (firstOrNew, reactivate, Notification, forget `lecture-access:{uid}:{cid}` cache), `revoke()`, `userCanAccess()` |
| `PaymentService` | `startCheckout()` (Order + Savpay tracker/passport + URL), `refresh()` (fetchTracker → applyTracker), `applyTracker()` (paid/amount check/cancel/expire + enroll), `findOpenOrder()` |
| `SafepayService` | API wrapper (sandbox/prod), `createTracker`, `createPassport`, `checkoutUrl`, `fetchTracker`, `verifyWebhook()` (HMAC SHA512, fails closed if secret empty) |
| `LectureStreamService` | `playbackUrl()` signed route (TTL 180 min), `canView()`, `resolveFile()` traversal-safe, `rewritePlaylist()` re-signs every child URI |
| `VideoProcessingService` | FFmpeg probe + Mbps ladder (240/360/480/720/1080 ≤ source height, `config/video.php`), master playlist, progress callbacks |
| `StudentMetricsService` | `stats()`, `subjectReadiness()`, `recentAttempts()`, `actionPlan()`, `studyStreak()`, `unreadNotifications()` |
| `ImageOptimizerService` | Resize + WebP conversion for CMS images into `public/uploads/{subfolder}` |

**Lecture pipeline:** upload (admin) → `LectureVideo` row (`status=queued`) → `AdminLectureController::dispatchProcessing()` spawns detached `php artisan lectures:process {id}` (fallback: `ProcessLectureVideoJob`) → HLS dir `storage/app/lectures/hls/{id}/` → `status=ready`. If FFmpeg absent → `status=ready`, plays original via signed `streamOriginal`. UI polls `GET /admin/lectures/{id}/status`.
**Console:** `lectures:process {id}`, `lectures:cleanup-orphans [--delete] [--prune-unlinked-db] [--prune-stale-orders]`. **`Console/Kernel::schedule()` is empty — cleanup is never scheduled automatically.**

---

## 5. Data model (26 migrations)

| Table | Purpose / key columns |
|---|---|
| `users` | role (student/instructor/staff/admin), google_id, avatar, phone, target_exam, permissions (json), is_active, password nullable (Google-only) |
| `site_contents` | CMS key/value map (section, key, label, type, value, sort_order) |
| `courses` | slug, category/category_name, price ("Rs. 5,000"), rating/rating_count, lessons, duration, instructor, image/detail_image, curriculum (json 3-tier Module→Chapter→Topic), overview, is_featured, is_active, sort_order |
| `blogs` | slug, title, category, content (json paragraphs), author (json), tags (json), read_time, date_*, is_published |
| `instructors`, `testimonials`, `faqs` | CMS listings (is_active, sort_order) |
| `mock_tests` | slug, category, duration_minutes, passing_percentage, marks_per_question, is_active |
| `mock_test_questions` | mock_test_id, subject, question, options (json), correct_option, explanation, is_active, sort_order |
| `test_attempts` | user_id, mock_test_id, test_slug/title, counts, score, total_marks, percentage, passed, time_spent_seconds, breakdown (json), subject_stats (json) |
| `elibrary_resources` | slug, category/exam_category, subject, pages, size, downloads, file_name, file_path (`uploads/elibrary/...`), is_active |
| `lecture_videos` | course_id, topic_id, title, original_path, size_bytes, status (queued/processing/ready/failed), progress, duration_seconds, qualities (json), hls_path, master_playlist |
| `lecture_progress` | user_id, lecture_video_id, course_id, position_seconds, duration_seconds, percent, completed, completed_at, last_watched_at |
| `orders` | user_id, course_id, reference (ORD-XXXX), amount (paisa), currency, status (pending/paid/failed/cancelled), gateway_tracker, gateway_state, payer_*, paid_at, failure_reason |
| `enrollments` | user_id, course_id, status (active/revoked), source (free/safepay/manual), order_id, enrolled_at, expires_at (unused), notes |
| `notifications` | user_id, type (announcement/system/course/result), title, message, url, read_at |
| `course_reviews` | course_id, user_id nullable, name, email, rating 1–5, comment, status (approved/rejected) |
| `password_reset_tokens`, `personal_access_tokens`, `jobs`, `failed_jobs` | framework |

---

## 6. Auth, security & config map

- **Student auth:** Laravel session guard + mirrored `session('user')` display cache. Login/register/verify/reset throttled. Google OAuth via Socialite (`config/services.php → google`).
- **Admin auth:** separate `session('admin_user')`; `AdminAuthMiddleware` re-validates DB user each request (is_active + valid role key); `AdminPermissionMiddleware` reads permissions from session snapshot.
- **Lecture protection:** enrollment check cached 5 min per `lecture-access:{uid}:{cid}`; every playlist/segment individually signed; traversal rejected in `resolveFile()`.
- **Webhook:** CSRF-exempt; HMAC SHA512 with `SAFEPAY_WEBHOOK_SECRET`; never trusts payload state — re-fetches tracker from reporter API.
- **Env var names (values live ONLY in server `.env`, never here):** `APP_*`, `DB_*`, `MAIL_*` (Brevo), `GOOGLE_CLIENT_ID/SECRET/REDIRECT_URI`, `SAFEPAY_ENVIRONMENT/PUBLIC_KEY/SECRET_KEY/WEBHOOK_SECRET/INTENT`, `LECTURE_DISK`, `FFMPEG_BINARY/FFPROBE_BINARY`, `HLS_SEGMENT_SECONDS`, `FFMPEG_THREADS/PRESET`, `LECTURE_COMPLETION_THRESHOLD/PLAYBACK_TTL_MINUTES/PROCESS_TIMEOUT`, `CMS_CACHE_TTL`, `WHATSAPP_NUMBER/MESSAGE`.
- **Config files with app logic:** `config/staff.php` (roles/permissions/defaults), `config/video.php` (renditions ladder), `config/tests.php` (categories), `config/elibrary.php` (categories).

---

## 7. Test map (run: `php artisan test`)

| File | Covers |
|---|---|
| `tests/Feature/AuthGateTest.php` | guest/student blocked from admin & classroom, admin login + throttle, disabled staff revoked |
| `tests/Feature/ContactFormTest.php` | contact page renders, sends mail, validation, subject whitelist, honeypot |
| `tests/Feature/EnrollmentPaymentTest.php` | price→paisa, paid tracker enrolls (idempotent), amount mismatch, cancel/expire, revoke/restore, free vs paid enroll, webhook bad signature |
| `tests/Feature/MockTestTest.php` | scoring + storage, inactive questions hidden, MCQ CRUD + validation, permission gate |
| `tests/Feature/ExampleTest.php` | home 200 |

**Result 2026-12-24:** `31 passed (95 assertions)`, ~28s.

**Not covered yet:** password-reset 3-step flow, Google OAuth callback/account-link, lecture signed playback + traversal + progress, NotificationController ownership, CourseReview moderation, admin CMS/staff/enrollments management, `/student/settings` update, `/api` layer, cleanup command.

---

## 8. Code review findings (2026-12-24)

| # | Severity | Location | Finding |
|---|---|---|---|
| 1 | **High (data loss)** | `app/Console/Commands/CleanupOrphanMediaCommand.php:96` | `$dbLectures->pluck('file_path')` — column is `original_path`. Pluck returns nulls → `$activeOriginalPaths` is empty → **every original video is flagged orphan and deleted on `--delete`**. Fix: `pluck('original_path')`. |
| 2 | Medium (security) | `app/Http/Controllers/Auth/StudentAuthController.php:21,62,190` | Open redirect: `redirect` query/POST param and session `auth_redirect` are passed to `redirect()` after only `FILTER_VALIDATE_URL` (external URLs allowed). Restrict to same-host paths. |
| 3 | Medium (content protection) | `public/uploads/elibrary/`, `public/uploads/courses/handouts/` | E-library PDFs and course handouts live under `public/` with no `.htaccess` deny; direct file URLs bypass the login/enrollment gate in `RouteController::Frontend_DownloadResource`. Move to private disk + gated controller (or deny in `.htaccess`). |
| 4 | Medium (payments) | `app/Services/PaymentService.php:102-114` | Amount is only checked when `$tracker['amount'] !== null`, and currency is ignored. Require `amount === order.amount` (and PKR) before marking paid. |
| 5 | Medium (spam) | `app/Http/Controllers/CourseReviewController.php:47` | Guest reviews are auto-`approved`; no one-per-user/email limit. Moderation UI exists (`AdminReviewController`) but is bypassed. |
| 6 | Low-Med | `app/Http/Controllers/Student/StudentDashboardController.php:388-390` | Password change in settings does not require current password (Google-only users can also silently set one). Acceptable UX tradeoff, but worth a "current password" field for password users. |
| 7 | Low | `app/Http/Controllers/CheckoutController.php:88` | `$e->getMessage()` shown to student on payment-start failure (may leak gateway/config detail). Log it, show generic message. |
| 8 | Low | `routes/web.php:144` + `RouteController::Frontend_Profile` | Legacy `/profile` (GET/POST) is public and duplicates `/student/settings`; redirect to `student.settings` behind auth. |
| 9 | Low | `RouteController.php:240,365` | Unknown course/blog slug silently falls back to first item instead of 404 (SEO + wrong content). |
| 10 | Low | `routes/web.php:45` | `/test/{slug}/submit` has no throttle; attempts can be spammed. |
| 11 | Low | `StudentAuthController.php:112` vs `PasswordResetController.php:125` | Password min length 6 on register vs 8 on reset — unify. |
| 12 | Low | `PasswordResetController.php:34` | "No account was found" message enables email enumeration. |
| 13 | Low | `public/robots.txt` | `Disallow:` empty → crawlers allowed on `/admin`, `/student`, `/checkout`; no `sitemap.xml`. |
| 14 | Low | `.env.example` | Missing `SAFEPAY_*`, `WHATSAPP_*`, `LECTURE_*`, `FFMPEG_*`, `HLS_*`, `CMS_CACHE_TTL` keys — onboarding trap. |
| 15 | Low | `app/Http/Controllers/Backend/AdminController.php:254` | `price` accepted as free text (parsed later by `Course::priceInPaisa()`); validate format. |
| 16 | Low | `routes/web.php:97,157` | Logout via GET (CSRF-able logout) for student & admin. |
| 17 | Low | `app/Http/Middleware/AdminPermissionMiddleware.php:25` | Permissions read from session snapshot — grant/revoke needs re-login (role/active are re-checked in DB). |

---

## 9. What is missing (gap analysis)

### A. Mobile app backend — **not started** (biggest item; full spec in `docs/mobile-app-plan.md`)
- `/api/v1/*` does not exist (only `GET /api/user`). Needed: auth (login/register/google/forgot → `reset_token`, logout, me), catalog (`/home`, `/courses`, `/courses/{slug}`, `/tests`, `/elibrary`), student (`/me/dashboard`, `/me/courses`, `/me/courses/{slug}`, `/me/attempts`, `/me/attempts/{id}`, `/me/profile`, `/me/password`, `/me/notifications`), playback (`/lectures/{id}/playback-url`, `/lectures/{id}/progress`), attempt submit (`POST /tests/{slug}/attempts` with `client_attempt_id` idempotency, answers stripped from payload), JSON 422 errors, API resources.
- Extract `LecturePlaybackService` / `TestScoringService` from controllers first so web + API share logic.
- `device_tokens` table + FCM push (not present).
- Account deletion endpoint (required by Apple/Play).

### B. Product features missing on web
- **Admin announcements** — `notifications.type` supports `announcement`/`system` but no admin UI/route creates them.
- **Payment receipts** — no OrderPaid email/invoice; students have no order history page (only admin).
- **Enrollment expiry** — `enrollments.expires_at` exists but always null; no expiry enforcement/schedule.
- **Coupons / discounts** — none.
- **Course search** — no search on `/course`, `/tests`, `/e-library` (only blog title search).
- **Sitemap/SEO** — no `sitemap.xml`; robots unconfigured.
- **Video extras** — no captions/subtitles, no quality-lock UI check, no watermark/DRM; resume-from-last-position depends on `lecture-player.js` (verify in browser).
- **Admin audit log / 2FA** — none.
- **Account self-service** — no delete account, no change email.

### C. Ops / automation missing
- `Console/Kernel::schedule()` is empty → `lectures:cleanup-orphans --prune-stale-orders` and any expiry job never run automatically (add cron/schedule on server).
- No CI (GitHub Actions) running `php artisan test`.
- No health-check endpoint.
- Go-live checklist still open (see `PROJECT_ROADMAP.md`): Safepay wallet enablement, webhook URL registration, one real sandbox payment, production key rotation (Safepay secret + webhook secret, GitHub PAT, SSH password — never echo), Google consent screen publish, change dev admin password.

### D. Test coverage missing
See §7 "Not covered yet" — priority: password reset flow, lecture signed access/traversal, PaymentService amount/currency edge cases, review moderation, settings update.

---

## 10. Quick commands

```bash
php artisan test                              # 31 tests
php artisan route:list                        # 117 routes
php artisan lectures:cleanup-orphans          # dry-run (safe); add --delete --prune-unlinked-db --prune-stale-orders to purge
php artisan lectures:process {videoId}        # transcode one lecture
php artisan serve --port=8126                 # local preview (use artisan serve, not XAMPP subpath)
```

## 11. Keeping this index fresh

Update this file in the same commit whenever you: add/remove a route, table, service, controller, permission, env var, or test file; or fix an item in §8/§9. Keep line refs verified, never write secret values.
