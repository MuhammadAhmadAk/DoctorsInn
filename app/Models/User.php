<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'email',
        'google_id',
        'phone',
        'role',
        'permissions',
        'permission_denies',
        'data_scope',
        'is_active',
        'session_epoch',
        'deleted_at',
        'target_exam',
        'avatar',
        'password',
        'last_login_at',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
        'permissions' => 'array',
        'permission_denies' => 'array',
        'is_active' => 'boolean',
        'session_epoch' => 'integer',
        'deleted_at' => 'datetime',
        'last_login_at' => 'datetime',
    ];

    public function testAttempts()
    {
        return $this->hasMany(TestAttempt::class);
    }

    public function enrollments()
    {
        return $this->hasMany(Enrollment::class);
    }

    public function orders()
    {
        return $this->hasMany(Order::class);
    }

    public function certificates()
    {
        return $this->hasMany(\App\Models\Certificate::class);
    }

    public function salesAgent()
    {
        return $this->hasOne(\App\Models\SalesAgent::class);
    }

    public function twoFactorCredential()
    {
        return $this->hasOne(\App\Models\AdminTwoFactorCredential::class);
    }

    public function isDeletedAccount(): bool
    {
        return $this->deleted_at !== null;
    }

    public function isAccountActive(): bool
    {
        return $this->is_active !== false && ! $this->isDeletedAccount();
    }

    public function isStaff(): bool
    {
        return app(\App\Services\PermissionService::class)->isActiveStaffRole($this->role);
    }

    public function isAdminRole(): bool
    {
        return app(\App\Services\PermissionService::class)->isAdminRole($this->role);
    }

    public function hasAccessToCourse($courseId): bool
    {
        if (! $this->isAccountActive()) {
            return false;
        }

        if ($this->isAdminRole()) {
            return true;
        }

        return $this->enrollments()
            ->active()
            ->where('course_id', $courseId)
            ->exists();
    }

    /**
     * Mock tests and e-library resources remain open to students who have
     * never enrolled, preserving the legacy open-access behavior, but any
     * student with an enrollment history must hold a currently active one.
     */
    public function hasLearningAccess(): bool
    {
        if (! $this->isAccountActive()) {
            return false;
        }

        if ($this->isAdminRole()) {
            return true;
        }

        $enrollments = $this->enrollments();

        if (! (clone $enrollments)->exists()) {
            return true;
        }

        return $enrollments->active()->exists();
    }

    /**
     * @return array<int, int>
     */
    public function enrolledCourseIds(): array
    {
        return $this->enrollments()
            ->active()
            ->pluck('course_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }
}
