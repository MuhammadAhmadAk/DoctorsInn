# DoctorsInn Mobile App — Build Plan (Flutter + Laravel API)

> Status: planning only (2026-11-19). No code written yet.
> Decision locked: **Flutter client** (owner is a senior Flutter dev). True native UI — no webview wrapper.
> Architecture: thin Flutter client ↔ **new JSON API (v1)** on the existing Laravel server. Website + admin stay as-is.

---

## 0. Golden rules

1. **Server stays the source of truth.** MySQL, enrollment, scoring, video signing, payments all remain on `doctorsinnelite.com`.
2. **The app never sees answer keys before submission.** API resource for test questions strips `correct_option` / `correctIndex`; explanations are only returned in the attempt-review response.
3. **Reuse existing services, don't duplicate.** Existing web routes already have the hard logic; API controllers call the same services:
   - `LectureStreamController::playbackUrl / saveProgress` → refactor into `LecturePlaybackService` used by both web + API.
   - `RouteController::Frontend_SubmitTest` scoring → extract `TestScoringService` used by both.
   - Enrollment access checks inside `LectureStreamService` reused as-is.
4. **Auth = Sanctum tokens** (already installed, `HasApiTokens` already on `User`). No cookies in the app.
5. **Payment model is an open business decision** — plan assumes the safe route (see §7).

---

## 1. API foundation (Phase 0, ~3–4 days)

### 1.1 Auth endpoints (`/api/v1/auth/*`, public)

| Method | Endpoint | Body | Returns |
|---|---|---|---|
| POST | `/auth/login` | `email, password, device_name` | `{token, user}` (401 on bad creds; 403 with `google_only: true` for Google-only accounts) |
| POST | `/auth/register` | `name, email, phone, password, password_confirmation, target_exam` | `{token, user}` |
| POST | `/auth/google` | `id_token, device_name` | `{token, user}` — Flutter sends Google `id_token` from `google_sign_in`; server verifies via Google tokeninfo/lib, finds-or-creates user (same logic as `handleGoogleCallback`) |
| GET | `/auth/me` | — (Bearer) | `{user}` |
| POST | `/auth/logout` | — (Bearer) | `{ok}` — revokes current token |

Password reset: reuse existing 6-digit code flow.
- POST `/auth/forgot-password` `{email}` → always 200 (no account enumeration in API), sends code.
- POST `/auth/forgot-password/verify` `{email, code}` → `{reset_token}` (short-lived signed token in lieu of session).
- POST `/auth/reset-password` `{reset_token, password, password_confirmation}` → `{ok}`.

### 1.2 Shared infrastructure

- `routes/api.php` → prefix `v1`, `throttle:api` (60/min), separate auth throttle `5/min` on login/forgot.
- Force JSON error responses for `api/v1/*` (no redirects; 422 `{message, errors}`).
- API Resources: `UserResource`, `CourseResource`, `CourseDetailResource`, `MockTestResource`, `QuestionResource` (safe), `AttemptResource`, `LibraryResource`, `LectureResource`.
- New table `device_tokens` (`user_id, platform, token, last_used_at`, unique token) for FCM.
- `Notification` model already exists (in-app feed) — reuse.

---

## 2. Read APIs (Phase 1, week 1–2)

### 2.1 Home / dashboard

| Method | Endpoint | Auth | Notes |
|---|---|---|---|
| GET | `/home` | optional | Server-composed payload for the home screen: greeting name, `continue_learning` (latest `LectureProgress` not `completed`, with course + lecture + percent), `quick_links`, `upcoming_tests` (active tests, user attempts count), `popular_courses` (featured/active) |
| GET | `/me/dashboard` | required | Personalized: enrolled courses + drip of progress, streak/stats if `StudentMetricsService` provides, recent attempts |

`/home` for guests returns catalog + CTA; the app shows login prompt cards. Logic mirrors `StudentDashboardController::dashboard()` — refactor into `MobileDashboardService` so web and API share it.

### 2.2 Catalog

| Method | Endpoint | Notes |
|---|---|---|
| GET | `/courses` | filters: `category, search, page`; public |
| GET | `/courses/{slug}` | curriculum JSON, instructor, reviews, enrollment status for current user |
| GET | `/tests` | active mock tests, public |
| GET | `/tests/{slug}` | meta only (rules, duration, question count, attempts by user) — **no questions here** |
| GET | `/elibrary` | list with `downloadsLabel`, category filter |
| GET | `/elibrary/{slug}/download` | requires auth → returns `{url}` signed/temporary (reuse `resolveResourcePath` + `URL::temporarySignedRoute`), app opens/downloads PDF |

### 2.3 My content (auth required)

| Method | Endpoint | Notes |
|---|---|---|
| GET | `/me/courses` | enrolled courses with computed progress % (from `LectureProgress`), status, expiry |
| GET | `/me/courses/{slug}` | curriculum + per-topic progress, next lecture id |
| GET | `/me/tests` | available tests + my attempt history summary |
| GET | `/me/attempts` | paginated attempts |
| GET | `/me/attempts/{id}` | full review: per-question given/correct answer + explanation (only after submission) |
| PUT | `/me/profile` | name, phone, target_exam, avatar upload (multipart) |
| PUT | `/me/password` | current_password, password, password_confirmation |
| GET | `/me/notifications` · POST `/me/notifications/{id}/read` | in-app feed |

### 2.4 Video playback (auth required)

| Method | Endpoint | Notes |
|---|---|---|
| POST | `/lectures/{id}/playback-url` | Token-auth twin of the existing web route. Returns `{url: signed master.m3u8, expires_at, resume_seconds}` from `LectureProgress`. Enrollment check reused (paid course ⇒ must be enrolled). |
| POST | `/lectures/{id}/progress` | `{position_seconds, duration_seconds}` every ~10s + on pause/exit. Same save logic as `saveProgress` (percent, completed threshold). Batch-safe. |

### 2.5 Mock test submission (auth required)

| Method | Endpoint | Notes |
|---|---|---|
| POST | `/tests/{slug}/attempts` | `{answers: [{question_id, selected: "A|B|C|D"|null}], time_spent_seconds, client_attempt_id}` → server scores with `TestScoringService` (same code as web), returns `AttemptResource` with score, breakdown, subject stats, `passed`. **Idempotent** on `client_attempt_id` (retry-safe on flaky networks). |
| GET | `/tests/{slug}/questions` | Auth + only after an attempt start token: returns questions WITHOUT answers. Alternative simpler v1: questions bundled in GET `/tests/{slug}/questions` at runner start and answers submitted blindly — server has the key. |

Recommendation: v1 ships questions at runner start (fetch once, run offline-friendly with local timer), answers submitted once at the end with `client_attempt_id`. No per-question API chatter.

---

## 3. Flutter app (Phase 2, week 2–4 — runs parallel to API)

### 3.1 Stack (owner's choice allowed, defaults suggested)

`go_router`, `riverpod`, `dio` (+ auth interceptor: attach Bearer, on 401 → logout to login), `flutter_secure_storage`, `freezed`/`json_serializable`, `cached_network_image`, `shimmer`, `google_sign_in`, `firebase_messaging` + `flutter_local_notifications`, `video_player` + `chewie` (HLS master.m3u8, resume via `resume_seconds`), `pdfx` (viewer) + `dio` download, `share_plus`, `connectivity_plus`, `intl`.

Theme from brand tokens (single source): purple `#5C32FF`, amber `#EFAC06`, section bg `#F6F6FE`, title `#050310`, body `#555566`, 8–10px radii, Plus Jakarta Sans (bundle font, it's on Google Fonts).

### 3.2 Screen list — build order

| # | Screen | Depends on API | Notes |
|---|---|---|---|
| 1 | Splash + auth guard | `/auth/me` | token check → home or login |
| 2 | Login | `/auth/login` | + Google button (`google_sign_in` → `/auth/google`), Google-only error copy from §1.1 |
| 3 | Register | `/auth/register` | mirrors web fields |
| 4 | Forgot password (3 steps: email → code → new pass) | `/auth/forgot-password*` | |
| 5 | **Home** | `/home`, `/me/dashboard` | mockup 1:1: greeting, Continue Learning card, 3 quick actions, Upcoming Mock Test, Popular Courses |
| 6 | Courses list | `/courses` | category chips, search, infinite scroll |
| 7 | Course detail | `/courses/{slug}` | curriculum accordion, enroll state, reviews |
| 8 | My courses | `/me/courses` | progress rings |
| 9 | Classroom (chapter/topic list) | `/me/courses/{slug}` | per-topic progress ticks, "next lecture" |
| 10 | Video player | `/lectures/{id}/playback-url`, `/progress` | HLS, fullscreen landscape, resume, mark-complete at 90%+ |
| 11 | Tests list | `/tests`, `/me/tests` | categories MDCAT/NUMS/AMC |
| 12 | Test intro | `/tests/{slug}` | rules, duration, attempts |
| 13 | Test runner | questions payload | native MCQ, palette sheet, countdown timer, local answer state, auto-submit on timeout, confirm modal (same behavior as fixed web runner) |
| 14 | Result | submit response | score card, subject breakdown |
| 15 | Review answers | `/me/attempts/{id}` | correct/incorrect + explanations |
| 16 | E-library | `/elibrary` | cards, download progress |
| 17 | PDF viewer | download URL | share/save |
| 18 | Profile & settings | `/me/profile`, `/me/password` | avatar upload, target exam |
| 19 | Notifications | `/me/notifications` | + FCM tapped payload routing |
| 20 | Static pages | none | Terms, Privacy, About (bundled markdown or API) |

### 3.3 Project structure

```
lib/
  core/ (api client, interceptors, router, theme, constants, error mapper)
  features/
    auth/  home/  courses/  classroom/  player/
    tests/ (list, intro, runner, result, review)
    library/  profile/  notifications/
  shared/ (widgets: app_card, section_header, empty_state, skeleton)
```

### 3.4 Deferred to Phase 3 (not v1)

- Offline video downloads (MP4 renditions only; HLS offline is heavy)
- Full offline catalog cache (v1: cache last fetched JSON + graceful "no internet" states)
- Biometric app lock, in-app announcements, referral

---

## 4. Engagement (Phase 3, week 4)

- Firebase project + `google-services.json` / `GoogleService-Info.plist`; FCM token register on login (`POST /me/device-tokens`), revoke on logout.
- Push triggers (server side, admin hook): new test added, new lecture in enrolled course, password changed alert.
- Admin panel (later, optional): "send announcement" pushes to all/enrolled students.
- Light offline layer: `sqflite`/`hive` cache of `/home`, `/courses`, `/me/courses` + queued `/lectures/{id}/progress` writes.

---

## 5. Hardening + release (Phase 4, week 5)

- Contract tests on Laravel side (Pest): auth, question stripping (no answer leak), scoring parity with web, idempotent submit, playback enrollment check.
- Flutter: widget tests for runner + result; integration_test golden path (login → course → video → test → result).
- Empty/error/skeleton states audit; 401 flow audit; pagination audit.
- Store package: app icon set (existing brand), splash, screenshots (6.7"/5.5"/Android), privacy policy page, data-safety form, content rating.
- iOS builds from Windows via **Codemagic** (free tier ok to start). Apple Developer $99/yr, Play Console $25 one-time.
- Review-risk checklist: no "website" chrome, no external-purchase mentions if companion route (see §7), account deletion path exists (Apple requires).

---

## 6. Build order summary

| Week | Backend | Flutter |
|---|---|---|
| 1 | Phase 0 auth + device_tokens + resources + JSON error handling; extract `TestScoringService` | Project setup, theme, router, auth screens 1–4, core API client |
| 2 | §2.1–2.3 APIs (home, catalog, my content) | Screens 5–9 (home, courses, classroom) against live dev API |
| 3 | §2.4–2.5 (playback twin, progress, attempts/submit) | Screens 10–15 (player, runner, result, review) |
| 4 | Push tokens + notifications API + admin triggers; fixes from app testing | Screens 16–20, FCM wiring, error/empty states |
| 5 | Contract tests + security pass (answer leak, throttling) | Polish, integration tests, store assets, first builds |
| 6 | Buffer / store review iterations | Buffer / fixes |

Timeline is 5–6 weeks if backend and Flutter run in parallel; 8–10 if sequential.

---

## 7. Open decisions (needed before Phase 4)

1. **Payments model** — three options:
   - **A (recommended, safe):** App = companion for free/registered + enrolled students. Purchases only on website (no mention/link inside app on iOS if possible). Enrolled students get full access.
   - **B:** In-app purchase (Apple 15–30%, Google similar) — price increases or margins shrink; more review work.
   - **C:** Hybrid — Android allows web checkout comfortably; iOS companion-only first. Decide per-platform.
2. **Google Cloud OAuth clients** — need Android (package + SHA-1) and iOS (bundle id) client IDs.
3. **Firebase project** for push (FCM + APNs key for iOS).
4. **Package/bundle id** — e.g. `pk.doctorsinnelite.app`.
5. **Offline video in v1?** (recommendation: no; online streaming + progress sync in v1.)

---

## 8. What already exists (do not rebuild)

| Need | Existing in repo |
|---|---|
| Token capability | `laravel/sanctum ^3.2` installed, `HasApiTokens` on `User` |
| Signed HLS URL + enrollment check | `LectureStreamController` + `LectureStreamService` |
| Watch progress logic | `LectureStreamController::saveProgress`, `LectureProgress` |
| Test scoring | `RouteController::Frontend_SubmitTest` (extract to service) |
| Attempts/review data | `TestAttempt` (breakdown, subject_stats) |
| Curriculum, library, pricing | `Course`, `ElibraryResource`, `MockTest(Question)`, `Enrollment` |
| In-app notifications | `Notification` model |
| Reset-code email flow | `PasswordResetController` + Brevo SMTP |
| Brand system | `public/frontend/css/style.css` `:root` tokens, logo SVG |
