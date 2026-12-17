<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Operations\Backup;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use PDO;
use Symfony\Component\Process\Process;
use Throwable;

// P6 host qualification readings (HO-02, HO-06, RS-04), for docs/p6-qualification.md. Read-only and
// bounded: database reads run in a READ ONLY transaction that is rolled back; the only processes
// started are `ffmpeg -version` and `ffprobe -version`, 10 s each; nothing is sent anywhere except to
// the configured database; and no key, password, user, host name, database name or path is printed.
// Only --durability writes: one 4 KiB file in a new folder inside BACKUP_PATH, synced, renamed and
// removed again (RS-04). The CLI cannot see the web server's PHP, cron, TLS or log retention, so
// those are printed as "check" lines for a person to confirm with the provider.
final class HostProbe extends Command
{
    protected $signature = 'ops:probe {--json} {--durability : Write, sync and remove one small file inside BACKUP_PATH}';

    protected $description = 'Read-only host qualification readings (HO-02, HO-06, RS-04), without private data';

    private const EXTENSIONS = ['intl', 'gd', 'exif', 'pcntl', 'pdo_mysql', 'sodium', 'mbstring', 'openssl', 'fileinfo', 'Zend OPcache'];

    /** @var list<array{state:string,name:string,detail:string}> */
    private array $checks = [];

    public function handle(): int
    {
        $this->runtime();
        $this->database();
        $this->disks();
        $this->tools();
        if ($this->option('durability')) {
            $this->durability();
        }
        foreach (['web-php' => 'Confirm the web server runs PHP 8.4 with OPcache and the same extensions and limits as above (provider panel).',
            'cron' => 'Confirm a cron entry can run every minute: php artisan schedule:run.',
            'tls' => 'From outside: HTTPS with a valid certificate, HTTP/2 and compression on the shop and Studio host names.',
            'stderr' => 'Confirm where the web server writes PHP stderr (the SafeLog channel) and how long it is kept (HO-02).',
            'limits' => 'Record the plan\'s CPU, memory, entry-process, inode and database-connection limits (HO-02, HO-04).'] as $name => $detail) {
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
        $disabled = array_map(trim(...), explode(',', (string) ini_get('disable_functions')));
        $this->add(function_exists('proc_open') && ! in_array('proc_open', $disabled, true) ? 'ok' : 'gap', 'proc-open',
            'Needed by the film worker to run FFmpeg.');
        $memory = $this->bytes((string) ini_get('memory_limit'));
        $this->add($memory === -1 || $memory >= 128 * 1048576 ? 'ok' : 'gap', 'memory-limit', ini_get('memory_limit').' (this SAPI)');
        $post = $this->bytes((string) ini_get('post_max_size'));
        $this->add($post === 0 || $post > 32 * 1048576 ? 'ok' : 'gap', 'post-max-size', ini_get('post_max_size').' (this SAPI; a 32 MiB film needs more)');
        $this->add('ok', 'error-log', (ini_get('error_log') ? 'A file is set' : 'Not set: PHP writes to the SAPI\'s stderr').'; log channel '.config('logging.default').'.');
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
            // MariaDB 11.4 is the tested engine; 10.11 or MySQL 8.4 only with a reviewed plan (B06).
            $this->add($mariadb && $number >= 1104 ? 'ok' : ($number >= 1011 ? 'check' : 'gap'), 'db-version', preg_replace('/[^\w.\-]/', '', $version) ?? '');
            $this->add(Backup::triggerGranted() ? 'ok' : 'gap', 'db-trigger', 'The backup user needs TRIGGER to copy every trigger.');
            $engine = (string) DB::scalar('SELECT @@default_storage_engine');
            $this->add($engine === 'InnoDB' ? 'ok' : 'gap', 'db-engine', $engine);
            $limits = (array) DB::selectOne('SELECT @@max_connections AS server, @@max_user_connections AS user, @@wait_timeout AS idle');
            $this->add('ok', 'db-connections', 'Server '.$limits['server'].', per user '.($limits['user'] ?: 'unlimited').', idle timeout '.$limits['idle'].' s.');
        } finally {
            DB::unprepared('ROLLBACK');
        }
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
            $this->add($separate ? 'ok' : 'gap', 'backup-device', $separate ? 'The backup folder is on its own disk or mount.' : 'The backup folder shares a disk with the application or media.');
        }
    }

    private function tools(): void
    {
        foreach (['ffmpeg', 'ffprobe'] as $tool) {
            if (! function_exists('proc_open')) {
                $this->add('gap', $tool, 'Cannot start processes.');

                continue;
            }
            $process = new Process([$tool, '-hide_banner', '-version']);
            $process->setTimeout(10);
            $m = [];
            try {
                $process->run();
                $first = strtok($process->getOutput(), "\n");
                $found = $process->isSuccessful() && is_string($first) && preg_match('/\A\w+ version (\S+)/', $first, $m) === 1;
            } catch (Throwable) {
                $found = false;
            }
            $this->add($found ? 'ok' : 'gap', $tool, $found ? 'Version '.$m[1] : 'Not found or not runnable. The film worker cannot run here (MD-01).');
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
