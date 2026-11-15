<?php

namespace Tests\Feature;

use App\Enums\WorkspaceRole;
use App\Filament\App\Pages\ManageTeamMembers;
use App\Filament\App\Resources\BackupPolicies\Pages\ListBackupPolicies;
use App\Jobs\Backup\ExecuteBackupRunJob;
use App\Models\BackupPolicy;
use App\Models\StatusPage;
use App\Models\StatusPageAnnouncement;
use App\Models\User;
use App\Models\Website;
use App\Models\Workspace;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WorkspaceRolePermissionsTest extends TestCase
{
    use RefreshDatabase;

    private Workspace $workspace;

    private BackupPolicy $backupPolicy;

    protected function setUp(): void
    {
        parent::setUp();

        $this->backupPolicy = BackupPolicy::factory()->create();
        $this->workspace = $this->backupPolicy->workspace;
    }

    private function memberWithRole(string $role): User
    {
        $member = User::factory()->create();
        $this->workspace->members()->attach($member->id, ['role' => $role]);

        return $member;
    }

    private function signInTo(User $user): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel('app');
        Filament::setTenant($this->workspace);
    }

    /**
     * @return array<string, array{string, bool, bool}>
     */
    public static function rolesAndTheirAbilities(): array
    {
        return [
            'owner manages and operates' => ['owner', true, true],
            'admin manages and operates' => ['admin', true, true],
            'operator only operates' => ['operator', false, true],
            'viewer only looks' => ['viewer', false, false],
        ];
    }

    #[DataProvider('rolesAndTheirAbilities')]
    public function test_each_role_gets_the_abilities_of_its_level(string $role, bool $canManage, bool $canOperate): void
    {
        $member = $this->memberWithRole($role);
        $website = $this->backupPolicy->website;
        $this->signInTo($member);

        $this->assertTrue(Gate::allows('viewAny', Website::class));
        $this->assertTrue(Gate::allows('view', $website));
        $this->assertSame($canManage, Gate::allows('create', Website::class));
        $this->assertSame($canManage, Gate::allows('update', $website));
        $this->assertSame($canManage, Gate::allows('delete', $website));
        $this->assertSame($canOperate, Gate::allows('operate', $this->backupPolicy));
    }

    public function test_the_workspace_owner_is_an_owner_even_with_a_lower_role_on_the_membership(): void
    {
        $owner = $this->workspace->owner;
        $this->workspace->members()->syncWithoutDetaching([$owner->id => ['role' => 'viewer']]);
        $this->signInTo($owner);

        $this->assertTrue(Gate::allows('delete', $this->backupPolicy->website));
    }

    public function test_an_admin_of_another_workspace_cannot_view_or_change_this_workspaces_records(): void
    {
        $outsider = User::factory()->create();
        $otherWorkspace = Website::factory()->create()->workspace;
        $otherWorkspace->members()->attach($outsider->id, ['role' => 'admin']);
        $this->actingAs($outsider);
        Filament::setTenant($otherWorkspace);

        $this->assertFalse(Gate::allows('view', $this->backupPolicy->website));
        $this->assertFalse(Gate::allows('update', $this->backupPolicy->website));
        $this->assertFalse(Gate::allows('operate', $this->backupPolicy));
    }

    public function test_a_membership_with_an_unknown_role_only_gets_viewer_access(): void
    {
        $member = $this->memberWithRole('superuser');
        $this->signInTo($member);

        $this->assertTrue(Gate::allows('view', $this->backupPolicy->website));
        $this->assertFalse(Gate::allows('update', $this->backupPolicy->website));
        $this->assertFalse(Gate::allows('operate', $this->backupPolicy));
    }

    public function test_announcement_permissions_follow_the_workspace_of_its_status_page(): void
    {
        $page = StatusPage::factory()->create(['workspace_id' => $this->workspace->id]);
        $announcement = StatusPageAnnouncement::factory()->create(['status_page_id' => $page->id]);

        $this->signInTo($this->memberWithRole('admin'));
        $this->assertTrue(Gate::allows('update', $announcement));

        $this->signInTo($this->memberWithRole('viewer'));
        $this->assertFalse(Gate::allows('update', $announcement));
    }

    public function test_a_viewer_is_refused_the_new_website_page(): void
    {
        $viewer = $this->memberWithRole('viewer');

        $this->actingAs($viewer)
            ->get("/app/{$this->workspace->slug}/websites/create")
            ->assertForbidden();
    }

    public function test_a_viewer_does_not_get_run_backup_now_and_an_operator_can_run_it(): void
    {
        Queue::fake([ExecuteBackupRunJob::class]);

        $this->signInTo($this->memberWithRole('viewer'));
        Livewire::test(ListBackupPolicies::class)->assertTableActionHidden('runBackupNow', $this->backupPolicy);

        $this->signInTo($this->memberWithRole('operator'));
        Livewire::test(ListBackupPolicies::class)
            ->callTableAction('runBackupNow', $this->backupPolicy, ['notification_email' => '', 'notify_on_success' => true, 'notify_on_failure' => true]);

        Queue::assertPushed(ExecuteBackupRunJob::class, fn (ExecuteBackupRunJob $job): bool => $job->backupPolicyId === $this->backupPolicy->id);
    }

    public function test_billing_is_refused_to_an_admin(): void
    {
        $admin = $this->memberWithRole('admin');

        $this->actingAs($admin)
            ->get("/app/{$this->workspace->slug}/billing")
            ->assertForbidden();
    }

    public function test_the_team_page_is_refused_to_an_operator(): void
    {
        $operator = $this->memberWithRole('operator');

        $this->actingAs($operator)
            ->get("/app/{$this->workspace->slug}/team-members")
            ->assertForbidden();
    }

    public function test_an_admin_cannot_give_the_admin_role(): void
    {
        $this->signInTo($this->memberWithRole('admin'));

        Livewire::test(ManageTeamMembers::class)
            ->callAction('inviteMember', ['name' => 'New Person', 'email' => 'new.person@example.com', 'password' => 'secret-pass-1', 'role' => 'admin'])
            ->assertHasActionErrors(['role']);

        $this->assertDatabaseMissing('users', ['email' => 'new.person@example.com']);
    }

    public function test_an_admin_can_neither_change_nor_remove_another_admin(): void
    {
        $otherAdmin = $this->memberWithRole('admin');
        $this->signInTo($this->memberWithRole('admin'));

        Livewire::test(ManageTeamMembers::class)
            ->assertTableActionHidden('changeRole', $otherAdmin)
            ->assertTableActionHidden('remove', $otherAdmin);
    }

    public function test_the_owner_changes_a_members_role(): void
    {
        $operator = $this->memberWithRole('operator');
        $this->signInTo($this->workspace->owner);

        Livewire::test(ManageTeamMembers::class)
            ->callTableAction('changeRole', $operator, ['role' => WorkspaceRole::Admin->value])
            ->assertHasNoTableActionErrors();

        $this->assertDatabaseHas('workspace_user', ['workspace_id' => $this->workspace->id, 'user_id' => $operator->id, 'role' => 'admin']);
    }

    public function test_removing_a_member_removes_that_member_and_no_one_else(): void
    {
        // Joined in the opposite order to signing up, so membership ids differ from user ids, as in a real database.
        $keptViewer = User::factory()->create();
        $removedViewer = User::factory()->create();
        $this->workspace->members()->attach($removedViewer->id, ['role' => 'viewer']);
        $this->workspace->members()->attach($keptViewer->id, ['role' => 'viewer']);
        $this->signInTo($this->workspace->owner);

        Livewire::test(ManageTeamMembers::class)
            ->assertCanSeeTableRecords([$keptViewer, $removedViewer])
            ->callTableAction('remove', $removedViewer);

        $this->assertDatabaseMissing('workspace_user', ['workspace_id' => $this->workspace->id, 'user_id' => $removedViewer->id]);
        $this->assertDatabaseHas('workspace_user', ['workspace_id' => $this->workspace->id, 'user_id' => $keptViewer->id]);
    }

    public function test_adding_someone_who_is_already_a_member_keeps_their_role(): void
    {
        $viewer = $this->memberWithRole('viewer');
        $this->signInTo($this->workspace->owner);

        Livewire::test(ManageTeamMembers::class)
            ->callAction('inviteMember', ['name' => $viewer->name, 'email' => $viewer->email, 'password' => 'secret-pass-1', 'role' => 'owner'])
            ->assertNotified('This person is already a member of the workspace.');

        $this->assertDatabaseHas('workspace_user', ['workspace_id' => $this->workspace->id, 'user_id' => $viewer->id, 'role' => 'viewer']);
    }
}
