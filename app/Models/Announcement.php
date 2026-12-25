<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Announcement extends Model
{
    public const STATUS_DRAFT = 'draft';
    public const STATUS_SCHEDULED = 'scheduled';
    public const STATUS_PUBLISHED = 'published';
    public const STATUS_ARCHIVED = 'archived';

    public const AUDIENCE_ALL = 'all';
    public const AUDIENCE_COURSE = 'course';

    protected $fillable = [
        'title', 'content', 'audience_type', 'course_id', 'status',
        'published_at', 'expires_at', 'created_by', 'updated_by',
    ];

    protected $casts = [
        'published_at' => 'datetime',
        'expires_at' => 'datetime',
    ];

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function reads(): HasMany
    {
        return $this->hasMany(AnnouncementRead::class);
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function isFuture(): bool
    {
        return $this->status === self::STATUS_SCHEDULED
            || ($this->published_at !== null && $this->published_at->isFuture());
    }

    public function isVisibleToStudents(): bool
    {
        return $this->status === self::STATUS_PUBLISHED
            && $this->published_at !== null
            && ! $this->published_at->isFuture()
            && ! $this->isExpired();
    }

    public function effectiveStatus(): string
    {
        if ($this->status === self::STATUS_ARCHIVED) {
            return self::STATUS_ARCHIVED;
        }

        if ($this->status === self::STATUS_DRAFT) {
            return self::STATUS_DRAFT;
        }

        if ($this->status === self::STATUS_SCHEDULED || $this->isFuture()) {
            return self::STATUS_SCHEDULED;
        }

        if ($this->isExpired()) {
            return 'expired';
        }

        return self::STATUS_PUBLISHED;
    }

    public function statusLabel(): string
    {
        return match ($this->effectiveStatus()) {
            self::STATUS_DRAFT => 'Draft',
            self::STATUS_SCHEDULED => 'Scheduled',
            self::STATUS_PUBLISHED => 'Published',
            self::STATUS_ARCHIVED => 'Archived',
            'expired' => 'Expired',
            default => ucfirst((string) $this->status),
        };
    }

    public function statusBadgeClass(): string
    {
        return match ($this->effectiveStatus()) {
            self::STATUS_PUBLISHED => 'adm-badge-success',
            self::STATUS_SCHEDULED => 'adm-badge-primary',
            self::STATUS_DRAFT => 'adm-badge-warning',
            self::STATUS_ARCHIVED, 'expired' => 'adm-badge-light',
            default => 'adm-badge-light',
        };
    }

    public function audienceLabel(): string
    {
        if ($this->audience_type === self::AUDIENCE_COURSE) {
            return 'Course: ' . ($this->course?->title ?: 'Deleted course');
        }

        return 'All students';
    }

    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        $now = now();
        $activeCourseIds = $user->enrollments()
            ->active()
            ->pluck('course_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return $query
            ->where('status', self::STATUS_PUBLISHED)
            ->whereNotNull('published_at')
            ->where('published_at', '<=', $now)
            ->where(function (Builder $q) use ($now) {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', $now);
            })
            ->where(function (Builder $q) use ($activeCourseIds) {
                $q->where('audience_type', self::AUDIENCE_ALL);
                if (! empty($activeCourseIds)) {
                    $q->orWhere(function (Builder $courseScope) use ($activeCourseIds) {
                        $courseScope->where('audience_type', self::AUDIENCE_COURSE)
                            ->whereIn('course_id', $activeCourseIds);
                    });
                }
            });
    }
}
