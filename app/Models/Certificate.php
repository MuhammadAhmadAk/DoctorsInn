<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Certificate extends Model
{
    use HasFactory;

    public const STATUS_VALID = 'valid';
    public const STATUS_REVOKED = 'revoked';

    public const REASON_ACCOUNT_DELETED = 'account_deleted';

    protected $fillable = [
        'user_id',
        'course_id',
        'certificate_number',
        'student_name',
        'course_title',
        'completed_at',
        'issued_at',
        'status',
        'revoked_at',
        'revoked_reason',
        'revoked_by',
        'lectures_total',
        'lectures_completed',
    ];

    protected $casts = [
        'completed_at' => 'datetime',
        'issued_at' => 'datetime',
        'revoked_at' => 'datetime',
        'lectures_total' => 'integer',
        'lectures_completed' => 'integer',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function course()
    {
        return $this->belongsTo(Course::class);
    }

    public function revokedBy()
    {
        return $this->belongsTo(User::class, 'revoked_by');
    }

    public function isValid(): bool
    {
        return $this->status === self::STATUS_VALID && $this->revoked_at === null;
    }

    public function isRevoked(): bool
    {
        return ! $this->isValid();
    }

    public function statusLabel(): string
    {
        return $this->isValid() ? 'Valid' : 'Revoked';
    }
}
