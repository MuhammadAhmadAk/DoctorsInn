<?php

return [
    /*
    | Staged admin 2FA enforcement:
    | - optional (default): enrolled admins must verify; unenrolled admins may sign in.
    | - required: every admin must enroll and verify before entering Admin Studio.
    | - disabled: 2FA challenge/enforcement is turned off platform-wide.
    */
    'enforcement' => env('ADMIN_2FA_ENFORCEMENT', 'optional'),

    'issuer' => env('ADMIN_2FA_ISSUER', 'DoctorsInn Admin'),

    'window' => 1,

    'recovery_codes_count' => 8,

    'pending_ttl_minutes' => 10,
];
