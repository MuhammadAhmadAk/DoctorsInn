@extends('frontend.layouts.main')

@section('title', 'Preview: ' . ($blog['title'] ?? 'Article') . ' | DoctorsInnElite')

@section('content')
    <div class="breadcumb-wrapper">
        <div class="container">
            <div class="row">
                <div class="col-lg-8">
                    <div class="breadcumb-content">
                        <h1 class="breadcumb-title">Preview: {{ $blog['title'] ?? 'Article' }}</h1>
                        <ul class="breadcumb-menu">
                            <li><a href="{{ route('admin.blogs') }}">Admin Blog</a></li>
                            <li>Preview</li>
                        </ul>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <section class="th-blog-wrapper blog-details space-top space-extra-bottom">
        <div class="container">
            <div class="alert alert-warning d-flex align-items-center justify-content-between flex-wrap gap-2" style="border-radius: 8px;">
                <span><strong>Preview mode</strong> — status: {{ ucfirst($blog['status'] ?? 'draft') }}. This article is not necessarily public.</span>
                <a href="{{ route('admin.blogs.edit', $blog['slug']) }}" class="btn btn-sm btn-outline-dark" style="border-radius: 8px;">Back to Edit</a>
            </div>

            <div class="row justify-content-center">
                <div class="col-xxl-8 col-lg-9">
                    <article class="th-blog blog-single">
                        @if (!empty($blog['detail_image']) || !empty($blog['image']))
                            <div class="blog-img mb-4">
                                <img src="{{ url($blog['detail_image'] ?? $blog['image']) }}" alt="{{ $blog['title'] ?? 'Article preview' }}" style="width: 100%; border-radius: 8px;">
                            </div>
                        @endif
                        <div class="blog-content">
                            <div class="blog-meta mb-3">
                                <span>{{ $blog['category'] ?? 'General' }}</span>
                                @if (!empty($blog['read_time']))
                                    <span class="ms-3">{{ $blog['read_time'] }}</span>
                                @endif
                                @if (!empty($blog['published_at_display']))
                                    <span class="ms-3">{{ $blog['published_at_display'] }}</span>
                                @endif
                            </div>
                            <h2 class="blog-title mb-3">{{ $blog['title'] ?? 'Untitled article' }}</h2>
                            @if (!empty($blog['short_description']))
                                <p class="blog-details-lead-para"><strong>{{ $blog['short_description'] }}</strong></p>
                            @endif
                            @foreach (($blog['content'] ?? []) as $paragraph)
                                <p class="blog-details-lead-para">{{ $paragraph }}</p>
                            @endforeach

                            @if (!empty($blog['tags']))
                                <div class="mt-4">
                                    <strong>Tags:</strong>
                                    @foreach ($blog['tags'] as $tag)
                                        <span class="me-2">#{{ $tag }}</span>
                                    @endforeach
                                </div>
                            @endif

                            @if (!empty($blog['author']['name']))
                                <div class="mt-4 p-3" style="border: 1px solid #E2E8F0; border-radius: 8px;">
                                    <strong>{{ $blog['author']['name'] }}</strong>
                                    @if (!empty($blog['author']['designation']))
                                        <span class="text-muted"> — {{ $blog['author']['designation'] }}</span>
                                    @endif
                                    @if (!empty($blog['author']['bio']))
                                        <p class="mb-0 mt-2 text-muted">{{ $blog['author']['bio'] }}</p>
                                    @endif
                                </div>
                            @endif
                        </div>
                    </article>
                </div>
            </div>
        </div>
    </section>
@endsection
