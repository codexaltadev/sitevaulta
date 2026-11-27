<?php

namespace Tests\Feature;

use App\Jobs\Backup\ExecuteBackupRunJob;
use App\Jobs\Monitoring\RunMonitorCheckJob;
use App\Jobs\Security\ScanWebsiteForMalwareJob;
use ReflectionClass;
use Tests\TestCase;

/**
 * A queue job keeps its reservation for retry_after seconds. A job still working when that runs out is
 * treated as lost and handed to another worker, so the same work runs twice.
 *
 * This caught us once already: with the 90-second default, a 4-minute security scan failed as "attempted
 * too many times", and a long backup could have been executed by two workers at the same time. These
 * assertions exist so raising a job's timeout past the reservation window cannot pass unnoticed.
 */
class QueueReservationWindowTest extends TestCase
{
    /**
     * Every queued job whose work can outlast the default reservation window.
     *
     * @return list<class-string>
     */
    private function longRunningJobs(): array
    {
        return [
            ExecuteBackupRunJob::class,
            ScanWebsiteForMalwareJob::class,
            RunMonitorCheckJob::class,
        ];
    }

    public function test_no_job_can_run_longer_than_its_reservation_lasts(): void
    {
        $retryAfter = (int) config('queue.connections.database.retry_after');

        $this->assertGreaterThan(0, $retryAfter, 'The database queue must declare a reservation window.');

        foreach ($this->longRunningJobs() as $job) {
            $timeout = $this->timeoutOf($job);

            $this->assertLessThan(
                $retryAfter,
                $timeout,
                "{$job} may run for {$timeout}s but its reservation only lasts {$retryAfter}s, so another "
                .'worker would pick the same job up while it is still working. Raise DB_QUEUE_RETRY_AFTER.'
            );
        }
    }

    public function test_the_reservation_window_leaves_room_above_the_longest_job(): void
    {
        $retryAfter = (int) config('queue.connections.database.retry_after');
        $longest = max(array_map(fn (string $job): int => $this->timeoutOf($job), $this->longRunningJobs()));

        $this->assertGreaterThanOrEqual(
            $longest + 120,
            $retryAfter,
            'Leave a couple of minutes of margin above the longest job, so a job finishing right on its '
            .'timeout is not reserved again a moment before it reports.'
        );
    }

    public function test_a_scan_that_runs_out_of_time_fails_instead_of_being_retried(): void
    {
        $job = new ScanWebsiteForMalwareJob(1);

        $this->assertSame(1, $job->tries, 'A scan reads the whole site, so it is not repeated automatically.');
        $this->assertTrue($job->failOnTimeout, 'A timed-out scan must fail outright, not be released again.');
    }

    private function timeoutOf(string $job): int
    {
        $property = (new ReflectionClass($job))->getProperty('timeout');

        return (int) $property->getDefaultValue();
    }
}
