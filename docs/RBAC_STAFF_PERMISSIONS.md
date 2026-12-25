# RBAC & Staff Permissions — How It Works (Code + UI)

**Project:** DoctorsInnElite (Laravel 10)  
**Date:** 2026-12-24  
**Scope:** Admin Studio authentication, roles, section permissions, UI behaviour, edge cases and tests.  
**Rule:** Ye doc sirf explanation hai — koi code change nahi.

---

## 1. Big Picture (Ek nazar mein)

DoctorsInn Admin Studio ka access control **3 layers** par chalta hai:

1. **Role** — kaun sa account hai: `instructor`, `staff`, ya `admin` (`users.role` column, values `config/staff.php` se aati hain).
2. **Permissions** — har section ka ek key (`cms`, `courses`, `tests`, `library`, `blogs`, `students`, `enrollments`, `settings`, `staff`). Non-admin staff ke liye `users.permissions` JSON column mein list save hoti hai.
3. **Account state** — `users.is_active`. `false` hote hi banda agle request par admin se bahar.

Admin (`role = admin`) **hamesha sab kuch** kar sakta hai — uske permissions ki zaroorat nahi (DB mein `[]` rehta hai). Instructor/staff sirf apne granted sections khol sakte hain.

Student authentication se ye **alag session** hai: students Laravel ke normal `Auth` guard par hain, admins separate session key `admin_user` par. Same browser mein dono sessions ek sath exist kar sakte hain (e.g. admin apne dashboard mein logged in ho aur student login bhi ho).

```
Route request
     │
     ▼
[ admin.auth ]  → session('admin_user') hai? → DB se user dobara check (active + valid staff role) → warna logout → login page
     │
     ▼
[ admin.permission:<key> ] → role_key === 'admin' ? → allow
     │                        permissions array mein <key> hai? → allow
     │                        warna → JSON request: 403 | normal page: redirect admin.dashboard + error flash
     ▼
Controller → View
```

---

## 2. Roles & Permission Matrix

### 2.1 Roles (`config/staff.php`)

| Role key | Display name | Meaning |
|---|---|---|
| `instructor` | Instructor | Teaching staff — default: Courses & Lectures, Mock Tests, Enrollments & Payments |
| `staff` | Staff | Support/office staff — default: Students, Enrollments & Payments, E-Library |
| `admin` | Administrator | Full access to every section, always (display: "Chief Administrator") |

### 2.2 Permissions (`config/staff.php`)

| Permission key | Label | Kya control karta hai |
|---|---|---|
| `cms` | Website CMS | Website CMS page (hero/about/features/instructors/testimonials/FAQs/footer etc.) |
| `courses` | Courses & Lectures | Courses list/create/edit/delete, curriculum builder, lecture upload/status/retry/delete/preview, handout upload **+ Student Reviews moderation** |
| `tests` | Mock Tests | Mock tests CRUD + MCQ question bank CRUD |
| `library` | E-Library | E-Library resources upload/list/delete |
| `blogs` | Blog Posts | Blog create/delete |
| `students` | Students | Students directory (view/search only) |
| `enrollments` | Enrollments & Payments | Enrollments list, manual enroll, revoke/restore **+ recent orders table** |
| `settings` | Settings | Site settings page (save simple key set) |
| `staff` | Staff Access | Staff accounts page (create/edit/deactivate/delete staff, grant permissions) |

### 2.3 Default matrix

| Permission | admin | instructor (default) | staff (default) |
|---|:---:|:---:|:---:|
| `cms` | ✅ | — | — |
| `courses` | ✅ | ✅ | — |
| `tests` | ✅ | ✅ | — |
| `library` | ✅ | — | ✅ |
| `blogs` | ✅ | — | — |
| `students` | ✅ | — | ✅ |
| `enrollments` | ✅ | ✅ | ✅ |
| `settings` | ✅ | — | — |
| `staff` | ✅ | — | — |
| **Dashboard** (`admin.dashboard` / `/admin`) | ✅ | ✅ | ✅ |

> Note: Defaults sirf tab lagte hain jab form mein **koi bhi permission select na ho** (ya empty bheja jaye). Agar aap manually checkboxes change karte ho to wahi list save hoti hai — kisi bhi role ko koi bhi combination di ja sakti hai.

Dashboard (`/admin`, `/admin/dashboard`) par sirf `admin.auth` lagta hai — **har active staff member** login ke baad dashboard dekh sakta hai (stats + chart + recent attempts). Baqi har section `admin.permission:<key>` ke andar hai.

---

## 3. Configuration — `config/staff.php`

```php
return [
    'roles' => [
        'instructor' => 'Instructor',
        'staff'      => 'Staff',
        'admin'      => 'Administrator',
    ],

    'permissions' => [
        'cms'         => 'Website CMS',
        'courses'     => 'Courses & Lectures',
        'tests'       => 'Mock Tests',
        'library'     => 'E-Library',
        'blogs'       => 'Blog Posts',
        'students'    => 'Students',
        'enrollments' => 'Enrollments & Payments',
        'settings'    => 'Settings',
        'staff'       => 'Staff Access',
    ],

    'role_defaults' => [
        'instructor' => ['courses', 'tests', 'enrollments'],
        'staff'      => ['students', 'enrollments', 'library'],
    ],
];
```

Ye single source of truth hai:
- Login validation isi list se roles check karta hai.
- Staff Access page ke role dropdown + permission checkboxes isi config se render hote hain (naya key add karo → UI mein checkbox khud aa jayega).
- `AdminStaffController` validation (`Rule::in(...)`) isi config se allowed keys filter karta hai.
- Sidebar `$canAccess()` isi config ki permission keys se match karta hai.

### Naya section/permission add karne ka tareeqa (future reference)

1. `config/staff.php` ke `permissions` mein naya key + label add karo.
2. Route ko `Route::middleware('admin.permission:<new-key>')->group(...)` mein daalo (like `routes/web.php`).
3. Sidebar (`resources/views/backend/layouts/sidebar.blade.php`) mein link ko `@if ($canAccess('<new-key>')) ... @endif` mein wrap karo.
4. Agar naye role ka default chahiye to `role_defaults` mein key add karo.
5. Tests add karo (see §10 gaps).

---

## 4. Data Model

Migration: `database/migrations/2026_11_14_000007_add_access_fields_to_users_table.php`

| Column | Type | Purpose |
|---|---|---|
| `role` | string (existing) | `admin`, `instructor`, `staff` = staff login allowed; `student` = only student portal |
| `permissions` | json nullable | Selected permission keys for non-admin staff (admin ke liye `[]`) |
| `is_active` | boolean default `true` | `false` = disabled; next request par session revoke |

`app/Models/User.php`:
- `$fillable` includes `role`, `permissions`, `is_active` (plus name/email/google_id/phone/target_exam/avatar/password).
- `$casts`: `'permissions' => 'array'`, `'is_active' => 'boolean'`.

Seeder: `DatabaseSeeder` ek default admin account seed karta hai (`admin@doctorsinn.pk`) — go-live se pehle uska password change karna zaroori hai (go-live checklist item; yahan password print nahi kiya ja raha).

---

## 5. Login Flow (kaise session banta hai)

File: `app/Http/Controllers/Backend/AdminController.php` (`showLoginForm`, `login`, `logout`)

```
GET /admin/login
   └─ session('admin_user') already hai? → redirect admin.dashboard
      warna backend/auth/login view

POST /admin/login  (throttle: 5 requests/min)
   ├─ validate: email required|email, password required|string
   ├─ email = trim(strtolower(...))
   ├─ users table se email match (DB-only; koi hardcoded/fallback credential nahi)
   ├─ Accept tabhi jab:
   │     ✓ user mila
   │     ✓ user->role ∈ keys(config('staff.roles'))   → student role reject
   │     ✓ user->is_active !== false
   │     ✓ Hash::check(password, user->password)
   ├─ Fail → back with error flash ("Invalid admin credentials...")
   └─ Success →
         session()->regenerate()   (session fixation protection)
         session(['admin_user' => [
             'name'         => user name (fallback: 'Dr. M. Ahmad'),
             'email'        => login email,
             'role'         => display name (admin → "Chief Administrator";
                               warna config('staff.roles.<role>')),
             'role_key'     => raw role ('admin'|'instructor'|'staff'),
             'permissions'  => (array) user->permissions,
             'avatar'       => default avatar path,
             'logged_in_at' => now()->format('M d, Y h:i A'),
         ]])
         redirect()->intended(route('admin.dashboard'))
```

**Logout** (`GET|POST /admin/logout` → `AdminController@logout`): `session()->forget('admin_user')` + `session()->invalidate()` + `session()->regenerateToken()` → redirect `admin.login`.

**Session keys:** `admin_user.name`, `.email`, `.role` (display), `.role_key` (logic), `.permissions` (array), `.avatar`, `.logged_in_at`. Views mostly session se hi read karte hain; controllers/DB lookups email ya route-model se karte hain.

---

## 6. Request Authorization Flow (middleware)

Registration: `app/Http/Kernel.php` route middleware aliases:
- `admin.auth` → `App\Http\Middleware\AdminAuthMiddleware`
- `admin.permission` → `App\Http\Middleware\AdminPermissionMiddleware`

### 6.1 `admin.auth` — `AdminAuthMiddleware`

```
if session mein 'admin_user' nahi:
    redirect admin.login + warning flash

$email = session('admin_user.email')
$user  = User::where('email', $email)->first()

if !$user
   OR $user->is_active === false
   OR $user->role not in config('staff.roles') keys:
        session()->forget('admin_user')
        redirect admin.login + warning "Your staff account is no longer active."

next()
```

Matlab: har admin request par DB re-check hota hai (session alone par bharosa nahi). Account disable karna ya staff role se hata dena (e.g. `student` bana dena) **foran** next click par logout kar deta hai.

### 6.2 `admin.permission:<key>` — `AdminPermissionMiddleware`

```
$admin = session('admin_user')
if !$admin → redirect admin.login

if ($admin['role_key'] ?? 'admin') === 'admin' → next()   // admin bypass

$permissions = (array) ($admin['permissions'] ?? [])
if in_array(<key>, $permissions, true) → next()

if request expects JSON → abort(403)
else → redirect admin.dashboard + error flash:
       "Your staff account does not have access to that section."
```

Important: ye middleware **session snapshot** (`admin_user.permissions`, `admin_user.role_key`) se decide karta hai, DB se nahi (DB check sirf `admin.auth` karta hai). Iska practical asar §9 mein.

---

## 7. Route-Level Permission Map

Source: `routes/web.php` (admin group lines ~153–245)

| Route group (name prefix `admin.`) | Middleware | Kya include hai |
|---|---|---|
| `/admin/login`, `/admin/logout` | guest (throttle 5/min on POST) | Login/logout |
| `/admin`, `/admin/dashboard` | `admin.auth` only | Dashboard + analytics |
| `/admin/cms*` | `admin.auth` + `admin.permission:cms` | CMS page, section save, instructors/testimonials/faqs save+delete |
| `/admin/courses*`, `/admin/lectures*`, `/admin/reviews*` | `admin.permission:courses` | Course list/create/edit/store/delete, handout upload, lecture store/status/preview/retry/delete, reviews list/toggle/delete |
| `/admin/tests*` | `admin.permission:tests` | Tests CRUD + questions list/store/update/delete |
| `/admin/elibrary*` | `admin.permission:library` | E-Library list/store/delete |
| `/admin/blogs*` | `admin.permission:blogs` | Blogs list/store/delete |
| `/admin/students` | `admin.permission:students` | Students directory |
| `/admin/enrollments*` | `admin.permission:enrollments` | Enrollments list/store/revoke/restore (+ recent orders table) |
| `/admin/staff-access*` | `admin.permission:staff` | Staff list/create/update/delete |
| `/admin/settings*` | `admin.permission:settings` | Settings view/save |

Note: **Student Reviews** aur **lecture preview/upload** alag permission nahi rakhte — `courses` ke andar hain. **Orders** ka koi apna permission nahi — `enrollments` ke andar dikhte hain.

---

## 8. UI — Admin mein kaise chalta hai

### 8.1 Sidebar (`resources/views/backend/layouts/sidebar.blade.php`)

Top par session read hota hai:

```php
$adminSession = session('admin_user', []);
$isAdminRole  = ($adminSession['role_key'] ?? 'admin') === 'admin';
$canAccess    = fn (string $permission) => $isAdminRole
    || in_array($permission, (array) ($adminSession['permissions'] ?? []), true);
```

Har menu item `@if ($canAccess('<key>'))` mein wrapped hai:

| Sidebar item | Condition |
|---|---|
| Dashboard | hamesha (koi guard nahi — sirf `admin.auth` chahiye) |
| Website CMS | `cms` |
| Courses | `courses` (sath mein **Student Reviews** link bhi isi condition ke andar) |
| Mock Tests | `tests` |
| E-Library | `library` |
| Blog Posts | `blogs` |
| Students | `students` |
| Enrollments | `enrollments` |
| Staff Access | `staff` |
| Settings | `settings` (visual separator ke sath) |
| Sign Out | hamesha |

Badge counts (courses/tests/e-library/blogs/reviews) sirf visible links par load/hide hote hain.

### 8.2 Top navbar (`resources/views/backend/layouts/navbar.blade.php`)

- **"Add Course" button:** sirf `admin` ya `courses` permission wale ko dikhta hai (`$navCanCourses`).
- Profile pill: `admin_user.name` + `admin_user.role` (display), dropdown mein name/email.
- **Profile dropdown ka "Settings" link hamesha visible hai** — chahe staff ke paas `settings` permission na ho. Click karne par `admin.permission:settings` use wapas dashboard par error flash ke sath redirect kar dega. (Sidebar link correctly hidden hai; dropdown link par guard nahi — chhota UI inconsistency.)
- Notifications bell static hai (koi functional feed nahi).
- Navbar search input placeholder-only hai (functional search nahi).

### 8.3 Staff Access page — `GET /admin/staff-access` (`admin.staff`)

Controller: `app/Http/Controllers/Backend/AdminStaffController.php`  
View: `resources/views/backend/staff/index.blade.php`

**Page structure:**
- Header: "Staff Access" title + subtitle + search (name/email, `?search=`) + "Add Staff" button (opens modal).
- Flash messages: success (green), error (red), warning (amber) + validation first error.
- Card: "Team Accounts (N)" — badge "Live Database".
- Table columns: **Member** (avatar, name, email, "You" badge for own row), **Role** (badge), **Access** (permission label chips; admin → "Full access"; empty → "No sections"), **Status** (Active green / Disabled red), **Actions** (Edit button; Remove button — hidden on own row).
- Pagination 15 per page, ordered admin → instructor → staff then name.
- Query filter: sirf staff roles (`whereIn('role', keys(config('staff.roles')))`) — students list mein nahi aate.

**Add Staff modal** (`POST /admin/staff-access`):
- Fields: Full Name, Email (unique), Role dropdown (from config), Password (min 8), Section Access Permissions checkboxes (all 9 from config).
- JS: `staff-role-select` change hone par checkboxes auto-set:
  - role `admin` → sab checkboxes checked + **disabled** (disabled submit nahi hote → `permissions` khali jati hai → server admin ke liye `[]` save karta hai; admin bypass se sab access).
  - role `instructor`/`staff` → `role_defaults` wale checkboxes checked.
- Server (`store`): validate → `resolvePermissions(role, selected)` → `User::create` with `role`, `permissions`, `is_active = true`, hashed password.

**Edit modal** (per-row; `PUT /admin/staff-access/{staff}`):
- Fields: Name, Email (unique ignoring self), Role dropdown, New Password (optional, min 8, blank = unchanged), Section Permissions checkboxes (pre-checked from member's saved JSON), "Account is active and can sign in" checkbox (`is_active`).
- Note: edit modal ke role select par auto-defaults JS **nahi** hai (sirf add modal mein hai). Role change karke permissions manually adjust karni padti hain; agar sab unchecked chhod diya to server **role defaults** laga dega.
- Server (`update`) rules:
  - `resolvePermissions(role, selected)` dobara apply hota hai (admin hamesha `[]`).
  - **Self-protection:** apni role `admin` se hatana block; khud ko deactivate karna block.
  - **Last-admin protection:** kisi admin ko demote karna tab block jab koi aur active admin na bache.
  - **Self edit** par session snapshot (`name`, `email`, `role_key`, `permissions`) turant refresh hota hai, to UI/next clicks naye access ke hisaab se chalti hain.
  - Password blank → purana password waisa hi.

**Remove** (`DELETE /admin/staff-access/{staff}`):
- Apna account delete block.
- Last active admin delete block.
- Warna `$staff->delete()`.
- `ensureStaffUser()`: agar route model binding se koi non-staff user (e.g. student) aaye to 404 — students ko is endpoint se edit/delete nahi kiya ja sakta.

**`resolvePermissions()` ka exact behaviour:**

```php
if role === 'admin' → return []                    // admin bypass karta hai
$allowed  = keys(config('staff.permissions'))
$selected = intersect($selected, $allowed)         // sirf known keys
if empty($selected) → $selected = config('staff.role_defaults.' . $role, [])
return $selected
```

Iska ek practical quirk: kisi non-admin ki **saari checkboxes uncheck** karke save karne par "no access" nahi milta — role ke defaults wapas lag jate hain. Zero access chahiye to account deactivate karo (`is_active` off).

---

## 9. Important Nuances / Limitations (known behaviour)

Ye code ka current behaviour hai — documentation ke liye zaroori:

1. **Session snapshot staleness (permissions & role_key):**  
   `admin.auth` har request par DB se `is_active` aur "role valid staff role hai ya nahi" check karta hai — lekin `permissions` aur `role_key` **session se** aate hain aur middleware unhe refresh nahi karta.
   - `is_active = false` → **foran** next request par logout. ✅
   - Role ko staff-role se hata dena (e.g. `student`) → **foran** logout. ✅
   - Kisi aur logged-in staff ko **admin → staff demote** karna ya uske **permissions change** karna → uske current session par **turant apply nahi hota**; woh apna old snapshot use karta rahega jab tak re-login na kare (ya session clear na ho). Self-edit par session update ho jata hai.
2. **Email change = forced logout:** `admin.auth` session ke `email` se DB lookup karta hai. Agar doosra admin kisi staff ka email badal de, to us staff ka next request par user na milne se session clear ho jayega (logout).
3. **Admin bypass hard-coded hai:** `role_key === 'admin'` (ya missing, default `'admin'`) → har permission allow. Admin ke permissions list ka koi matlab nahi.
4. **Empty permission selection = role defaults**, "no access" nahi (see §8.3).
5. **UI dropdown "Settings" link** permission-guarded nahi (sidebar hai). Click → dashboard + error flash.
6. **`courses` permission bundle:** lecture upload/preview + **Student Reviews moderation** dono `courses` ke andar aate hain — alag se grant nahi ho sakte.
7. **Admin session ke extra uses (frontend side):**
   - `RouteController@Frontend_DownloadResource`: e-library download par guest block sirf tab lagta hai jab na student auth ho aur na `admin_user` session — matlab **koi bhi logged-in admin session** (permission chahe kuch bhi ho) e-library file download kar sakta hai.
   - `LectureStreamController@authorizeView`: agar `admin_user` session mojood ho to lecture stream/playback signed route par enrollment check bypass ho jata hai (signed URL phir bhi zaroori hai; preview URL route `admin.permission:courses` ke andar hai).
8. **Staff Access permission (`staff`) powerful hai:** jiske paas `staff` permission hai wo dusre staff ko create/edit/delete aur permissions de sakta hai (self-demote/self-delete/last-admin protections ke alawa). Isliye `staff` permission sirf trusted administrators ko deni chahiye.
9. **`settings` vs CMS overlap:** settings page simple keys (`site_name`, phones, WhatsApp, email, address) edit karta hai; baqi branding/contact CMS section mein hai — dono alag permissions (`settings` vs `cms`) hain.
10. **Login throttle:** `POST /admin/login` par `throttle:5,1` (5 attempts/min per IP). Login response generic error deta hai (email exists/role mismatch reveal nahi karta).
11. **No 2FA / audit log:** Admin auth sirf password-based hai; staff actions ka koi audit log nahi (backlog P1-6 / P1-7).
12. **Editing self role from admin to staff is blocked**, aur deactivate/delete self blocked. Last active admin ko demote/delete karna blocked — ensure karte hue ke kabhi bhi zero active admin na bache.

---

## 10. Test Coverage (jo already hai)

File `tests/Feature/AuthGateTest.php`:
- `test_admin_panel_requires_staff_session` — bina session `/admin/dashboard` → redirect `admin.login`.
- `test_student_account_cannot_sign_into_admin_panel` — `role=student` credentials se admin login reject.
- `test_admin_can_sign_in` — admin login → redirect dashboard + session `admin_user.role_key === 'admin'`.
- `test_admin_login_is_throttled` — 6th attempt par 429.
- `test_disabled_staff_session_is_revoked` — `is_active=false` staff session ko `admin.staff`-protected route par redirect login.

File `tests/Feature/MockTestTest.php`:
- `admin(array $permissions = [], string $role = 'admin')` helper `admin_user` session inject karta hai — tests me admin routes access karne ke liye.

**Test gaps (recommended to add later):**
- `AdminPermissionMiddleware`: staff without key → 403/redirect; staff with key → 200; admin bypass.
- Staff CRUD: create with defaults, empty-permissions fallback, self-demote/self-deactivate/self-delete blocks, last-admin protection, non-staff id → 404.
- Email-change forced logout; permission-change snapshot staleness (agar fix kiya jaye to behaviour test ho).
- Sidebar/navbar rendering per permission set.

---

## 11. Quick Operator Cheatsheet

**Naya staff account banana:**
1. Admin ke tor par login → sidebar **Staff Access** (ya `/admin/staff-access`).
2. **Add Staff** → name, email, role, password (min 8).
3. Role select karte hi default permissions auto tick ho jati hain; manually check/uncheck karke customize karo → **Create Account**.
4. Banda `/admin/login` par apne email/password se login kar sakta hai.

**Kisi staff ka access change karna:**
- **Staff Access → Edit** → role/permissions checkboxes update → **Save Changes**.
- Access turant band karna ho (permission-wise nahi, poora account): **"Account is active" checkbox off** karke save karo → agle request par logout ho jayega.

**Naya section permission-controlled banana:**
- `config/staff.php` mein permission key + label → route par `admin.permission:<key>` → sidebar par `@if ($canAccess('<key>'))` → test add karo (see §3).

**Emergency: khud ko admin se lockout:** system self-demote / self-deactivate / self-delete / last-admin demote-protect karta hai, to UI se lockout nahi ho sakta. Phir bhi DB se role/permissions change karne par (e.g. tinker) logout/login zaroori hai (session snapshot).

---

## 12. File Reference

| Kaam | File |
|---|---|
| Roles, permissions, defaults | `config/staff.php` |
| Admin auth middleware | `app/Http/Middleware/AdminAuthMiddleware.php` |
| Permission middleware | `app/Http/Middleware/AdminPermissionMiddleware.php` |
| Middleware aliases registration | `app/Http/Kernel.php` (`admin.auth`, `admin.permission`) |
| Admin login/logout/session build | `app/Http/Controllers/Backend/AdminController.php` (`showLoginForm`, `login`, `logout`) |
| Staff CRUD + safeguards | `app/Http/Controllers/Backend/AdminStaffController.php` |
| Staff Access UI + modals + JS defaults | `resources/views/backend/staff/index.blade.php` |
| Sidebar permission gating | `resources/views/backend/layouts/sidebar.blade.php` |
| Navbar (Add Course gating, profile pill) | `resources/views/backend/layouts/navbar.blade.php` |
| Admin route permission groups | `routes/web.php` (admin group, `admin.permission:*`) |
| Columns + casts | `database/migrations/2026_11_14_000007_add_access_fields_to_users_table.php`, `app/Models/User.php` |
| Default admin seeding | `database/seeders/DatabaseSeeder.php` |
| Admin session extra uses | `app/Http/Controllers/RouteController.php` (`Frontend_DownloadResource`), `app/Http/Controllers/LectureStreamController.php` (`authorizeView`) |
| Existing tests | `tests/Feature/AuthGateTest.php`, `tests/Feature/MockTestTest.php` |
