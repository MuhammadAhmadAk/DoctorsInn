@extends('frontend.layouts.main')

@section('title', '404 Page Not Found | DoctorsInnElite')

@section('content')
    <div class="breadcumb-wrapper">
        <div class="container">
            <div class="row">
                <div class="col-lg-7">
                    <div class="breadcumb-content">
                        <h1 class="breadcumb-title">Page Not Found</h1>
                        <ul class="breadcumb-menu">
                            <li><a href="{{ route('home') }}">Home</a></li>
                            <li>404</li>
                        </ul>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <section class="space-top space-extra-bottom">
        <div class="container">
            <div class="row justify-content-center">
                <div class="col-lg-8 text-center">
                    <div class="mb-3">
                        <span style="display: inline-block; padding: 8px 14px; border-radius: 8px; background: #F1F5F9; color: #5C32FF; font-weight: 700; font-size: 13px;">404</span>
                    </div>
                    <h2 class="mb-3">We couldn't find that page</h2>
                    <p class="text-muted mb-4">
                        The page may have been moved, removed, or the link may be incorrect. Try searching the site or return to the homepage.
                    </p>
                    <div class="d-flex justify-content-center gap-3 flex-wrap">
                        <a href="{{ route('home') }}" class="th-btn">Back to Home</a>
                        <a href="{{ route('course') }}" class="th-btn style-border">Browse Courses</a>
                        <a href="{{ route('blog') }}" class="th-btn style-border">Read Blog</a>
                    </div>
                </div>
            </div>
        </div>
    </section>
@endsection
