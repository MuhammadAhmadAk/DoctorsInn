@php
    $currentUser = auth()->user() ?? session('user');
    $currentUserName = is_array($currentUser) ? ($currentUser['name'] ?? 'Student') : ($currentUser->name ?? 'Student');
    $currentUserEmail = is_array($currentUser) ? ($currentUser['email'] ?? '') : ($currentUser->email ?? '');
    $currentUserAvatar = is_array($currentUser) ? (($currentUser['avatar'] ?? '') ?: 'student/img/icons/avatar.png') : (($currentUser->avatar ?? '') ?: 'student/img/icons/avatar.png');
    $seo = $seo ?? \App\Services\SeoService::forCurrentRequest(get_defined_vars());
    $searchQueryValue = request()->routeIs('search') && is_string(request('q')) ? request('q') : '';
@endphp
<!doctype html>
<html class="no-js" lang="en" dir="ltr">

<head>
    <meta charset="utf-8">
    <meta http-equiv="x-ua-compatible" content="ie=edge">
    <title>{{ $seo['title'] }}</title>
    <meta name="author" content="{{ $seo['site_name'] }}">
    <meta name="description" content="{{ $seo['description'] }}">
    @if (!empty($seo['keywords']))
        <meta name="keywords" content="{{ $seo['keywords'] }}">
    @endif
    <meta name="robots" content="{{ $seo['robots'] }}">
    @if (!empty($seo['canonical']))
        <link rel="canonical" href="{{ $seo['canonical'] }}">
    @endif
    <meta property="og:site_name" content="{{ $seo['site_name'] }}">
    <meta property="og:type" content="{{ $seo['og_type'] }}">
    <meta property="og:title" content="{{ $seo['og_title'] }}">
    <meta property="og:description" content="{{ $seo['og_description'] }}">
    @if (!empty($seo['og_url']))
        <meta property="og:url" content="{{ $seo['og_url'] }}">
    @endif
    @if (!empty($seo['og_image']))
        <meta property="og:image" content="{{ $seo['og_image'] }}">
    @endif
    @if (!empty($seo['blog_published_at']))
        <meta property="article:published_time" content="{{ $seo['blog_published_at'] }}">
    @endif
    @if (!empty($seo['blog_modified_at']))
        <meta property="article:modified_time" content="{{ $seo['blog_modified_at'] }}">
    @endif
    <meta name="twitter:card" content="{{ $seo['twitter_card'] ?? 'summary_large_image' }}">
    <meta name="twitter:title" content="{{ $seo['twitter_title'] ?? $seo['og_title'] }}">
    <meta name="twitter:description" content="{{ $seo['twitter_description'] ?? $seo['og_description'] }}">
    @if (!empty($seo['twitter_image']))
        <meta name="twitter:image" content="{{ $seo['twitter_image'] }}">
    @endif
    @foreach (($seo['json_ld'] ?? []) as $schema)
        @if (is_array($schema) && !empty($schema))
            <script type="application/ld+json">{!! \App\Services\SeoService::encodeJsonLd($schema) !!}</script>
        @endif
    @endforeach
    <meta name="viewport" content="width=device-width,initial-scale=1,shrink-to-fit=no">

    <link rel="shortcut icon" href="{{ asset($cms['site_favicon'] ?? 'frontend/img/logo/favicon.svg') }}" type="image/x-icon">

    @if (request()->routeIs('home'))
        <link rel="preload" as="image" href="{{ asset('frontend/img/bg/hero-bg1.webp') }}" media="(min-width: 768px)" fetchpriority="high">
        <link rel="preload" as="image" href="{{ asset('frontend/img/bg/hero-bg2.webp') }}" media="(max-width: 767px)" fetchpriority="high">
    @endif
    <link rel="preload" as="image" href="{{ asset($cms['site_logo'] ?? 'frontend/img/logo/logo.svg') }}">
    <link rel="preload" as="font" type="font/woff2" href="{{ asset('frontend/fonts/fontawesome/fa-solid-900.woff2') }}?v=3" crossorigin>
    <link rel="preload" as="font" type="font/woff2" href="{{ asset('frontend/fonts/fontawesome/fa-brands-400.woff2') }}?v=3" crossorigin>
    <link rel="preload" as="font" type="font/woff2" href="{{ asset('frontend/fonts/Inter/Inter_18pt-Regular.woff2') }}" crossorigin>
    <link rel="preload" as="font" type="font/woff2" href="{{ asset('frontend/fonts/PlusJakartaSans/PlusJakartaSans-Bold.woff2') }}" crossorigin>

    <link rel="stylesheet" href="{{ asset('frontend/css/app.min.css') }}">
    <link rel="stylesheet" href="{{ asset('frontend/css/fontawesome.min.css') }}?v=3">
    <link rel="stylesheet" href="{{ asset('frontend/css/style.css') }}?v={{ file_exists(public_path('frontend/css/style.css')) ? filemtime(public_path('frontend/css/style.css')) : time() }}">
    <link rel="stylesheet" href="{{ asset('frontend/css/fonts.css') }}?v=3" media="print" onload="this.media='all'">
    <noscript><link rel="stylesheet" href="{{ asset('frontend/css/fonts.css') }}?v=3"></noscript>

    @yield('extra_css')
</head>

<body>

    <div class="page-preloader" id="page-preloader" role="status" aria-label="Page is loading">
        <div class="loading-container" aria-hidden="true">
            <div class="loading"></div>
            <img class="loading-icon" src="{{ asset('frontend/img/logo/logo-icon.svg') }}" alt="">
        </div>
    </div>
    <script>
        (function(){
            var p = document.getElementById('page-preloader');
            if(!p) return;
            var hide = function(){
                p.classList.add('is-hidden');
                setTimeout(function(){ p.style.display = 'none'; }, 160);
            };
            if(document.readyState !== 'loading') hide();
            else {
                document.addEventListener('DOMContentLoaded', hide, { once: true });
                setTimeout(hide, 220);
            }
        })();
    </script>

    <div class="th-menu-wrapper">
        <div class="th-menu-area text-center"><button class="th-menu-toggle"><i class="fal fa-times"></i></button>
            <div class="th-menu-content">

                <div class="mobile-logo">
                    <a href="{{ route('home') }}"><img src="{{ asset($cms['site_logo'] ?? 'frontend/img/logo/logo.svg') }}"
                            alt="{{ $cms['site_name'] ?? 'DoctorsInnElite' }}"></a>
                </div>

                <div class="th-mobile-menu">
                    <form action="{{ route('search') }}" method="GET" role="search" class="mobile-site-search mb-3 px-2">
                        <label for="mobileSearchInput" class="visually-hidden">Search website</label>
                        <div class="d-flex gap-2">
                            <input id="mobileSearchInput" type="search" name="q" value="{{ $searchQueryValue }}" maxlength="100" class="form-control" placeholder="Search courses, blogs, pages..." style="border-radius: 8px; font-size: 13px;">
                            <button type="submit" class="btn btn-primary btn-sm px-3" style="border-radius: 8px; font-size: 12px;">Search</button>
                        </div>
                    </form>
                    <ul>
                        <li><a href="{{ route('home') }}">Home</a></li>
                        <li><a href="{{ route('about') }}">About Us</a></li>
                        <li><a href="{{ route('course') }}">Courses</a></li>
                        <li><a href="{{ route('e-library') }}">E-Library</a></li>
                        <li><a href="{{ route('tests') }}">Practice Tests</a></li>
                        <li><a href="{{ route('blog') }}">Blog</a></li>
                        <li><a href="{{ route('faq') }}">FAQS</a></li>
                        <li><a href="{{ route('contact') }}">Contact Us</a></li>
                        @php
                            $loggedInUser = auth()->user() ?? session('user');
                        @endphp
                        @if ($loggedInUser)
                            <li><a href="{{ route('student.dashboard') }}" class="fw-bold" style="color: #5C32FF;"><i class="fa-solid fa-gauge-high me-2"></i> LMS Dashboard</a></li>
                            <li><a href="{{ route('student.settings') }}"><i class="fa-regular fa-user me-2"></i> Profile &amp; Settings</a></li>
                            <li>
                                <form method="POST" action="{{ route('logout') }}">
                                    @csrf
                                    <button type="submit" class="text-danger border-0 bg-transparent p-0 w-100 text-start">
                                        <i class="fa-solid fa-arrow-right-from-bracket me-2"></i> Logout
                                    </button>
                                </form>
                            </li>
                        @else
                            <li><a href="{{ route('login') }}">Login</a></li>
                            <li><a href="{{ route('register') }}">Register</a></li>
                        @endif
                    </ul>
                </div>

                <div class="th-mobile-menu-bottom">
                    <div class="contact-info-wrap">
                        <div class="contact-info"><i class="fa-regular fa-envelope"></i><a
                                href="mailto:{{ $cms['contact_email_1'] ?? 'info@doctorsinnelite.com' }}">{{ $cms['contact_email_1'] ?? 'info@doctorsinnelite.com' }}</a></div>
                        <div class="contact-info"><i class="fa-regular fa-phone"></i><a href="tel:{{ preg_replace('/[^0-9+]/', '', $cms['contact_phone_1'] ?? '+923001234567') }}">{{ $cms['contact_phone_1'] ?? '+92 300 1234567' }}</a></div>
                    </div>
                    <div class="th-social style4">
                        <a href="{{ $cms['facebook_url'] ?? 'https://www.facebook.com/' }}"><i class="fab fa-facebook-f"></i></a>
                        <a href="{{ $cms['twitter_url'] ?? 'https://www.twitter.com/' }}"><i class="fab fa-twitter"></i></a>
                        <a href="{{ $cms['linkedin_url'] ?? 'https://www.linkedin.com/' }}"><i class="fab fa-linkedin-in"></i></a>
                        <a href="{{ $cms['youtube_url'] ?? 'https://www.youtube.com/' }}"><i class="fab fa-youtube"></i></a>
                        <a href="{{ $cms['instagram_url'] ?? 'https://www.instagram.com/' }}"><i class="fab fa-instagram"></i></a>
                    </div>
                </div>

            </div>
        </div>
    </div>

    <header class="th-header header-default">
        <div class="sticky-wrapper">
            <div class="container-fluid px-3 px-xl-5" style="max-width: 1560px;">
                <div class="menu-area">
                    <div class="row align-items-center justify-content-between flex-nowrap">

                        <div class="col-auto flex-shrink-0">
                            <div class="header-logo">
                                <a href="{{ route('home') }}"><img src="{{ asset($cms['site_logo'] ?? 'frontend/img/logo/logo.svg') }}"
                                        alt="{{ $cms['site_name'] ?? 'DoctorsInnElite' }}"></a>
                            </div>
                        </div>

                        <div class="col-auto d-none d-xl-block">
                            <nav class="main-menu">
                                <ul>
                                    <li><a href="{{ route('home') }}">Home</a></li>
                                    <li><a href="{{ route('about') }}">About Us</a></li>
                                    <li><a href="{{ route('course') }}">Courses</a></li>
                                    <li><a href="{{ route('e-library') }}">E-Library</a></li>
                                    <li><a href="{{ route('tests') }}">Practice Tests</a></li>
                                    <li><a href="{{ route('contact') }}">Contact Us</a></li>
                                </ul>
                            </nav>
                        </div>

                        <div class="col-auto flex-shrink-0">
                            <div class="header-profile-wrap d-flex align-items-center gap-3">
                                <form action="{{ route('search') }}" method="GET" role="search" class="header-search-form d-none d-lg-flex align-items-center" style="margin: 0;">
                                    <label for="headerSearchInput" class="visually-hidden">Search website</label>
                                    <input id="headerSearchInput" type="search" name="q" value="{{ $searchQueryValue }}" maxlength="100" placeholder="Search courses, blogs..." aria-label="Search website"
                                        style="width: 190px; height: 38px; border: 1.5px solid #e2e8f0; border-radius: 8px 0 0 8px; padding: 0 10px; font-size: 12.5px; outline: none; background: #fff; color: #334155;">
                                    <button type="submit" aria-label="Search" style="height: 38px; border: 1.5px solid #5C32FF; border-left: 0; border-radius: 0 8px 8px 0; background: #5C32FF; color: #fff; font-size: 12px; font-weight: 600; padding: 0 12px; cursor: pointer;">Search</button>
                                </form>
                                @if ($currentUser)
                                    {{-- Authenticated Student Profile & Dropdown --}}
                                    @php
                                        $headerUnread = 0;
                                        if (!empty($currentUser->id)) {
                                            try {
                                                $headerUnread = app(\App\Services\StudentMetricsService::class)->unreadNotifications((int) $currentUser->id);
                                            } catch (\Throwable $e) {
                                                $headerUnread = 0;
                                            }
                                        }
                                    @endphp
                                    <div class="header-profile-controls d-inline-flex align-items-center" style="gap: 10px;">
                                        <a href="{{ route('notifications') }}" class="notification-btn" title="Notifications" style="width: 38px !important; height: 38px !important; min-width: 38px !important; border-radius: 50% !important; background-color: #ffffff !important; border: 1.5px solid #e2e8f0 !important; color: #475569 !important; display: inline-flex !important; align-items: center !important; justify-content: center !important; position: relative !important; text-decoration: none !important; box-shadow: 0 1px 3px rgba(0,0,0,0.05) !important;">
                                            <i class="fa-regular fa-bell" style="font-size: 15px !important; color: #475569 !important;"></i>
                                            @if ($headerUnread > 0)
                                                <span class="notification-dot" style="position: absolute !important; top: 8px !important; right: 9px !important; width: 7px !important; height: 7px !important; background-color: #ef4444 !important; border-radius: 50% !important; border: 1.5px solid #ffffff !important;"></span>
                                            @endif
                                        </a>

                                        {{-- Clickable Circular Profile Avatar (Strict 38px Pure Circle) --}}
                                        <div class="dropdown header-user-dropdown position-relative" style="display: inline-flex; align-items: center;">
                                            <button class="header-profile-avatar-btn" type="button" id="headerUserMenuBtn" data-bs-toggle="dropdown" aria-expanded="false" title="{{ $currentUserName }}" style="width: 38px !important; height: 38px !important; min-width: 38px !important; max-width: 38px !important; border-radius: 50% !important; background: transparent !important; border: none !important; padding: 0 !important; margin: 0 !important; outline: none !important; box-shadow: none !important; display: inline-flex !important; align-items: center !important; justify-content: center !important; cursor: pointer !important; overflow: hidden !important;">
                                                <img src="{{ asset($currentUserAvatar) }}" alt="{{ $currentUserName }}" class="header-avatar-circle" style="width: 38px !important; height: 38px !important; min-width: 38px !important; max-width: 38px !important; border-radius: 50% !important; object-fit: cover !important; border: 1.5px solid #e2e8f0 !important; display: block !important; box-shadow: 0 1px 3px rgba(0,0,0,0.05) !important;">
                                            </button>

                                            <!-- Dropdown Menu -->
                                            <ul class="dropdown-menu dropdown-menu-end header-profile-menu shadow-lg border-0" aria-labelledby="headerUserMenuBtn" style="background: #ffffff !important; border: 1px solid #e2e8f0 !important; border-radius: 14px !important; box-shadow: 0 12px 30px rgba(0,0,0,0.08) !important; min-width: 220px !important; padding: 8px !important;">
                                                <li class="header-dropdown-user-info">
                                                    <div class="user-info-name">{{ $currentUserName }}</div>
                                                    @if (!empty($currentUserEmail))
                                                        <div class="user-info-email">{{ $currentUserEmail }}</div>
                                                    @endif
                                                    <span class="user-info-badge">
                                                        <i class="fa-solid fa-circle-check me-1"></i> MDCAT Student
                                                    </span>
                                                </li>
                                                <li><hr class="dropdown-divider my-1"></li>
                                                <li>
                                                    <a href="{{ route('student.dashboard') }}" class="dropdown-item profile-menu-item">
                                                        <i class="fa-solid fa-gauge-high me-2 text-primary"></i>
                                                        <span>LMS Dashboard</span>
                                                    </a>
                                                </li>
                                                <li>
                                                    <a href="{{ route('student.settings') }}" class="dropdown-item profile-menu-item">
                                                        <i class="fa-regular fa-user me-2 text-info"></i>
                                                        <span>Profile</span>
                                                    </a>
                                                </li>
                                                <li><hr class="dropdown-divider my-1"></li>
                                                <li>
                                                    <form method="POST" action="{{ route('logout') }}">
                                                        @csrf
                                                        <button type="submit" class="dropdown-item profile-menu-item text-danger border-0 bg-transparent w-100 text-start">
                                                            <i class="fa-solid fa-arrow-right-from-bracket me-2 text-danger"></i>
                                                            <span>Logout</span>
                                                        </button>
                                                    </form>
                                                </li>
                                            </ul>
                                        </div>
                                    </div>
                                @else
                                    {{-- Guest / Unauthenticated Visitor View --}}
                                    <div class="header-auth-group">
                                        <a href="{{ route('login') }}" class="header-btn-login">Login</a>
                                        <a href="{{ route('register') }}" class="header-btn-register">Join Now</a>
                                    </div>
                                @endif

                                <button type="button" class="th-menu-toggle header-menu-toggle d-inline-flex d-xl-none"
                                    aria-label="Open navigation menu">
                                    <i class="fal fa-bars"></i>
                                </button>
                            </div>
                        </div>

                    </div>
                </div>
            </div>
        </div>
    </header>

    <div id="smooth-wrapper">
        <div id="smooth-content">
