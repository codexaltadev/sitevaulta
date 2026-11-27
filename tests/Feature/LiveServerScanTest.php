<?php

namespace Tests\Feature;

use App\Filament\App\Pages\SecurityScans;
use App\Jobs\Security\ScanWebsiteForMalwareJob;
use App\Models\User;
use App\Models\Website;
use App\Models\WebsiteScan;
use App\Services\Security\LiveServerFileScanner;
use App\Services\Security\ScanProgressReporter;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * The live-server scan used to list four fixed folders and compare file names only, so a web-shell hidden
 * inside a file with an ordinary name, or sitting in any other folder, was never seen. It now walks the
 * site and reads the code files, and says plainly what it could not reach.
 */
class LiveServerScanTest extends TestCase
{
    use RefreshDatabase;

    private const WEB_SHELL = '<?php @eval(base64_decode($_POST["c"])); ?>';

    public function test_a_web_shell_hidden_in_a_file_with_an_ordinary_name_is_found(): void
    {
        $result = $this->scanTree([
            '/site' => [['name' => 'index.php', 'type' => 'file', 'size' => 40]],
        ], [
            '/site/index.php' => self::WEB_SHELL,
        ]);

        $this->assertCount(1, $result['findings']);
        $this->assertSame('CRITICAL', $result['findings'][0]['severity']);
        $this->assertSame('/site/index.php', $result['findings'][0]['location']);
        $this->assertSame('high', $result['findings'][0]['confidence']);
    }

    public function test_a_web_shell_deep_inside_the_site_is_found(): void
    {
        $result = $this->scanTree([
            '/site' => [['name' => 'app', 'type' => 'dir']],
            '/site/app' => [['name' => 'helpers', 'type' => 'dir']],
            '/site/helpers' => [],
            '/site/app/helpers' => [['name' => 'cache.php', 'type' => 'file', 'size' => 40]],
        ], [
            '/site/app/helpers/cache.php' => self::WEB_SHELL,
        ]);

        $this->assertCount(1, $result['findings']);
        $this->assertSame('/site/app/helpers/cache.php', $result['findings'][0]['location']);
    }

    public function test_an_ordinary_site_is_reported_as_nothing_found(): void
    {
        $result = $this->scanTree([
            '/site' => [
                ['name' => 'index.php', 'type' => 'file', 'size' => 30],
                ['name' => 'README.md', 'type' => 'file', 'size' => 10],
            ],
        ], [
            '/site/index.php' => '<?php echo "hello"; ?>',
        ]);

        $this->assertSame([], $result['findings']);
        $this->assertSame(1, $result['files_read'], 'Only the code file is worth reading.');
        $this->assertSame(2, $result['files_seen']);
    }

    public function test_generated_and_vendored_folders_are_not_read(): void
    {
        $result = $this->scanTree([
            '/site' => [
                ['name' => 'vendor', 'type' => 'dir'],
                ['name' => 'node_modules', 'type' => 'dir'],
                ['name' => 'storage', 'type' => 'dir'],
            ],
            '/site/storage' => [['name' => 'framework', 'type' => 'dir']],
            '/site/vendor' => [['name' => 'evil.php', 'type' => 'file', 'size' => 40]],
            '/site/node_modules' => [['name' => 'evil.php', 'type' => 'file', 'size' => 40]],
            '/site/storage/framework' => [['name' => 'evil.php', 'type' => 'file', 'size' => 40]],
        ], [
            '/site/vendor/evil.php' => self::WEB_SHELL,
            '/site/node_modules/evil.php' => self::WEB_SHELL,
            '/site/storage/framework/evil.php' => self::WEB_SHELL,
        ]);

        $this->assertSame(0, $result['files_read']);
        $this->assertSame([], $result['findings']);
    }

    public function test_a_known_web_shell_name_is_flagged_even_when_it_cannot_be_read(): void
    {
        $result = $this->scanTree([
            '/site' => [['name' => 'shell.php', 'type' => 'file', 'size' => 10]],
        ], [
            // Deliberately unreadable, so only the name rule can fire.
        ]);

        $labels = array_column($result['findings'], 'label');
        $this->assertContains('Known Web-Shell Filename Detected (shell.php)', $labels);
        $this->assertNotSame([], $result['incomplete'], 'A file it could not read must be reported, not ignored.');
    }

    public function test_an_executable_script_in_an_uploads_folder_is_flagged(): void
    {
        $result = $this->scanTree([
            '/site' => [['name' => 'uploads', 'type' => 'dir']],
            '/site/uploads' => [['name' => 'invoice.php', 'type' => 'file', 'size' => 20]],
        ], [
            '/site/uploads/invoice.php' => '<?php echo 1;',
        ]);

        $labels = array_column($result['findings'], 'label');
        $this->assertContains('Executable Script [invoice.php] Found in an Uploads Folder', $labels);
    }

    public function test_a_folder_it_could_not_open_is_reported_rather_than_passed_over(): void
    {
        $listing = [
            '/site' => [['name' => 'locked', 'type' => 'dir']],
        ];

        $result = (new LiveServerFileScanner)->scanWith(
            function (string $dir) use ($listing): array {
                if ($dir === '/site/locked') {
                    throw new \RuntimeException('permission denied');
                }

                return $listing[$dir] ?? [];
            },
            fn (string $path): ?string => null,
            '/site',
        );

        $this->assertStringContainsString('permission denied', implode(' ', $result['incomplete']));
    }

    public function test_a_file_too_large_to_read_is_reported(): void
    {
        $result = $this->scanTree([
            '/site' => [['name' => 'huge.php', 'type' => 'file', 'size' => LiveServerFileScanner::MAX_FILE_BYTES + 1]],
        ], []);

        $this->assertSame(1, $result['files_skipped']);
        $this->assertStringContainsString('larger than 1 MB', implode(' ', $result['incomplete']));
    }

    public function test_folders_too_deep_are_reported_once_and_not_repeated(): void
    {
        $listing = ['/site' => [['name' => 'a', 'type' => 'dir'], ['name' => 'b', 'type' => 'dir']]];
        $path = '/site';

        // Two branches, each deeper than the limit, so the same reason would otherwise be added twice.
        foreach (['a', 'b'] as $branch) {
            $path = '/site/'.$branch;
            for ($depth = 0; $depth <= LiveServerFileScanner::MAX_DEPTH + 1; $depth++) {
                $listing[$path] = [['name' => 'deeper', 'type' => 'dir']];
                $path .= '/deeper';
            }
        }

        $result = (new LiveServerFileScanner)->scanWith(
            fn (string $dir): array => $listing[$dir] ?? [],
            fn (string $file): ?string => null,
            '/site',
        );

        $deepReasons = array_values(array_filter(
            $result['incomplete'],
            fn (string $reason): bool => str_contains($reason, 'deeper than'),
        ));

        $this->assertCount(1, $deepReasons, 'One sentence should cover every folder it applied to.');
        $this->assertStringContainsString('folders deeper than', $deepReasons[0]);
    }

    // ---------------------------------------------------------------- the scan record and the page

    public function test_pressing_scan_queues_the_work_and_records_it_as_waiting(): void
    {
        Queue::fake();
        $website = Website::factory()->verified()->create();

        $scan = WebsiteScan::create([
            'workspace_id' => $website->workspace_id,
            'website_id' => $website->id,
            'trigger_type' => 'manual',
            'status' => WebsiteScan::STATUS_QUEUED,
        ]);
        ScanWebsiteForMalwareJob::dispatch($website->id, true, $scan->id);

        Queue::assertPushed(ScanWebsiteForMalwareJob::class, fn (ScanWebsiteForMalwareJob $job): bool => $job->scanId === $scan->id);
        $this->assertTrue($scan->isInProgress());
        $this->assertNull($scan->percent(), 'No figure is shown before the work has been counted.');
    }

    public function test_the_progress_page_shows_a_running_scan_with_its_stage_and_percentage(): void
    {
        $website = Website::factory()->verified()->create();
        $user = User::factory()->create();
        $website->workspace->members()->attach($user->id, ['role' => 'owner']);

        WebsiteScan::create([
            'workspace_id' => $website->workspace_id,
            'website_id' => $website->id,
            'trigger_type' => 'manual',
            'status' => WebsiteScan::STATUS_RUNNING,
            'stage' => 'Reading the code files it found',
            'progress_done' => 40,
            'progress_total' => 100,
            'dirs_listed' => 12,
            'started_at' => now(),
        ]);

        $this->actingAs($user)
            ->get(SecurityScans::getUrl(tenant: $website->workspace))
            ->assertOk()
            ->assertSee('Scanning now')
            ->assertSee($website->domain)
            ->assertSee('Reading the code files it found')
            ->assertSee('40%')
            ->assertSee('wire:poll.3s', false);
    }

    public function test_the_page_lists_what_a_finished_scan_found_and_what_it_missed(): void
    {
        $website = Website::factory()->verified()->create();
        $user = User::factory()->create();
        $website->workspace->members()->attach($user->id, ['role' => 'owner']);

        WebsiteScan::create([
            'workspace_id' => $website->workspace_id,
            'website_id' => $website->id,
            'trigger_type' => 'manual',
            'status' => WebsiteScan::STATUS_COMPLETED_WITH_WARNINGS,
            'critical_count' => 1,
            'files_read' => 379,
            'files_seen' => 7928,
            'dirs_listed' => 176,
            'findings' => [[
                'severity' => 'CRITICAL',
                'label' => 'Obfuscated eval(base64_decode) Payload',
                'location' => '/home/site/public_html/kaji.php',
                'line' => 16,
            ]],
            'incomplete_reasons' => ['3 folders deeper than 6 levels were not opened.'],
            'started_at' => now()->subMinutes(4),
            'completed_at' => now(),
            'duration_seconds' => 253,
        ]);

        $this->actingAs($user)
            ->get(SecurityScans::getUrl(tenant: $website->workspace))
            ->assertOk()
            ->assertSee('1 high-risk file found')
            ->assertSee('/home/site/public_html/kaji.php')
            ->assertSee('line 16')
            ->assertSee('This scan could not look at everything')
            ->assertSee('3 folders deeper than 6 levels were not opened.')
            ->assertSee('379');
    }

    public function test_a_scan_that_could_not_look_everywhere_does_not_pass_as_complete(): void
    {
        $scan = new WebsiteScan(['status' => WebsiteScan::STATUS_COMPLETED_WITH_WARNINGS, 'critical_count' => 0, 'warnings_count' => 0]);

        $this->assertSame('Finished, with gaps', $scan->statusLabel());
        $this->assertSame('warning', $scan->statusColor());
    }

    public function test_a_second_scan_of_the_same_site_is_refused_while_one_is_running(): void
    {
        $website = Website::factory()->verified()->create();

        $first = WebsiteScan::create([
            'workspace_id' => $website->workspace_id,
            'website_id' => $website->id,
            'trigger_type' => 'manual',
            'status' => WebsiteScan::STATUS_RUNNING,
            'stage' => 'Reading the code files it found',
            'started_at' => now(),
            'progress_updated_at' => now(),
        ]);

        $this->assertNotNull(WebsiteScan::inProgressFor($website->id));
        $this->assertSame($first->id, WebsiteScan::inProgressFor($website->id)->id);
    }

    public function test_a_site_with_no_scan_running_is_free_to_start_one(): void
    {
        $website = Website::factory()->verified()->create();

        WebsiteScan::create([
            'workspace_id' => $website->workspace_id,
            'website_id' => $website->id,
            'trigger_type' => 'manual',
            'status' => WebsiteScan::STATUS_COMPLETED,
            'completed_at' => now(),
        ]);

        $this->assertNull(WebsiteScan::inProgressFor($website->id));
    }

    public function test_a_queued_scan_nobody_picked_up_is_reported_as_failed(): void
    {
        $website = Website::factory()->verified()->create();

        $scan = WebsiteScan::create([
            'workspace_id' => $website->workspace_id,
            'website_id' => $website->id,
            'trigger_type' => 'manual',
            'status' => WebsiteScan::STATUS_QUEUED,
            'stage' => 'Waiting for a worker to pick it up',
        ]);
        $scan->forceFill(['created_at' => now()->subMinutes(WebsiteScan::QUEUED_STALE_MINUTES + 1)])->saveQuietly();

        WebsiteScan::failStaleScans();

        $fresh = $scan->fresh();
        $this->assertSame(WebsiteScan::STATUS_FAILED, $fresh->status);
        $this->assertStringContainsString('queue worker', (string) $fresh->error_message);
        $this->assertFalse($fresh->isInProgress(), 'A dead scan must stop showing as in progress.');
    }

    public function test_a_running_scan_that_stopped_reporting_is_reported_as_failed(): void
    {
        $website = Website::factory()->verified()->create();

        $scan = WebsiteScan::create([
            'workspace_id' => $website->workspace_id,
            'website_id' => $website->id,
            'trigger_type' => 'manual',
            'status' => WebsiteScan::STATUS_RUNNING,
            'stage' => 'Reading the code files it found',
            'started_at' => now()->subHour(),
            'progress_updated_at' => now()->subMinutes(WebsiteScan::RUNNING_STALE_MINUTES + 1),
        ]);

        WebsiteScan::failStaleScans();

        $this->assertSame(WebsiteScan::STATUS_FAILED, $scan->fresh()->status);
        $this->assertStringContainsString('stopped reporting', (string) $scan->fresh()->error_message);
    }

    public function test_a_scan_still_reporting_is_left_alone(): void
    {
        $website = Website::factory()->verified()->create();

        $scan = WebsiteScan::create([
            'workspace_id' => $website->workspace_id,
            'website_id' => $website->id,
            'trigger_type' => 'manual',
            'status' => WebsiteScan::STATUS_RUNNING,
            'started_at' => now()->subMinutes(2),
            'progress_updated_at' => now()->subSeconds(5),
        ]);

        WebsiteScan::failStaleScans();

        $this->assertSame(WebsiteScan::STATUS_RUNNING, $scan->fresh()->status);
    }

    public function test_what_has_been_found_is_written_while_the_scan_is_still_reading(): void
    {
        $website = Website::factory()->verified()->create();
        $scan = WebsiteScan::create([
            'workspace_id' => $website->workspace_id,
            'website_id' => $website->id,
            'trigger_type' => 'manual',
            'status' => WebsiteScan::STATUS_RUNNING,
            'started_at' => now(),
        ]);

        $progress = new ScanProgressReporter($scan, saveEverySeconds: 0);
        $progress->total(10);
        $progress->done(4, criticalSoFar: 2, warningsSoFar: 1);

        $fresh = $scan->fresh();
        $this->assertSame(4, $fresh->progress_done);
        $this->assertSame(2, $fresh->critical_count, 'The page should be able to show a count rising mid-scan.');
        $this->assertSame(1, $fresh->warnings_count);
        $this->assertSame(40, $fresh->percent());
    }

    public function test_the_running_scan_shows_what_it_has_found_so_far(): void
    {
        $website = Website::factory()->verified()->create();
        $user = User::factory()->create();
        $website->workspace->members()->attach($user->id, ['role' => 'owner']);

        WebsiteScan::create([
            'workspace_id' => $website->workspace_id,
            'website_id' => $website->id,
            'trigger_type' => 'manual',
            'status' => WebsiteScan::STATUS_RUNNING,
            'stage' => 'Reading the code files it found',
            'progress_done' => 120,
            'progress_total' => 400,
            'critical_count' => 2,
            'started_at' => now(),
            'progress_updated_at' => now(),
        ]);

        $this->actingAs($user)
            ->get(SecurityScans::getUrl(tenant: $website->workspace))
            ->assertOk()
            ->assertSee('30%')
            ->assertSee('2')
            ->assertSee('high-risk so far');
    }

    public function test_websites_needing_attention_are_listed_before_the_quiet_ones(): void
    {
        $workspace = Website::factory()->verified()->create(['domain' => 'clean.test'])->workspace;
        $clean = Website::query()->where('domain', 'clean.test')->sole();
        $threat = Website::factory()->verified()->create(['workspace_id' => $workspace->id, 'domain' => 'hacked.test']);
        $never = Website::factory()->verified()->create(['workspace_id' => $workspace->id, 'domain' => 'unscanned.test']);

        $this->finishedScanFor($clean, critical: 0);
        $this->finishedScanFor($threat, critical: 3);

        $user = User::factory()->create();
        $workspace->members()->attach($user->id, ['role' => 'owner']);
        $this->actingAs($user);
        Filament::setTenant($workspace);

        $order = app(SecurityScans::class)->websiteReports()->pluck('domain')->all();

        // Threats first, then the unknown, and a site confirmed clean last: never having looked is a
        // weaker answer than having looked and found nothing.
        $this->assertSame(['hacked.test', 'unscanned.test', 'clean.test'], $order);
        $this->assertSame(0, $threat->fresh()->scanAttentionRank());
        $this->assertSame(3, $never->fresh()->scanAttentionRank());
    }

    public function test_the_strip_above_the_list_counts_the_whole_portfolio(): void
    {
        $workspace = Website::factory()->verified()->create(['domain' => 'a.test'])->workspace;
        $a = Website::query()->where('domain', 'a.test')->sole();
        $b = Website::factory()->verified()->create(['workspace_id' => $workspace->id, 'domain' => 'b.test']);
        Website::factory()->verified()->create(['workspace_id' => $workspace->id, 'domain' => 'c.test']);

        $this->finishedScanFor($a, critical: 2);
        $this->finishedScanFor($b, critical: 0);

        $user = User::factory()->create();
        $workspace->members()->attach($user->id, ['role' => 'owner']);
        $this->actingAs($user);
        Filament::setTenant($workspace);

        $summary = app(SecurityScans::class)->portfolioSummary();

        $this->assertSame(1, $summary['threats']);
        $this->assertSame(1, $summary['clean']);
        $this->assertSame(1, $summary['never']);
    }

    public function test_every_website_gets_its_own_collapsed_report_row(): void
    {
        $workspace = Website::factory()->verified()->create(['domain' => 'one.test'])->workspace;
        $first = Website::query()->where('domain', 'one.test')->sole();
        $second = Website::factory()->verified()->create(['workspace_id' => $workspace->id, 'domain' => 'two.test']);

        $this->finishedScanFor($first, critical: 1);
        $this->finishedScanFor($second, critical: 0);

        $user = User::factory()->create();
        $workspace->members()->attach($user->id, ['role' => 'owner']);

        $response = $this->actingAs($user)->get(SecurityScans::getUrl(tenant: $workspace));

        $response->assertOk()
            ->assertSee('Reports (2 websites)')
            ->assertSee('one.test')
            ->assertSee('two.test')
            ->assertSee('with threats')
            ->assertSee('nothing found');

        // Two accordion rows, and with more than one website none is forced open.
        $this->assertSame(2, substr_count($response->getContent(), 'class="sv-scan-acc"'));
    }

    public function test_a_never_scanned_website_still_appears_with_what_to_do(): void
    {
        $website = Website::factory()->verified()->create(['security_scan_enabled' => true, 'security_scan_hour' => 4]);
        $user = User::factory()->create();
        $website->workspace->members()->attach($user->id, ['role' => 'owner']);

        $this->actingAs($user)
            ->get(SecurityScans::getUrl(tenant: $website->workspace))
            ->assertOk()
            ->assertSee('Never scanned')
            ->assertSee('has not been scanned yet')
            ->assertSee('04:00');
    }

    /**
     * A finished scan attached to a website, as the reports list reads them.
     */
    private function finishedScanFor(Website $website, int $critical): WebsiteScan
    {
        return WebsiteScan::create([
            'workspace_id' => $website->workspace_id,
            'website_id' => $website->id,
            'trigger_type' => 'manual',
            'status' => WebsiteScan::STATUS_COMPLETED,
            'critical_count' => $critical,
            'files_read' => 50,
            'files_seen' => 200,
            'dirs_listed' => 10,
            'findings' => $critical > 0 ? [[
                'severity' => 'CRITICAL',
                'label' => 'Obfuscated eval(base64_decode) Payload',
                'location' => '/home/site/public_html/shell.php',
                'line' => 16,
            ]] : null,
            'started_at' => now()->subMinutes(2),
            'completed_at' => now(),
            'duration_seconds' => 120,
        ]);
    }

    /**
     * Runs the real walk over an in-memory server, so the traversal is exercised without a server.
     *
     * @param  array<string, array<int, array{name: string, type: string, size?: int}>>  $listing
     * @param  array<string, string>  $files
     * @return array{findings: array<int, array<string, mixed>>, dirs_listed: int, files_seen: int, files_read: int, files_skipped: int, incomplete: list<string>}
     */
    private function scanTree(array $listing, array $files): array
    {
        return (new LiveServerFileScanner)->scanWith(
            fn (string $dir): array => $listing[$dir] ?? [],
            function (string $path) use ($files): ?string {
                if (! array_key_exists($path, $files)) {
                    throw new \RuntimeException('the server would not send this file');
                }

                return $files[$path];
            },
            '/site',
        );
    }
}
