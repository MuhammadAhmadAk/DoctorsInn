<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Admin Studio permission modules
    |--------------------------------------------------------------------------
    | Every protected admin action maps to "<module>.<action>". The permission
    | matrix in the Staff Access UI, the role editor and route middleware are
    | all generated from this single definition, so adding a module or action
    | here is enough to make it available across the whole RBAC system.
    */
    'modules' => [
        'cms' => [
            'label' => 'Website CMS',
            'description' => 'Homepage content, instructors, testimonials and FAQs.',
            'actions' => [
                'view' => 'View CMS',
                'edit' => 'Edit content & media',
                'delete' => 'Delete items',
            ],
        ],
        'courses' => [
            'label' => 'Courses & Lectures',
            'description' => 'Courses, curriculum, lecture videos and student reviews.',
            'actions' => [
                'view' => 'View courses & reviews',
                'create' => 'Create courses',
                'edit' => 'Edit courses, upload lectures & handouts',
                'delete' => 'Delete courses, lectures & reviews',
                'approve' => 'Approve or reject reviews',
            ],
        ],
        'tests' => [
            'label' => 'Mock Tests & MCQ Bank',
            'description' => 'Mock tests and their question banks.',
            'actions' => [
                'view' => 'View tests & MCQs',
                'create' => 'Create tests',
                'edit' => 'Edit tests & add/edit MCQs',
                'delete' => 'Delete tests & MCQs',
            ],
        ],
        'library' => [
            'label' => 'E-Library',
            'description' => 'Study guides, past papers and downloadable resources.',
            'actions' => [
                'view' => 'View resources',
                'create' => 'Upload resources',
                'edit' => 'Edit resources',
                'delete' => 'Delete resources',
            ],
        ],
        'blogs' => [
            'label' => 'Blogs',
            'description' => 'Blog articles and medical insights.',
            'actions' => [
                'view' => 'View blogs',
                'create' => 'Create blogs',
                'edit' => 'Edit blogs',
                'delete' => 'Delete blogs',
            ],
        ],
        'students' => [
            'label' => 'Students',
            'description' => 'Student directory and progress overview.',
            'actions' => [
                'view' => 'View students',
            ],
        ],
        'enrollments' => [
            'label' => 'Enrollments & Payments',
            'description' => 'Manual enrollments, revokes, restores and payment orders.',
            'actions' => [
                'view' => 'View enrollments & orders',
                'create' => 'Grant manual enrollment',
                'revoke' => 'Revoke enrollment',
                'restore' => 'Restore enrollment',
            ],
        ],
        'settings' => [
            'label' => 'Site Settings',
            'description' => 'Platform contact and site settings.',
            'actions' => [
                'view' => 'View settings',
                'edit' => 'Update settings',
            ],
        ],
        'staff' => [
            'label' => 'Staff Access',
            'description' => 'Staff accounts, individual overrides and account status.',
            'actions' => [
                'view' => 'View staff accounts',
                'create' => 'Create staff accounts',
                'edit' => 'Edit staff accounts & overrides',
                'delete' => 'Remove staff accounts',
            ],
        ],
        'roles' => [
            'label' => 'Roles & Permissions',
            'description' => 'Custom roles, permission matrix and role lifecycle.',
            'actions' => [
                'view' => 'View roles & permission matrix',
                'create' => 'Create & duplicate roles',
                'edit' => 'Edit, activate & deactivate roles',
                'delete' => 'Delete custom roles',
            ],
        ],
        'sales_agents' => [
            'label' => 'Sales Agents',
            'description' => 'Sales agent accounts, commission rates and performance profiles.',
            'actions' => [
                'view' => 'View agents & performance',
                'create' => 'Create sales agents',
                'edit' => 'Edit agent profiles & commission rates',
                'activate' => 'Activate / deactivate agents',
            ],
        ],
        'coupons' => [
            'label' => 'Coupons & Discounts',
            'description' => 'Coupon codes, discount rules, validity and usage limits.',
            'actions' => [
                'view' => 'View coupons',
                'manage' => 'Create, edit & deactivate coupons',
            ],
        ],
        'sales_reports' => [
            'label' => 'Sales Reports',
            'description' => 'Agent-wise sales, coupon usage, collected revenue and commission summaries.',
            'actions' => [
                'view' => 'View sales reports',
            ],
        ],
        'commissions' => [
            'label' => 'Commissions & Payouts',
            'description' => 'Commission review, approval, rejection, payout recording and reversals.',
            'actions' => [
                'view' => 'View commissions & payout history',
                'approve' => 'Approve / reject commissions',
                'payout' => 'Process & record payouts',
                'reverse' => 'Reverse commissions',
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Action columns used by the generated permission matrix
    |--------------------------------------------------------------------------
    */
    'action_columns' => [
        'view' => 'View',
        'create' => 'Create',
        'edit' => 'Edit',
        'delete' => 'Delete',
        'approve' => 'Approve',
        'revoke' => 'Revoke',
        'restore' => 'Restore',
        'activate' => 'Activate',
        'manage' => 'Manage',
        'payout' => 'Payout',
        'reverse' => 'Reverse',
    ],

    /*
    |--------------------------------------------------------------------------
    | System roles (protected)
    |--------------------------------------------------------------------------
    | System roles cannot be deleted or deactivated. Super Admin bypasses every
    | permission check. Administrator receives every currently defined
    | permission ("*"). Instructor and Staff keep the original section access
    | expanded to granular actions.
    */
    'system_roles' => [
        'super_admin' => [
            'name' => 'Super Admin',
            'description' => 'Unrestricted platform owner. Bypasses all permission checks and is protected from removal.',
            'permissions' => ['*'],
            'data_scope' => 'all',
            'is_critical' => true,
        ],
        'admin' => [
            'name' => 'Administrator',
            'description' => 'Full access to every Admin Studio module except protected Super Admin accounts.',
            'permissions' => ['*'],
            'data_scope' => 'all',
            'is_critical' => true,
        ],
        'instructor' => [
            'name' => 'Instructor',
            'description' => 'Default teaching role: courses, mock tests and enrollments.',
            'permissions' => [
                'courses.view', 'courses.create', 'courses.edit', 'courses.delete', 'courses.approve',
                'tests.view', 'tests.create', 'tests.edit', 'tests.delete',
                'enrollments.view', 'enrollments.create', 'enrollments.revoke', 'enrollments.restore',
            ],
            'data_scope' => 'all',
            'is_critical' => false,
        ],
        'staff' => [
            'name' => 'Staff',
            'description' => 'Default support role: students, enrollments and e-library.',
            'permissions' => [
                'students.view',
                'enrollments.view', 'enrollments.create', 'enrollments.revoke', 'enrollments.restore',
                'library.view', 'library.create', 'library.edit', 'library.delete',
            ],
            'data_scope' => 'all',
            'is_critical' => false,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Data-level scopes
    |--------------------------------------------------------------------------
    | "all" sees every record. "own" restricts owned content modules (courses,
    | tests, e-library, blogs, lectures, reviews and enrollments tied to owned
    | courses) to records created by the staff member. The service also accepts
    | legacy "assigned"/"restricted" values conservatively (no access) so the
    | model can grow without weakening security.
    */
    'data_scopes' => [
        'all' => 'All records',
        'own' => 'Own records only',
    ],
];
