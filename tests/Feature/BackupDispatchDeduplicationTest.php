<?php

namespace Tests\Feature;

use App\Console\Commands\DispatchScheduledBackupsCommand;
use App\Enums\BackupRunStatus;
use App\Enums\BillingCycle;
use App\Enums\PaymentGateway;
use App\Enums\SubscriptionStatus;
use App\Filament\App\Resources\BackupPolicies\Pages\ListBackupPolicies;
use App\Jobs\Backup\ExecuteBackupRunJob;
use App\Jobs\Backup\PruneExpiredBackupsJob;
use App\Models\BackupPolicy;
use App\Models\BackupRun;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Models\Workspace;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class BackupDispatchDeduplicationTest extends TestCase
{
    use RefreshDatabase;

    private function subscribe(Workspace $workspace): void
    {
        $plan = Plan::create(['code' => 'dedup-test', 'name' => 'Test Plan', 'features' => []]);
        Subscription::create([
            'workspace_id' => $workspace->id,
            'plan_id' => $plan->id,
            'status' => SubscriptionStatus::Trialing,
            'billing_cycle' => BillingCycle::Trial,
            'gateway' => PaymentGateway::None,
            'trial_starts_at' => now(),
            'trial_ends_at' => now()->addDays(7),
        ]);
    }

    public function test_a_second_backup_of_the_same_policy_is_dropped_while_the_first_is_pending(): void
    {
        $policy = BackupPolicy::factory()->create();
        $otherPolicy = BackupPolicy::factory()->create();
        Queue::fake([ExecuteBackupRunJob::class]);

        ExecuteBackupRunJob::dispatch($policy->id, 'scheduled');
        ExecuteBackupRunJob::dispatch($policy->id, 'manual');
        ExecuteBackupRunJob::dispatch($otherPolicy->id, 'scheduled');

        Queue::assertPushedTimes(ExecuteBackupRunJob::class, 2);
        Queue::assertPushed(ExecuteBackupRunJob::class, fn (ExecuteBackupRunJob $job): bool => $job->backupPolicyId === $policy->id && $job->triggerType === 'scheduled');
        Queue::assertPushed(ExecuteBackupRunJob::class, fn (ExecuteBackupRunJob $job): bool => $job->backupPolicyId === $otherPolicy->id);
    }

    public function test_scheduler_queues_one_pruning_pass_for_many_due_policies(): void
    {
        $policy = BackupPolicy::factory()->create();
        $this->subscribe($policy->workspace);
        $secondPolicy = BackupPolicy::factory()->create(['website_id' => $policy->website_id]);
        BackupPolicy::query()->whereKey([$policy->id, $secondPolicy->id])->update(['next_run_at' => now()->subMinute()]);
        Queue::fake([ExecuteBackupRunJob::class, PruneExpiredBackupsJob::class]);

        $this->artisan('sitevaulta:dispatch-scheduled-backups')->assertSuccessful();

        Queue::assertPushedTimes(ExecuteBackupRunJob::class, 2);
        Queue::assertPushedTimes(PruneExpiredBackupsJob::class, 1);
    }

    public function test_the_scheduler_closes_runs_a_stopped_worker_left_in_progress_but_not_running_ones(): void
    {
        $policy = BackupPolicy::factory()->create(['next_run_at' => now()->addDay()]);
        $abandonedRun = BackupRun::factory()->create([
            'backup_policy_id' => $policy->id,
            'status' => BackupRunStatus::Extracting,
            'started_at' => now()->subSeconds(DispatchScheduledBackupsCommand::ABANDONED_AFTER_SECONDS + 60),
        ]);
        $runningRun = BackupRun::factory()->create([
            'backup_policy_id' => $policy->id,
            'status' => BackupRunStatus::Uploading,
            'started_at' => now()->subHour(),
        ]);

        $this->artisan('sitevaulta:dispatch-scheduled-backups')->assertSuccessful();

        $this->assertSame(BackupRunStatus::Failed, $abandonedRun->fresh()->status);
        $this->assertSame('WORKER_STOPPED', $abandonedRun->fresh()->error_code);
        $this->assertSame(BackupRunStatus::Uploading, $runningRun->fresh()->status);
    }

    public function test_run_now_warns_and_does_not_queue_when_a_backup_of_the_policy_is_already_queued(): void
    {
        $policy = BackupPolicy::factory()->create(['queued_at' => now()]);
        $user = User::factory()->create();
        $policy->workspace->members()->attach($user->id, ['role' => 'owner']);
        $this->actingAs($user);
        Filament::setTenant($policy->workspace);
        Queue::fake([ExecuteBackupRunJob::class]);

        Livewire::test(ListBackupPolicies::class)
            ->callTableAction('runBackupNow', $policy, ['notification_email' => '', 'notify_on_success' => true, 'notify_on_failure' => true])
            ->assertNotified('A backup of this policy is already queued or running');

        Queue::assertNotPushed(ExecuteBackupRunJob::class);
    }
}
