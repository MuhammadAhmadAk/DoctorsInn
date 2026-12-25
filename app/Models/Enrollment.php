<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Enrollment extends Model
{
    public const STATUS_ACTIVE = 'active';
    public const STATUS_REVOKED = 'revoked';
    public const STATUS_EXPIRED = 'expired';

    protected $fillable = [
        'user_id', 'course_id', 'status', 'source', 'order_id',
        'enrolled_at', 'expires_at', 'notes',
    ];

    protected $casts = [
        'enrolled_at' => 'datetime',
        'expires_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * Active enrollments that have not expired.
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE)
            ->where(function (Builder $q) {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
            });
    }

    /**
     * Enrollments that are expired, including active rows whose expiry
     * timestamp has passed but has not yet been synchronized by the command.
     */
    public function scopeExpired(Builder $query): Builder
    {
        return $query->where(function (Builder $q) {
            $q->where('status', self::STATUS_EXPIRED)
                ->orWhere(function (Builder $stale) {
                    $stale->where('status', self::STATUS_ACTIVE)
                        ->whereNotNull('expires_at')
                        ->where('expires_at', '<=', now());
                });
        });
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE
            && ($this->expires_at === null || $this->expires_at->isFuture());
    }

    public function isExpired(): bool
    {
        if ($this->status === self::STATUS_EXPIRED) {
            return true;
        }

        return $this->status === self::STATUS_ACTIVE
            && $this->expires_at !== null
            && ! $this->expires_at->isFuture();
    }

    public function statusLabel(): string
    {
        if ($this->isActive()) {
            return 'Active';
        }

        if ($this->isExpired()) {
            return 'Expired';
        }

        if ($this->status === self::STATUS_REVOKED) {
            return 'Revoked';
        }

        return ucfirst((string) ($this->status ?: 'inactive'));
    }
}
