<?php

namespace Tests\Feature;

use App\Enums\BackupRunStatus;
use App\Enums\BillingCycle;
use App\Enums\DatabaseDriver;
use App\Enums\FileProtocol;
use App\Enums\PaymentGateway;
use App\Enums\SubscriptionStatus;
use App\Filament\App\Resources\BackupRuns\Pages\ListBackupRuns;
use App\Jobs\Backup\ExecuteBackupRunJob;
use App\Models\BackupPolicy;
use App\Models\BackupRun;
use App\Models\Plan;
use App\Models\ServerConnection;
use App\Models\Subscription;
use App\Models\User;
use App\Models\Website;
use App\Services\Backup\ServerProfileCollector;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class ServerProfileTest extends TestCase
{
    use RefreshDatabase;

    private string $stagedFilesDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->stagedFilesDir = sys_get_temp_dir().'/sitevaulta-profile-test-'.uniqid();
        File::ensureDirectoryExists($this->stagedFilesDir.'/wp-includes');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->stagedFilesDir);

        parent::tearDown();
    }

    public function test_a_wordpress_site_is_recognised_with_its_version_when_the_version_file_is_in_the_backup(): void
    {
        file_put_contents($this->stagedFilesDir.'/wp-includes/version.php', "<?php\n\$wp_version = '6.6.2';\n");

        $application = app(ServerProfileCollector::class)->detectApplication(
            ['wp-config.php' => [], 'wp-includes/version.php' => [], 'index.php' => []],
            $this->stagedFilesDir,
        );

        $this->assertSame(['type' => 'wordpress', 'version' => '6.6.2', 'config_file' => 'wp-config.php', 'php_requirement' => null], $application);
    }

    public function test_an_incremental_backup_still_knows_the_site_is_wordpress_from_the_full_file_list(): void
    {
        $application = app(ServerProfileCollector::class)->detectApplication(['wp-config.php' => [], 'wp-content/uploads/a.jpg' => []], $this->stagedFilesDir);

        $this->assertSame('wordpress', $application['type']);
        $this->assertNull($application['version']);
    }

    public function test_a_laravel_site_is_recognised_with_its_php_requirement(): void
    {
        file_put_contents($this->stagedFilesDir.'/composer.json', json_encode(['require' => ['php' => '^8.2', 'laravel/framework' => '^11.0']]));

        $application = app(ServerProfileCollector::class)->detectApplication(['artisan' => [], 'composer.json' => [], '.env' => []], $this->stagedFilesDir);

        $this->assertSame(['type' => 'laravel', 'version' => '^11.0', 'config_file' => '.env', 'php_requirement' => '^8.2'], $application);
    }

    public function test_a_database_only_backup_says_the_kind_of_site_is_unknown_and_why(): void
    {
        $profile = app(ServerProfileCollector::class)->collect(ServerConnection::factory()->create(), ['__database_dump.sql' => []], $this->stagedFilesDir);

        $this->assertSame('unknown', $profile['application']['type']);
        $this->assertContains('No website files in this backup (database only), so the kind of site is unknown.', $profile['notes']);
    }

    public function test_the_ssh_inspection_output_is_read_into_php_web_server_os_and_cron_with_passwords_hidden(): void
    {
        $output = implode("\n", [
            '__PHP__', '8.2.12', '',
            '__EXTENSIONS__', '[PHP Modules]', 'curl', 'mbstring', 'mysqli', '', '[Zend Modules]',
            '__PHP_INSTALLED__', '8.1', '8.2',
            '__WEB__', 'nginx version: nginx/1.24.0',
            '__OS__', 'PRETTY_NAME="Ubuntu 24.04.1 LTS"',
            '__CRON__', '# m h dom mon dow command', '*/5 * * * * php /var/www/site/artisan schedule:run', '0 3 * * * mysqldump -u shop -pS3cret shop > /tmp/shop.sql',
            '__END__',
        ]);

        $parsed = ServerProfileCollector::parseSshProbeOutput($output);

        $this->assertSame('8.2.12', $parsed['php']['version']);
        $this->assertSame(['curl', 'mbstring', 'mysqli'], $parsed['php']['extensions']);
        $this->assertSame(['8.1', '8.2'], $parsed['php']['installed_versions']);
        $this->assertSame('nginx/1.24.0', $parsed['web_server']);
        $this->assertSame('Ubuntu 24.04.1 LTS', $parsed['operating_system']);
        $this->assertSame([
            ['schedule' => '*/5 * * * *', 'command' => 'php /var/www/site/artisan schedule:run'],
            ['schedule' => '0 3 * * *', 'command' => 'mysqldump -u shop -p*** shop > /tmp/shop.sql'],
        ], $parsed['cron_jobs']);
    }

    public function test_a_cpanel_account_is_recorded_with_domains_php_version_databases_and_cron(): void
    {
        $connection = $this->cpanelConnection();
        Http::fake([
            // The shape a real cPanel server answers with for format=list.
            '*/execute/DomainInfo/domains_data*' => Http::response(['status' => 1, 'data' => [
                ['type' => 'main_domain', 'domain' => 'shop.example', 'documentroot' => '/home/shopuser/public_html', 'phpversion' => 'ea-php82'],
                ['type' => 'addon_domain', 'domain' => 'blog.example', 'documentroot' => '/home/shopuser/blog.example', 'phpversion' => 'ea-php74'],
            ]]),
            '*/execute/LangPHP/php_get_vhost_versions*' => Http::response(['status' => 1, 'data' => [
                ['vhost' => 'blog.example', 'version' => 'ea-php74'],
                ['vhost' => 'shop.example', 'version' => 'ea-php82'],
            ]]),
            '*/execute/Mysql/list_databases*' => Http::response(['status' => 1, 'data' => [['database' => 'shopuser_wp', 'disk_usage' => 5242880]]]),
            '*/execute/Mysql/list_users*' => Http::response(['status' => 1, 'data' => [['user' => 'shopuser_wp', 'databases' => ['shopuser_wp']]]]),
            '*/execute/Mysql/get_server_information*' => Http::response(['status' => 1, 'data' => ['version' => '10.6.18-MariaDB']]),
            '*/json-api/cpanel*' => Http::response(['cpanelresult' => ['data' => [
                ['minute' => '*/15', 'hour' => '*', 'day' => '*', 'month' => '*', 'weekday' => '*', 'command' => 'wget -q https://shop.example/wp-cron.php?token=abc123'],
            ]]]),
        ]);

        $profile = app(ServerProfileCollector::class)->collect($connection, ['wp-config.php' => []], $this->stagedFilesDir);

        $this->assertSame('ea-php82', $profile['php']['version']);
        $this->assertSame('/home/shopuser/public_html', $profile['cpanel']['domains'][0]['document_root']);
        $this->assertSame(['domain' => 'blog.example', 'type' => 'addon', 'document_root' => '/home/shopuser/blog.example'], $profile['cpanel']['domains'][1]);
        $this->assertSame(['shopuser_wp'], $profile['cpanel']['database_users'][0]['databases']);
        $this->assertSame(['driver' => 'mysql', 'version' => '10.6.18-MariaDB', 'name' => 'shopuser_wp'], $profile['database']);
        $this->assertSame([['schedule' => '*/15 * * * *', 'command' => 'wget -q https://shop.example/wp-cron.php?token=***']], $profile['cron_jobs']);
        $this->assertSame([], $profile['notes']);
    }

    public function test_a_cpanel_call_that_fails_is_noted_and_the_rest_is_still_recorded(): void
    {
        $connection = $this->cpanelConnection();
        Http::fake([
            '*/execute/LangPHP/php_get_vhost_versions*' => Http::response(['status' => 0, 'errors' => ['The LangPHP module is not available.']]),
            '*/execute/Mysql/get_server_information*' => Http::response(['status' => 1, 'data' => ['version' => '8.0.36']]),
            '*' => Http::response(['status' => 1, 'data' => []]),
        ]);

        $profile = app(ServerProfileCollector::class)->collect($connection, [], $this->stagedFilesDir);

        $this->assertNull($profile['php']['version']);
        $this->assertSame('8.0.36', $profile['database']['version']);
        $this->assertContains('cPanel PHP versions could not be read: cPanel UAPI LangPHP/php_get_vhost_versions failed: The LangPHP module is not available.', $profile['notes']);
    }

    public function test_a_file_backup_over_a_protocol_that_cannot_copy_files_fails_instead_of_completing_empty(): void
    {
        $policy = BackupPolicy::factory()->create();
        $this->subscribe($policy);
        $policy->serverConnection->update([
            'file_protocol' => FileProtocol::FtpFtps,
            'file_credentials' => ['host' => 'ftp.shop.example', 'username' => 'shop', 'password' => 'secret', 'root_path' => '/public_html'],
        ]);

        ExecuteBackupRunJob::dispatchSync($policy->id, 'manual');

        $run = $policy->backupRuns()->sole();
        $this->assertSame(BackupRunStatus::Failed, $run->status);
        $this->assertSame('Backing up website files over ftp_ftps is not available yet. Use SSH/SFTP or the cPanel API for files, or choose a database-only backup.', $run->error_message);
    }

    public function test_the_restore_guide_shows_the_recorded_server_with_cron_commands_escaped(): void
    {
        $run = BackupRun::factory()->create(['server_profile' => [
            'schema' => 1,
            'application' => ['type' => 'wordpress', 'version' => '6.6.2', 'php_requirement' => null],
            'php' => ['version' => '8.2.12'],
            'web_server' => 'nginx/1.24.0',
            'database' => ['version' => '10.6.18-MariaDB', 'name' => 'shop_wp', 'charset' => 'utf8mb4'],
            'cron_jobs' => [['schedule' => '*/5 * * * *', 'command' => 'php cron.php <script>alert(1)</script>']],
            'notes' => [],
        ]]);
        $owner = User::query()->findOrFail($run->workspace->owner_id);
        $run->workspace->members()->attach($owner->id, ['role' => 'owner']);
        $this->actingAs($owner);
        Filament::setTenant($run->workspace);

        Livewire::test(ListBackupRuns::class)
            ->mountTableAction('viewRestoreGuide', $run)
            ->assertMountedActionModalSeeHtml('Server this backup came from')
            ->assertMountedActionModalSeeHtml('Wordpress 6.6.2')
            ->assertMountedActionModalSeeHtml('8.2.12')
            ->assertMountedActionModalSeeHtml('10.6.18-MariaDB · shop_wp · utf8mb4')
            ->assertMountedActionModalSeeHtml('&lt;script&gt;alert(1)&lt;/script&gt;')
            ->assertMountedActionModalDontSeeHtml('<script>alert(1)</script>');
    }

    private function cpanelConnection(): ServerConnection
    {
        $website = Website::factory()->create(['domain' => 'shop.example']);

        return ServerConnection::factory()->create([
            'website_id' => $website->id,
            'file_protocol' => FileProtocol::CPanelApi,
            'file_credentials' => ['cpanel_url' => 'https://203.0.113.10:2083', 'username' => 'shopuser', 'api_token' => 'TOKEN123', 'root_path' => '/home/shopuser/public_html'],
            'db_driver' => DatabaseDriver::CPanelMySql,
            'db_credentials' => ['database' => 'wp'],
        ]);
    }

    private function subscribe(BackupPolicy $policy): void
    {
        $plan = Plan::create(['code' => 'profile-test', 'name' => 'Test Plan', 'features' => []]);
        Subscription::create([
            'workspace_id' => $policy->workspace_id,
            'plan_id' => $plan->id,
            'status' => SubscriptionStatus::Trialing,
            'billing_cycle' => BillingCycle::Trial,
            'gateway' => PaymentGateway::None,
            'trial_starts_at' => now(),
            'trial_ends_at' => now()->addDays(7),
        ]);
    }
}
