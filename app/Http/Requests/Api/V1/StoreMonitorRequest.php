<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\MonitorType;
use App\Filament\App\Resources\Monitors\Schemas\MonitorForm;
use App\Models\ApiKey;
use App\Models\Workspace;
use App\Rules\AllowedMonitorTypes;
use App\Rules\PublicMonitorDestination;
use App\Rules\UniqueWorkspaceTarget;
use App\Services\Billing\EntitlementService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Creating a monitor over the API applies the same plan, destination and duplicate rules as the monitor form.
 * Port and DNS monitors need settings the form guides people through, so they are created in the app.
 */
class StoreMonitorRequest extends FormRequest
{
    /**
     * @var list<MonitorType>
     */
    public const API_TYPES = [MonitorType::Http, MonitorType::Keyword, MonitorType::Ping, MonitorType::Ssl, MonitorType::Domain, MonitorType::Heartbeat];

    public function authorize(): bool
    {
        return $this->apiKey()->role->canManageResources();
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $workspace = $this->workspace();
        $type = MonitorType::tryFrom((string) $this->input('type'));

        return [
            'name' => ['required', 'string', 'max:120'],
            'type' => [
                'required',
                Rule::in(array_map(fn (MonitorType $apiType): string => $apiType->value, self::API_TYPES)),
                new AllowedMonitorTypes(EntitlementService::allowedMonitorTypes($workspace)),
            ],
            'url' => [
                Rule::requiredIf($type?->usesUrl() ?? false),
                Rule::prohibitedIf($type !== null && ! $type->usesUrl()),
                'nullable', 'string', 'url:http,https', 'max:2048',
                new PublicMonitorDestination(isUrl: true),
                new UniqueWorkspaceTarget($workspace, UniqueWorkspaceTarget::MONITORS),
            ],
            'host' => [
                Rule::requiredIf($type?->usesHost() ?? false),
                Rule::prohibitedIf($type !== null && ! $type->usesHost()),
                'nullable', 'string', 'max:253',
                // A domain-expiry check looks the name up in WHOIS and never connects to it.
                ...($type === MonitorType::Domain ? [] : [new PublicMonitorDestination]),
                new UniqueWorkspaceTarget($workspace, UniqueWorkspaceTarget::MONITORS),
            ],
            'keyword' => [Rule::requiredIf($type === MonitorType::Keyword), 'nullable', 'string', 'max:255'],
            'interval_seconds' => ['sometimes', 'integer', Rule::in(array_keys($this->allowedIntervals($workspace)))],
            'expiry_threshold_days' => ['sometimes', 'integer', 'min:1', 'max:90'],
            'heartbeat_grace_seconds' => ['sometimes', 'integer', Rule::in(array_keys(MonitorForm::HEARTBEAT_GRACE_OPTIONS))],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'type.in' => 'The type must be one of: '.implode(', ', array_map(fn (MonitorType $apiType): string => $apiType->value, self::API_TYPES)).'. Create port and DNS monitors in the app.',
            'interval_seconds.in' => 'That interval is not included in your current plan. Allowed: '.implode(', ', array_keys($this->allowedIntervals($this->workspace()))).'.',
        ];
    }

    /**
     * The validated input as monitor attributes, with the form's defaults for anything left out.
     *
     * @return array<string, mixed>
     */
    public function monitorAttributes(): array
    {
        $type = MonitorType::from($this->validated('type'));
        $intervals = array_keys($this->allowedIntervals($this->workspace()));

        return array_filter([
            'workspace_id' => $this->workspace()->id,
            'name' => $this->validated('name'),
            'type' => $type,
            'url' => $this->validated('url'),
            'host' => $this->validated('host'),
            'keyword' => $this->validated('keyword'),
            'interval_seconds' => (int) $this->validated('interval_seconds', in_array(300, $intervals, true) ? 300 : min($intervals)),
            'expiry_threshold_days' => $type->isExpiryCheck() ? (int) $this->validated('expiry_threshold_days', 14) : null,
            'heartbeat_grace_seconds' => $type === MonitorType::Heartbeat ? (int) $this->validated('heartbeat_grace_seconds', 300) : null,
        ], fn (mixed $value): bool => $value !== null);
    }

    public function apiKey(): ApiKey
    {
        return $this->attributes->get('apiKey');
    }

    private function workspace(): Workspace
    {
        return $this->apiKey()->workspace;
    }

    /**
     * @return array<int, string>
     */
    private function allowedIntervals(Workspace $workspace): array
    {
        $minimumSeconds = EntitlementService::minMonitorIntervalSeconds($workspace);

        return array_filter(MonitorForm::INTERVAL_OPTIONS, fn (int $seconds): bool => $seconds >= $minimumSeconds, ARRAY_FILTER_USE_KEY);
    }
}
