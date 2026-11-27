<?php

namespace Tests\Feature;

use App\Enums\BackupRunStatus;
use App\Enums\BillingCycle;
use App\Enums\PaymentGateway;
use App\Enums\StorageDriver;
use App\Enums\SubscriptionStatus;
use App\Jobs\Backup\ExecuteBackupRunJob;
use App\Jobs\Backup\PruneExpiredBackupsJob;
use App\Models\BackupArtifact;
use App\Models\BackupChain;
use App\Models\BackupPolicy;
use App\Models\BackupRun;
use App\Models\Plan;
use App\Models\StorageConnection;
use App\Models\Subscription;
use App\Services\Storage\StorageAdapterManager;
use Google\Client as GoogleClient;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Psr\Http\Message\RequestInterface;
use Tests\TestCase;

/**
 * A backup is only real once the customer's own storage confirms it holds the archive, and an expired backup is
 * only gone once that storage has really deleted it. Both used to be decided by looking at a copy on this machine.
 */
class BackupRemoteStorageVerificationTest extends TestCase
{
    use RefreshDatabase;

    private const ARCHIVE_ID = 'drive-file-1';

    private const ARCHIVE_BYTES = 'the bytes Google Drive is holding';

    /** @var list<string> */
    private array $driveCalls = [];

    /** @var array<string, mixed> */
    private array $driveArchive = [];

    private int $deleteAnswersWith = 204;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
    }

    public function test_an_archive_google_drive_confirms_is_verified(): void
    {
        [$storage, $localPath, $contents] = $this->storageAndArchive();
        $this->fakeDrive(['size' => (string) strlen($contents), 'md5Checksum' => md5($contents)]);

        $upload = $this->uploadArchive($storage, $localPath);
        $result = $this->verifyArchive($storage, $upload);

        $this->assertTrue($result['ok'], (string) $result['reason']);
        $this->assertSame(strlen($contents), $result['remote_size']);
        $this->assertSame(md5($contents), $result['remote_checksum']);
        $this->assertSame(self::ARCHIVE_ID, $upload['remote_file_id']);
        $this->assertContains('GET https://www.googleapis.com/drive/v3/files/'.self::ARCHIVE_ID, $this->driveCalls);
    }

    public function test_an_archive_google_drive_holds_only_part_of_is_not_verified(): void
    {
        [$storage, $localPath, $contents] = $this->storageAndArchive();
        $this->fakeDrive(['size' => '12', 'md5Checksum' => md5($contents)]);

        $result = $this->verifyArchive($storage, $this->uploadArchive($storage, $localPath));

        $this->assertFalse($result['ok']);
        $this->assertSame('Google Drive holds 12 bytes of it but the archive is '.strlen($contents).' bytes.', $result['reason']);
    }

    public function test_an_archive_whose_contents_differ_in_google_drive_is_not_verified(): void
    {
        [$storage, $localPath, $contents] = $this->storageAndArchive();
        $this->fakeDrive(['size' => (string) strlen($contents), 'md5Checksum' => md5('something else entirely')]);

        $result = $this->verifyArchive($storage, $this->uploadArchive($storage, $localPath));

        $this->assertFalse($result['ok']);
        $this->assertSame('the copy in Google Drive does not match the archive that was uploaded.', $result['reason']);
    }

    public function test_an_archive_missing_from_google_drive_is_not_verified(): void
    {
        [$storage, $localPath] = $this->storageAndArchive();
        $this->fakeDrive(['missing' => true]);

        $result = $this->verifyArchive($storage, $this->uploadArchive($storage, $localPath));

        $this->assertFalse($result['ok']);
        $this->assertSame('the archive is not in the Google Drive folder it was uploaded to.', $result['reason']);
    }

    public function test_an_archive_in_the_google_drive_trash_is_not_verified(): void
    {
        [$storage, $localPath, $contents] = $this->storageAndArchive();
        $this->fakeDrive(['size' => (string) strlen($contents), 'md5Checksum' => md5($contents), 'trashed' => true]);

        $result = $this->verifyArchive($storage, $this->uploadArchive($storage, $localPath));

        $this->assertFalse($result['ok']);
        $this->assertSame('the archive is in the Google Drive trash.', $result['reason']);
    }

    public function test_a_backup_to_a_real_provider_leaves_no_copy_on_this_machine(): void
    {
        [$storage, $localPath, $contents] = $this->storageAndArchive();
        $this->fakeDrive(['size' => (string) strlen($contents), 'md5Checksum' => md5($contents)]);

        $this->uploadArchive($storage, $localPath);

        $this->assertSame(
            [],
            Storage::disk('local')->allFiles('vault-mirror'),
            'The server running this application must not hold the customer archive.'
        );
    }

    public function test_a_download_reads_the_archive_back_out_of_google_drive(): void
    {
        [$storage] = $this->storageAndArchive();
        $this->fakeDrive([
            'size' => (string) strlen(self::ARCHIVE_BYTES),
            'md5Checksum' => md5(self::ARCHIVE_BYTES),
        ]);

        $artifact = BackupArtifact::create([
            'workspace_id' => $storage->workspace_id,
            'backup_run_id' => BackupRun::factory()->create()->id,
            'storage_connection_id' => $storage->id,
            'remote_path' => 'sitevaulta-backups/acme/site.test/chain-1/archive.zip',
            'remote_file_id' => self::ARCHIVE_ID,
            'file_name' => 'archive.zip',
            'size_bytes' => strlen(self::ARCHIVE_BYTES),
            'sha256_checksum' => hash('sha256', self::ARCHIVE_BYTES),
            'verification_status' => 'verified',
        ]);

        $stream = StorageAdapterManager::openArtifactReadStream($artifact);

        $this->assertIsResource($stream, 'A download must be servable with no local copy at all.');
        $this->assertSame(self::ARCHIVE_BYTES, stream_get_contents($stream));
        fclose($stream);
        $this->assertSame([], Storage::disk('local')->allFiles('vault-mirror'));
    }

    public function test_a_backup_google_drive_cannot_confirm_fails_instead_of_completing(): void
    {
        $policy = $this->policyBackingUpToGoogleDrive();
        $this->fakeDrive(['missing' => true]);

        ExecuteBackupRunJob::dispatchSync($policy->id, 'manual');

        $run = $policy->backupRuns()->sole();
        $this->assertSame(BackupRunStatus::Failed, $run->status);
        $this->assertSame(
            'The backup could not be verified in storage: the archive is not in the Google Drive folder it was uploaded to.',
            $run->error_message
        );
        $this->assertSame(0, $run->artifacts()->count(), 'An unverified backup must not be recorded as an artifact.');
    }

    public function test_retention_deletes_the_archive_from_google_drive_itself(): void
    {
        [$chain, $artifact] = $this->expiredChainOnGoogleDrive();
        $this->fakeDrive(['size' => (string) $artifact->size_bytes, 'md5Checksum' => md5('archive')]);

        (new PruneExpiredBackupsJob)->handle();

        $this->assertContains('DELETE https://www.googleapis.com/drive/v3/files/'.self::ARCHIVE_ID, $this->driveCalls);
        $this->assertSame('deleted', $artifact->fresh()->verification_status);
        $this->assertNull($artifact->fresh()->deletion_error);
        $this->assertTrue($artifact->fresh()->backupRun->is_pruned);
        $this->assertSame('expired', $chain->fresh()->status);
    }

    public function test_retention_keeps_the_record_when_the_storage_will_not_delete_the_archive(): void
    {
        [$chain, $artifact] = $this->expiredChainOnGoogleDrive();
        $this->fakeDrive(['size' => (string) $artifact->size_bytes, 'md5Checksum' => md5('archive')]);
        $this->deleteAnswersWith = 403;

        (new PruneExpiredBackupsJob)->handle();

        $fresh = $artifact->fresh();
        $this->assertSame('deletion_failed', $fresh->verification_status);
        $this->assertStringContainsString('the storage would not delete it', (string) $fresh->deletion_error);
        $this->assertFalse($fresh->backupRun->is_pruned, 'A file still in the customer storage must stay on the books.');
        $this->assertNotSame('expired', $chain->fresh()->status);
        $this->assertSame(
            $artifact->size_bytes,
            $fresh->storageConnection->quota_used_bytes,
            'Space that was never freed must not be given back.'
        );
        $this->assertTrue(
            DB::table('notifications')->where('data', 'like', '%could not be deleted%')->exists(),
            'The workspace should be told its expired backups are still taking up space.'
        );
    }

    /**
     * @return array{0: StorageConnection, 1: string, 2: string}
     */
    private function storageAndArchive(): array
    {
        $storage = $this->policyBackingUpToGoogleDrive()->storageConnection;
        $contents = 'a pretend backup archive';
        $localPath = tempnam(sys_get_temp_dir(), 'sv_verify_').'.zip';
        file_put_contents($localPath, $contents);

        return [$storage, $localPath, $contents];
    }

    /**
     * @return array{uploaded: bool, size_bytes: int, remote_path: string, remote_file_id: ?string, local_md5: ?string}
     */
    private function uploadArchive(StorageConnection $storage, string $localPath): array
    {
        return StorageAdapterManager::uploadArtifactFile(
            storage: $storage,
            localFilePath: $localPath,
            remoteObjectPath: 'sitevaulta-backups/acme/site.test/chain-1/archive.zip'
        );
    }

    /**
     * @param  array{size_bytes: int, remote_path: string, remote_file_id: ?string, local_md5: ?string}  $upload
     * @return array{ok: bool, reason: ?string, remote_size: ?int, remote_checksum: ?string}
     */
    private function verifyArchive(StorageConnection $storage, array $upload): array
    {
        return StorageAdapterManager::verifyRemoteArtifact(
            storage: $storage,
            remoteObjectPath: $upload['remote_path'],
            expectedSizeBytes: $upload['size_bytes'],
            remoteFileId: $upload['remote_file_id'],
            expectedChecksum: $upload['local_md5']
        );
    }

    /**
     * A chain whose only run is long past its retention date, with a newer full backup so retention is allowed
     * to let the old one go.
     *
     * @return array{0: BackupChain, 1: BackupArtifact}
     */
    private function expiredChainOnGoogleDrive(): array
    {
        $policy = $this->policyBackingUpToGoogleDrive();

        $chain = BackupChain::create([
            'workspace_id' => $policy->workspace_id,
            'website_id' => $policy->website_id,
            'backup_policy_id' => $policy->id,
            'status' => 'sealed',
            'expires_at' => now()->subDays(10),
        ]);

        $expiredRun = BackupRun::factory()->create([
            'backup_policy_id' => $policy->id,
            'backup_chain_id' => $chain->id,
            'retention_expires_at' => now()->subDays(10),
            'is_pruned' => false,
        ]);

        // The newer chain and full backup that make the expired one safe to drop.
        $newerChain = BackupChain::create([
            'workspace_id' => $policy->workspace_id,
            'website_id' => $policy->website_id,
            'backup_policy_id' => $policy->id,
            'status' => 'active',
        ]);

        BackupRun::factory()->create([
            'backup_policy_id' => $policy->id,
            'backup_chain_id' => $newerChain->id,
            'retention_expires_at' => now()->addDays(10),
            'is_pruned' => false,
        ]);

        $artifact = BackupArtifact::create([
            'workspace_id' => $policy->workspace_id,
            'backup_run_id' => $expiredRun->id,
            'storage_connection_id' => $policy->storage_connection_id,
            'remote_path' => 'sitevaulta-backups/acme/site.test/chain-1/archive.zip',
            'remote_file_id' => self::ARCHIVE_ID,
            'file_name' => 'archive.zip',
            'size_bytes' => 2048,
            'sha256_checksum' => str_repeat('a', 64),
            'verification_status' => 'verified',
        ]);

        $policy->storageConnection->update(['quota_used_bytes' => 2048]);

        return [$chain, $artifact];
    }

    private function policyBackingUpToGoogleDrive(): BackupPolicy
    {
        $policy = BackupPolicy::factory()->create();
        $policy->storageConnection->update([
            'name' => 'My Drive',
            'driver' => StorageDriver::GoogleDrive,
            'credentials' => [
                'client_id' => 'real-app.apps.googleusercontent.com',
                'client_secret' => 'secret',
                'refresh_token' => '1//0real-refresh-token',
                'folder_id' => 'sitevaulta-backups',
            ],
            'health_status' => 'healthy',
        ]);

        $plan = Plan::create(['code' => 'verify-test-'.uniqid(), 'name' => 'Test Plan', 'features' => []]);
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
     * Answers Google Drive: the backup folder, the upload, and what Drive says it holds for the stored archive.
     *
     * @param  array{size?: string, md5Checksum?: string, trashed?: bool, missing?: bool}  $archive
     */
    private function fakeDrive(array $archive = []): void
    {
        $this->driveArchive = $archive;

        $handler = function (RequestInterface $request) {
            $method = $request->getMethod();
            $url = (string) $request->getUri()->withQuery('');
            $this->driveCalls[] = "{$method} {$url}";

            if ($url === 'https://oauth2.googleapis.com/token') {
                return $this->driveJson(['access_token' => 'ya29.test', 'expires_in' => 3600, 'token_type' => 'Bearer']);
            }

            // The archive Drive is holding, asked for by the id handed back at upload.
            if ($url === 'https://www.googleapis.com/drive/v3/files/'.self::ARCHIVE_ID) {
                // Downloading its contents rather than its metadata.
                if (str_contains((string) $request->getUri()->getQuery(), 'alt=media')) {
                    return Create::promiseFor(new Response(200, ['Content-Type' => 'application/zip'], self::ARCHIVE_BYTES));
                }

                if ($method === 'DELETE') {
                    return $this->deleteAnswersWith === 204
                        ? $this->driveJson([], 204)
                        : $this->driveJson(['error' => ['code' => 403, 'message' => 'Insufficient permission']], 403);
                }

                if ($this->driveArchive['missing'] ?? false) {
                    return $this->driveJson(['error' => ['code' => 404, 'message' => 'File not found']], 404);
                }

                return $this->driveJson([
                    'id' => self::ARCHIVE_ID,
                    'name' => 'archive.zip',
                    'size' => $this->driveArchive['size'] ?? '0',
                    'md5Checksum' => $this->driveArchive['md5Checksum'] ?? null,
                    'trashed' => $this->driveArchive['trashed'] ?? false,
                ]);
            }

            // Resolving the backup folder: not a folder id, so it is looked up by name instead.
            if (str_starts_with($url, 'https://www.googleapis.com/drive/v3/files/')) {
                return $this->driveJson(['error' => ['code' => 404, 'message' => 'File not found']], 404);
            }

            if ($url === 'https://www.googleapis.com/drive/v3/files' && $method === 'GET') {
                return $this->driveJson(['files' => [['id' => 'backup-folder', 'name' => 'sitevaulta-backups']]]);
            }

            // The upload itself.
            return $this->driveJson(['id' => self::ARCHIVE_ID, 'name' => 'archive.zip']);
        };

        $this->app->bind(GoogleClient::class, function () use ($handler): GoogleClient {
            $client = new GoogleClient;
            $client->setHttpClient(new GuzzleClient(['handler' => HandlerStack::create($handler), 'http_errors' => false]));

            return $client;
        });
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function driveJson(array $body, int $status = 200): PromiseInterface
    {
        return Create::promiseFor(new Response($status, ['Content-Type' => 'application/json'], json_encode($body)));
    }
}
