<aside class="admin-sidebar" id="adminSidebar">
    <!-- Brand Header with White Logo -->
    <div class="sidebar-brand">
        <a href="{{ route('admin.dashboard') }}" class="d-flex align-items-center justify-content-between w-100 text-decoration-none">
            <img src="{{ asset('frontend/img/logo/logo-white.svg') }}?v={{ time() }}" alt="DoctorsInn" style="height: 30px; width: auto; max-width: 140px; object-fit: contain; display: block;">
            <span class="brand-badge">ADMIN</span>
        </a>
    </div>

    @php
        $adminSession = session('admin_user', []);
        $rbacService = app(\App\Services\PermissionService::class);
        $isSuperAdminSession = ! empty($adminSession['is_super_admin']) || ($adminSession['role_key'] ?? '') === 'super_admin';
        $adminEffectivePermissions = $rbacService->expand((array) ($adminSession['permissions'] ?? []));
        $canAccess = fn (string $permission) => $isSuperAdminSession
            || in_array($permission, $adminEffectivePermissions, true);
        $adminActor = $rbacService->actingAdmin();
        $scopedContentCount = function ($query) use ($rbacService, $adminActor) {
            if (! $adminActor) {
                return 0;
            }
            $rbacService->scopeQuery($query, $adminActor);

            return (int) $query->count();
        };
        $navCoursesCount = 0;
        $navTestsCount = 0;
        $navElibraryCount = 0;
        $navBlogsCount = 0;
        $navReviewsCount = 0;
    @endphp

    <!-- Clean Minimal Navigation Menu -->
    <ul class="sidebar-menu">
        <li class="sidebar-item">
            <a href="{{ route('admin.dashboard') }}" class="sidebar-link {{ request()->routeIs('admin.dashboard') ? 'active' : '' }}">
                <i class="fa-solid fa-chart-pie"></i>
                <span>Dashboard</span>
            </a>
        </li>

        @if ($canAccess('cms.view'))
        <li class="sidebar-item">
            <a href="{{ route('admin.cms') }}" class="sidebar-link {{ request()->routeIs('admin.cms*') ? 'active' : '' }}">
                <i class="fa-solid fa-pen-ruler"></i>
                <span>Website CMS</span>
            </a>
        </li>
        @endif

        @if ($canAccess('courses.view'))
        @php
            $navCoursesCount = $scopedContentCount(\App\Models\Course::query());
            $navReviewsCount = $adminActor
                ? (int) \App\Models\CourseReview::query()
                    ->whereHas('course', function ($courseQuery) use ($rbacService, $adminActor) {
                        $rbacService->scopeQuery($courseQuery, $adminActor);
                    })
                    ->count()
                : 0;
        @endphp
        <li class="sidebar-item">
            <a href="{{ route('admin.courses') }}" class="sidebar-link {{ request()->routeIs('admin.courses*') ? 'active' : '' }}">
                <i class="fa-solid fa-graduation-cap"></i>
                <span>Courses</span>
                <span class="badge-count">{{ $navCoursesCount }}</span>
            </a>
        </li>
        <li class="sidebar-item">
            <a href="{{ route('admin.certificates') }}" class="sidebar-link {{ request()->routeIs('admin.certificates*') ? 'active' : '' }}">
                <i class="fa-solid fa-certificate"></i>
                <span>Certificates</span>
            </a>
        </li>
        <li class="sidebar-item">
            <a href="{{ route('admin.handouts') }}" class="sidebar-link {{ request()->routeIs('admin.handouts*') ? 'active' : '' }}">
                <i class="fa-solid fa-paperclip"></i>
                <span>Handouts</span>
            </a>
        </li>
        <li class="sidebar-item">
            <a href="{{ route('admin.reviews') }}" class="sidebar-link {{ request()->routeIs('admin.reviews*') ? 'active' : '' }}">
                <i class="fa-solid fa-comments"></i>
                <span>Student Reviews</span>
                @if($navReviewsCount > 0)
                    <span class="badge-count">{{ $navReviewsCount }}</span>
                @endif
            </a>
        </li>
        @endif

        @if ($canAccess('tests.view'))
        @php $navTestsCount = $scopedContentCount(\App\Models\MockTest::query()->where('is_active', true)); @endphp
        <li class="sidebar-item">
            <a href="{{ route('admin.tests') }}" class="sidebar-link {{ request()->routeIs('admin.tests*') ? 'active' : '' }}">
                <i class="fa-solid fa-clipboard-check"></i>
                <span>Mock Tests</span>
                <span class="badge-count">{{ $navTestsCount }}</span>
            </a>
        </li>
        @endif

        @if ($canAccess('library.view'))
        @php $navElibraryCount = $scopedContentCount(\App\Models\ElibraryResource::query()->where('is_active', true)); @endphp
        <li class="sidebar-item">
            <a href="{{ route('admin.elibrary') }}" class="sidebar-link {{ request()->routeIs('admin.elibrary*') ? 'active' : '' }}">
                <i class="fa-solid fa-book-bookmark"></i>
                <span>E-Library</span>
                <span class="badge-count">{{ $navElibraryCount }}</span>
            </a>
        </li>
        @endif

        @if ($canAccess('blogs.view'))
        @php $navBlogsCount = $scopedContentCount(\App\Models\Blog::query()->where('is_published', true)); @endphp
        <li class="sidebar-item">
            <a href="{{ route('admin.blogs') }}" class="sidebar-link {{ request()->routeIs('admin.blogs*') ? 'active' : '' }}">
                <i class="fa-solid fa-newspaper"></i>
                <span>Blog Posts</span>
                <span class="badge-count">{{ $navBlogsCount }}</span>
            </a>
        </li>
        @endif

        @if ($canAccess('students.view'))
        <li class="sidebar-item">
            <a href="{{ route('admin.students') }}" class="sidebar-link {{ request()->routeIs('admin.students*') ? 'active' : '' }}">
                <i class="fa-solid fa-user-graduate"></i>
                <span>Students</span>
            </a>
        </li>
        @endif

        @if ($canAccess('enrollments.view'))
        <li class="sidebar-item">
            <a href="{{ route('admin.enrollments') }}" class="sidebar-link {{ request()->routeIs('admin.enrollments*') ? 'active' : '' }}">
                <i class="fa-solid fa-credit-card"></i>
                <span>Enrollments</span>
            </a>
        </li>
        @endif

        @if ($canAccess('orders.view'))
        <li class="sidebar-item">
            <a href="{{ route('admin.orders') }}" class="sidebar-link {{ request()->routeIs('admin.orders*') ? 'active' : '' }}">
                <i class="fa-solid fa-receipt"></i>
                <span>Orders</span>
            </a>
        </li>
        @endif

        @if ($canAccess('announcements.view'))
        <li class="sidebar-item">
            <a href="{{ route('admin.announcements') }}" class="sidebar-link {{ request()->routeIs('admin.announcements*') ? 'active' : '' }}">
                <i class="fa-solid fa-bullhorn"></i>
                <span>Announcements</span>
            </a>
        </li>
        @endif

        @if ($canAccess('sales_agents.view') || $canAccess('coupons.view') || $canAccess('sales_reports.view') || $canAccess('commissions.view'))
        @php
            $salesLanding = $canAccess('sales_agents.view')
                ? route('admin.sales.index')
                : ($canAccess('coupons.view')
                    ? route('admin.sales.coupons')
                    : ($canAccess('sales_reports.view')
                        ? route('admin.sales.reports')
                        : route('admin.sales.commissions')));
        @endphp
        <li class="sidebar-item">
            <a href="{{ $salesLanding }}" class="sidebar-link {{ request()->routeIs('admin.sales*') ? 'active' : '' }}">
                <i class="fa-solid fa-handshake"></i>
                <span>Sales &amp; Agents</span>
            </a>
        </li>
        @endif

        @if ($canAccess('staff.view'))
        <li class="sidebar-item">
            <a href="{{ route('admin.staff') }}" class="sidebar-link {{ request()->routeIs('admin.staff') ? 'active' : '' }}">
                <i class="fa-solid fa-user-shield"></i>
                <span>Staff Access</span>
            </a>
        </li>
        @endif

        @if ($canAccess('roles.view'))
        <li class="sidebar-item">
            <a href="{{ route('admin.roles') }}" class="sidebar-link {{ request()->routeIs('admin.roles*') ? 'active' : '' }}">
                <i class="fa-solid fa-user-lock"></i>
                <span>Roles &amp; Permissions</span>
            </a>
        </li>
        @endif

        @if ($canAccess('settings.view'))
        <li class="sidebar-item mt-2 pt-2 border-top border-secondary border-opacity-10">
            <a href="{{ route('admin.settings') }}" class="sidebar-link {{ request()->routeIs('admin.settings*') ? 'active' : '' }}">
                <i class="fa-solid fa-sliders"></i>
                <span>Settings</span>
            </a>
        </li>
        @endif

        @if ($canAccess('audit_logs.view'))
        <li class="sidebar-item">
            <a href="{{ route('admin.audit-logs') }}" class="sidebar-link {{ request()->routeIs('admin.audit-logs*') ? 'active' : '' }}">
                <i class="fa-solid fa-clock-rotate-left"></i>
                <span>Audit Logs</span>
            </a>
        </li>
        @endif

        <li class="sidebar-item">
            <a href="{{ route('admin.security') }}" class="sidebar-link {{ request()->routeIs('admin.security*') ? 'active' : '' }}">
                <i class="fa-solid fa-lock"></i>
                <span>Security &amp; 2FA</span>
            </a>
        </li>

        <li class="sidebar-item">
            <form method="POST" action="{{ route('admin.logout') }}">
                @csrf
                <button type="submit" class="sidebar-link text-danger text-opacity-75 border-0 bg-transparent w-100 text-start">
                    <i class="fa-solid fa-arrow-right-from-bracket"></i>
                    <span>Sign Out</span>
                </button>
            </form>
        </li>
    </ul>

    <!-- Footer Action -->
    <div class="sidebar-footer">
        <a href="{{ route('home') }}" target="_blank" class="live-badge">
            <span class="d-flex align-items-center gap-2">
                <i class="fa-solid fa-globe text-primary"></i>
                <span>Live Website</span>
            </span>
            <i class="fa-solid fa-arrow-up-right-from-square font-12 opacity-50"></i>
        </a>
    </div>
</aside>
