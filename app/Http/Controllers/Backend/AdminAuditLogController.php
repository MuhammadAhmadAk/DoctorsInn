<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\PermissionService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class AdminAuditLogController extends Controller
{
    public function __construct(protected PermissionService $rbac)
    {
    }

    protected function scopedQuery()
    {
        $actor = $this->rbac->actingAdmin();
        $query = AuditLog::query();

        if (! $actor) {
            return $query->whereRaw('1 = 0');
        }

        if (! $this->rbac->hasFullDataScope($actor)) {
            $query->where('actor_admin_id', $actor->id);
        }

        return $query;
    }

    public function index(Request $request)
    {
        $query = $this->scopedQuery()->with('actor');

        $search = trim((string) $request->query('search', ''));
        $action = trim((string) $request->query('action', ''));
        $actorId = (int) $request->query('actor', 0);
        $targetType = trim((string) $request->query('target_type', ''));
        $targetId = trim((string) $request->query('target_id', ''));
        $dateFrom = trim((string) $request->query('date_from', ''));
        $dateTo = trim((string) $request->query('date_to', ''));

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('action', 'like', '%' . $search . '%')
                    ->orWhere('actor_name', 'like', '%' . $search . '%')
                    ->orWhere('actor_email', 'like', '%' . $search . '%')
                    ->orWhere('target_type', 'like', '%' . $search . '%')
                    ->orWhere('target_id', 'like', '%' . $search . '%');
            });
        }

        if ($action !== '') {
            if (str_ends_with($action, '*')) {
                $query->where('action', 'like', rtrim($action, '*') . '%');
            } else {
                $query->where('action', $action);
            }
        }

        if ($actorId > 0) {
            $query->where('actor_admin_id', $actorId);
        }

        if ($targetType !== '') {
            $query->where('target_type', $targetType);
        }

        if ($targetId !== '') {
            $query->where('target_id', $targetId);
        }

        if ($dateFrom !== '' && strtotime($dateFrom) !== false) {
            $query->whereDate('created_at', '>=', Carbon::parse($dateFrom)->toDateString());
        } else {
            $dateFrom = '';
        }

        if ($dateTo !== '' && strtotime($dateTo) !== false) {
            $query->whereDate('created_at', '<=', Carbon::parse($dateTo)->toDateString());
        } else {
            $dateTo = '';
        }

        $logs = $query->latest('created_at')->latest('id')->paginate(20)->withQueryString();

        $actions = (clone $this->scopedQuery())->distinct()->orderBy('action')->pluck('action')->all();
        $targetTypes = (clone $this->scopedQuery())->whereNotNull('target_type')->distinct()->orderBy('target_type')->pluck('target_type')->all();
        $actorIds = (clone $this->scopedQuery())->whereNotNull('actor_admin_id')->distinct()->pluck('actor_admin_id');
        $actors = User::query()
            ->whereIn('id', $actorIds)
            ->orderBy('name')
            ->get(['id', 'name', 'email']);

        return view('backend.audit-logs.index', compact(
            'logs',
            'actions',
            'targetTypes',
            'actors',
            'search',
            'action',
            'actorId',
            'targetType',
            'targetId',
            'dateFrom',
            'dateTo'
        ));
    }

    public function show(AuditLog $auditLog)
    {
        $actor = $this->rbac->actingAdmin();
        abort_unless($actor, 403);

        if (! $this->rbac->hasFullDataScope($actor) && (int) $auditLog->actor_admin_id !== (int) $actor->id) {
            abort(403, 'You do not have access to this audit record.');
        }

        $auditLog->loadMissing('actor');

        return view('backend.audit-logs.show', compact('auditLog'));
    }
}
