<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Sales Agent Portal') — DoctorsInn</title>
    <link rel="shortcut icon" href="{{ asset('frontend/img/logo/favicon.svg') }}" type="image/x-icon">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" crossorigin="anonymous" referrerpolicy="no-referrer">
    <link rel="stylesheet" href="{{ asset('frontend/css/app.min.css') }}">
    <link rel="stylesheet" href="{{ asset('backend/css/admin.css') }}?v={{ time() }}">
    <style>
        body { background: #F4F6FB; }
        .agent-shell { max-width: 1240px; margin: 0 auto; padding: 24px 18px 48px; }
        .agent-topbar {
            background: #1E1B4B; color: #fff; border-radius: 14px; padding: 14px 20px;
            display: flex; align-items: center; justify-content: space-between; gap: 12px 16px; margin-bottom: 22px;
            flex-wrap: wrap;
        }
        .agent-topbar > a { flex-shrink: 0; }
        .agent-topbar img { height: 28px; width: auto; flex-shrink: 0; }
        .agent-topbar .agent-user { font-size: 12.5px; opacity: .9; }
        .agent-topbar .agent-logout {
            background: rgba(255,255,255,.12); border: 1px solid rgba(255,255,255,.22); color: #fff;
            border-radius: 8px; padding: 6px 12px; font-size: 12px; cursor: pointer;
        }
        @media (max-width: 575.98px) {
            .agent-topbar { padding: 12px 14px; }
            .agent-topbar > div { width: 100%; justify-content: space-between; }
        }
    </style>
    @yield('extra_css')
</head>
<body>
    <div class="agent-shell">
        <div class="agent-topbar">
            <a href="{{ route('agent.dashboard') }}" class="d-flex align-items-center gap-3 text-decoration-none text-white">
                <img src="{{ asset('frontend/img/logo/logo-white.svg') }}" alt="DoctorsInn">
                <span class="fw-semibold" style="font-size: 14px;">Sales Agent Portal</span>
            </a>
            <div class="d-flex align-items-center gap-3">
                <span class="agent-user">{{ auth()->user()->name }}</span>
                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <button type="submit" class="agent-logout">
                        <i class="fa-solid fa-arrow-right-from-bracket me-1"></i> Sign Out
                    </button>
                </form>
            </div>
        </div>

        @yield('content')
    </div>

    <script src="{{ asset('frontend/js/vendor/jquery-3.7.1.min.js') }}"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
    @yield('extra_js')
</body>
</html>
