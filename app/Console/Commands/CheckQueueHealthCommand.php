<?php

namespace App\Console\Commands;

use App\Mail\QueueBacklogAlertMail;
use App\Models\User;
use Filament\Notifications\Notification;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * Tells admins when jobs wait in a queue far longer than a worker would leave them, which almost always means
 * no worker listens on that queue (in November 2026 the monitoring queue had none for three days, unnoticed).
 * One alert when a queue gets stuck and one when it drains again, never one per run.
 */
class CheckQueueHealthCommand extends Command
{
    /**
     * A job waiting this long with no worker taking it counts as stuck.
     */
    public const STUCK_AFTER_MINUTES = 10;

    /**
     * Queues admins have already been told about, so a stuck queue alerts once and its recovery once.
     */
    private const ALERTED_QUEUES_KEY = 'queue-health:alerted-queues';

    protected $signature = 'sitevaulta:check-queue-health';

    protected $description = 'Alert admins (in the panel and by email) when a queue has jobs nobody has taken for '.self::STUCK_AFTER_MINUTES.' minutes, and again when it recovers.';

    public function handle(): int
    {
        $connection = (string) config('queue.default');

        if (config("queue.connections.{$connection}.driver") !== 'database') {
            $this->info("Queue connection [{$connection}] is not the database driver: nothing to inspect.");

            return self::SUCCESS;
        }

        $stuckQueues = $this->stuckQueues((string) config("queue.connections.{$connection}.table", 'jobs'));

        /** @var list<string> $alreadyAlerted */
        $alreadyAlerted = Cache::get(self::ALERTED_QUEUES_KEY, []);

        foreach ($stuckQueues as $queue => $backlog) {
            if (! in_array($queue, $alreadyAlerted, true)) {
                $this->alertAdmins($queue, $backlog);
            }

            $this->warn("Queue [{$queue}] is stuck: {$backlog['waiting']} jobs, oldest waiting {$backlog['oldest_minutes']} min.");
        }

        foreach (array_diff($alreadyAlerted, $stuckQueues->keys()->all()) as $recoveredQueue) {
            $this->alertAdmins($recoveredQueue, null);
            $this->info("Queue [{$recoveredQueue}] is moving again.");
        }

        Cache::forever(self::ALERTED_QUEUES_KEY, $stuckQueues->keys()->all());

        return self::SUCCESS;
    }

    /**
     * Queues whose oldest job became available more than STUCK_AFTER_MINUTES ago and is still not taken.
     * Delayed jobs count only from the moment they were due.
     *
     * @return Collection<string, array{waiting: int, oldest_minutes: int}>
     */
    private function stuckQueues(string $table): Collection
    {
        $now = now()->getTimestamp();

        return DB::table($table)
            ->whereNull('reserved_at')
            ->where('available_at', '<=', $now)
            ->groupBy('queue')
            ->havingRaw('MIN(available_at) <= ?', [$now - self::STUCK_AFTER_MINUTES * 60])
            ->selectRaw('queue, COUNT(*) as waiting, MIN(available_at) as oldest_available_at')
            ->get()
            ->mapWithKeys(fn (object $row): array => [(string) $row->queue => [
                'waiting' => (int) $row->waiting,
                'oldest_minutes' => intdiv($now - (int) $row->oldest_available_at, 60),
            ]]);
    }

    /**
     * Sent right away, not queued: the queue that would carry the alert may be the one that is stuck.
     *
     * @param  array{waiting: int, oldest_minutes: int}|null  $backlog  null when the queue has recovered
     */
    private function alertAdmins(string $queue, ?array $backlog): void
    {
        $admins = User::query()->where('can_access_admin_panel', true)->get();

        if ($admins->isEmpty()) {
            return;
        }

        $title = $backlog === null ? "Queue \"{$queue}\" is moving again" : "Queue \"{$queue}\" is stuck";
        $body = $backlog === null
            ? 'Its waiting jobs are being processed again.'
            : "{$backlog['waiting']} jobs are waiting and the oldest has waited {$backlog['oldest_minutes']} minutes. "
                .'Usually no worker is listening on this queue: check "supervisorctl status" on the server.';

        $notification = Notification::make()
            ->title($title)
            ->body($body)
            ->status($backlog === null ? 'success' : 'danger')
            ->toDatabase();

        foreach ($admins as $admin) {
            $admin->notifyNow($notification);
            Mail::to($admin->email)->send(new QueueBacklogAlertMail($title, $body));
        }
    }
}
