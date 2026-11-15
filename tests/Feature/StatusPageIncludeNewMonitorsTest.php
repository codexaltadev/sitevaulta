<?php

namespace Tests\Feature;

use App\Filament\App\Resources\StatusPages\Pages\EditStatusPage;
use App\Models\Monitor;
use App\Models\StatusPage;
use App\Models\User;
use App\Models\Workspace;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class StatusPageIncludeNewMonitorsTest extends TestCase
{
    use RefreshDatabase;

    private Workspace $workspace;

    protected function setUp(): void
    {
        parent::setUp();

        $this->workspace = Monitor::factory()->create()->workspace;
    }

    public function test_a_new_main_monitor_joins_only_the_pages_of_its_workspace_that_ask_for_new_monitors(): void
    {
        $autoPage = StatusPage::factory()->create(['workspace_id' => $this->workspace->id, 'include_new_monitors' => true]);
        $manualPage = StatusPage::factory()->create(['workspace_id' => $this->workspace->id, 'include_new_monitors' => false]);
        $otherWorkspacePage = StatusPage::factory()->create([
            'workspace_id' => Monitor::factory()->create()->workspace_id,
            'include_new_monitors' => true,
        ]);

        $monitor = Monitor::factory()->create(['workspace_id' => $this->workspace->id]);

        $this->assertTrue($autoPage->monitors()->whereKey($monitor->id)->exists());
        $this->assertFalse($manualPage->monitors()->whereKey($monitor->id)->exists());
        $this->assertFalse($otherWorkspacePage->monitors()->whereKey($monitor->id)->exists());
    }

    public function test_a_sub_check_of_a_monitor_is_not_added_on_its_own(): void
    {
        $parent = Monitor::factory()->create(['workspace_id' => $this->workspace->id]);
        $autoPage = StatusPage::factory()->create(['workspace_id' => $this->workspace->id, 'include_new_monitors' => true]);

        $subCheck = Monitor::factory()->create(['workspace_id' => $this->workspace->id, 'parent_id' => $parent->id, 'name' => "{$parent->name} · SSL"]);

        $this->assertFalse($autoPage->monitors()->whereKey($subCheck->id)->exists());
    }

    public function test_the_owner_turns_the_setting_on_from_the_status_page_form(): void
    {
        $page = StatusPage::factory()->create(['workspace_id' => $this->workspace->id]);
        $page->monitors()->attach(Monitor::query()->where('workspace_id', $this->workspace->id)->value('id'));
        $this->actingAs(User::query()->findOrFail($this->workspace->owner_id));
        Filament::setTenant($this->workspace);

        Livewire::test(EditStatusPage::class, ['record' => $page->getRouteKey()])
            ->fillForm(['include_new_monitors' => true])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertTrue($page->fresh()->include_new_monitors);
    }
}
