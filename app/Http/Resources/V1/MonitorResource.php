<?php

namespace App\Http\Resources\V1;

use App\Enums\MonitorType;
use App\Models\Monitor;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A monitor as the public API shows it: identified by its UUID, never by the internal id.
 *
 * @mixin Monitor
 */
class MonitorResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->uuid,
            'name' => $this->name,
            'type' => $this->type->value,
            'target' => $this->type->usesUrl() ? $this->url : $this->host,
            'keyword' => $this->when($this->type === MonitorType::Keyword, $this->keyword),
            'status' => $this->status->value,
            'interval_seconds' => $this->interval_seconds,
            'last_checked_at' => $this->last_checked_at?->toIso8601String(),
            'last_status_changed_at' => $this->last_status_changed_at?->toIso8601String(),
            'last_response_time_ms' => $this->last_response_time_ms,
            'last_error' => $this->last_error,
            'expires_at' => $this->when($this->type->isExpiryCheck(), fn (): ?string => $this->expires_at?->toIso8601String()),
            'heartbeat_url' => $this->when($this->type === MonitorType::Heartbeat, fn (): ?string => $this->heartbeatUrl()),
            'checks' => self::collection($this->whenLoaded('children')),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
