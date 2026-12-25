<?php

namespace Tests\Feature;

use App\Models\Announcement;
use App\Models\AuditLog;
use App\Models\Role;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use LogicException;
use Tests\Concerns\RbacTestHelpers;
use Tests\TestCase;

class AdminAuditLogTest extends TestCase
{
    use RefreshDatabase;
    use RbacTestHelpers;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function makeLog(array $attributes = []): AuditLog
    {
        return AuditLog::create(array_merge([
            'actor_admin_id' => null,
            'actor_name' => 'System',
            'actor_email' => null,
            'action' => 'test.event',
            'target_type' => null,
            'target_id' => null,
            'ip_address' => '203.0.113.10',
            'user_agent' => 'AuditTestAgent/1.0',
            'before' => null,
            'after' => null,
            'metadata' => null,
            'created_at' => now(),
        ], $attributes));
    }

    public function test_audit_records_are_append_only_and_not_mutable_through_ui(): void
    {
        $log = $this->makeLog([
            'action' => 'announcement.published',
            'target_type' => 'Announcement',
            'target_id' => 42,
            'before' => ['status' => 'draft'],
            'after' => ['status' => 'published'],
            'metadata' => ['title' => 'Immutable record'],
        ]);

        try {
            $log->update(['action' => 'tampered.action']);
            $this->fail('Expected audit log update to throw LogicException.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('append-only', $e->getMessage());
        }

        try {
            $log->delete();
            $this->fail('Expected audit log delete to throw LogicException.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('append-only', $e->getMessage());
        }

        $fresh = AuditLog::findOrFail($log->id);
        $this->assertSame('announcement.published', $fresh->action);
        $this->assertSame(['status' => 'draft'], $fresh->before);
        $this->assertSame(['status' => 'published'], $fresh->after);
        $this->assertSame(['title' => 'Immutable record'], $fresh->metadata);
        $this->assertNull($fresh->updated_at);

        $mutationRoutes = collect(app('router')->getRoutes())->filter(function ($route) {
            return str_starts_with($route->uri(), 'admin/audit-logs')
                && count(array_intersect($route->methods(), ['POST', 'PUT', 'PATCH', 'DELETE'])) > 0;
        });
        $this->assertCount(0, $mutationRoutes);
    }

    public function test_audit_logger_redacts_secrets_truncates_and_records_actor_target_and_request_context(): void
    {
        $admin = $this->makeSuperAdmin(['name' => 'Audit Admin', 'email' => 'audit.admin@example.com']);
        $student = User::factory()->create([
            'name' => 'Audit Target Student',
            'email' => 'audit.target@example.com',
            'role' => 'student',
            'is_active' => true,
            'password' => Hash::make('password'),
        ]);

        $this->adminSession($admin);
        $logger = app(AuditLogger::class);

        $long = str_repeat('x', 1200);
        $log = $logger->record(
            'test.redaction',
            $student,
            [
                'status' => 'active',
                'password' => 'super-secret-password-123',
                'nested' => [
                    'api_token' => 'api-key-value-xyz',
                    'readable' => 'kept',
                    'deep' => ['recovery_codes' => ['RECOVERY-AAAA-BBBB']],
                ],
                'safe_number' => 7,
            ],
            [
                'otp' => '654321',
                'authorization' => 'Bearer token-secret-abc',
                'note' => $long,
                'object_value' => new \stdClass(),
            ],
            [
                'cookie' => 'session-cookie-value',
                'webhook_secret' => 'whsec_123456',
                'safe' => 'visible-meta',
            ]
        );

        $this->assertNotNull($log);
        $fresh = AuditLog::findOrFail($log->id);

        $this->assertSame($admin->id, $fresh->actor_admin_id);
        $this->assertSame('Audit Admin', $fresh->actor_name);
        $this->assertSame('audit.admin@example.com', $fresh->actor_email);
        $this->assertSame('User', $fresh->target_type);
        $this->assertSame($student->id, $fresh->target_id);
        $this->assertNotNull($fresh->ip_address);
        $this->assertNotNull($fresh->user_agent);
        $this->assertNotNull($fresh->created_at);

        $this->assertSame('active', $fresh->before['status']);
        $this->assertSame('[REDACTED]', $fresh->before['password']);
        $this->assertSame('[REDACTED]', $fresh->before['nested']['api_token']);
        $this->assertSame('kept', $fresh->before['nested']['readable']);
        $this->assertSame('[REDACTED]', $fresh->before['nested']['deep']['recovery_codes']);
        $this->assertSame(7, $fresh->before['safe_number']);

        $this->assertSame('[REDACTED]', $fresh->after['otp']);
        $this->assertSame('[REDACTED]', $fresh->after['authorization']);
        $this->assertSame('[OBJECT]', $fresh->after['object_value']);
        $this->assertSame(1001, mb_strlen($fresh->after['note']));
        $this->assertStringEndsWith('…', $fresh->after['note']);

        $this->assertSame('[REDACTED]', $fresh->metadata['cookie']);
        $this->assertSame('[REDACTED]', $fresh->metadata['webhook_secret']);
        $this->assertSame('visible-meta', $fresh->metadata['safe']);

        $raw = json_encode(DB::table('audit_logs')->where('id', $log->id)->first());
        foreach ([
            'super-secret-password-123',
            'api-key-value-xyz',
            'RECOVERY-AAAA-BBBB',
            '654321',
            'token-secret-abc',
            'session-cookie-value',
            'whsec_123456',
        ] as $secret) {
            $this->assertStringNotContainsString($secret, $raw);
        }

        $arrayTarget = $logger->record('test.array_target', ['type' => 'Role', 'id' => 9]);
        $this->assertDatabaseHas('audit_logs', [
            'id' => $arrayTarget->id,
            'target_type' => 'Role',
            'target_id' => 9,
        ]);

        $stringTarget = $logger->record('test.string_target', 'Reports');
        $this->assertDatabaseHas('audit_logs', [
            'id' => $stringTarget->id,
            'target_type' => 'Reports',
            'target_id' => null,
        ]);
    }

    public function test_successful_actions_are_recorded_with_request_context_and_failed_actions_are_not(): void
    {
        $admin = $this->makeSuperAdmin([
            'name' => 'Trail Admin',
            'email' => 'trail.admin@example.com',
            'password' => Hash::make('CorrectPass!123'),
        ]);

        $this->post(route('admin.login.submit'), [
            'email' => $admin->email,
            'password' => 'WrongPassword!999',
        ])->assertSessionHas('error');

        $failed = AuditLog::where('action', 'admin.login_failed')->firstOrFail();
        $this->assertNull($failed->actor_admin_id);
        $this->assertSame(['email' => $admin->email], $failed->metadata);
        $this->assertSame(0, AuditLog::where('action', 'admin.login')->count());
        $rawFailed = json_encode(DB::table('audit_logs')->where('id', $failed->id)->first());
        $this->assertStringNotContainsString('WrongPassword!999', $rawFailed);

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.77'])
            ->withHeaders(['User-Agent' => 'TrailBrowser/2.0'])
            ->post(route('admin.login.submit'), [
                'email' => $admin->email,
                'password' => 'CorrectPass!123',
            ])
            ->assertRedirect(route('admin.dashboard'));

        $login = AuditLog::where('action', 'admin.login')->firstOrFail();
        $this->assertSame($admin->id, $login->actor_admin_id);
        $this->assertSame('Trail Admin', $login->actor_name);
        $this->assertSame('User', $login->target_type);
        $this->assertSame($admin->id, $login->target_id);
        $this->assertSame('203.0.113.77', $login->ip_address);
        $this->assertSame('TrailBrowser/2.0', $login->user_agent);
        $this->assertSame(['two_factor' => false], $login->after);
        $this->assertStringNotContainsString('CorrectPass!123', json_encode(DB::table('audit_logs')->where('id', $login->id)->first()));

        $this->post(route('admin.logout'))->assertRedirect(route('admin.login'));
        $logout = AuditLog::where('action', 'admin.logout')->firstOrFail();
        $this->assertSame($admin->id, $logout->actor_admin_id);
        $this->assertSame($admin->id, $logout->target_id);

        $sessionAdmin = $this->makeSuperAdmin([
            'name' => 'Announcement Auditor',
            'email' => 'announcement.auditor@example.com',
        ]);

        $beforeCount = AuditLog::where('action', 'announcement.created')->count();
        $this->adminSession($sessionAdmin)
            ->post(route('admin.announcements.store'), [
                'title' => '',
                'content' => '',
                'audience_type' => 'all',
                'status' => 'draft',
            ])
            ->assertSessionHasErrors(['title', 'content']);
        $this->assertSame($beforeCount, AuditLog::where('action', 'announcement.created')->count());

        $this->adminSession($sessionAdmin)
            ->withServerVariables(['REMOTE_ADDR' => '198.51.100.23'])
            ->withHeaders(['User-Agent' => 'AuditPanel/3.1'])
            ->post(route('admin.announcements.store'), [
                'title' => 'Audited announcement',
                'content' => 'Safe content body',
                'audience_type' => 'all',
                'status' => 'draft',
                'publish_date' => now()->toDateTimeString(),
            ])
            ->assertRedirect(route('admin.announcements'))
            ->assertSessionHas('success');

        $announcement = Announcement::where('title', 'Audited announcement')->firstOrFail();
        $createdLog = AuditLog::where('action', 'announcement.created')->latest('id')->firstOrFail();
        $this->assertSame($sessionAdmin->id, $createdLog->actor_admin_id);
        $this->assertSame('Announcement', $createdLog->target_type);
        $this->assertSame($announcement->id, $createdLog->target_id);
        $this->assertSame('198.51.100.23', $createdLog->ip_address);
        $this->assertSame('AuditPanel/3.1', $createdLog->user_agent);
        $this->assertSame('Audited announcement', $createdLog->after['title']);
        $this->assertSame(['title' => 'Audited announcement'], $createdLog->metadata);

        $this->adminSession($sessionAdmin)
            ->post(route('admin.roles.store'), [
                'name' => 'QA Custom Role',
                'key' => 'qa_custom_role',
                'description' => 'Created for audit coverage',
                'permissions' => ['announcements.view'],
                'data_scope' => 'all',
                'is_active' => 1,
            ])
            ->assertRedirect(route('admin.roles'))
            ->assertSessionHas('success');

        $role = Role::where('key', 'qa_custom_role')->firstOrFail();
        $roleLog = AuditLog::where('action', 'role.created')->where('target_id', $role->id)->firstOrFail();
        $this->assertSame($sessionAdmin->id, $roleLog->actor_admin_id);
        $this->assertSame('Role', $roleLog->target_type);
        $this->assertSame('qa_custom_role', $roleLog->after['key']);
        $this->assertContains('announcements.view', $roleLog->after['permissions']);

        $roleCount = AuditLog::where('action', 'role.created')->count();
        $this->adminSession($sessionAdmin)
            ->post(route('admin.roles.store'), [
                'name' => '',
                'key' => 'invalid key with spaces',
                'permissions' => ['*'],
            ])
            ->assertSessionHasErrors();
        $this->assertSame($roleCount, AuditLog::where('action', 'role.created')->count());
    }

    public function test_audit_index_filters_paginates_detail_and_enforces_scope_and_permission(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-25 12:00:00'));
        $admin = $this->makeSuperAdmin(['name' => 'Senior Auditor', 'email' => 'senior@example.com']);
        $other = $this->makeSuperAdmin(['name' => 'Second Auditor', 'email' => 'second@example.com']);

        $a = $this->makeLog([
            'actor_admin_id' => $admin->id,
            'actor_name' => $admin->name,
            'actor_email' => $admin->email,
            'action' => 'announcement.created',
            'target_type' => 'Announcement',
            'target_id' => 5,
            'metadata' => ['title' => 'Filter target alpha'],
            'created_at' => now()->subDays(2),
        ]);
        $b = $this->makeLog([
            'actor_admin_id' => $other->id,
            'actor_name' => $other->name,
            'actor_email' => $other->email,
            'action' => 'student.deactivated',
            'target_type' => 'User',
            'target_id' => 9,
            'created_at' => now()->subDays(1),
        ]);
        $c = $this->makeLog([
            'actor_admin_id' => $admin->id,
            'actor_name' => $admin->name,
            'actor_email' => $admin->email,
            'action' => 'role.updated',
            'target_type' => 'Role',
            'target_id' => 3,
            'metadata' => ['safe-note' => 'role-meta-value'],
            'created_at' => now()->subHours(1),
        ]);
        $d = $this->makeLog([
            'actor_admin_id' => $admin->id,
            'actor_name' => $admin->name,
            'actor_email' => $admin->email,
            'action' => 'announcement.published',
            'target_type' => 'Announcement',
            'target_id' => 5,
            'created_at' => now()->subDays(4),
        ]);

        $ids = fn ($response) => $response->viewData('logs')->getCollection()->pluck('id')->all();

        $list = $this->adminSession($admin)->get(route('admin.audit-logs'));
        $list->assertOk()
            ->assertSee('Audit Logs')
            ->assertSee('Append-only')
            ->assertSee('announcement.created')
            ->assertSee('student.deactivated')
            ->assertSee('role.updated');
        $this->assertEqualsCanonicalizing([$a->id, $b->id, $c->id, $d->id], $ids($list));

        $cases = [
            [['search' => 'student.deactivated'], [$b->id]],
            [['search' => 'Senior Auditor'], [$a->id, $c->id, $d->id]],
            [['search' => 'second@example.com'], [$b->id]],
            [['search' => 'User'], [$b->id]],
            [['action' => 'role.updated'], [$c->id]],
            [['action' => 'announcement.*'], [$a->id, $d->id]],
            [['actor' => $admin->id], [$a->id, $c->id, $d->id]],
            [['target_type' => 'User'], [$b->id]],
            [['target_type' => 'Announcement', 'target_id' => '5'], [$a->id, $d->id]],
            [
                ['date_from' => now()->subDays(3)->toDateString(), 'date_to' => now()->subDays(1)->toDateString()],
                [$a->id, $b->id],
            ],
        ];

        foreach ($cases as [$params, $expected]) {
            $response = $this->adminSession($admin)->get(route('admin.audit-logs', $params));
            $response->assertOk();
            $this->assertEqualsCanonicalizing(
                $expected,
                $ids($response),
                'Failed asserting audit filter result for ' . json_encode($params)
            );
        }

        $detail = $this->adminSession($admin)->get(route('admin.audit-logs.show', $c));
        $detail->assertOk()
            ->assertSee('Audit Record')
            ->assertSee('role.updated')
            ->assertSee('Senior Auditor')
            ->assertSee('senior@example.com')
            ->assertSee('Role')
            ->assertSee('#3')
            ->assertSee('203.0.113.10')
            ->assertSee('AuditTestAgent/1.0')
            ->assertSee('role-meta-value')
            ->assertSee('Read-only');

        $this->makeCustomRole('audit_owner', ['audit_logs.view'], ['data_scope' => 'own']);
        $owner = $this->makeStaff('audit_owner', ['name' => 'Scoped Auditor', 'email' => 'scoped.auditor@example.com']);
        $ownLog = $this->makeLog([
            'actor_admin_id' => $owner->id,
            'actor_name' => $owner->name,
            'actor_email' => $owner->email,
            'action' => 'student.activated',
            'target_type' => 'User',
            'target_id' => 21,
        ]);

        $ownerList = $this->adminSession($owner)->get(route('admin.audit-logs'));
        $ownerList->assertOk()
            ->assertSee('student.activated')
            ->assertDontSee('role.updated')
            ->assertDontSee('announcement.created');
        $this->assertSame([$ownLog->id], $ids($ownerList));

        $this->adminSession($owner)
            ->get(route('admin.audit-logs.show', $ownLog))
            ->assertOk()
            ->assertSee('student.activated');
        $this->adminSession($owner)
            ->get(route('admin.audit-logs.show', $a))
            ->assertForbidden();

        $this->makeCustomRole('no_audit', ['announcements.view'], ['data_scope' => 'all']);
        $denied = $this->makeStaff('no_audit', ['name' => 'No Audit']);
        $this->adminSession($denied)
            ->get(route('admin.audit-logs'))
            ->assertRedirect(route('admin.dashboard'))
            ->assertSessionHas('error');
        $this->adminSession($denied)
            ->get(route('admin.audit-logs.show', $a))
            ->assertRedirect(route('admin.dashboard'))
            ->assertSessionHas('error');

        for ($i = 1; $i <= 20; $i++) {
            $this->makeLog([
                'actor_admin_id' => $other->id,
                'actor_name' => $other->name,
                'actor_email' => $other->email,
                'action' => 'page.event',
                'created_at' => now()->subMinutes($i),
            ]);
        }

        $pageOne = $this->adminSession($admin)->get(route('admin.audit-logs'));
        $pageOne->assertOk();
        $this->assertSame(25, $pageOne->viewData('logs')->total());
        $this->assertCount(20, $ids($pageOne));

        $pageTwo = $this->adminSession($admin)->get(route('admin.audit-logs', ['page' => 2]));
        $pageTwo->assertOk();
        $this->assertCount(5, $ids($pageTwo));

        $this->flushSession();
        $this->get(route('admin.audit-logs'))->assertRedirect(route('admin.login'));
        $this->get(route('admin.audit-logs.show', $a))->assertRedirect(route('admin.login'));
    }
}
