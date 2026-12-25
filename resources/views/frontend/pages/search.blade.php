@extends('frontend.layouts.main')

@section('title', 'Search | DoctorsInnElite')

@section('content')
    <div class="breadcumb-wrapper">
        <div class="container">
            <div class="row">
                <div class="col-lg-8">
                    <div class="breadcumb-content">
                        <h1 class="breadcumb-title">Search DoctorsInnElite</h1>
                        <ul class="breadcumb-menu">
                            <li><a href="{{ route('home') }}">Home</a></li>
                            <li>Search</li>
                        </ul>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <section class="space-top space-extra-bottom">
        <div class="container">
            <div class="row justify-content-center mb-4">
                <div class="col-lg-9">
                    <form action="{{ route('search') }}" method="GET" role="search">
                        <div class="d-flex gap-2 flex-wrap">
                            <label for="searchPageInput" class="visually-hidden">Search website</label>
                            <input id="searchPageInput" type="search" name="q" value="{{ $q }}" maxlength="100" required
                                class="form-control" placeholder="Search articles, courses, public pages and FAQs..."
                                style="flex: 1 1 240px; border-radius: 8px; height: 44px; font-size: 14px;">
                            <button type="submit" class="btn btn-primary px-4" style="border-radius: 8px; height: 44px; font-weight: 600;">Search</button>
                        </div>
                        <div class="small text-muted mt-2">Use 1 to 100 characters. Search is case-insensitive.</div>
                    </form>
                </div>
            </div>

            @if ($q !== '')
                <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3">
                    <p class="mb-0 text-muted">
                        <strong>{{ $total }}</strong> {{ Str::plural('result', $total) }} for
                        <strong>"{{ $q }}"</strong>
                    </p>
                    <a href="{{ route('search') }}" class="small">Clear search</a>
                </div>

                @forelse ($results as $result)
                    <article class="mb-3 p-3 p-md-4" style="border: 1px solid #E2E8F0; border-radius: 8px; background: #fff;">
                        <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                            <span class="badge" style="background: #F1F5F9; color: #5C32FF; border-radius: 8px; font-size: 11px;">{{ $result['type'] }}</span>
                            @if (!empty($result['meta']))
                                <span class="small text-muted">{{ $result['meta'] }}</span>
                            @endif
                        </div>
                        <h2 class="h5 mb-2">
                            <a href="{{ $result['url'] }}" style="color: #0F172A;">{{ $result['title'] }}</a>
                        </h2>
                        <p class="mb-3 text-muted">{{ $result['excerpt'] }}</p>
                        <a href="{{ $result['url'] }}" class="small fw-semibold">View result</a>
                    </article>
                @empty
                    <div class="text-center py-5" style="border: 1px solid #E2E8F0; border-radius: 8px; background: #fff;">
                        <h2 class="h5 mb-2">No results found for "{{ $q }}"</h2>
                        <p class="text-muted mb-4">Try a shorter keyword, check your spelling, or browse our popular sections below.</p>
                        <div class="d-flex justify-content-center gap-2 flex-wrap">
                            <a href="{{ route('course') }}" class="btn btn-sm btn-outline-primary" style="border-radius: 8px;">Courses</a>
                            <a href="{{ route('blog') }}" class="btn btn-sm btn-outline-primary" style="border-radius: 8px;">Blog</a>
                            <a href="{{ route('tests') }}" class="btn btn-sm btn-outline-primary" style="border-radius: 8px;">Practice Tests</a>
                            <a href="{{ route('faq') }}" class="btn btn-sm btn-outline-primary" style="border-radius: 8px;">FAQs</a>
                        </div>
                    </div>
                @endforelse

                @if ($paginator->hasPages())
                    <div class="d-flex justify-content-center mt-4">
                        {{ $paginator->links('pagination::bootstrap-5') }}
                    </div>
                @endif
            @else
                <div class="text-center py-5" style="border: 1px solid #E2E8F0; border-radius: 8px; background: #fff;">
                    <h2 class="h5 mb-2">What are you looking for?</h2>
                    <p class="text-muted mb-4">Search published articles, public courses, pages and FAQs. Private student and admin areas are not searchable.</p>
                    <div class="d-flex justify-content-center gap-2 flex-wrap">
                        <a href="{{ route('course') }}" class="btn btn-sm btn-outline-primary" style="border-radius: 8px;">Browse Courses</a>
                        <a href="{{ route('blog') }}" class="btn btn-sm btn-outline-primary" style="border-radius: 8px;">Read Blog</a>
                        <a href="{{ route('faq') }}" class="btn btn-sm btn-outline-primary" style="border-radius: 8px;">View FAQs</a>
                    </div>
                </div>
            @endif
        </div>
    </section>
@endsection
