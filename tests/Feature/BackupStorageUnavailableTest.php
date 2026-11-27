<?php

namespace Tests\Feature;

use App\Enums\BackupRunStatus;
use App\Enums\BillingCycle;
use App\Enums\PaymentGateway;
use App\Enums\StorageDriver;
use App\Enums\SubscriptionStatus;
use App\Filament\App\Widgets\StorageConnectionAlertWidget;
use App\Jobs\Backup\ExecuteBackupRunJob;
use App\Models\BackupPolicy;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Storage\StorageAdapterManager;
use Filament\Facades\Filament;
use Google\Client as GoogleClient;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Psr\Http\Message\RequestInterface;
use Tests\TestCase;

class BackupStorageUnavailableTest extends TestCase
{
    use RefreshDatabase;

    private const SIGNED_OUT_MESSAGE = 'Google Drive is not connected: its sign-in has expired or was revoked. Open Storage Connections, edit "My Drive" and sign in to Google again.';

    /** @var list<string> */
    private array $googleRequests = [];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
    }

    public function test_a_backup_to_a_signed_out_google_drive_fails_before_copying_anything_from_the_website(): void
    {
        $policy = $this->policyBackingUpToGoogleDrive();
        $this->fakeGoogle(signedIn: false);

        ExecuteBackupRunJob::dispatchSync($policy->id, 'manual');

        $run = $policy->backupRuns()->sole();
        $this->assertSame(BackupRunStatus::Failed, $run->status);
        $this->assertSame('STORAGE_UNAVAILABLE', $run->error_code);
        $this->assertSame(self::SIGNED_OUT_MESSAGE.' This backup was not saved.', $run->error_message);
        $this->assertNull($run->server_profile, 'Nothing should have been read from the website.');
        $this->assertSame(['https://oauth2.googleapis.com/token'], $this->googleRequests);
        $this->assertSame(['health_status' => 'error', 'last_error' => self::SIGNED_OUT_MESSAGE], $policy->storageConnection->fresh()->only('health_status', 'last_error'));
    }

    public function test_a_backup_whose_upload_fails_is_not_kept_on_this_machine_or_shown_as_completed(): void
    {
        $policy = $this->policyBackingUpToGoogleDrive();
        $this->fakeGoogle(signedIn: true, driveAnswersWith: 503);

        ExecuteBackupRunJob::dispatchSync($policy->id, 'manual');

        $run = $policy->backupRuns()->sole();
        $this->assertSame(BackupRunStatus::Failed, $run->status);
        $this->assertSame('STORAGE_UNAVAILABLE', $run->error_code);
        $this->assertStringStartsWith('Uploading to "My Drive" failed: ', $run->error_message);
        $this->assertStringEndsWith('This backup was not saved.', $run->error_message);
        $this->assertSame(0, $run->artifacts()->count());
        $this->assertSame([], Storage::disk('local')->allFiles('vault-mirror'));
        $this->assertSame('error', $policy->storageConnection->fresh()->health_status);
    }

    public function test_a_signed_in_google_drive_clears_an_earlier_connection_error_before_the_next_backup(): void
    {
        $storage = $this->policyBackingUpToGoogleDrive()->storageConnection;
        $storage->update(['health_status' => 'error', 'last_error' => self::SIGNED_OUT_MESSAGE]);
        $this->fakeGoogle(signedIn: true);

        StorageAdapterManager::ensureReadyForUpload($storage);

        $this->assertSame(['health_status' => 'healthy', 'last_error' => null], $storage->fresh()->only('health_status', 'last_error'));
    }

    public function test_check_connection_reports_an_expired_google_sign_in_instead_of_a_sandbox_success(): void
    {
        $storage = $this->policyBackingUpToGoogleDrive()->storageConnection;
        $this->fakeGoogle(signedIn: false);

        $result = StorageAdapterManager::testConnection($storage);

        $this->assertFalse($result['ok']);
        $this->assertSame('Google OAuth error: Token has been expired or revoked.', $result['message']);
        $this->assertSame('error', $storage->fresh()->health_status);
    }

    public function test_the_dashboard_warns_about_a_storage_that_is_not_connected_and_links_to_it(): void
    {
        $storage = $this->policyBackingUpToGoogleDrive()->storageConnection;
        $owner = User::query()->findOrFail($storage->workspace->owner_id);
        $storage->workspace->members()->attach($owner->id, ['role' => 'owner']);
        $this->actingAs($owner);
        Filament::setTenant($storage->workspace);

        $this->assertFalse(StorageConnectionAlertWidget::canView());

        $storage->update(['health_status' => 'error', 'last_error' => self::SIGNED_OUT_MESSAGE]);

        $this->assertTrue(StorageConnectionAlertWidget::canView());
        Livewire::test(StorageConnectionAlertWidget::class)
            ->assertSee('Backups are failing: a backup storage is not connected')
            ->assertSee(self::SIGNED_OUT_MESSAGE)
            ->assertSee("/storage-connections/{$storage->id}/edit", escape: false);
    }

    private function policyBackingUpToGoogleDrive(): BackupPolicy
    {
        $policy = BackupPolicy::factory()->create();
        $policy->storageConnection->update([
            'name' => 'My Drive',
            'driver' => StorageDriver::GoogleDrive,
            'credentials' => ['client_id' => 'real-app.apps.googleusercontent.com', 'client_secret' => 'secret', 'refresh_token' => '1//0real-refresh-token', 'folder_id' => 'sitevaulta-backups'],
            'health_status' => 'healthy',
        ]);

        $plan = Plan::create(['code' => 'storage-test', 'name' => 'Test Plan', 'features' => []]);
        Subscription::create([
            'workspace_id' => $policy->workspace_id,
            'plan_id' => $plan->id,
            'status' => SubscriptionStatus::Trialing,
            'billing_cycle' => BillingCycle::Trial,
            'gateway' => PaymentGateway::None,
            'trial_starts_at' => now(),
            'trial_ends_at' => now()->addDays(7),
        ]);

        return $policy->fresh();
    }

    /**
     * Answers Google's sign-in endpoint as a signed-in or signed-out account and every Drive call with the given status.
     */
    private function fakeGoogle(bool $signedIn, int $driveAnswersWith = 200): void
    {
        $handler = function (RequestInterface $request) use ($signedIn, $driveAnswersWith) {
            $url = (string) $request->getUri()->withQuery('');
            $this->googleRequests[] = $url;

            if ($url === 'https://oauth2.googleapis.com/token') {
                return Create::promiseFor($signedIn
                    ? new Response(200, ['Content-Type' => 'application/json'], json_encode(['access_token' => 'ya29.test', 'expires_in' => 3600, 'token_type' => 'Bearer']))
                    : new Response(400, ['Content-Type' => 'application/json'], json_encode(['error' => 'invalid_grant', 'error_description' => 'Token has been expired or revoked.'])));
            }

            return Create::promiseFor(new Response($driveAnswersWith, ['Content-Type' => 'application/json'], json_encode(['error' => ['code' => $driveAnswersWith, 'message' => 'Backend Error']])));
        };

        $this->app->bind(GoogleClient::class, function () use ($handler): GoogleClient {
            $client = new GoogleClient;
            $client->setHttpClient(new GuzzleClient(['handler' => HandlerStack::create($handler), 'http_errors' => false]));

            return $client;
        });
    }
}
