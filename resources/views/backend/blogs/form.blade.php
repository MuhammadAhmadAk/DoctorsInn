@extends('backend.layouts.master')

@section('title', $isEdit ? 'Edit Blog Article' : 'Write New Blog Article')

@section('content')
@php
    $author = is_array($blog?->author) ? $blog->author : [];
    $contentText = $isEdit && is_array($blog?->content) ? implode("\n\n", $blog->content) : old('content');
    $tagsText = is_array($blog?->tags) ? implode(', ', $blog->tags) : '';
    $statusValue = old('status', $isEdit ? ($blog->status ?: 'draft') : 'draft');
    $publishedAtValue = old('published_at', $isEdit && $blog?->published_at ? $blog->published_at->format('Y-m-d\TH:i') : '');
@endphp

<div class="page-header">
    <div>
        <h1 class="page-title">{{ $isEdit ? 'Edit Blog Article' : 'Write New Blog Article' }}</h1>
        <p class="page-subtitle">{{ $isEdit ? 'Update content, publishing state, featured image and SEO metadata.' : 'Save as draft, schedule or publish immediately.' }}</p>
    </div>
    <div class="page-actions">
        <a href="{{ route('admin.blogs') }}" class="btn-adm btn-adm-outline">
            <i class="fa-solid fa-arrow-left"></i>
            <span>Back to Articles</span>
        </a>
        @if ($isEdit)
            <a href="{{ route('admin.blogs.preview', $blog->slug) }}" target="_blank" class="btn-adm btn-adm-outline">
                <i class="fa-solid fa-eye"></i>
                <span>Preview</span>
            </a>
        @endif
    </div>
</div>

@if($errors->any())
<div class="alert alert-danger py-2 px-3 mb-3 border-0 rounded-3" style="font-size: 12.5px;">
    <ul class="mb-0 ps-3">
        @foreach($errors->all() as $error)
            <li>{{ $error }}</li>
        @endforeach
    </ul>
</div>
@endif

<form action="{{ $isEdit ? route('admin.blogs.update', $blog->slug) : route('admin.blogs.store') }}" method="POST" enctype="multipart/form-data">
    @csrf
    @if ($isEdit)
        @method('PUT')
    @else
        <input type="hidden" name="_blog_form" value="create">
    @endif

    <div class="row g-4">
        <div class="col-lg-8">
            <div class="adm-card mb-4">
                <div class="adm-card-header">
                    <h2 class="adm-card-title"><i class="fa-solid fa-pen-nib text-primary"></i> Article Content</h2>
                </div>
                <div class="adm-card-body">
                    <div class="row g-3">
                        <div class="col-md-8">
                            <label class="form-label small fw-bold" for="blogTitle">Title</label>
                            <input id="blogTitle" type="text" name="title" class="form-control" required maxlength="255" value="{{ old('title', $blog?->title) }}" placeholder="e.g. How to Score 185+ in MDCAT 2026">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-bold" for="blogSlug">URL Slug</label>
                            <input id="blogSlug" type="text" name="slug" class="form-control" maxlength="160" value="{{ old('slug', $blog?->slug) }}" placeholder="auto-generated-from-title">
                            <div class="small text-muted mt-1" style="font-size: 11px;">Unique, URL-safe. Changing it creates a 301 redirect from the old URL.</div>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-bold" for="blogCategory">Category</label>
                            <input id="blogCategory" type="text" name="category" class="form-control" required maxlength="80" value="{{ old('category', $blog?->category ?? 'MDCAT Preparation') }}">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-bold" for="blogReadTime">Read Time</label>
                            <input id="blogReadTime" type="text" name="read_time" class="form-control" maxlength="50" value="{{ old('read_time', $blog?->read_time ?? '5 min read') }}">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-bold" for="blogTags">Tags (comma separated)</label>
                            <input id="blogTags" type="text" name="tags" class="form-control" value="{{ old('tags', $tagsText) }}" placeholder="MDCAT, Preparation">
                        </div>
                        <div class="col-12">
                            <label class="form-label small fw-bold" for="blogContent">Article Content</label>
                            <textarea id="blogContent" name="content" rows="12" class="form-control" placeholder="Write paragraphs separated by blank lines or new lines...">{{ old('content', $contentText) }}</textarea>
                            <div class="small text-muted mt-1" style="font-size: 11px;">Plain text or simple HTML is accepted; unsafe tags are stripped on save and all output is escaped on the public site.</div>
                        </div>
                        <div class="col-12">
                            <label class="form-label small fw-bold" for="blogSummary">Short Summary / Excerpt</label>
                            <textarea id="blogSummary" name="short_description" rows="3" class="form-control" maxlength="1000">{{ old('short_description', $blog?->short_description) }}</textarea>
                        </div>
                    </div>
                </div>
            </div>

            <div class="adm-card mb-4">
                <div class="adm-card-header">
                    <h2 class="adm-card-title"><i class="fa-solid fa-magnifying-glass text-primary"></i> SEO Metadata</h2>
                </div>
                <div class="adm-card-body">
                    <div class="row g-3">
                        <div class="col-12">
                            <label class="form-label small fw-bold" for="blogSeoTitle">SEO Title</label>
                            <input id="blogSeoTitle" type="text" name="seo_title" class="form-control" maxlength="255" value="{{ old('seo_title', $blog?->seo_title) }}" placeholder="Defaults to article title | DoctorsInnElite">
                        </div>
                        <div class="col-12">
                            <label class="form-label small fw-bold" for="blogMetaDescription">Meta Description</label>
                            <textarea id="blogMetaDescription" name="meta_description" rows="2" class="form-control" maxlength="500" placeholder="Defaults to the short summary">{{ old('meta_description', $blog?->meta_description) }}</textarea>
                        </div>
                        <div class="col-12">
                            <label class="form-label small fw-bold" for="blogCanonical">Canonical URL (optional)</label>
                            <input id="blogCanonical" type="url" name="canonical_url" class="form-control" maxlength="2048" value="{{ old('canonical_url', $blog?->canonical_url) }}" placeholder="https://example.com/blog/article-slug">
                            <div class="small text-muted mt-1" style="font-size: 11px;">Leave empty to use the article's own public URL.</div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="col-lg-4">
            <div class="adm-card mb-4">
                <div class="adm-card-header">
                    <h2 class="adm-card-title"><i class="fa-solid fa-paper-plane text-primary"></i> Publishing</h2>
                </div>
                <div class="adm-card-body">
                    <div class="mb-3">
                        <label class="form-label small fw-bold" for="blogStatus">Status</label>
                        <select id="blogStatus" name="status" class="form-select">
                            @foreach (['draft' => 'Draft (not public)', 'published' => 'Published (live)', 'scheduled' => 'Scheduled', 'archived' => 'Archived'] as $value => $label)
                                <option value="{{ $value }}" {{ $statusValue === $value ? 'selected' : '' }}>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-bold" for="blogPublishedAt">Publication Date (for scheduled posts)</label>
                        <input id="blogPublishedAt" type="datetime-local" name="published_at" class="form-control" value="{{ $publishedAtValue }}">
                        <div class="small text-muted mt-1" style="font-size: 11px;">Required and must be in the future when status is Scheduled.</div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-bold" for="blogSortOrder">Sort Order</label>
                        <input id="blogSortOrder" type="number" name="sort_order" min="0" class="form-control" value="{{ old('sort_order', $blog?->sort_order ?? 0) }}">
                    </div>
                    <button type="submit" class="btn-adm btn-adm-primary w-100">
                        <i class="fa-solid fa-floppy-disk"></i>
                        <span>{{ $isEdit ? 'Save Changes' : 'Save Article' }}</span>
                    </button>
                </div>
            </div>

            <div class="adm-card mb-4">
                <div class="adm-card-header">
                    <h2 class="adm-card-title"><i class="fa-solid fa-image text-primary"></i> Featured Image</h2>
                </div>
                <div class="adm-card-body">
                    @if ($isEdit && $blog?->image)
                        <div class="mb-2">
                            <img src="{{ asset($blog->image) }}" alt="Current featured image" style="width: 100%; max-height: 180px; object-fit: cover; border-radius: 8px; border: 1px solid #E2E8F0;">
                        </div>
                        <div class="small text-muted mb-2" style="font-size: 11px;">Current image is preserved unless a new file is uploaded.</div>
                    @endif
                    <label class="form-label small fw-bold" for="blogImageFile">Upload New Image</label>
                    <input id="blogImageFile" type="file" name="image_file" accept="image/jpeg,image/png,image/webp,image/gif,image/avif" class="form-control">
                    <div class="small text-muted mt-1" style="font-size: 11px;">JPEG, PNG, WebP, GIF or AVIF up to 8 MB. Optimized on upload.</div>
                </div>
            </div>

            <div class="adm-card">
                <div class="adm-card-header">
                    <h2 class="adm-card-title"><i class="fa-solid fa-user-pen text-primary"></i> Author Information</h2>
                </div>
                <div class="adm-card-body">
                    <div class="mb-3">
                        <label class="form-label small fw-bold" for="blogAuthorName">Author Name</label>
                        <input id="blogAuthorName" type="text" name="author_name" class="form-control" maxlength="120" value="{{ old('author_name', $author['name'] ?? 'DoctorsInn Academic Team') }}">
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-bold" for="blogAuthorDesignation">Designation</label>
                        <input id="blogAuthorDesignation" type="text" name="author_designation" class="form-control" maxlength="120" value="{{ old('author_designation', $author['designation'] ?? 'Senior Medical Mentors') }}">
                    </div>
                    <div class="mb-0">
                        <label class="form-label small fw-bold" for="blogAuthorBio">Short Bio</label>
                        <textarea id="blogAuthorBio" name="author_bio" rows="3" class="form-control" maxlength="500">{{ old('author_bio', $author['bio'] ?? '') }}</textarea>
                    </div>
                </div>
            </div>
        </div>
    </div>
</form>
@endsection
