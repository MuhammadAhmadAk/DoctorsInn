<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Certificate;
use App\Models\Course;
use App\Models\Role;
use App\Models\SiteContent;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery;
use RuntimeException;
use Tests\Concerns\RbacTestHelpers;
use Tests\TestCase;

class AuditCoverageTest extends TestCase
{
    use RefreshDatabase;
    use RbacTestHelpers;

    private function rawAuditJson(AuditLog $log): string
    {
        return (string) json_encode(DB::table('audit_logs')->where('id', $log->id)->first());
    }

    public function test_cms_and_settings_updates_are_audited_with_before_after_values(): void
    {
        $admin = $this->makeSuperAdmin(['email' => 'audit-cms-admin@example.com']);
        SiteContent::create([
            'section' => 'hero',
            'key' => 'hero_title',
            'label' => 'Hero Title',
            'type' => 'text',
            'value' => 'Old Headline',
        ]);
        SiteContent::create([
            'section' => 'general',
            'key' => 'site_name',
            'label' => 'Site Name',
            'type' => 'text',
            'value' => 'Old Site Name',
        ]);

        $this->adminSession($admin)
            ->post(route('admin.cms.section.update'), [
                'section' => 'hero',
                'values' => ['hero_title' => 'New Headline'],
            ])
            ->assertRedirect(route('admin.cms', ['tab' => 'hero']))
            ->assertSessionHas('success');

        $this->assertSame('New Headline', SiteContent::where('key', 'hero_title')->value('value'));
        $cmsLog = AuditLog::where('action', 'cms.section_updated')->firstOrFail();
        $this->assertSame($admin->id, (int) $cmsLog->actor_admin_id);
        $this->assertSame('CmsSection', $cmsLog->target_type);
        $this->assertSame(['hero_title' => 'Old Headline'], $cmsLog->before);
        $this->assertSame(['hero_title' => 'New Headline'], $cmsLog->after);
        $this->assertSame('hero', $cmsLog->metadata['section']);
        $this->assertSame(['hero_title'], $cmsLog->metadata['keys']);

        $this->adminSession($admin)
            ->post(route('admin.settings.save'), [
                'site_name' => 'DoctorsInn Elite Updated',
            ])
            ->assertRedirect(route('admin.settings'))
            ->assertSessionHas('success');

        $this->assertSame('DoctorsInn Elite Updated', SiteContent::where('key', 'site_name')->value('value'));
        $settingsLog = AuditLog::where('action', 'settings.updated')->firstOrFail();
        $this->assertSame($admin->id, (int) $settingsLog->actor_admin_id);
        $this->assertSame('SiteSettings', $settingsLog->target_type);
        $this->assertSame('Old Site Name', $settingsLog->before['site_name']);
        $this->assertSame('DoctorsInn Elite Updated', $settingsLog->after['site_name']);
    }

    public function test_role_deletion_requires_reassignment_and_audits_reassigned_users_atomically(): void
    {
        $admin = $this->makeSuperAdmin(['email' => 'audit-role-admin@example.com']);
        $role = $this->makeCustomRole('temp_support', ['students.view']);
        $member = $this->makeStaff('temp_support', ['email' => 'temp.support@example.com']);

        $this->adminSession($admin)
            ->delete(route('admin.roles.destroy', $role))
            ->assertSessionHasErrors('reassign_role');

        $this->assertNotNull($role->fresh());
        $this->assertSame('temp_support', $member->fresh()->role);
        $this->assertSame(0, AuditLog::whereIn('action', ['role.users_reassigned', 'role.deleted'])->count());

        $this->adminSession($admin)
            ->delete(route('admin.roles.destroy', $role), [
                'reassign_role' => 'staff',
            ])
            ->assertSessionHas('success');

        $this->assertNull($role->fresh());
        $this->assertSame('staff', $member->fresh()->role);

        $reassigned = AuditLog::where('action', 'role.users_reassigned')->firstOrFail();
        $this->assertSame($admin->id, (int) $reassigned->actor_admin_id);
        $this->assertSame('Role', $reassigned->target_type);
        $this->assertSame($role->id, (int) $reassigned->target_id);
        $this->assertSame('temp_support', $reassigned->before['role']);
        $this->assertSame('staff', $reassigned->after['role']);
        $this->assertSame([$member->id], $reassigned->after['user_ids']);
        $this->assertSame('staff', $reassigned->metadata['replacement_role']);
        $this->assertSame(1, $reassigned->metadata['reassigned_count']);

        $deleted = AuditLog::where('action', 'role.deleted')->firstOrFail();
        $this->assertSame($admin->id, (int) $deleted->actor_admin_id);
        $this->assertSame('Role', $deleted->target_type);
        $this->assertSame($role->id, (int) $deleted->target_id);
        $this->assertSame('temp_support', $deleted->before['key']);
        $this->assertSame(1, $deleted->metadata['reassigned_staff']);
        $this->assertSame('staff', $deleted->metadata['replacement_role']);
    }

    public function test_audit_write_failure_rolls_back_cms_settings_and_certificate_mutations(): void
    {
        $admin = $this->makeSuperAdmin(['email' => 'audit-fail-admin@example.com']);
        $student = User::factory()->create([
            'email' => 'audit-fail-student@example.com',
            'role' => 'student',
            'is_active' => true,
        ]);
        $course = $this->makeCourse('audit-fail-course', $admin->id);
        $certificate = Certificate::create([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'certificate_number' => 'DI-CERT-20261225-AUDITFAIL1',
            'student_name' => $student->name,
            'course_title' => $course->title,
            'completed_at' => now(),
            'issued_at' => now(),
            'status' => Certificate::STATUS_VALID,
            'lectures_total' => 1,
            'lectures_completed' => 1,
        ]);
        SiteContent::create([
            'section' => 'hero',
            'key' => 'hero_title',
            'label' => 'Hero Title',
            'type' => 'text',
            'value' => 'Unchanged Headline',
        ]);
        SiteContent::create([
            'section' => 'general',
            'key' => 'site_name',
            'label' => 'Site Name',
            'type' => 'text',
            'value' => 'Unchanged Site Name',
        ]);

        $failingAudit = Mockery::mock(AuditLogger::class);
        $failingAudit->shouldReceive('record')->andThrow(new RuntimeException('Simulated audit failure'));
        $this->app->instance(AuditLogger::class, $failingAudit);
        $this->withoutExceptionHandling();

        $attempt = function (string $uri, array $payload = []) use ($admin) {
            try {
                $this->adminSession($admin)->post($uri, $payload);
                $this->fail('Expected simulated audit failure for ' . $uri);
            } catch (RuntimeException $e) {
                $this->assertSame('Simulated audit failure', $e->getMessage());
            }
        };

        $attempt(route('admin.cms.section.update'), [
            'section' => 'hero',
            'values' => ['hero_title' => 'Audit Failed Headline'],
        ]);
        $this->assertSame('Unchanged Headline', SiteContent::where('key', 'hero_title')->value('value'));

        $attempt(route('admin.settings.save'), [
            'site_name' => 'Audit Failed Site Name',
        ]);
        $this->assertSame('Unchanged Site Name', SiteContent::where('key', 'site_name')->value('value'));

        $attempt(route('admin.certificates.revoke', $certificate), [
            'reason' => 'Should roll back',
        ]);
        $fresh = $certificate->fresh();
        $this->assertSame(Certificate::STATUS_VALID, $fresh->status);
        $this->assertNull($fresh->revoked_at);
        $this->assertNull($fresh->revoked_reason);

        $this->assertSame(0, AuditLog::count());
    }

    public function test_audit_logger_redacts_sensitive_keys_and_truncates_long_values(): void
    {
        $admin = $this->makeSuperAdmin(['email' => 'redact-admin@example.com']);
        $student = User::factory()->create([
            'email' => 'redact-student@example.com',
            'role' => 'student',
        ]);
        $longText = str_repeat('A', 1200);

        $log = app(AuditLogger::class)->recordFor($admin, 'security.redaction_probe', $student, [
            'password' => 'raw-password',
            'reset_code' => '123456',
            'nested' => [
                'api_token' => 'raw-token',
                'coupon_code' => 'SAVE90',
                'student_name' => 'Safe Name',
            ],
            'long_note' => $longText,
        ], [
            'access_token' => 'raw-access',
            'safe_flag' => true,
        ], [
            'webhook_secret' => 'raw-secret',
            'reset_code' => '654321',
            'coupon_code' => 'SAVE90',
            'safe_meta' => 'visible',
        ]);

        $log = $log->fresh();
        $this->assertSame('[REDACTED]', $log->before['password']);
        $this->assertSame('[REDACTED]', $log->before['reset_code']);
        $this->assertSame('[REDACTED]', $log->before['nested']['api_token']);
        $this->assertSame('[REDACTED]', $log->before['nested']['coupon_code']);
        $this->assertSame('Safe Name', $log->before['nested']['student_name']);
        $this->assertSame(str_repeat('A', 1000) . '…', $log->before['long_note']);
        $this->assertSame('[REDACTED]', $log->after['access_token']);
        $this->assertTrue($log->after['safe_flag']);
        $this->assertSame('[REDACTED]', $log->metadata['webhook_secret']);
        $this->assertSame('[REDACTED]', $log->metadata['reset_code']);
        $this->assertSame('[REDACTED]', $log->metadata['coupon_code']);
        $this->assertSame('visible', $log->metadata['safe_meta']);

        $raw = $this->rawAuditJson($log);
        foreach (['raw-password', '123456', 'raw-token', 'SAVE90', 'raw-access', 'raw-secret', '654321'] as $secret) {
            $this->assertStringNotContainsString($secret, $raw);
        }
    }
}
