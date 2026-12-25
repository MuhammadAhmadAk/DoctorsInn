<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

class AuditLogger
{
    protected const SENSITIVE_KEY_FRAGMENTS = [
        'password', 'passcode', 'secret', 'token', 'otp', 'totp', 'recovery',
        'reset_code', 'coupon_code', 'authorization', 'cookie', 'api_key', 'apikey',
        'access_key', 'client_secret', 'private_key', 'card', 'cvv', 'cvc', 'pin',
        'gateway_key', 'webhook_secret', 'session_id',
    ];

    public function __construct(protected PermissionService $rbac)
    {
    }

    public function record(
        string $action,
        $target = null,
        array $before = [],
        array $after = [],
        array $metadata = []
    ): ?AuditLog {
        return $this->recordFor($this->rbac->actingAdmin(), $action, $target, $before, $after, $metadata);
    }

    public function recordFor(
        ?User $actor,
        string $action,
        $target = null,
        array $before = [],
        array $after = [],
        array $metadata = [],
        ?Request $request = null
    ): ?AuditLog {
        $request = $request ?: request();
        [$targetType, $targetId] = $this->targetInfo($target);

        return AuditLog::create([
            'actor_admin_id' => $actor?->id,
            'actor_name' => $actor?->name,
            'actor_email' => $actor?->email,
            'action' => $action,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'ip_address' => $request?->ip(),
            'user_agent' => $request?->userAgent() ? mb_substr((string) $request->userAgent(), 0, 500) : null,
            'before' => $this->redact($before) ?: null,
            'after' => $this->redact($after) ?: null,
            'metadata' => $this->redact($metadata) ?: null,
            'created_at' => now(),
        ]);
    }

    /**
     * Recursively remove secrets and credential-like values before storing.
     */
    public function redact(array $payload): array
    {
        $clean = [];

        foreach ($payload as $key => $value) {
            if (is_string($key) && $this->isSensitiveKey($key)) {
                $clean[$key] = '[REDACTED]';
                continue;
            }

            if (is_array($value)) {
                $clean[$key] = $this->redact($value);
                continue;
            }

            if (is_object($value)) {
                $clean[$key] = '[OBJECT]';
                continue;
            }

            if (is_string($value) && mb_strlen($value) > 1000) {
                $clean[$key] = mb_substr($value, 0, 1000) . '…';
                continue;
            }

            $clean[$key] = $value;
        }

        return $clean;
    }

    protected function isSensitiveKey(string $key): bool
    {
        $normalized = strtolower($key);

        foreach (self::SENSITIVE_KEY_FRAGMENTS as $fragment) {
            if (str_contains($normalized, $fragment)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{0: ?string, 1: ?int}
     */
    protected function targetInfo($target): array
    {
        if ($target instanceof Model) {
            return [class_basename($target), (int) $target->getKey()];
        }

        if (is_array($target)) {
            return [
                isset($target['type']) ? (string) $target['type'] : null,
                isset($target['id']) ? (int) $target['id'] : null,
            ];
        }

        if (is_string($target) && $target !== '') {
            return [$target, null];
        }

        return [null, null];
    }
}
