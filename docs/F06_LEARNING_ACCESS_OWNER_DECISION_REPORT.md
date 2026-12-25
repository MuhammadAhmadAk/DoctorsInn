# F-06 Learning Access Policy — Owner Decision Report

Status: **investigation and decision support only**. F-06 remains **PARTIAL**. No entitlement policy,
legacy access behavior, handout ownership semantics, routes, controllers, models, schema, or tests
were changed in Phase 5.

Date: 2026-12-25

## 1. Executive summary

The application currently has two different access rules:

1. **Course content** (classroom, lectures, course-specific features) requires an active enrollment
   in that specific course, with an active-account check and an administrative-role bypass.
2. **General learning content** (mock tests, e-library downloads, course handouts) uses
   `User::hasLearningAccess()`, which preserves legacy open access: an active student account with
   **zero enrollment rows** is allowed; an account with any enrollment history must have **at least
   one currently active enrollment in any course**.

The F-06 gap is concentrated in course handouts:

- Handout download authorization does not know which course owns a handout.
- A handout is stored under `storage/app/learning/handouts/<filename>` and referenced only by URL
  inside the owning course's `courses.curriculum` JSON. There is no `handouts` table, no
  `course_id` on a handout record, and the upload audit entry records only the filename.
- As a result, a student with an active enrollment in Course A can download a handout belonging to
  Course B, and an active student with no enrollment history can download any handout by filename.
- Expired/revoked/inactive/deleted students are already blocked, and administrators with course
  permissions can download handouts.

Recommendation: **Decision B, scoped first to course handouts only**, implemented with an explicit
course→handout ownership mapping, backfilled from existing curriculum references, preserving the
existing `/course-handouts/{file}` route and e-library/mock-test behavior unless the owner separately
approves broader gating. F-06 cannot close until the owner decides and the approved policy is
implemented, backfilled, and tested.

## 2. Current behavior trace

### 2.1 Gate definitions

| Gate | Location | Current behavior |
| --- | --- | --- |
| `User::hasLearningAccess()` | `app/Models/User.php:134` | False if account inactive/deleted. True for administrative roles (`admin`, `super_admin`). For other active accounts: true when the account has **no enrollment rows at all**; otherwise true only when at least one `Enrollment::scopeActive()` row exists in any course. |
| `User::hasAccessToCourse($courseId)` | `app/Models/User.php:113` | False if inactive/deleted. True for administrative roles. Otherwise requires an active, non-expired enrollment in that specific course. |
| `EnrollmentService::userCanAccess()` | `app/Services/EnrollmentService.php:81` | Same course-specific rule as above; a null course ID returns true for an active account. |
| `Enrollment::scopeActive()` | `app/Models/Enrollment.php:43` | `status = active` and (`expires_at` null or in the future). Stale active rows past expiry are treated as inactive immediately, even before the expiry command runs. |
| `EnsureStudentAccountActive` (`student.active`) | `app/Http/Middleware/EnsureStudentAccountActive.php:12` | For `role=student`, rejects inactive/deleted accounts and session-epoch mismatches (JSON `401`, otherwise logout + redirect). Non-student accounts pass through. |

Note: `hasLearningAccess()` is not restricted to `role=student`; any non-administrative active
account with zero enrollments satisfies it. Administrative-panel access uses a separate
`admin_user` session and its own middleware.

### 2.2 Entry points and enforcement

| Surface | Route / method | Authorization performed today |
| --- | --- | --- |
| E-library listing (student portal) | `StudentDashboardController::elibrary()` (`app/Http/Controllers/Student/StudentDashboardController.php:406`) | Requires `hasLearningAccess()`. |
| E-library download | `GET /e-library/download/{slug}` (`routes/web.php:61`) → `Frontend_DownloadResource()` (`app/Http/Controllers/RouteController.php:152`) | Guest → login redirect. Admin session → active staff + `library.view` + record scope. Student session → `hasLearningAccess()`. Then active resource lookup, private `learning:` path or legacy public path, increment download counter. |
| Mock-test center (student) | `StudentDashboardController::tests()` (`app/Http/Controllers/Student/StudentDashboardController.php:383`) | Requires `hasLearningAccess()`. |
| Take/submit mock test | `GET /test/{slug}`, `POST /test/{slug}/submit` (`routes/web.php:66-67`) → `Frontend_TakeTest()` / `Frontend_SubmitTest()` (`app/Http/Controllers/RouteController.php:618`, `:645`) | Login required; requires `hasLearningAccess()`. |
| Course handout download | `GET /course-handouts/{file}` (`routes/web.php:62`) → `Frontend_DownloadHandout()` (`app/Http/Controllers/RouteController.php:283`) | Guest → login redirect. Admin session → active staff + any of `courses.view`/`courses.edit`/`courses.create`. Student session → `hasLearningAccess()` only. Filename is sanitized; private `learning` `handouts/<file>` is served if present, else legacy `public/uploads/courses/handouts/<file>`. **No course lookup or course-enrollment check.** |
| Course classroom and lectures | Classroom route / stream service | Uses course-specific access (`hasAccessToCourse` / `userCanAccess` / active enrollment); not part of the legacy handout threshold. |
| Handout upload | `POST` course resource endpoint → `AdminController::uploadCourseResource()` (`app/Http/Controllers/Backend/AdminController.php:493`) | Validates document type/size and admin route permissions; stores to `learning` disk `handouts/<slug>-<time>-<random>.<ext>`; returns `course.handout` URL; writes audit `course.handout_uploaded` with filename/original name/size only (no course ID). |

### 2.3 Handout ownership and curriculum linkage

- The course builder uploads a handout, then saves the returned URL into the topic's
  `resources` JSON array: `[{ name, url, type: 'pdf' }]` under
  `courses.curriculum` (`resources/views/backend/courses/create.blade.php:2835`, `:2973`,
  `:3012`). The schema stores only a JSON `curriculum` column
  (`database/migrations/2026_11_11_000002_create_courses_table.php:33`).
- The student classroom JS reads those topic `resources` and renders download buttons
  (`public/frontend/js/course-portal.js:878`). Legacy public handout URLs under
  `uploads/courses/handouts/<file>` are rewritten to the `course.handout` route
  (`resolveCourseHandoutUrl()`, `public/frontend/js/course-portal.js:927`).
- There is no database record linking a handout filename to a course. The same filename could be
  referenced by more than one course, and files in storage may be orphaned if a topic/reference was
  edited or deleted without cleanup. Legacy public handout files may also exist without a curriculum
  reference.

### 2.4 Current scenario matrix

| Account state | E-library / mock tests | Any course handout | Owned-course classroom/lectures |
| --- | --- | --- | --- |
| Active student, **zero enrollment rows** | Allowed | **Allowed** | Denied |
| Active student, active enrollment in Course A | Allowed | **Allowed (including Course B handouts)** | Course A only |
| Student with only expired/revoked enrollments | Denied | Denied | Denied |
| Inactive/deleted student | Denied (middleware logs out; `hasLearningAccess()` false) | Denied | Denied |
| Active admin/super-admin | Allowed via admin role; admin download route still requires staff session + permission | Allowed via admin session + courses permission | Allowed via admin role |
| Active non-admin staff/instructor logging in via web guard | `hasLearningAccess()` can be true if zero enrollments | Same generic behavior | Course-specific enrollment only; admin roles bypass not applied |

### 2.5 Existing test coverage

- `tests/Feature/LearningContentAccessTest.php`
  - Library: guest redirect, revoked student forbidden, active enrolled student allowed, inactive
    JSON `401`, admin allowed, scoped library staff forbidden.
  - Handout: upload permission checks; guest redirect; revoked student forbidden; active enrolled
    student allowed; traversal/extension rejected; limited staff forbidden; admin allowed.
  - These handout assertions use an actively enrolled student in the course being tested and do not
    assert cross-course or zero-enrollment handout behavior.
- `tests/Feature/LearningAccessConsistencyTest.php`
  - Admin/super-admin vs staff/instructor course access and lecture streaming; inactive admin
    denial; active vs expired/revoked student access across course and stream paths.
- `tests/Feature/EnrollmentExpiryTest.php`
  - Future expiry retains access; boundary/past expiry denies; revoked/deleted/inactive denial;
    signed URL/cache cannot bypass expiry; test access denied after expiry; isolated per-student
    expiry.
- `tests/Feature/AuthGateTest.php`
  - Guests cannot download/take tests; a student with no enrollment cannot open a paid classroom.
- No test was found that explicitly asserts zero-enrollment access to handouts, e-library, or mock
  tests, or that explicitly asserts cross-course handout access. Existing tests must not be altered
  merely to make a different business policy pass. Once the owner approves a policy, tests must be
  added/updated for that approved behavior.

## 3. Consequences of each decision

### Decision A — Preserve legacy open access (current behavior)

- Any active account with zero enrollment history keeps full access to mock tests, e-library, and
  **all** course handouts. This includes newly registered students who never purchased anything.
- Any student with an active enrollment in one course can download handouts from every other course.
- Expired, revoked, inactive, and deleted students remain blocked once enrollment history exists or
  account is inactive.
- **Pros:** zero data migration, zero behavior change, existing URLs/tests remain valid, no risk of
  locking out legacy students.
- **Cons:** entitlement bypass for premium/handout content; weakens the value of course enrollment;
  cross-course leakage cannot be fixed without ownership data. This is not a secure permanent policy
  unless the business intentionally treats all handouts as open promotional material and accepts
  that newly registered accounts can download them.

### Decision B — Course handouts require course-specific active enrollment

Scope interpretation for this report: **B1 applies course-specific gating to course handouts**, while
e-library and mock tests keep their current `hasLearningAccess()` behavior unless the owner
separately chooses to extend gating (B2 below).

Expected behavior under B1:

- Active student account + active enrollment in the **owning course** → handout allowed.
- Active student enrolled only in another course → denied for the other course's handout.
- Zero-enrollment active student → denied for handouts (unless owner explicitly approves a
  time-limited grandfathering exception; not recommended as a permanent rule).
- Expired/revoked/inactive/deleted students remain denied.
- Admin/super-admin and staff with authorized course permissions remain able to download (staff
  scope should be checked against the owning course once mapping exists).
- Existing `/course-handouts/{file}` URLs continue to work for authorized users; legacy public
  files can still be served through the controller instead of direct web URLs.

Required data model and migration work (not performed in Phase 5):

1. Add an explicit ownership table, for example `course_handouts`:
   - `id`, `course_id` (FK → courses, cascade on course delete), `file_name` (basename served by the
     route), `disk` (`learning` or legacy), `path`, `original_name`, `mime`, `size_bytes`,
     `uploaded_by` (nullable FK users), timestamps.
   - Unique `(course_id, file_name)` and an index on `file_name` so the route can find all owning
     courses for a filename. This supports the same file being referenced by multiple courses.
   - Additive migration only; no destructive changes to existing curriculum/JSON or storage.
2. Backfill existing ownership from `courses.curriculum`: recursively scan topic `resources[].url`
   for `course-handout/{file}`, `/uploads/courses/handouts/{file}`, and any relative handout path,
   and insert mappings. Files referenced by multiple courses get multiple rows.
3. Identify unmapped/orphaned handout files (present in `storage/app/learning/handouts` or
   `public/uploads/courses/handouts` but absent from curriculum) and ambiguous references. Provide
   an admin report/mapping workflow; do not auto-delete files or guess ownership.
4. Update upload/create/edit/delete flows so mappings stay synchronized:
   - Existing-course uploads can pass `course_id` directly; new-course creation currently uploads
     before the course is saved, so either associate on course save from the curriculum or make the
     upload flow course-aware. The UI should also reflect whether a resource is a gated course
     handout.
   - On course update/delete, sync or remove mappings; only delete physical files when no course
     references remain.
5. Change `Frontend_DownloadHandout()` to look up owning course(s) by sanitized filename:
   - Students: require active account and an active enrollment in at least one owning course.
     Reuse `hasAccessToCourse`/`EnrollmentService::userCanAccess` semantics.
   - Staff/admin sessions: keep existing course permission checks and add owning-course record scope
     check where applicable.
   - Unmapped handout: fail closed for students (prefer `404` to avoid filename enumeration), and
     surface it to admins for mapping. Ensure legacy public files are still mediated by the
     controller.
6. Rollout: additive migration/backfill + admin mapping review first; verify every curriculum handout
   reference resolves; then enable course-specific enforcement. Keep a documented rollback path
   (revert enforcement code; ownership table is additive) but never alter tests to fit a different
   policy.

Legacy impact under B1:

- Students actively enrolled in the owning course keep access; expired/revoked already lacked access.
- Students who relied on cross-course handout downloads lose that access (intended).
- Zero-enrollment students lose handout downloads; e-library and mock tests remain open per current
  `hasLearningAccess()` unless B2 is chosen.
- Existing course links/curricula require a complete backfill; unmapped files would be denied,
  which is why the staged backfill/admin review is a prerequisite.
- Existing library and lecture access rules are unchanged.

### Variant: extend to all learning content (B2)

If the owner wants course-specific gating for e-library and mock tests too, additional decisions and
data are required: e-library resources have no course mapping, mock tests have no course mapping,
and both currently rely on the legacy zero-history rule. B2 is a larger business-policy change,
would break the legacy open-access promise for those surfaces, needs new ownership tables/rules and
potentially broad test updates, and should be approved separately rather than folded into B1.

## 4. Owner decision matrix

| Decision | Handout access rule | E-library / mock tests | Zero-enrollment active accounts | Data model / migration | Compatibility | Security posture | Relative effort | Recommendation |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| **A. Preserve legacy open access** | `hasLearningAccess()`: zero history allowed; otherwise any active enrollment | Unchanged | Handouts allowed | None | Full | Weak: open handout access and cross-course access | None | Not recommended as a permanent policy unless handouts are intentionally public |
| **B1. Course-specific handouts (recommended)** | Active enrollment in owning course | Unchanged (`hasLearningAccess()`, legacy preserved) | Handouts denied | Additive `course_handouts` table + backfill + admin mapping; upload sync | Existing URLs/routes preserved; unmapped files fail closed after staged backfill | Strong entitlement for handouts; surgical scope | Medium | **Recommended** |
| **B1 with temporary grandfathering** | B1, but existing zero-history accounts temporarily allowed handouts | Unchanged | Temporarily allowed (expiring exception) | B1 mapping plus grandfathering flag/list | High for legacy students | Weak until exception expires; needs owner sign-off and deadline | Medium-high | Only if owner requires a transition window; not permanent |
| **B2. Course-specific gating for all learning content** | Active enrollment in owning course | Course-specific (requires new resource/test mappings) | Denied for handouts, e-library, tests | Handout mapping plus e-library/mock-test ownership model and larger backfill | Breaks legacy open access; wider test updates | Strongest, broadest | High | Consider separately only if owner confirms legacy open access should end everywhere |

Decisions the owner must confirm in writing:

1. Is the policy **B1** (handouts only) or **B2** (all learning content)?
2. Should existing zero-enrollment accounts receive any time-limited grandfathering, or immediately
   require enrollment for handouts?
3. What should happen to unmapped/orphan handout files: hide from students until mapped, or keep
   admin-only? (Recommended: fail closed for students, admin mapping queue.)
4. Are staff with course permissions allowed by record scope, or any course permission holder?
5. Confirm public registration/promotional-content assumptions; if registration is open, Decision A
   exposes all handouts to any new account.
6. Approval owner, implementation window, and migration/backfill acceptance evidence.

## 5. Affected files and areas

- Policy/gates: `app/Models/User.php:113` and `:134`, `app/Services/EnrollmentService.php:81`,
  `app/Models/Enrollment.php:43`, `app/Http/Middleware/EnsureStudentAccountActive.php:12`.
- Controllers/routes: `app/Http/Controllers/RouteController.php:152` (library download), `:283`
  (handout download), `:618`, `:645` (mock tests); `app/Http/Controllers/Student/StudentDashboardController.php:383`, `:406`;
  `app/Http/Controllers/Backend/AdminController.php:493` (handout upload);
  `routes/web.php:61-68`, `:143`.
- Data/UI: `database/migrations/2026_11_11_000002_create_courses_table.php:33` (curriculum JSON);
  `resources/views/backend/courses/create.blade.php:2835`, `:2973`, `:3012`;
  `public/frontend/js/course-portal.js:878`, `:927`.
- Storage: `config/filesystems.php` (`learning`, `lectures` disks); private
  `storage/app/learning/handouts` and legacy `public/uploads/courses/handouts`.
- Tests: `tests/Feature/LearningContentAccessTest.php`,
  `tests/Feature/LearningAccessConsistencyTest.php`,
  `tests/Feature/EnrollmentExpiryTest.php`, `tests/Feature/AuthGateTest.php`.
- RBAC permissions: `courses.view`, `courses.edit`, `courses.create` checks for staff handout
  downloads; `library.view` for library downloads.

## 6. Phase 5 compliance and open status

- No code, schema, route, policy, or test changes were made for F-06 in Phase 5.
- Legacy access was not removed; new enrollment restrictions were not introduced; handout ownership
  semantics were not changed; tests were not altered to fit a different policy.
- **F-06 remains PARTIAL** until the owner makes the decision, the approved policy (including any
  ownership schema/backfill) is implemented, and policy-specific tests plus migration/backfill
  verification pass.
