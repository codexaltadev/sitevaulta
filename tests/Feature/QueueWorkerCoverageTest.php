<?php

namespace Tests\Feature;

use App\Jobs\Backup\ExecuteBackupRunJob;
use App\Jobs\Backup\PruneExpiredBackupsJob;
use App\Jobs\Monitoring\RunMonitorCheckJob;
use App\Jobs\Security\ScanWebsiteForMalwareJob;
use Tests\TestCase;

/**
 * A job pushed onto a queue nobody consumes is not slow, it never runs at all, and nothing says so: the
 * backup simply never happens. These assertions tie the queues the code uses to the workers the supervisor
 * config starts, so adding one without the other fails here instead of in production.
 */
class QueueWorkerCoverageTest extends TestCase
{
    private const CONFIG = __DIR__.'/../../deploy/supervisor/sitevaulta.conf';

    private const WORKER_CONFIG = __DIR__.'/../../deploy/supervisor/sitevaulta-worker.conf';

    public function test_long_work_is_kept_off_the_queue_that_carries_mail(): void
    {
        $this->assertSame(config('sitevaulta.queues.backups'), (new ExecuteBackupRunJob(1))->queue);
        $this->assertSame(config('sitevaulta.queues.backups'), (new PruneExpiredBackupsJob)->queue);
        $this->assertSame(config('sitevaulta.queues.scans'), (new ScanWebsiteForMalwareJob(1))->queue);
        $this->assertSame(config('monitoring.queue'), (new RunMonitorCheckJob(1))->queue);

        foreach ([ExecuteBackupRunJob::class, PruneExpiredBackupsJob::class, ScanWebsiteForMalwareJob::class] as $job) {
            $queue = $job === ScanWebsiteForMalwareJob::class
                ? config('sitevaulta.queues.scans')
                : config('sitevaulta.queues.backups');

            $this->assertNotSame('default', $queue, "{$job} must not share the queue that carries mail and 2FA codes.");
        }
    }

    public function test_every_queue_the_application_uses_has_a_worker(): void
    {
        $consumed = $this->queuesConsumedBy(self::CONFIG);

        $needed = array_merge(
            array_values((array) config('sitevaulta.queues')),
            [(string) config('monitoring.queue'), 'default'],
        );

        foreach (array_unique($needed) as $queue) {
            $this->assertContains(
                $queue,
                $consumed,
                "No worker in sitevaulta.conf consumes the [{$queue}] queue, so its jobs would never run. "
                .'Add a worker program for it.'
            );
        }
    }

    public function test_the_extra_worker_server_also_drains_the_slow_queues(): void
    {
        $consumed = $this->queuesConsumedBy(self::WORKER_CONFIG);

        foreach ((array) config('sitevaulta.queues') as $queue) {
            $this->assertContains((string) $queue, $consumed, "sitevaulta-worker.conf does not drain [{$queue}].");
        }
    }

    public function test_no_worker_may_outlive_the_reservation_window(): void
    {
        $reservation = (int) config('queue.connections.database.retry_after');

        foreach ([self::CONFIG, self::WORKER_CONFIG] as $file) {
            preg_match_all('/--timeout=(\d+)/', (string) file_get_contents($file), $matches);

            $this->assertNotEmpty($matches[1], 'Expected worker commands to declare a timeout.');

            foreach ($matches[1] as $timeout) {
                $this->assertLessThan(
                    $reservation,
                    (int) $timeout,
                    basename($file)." starts a worker with --timeout={$timeout}, which is not below the "
                    ."{$reservation}s reservation window, so a job could be run twice."
                );
            }
        }
    }

    public function test_an_admin_cannot_raise_the_backup_timeout_past_the_reservation_window(): void
    {
        // Tests run on the sync driver, which has no reservation at all, so point at the driver production
        // uses before checking that the settings page cannot outrun it.
        config()->set('queue.default', 'database');
        config()->set('queue.connections.database.retry_after', 1000);

        $this->assertSame(880, (new ExecuteBackupRunJob(1))->timeout, 'Capped at the window less two minutes.');

        config()->set('queue.connections.database.retry_after', 10_000);

        $this->assertSame(7200, (new ExecuteBackupRunJob(1))->timeout, 'A roomy window leaves the setting alone.');
    }

    public function test_a_connection_without_a_reservation_window_leaves_the_timeout_alone(): void
    {
        // The sync driver runs the job in process: there is no reservation to lose.
        config()->set('queue.default', 'sync');

        $this->assertSame(7200, (new ExecuteBackupRunJob(1))->timeout);
    }

    /**
     * The queue names every worker program in a supervisor file consumes.
     *
     * @return list<string>
     */
    private function queuesConsumedBy(string $file): array
    {
        $contents = (string) file_get_contents($file);
        $queues = [];

        preg_match_all('/queue:work\s+--queue=([\w,-]+)/', $contents, $matches);

        foreach ($matches[1] as $list) {
            foreach (explode(',', $list) as $queue) {
                $queues[] = trim($queue);
            }
        }

        return array_values(array_unique($queues));
    }
}
