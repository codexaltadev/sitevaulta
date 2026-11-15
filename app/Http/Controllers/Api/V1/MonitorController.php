<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\MonitorStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreMonitorRequest;
use App\Http\Resources\V1\MonitorResource;
use App\Models\ApiKey;
use App\Models\Monitor;
use App\Services\Billing\EntitlementService;
use App\Services\Security\AuditLogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * /api/v1/monitors: every key may list and read; Admin keys also create, pause and resume.
 * Only the key's own workspace is visible; a monitor of another workspace answers 404.
 */
class MonitorController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $monitors = $this->apiKey($request)->workspace->monitors()
            ->topLevel()
            ->with('children')
            ->when($request->query('status'), fn ($query, string $status) => $query->where('status', $status))
            ->orderBy('name')
            ->paginate(min(100, max(1, (int) $request->query('per_page', 25))));

        return MonitorResource::collection($monitors);
    }

    public function show(Request $request, string $monitorUuid): MonitorResource
    {
        return new MonitorResource($this->findMonitor($request, $monitorUuid)->load('children'));
    }

    public function store(StoreMonitorRequest $request): JsonResponse
    {
        $workspace = $request->apiKey()->workspace;

        if (! EntitlementService::canAddMonitor($workspace)) {
            return response()->json([
                'message' => 'Your plan allows '.EntitlementService::monitorLimit($workspace).' monitors, or the subscription is not active. Upgrade in Billing to add more.',
            ], 403);
        }

        $monitor = Monitor::query()->create($request->monitorAttributes());

        AuditLogService::log(
            event: 'monitor.created_via_api',
            auditable: $monitor,
            metadata: ['api_key' => $request->apiKey()->name],
            workspaceId: $workspace->id
        );

        return (new MonitorResource($monitor->refresh()))->response()->setStatusCode(201);
    }

    public function pause(Request $request, string $monitorUuid): MonitorResource
    {
        $monitor = $this->findManageableMonitor($request, $monitorUuid);
        $monitor->update(['status' => MonitorStatus::Paused]);

        return new MonitorResource($monitor);
    }

    public function resume(Request $request, string $monitorUuid): MonitorResource
    {
        $monitor = $this->findManageableMonitor($request, $monitorUuid);

        if ($monitor->status === MonitorStatus::Paused) {
            // Same as Resume in the app: checked again within a minute.
            $monitor->update(['status' => MonitorStatus::Pending, 'last_checked_at' => null]);
        }

        return new MonitorResource($monitor);
    }

    private function apiKey(Request $request): ApiKey
    {
        return $request->attributes->get('apiKey');
    }

    private function findMonitor(Request $request, string $monitorUuid): Monitor
    {
        return $this->apiKey($request)->workspace->monitors()->where('uuid', $monitorUuid)->firstOrFail();
    }

    private function findManageableMonitor(Request $request, string $monitorUuid): Monitor
    {
        abort_unless($this->apiKey($request)->role->canManageResources(), 403, 'This API key can only read. Create an Admin key to change monitors.');

        return $this->findMonitor($request, $monitorUuid);
    }
}
