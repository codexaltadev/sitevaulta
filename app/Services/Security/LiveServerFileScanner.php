<?php

namespace App\Services\Security;

use App\Enums\FileProtocol;
use App\Models\ServerConnection;
use App\Services\Connectors\CPanelClient;
use Closure;
use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Net\SFTP;

/**
 * Walks a customer's live server read-only and reads the code files it finds, so the content signatures
 * actually run against a running site.
 *
 * Before this, a cPanel or SFTP scan listed four fixed directories and only compared file names, which
 * meant a web-shell in any other folder, or hidden inside a file with an ordinary name, was invisible.
 *
 * It only ever lists and reads. Nothing is created, changed, moved or deleted on the customer's server.
 */
class LiveServerFileScanner
{
    /**
     * Bounds, so one enormous site cannot scan forever or make tens of thousands of API calls. Whatever
     * a bound cuts off is reported, never quietly dropped.
     */
    public const MAX_DEPTH = 6;

    public const MAX_DIRS = 400;

    public const MAX_FILES_READ = 800;

    public const MAX_FILE_BYTES = 1048576;

    /**
     * Folders that only ever hold generated, vendored or version-control data. Reading them costs a great
     * deal and tells us nothing about whether the site was tampered with.
     */
    private const SKIP_DIR_NAMES = [
        'node_modules', 'vendor', '.git', '.svn', '.hg', 'bower_components', '.cache', '.npm', '.yarn',
    ];

    /**
     * Paths under the document root that hold compiled output: Blade views, caches and logs.
     */
    private const SKIP_RELATIVE_PREFIXES = [
        'storage/framework', 'storage/logs', 'bootstrap/cache',
    ];

    private const CODE_FILE_PATTERN = '/\.(php|phtml|php[57]|phar|js|cgi|pl|sh|inc|htaccess)$/i';

    private const EXECUTABLE_PATTERN = '/\.(php|phtml|php5|php7|phar|cgi|pl|sh)$/i';

    /**
     * @return array{findings: array<int, array<string, mixed>>, dirs_listed: int, files_seen: int, files_read: int, files_skipped: int, incomplete: list<string>}
     */
    public function scan(ServerConnection $conn, string $rootPath, ?ScanProgressReporter $progress = null): array
    {
        [$listDirectory, $readFile] = $this->adaptersFor($conn);

        return $this->scanWith($listDirectory, $readFile, $rootPath, $progress);
    }

    /**
     * The walk itself, given a way to list a folder and a way to read a file. Keeping the traversal apart
     * from the protocol is what lets it be exercised without a server to connect to.
     *
     * @param  Closure(string): array<int, array{name: string, type: string, size?: int}>  $listDirectory
     * @param  Closure(string): ?string  $readFile
     * @return array{findings: array<int, array<string, mixed>>, dirs_listed: int, files_seen: int, files_read: int, files_skipped: int, incomplete: list<string>}
     */
    public function scanWith(Closure $listDirectory, Closure $readFile, string $rootPath, ?ScanProgressReporter $progress = null): array
    {
        $rootPath = rtrim($rootPath, '/');

        $state = [
            'findings' => [],
            'dirs_listed' => 0,
            'files_seen' => 0,
            'files_read' => 0,
            'files_skipped' => 0,
            'incomplete' => [],
            'candidates' => [],
            'too_deep' => 0,
            'dir_cap_hit' => false,
        ];

        $progress?->stage('Looking through the folders on your server');
        $this->walk($listDirectory, $rootPath, $rootPath, 0, $state, $progress);

        // Shallow files first: a web-shell dropped in the document root matters more than one deep inside
        // a theme, and if a bound cuts the list short the important ones have already been read.
        usort($state['candidates'], fn (array $a, array $b): int => $a['depth'] <=> $b['depth']);

        $toRead = array_slice($state['candidates'], 0, self::MAX_FILES_READ);
        $notRead = count($state['candidates']) - count($toRead);

        if ($notRead > 0) {
            $state['files_skipped'] += $notRead;
            $state['incomplete'][] = "{$notRead} more code files were not read: this scan reads at most ".self::MAX_FILES_READ.' files.';
        }

        $progress?->stage('Reading the code files it found');
        $progress?->total(count($toRead));

        foreach ($toRead as $index => $candidate) {
            $this->inspectFile($readFile, $candidate, $state);
            [$critical, $warnings] = $this->countBySeverity($state['findings']);
            $progress?->done($index + 1, $critical, $warnings);
        }

        unset($state['candidates']);

        return $this->summariseCoverage($state);
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function walk(Closure $listDirectory, string $dir, string $rootPath, int $depth, array &$state, ?ScanProgressReporter $progress): void
    {
        if ($depth > self::MAX_DEPTH) {
            $state['too_deep']++;

            return;
        }

        if ($state['dirs_listed'] >= self::MAX_DIRS) {
            $state['dir_cap_hit'] = true;

            return;
        }

        try {
            $entries = $listDirectory($dir);
        } catch (\Throwable $e) {
            $state['incomplete'][] = "The folder {$dir} could not be opened: ".$e->getMessage();

            return;
        }

        $state['dirs_listed']++;
        $progress?->stage('Looking through the folders on your server ('.$state['dirs_listed'].' so far)');

        foreach ($entries as $entry) {
            $name = (string) ($entry['name'] ?? '');

            if ($name === '' || $name === '.' || $name === '..') {
                continue;
            }

            $path = $dir.'/'.$name;
            $relative = ltrim(substr($path, strlen($rootPath)), '/');

            if (($entry['type'] ?? '') === 'dir') {
                if ($this->shouldSkipDirectory($name, $relative)) {
                    continue;
                }

                $this->walk($listDirectory, $path, $rootPath, $depth + 1, $state, $progress);

                continue;
            }

            $state['files_seen']++;

            $this->checkFileName($name, $path, $relative, $state);

            if (! preg_match(self::CODE_FILE_PATTERN, $name)) {
                continue;
            }

            $size = (int) ($entry['size'] ?? 0);

            if ($size > self::MAX_FILE_BYTES) {
                $state['files_skipped']++;
                $state['incomplete'][] = "{$path} was not read: it is larger than 1 MB.";

                continue;
            }

            $state['candidates'][] = ['path' => $path, 'relative' => $relative, 'depth' => $depth];
        }

    }

    /**
     * Rules that need only the name, applied to every file whether or not its contents can be read.
     *
     * @param  array<string, mixed>  $state
     */
    private function checkFileName(string $name, string $path, string $relative, array &$state): void
    {
        $nameLower = strtolower($name);

        if (in_array($nameLower, WebsiteSecurityScannerService::knownWebShellFilenames(), true)) {
            $state['findings'][] = [
                'severity' => 'CRITICAL',
                'category' => 'PHP Web-Shell / Backdoor',
                'label' => "Known Web-Shell Filename Detected ({$name})",
                'location' => $path,
                'line' => 1,
                'confidence' => 'high',
                'evidence' => "The file name [{$name}] matches a web-shell that attackers are known to upload.",
                'recommendation' => 'Read-Only Alert: open this file on your server and inspect it. Nothing was changed.',
            ];
        }

        if ($this->isUploadPath($relative) && preg_match(self::EXECUTABLE_PATTERN, $nameLower)) {
            $state['findings'][] = [
                'severity' => 'HIGH',
                'category' => 'Executable Script in Uploads Directory',
                'label' => "Executable Script [{$name}] Found in an Uploads Folder",
                'location' => $path,
                'line' => 1,
                'confidence' => 'medium',
                'evidence' => "An executable script sits in [{$relative}], a folder meant for media and documents.",
                'recommendation' => 'Read-Only Alert: check why an executable script is in your uploads folder.',
            ];
        }
    }

    /**
     * @param  array{path: string, relative: string, depth: int}  $candidate
     * @param  array<string, mixed>  $state
     */
    private function inspectFile(Closure $readFile, array $candidate, array &$state): void
    {
        try {
            $content = $readFile($candidate['path']);
        } catch (\Throwable $e) {
            $state['files_skipped']++;
            $state['incomplete'][] = "{$candidate['path']} could not be read: ".$e->getMessage();

            return;
        }

        if (! is_string($content) || $content === '') {
            $state['files_skipped']++;

            return;
        }

        $state['files_read']++;

        foreach (WebsiteSecurityScannerService::scanFileContentString($content, $candidate['path']) as $finding) {
            $state['findings'][] = $finding + ['confidence' => 'high'];
        }
    }

    private function shouldSkipDirectory(string $name, string $relative): bool
    {
        if (in_array(strtolower($name), self::SKIP_DIR_NAMES, true)) {
            return true;
        }

        foreach (self::SKIP_RELATIVE_PREFIXES as $prefix) {
            if ($relative === $prefix || str_starts_with($relative, $prefix.'/')) {
                return true;
            }
        }

        return false;
    }

    private function isUploadPath(string $relative): bool
    {
        $lower = strtolower($relative);

        foreach (['uploads/', 'upload/', 'media/', 'images/', 'files/', 'attachments/', 'storage/app/public/'] as $marker) {
            if (str_contains($lower, $marker)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A directory lister and a file reader for this connection's protocol. Both only read.
     *
     * @return array{0: Closure, 1: Closure}
     */
    private function adaptersFor(ServerConnection $conn): array
    {
        if ($conn->file_protocol === FileProtocol::CPanelApi) {
            $client = CPanelClient::fromConnection($conn, 60);

            return [
                fn (string $dir): array => $client->listDirectory($dir),
                function (string $path) use ($client): ?string {
                    $local = tempnam(sys_get_temp_dir(), 'sv_scan_');

                    if ($local === false) {
                        return null;
                    }

                    try {
                        $client->downloadFile($path, $local);

                        return (string) file_get_contents($local);
                    } finally {
                        @unlink($local);
                    }
                },
            ];
        }

        $creds = $conn->file_credentials ?? [];
        $host = SsrfValidator::assertSafeHost((string) ($creds['host'] ?? ''));
        $sftp = new SFTP($host, (int) ($creds['port'] ?? 22), 20);

        if (($creds['auth_type'] ?? 'password') === 'private_key' && ! empty($creds['private_key'])) {
            $key = ! empty($creds['passphrase'])
                ? PublicKeyLoader::load((string) $creds['private_key'], (string) $creds['passphrase'])
                : PublicKeyLoader::load((string) $creds['private_key']);

            if (! $sftp->login((string) ($creds['username'] ?? ''), $key)) {
                throw new \RuntimeException('SSH private key authentication was refused.');
            }
        } elseif (! $sftp->login((string) ($creds['username'] ?? ''), (string) ($creds['password'] ?? ''))) {
            throw new \RuntimeException('SSH password authentication was refused.');
        }

        return [
            function (string $dir) use ($sftp): array {
                $rawList = $sftp->rawlist($dir);

                if (! is_array($rawList)) {
                    throw new \RuntimeException('the server did not list this folder');
                }

                $entries = [];

                foreach ($rawList as $name => $stat) {
                    $entries[] = [
                        'name' => (string) $name,
                        'type' => (($stat['type'] ?? 0) === NET_SFTP_TYPE_DIRECTORY) ? 'dir' : 'file',
                        'size' => (int) ($stat['size'] ?? 0),
                    ];
                }

                return $entries;
            },
            function (string $path) use ($sftp): ?string {
                $content = $sftp->get($path);

                return is_string($content) ? $content : null;
            },
        ];
    }

    /**
     * Turns the counters into one sentence each, so "could not check" reads as a short list rather than the
     * same line repeated for every folder it applied to.
     *
     * @param  array<string, mixed>  $state
     * @return array{findings: array<int, array<string, mixed>>, dirs_listed: int, files_seen: int, files_read: int, files_skipped: int, incomplete: list<string>}
     */
    private function summariseCoverage(array $state): array
    {
        $incomplete = [];

        if ($state['too_deep'] > 0) {
            $incomplete[] = sprintf(
                '%d %s deeper than %d levels were not opened.',
                $state['too_deep'],
                $state['too_deep'] === 1 ? 'folder' : 'folders',
                self::MAX_DEPTH,
            );
        }

        if ($state['dir_cap_hit']) {
            $incomplete[] = 'This scan opens at most '.self::MAX_DIRS.' folders, and that limit was reached, so part of the site was not looked through.';
        }

        // Per-file reasons are each about a different file, so they stay as they are, minus any repeats.
        foreach (array_unique($state['incomplete']) as $reason) {
            $incomplete[] = $reason;
        }

        return [
            'findings' => $state['findings'],
            'dirs_listed' => $state['dirs_listed'],
            'files_seen' => $state['files_seen'],
            'files_read' => $state['files_read'],
            'files_skipped' => $state['files_skipped'],
            'incomplete' => array_values($incomplete),
        ];
    }

    /**
     * Splits the findings so far into the serious ones and the rest, for the running count the page shows
     * while a scan is still working.
     *
     * @param  array<int, array<string, mixed>>  $findings
     * @return array{0: int, 1: int}
     */
    private function countBySeverity(array $findings): array
    {
        $critical = 0;
        $warnings = 0;

        foreach ($findings as $finding) {
            if (in_array(strtoupper((string) ($finding['severity'] ?? '')), ['CRITICAL', 'HIGH'], true)) {
                $critical++;

                continue;
            }

            $warnings++;
        }

        return [$critical, $warnings];
    }
}
