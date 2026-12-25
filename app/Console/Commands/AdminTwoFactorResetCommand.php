<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\AuditLogger;
use App\Services\PermissionService;
use App\Services\TwoFactorService;
use Illuminate\Console\Command;

class AdminTwoFactorResetCommand extends Command
{
    protected $signature = 'admin:2fa:reset {email : Admin account email address}';

    protected $description = 'Reset two-factor authentication for an admin account (break-glass recovery).';

    public function handle(TwoFactorService $twoFactor, AuditLogger $audit, PermissionService $rbac): int
    {
        $email = strtolower(trim((string) $this->argument('email')));
        $user = User::query()->where('email', $email)->first();

        if (! $user || $user->role === 'sales_agent' || ! $rbac->isActiveStaff($user)) {
            $this->error('No active staff account found for that email address.');

            return self::FAILURE;
        }

        $removed = $twoFactor->disable($user);
        $audit->recordFor(null, 'admin.2fa.reset_cli', $user, [], [
            'had_credential' => $removed,
        ], ['email' => $user->email]);

        $this->info($removed
            ? 'Two-factor authentication reset for ' . $user->email . '. They can sign in and enroll again.'
            : 'No two-factor credential existed for ' . $user->email . '.');

        return self::SUCCESS;
    }
}
