<?php

namespace Tests\Feature;

use App\Mail\QueueBacklogAlertMail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class QueueHealthAlertTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        config(['queue.default' => 'database']);
        $this->admin = User::factory()->create(['can_access_admin_panel' => true]);
        User::factory()->create(['can_access_admin_panel' => false]);
        Mail::fake();
    }

    private function queueJob(string $queue, int $availableMinutesAgo, bool $reserved = false): void
    {
        DB::table('jobs')->insert([
            'queue' => $queue,
            'payload' => '{}',
            'attempts' => 0,
            'reserved_at' => $reserved ? now()->getTimestamp() : null,
            'available_at' => now()->subMinutes($availableMinutesAgo)->getTimestamp(),
            'created_at' => now()->subMinutes(max(0, $availableMinutesAgo))->getTimestamp(),
        ]);
    }

    public function test_admins_are_alerted_once_when_a_queue_has_jobs_nobody_takes(): void
    {
        $this->queueJob('monitoring', 25);
        $this->queueJob('monitoring', 3);

        $this->artisan('sitevaulta:check-queue-health')->assertSuccessful();
        $this->artisan('sitevaulta:check-queue-health')->assertSuccessful();

        Mail::assertSentCount(1);
        Mail::assertSent(QueueBacklogAlertMail::class, fn (QueueBacklogAlertMail $mail): bool => $mail->hasTo($this->admin->email)
            && $mail->heading === 'Queue "monitoring" is stuck'
            && str_contains($mail->body, '2 jobs are waiting and the oldest has waited 25 minutes'));
        $this->assertSame(1, $this->admin->notifications()->count());
    }

    public function test_jobs_waiting_less_than_the_limit_a_running_job_and_a_delayed_job_are_not_stuck(): void
    {
        $this->queueJob('default', 5);
        $this->queueJob('default', 40, reserved: true);
        $this->queueJob('default', -30);

        $this->artisan('sitevaulta:check-queue-health')->assertSuccessful();

        Mail::assertNothingSent();
    }

    public function test_admins_are_told_once_when_a_stuck_queue_moves_again(): void
    {
        $this->queueJob('monitoring', 25);
        $this->artisan('sitevaulta:check-queue-health')->assertSuccessful();

        DB::table('jobs')->delete();
        $this->artisan('sitevaulta:check-queue-health')->assertSuccessful();
        $this->artisan('sitevaulta:check-queue-health')->assertSuccessful();

        Mail::assertSentCount(2);
        Mail::assertSent(QueueBacklogAlertMail::class, fn (QueueBacklogAlertMail $mail): bool => $mail->heading === 'Queue "monitoring" is moving again');
    }
}
