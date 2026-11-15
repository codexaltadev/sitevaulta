<?php

namespace Tests\Feature;

use App\Enums\BillingCycle;
use App\Enums\MonitorStatus;
use App\Enums\MonitorType;
use App\Enums\PaymentGateway;
use App\Enums\SubscriptionStatus;
use App\Enums\WorkspaceRole;
use App\Filament\App\Pages\ManageApiKeys;
use App\Models\ApiKey;
use App\Models\Monitor;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Monitoring\NetworkProbe;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PublicApiMonitorsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Workspace $workspace;

    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $this->workspace = Workspace::create(['name' => 'Acme', 'slug' => 'acme', 'owner_id' => $this->owner->id, 'billing_currency' => 'BDT', 'timezone' => 'UTC']);
        $this->workspace->members()->attach($this->owner->id, ['role' => 'owner']);
        $this->plan = Plan::create(['code' => 'api-test', 'name' => 'Test', 'max_monitors' => 20, 'min_monitor_interval_seconds' => 300, 'features' => []]);
        Subscription::create([
            'workspace_id' => $this->workspace->id,
            'plan_id' => $this->plan->id,
            'status' => SubscriptionStatus::Trialing,
            'billing_cycle' => BillingCycle::Trial,
            'gateway' => PaymentGateway::None,
            'trial_starts_at' => now()->utc(),
            'trial_ends_at' => now()->utc()->addDays(7),
        ]);
        $this->mock(NetworkProbe::class, function (MockInterface $mock): void {
            $mock->shouldReceive('resolveIps')->andReturnUsing(fn (string $host): array => $host === '127.0.0.1' ? ['127.0.0.1'] : ['93.184.216.34']);
        });
    }

    private function tokenFor(WorkspaceRole $role, ?Workspace $workspace = null): string
    {
        return ApiKey::issue($workspace ?? $this->workspace, 'Test key', $role)[1];
    }

    /**
     * @return array<string, array{string|null}>
     */
    public static function badTokens(): array
    {
        return [
            'no token' => [null],
            'unknown token' => ['svk_'.str_repeat('x', 40)],
            'revoked token' => ['revoked'],
        ];
    }

    #[DataProvider('badTokens')]
    public function test_a_request_without_a_valid_api_key_is_refused(?string $token): void
    {
        if ($token === 'revoked') {
            [$apiKey, $token] = ApiKey::issue($this->workspace, 'Old key', WorkspaceRole::Admin);
            $apiKey->update(['revoked_at' => now()]);
        }

        $this->withToken((string) $token)
            ->getJson('/api/v1/monitors')
            ->assertUnauthorized()
            ->assertJson(['message' => 'Missing, unknown or revoked API key.']);
    }

    public function test_a_key_lists_only_the_main_monitors_of_its_own_workspace_with_their_checks(): void
    {
        $monitor = Monitor::factory()->create(['workspace_id' => $this->workspace->id, 'name' => 'Shop']);
        $subCheck = Monitor::factory()->create(['workspace_id' => $this->workspace->id, 'parent_id' => $monitor->id, 'type' => MonitorType::Ssl, 'host' => 'shop.example', 'url' => null, 'name' => 'Shop · SSL']);
        Monitor::factory()->create(['name' => 'Someone else']);

        $this->withToken($this->tokenFor(WorkspaceRole::Viewer))
            ->getJson('/api/v1/monitors')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $monitor->uuid)
            ->assertJsonPath('data.0.checks.0.id', $subCheck->uuid);
    }

    public function test_a_monitor_of_another_workspace_is_not_found(): void
    {
        $otherMonitor = Monitor::factory()->create();

        $this->withToken($this->tokenFor(WorkspaceRole::Admin))
            ->getJson("/api/v1/monitors/{$otherMonitor->uuid}")
            ->assertNotFound();

        $this->withToken($this->tokenFor(WorkspaceRole::Admin))
            ->postJson("/api/v1/monitors/{$otherMonitor->uuid}/pause")
            ->assertNotFound();

        $this->assertNotSame(MonitorStatus::Paused, $otherMonitor->fresh()->status);
    }

    public function test_an_admin_key_creates_a_monitor_with_the_forms_defaults(): void
    {
        $response = $this->withToken($this->tokenFor(WorkspaceRole::Admin))
            ->postJson('/api/v1/monitors', ['name' => 'Shop', 'type' => 'http', 'url' => 'https://shop.example/'])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Shop')
            ->assertJsonPath('data.interval_seconds', 300);

        $this->assertDatabaseHas('monitors', [
            'uuid' => $response->json('data.id'),
            'workspace_id' => $this->workspace->id,
            'type' => 'http',
            'url' => 'https://shop.example/',
            'interval_seconds' => 300,
        ]);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function readOnlyRoles(): array
    {
        return ['viewer' => ['viewer'], 'operator' => ['operator']];
    }

    #[DataProvider('readOnlyRoles')]
    public function test_a_key_without_admin_access_can_neither_create_nor_pause(string $role): void
    {
        $monitor = Monitor::factory()->up()->create(['workspace_id' => $this->workspace->id]);
        $token = $this->tokenFor(WorkspaceRole::from($role));

        $this->withToken($token)->postJson('/api/v1/monitors', ['name' => 'Shop', 'type' => 'http', 'url' => 'https://shop.example/'])->assertForbidden();
        $this->withToken($token)->postJson("/api/v1/monitors/{$monitor->uuid}/pause")->assertForbidden();

        $this->assertDatabaseCount('monitors', 1);
        $this->assertSame(MonitorStatus::Up, $monitor->fresh()->status);
    }

    public function test_a_private_address_is_refused(): void
    {
        $this->withToken($this->tokenFor(WorkspaceRole::Admin))
            ->postJson('/api/v1/monitors', ['name' => 'Router', 'type' => 'http', 'url' => 'http://127.0.0.1/'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['url' => '127.0.0.1 resolves to a private or reserved address (127.0.0.1); only public addresses can be monitored']);
    }

    public function test_a_target_already_monitored_in_the_workspace_is_refused(): void
    {
        Monitor::factory()->create(['workspace_id' => $this->workspace->id, 'name' => 'Shop', 'url' => 'https://shop.example/']);

        $this->withToken($this->tokenFor(WorkspaceRole::Admin))
            ->postJson('/api/v1/monitors', ['name' => 'Shop again', 'type' => 'ping', 'host' => 'shop.example'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['host' => 'shop.example is already monitored in this workspace ("Shop").']);
    }

    public function test_an_interval_faster_than_the_plan_allows_is_refused(): void
    {
        $this->withToken($this->tokenFor(WorkspaceRole::Admin))
            ->postJson('/api/v1/monitors', ['name' => 'Shop', 'type' => 'http', 'url' => 'https://shop.example/', 'interval_seconds' => 60])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['interval_seconds' => 'That interval is not included in your current plan.']);
    }

    public function test_port_monitors_are_created_in_the_app_not_over_the_api(): void
    {
        $this->withToken($this->tokenFor(WorkspaceRole::Admin))
            ->postJson('/api/v1/monitors', ['name' => 'SSH', 'type' => 'port', 'host' => 'shop.example'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['type' => 'Create port and DNS monitors in the app.']);
    }

    public function test_the_plan_monitor_limit_applies(): void
    {
        $this->plan->update(['max_monitors' => 1]);
        Monitor::factory()->create(['workspace_id' => $this->workspace->id]);

        $this->withToken($this->tokenFor(WorkspaceRole::Admin))
            ->postJson('/api/v1/monitors', ['name' => 'Shop', 'type' => 'http', 'url' => 'https://shop.example/'])
            ->assertForbidden()
            ->assertJsonPath('message', 'Your plan allows 1 monitors, or the subscription is not active. Upgrade in Billing to add more.');

        $this->assertDatabaseCount('monitors', 1);
    }

    public function test_an_admin_key_pauses_and_resumes_a_monitor(): void
    {
        $monitor = Monitor::factory()->up()->create(['workspace_id' => $this->workspace->id, 'last_checked_at' => now()]);
        $token = $this->tokenFor(WorkspaceRole::Admin);

        $this->withToken($token)->postJson("/api/v1/monitors/{$monitor->uuid}/pause")->assertOk()->assertJsonPath('data.status', 'paused');
        $this->withToken($token)->postJson("/api/v1/monitors/{$monitor->uuid}/resume")->assertOk()->assertJsonPath('data.status', 'pending');

        $this->assertNull($monitor->fresh()->last_checked_at);
    }

    public function test_the_key_records_when_it_was_last_used(): void
    {
        [$apiKey, $token] = ApiKey::issue($this->workspace, 'Dashboard', WorkspaceRole::Viewer);

        $this->withToken($token)->getJson('/api/v1/monitors')->assertOk();

        $this->assertNotNull($apiKey->fresh()->last_used_at);
    }

    public function test_the_owner_creates_a_key_that_is_stored_only_as_a_hash(): void
    {
        $this->actingAs($this->owner);
        Filament::setTenant($this->workspace);

        Livewire::test(ManageApiKeys::class)
            ->callAction('createApiKey', ['name' => 'Deploy pipeline', 'role' => 'admin'])
            ->assertNotified('API key created: copy it now');

        $apiKey = ApiKey::query()->sole();
        $this->assertSame('Deploy pipeline', $apiKey->name);
        $this->assertSame(WorkspaceRole::Admin, $apiKey->role);
        $this->assertStringStartsWith(ApiKey::TOKEN_PREFIX, $apiKey->token_prefix);
        $this->assertSame(64, strlen($apiKey->token_hash));
    }

    public function test_the_owner_revokes_a_key_and_it_stops_working(): void
    {
        [$apiKey, $token] = ApiKey::issue($this->workspace, 'Old script', WorkspaceRole::Viewer);
        $this->actingAs($this->owner);
        Filament::setTenant($this->workspace);

        Livewire::test(ManageApiKeys::class)->callTableAction('revoke', $apiKey);

        $this->withToken($token)->getJson('/api/v1/monitors')->assertUnauthorized();
    }

    public function test_an_operator_cannot_open_the_api_keys_page(): void
    {
        $operator = User::factory()->create();
        $this->workspace->members()->attach($operator->id, ['role' => 'operator']);

        $this->actingAs($operator)->get('/app/acme/api-keys')->assertForbidden();
    }
}
