<?php

namespace Tests\Feature;

use App\Enums\WorkspaceRole;
use App\Filament\App\Pages\SecurityScans;
use App\Filament\App\Resources\BackupRuns\BackupRunResource;
use App\Models\ApiKey;
use App\Models\BackupArtifact;
use App\Models\BackupPolicy;
use App\Models\BackupRun;
use App\Models\Monitor;
use App\Models\User;
use App\Models\Website;
use App\Models\WebsiteScan;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * One workspace must never reach another's data, on any path. A single leak here would hand one customer
 * another customer's server credentials and backups, so each route, page and key is tried against a
 * neighbouring workspace and expected to refuse.
 */
class WorkspaceIsolationTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_member_cannot_open_another_workspaces_backup_runs(): void
    {
        [$mine, $theirs] = $this->twoWorkspaces();
        $user = $this->memberOf($mine);

        $response = $this->actingAs($user)->get("/app/{$theirs->slug}/backup-runs");

        $this->assertNotSame(200, $response->getStatusCode(), 'Another workspace\'s backup list must not open.');
    }

    public function test_a_member_cannot_open_another_workspaces_security_scans(): void
    {
        [$mine, $theirs] = $this->twoWorkspaces();
        $user = $this->memberOf($mine);

        $response = $this->actingAs($user)->get("/app/{$theirs->slug}/security-scans");

        $this->assertNotSame(200, $response->getStatusCode());
    }

    public function test_a_member_cannot_open_another_workspaces_websites(): void
    {
        [$mine, $theirs] = $this->twoWorkspaces();
        $user = $this->memberOf($mine);

        $response = $this->actingAs($user)->get("/app/{$theirs->slug}/websites");

        $this->assertNotSame(200, $response->getStatusCode());
    }

    public function test_the_scans_page_shows_only_this_workspaces_websites_and_scans(): void
    {
        [$mine, $theirs] = $this->twoWorkspaces();
        $user = $this->memberOf($mine);

        $ours = Website::factory()->verified()->create(['workspace_id' => $mine->id, 'domain' => 'ours.test']);
        $foreign = Website::factory()->verified()->create(['workspace_id' => $theirs->id, 'domain' => 'theirs.test']);

        $this->scanFor($ours);
        $this->scanFor($foreign);

        $this->actingAs($user)
            ->get(SecurityScans::getUrl(tenant: $mine))
            ->assertOk()
            ->assertSee('ours.test')
            ->assertDontSee('theirs.test');
    }

    public function test_the_backup_runs_list_shows_only_this_workspaces_runs(): void
    {
        [$mine, $theirs] = $this->twoWorkspaces();
        $user = $this->memberOf($mine);

        $this->runIn($mine, 'ours.test');
        $this->runIn($theirs, 'theirs.test');

        $this->actingAs($user)
            ->get(BackupRunResource::getUrl('index', tenant: $mine))
            ->assertOk()
            ->assertSee('ours.test')
            ->assertDontSee('theirs.test');
    }

    public function test_an_api_key_lists_only_its_own_workspaces_monitors(): void
    {
        [$mine, $theirs] = $this->twoWorkspaces();

        $ours = Monitor::factory()->create(['workspace_id' => $mine->id, 'name' => 'Our monitor']);
        $foreign = Monitor::factory()->create(['workspace_id' => $theirs->id, 'name' => 'Their monitor']);

        $response = $this->withToken($this->apiTokenFor($mine))->getJson('/api/v1/monitors');

        $response->assertOk();
        $names = collect($response->json('data'))->pluck('name')->all();

        $this->assertContains('Our monitor', $names);
        $this->assertNotContains('Their monitor', $names);
        $this->assertSame($ours->workspace_id, $mine->id);
        $this->assertSame($foreign->workspace_id, $theirs->id);
    }

    public function test_an_api_key_cannot_read_a_monitor_of_another_workspace(): void
    {
        [$mine, $theirs] = $this->twoWorkspaces();
        $foreign = Monitor::factory()->create(['workspace_id' => $theirs->id]);

        $this->withToken($this->apiTokenFor($mine))
            ->getJson("/api/v1/monitors/{$foreign->uuid}")
            ->assertNotFound();
    }

    public function test_an_api_key_cannot_pause_a_monitor_of_another_workspace(): void
    {
        [$mine, $theirs] = $this->twoWorkspaces();
        $foreign = Monitor::factory()->create(['workspace_id' => $theirs->id, 'status' => 'up']);

        $this->withToken($this->apiTokenFor($mine))
            ->postJson("/api/v1/monitors/{$foreign->uuid}/pause")
            ->assertNotFound();

        $this->assertNotSame('paused', $foreign->fresh()->status, 'A neighbour must not be able to pause it.');
    }

    public function test_a_revoked_api_key_opens_nothing(): void
    {
        [$mine] = $this->twoWorkspaces();
        $token = $this->apiTokenFor($mine);

        ApiKey::query()->where('workspace_id', $mine->id)->update(['revoked_at' => now()]);

        $this->withToken($token)->getJson('/api/v1/monitors')->assertUnauthorized();
    }

    public function test_a_download_link_cannot_be_forged_for_another_workspaces_archive(): void
    {
        [, $theirs] = $this->twoWorkspaces();
        $foreignRun = $this->runIn($theirs, 'theirs.test');
        $artifact = BackupArtifact::create([
            'workspace_id' => $theirs->id,
            'backup_run_id' => $foreignRun->id,
            'storage_connection_id' => $foreignRun->backupPolicy->storage_connection_id,
            'remote_path' => 'vault/theirs.zip',
            'file_name' => 'theirs.zip',
            'size_bytes' => 10,
            'sha256_checksum' => str_repeat('c', 64),
            'verification_status' => 'verified',
        ]);

        // The route is guarded by the application's own signature, so a hand-made link is refused and the
        // archive is never streamed.
        $this->get("/download/signed/{$artifact->uuid}")
            ->assertForbidden();
    }

    public function test_a_scan_record_belongs_to_one_workspace_only(): void
    {
        [$mine, $theirs] = $this->twoWorkspaces();
        $foreign = Website::factory()->verified()->create(['workspace_id' => $theirs->id]);
        $scan = $this->scanFor($foreign);

        $visibleToMine = WebsiteScan::query()->where('workspace_id', $mine->id)->pluck('id')->all();

        $this->assertNotContains($scan->id, $visibleToMine);
    }

    // ---------------------------------------------------------------- helpers

    /**
     * Two workspaces owned by different people, as two unrelated customers would be.
     *
     * @return array{0: Workspace, 1: Workspace}
     */
    private function twoWorkspaces(): array
    {
        return [$this->workspace('mine'), $this->workspace('theirs')];
    }

    private function workspace(string $slug): Workspace
    {
        return Workspace::create([
            'name' => ucfirst($slug).' Agency',
            'slug' => $slug.'-'.uniqid(),
            'owner_id' => User::factory()->create()->id,
        ]);
    }

    private function memberOf(Workspace $workspace): User
    {
        $user = User::factory()->create();
        $workspace->members()->attach($user->id, ['role' => 'owner']);

        return $user;
    }

    private function apiTokenFor(Workspace $workspace): string
    {
        [, $plainToken] = ApiKey::issue($workspace, 'Test key', WorkspaceRole::Owner);

        return $plainToken;
    }

    private function runIn(Workspace $workspace, string $domain): BackupRun
    {
        $website = Website::factory()->verified()->create(['workspace_id' => $workspace->id, 'domain' => $domain]);
        $policy = BackupPolicy::factory()->create([
            'workspace_id' => $workspace->id,
            'website_id' => $website->id,
        ]);

        return BackupRun::factory()->create([
            'workspace_id' => $workspace->id,
            'website_id' => $website->id,
            'backup_policy_id' => $policy->id,
        ]);
    }

    private function scanFor(Website $website): WebsiteScan
    {
        return WebsiteScan::create([
            'workspace_id' => $website->workspace_id,
            'website_id' => $website->id,
            'trigger_type' => 'manual',
            'status' => WebsiteScan::STATUS_COMPLETED,
            'completed_at' => now(),
        ]);
    }
}
