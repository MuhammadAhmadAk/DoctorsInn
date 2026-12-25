<?php

namespace App\Models;

use App\Models\Concerns\ClearsSiteCache;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Blog extends Model
{
    use ClearsSiteCache;

    public const STATUS_DRAFT = 'draft';
    public const STATUS_PUBLISHED = 'published';
    public const STATUS_SCHEDULED = 'scheduled';
    public const STATUS_ARCHIVED = 'archived';

    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_PUBLISHED,
        self::STATUS_SCHEDULED,
        self::STATUS_ARCHIVED,
    ];

    protected $fillable = [
        'slug', 'title', 'category', 'short_description', 'content', 'image',
        'author', 'tags', 'read_time', 'date_day', 'date_month', 'date_year',
        'is_published', 'status', 'published_at', 'archived_at',
        'seo_title', 'meta_description', 'canonical_url',
        'sort_order', 'created_by',
    ];

    protected $attributes = [
        'status' => self::STATUS_PUBLISHED,
    ];

    protected $casts = [
        'content' => 'array',
        'author' => 'array',
        'tags' => 'array',
        'is_published' => 'boolean',
        'published_at' => 'datetime',
        'archived_at' => 'datetime',
    ];

    public function scopePubliclyVisible(Builder $query): Builder
    {
        return $query
            ->where('is_published', true)
            ->whereIn('status', [self::STATUS_PUBLISHED, self::STATUS_SCHEDULED])
            ->where(function (Builder $q) {
                $q->where(function (Builder $published) {
                    $published->where('status', self::STATUS_PUBLISHED)
                        ->where(function (Builder $date) {
                            $date->whereNull('published_at')->orWhere('published_at', '<=', now());
                        });
                })->orWhere(function (Builder $scheduled) {
                    $scheduled->where('status', self::STATUS_SCHEDULED)
                        ->whereNotNull('published_at')
                        ->where('published_at', '<=', now());
                });
            });
    }

    public function isPubliclyVisible(): bool
    {
        if (! $this->is_published) {
            return false;
        }

        if (! in_array($this->status ?? self::STATUS_PUBLISHED, [self::STATUS_PUBLISHED, self::STATUS_SCHEDULED], true)) {
            return false;
        }

        if (($this->status ?? self::STATUS_PUBLISHED) === self::STATUS_SCHEDULED) {
            return $this->published_at !== null && $this->published_at->lte(now());
        }

        return $this->published_at === null || $this->published_at->lte(now());
    }

    public function effectiveStatus(): string
    {
        if (($this->status ?? self::STATUS_PUBLISHED) === self::STATUS_ARCHIVED) {
            return self::STATUS_ARCHIVED;
        }

        if (($this->status ?? self::STATUS_PUBLISHED) === self::STATUS_SCHEDULED) {
            if ($this->published_at === null) {
                return self::STATUS_DRAFT;
            }

            return $this->published_at->isFuture() ? self::STATUS_SCHEDULED : self::STATUS_PUBLISHED;
        }

        if ($this->is_published && $this->published_at && $this->published_at->isFuture()) {
            return self::STATUS_SCHEDULED;
        }

        if ($this->is_published && ($this->status ?? self::STATUS_PUBLISHED) === self::STATUS_PUBLISHED) {
            return self::STATUS_PUBLISHED;
        }

        return self::STATUS_DRAFT;
    }

    public function authorName(): string
    {
        $author = is_array($this->author) ? $this->author : [];

        return trim((string) ($author['name'] ?? '')) ?: 'DoctorsInn Academic Team';
    }

    public function toFrontendArray(): array
    {
        $rawContent = $this->content;
        if (is_string($rawContent) && $rawContent !== '') {
            $rawContent = preg_split("/\r\n|\n|\r/", trim($rawContent)) ?: [$rawContent];
        }

        $author = is_array($this->author) ? $this->author : [];
        $author = array_merge([
            'name' => 'DoctorsInn Academic Team',
            'designation' => 'Senior Medical Mentors',
            'image' => 'frontend/img/blog/blog-author.jpg',
            'bio' => 'DoctorsInn provides high-yield MDCAT, NUMS & AMC entry test preparation, comprehensive mock series, and personalized mentorship across Pakistan.',
        ], $author);

        $publishedDate = $this->published_at ?? $this->created_at;

        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'title' => $this->title,
            'category' => $this->category,
            'short_description' => $this->short_description,
            'content' => is_array($rawContent) ? array_values(array_filter($rawContent)) : [],
            'image' => $this->image ?: 'frontend/img/blog/blog_1_1.jpg',
            'detail_image' => $this->image ?: 'frontend/img/blog/blog_1_1.jpg',
            'author' => $author,
            'tags' => is_array($this->tags) ? $this->tags : [],
            'read_time' => $this->read_time,
            'date_day' => $this->date_day ?: ($publishedDate ? $publishedDate->format('d') : date('d')),
            'date_month' => $this->date_month ?: ($publishedDate ? $publishedDate->format('M') : date('M')),
            'date_year' => $this->date_year ?: ($publishedDate ? $publishedDate->format('Y') : date('Y')),
            'status' => $this->effectiveStatus(),
            'is_published' => (bool) $this->is_published,
            'published_at' => $this->published_at?->toIso8601String(),
            'published_at_display' => $this->published_at?->format('M d, Y H:i'),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'archived_at' => $this->archived_at?->toIso8601String(),
            'seo_title' => $this->seo_title,
            'meta_description' => $this->meta_description,
            'canonical_url' => $this->canonical_url,
            'created_by' => $this->created_by,
        ];
    }
}
