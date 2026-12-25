<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Operations\Backup;
use App\Operations\BackupCopy;
use App\Operations\BackupFailure;
use App\Operations\BackupUser;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use PDO;
use Throwable;

// Host readings for docs/deployment.md and docs/p6-qualification.md (HO-02, HO-06, RS-04). Read-only and
// bounded: database reads run in a READ ONLY transaction that is rolled back; no process is started;
// nothing is sent anywhere except to the configured database; and no key, password, user, host name,
// database name or path is printed. Two options write: --durability, one 4 KiB file in a new folder
// inside BACKUP_PATH, removed again (RS-04); and --copy, one small object in the private backup bucket.
// The command line cannot see the web server's PHP, TLS or the plan's limits, so those are printed as
// "check" lines for a person to confirm.
final class HostProbe extends Command
{
    protected $signature = 'ops:probe {--json} {--durability : Write, sync and remove one small file inside BACKUP_PATH} {--copy : Send one small object to the backup bucket and remove it}';

    protected $description = 'Read-only host qualification readings (HO-02, HO-06, RS-04), without private data';

    private const EXTENSIONS = ['ctype', 'curl', 'dom', 'exif', 'fileinfo', 'gd', 'intl', 'mbstring', 'openssl', 'pdo_mysql', 'sodium', 'tokenizer', 'xml', 'Zend OPcache'];

    // Used by the application and sometimes disabled by hosts. Process functions are not among them.
    private const FUNCTIONS = ['disk_free_space', 'disk_total_space', 'flock', 'fsync', 'gethostbynamel', 'curl_exec'];

    /** @var list<array{state:string,name:string,detail:string}> */
    private array $checks = [];

    public function handle(): int
    {
        $this->runtime();
        $this->database();
        $this->disks();
        $this->jobs();
        if ($this->option('durability')) {
            $this->durability();
        }
        if ($this->option('copy')) {
            $this->copy();
        }
        foreach (['web-php' => 'Confirm the website runs PHP 8.4 with OPcache, the extensions above, memory_limit 128M or more and post_max_size 16M (cPanel MultiPHP; public/.user.ini asks for it).',
            'tls' => 'From outside: HTTPS with a valid certificate on the shop and Studio host names.',
            'limits' => 'Record the plan\'s disk quota, inode, memory, entry-process and database-connection limits. Free space above is the whole server\'s, not your quota.'] as $name => $detail) {
            $this->add('check', $name, $detail);
        }
        if ($this->option('json')) {
            $this->line(json_encode(['probe' => 1, 'checks' => $this->checks], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        } else {
            foreach ($this->checks as $check) {
                $this->line(str_pad($check['state'], 7).str_pad($check['name'], 16).$check['detail']);
            }
        }

        return in_array('gap', array_column($this->checks, 'state'), true) ? self::FAILURE : self::SUCCESS;
    }

    private function add(string $state, string $name, string $detail): void
    {
        $this->checks[] = compact('state', 'name', 'detail');
    }

    private function runtime(): void
    {
        $this->add(version_compare((string) phpversion(), '8.4.0', '>=') && version_compare((string) phpversion(), '8.5.0', '<') ? 'ok' : 'gap',
            'php', PHP_VERSION.' ('.PHP_SAPI.')');
        $missing = array_values(array_filter(self::EXTENSIONS, fn (string $name) => ! extension_loaded($name)));
        $this->add($missing === [] ? 'ok' : 'gap', 'extensions', $missing === [] ? 'All required extensions are loaded.' : 'Missing: '.implode(', ', $missing));
        $gd = function_exists('gd_info') ? gd_info() : [];
        $formats = array_keys(array_filter(['JPEG' => $gd['JPEG Support'] ?? false, 'PNG' => $gd['PNG Support'] ?? false, 'WebP' => $gd['WebP Support'] ?? false]));
        $this->add(count($formats) === 3 ? 'ok' : 'gap', 'gd-formats', implode(', ', $formats) ?: 'none');
        $disabled = array_values(array_filter(self::FUNCTIONS, fn (string $name) => ! function_exists($name)));
        $this->add($disabled === [] ? 'ok' : 'gap', 'functions', $disabled === [] ? 'All required functions are enabled.' : 'Disabled: '.implode(', ', $disabled));
        $memory = $this->bytes((string) ini_get('memory_limit'));
        $this->add($memory === -1 || $memory >= 128 * 1048576 ? 'ok' : 'gap', 'memory-limit', ini_get('memory_limit').' (this SAPI)');
        $this->add(is_writable(storage_path('logs')) && is_writable(storage_path('framework/views')) && is_writable(base_path('bootstrap/cache')) ? 'ok' : 'gap',
            'writable', 'Logs (storage/logs), views and the configuration cache.');
    }

    private function database(): void
    {
        $config = config('database.connections.mariadb');
        $host = (string) $config['host'];
        $timeout = $config['options'][PDO::ATTR_TIMEOUT] ?? null;
        $this->add(is_int($timeout) && $timeout >= 1 && $timeout <= 5 ? 'ok' : 'gap', 'db-timeout', 'Connect timeout '.var_export($timeout, true).' s (HO-06: 3 to 5 s).');
        if ($host === 'localhost' || filter_var($host, FILTER_VALIDATE_IP) !== false) {
            $this->add('ok', 'db-lookup', 'No name lookup: DB_HOST is an address or localhost.');
        } else {
            $t0 = hrtime(true);
            $found = gethostbynamel($host) !== false;
            $ms = (int) ((hrtime(true) - $t0) / 1e6);
            // The connect timeout does not cover the lookup (HO-06).
            $this->add($found && $ms < 1000 ? 'ok' : 'gap', 'db-lookup', ($found ? 'Resolved' : 'Not resolved').' in '.$ms.' ms. Prefer an address or localhost.');
        }
        DB::purge();
        $t0 = hrtime(true);
        try {
            DB::connection()->getPdo();
        } catch (Throwable) {
            $this->add('gap', 'db-connect', 'No connection after '.(int) ((hrtime(true) - $t0) / 1e6).' ms.');

            return;
        }
        $this->add('ok', 'db-connect', (int) ((hrtime(true) - $t0) / 1e6).' ms.');
        DB::unprepared('START TRANSACTION READ ONLY');
        try {
            $version = (string) DB::scalar('SELECT VERSION()');
            preg_match('/\A(\d+)\.(\d+)/', $version, $m);
            $mariadb = stripos($version, 'mariadb') !== false;
            $number = (int) ($m[1] ?? 0) * 100 + (int) ($m[2] ?? 0);
            // MariaDB 11.4 LTS is the tested engine. MySQL and older MariaDB refuse parts of the schema.
            $this->add(! $mariadb || $number < 1104 ? 'gap' : ($number === 1104 ? 'ok' : 'check'), 'db-version', preg_replace('/[^\w.\-]/', '', $version) ?? '');
            $log = (array) DB::selectOne('SELECT @@log_bin AS log, @@log_bin_trust_function_creators AS trusted');
            // Error 1419: with the binary log on, only an administrator may otherwise create the schema's triggers.
            $this->add(! $log['log'] || $log['trusted'] ? 'ok' : 'gap', 'db-trigger-log', ! $log['log'] ? 'The binary log is off.'
                : 'The binary log is on; log_bin_trust_function_creators is '.($log['trusted'] ? 'on.' : 'off. Migrations need it on.'));
            $collation = (string) DB::scalar('SELECT @@collation_database');
            $this->add($collation === 'utf8mb4_unicode_ci' ? 'ok' : 'gap', 'db-collation', $collation.' (the database must default to utf8mb4_unicode_ci).');
            $engine = (string) DB::scalar('SELECT @@default_storage_engine');
            $this->add($engine === 'InnoDB' ? 'ok' : 'gap', 'db-engine', $engine);
            $limits = (array) DB::selectOne('SELECT @@max_connections AS server, @@max_user_connections AS user, @@wait_timeout AS idle');
            $this->add('ok', 'db-connections', 'Server '.$limits['server'].', per user '.($limits['user'] ?: 'unlimited').', idle timeout '.$limits['idle'].' s.');
        } finally {
            DB::unprepared('ROLLBACK');
        }
        try {
            BackupUser::adopt();
            $granted = Backup::triggerGranted();
        } catch (Throwable) {
            $granted = false;
        }
        $this->add($granted ? 'ok' : 'gap', 'db-trigger', 'The backup user (BACKUP_DB_USERNAME) connects and has TRIGGER, to copy every trigger.');
    }

    private function disks(): void
    {
        $backup = config('operations.backup.path');
        $places = ['app' => base_path(), 'storage' => storage_path('app/private')];
        if (is_string($backup) && $backup !== '' && is_dir($backup)) {
            $places['backup'] = $backup;
        } else {
            $this->add('gap', 'backup-path', 'BACKUP_PATH is not set to an existing folder.');
        }
        $devices = [];
        foreach ($places as $name => $path) {
            $stat = @stat($path);
            $free = @disk_free_space($path);
            $total = @disk_total_space($path);
            if ($stat === false || $free === false || $total === false) {
                $this->add('gap', 'disk-'.$name, 'Not readable.');

                continue;
            }
            $devices[$name] = $stat['dev'];
            $this->add('ok', 'disk-'.$name, (int) ($free / 1048576).' MB free of '.(int) ($total / 1048576).' MB.');
        }
        if (isset($devices['backup'])) {
            $separate = $devices['backup'] !== $devices['app'] && $devices['backup'] !== $devices['storage'];
            $this->add($separate || BackupCopy::enabled() ? 'ok' : 'gap', 'backup-device', $separate ? 'The backup folder is on its own disk or mount.'
                : 'The backup folder shares a disk with the website, so '.(BackupCopy::enabled() ? 'copies go to the private bucket.' : 'BACKUP_COPY_ENDPOINT must name a private bucket.'));
        }
    }

    // Cron cannot be read from here, but its own record can: a recent cleanup proves it runs.
    private function jobs(): void
    {
        try {
            $recent = DB::table('ops_heartbeats')->where('name', 'prune')->whereRaw('ok_at > UTC_TIMESTAMP(6) - INTERVAL 2 HOUR')->exists();
        } catch (Throwable) {
            $recent = false;
        }
        $this->add($recent ? 'ok' : 'check', 'cron', $recent ? 'Background work ran in the last 2 hours.'
            : 'No background work in the last 2 hours. Add the cron entry for ops:cron (docs/deployment.md) and look again.');
    }

    // R2 accepts, confirms and returns one 1 KiB object. A bucket lock keeps it; that is reported, not a gap.
    private function copy(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'inverno');
        try {
            $config = BackupCopy::config();
            file_put_contents((string) $file, $body = random_bytes(1024));
            $object = 'probe/'.bin2hex(random_bytes(6));
            BackupCopy::send($config, $object, (string) $file, hash('sha256', $body));
            $removed = BackupCopy::request($config, 'DELETE', $object)->successful();
            $this->add('ok', 'backup-copy', 'The private bucket accepted and confirmed an object. '.($removed ? 'It was removed.' : 'A bucket lock keeps it.'));
        } catch (BackupFailure $e) {
            $this->add('gap', 'backup-copy', $e->getMessage());
        } finally {
            @unlink((string) $file);
        }
    }

    // RS-04: a file write, its sync, a rename and the folder's sync, on the backup disk itself.
    private function durability(): void
    {
        $backup = config('operations.backup.path');
        if (! is_string($backup) || $backup === '' || ! is_dir($backup)) {
            $this->add('gap', 'durability', 'BACKUP_PATH is not set to an existing folder.');

            return;
        }
        $dir = rtrim($backup, '/').'/.probe-'.bin2hex(random_bytes(6));
        $steps = [];
        try {
            $steps['folder'] = @mkdir($dir, 0700);
            $handle = $steps['folder'] ? @fopen($dir.'/write', 'xb') : false;
            $t0 = hrtime(true);
            $steps['file sync'] = $handle !== false && @fwrite($handle, random_bytes(4096)) === 4096 && @fflush($handle) && @fsync($handle);
            $ms = (int) ((hrtime(true) - $t0) / 1e6);
            if ($handle !== false) {
                fclose($handle);
            }
            $steps['rename'] = $steps['file sync'] && @rename($dir.'/write', $dir.'/done');
            $folder = $steps['rename'] ? @fopen($dir, 'r') : false;
            $steps['folder sync'] = $folder !== false && @fsync($folder);
            if ($folder !== false) {
                fclose($folder);
            }
        } finally {
            Backup::remove($dir);
        }
        $failed = array_keys(array_filter($steps, fn (bool $ok) => ! $ok));
        $this->add($failed === [] ? 'ok' : 'gap', 'durability', ($failed === [] ? 'File and folder sync work' : 'Failed: '.implode(', ', $failed))
            .'; file sync '.$ms.' ms. Left nothing behind: '.(file_exists($dir) ? 'no' : 'yes').'.');
    }

    private function bytes(string $value): int
    {
        $value = trim($value);
        if ($value === '-1') {
            return -1;
        }
        $number = (int) $value;

        return match (strtolower(substr($value, -1))) {
            'g' => $number * 1073741824, 'm' => $number * 1048576, 'k' => $number * 1024, default => $number,
        };
    }
}
