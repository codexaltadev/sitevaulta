<?php

namespace App\Services\Backup;

use App\Enums\DatabaseDriver;
use App\Enums\FileProtocol;
use App\Models\ServerConnection;
use App\Services\Connectors\CPanelClient;
use App\Services\Connectors\ServerConnectorManager;
use App\Services\Security\SsrfValidator;
use PDO;
use Throwable;

/**
 * Writes down, with every backup, what the site's server looked like: PHP version and extensions, web server,
 * database version, cron jobs, document root and the kind of application (WordPress, Laravel…). When the
 * original server is gone, this is the only record of what a new server needs before the backup can run there.
 *
 * Best effort and never fatal: anything it cannot learn is listed in "notes" and the backup carries on.
 * Never records passwords or tokens.
 */
class ServerProfileCollector
{
    public const SCHEMA_VERSION = 1;

    /**
     * @var list<string>
     */
    private array $notes = [];

    /**
     * @param  array<string, mixed>  $fileManifest  relative path => file info, for the whole site (not only changed files)
     * @return array<string, mixed>
     */
    public function collect(ServerConnection $connection, array $fileManifest, string $stagedFilesDir): array
    {
        $this->notes = [];
        $credentials = $connection->file_credentials ?? [];
        $isSimulation = (bool) ($credentials['simulation_mode'] ?? false);

        $profile = [
            'schema' => self::SCHEMA_VERSION,
            'collected_at' => now()->utc()->toIso8601String(),
            'connection' => [
                'file_protocol' => $connection->file_protocol->value,
                'database_driver' => $connection->db_driver?->value ?? DatabaseDriver::None->value,
                'root_path' => (string) ($credentials['root_path'] ?? ''),
            ],
            'application' => $this->detectApplication($fileManifest, $stagedFilesDir),
            'php' => null,
            'web_server' => null,
            'operating_system' => null,
            'cron_jobs' => null,
            'database' => null,
            'cpanel' => null,
        ];

        if ($isSimulation) {
            $this->notes[] = 'Demo connection: the server itself was not inspected.';

            return [...$profile, 'notes' => $this->notes];
        }

        $profile = match ($connection->file_protocol) {
            FileProtocol::SshSftp => [...$profile, ...$this->inspectOverSsh($connection)],
            FileProtocol::CPanelApi => [...$profile, 'cpanel' => $this->inspectCPanelAccount($connection)],
            default => $profile,
        };

        if (in_array($connection->file_protocol, [FileProtocol::FtpFtps, FileProtocol::VaultixAgent], true)) {
            $this->notes[] = 'PHP version, web server and cron jobs cannot be read over '.$connection->file_protocol->value.'; note them down yourself.';
        }

        if ($profile['cpanel'] !== null) {
            $profile['php'] = ['version' => $this->cpanelPhpVersionFor($profile['cpanel'], $connection), 'extensions' => null, 'installed_versions' => null];
            $profile['cron_jobs'] = $profile['cpanel']['cron_jobs'];
            $profile['database'] = $connection->db_driver === DatabaseDriver::CPanelMySql
                ? ['driver' => 'mysql', 'version' => $profile['cpanel']['database_server_version'], 'name' => $this->cpanelDatabaseName($connection)]
                : null;
        }

        if ($profile['database'] === null && ! in_array($connection->db_driver ?? DatabaseDriver::None, [DatabaseDriver::None, DatabaseDriver::CPanelMySql], true)) {
            $profile['database'] = $this->inspectDatabase($connection);
        }

        return [...$profile, 'notes' => $this->notes];
    }

    /**
     * Works on the manifest (the whole site, even for an incremental backup) and on whichever files were staged.
     *
     * @param  array<string, mixed>  $fileManifest
     * @return array{type: string, version: string|null, config_file: string|null, php_requirement: string|null}
     */
    public function detectApplication(array $fileManifest, string $stagedFilesDir): array
    {
        // Entries such as "__database_dump.sql" are the backup's own, not website files.
        $paths = array_flip(array_filter(array_keys($fileManifest), fn (string $path): bool => ! str_starts_with($path, '__')));
        $readStaged = fn (string $relativePath): ?string => is_file("{$stagedFilesDir}/{$relativePath}")
            ? (string) file_get_contents("{$stagedFilesDir}/{$relativePath}")
            : null;
        $composer = json_decode((string) $readStaged('composer.json'), true) ?: [];
        $phpRequirement = isset($composer['require']['php']) ? (string) $composer['require']['php'] : null;

        if (isset($paths['wp-config.php']) || isset($paths['wp-includes/version.php'])) {
            preg_match('/\$wp_version\s*=\s*[\'"]([^\'"]+)[\'"]/', (string) $readStaged('wp-includes/version.php'), $match);

            return ['type' => 'wordpress', 'version' => $match[1] ?? null, 'config_file' => 'wp-config.php', 'php_requirement' => $phpRequirement];
        }

        if (isset($paths['artisan']) && isset($paths['composer.json'])) {
            $laravel = $composer['require']['laravel/framework'] ?? null;

            return ['type' => 'laravel', 'version' => $laravel !== null ? (string) $laravel : null, 'config_file' => '.env', 'php_requirement' => $phpRequirement];
        }

        $hasPhp = collect(array_keys($paths))->contains(fn (string $path): bool => str_ends_with($path, '.php'));

        if ($hasPhp || isset($paths['composer.json'])) {
            return ['type' => 'php', 'version' => null, 'config_file' => isset($paths['.env']) ? '.env' : null, 'php_requirement' => $phpRequirement];
        }

        if (isset($paths['index.html']) || isset($paths['index.htm'])) {
            return ['type' => 'static', 'version' => null, 'config_file' => null, 'php_requirement' => null];
        }

        if ($paths === []) {
            $this->notes[] = 'No website files in this backup (database only), so the kind of site is unknown.';
        }

        return ['type' => 'unknown', 'version' => null, 'config_file' => null, 'php_requirement' => null];
    }

    /**
     * One SSH command with section markers, so the whole inspection costs a single round trip.
     */
    public const SSH_PROBE_COMMAND = "echo __PHP__; php -r 'echo PHP_VERSION;' 2>/dev/null; echo; "
        .'echo __EXTENSIONS__; php -m 2>/dev/null; '
        .'echo __PHP_INSTALLED__; ls /etc/php 2>/dev/null; ls -d /opt/cpanel/ea-php* /opt/remi/php* 2>/dev/null; '
        .'echo __WEB__; (command -v nginx >/dev/null && nginx -v 2>&1; command -v apache2 >/dev/null && apache2 -v 2>/dev/null | head -1; '
        .'command -v httpd >/dev/null && httpd -v 2>/dev/null | head -1; command -v litespeed >/dev/null && echo LiteSpeed); '
        .'echo __OS__; grep -m1 PRETTY_NAME /etc/os-release 2>/dev/null; '
        .'echo __CRON__; crontab -l 2>/dev/null; echo __END__';

    /**
     * @return array{php: array<string, mixed>|null, web_server: string|null, operating_system: string|null, cron_jobs: list<array{schedule: string, command: string}>|null}
     */
    public static function parseSshProbeOutput(string $output): array
    {
        preg_match_all('/^__([A-Z_]+)__$/m', $output, $markers, PREG_OFFSET_CAPTURE);
        $sections = [];

        foreach ($markers[1] as $index => [$name, $offset]) {
            $start = $offset + strlen($name) + 2;
            $end = $markers[0][$index + 1][1] ?? strlen($output);
            $sections[$name] = array_values(array_filter(array_map('trim', explode("\n", substr($output, $start, $end - $start)))));
        }

        $phpVersion = $sections['PHP'][0] ?? null;
        $extensions = array_values(array_filter($sections['EXTENSIONS'] ?? [], fn (string $line): bool => ! str_starts_with($line, '[')));
        $webServer = collect($sections['WEB'] ?? [])
            ->map(fn (string $line): string => trim(preg_replace('/^(nginx version: |Server version: )/i', '', $line)))
            ->filter()
            ->implode(', ');
        $os = isset($sections['OS'][0]) ? trim(str_replace(['PRETTY_NAME=', '"'], '', $sections['OS'][0])) : null;

        $cronJobs = collect($sections['CRON'] ?? [])
            ->reject(fn (string $line): bool => str_starts_with($line, '#') || ! preg_match('/^(@\w+|\S+\s+\S+\s+\S+\s+\S+\s+\S+)\s+(.+)$/', $line))
            ->map(function (string $line): array {
                preg_match('/^(@\w+|\S+\s+\S+\s+\S+\s+\S+\s+\S+)\s+(.+)$/', $line, $parts);

                return ['schedule' => $parts[1], 'command' => self::redactSecrets($parts[2])];
            })
            ->values()
            ->all();

        return [
            'php' => $phpVersion !== null && preg_match('/^\d+\.\d+/', $phpVersion)
                ? ['version' => $phpVersion, 'extensions' => $extensions, 'installed_versions' => $sections['PHP_INSTALLED'] ?? []]
                : null,
            'web_server' => $webServer !== '' ? $webServer : null,
            'operating_system' => $os ?: null,
            'cron_jobs' => $cronJobs,
        ];
    }

    /**
     * Cron lines often carry passwords (mysqldump -pSECRET, ?token=…): keep the shape, drop the secret.
     */
    public static function redactSecrets(string $command): string
    {
        return (string) preg_replace(
            ['/(\s-p)(\S+)/', '/(--password[= ])(\S+)/i', '/((?:password|passwd|pwd|token|secret|key)=)([^&\s\'"]+)/i'],
            ['$1***', '$1***', '$1***'],
            $command,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function inspectOverSsh(ServerConnection $connection): array
    {
        try {
            $ssh = ServerConnectorManager::openSshSession($connection, 20);
            $parsed = self::parseSshProbeOutput((string) $ssh->exec(self::SSH_PROBE_COMMAND));
            $ssh->disconnect();

            if ($parsed['php'] === null) {
                $this->notes[] = 'PHP was not found on the command line of the server (the site may use a PHP version installed elsewhere).';
            }

            return $parsed;
        } catch (Throwable $exception) {
            $this->notes[] = 'The server could not be inspected over SSH: '.$exception->getMessage();

            return [];
        }
    }

    /**
     * What a new cPanel account needs: the domains and their folders, PHP version, databases and their users, cron jobs.
     *
     * @return array<string, mixed>|null
     */
    private function inspectCPanelAccount(ServerConnection $connection): ?array
    {
        try {
            $client = CPanelClient::fromConnection($connection, 20);
        } catch (Throwable $exception) {
            $this->notes[] = 'The cPanel account could not be inspected: '.$exception->getMessage();

            return null;
        }

        $attempt = function (string $what, callable $call): mixed {
            try {
                return $call();
            } catch (Throwable $exception) {
                $this->notes[] = "cPanel {$what} could not be read: ".$exception->getMessage();

                return null;
            }
        };

        return [
            'username' => $client->username(),
            'home_directory' => "/home/{$client->username()}",
            'domains' => $attempt('domains', fn (): array => $client->listDomains()),
            'php_versions' => $attempt('PHP versions', fn (): array => $client->listPhpVersions()),
            'databases' => $attempt('databases', fn (): array => $client->listDatabases()),
            'database_users' => $attempt('database users', fn (): array => $client->listDatabaseUsers()),
            'database_server_version' => $attempt('database server version', fn (): ?string => $client->databaseServerVersion()),
            'cron_jobs' => $attempt('cron jobs', fn (): array => array_map(
                fn (array $job): array => ['schedule' => $job['schedule'], 'command' => self::redactSecrets($job['command'])],
                $client->listCronJobs(),
            )),
        ];
    }

    /**
     * The PHP version of the website being backed up, picked out of the account's per-domain versions.
     *
     * @param  array<string, mixed>  $cpanel
     */
    private function cpanelPhpVersionFor(array $cpanel, ServerConnection $connection): ?string
    {
        $versions = collect((array) ($cpanel['php_versions'] ?? []));
        $domain = $connection->website?->domain;

        return $versions->firstWhere('domain', $domain)['php_version']
            ?? $versions->first()['php_version']
            ?? null;
    }

    private function cpanelDatabaseName(ServerConnection $connection): ?string
    {
        $database = trim((string) ($connection->db_credentials['database'] ?? ''));
        $user = trim((string) ($connection->file_credentials['username'] ?? ''));

        if ($database === '') {
            return null;
        }

        return $user !== '' && ! str_starts_with($database, "{$user}_") ? "{$user}_{$database}" : $database;
    }

    /**
     * Version, character set and size of the site's database, read the same way the backup reaches it.
     *
     * @return array<string, mixed>|null
     */
    private function inspectDatabase(ServerConnection $connection): ?array
    {
        $credentials = $connection->db_credentials ?? [];
        $host = (string) ($credentials['host'] ?? '127.0.0.1');
        $port = (int) ($credentials['port'] ?? $connection->db_driver->defaultPort());
        $name = (string) ($credentials['database'] ?? '');
        $user = (string) ($credentials['username'] ?? '');
        $password = (string) ($credentials['password'] ?? '');
        $driver = $connection->db_driver === DatabaseDriver::PostgreSql ? 'pgsql' : 'mysql';

        $query = $driver === 'pgsql'
            ? "SELECT current_setting('server_version'), pg_encoding_to_char(encoding), datcollate, (SELECT count(*) FROM information_schema.tables WHERE table_schema = 'public'), pg_database_size(current_database()) FROM pg_database WHERE datname = current_database()"
            : 'SELECT VERSION(), @@character_set_database, @@collation_database, (SELECT COUNT(*) FROM information_schema.TABLES WHERE table_schema = DATABASE()), (SELECT COALESCE(SUM(data_length + index_length), 0) FROM information_schema.TABLES WHERE table_schema = DATABASE())';

        try {
            if ($connection->db_use_ssh_tunnel && $connection->file_protocol === FileProtocol::SshSftp) {
                $command = $driver === 'pgsql'
                    ? sprintf('PGPASSWORD=%s psql -h %s -p %d -U %s -d %s -tA -F "\t" -c %s', escapeshellarg($password), escapeshellarg($host), $port, escapeshellarg($user), escapeshellarg($name), escapeshellarg($query))
                    : sprintf('mysql -N -B -h %s -P %d -u %s -p%s %s -e %s', escapeshellarg($host), $port, escapeshellarg($user), escapeshellarg($password), escapeshellarg($name), escapeshellarg($query));
                $ssh = ServerConnectorManager::openSshSession($connection, 20);
                $row = explode("\t", trim((string) $ssh->exec($command.' 2>/dev/null')));
                $ssh->disconnect();
            } else {
                SsrfValidator::assertSafeHost($host);
                $dsn = $driver === 'pgsql' ? "pgsql:host={$host};port={$port};dbname={$name}" : "mysql:host={$host};port={$port};dbname={$name}";
                $pdo = new PDO($dsn, $user, $password, [PDO::ATTR_TIMEOUT => 10, PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
                $row = array_values((array) $pdo->query($query)->fetch(PDO::FETCH_NUM));
            }
        } catch (Throwable $exception) {
            $this->notes[] = 'The database could not be inspected: '.$exception->getMessage();

            return null;
        }

        if (count($row) < 5 || $row[0] === '') {
            $this->notes[] = 'The database did not answer the inspection query.';

            return null;
        }

        return [
            'driver' => $driver,
            'version' => (string) $row[0],
            'charset' => (string) $row[1],
            'collation' => (string) $row[2],
            'tables' => (int) $row[3],
            'size_bytes' => (int) $row[4],
            'name' => $name,
        ];
    }
}
