<?php

namespace Tests\Feature;

use App\Enums\BackupRunStatus;
use App\Enums\BillingCycle;
use App\Enums\PaymentGateway;
use App\Enums\SubscriptionStatus;
use App\Jobs\Backup\ExecuteBackupRunJob;
use App\Jobs\Backup\PruneExpiredBackupsJob;
use App\Models\BackupPolicy;
use App\Models\BackupRun;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Models\Website;
use App\Services\Backup\BackupProgressReporter;
use App\Services\Backup\BackupRunEstimator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class LiveBackupsTest extends TestCase
{
    use RefreshDatabase;

    public function test_page_shows_each_running_backup_with_progress_time_left_up_next_and_finished(): void
    {
        $this->freezeTime();
        $policy = BackupPolicy::factory()->create();
        $workspace = $policy->workspace;
        $user = User::factory()->create();
        $workspace->members()->attach($user->id, ['role' => 'owner']);
        $finished = BackupRun::factory()->create(['backup_policy_id' => $policy->id, 'duration_seconds' => 600, 'completed_at' => now()->subHour()]);
        BackupRun::factory()->create([
            'backup_policy_id' => $policy->id,
            'status' => BackupRunStatus::Extracting,
            'started_at' => now()->subSeconds(120),
            'completed_at' => null,
            'duration_seconds' => null,
            'progress_done' => 3410,
            'progress_total' => 12600,
        ]);
        $nextWebsite = Website::factory()->verified()->create(['workspace_id' => $workspace->id]);
        BackupPolicy::factory()->create(['website_id' => $nextWebsite->id, 'next_run_at' => now()->addMinutes(90)]);
        $otherWorkspaceDomain = BackupRun::factory()->create(['status' => BackupRunStatus::Uploading, 'completed_at' => null])->website->domain;

        $response = $this->actingAs($user)->get("/app/{$workspace->slug}/live-backups");

        $response->assertOk()
            ->assertSee('wire:poll.3s', false)
            ->assertSeeInOrder([$policy->website->domain, '~8 min left', '23%', 'Extracting Files &amp; DB', '3,410', '/ ~12,600', 'files checked'], false)
            ->assertSee('based on recent backups')
            ->assertSeeInOrder(['Up next', $nextWebsite->domain, 'in 1 h 30 min'])
            ->assertSeeInOrder(['Finished (last 24 h)', $finished->website->domain, '✓ Completed'])
            ->assertDontSee($otherWorkspaceDomain);
    }

    public function test_upload_stage_shows_bytes_uploaded_and_moves_the_bar_by_them(): void
    {
        $policy = BackupPolicy::factory()->create();
        $user = User::factory()->create();
        $policy->workspace->members()->attach($user->id, ['role' => 'owner']);
        BackupRun::factory()->create([
            'backup_policy_id' => $policy->id,
            'status' => BackupRunStatus::Uploading,
            'started_at' => now()->subMinute(),
            'completed_at' => null,
            'progress_done' => 512 * 1024,
            'progress_total' => 1024 * 1024,
        ]);

        $this->actingAs($user)
            ->get("/app/{$policy->workspace->slug}/live-backups")
            ->assertOk()
            ->assertSeeInOrder(['91%', 'Uploading to Storage', '512 KB', '/ 1 MB uploaded'], false);
    }

    public function test_a_queued_backup_shows_as_waiting_until_a_worker_picks_it_up(): void
    {
        $this->freezeTime();
        config(['queue.default' => 'database']);
        $policy = BackupPolicy::factory()->create();
        $user = User::factory()->create();
        $policy->workspace->members()->attach($user->id, ['role' => 'owner']);
        $earlierPolicy = BackupPolicy::factory()->create(['queued_at' => now()->subMinutes(3)]);
        $otherWorkspaceDomain = $earlierPolicy->website->domain;

        ExecuteBackupRunJob::dispatch($policy->id, 'manual');
        $this->travel(2)->minutes();
        $page = $this->actingAs($user)->get("/app/{$policy->workspace->slug}/live-backups");
        (new ExecuteBackupRunJob($policy->id, 'manual'))->handle();

        $page->assertOk()
            ->assertSee('wire:poll.3s', false)
            ->assertSeeInOrder(['Waiting for a worker', $policy->website->domain, '#2 in line', 'waiting 2 min'])
            ->assertDontSee($otherWorkspaceDomain);
        $this->assertNull($policy->fresh()->queued_at);
        $this->assertNotNull($earlierPolicy->fresh()->queued_at);
    }

    public function test_scheduler_moves_a_failing_policy_forward_instead_of_dispatching_it_every_minute(): void
    {
        $this->freezeSecond();
        Queue::fake([ExecuteBackupRunJob::class, PruneExpiredBackupsJob::class]);
        $policy = BackupPolicy::factory()->create(['interval_minutes' => 60]);
        $policy->update(['next_run_at' => now()->subMinute()]);
        $plan = Plan::create(['code' => 'live-test', 'name' => 'Test Plan', 'features' => []]);
        Subscription::create([
            'workspace_id' => $policy->workspace_id,
            'plan_id' => $plan->id,
            'status' => SubscriptionStatus::Trialing,
            'billing_cycle' => BillingCycle::Trial,
            'gateway' => PaymentGateway::None,
            'trial_starts_at' => now(),
            'trial_ends_at' => now()->addDays(7),
        ]);

        $this->artisan('sitevaulta:dispatch-scheduled-backups')->assertSuccessful();
        $this->travel(1)->minutes();
        $this->artisan('sitevaulta:dispatch-scheduled-backups')->assertSuccessful();

        Queue::assertPushedTimes(ExecuteBackupRunJob::class, 1);
        $this->assertEquals(now()->subMinute()->addHour(), $policy->fresh()->next_run_at);
    }

    public function test_page_polls_slowly_when_nothing_is_running(): void
    {
        $policy = BackupPolicy::factory()->create();
        $user = User::factory()->create();
        $policy->workspace->members()->attach($user->id, ['role' => 'owner']);

        $this->actingAs($user)
            ->get("/app/{$policy->workspace->slug}/live-backups")
            ->assertOk()
            ->assertSee('wire:poll.30s', false)
            ->assertSee('No backup is running right now.');
    }

    public function test_time_moves_the_bar_through_stages_without_a_counter_but_never_past_the_stage(): void
    {
        $this->freezeTime();
        $estimator = new BackupRunEstimator;
        $packaging = new BackupRun(['status' => BackupRunStatus::Packaging, 'started_at' => now()->subSeconds(510)]);
        $uploading = new BackupRun(['status' => BackupRunStatus::Uploading, 'started_at' => now()->subSeconds(500)]);

        $this->assertSame(84, $estimator->estimate($packaging, 600)['percent'], '85% by time, held below the end of packaging.');
        $this->assertSame(85, $estimator->estimate($uploading, 600)['percent'], '83% by time, raised to the start of uploading.');
        $this->assertSame(100, $estimator->estimate($uploading, 600)['eta_seconds']);
    }

    public function test_a_run_slower_than_usual_estimates_from_its_current_speed(): void
    {
        $this->freezeTime();
        $run = new BackupRun(['status' => BackupRunStatus::Extracting, 'started_at' => now()->subSeconds(300), 'progress_done' => 50, 'progress_total' => 100]);

        $estimate = (new BackupRunEstimator)->estimate($run, 100);

        $this->assertTrue($estimate['is_overdue']);
        $this->assertSame(40, $estimate['percent']);
        $this->assertSame(450, $estimate['eta_seconds'], '300 s for 40% means 450 s for the remaining 60%.');
        $this->assertSame('speed', $estimate['basis']);
        $this->assertEquals(now()->addSeconds(450), $estimate['finishes_at']);
    }

    public function test_no_time_left_is_promised_without_history_or_enough_progress(): void
    {
        $this->freezeTime();
        $run = new BackupRun(['status' => BackupRunStatus::Extracting, 'started_at' => now()->subSeconds(60), 'progress_done' => 2, 'progress_total' => 100]);

        $estimate = (new BackupRunEstimator)->estimate($run, null);

        $this->assertSame(6, $estimate['percent']);
        $this->assertNull($estimate['eta_seconds']);
        $this->assertNull($estimate['basis']);
        $this->assertFalse($estimate['is_overdue']);
    }

    public function test_typical_duration_is_averaged_per_backup_type_from_recent_completed_runs(): void
    {
        $policy = BackupPolicy::factory()->create();
        BackupRun::factory()->create(['backup_policy_id' => $policy->id, 'backup_type' => 'full', 'duration_seconds' => 600]);
        BackupRun::factory()->create(['backup_policy_id' => $policy->id, 'backup_type' => 'incremental', 'duration_seconds' => 100]);
        BackupRun::factory()->create(['backup_policy_id' => $policy->id, 'backup_type' => 'incremental', 'duration_seconds' => 200]);
        BackupRun::factory()->create(['backup_policy_id' => $policy->id, 'backup_type' => 'full', 'duration_seconds' => 9000, 'completed_at' => now()->subDays(40)]);
        BackupRun::factory()->failed()->create(['backup_policy_id' => $policy->id, 'backup_type' => 'full', 'duration_seconds' => 9000]);
        $estimator = new BackupRunEstimator;
        $running = new BackupRun(['backup_policy_id' => $policy->id]);

        $durations = $estimator->typicalDurations(collect([$running]));

        $this->assertSame(["{$policy->id}:full" => 600, "{$policy->id}:incremental" => 150, "{$policy->id}:*" => 300], $durations);
        $this->assertSame(150, $estimator->typicalDurationFor(new BackupRun(['backup_policy_id' => $policy->id, 'backup_type' => 'incremental']), $durations));
        $this->assertSame(300, $estimator->typicalDurationFor(new BackupRun(['backup_policy_id' => $policy->id, 'backup_type' => null]), $durations));
    }

    public function test_file_counter_is_saved_at_most_once_every_few_seconds(): void
    {
        $this->freezeTime();
        $run = BackupRun::factory()->create(['status' => BackupRunStatus::Connecting, 'completed_at' => null]);
        $progress = new BackupProgressReporter($run, saveEverySeconds: 5);
        $progress->enterStage(BackupRunStatus::Extracting, expectedItems: 200);

        for ($file = 0; $file < 10; $file++) {
            $progress->advance();
        }
        $savedBeforeInterval = $run->fresh()->progress_done;
        $this->travel(5)->seconds();
        $progress->advance();

        $this->assertSame(0, $savedBeforeInterval);
        $this->assertDatabaseHas('backup_runs', ['id' => $run->id, 'status' => 'extracting', 'progress_done' => 11, 'progress_total' => 200]);
    }

    public function test_entering_a_stage_without_an_expected_count_clears_the_previous_one(): void
    {
        $run = BackupRun::factory()->create(['status' => BackupRunStatus::Extracting, 'completed_at' => null, 'progress_done' => 150, 'progress_total' => 200]);

        (new BackupProgressReporter($run))->enterStage(BackupRunStatus::Packaging, attributes: ['source_files_count' => 180]);

        $this->assertDatabaseHas('backup_runs', ['id' => $run->id, 'status' => 'packaging', 'progress_done' => 0, 'progress_total' => null, 'source_files_count' => 180]);
    }
}
