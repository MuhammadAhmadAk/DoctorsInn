<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AdminTwoFactorCredential extends Model
{
    protected $fillable = [
        'user_id', 'secret', 'recovery_codes', 'confirmed_at',
        'last_used_at', 'last_used_step',
    ];

    protected $casts = [
        'secret' => 'encrypted',
        'recovery_codes' => 'array',
        'confirmed_at' => 'datetime',
        'last_used_at' => 'datetime',
        'last_used_step' => 'integer',
    ];

    protected $hidden = ['secret', 'recovery_codes'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isConfirmed(): bool
    {
        return $this->confirmed_at !== null;
    }
}
