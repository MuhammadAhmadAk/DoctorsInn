# DoctorsInnElite — Complete Project & Client Requirements Delivery Report

> **Report date:** 2026-12-24
> **Repo:** `DoctorsInn` (Laravel 10 / PHP 8.2 / MySQL / Blade + Bootstrap 5 + vanilla JS)
> **Live target:** `https://dev.doctorsinnelite.com` (Hostinger shared hosting — dev subdomain **is** the production target)
> **Git:** branch `main`, HEAD `216fdbf`, **184 commits** (first commit `23e38d0`, 2026-10-01)
> **Size at report:** 117 web routes · 26 migrations · 8 services · 31 automated tests (95 assertions, all passing)
> **Related docs:** [docs/PROJECT_INDEX.md](PROJECT_INDEX.md) (architecture graph + code map) · [docs/mobile-app-plan.md](mobile-app-plan.md) · [PROJECT_ROADMAP.md](../PROJECT_ROADMAP.md) · [PROJECT_WORK_HISTORY.md](../PROJECT_WORK_HISTORY.md) · [PROJECT_HISTORY.md](../PROJECT_HISTORY.md)

---

## 1. Executive summary

DoctorsInnElite is an online MDCAT / NUMS / Army-AMC preparation LMS. From October 2026 to December 2026 the project was taken from a static-style template + basic pages to a full, admin-managed, database-driven learning platform with:

- Public marketing site (home, about, courses, practice tests, e-library, blog, FAQ, contact, policies) fully dynamic via an Admin Studio CMS.
- Student accounts (email/password + Google Sign-In), 6-digit code password reset with branded Brevo email, and a complete Student Study Hub (dashboard, classroom, practice tests, e-library, analytics, notifications, settings).
- Course commerce: Safepay hosted checkout, webhook + tracker status verification, enrollments, free-course enroll, admin manual enrollment/revoke/restore, staff roles & per-module permissions.
- Practice tests with a real MCQ question bank, timed exam engine, auto-scoring, per-subject analytics, saved attempt history and result review.
- Lecture video pipeline: admin upload → detached FFmpeg processing (no queue worker needed) → multi-quality HLS (240p–1080p) → signed-url streaming gated by enrollment, with resume/progress tracking.
- E-Library with public catalog and login-gated downloads, plus course handouts upload.
- Full responsive polish (320px → 1920px, laptop tiers), performance optimization (WebP, image compression, font subsetting, CSS/JS trimming, caching), and a growing automated test suite.

**Mobile app:** planning completed on 2026-11-19 (Flutter client + new JSON API v1). No API code written yet — `docs/mobile-app-plan.md` contains the full endpoint and screen plan.

---

## 2. Client requirements → delivered features

### 2.1 Public website & content (CMS-driven)

| Requirement / area | Delivered | Where |
|---|---|---|
| Branded landing page (hero, features strip, about, work process, promo CTA cards, courses, instructors, testimonials, FAQ, blog) | Full template integrated with dynamic data; empty sections hidden automatically | `resources/views/frontend/`, `RouteController` |
| All text, images, courses, blogs, tests, faculty, testimonials, FAQs editable from admin (no code edits) | Complete CMS with indexed `site_contents` + tables for courses/blogs/instructors/testimonials/faqs; cache flushed instantly on every admin write | `CmsController`, `SiteContentService`, `backend/cms/*` |
| Registration/team/testimonial photos | Replaced placeholder mismatched photos with consistent male faculty photos; resized testimonial/team images | commits `1466601`, `802b6e4`, `ef259b3`, `34734de` |
| Online-only business (no physical office) | Contact page has no map/address/"Visit us" block; replaced with FAQ accordion | commit `aab3754`, `2ea2d1f` |
| Contact page with working inquiry form | Two-column contact page; `POST /contact` emails the CMS contact address via Brevo, Reply-To = visitor, honeypot + throttle 5/min, 5 automated tests | `RouteController@Frontend_ContactSubmit`, `ContactInquiryMail`, `ContactFormTest` |
| Daily/site history documentation | `PROJECT_HISTORY.md`, `PROJECT_WORK_HISTORY.md`, `PROJECT_ROADMAP.md`, `docs/PROJECT_INDEX.md`, this report | repo root + `docs/` |
| Online Test & MCQ page naming | Public site wording changed from "Mock Tests" to **Practice Tests** (header, footer, `/tests` page, result CTAs); student LMS internal wording still "Mock Test" | commits `4bf842e`, `05ee2d2` |

### 2.2 Student authentication & account

| Requirement | Delivered | Where |
|---|---|---|
| Student registration & login | DB-only auth (no hardcoded fallbacks), password hashing, `throttle:5,1`, session regenerated on login | `StudentAuthController` |
| 1-Click Google Sign-In | Laravel Socialite; links existing email or creates Google-only account; configured on dev; account whose password is empty is guided to Google login on reset flow | `StudentAuthController`, commits `72fd7a5`, `216fdbf` |
| Password reset | 3-step flow: email → 6-digit code (hashed, 15-min TTL, `password_reset_tokens`) → new password; branded HTML email with logo and code box | `PasswordResetController`, `PasswordResetCodeMail`, commits `bc16e9a`, `2e901ac`, `061ce85` |
| Transactional email deliverability | Brevo SMTP configured on dev; SPF, DKIM (Brevo CNAMEs), DMARC records added in hPanel; domain authenticated in Brevo | memory `project-mail-smtp-brevo` |
| Auth pages design | Login/register redesigned as split illustration cards; matching forgot/verify/reset pages; compact tiers for small laptop screens; illustrations converted to WebP with clean transparent backgrounds and cache-busting | commits `17a009b`, `30c8589`, `bc363e9`, `2a9da6d`, `e2562e2`, `d985513`, `8205337` |
| Header profile UX | Unified circular avatar dropdown (dashboard, profile, logout); placeholder avatar for users without photo; notification bell; mobile hamburger moved into right cluster | commits `6e12e0d`, `e0b4404`, `2c56e1`, `2ada66d`, `70253b9`, `d6be5c5` |

### 2.3 Student portal (Study Hub)

| Feature | Delivered | Where |
|---|---|---|
| Dedicated student area | Sidebar layout: Dashboard, My Courses, Classroom, Practice Tests, E-Library, Analytics, Settings (Bootstrap 5, responsive) | `/student/*`, `StudentDashboardController` |
| Real dashboard & analytics | Real KPIs from `test_attempts` / enrollments / progress, subject readiness, study streak, recent attempts, action plan | `StudentMetricsService` |
| Classroom | 3-tier curriculum (Modules → Chapters → Topics), collapsible modules, quiz studio, per-topic completion, video player with resume | `classroom` view, `lecture-player.js` |
| Notifications | DB notifications (course/result/announcement/system types), unread badges, mark read/all read, delete, owner checks | `NotificationController`, `notifications` table |
| Settings | Edit name/phone/target exam/password; syncs both `users` row and session | `/student/settings` |
| Visual identity | Glossy 3D PNG icon set (63 icons) across sidebar, KPIs and all portal pages; custom scroll-free sidebar tiers | commits `770b618`, `0ac697c`, `cf39470`, `f2548f4` |
| Enrollment success UX | Success modal after paid/free enrollment with "Start Learning" → classroom | commit `2e59037` |

### 2.4 Courses, curriculum & lecture video pipeline

| Requirement | Delivered | Where |
|---|---|---|
| Admin course builder | 3-tier curriculum builder (modules → chapters → topics/quizzes) matching student classroom; direct video & PDF upload with progress bars; duration auto-filled from uploaded video | `AdminController`, course studio views, commits `29ad4bc`, `48287ea`, `e12a840` |
| Courses moved from config to DB | Full manual admin CRUD, no config fallback, instant cache flush | commit `5394708` |
| Lecture video upload | Admin uploads video → `lecture_videos` row → processing status polling UI (survives tab throttling) with retry/remove | `AdminLectureController`, `AdminLectureController::status/retry/destroy` |
| Workerless transcoding on shared hosting | Detached CLI `php artisan lectures:process {id}` (FFmpeg/ffprobe); queue job kept as fallback; multi-hour lecture support; x264 ultrafast/superfast presets | `ProcessLectureCommand`, `ProcessLectureVideoJob`, `VideoProcessingService`, commits `c69b855`, `ef72946`, `9d5a821` |
| Adaptive streaming | HLS ladder 240p/360p/480p/720p/1080p (≤ source height), 6 s segments, loudness normalization (−16 LUFS), master playlist | `config/video.php`, `VideoProcessingService` |
| Secure playback | Enrollment-gated, 5-min cached access check, temporary signed URLs (180 min TTL), every playlist URI re-signed, path-traversal-safe file resolver, admin bypass | `LectureStreamService`, `LectureStreamController` |
| Watch progress | Position/duration saved per user/lecture; completed at ≥90% or within 2 s of end; classroom shows progress | `LectureProgress`, `saveProgress` |
| MP4 fast-start (non-HLS originals) | Pure-PHP `moov` atom relocation run after response (`terminating()`) — direct-save upload speed with streaming-friendly files | commits `ef58a30`, `197f85b`, `af45ac1`, `2ec3779` |
| Media housekeeping | Orphan HLS/original scan command with dry-run + `--delete`, unlinked DB prune, stale pending order cancel | `CleanupOrphanMediaCommand` |

### 2.5 Practice tests (Mock Tests / MCQs)

| Requirement | Delivered | Where |
|---|---|---|
| Test catalog & filters | Public `/tests` with category filters (MDCAT/NUMS/Army), guest notice; tests with no questions hidden | `RouteController@Frontend_Tests` |
| MCQ question bank | `mock_test_questions` table + admin add/edit/delete per test (subject, question, options A–D, correct option, explanation, order, active), `total_questions` auto-synced | `MockTestQuestion`, commits `643a379` |
| Exam engine | Login-gated take-test page, timer, question navigator, next/prev working, submit | `take-test.blade.php`, `main.js`, commit `2e3f542` |
| Auto scoring & result | Marks per question, passing percentage, breakdown per question (incl. explanation), subject stats, attempt stored, notification created | `Frontend_SubmitTest`, `TestAttempt` |
| Result history & analytics | Student tests page + analytics from real attempts | `StudentMetricsService` |
| Admin test management | Create/delete tests, question management, real attempt stats | `AdminController::tests/storeTest/...` |

### 2.6 E-Library & downloads

| Requirement | Delivered | Where |
|---|---|---|
| Public catalog with categories | `/e-library` with categories (MDCAT, NUMS, Army, Past Papers, Notes) | `RouteController@Frontend_ELibrary`, `config/elibrary.php` |
| Login-gated download (hybrid SEO model chosen by client) | Catalog stays public; download requires login, redirects to `/login?redirect=`; download counter increments; cache flushed | `Frontend_DownloadResource`, commit `9c52fa6` |
| Admin upload | Upload PDF/DOC/PPT/ZIP up to 20 MB, metadata auto-fill from file (title/pages/size), category/subject | `AdminController::storeResource`, commit `5322f83` |
| Real download counter | Normalized to integer column, formatted for display | migration `2026_11_14_000003` |

### 2.7 Payments, orders & enrollments

| Requirement | Delivered | Where |
|---|---|---|
| Paid course checkout | Safepay hosted checkout (client requirement: EasyPaisa/JazzCash via Safepay); order reference `ORD-XXXXXXXXXX`, amount in paisa | `PaymentService`, `SafepayService`, `CheckoutController` |
| Payment confirmation | HMAC-SHA512 webhook verification + authoritative tracker re-fetch from Safepay reporter API; amount check on `TRACKER_ENDED`; cancel/expire handling | `SafepayWebhookController`, `PaymentService::applyTracker` |
| Auto enrollment | On paid tracker → order `paid` + active enrollment + notification + access cache cleared; idempotent | `EnrollmentService` |
| Free courses | Direct enroll endpoint (only for price = 0 courses) | `CheckoutController@enrollFree` |
| Checkout UX | Redesigned checkout: steps bar, billing form, order summary, trust row; wallet badges removed until wallets enabled; proper "gateway not configured" state | commit `0604cda` |
| Admin enrollments | List/search/filter, stats (active, revoked, paid total, pending orders), manual enroll by email, revoke, restore | `AdminEnrollmentController` |
| My courses | `/my-courses` → classroom; enrollment required for classroom and video streaming, admin bypass | `StudentDashboardController`, `LectureStreamService` |
| Sandbox verification | Tracker creation + passport token + webhook 200/400 signature tests verified on dev | memory `project-payments-safepay` |

### 2.8 Admin Studio

| Module | Capabilities | Permission |
|---|---|---|
| Dashboard | Real counts: students, attempts, downloads, recent attempts, exam distribution, charts | — (any staff) |
| CMS | Site settings, homepage sections, instructors, testimonials, FAQs | `cms` |
| Courses | Course list/create/edit/delete, curriculum builder, handouts upload, lecture upload/status/preview/retry/delete, student reviews moderation | `courses` |
| Tests | Test CRUD, MCQ question bank editor | `tests` |
| E-Library | Resource list/upload/delete | `library` |
| Blogs | Blog list/create/delete | `blogs` |
| Students | Directory with search and attempt stats | `students` |
| Enrollments | Manual enroll / revoke / restore, orders list | `enrollments` |
| Staff access | Create/edit/delete staff (admin / instructor / staff), per-permission checkboxes, guards (no self-demote/self-delete, last admin protected) | `staff` |
| Settings | Site name, phones, WhatsApp, email, contact address | `settings` |
| Login | Separate admin guard (`session admin_user`), DB-only, role check, `throttle:5,1`, theme-matched login page, inactive staff auto-blocked each request | — |

### 2.9 Security hardening (Phase 1 & ongoing)

- Removed hardcoded demo login fallbacks; DB-only authentication for students and admin (commit `528fc9a`).
- Login/register/admin-login/contact/review/checkout throttled.
- Authorization based on `Auth` / enrollment / ownership checks, not display session.
- Safepay webhook HMAC verified fail-closed (forged signature → 400).
- Lecture media behind signed URLs + enrollment gate + traversal-safe resolver (private `lectures` disk).
- Mock test answer key never rendered in take-test HTML.
- Test result access restricted to attempt owner (403 otherwise); notifications owner-checked.
- CSRF protection active everywhere except `webhooks/safepay`.

### 2.10 Performance, responsiveness & design system

| Area | Delivered |
|---|---|
| Page weight / loading | Lazy loading, deferred JS, preloader, critical fonts, home payload trimming, CSS/JS dead-code removal, smooth scroll and entrance animations cleaned |
| Images | Automatic admin upload optimization (resize + WebP + EXIF + alpha), server-side WebP negotiation, pre-encoded WebP assets |
| Fonts / icons | TTF → WOFF2 Latin subset, Font Awesome subset (~175 codepoints, 520 KB → ~20 KB CSS) |
| Caching | CMS cache with TTL + flush-on-write; lecture access cache; asset cache-busting (`?v=N` / filemtime / time) |
| Responsive | Full 320 → 1920 coverage: desktop nav from 1200px, fluid typography, tablet/mobile tiers, laptop (1200–1439) compact tier, 4-up laptop cards, compact CTA banners, equal promo card heights, admin mobile tables, split auth cards with short-height tiers; verified via CDP QA harness (0 overflow, 0 JS errors) |
| Design rules applied | 8px radii, no jargon, clean iconography (glossy 3D PNG set), no stock avatars, 4-course cards up on laptop, consistent currency formatting |

---

## 3. Milestone timeline (2026-10-01 → 2026-12-24)

| Date | Milestone | Key commits |
|---|---|---|
| 2026-10-01 – 10-02 | Initial dev deployment; profile route fix; team/testimonial/promo image corrections | `23e38d0` … `34734de` |
| 2026-11-01 | Online Tests & MCQs, E-Library, Blog system; Admin Panel + course studio; Admin Login + auth middleware; performance (gzip, cache, lazy load); `/public/` URL fix | `15c0834`, `6b792ee`, `ad222a4`, `defe4fc`, `976920a` |
| 2026-11-05 | Live DB + phpMyAdmin + automated backups; schema with roles; 1-Click Google Sign-In; compact auth pages | `6017264`, `c13d0df`, `72fd7a5`, `be4006b` |
| 2026-11-06 | Student LMS dashboard → full Study Hub architecture; navbar profile dropdown; avatar/notification polish | `d006a23`, `b8d7082`, `6e12e0d`, `2ada66d` |
| 2026-11-11 | Study Hub redesign; pill pagination; full dynamic CMS; performance passes (cold-query removal, WebP pipeline, Brotli/immutable cache, font preload) | `948cd51`, `8a5441e`, `58018c5`, `e45f29c`, `3680850`, `ae9cd02`, `84cfc8a` |
| 2026-11-12 – 11-13 | 3-tier curriculum + Quiz Studio; classroom & admin builder; courses DB CRUD; staff access module; HLS lecture pipeline; MP4 fast-start | `9a59747` … `2ec3779` |
| 2026-11-14 | **Phase 1 security**; **Phase 2 real data** (attempts, notifications, metrics, password reset); hybrid access gating; demo content removed; Practice Tests naming; workerless lecture processing; MCQ question bank; **Phase 3** enrollments + Safepay + staff roles; checkout redesign; enrollment modal | `e12a840`, `528fc9a`, `bc16e9a`, `9c52fa6`, `8f56aeb`, `c69b855`, `643a379`, `b7d1d86`, `0604cda`, `2e59037` |
| 2026-11-15 | **Phase 4** lecture delete, orphan cleanup command, admin reviews; course reviews system + admin moderation | `56956f0` … `530ddba` |
| 2026-11-16 | **Phase 5** dead code removal, CMS cache TTL, automated test suite (26 tests); home-page asset optimization | `ffd4308` |
| 2026-11-17 | Site-wide responsive completion + typography; 4-up laptop cards; admin mobile tables; sparse-layout handling; deployed `47425c4` | `3ce7da4`, `83e44df`, `fd8a45e`, `c7a22f4`, `47425c4` |
| 2026-11-18 | Compact CTA banner; contact page rebuild (no map, FAQ accordion); branded reset email + Brevo SMTP + DNS auth; split-card auth redesign; student portal glossy PNG icon set; placeholder avatars | `fdb9011`, `2ea2d1f`, `aab3754`, `2e901ac`, `061ce85`, `770b618`, `70253b9` |
| 2026-11-19 | Mobile app initiative: NativePHP evaluation, sample mockup, Flutter chosen; plan written (API endpoints + 20 screens + phases) | `docs/mobile-app-plan.md` |
| 2026-11-2x – 12-24 | Content pack: 5 courses, 5 mock tests (15 MCQs each), 5 e-library handouts; mock-test navigation fix; Google Sign-In messaging in reset flow; full code review + project index | `1db012c`, `2e3f542`, `216fdbf`, `docs/PROJECT_INDEX.md`, this report |

---

## 4. Client decisions locked in (applied across the build)

1. **Dev subdomain is the production target** — `https://dev.doctorsinnelite.com` is the acceptance/production site; main domain is WordPress.
2. **Online-only platform** — no physical address, map, or "Visit us" anywhere.
3. **Hybrid access model** — public catalogs (Courses, Practice Tests, E-Library) for SEO; login required to download/attempt; enrollment required for classroom and videos.
4. **Payments via Safepay** — client explicitly uses EasyPaisa/JazzCash; Safepay is the gateway (wallet/raast enablement pending on merchant account; card works in sandbox).
5. **Naming** — public "Practice Tests" (not "Mock Tests" in nav/hero).
6. **No demo/fake data** — everything from DB; empty sections hidden; realistic testimonials seeded because the client does not want an empty home page.
7. **Workerless video processing** — no persistent queue worker (host kept killing it); detached CLI per upload.
8. **Mobile app = Flutter native** — owner is a senior Flutter developer; no webview wrapper; thin client over a future JSON API.
9. **Deploy discipline** — only after explicit client "deploy karo": commit → push → server pull + migrate + clear caches → verify.
10. **Credentials never stored** — all secrets stay only in server `.env`; rotation advised for anything shared in chat.

---

## 5. Verification & test status

| Check | Result |
|---|---|
| `php artisan test` (2026-12-24) | **31 passed (95 assertions)** — AuthGateTest, ContactFormTest, EnrollmentPaymentTest, MockTestTest, ExampleTest |
| Responsive QA (CDP, 320–1920px) | Public + portal + admin passes clean: 0 horizontal overflow, 0 JS errors (last full sweep 2026-11-18) |
| Dev deploy verification | Pages return 200, assets 200 with cache busting, `view:cache` compiles all Blade views |
| Safepay | Tracker + passport + webhook signature verified on dev sandbox |
| Brevo email | Branded reset email + contact inquiry accepted by Brevo; domain SPF/DKIM/DMARC authenticated |
| Lecture pipeline | 3 dev lectures re-encoded under 6 s / 240–1080p policy; bandwidth measured; workerless processing deployed |

---

## 6. Open items (pending client / go-live)

### 6.1 Payments go-live checklist
- [ ] Request Raast / EasyPaisa / JazzCash enablement from Safepay (sandbox merchant capability currently card only).
- [ ] Register webhook URL `https://dev.doctorsinnelite.com/webhooks/safepay` in Safepay dashboard.
- [ ] Complete one real sandbox payment end-to-end (classroom should auto-unlock).
- [ ] Before live: `SAFEPAY_ENVIRONMENT=production` + live keys; rotate Safepay secret + webhook secret.
- [ ] Rotate GitHub PAT and server SSH password (shared in chat earlier).
- [ ] Publish Google OAuth consent screen (Testing mode = test users only).
- [ ] Change dev admin default password.

### 6.2 Accounts / mail
- [ ] Create mailbox or forwarding for `info@doctorsinnelite.com` (domain has no MX yet; contact form and CMS email target it).
- [ ] Retest password-reset delivery end-to-end (inbox + spam) and check Brevo logs.

### 6.3 Mobile app (not started — planning complete)
- [ ] Build `/api/v1/*` JSON API (auth, catalog, my-content, playback, attempt submit, profile) — full spec in `docs/mobile-app-plan.md`.
- [ ] Extract shared services (`LecturePlaybackService`, `TestScoringService`) for web + API reuse.
- [ ] `device_tokens` table + FCM push; account deletion endpoint (store requirement).
- [ ] Flutter app screens (20 planned) + store submission.

### 6.4 Missing product features (found in 2026-12-24 review, not yet fixed)
- Admin announcements UI (notification type exists, no sender UI).
- Payment receipt / invoice email + student order history page.
- Enrollment expiry enforcement (`expires_at` column unused); coupons/discounts.
- Course/test/e-library search on public pages; `sitemap.xml`; robots.txt tightening.
- Admin activity/audit log; admin 2FA; CI pipeline; scheduled cleanup (`Console\Kernel::schedule()` empty).
- Captions/subtitles; certificate/completion proof.

### 6.5 Code review findings to fix (from `docs/PROJECT_INDEX.md` §8)
| Severity | Issue |
|---|---|
| **High** | `CleanupOrphanMediaCommand.php:96` plucks `file_path` (column is `original_path`) → `--delete` would delete all original lecture uploads |
| Medium | Open redirects in `StudentAuthController` (`redirect` / `auth_redirect` accept external hosts) |
| Medium | E-library PDFs and course handouts live under `public/uploads/` without `.htaccess` deny → direct URL bypasses login/enrollment gate |
| Medium | `PaymentService::applyTracker` skips amount check when tracker amount is null; currency not verified |
| Medium | Guest course reviews auto-approved; moderation bypassed |
| Low | Password change without current password; checkout/Google exception message leaks; legacy public `/profile`; unknown course/blog slug shows first item; test submit not throttled; password min length 6 vs 8; email enumeration on reset; robots.txt open; `.env.example` incomplete; GET logout; admin permissions session-snapshot |

---

## 7. Key technical reference

| Item | Value |
|---|---|
| Routes | 117 (`routes/web.php`); API has only `GET /api/user` stub |
| Tables | 26 migrations (users, site_contents, courses, blogs, instructors, testimonials, faqs, mock_tests, mock_test_questions, test_attempts, elibrary_resources, lecture_videos, lecture_progress, orders, enrollments, notifications, course_reviews, password_reset_tokens, personal_access_tokens, jobs, failed_jobs, …) |
| Services | `SiteContentService`, `EnrollmentService`, `PaymentService`, `SafepayService`, `LectureStreamService`, `VideoProcessingService`, `StudentMetricsService`, `ImageOptimizerService` |
| Artisan commands | `lectures:process {video}`, `lectures:cleanup-orphans [--delete] [--prune-unlinked-db] [--prune-stale-orders]` |
| Env keys (names only) | `SAFEPAY_ENVIRONMENT/PUBLIC_KEY/SECRET_KEY/WEBHOOK_SECRET/INTENT`, `GOOGLE_CLIENT_ID/SECRET/REDIRECT_URI`, `MAIL_*` (Brevo), `LECTURE_DISK`, `FFMPEG_BINARY/FFPROBE_BINARY`, `HLS_SEGMENT_SECONDS`, `FFMPEG_THREADS/PRESET`, `LECTURE_COMPLETION_THRESHOLD/PLAYBACK_TTL_MINUTES/PROCESS_TIMEOUT`, `CMS_CACHE_TTL`, `WHATSAPP_NUMBER/MESSAGE` |
| Storage | Private lecture media in `storage/app/lectures/{originals,hls}`; public CMS/course/e-library/blog uploads in `public/uploads/` |
| Deploy | commit → `git push origin main` → server `git pull origin main && php artisan migrate --force && php artisan view:clear && php artisan route:clear && php artisan config:clear && php artisan cache:clear` → verify dev |
| Tests | `php artisan test` (sqlite in-memory), 31 passed / 95 assertions |

---

*This report is a human-readable summary compiled from the repository history, commit messages, roadmap documents, deployment notes, and the 2026-12-24 code review. No credentials or secret values are included.*
