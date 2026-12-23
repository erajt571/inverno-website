<?php

declare(strict_types=1);

namespace App\Operations;

use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

// The independent copy of each backup: a shared host has one disk, so the newest verified backup also
// goes to a private Cloudflare R2 bucket. Its files are already encrypted and signed and the server
// cannot read them. Nothing is sent until the manifest's signature, the backup's identity and both
// encrypted files check out. Each part is sent once, checked against R2's own MD5, and the manifest goes
// last, so a backup without one is incomplete. An interrupted copy continues with the parts still
// missing. Nothing on the server is removed here.
final class BackupCopy
{
    // R2 accepts up to 5 GiB in one request.
    private const MAX = 5 * 1024 ** 3;

    public static function enabled(): bool
    {
        return is_string(config('operations.backup.copy.endpoint')) && config('operations.backup.copy.endpoint') !== '';
    }

    /** @return array{endpoint:string, bucket:string, key:string, secret:string} */
    public static function config(): array
    {
        $config = config('operations.backup.copy');
        // Only R2 over HTTPS: a mistyped address must never receive a backup.
        if (! is_array($config) || ! preg_match('#\Ahttps://[0-9a-f]{32}(\.(eu|fedramp))?\.r2\.cloudflarestorage\.com\z#', (string) $config['endpoint'])
            || ! preg_match('/\A[a-z0-9][a-z0-9-]{1,61}[a-z0-9]\z/', (string) $config['bucket'])
            || ! is_string($config['key']) || $config['key'] === '' || ! is_string($config['secret']) || $config['secret'] === '') {
            throw new BackupFailure('copy-config');
        }

        return ['endpoint' => $config['endpoint'], 'bucket' => $config['bucket'], 'key' => $config['key'], 'secret' => $config['secret']];
    }

    /** Copies the newest verified backup when it has no copy yet. Returns its id, or null when there is nothing to do. */
    public static function run(): ?string
    {
        $config = self::config();
        $backup = Backup::config();
        $newest = DB::table('ops_backups')->where('state', 'verified')->orderByDesc('started_at')->first(['id', 'copied_at']);
        if ($newest === null || $newest->copied_at !== null) {
            return null;
        }
        $id = $newest->id;
        $dir = $backup['path'].'/'.$id;
        // Its own lease: a killed copy does not hold up the next backup.
        $lock = Backup::lease('ops:backup-copy');
        try {
            foreach (self::authentic($dir, $id, sodium_crypto_sign_publickey_from_secretkey($backup['signing'])) as $part => $sha256) {
                // The manifest marks the remote copy complete.
                if ($part === 'manifest.json') {
                    Backup::held($lock);
                }
                self::send($config, "$id/$part", "$dir/$part", $sha256);
            }
            Backup::held($lock);
            DB::table('ops_backups')->where('id', $id)->where('state', 'verified')->update(['copied_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        } finally {
            $lock->release();
        }

        return $id;
    }

    /**
     * The SHA-256 of each file, in the order to send them, of a backup whose manifest this server signed,
     * names this backup and matches both encrypted files.
     *
     * @return array<string,string>
     */
    private static function authentic(string $dir, string $id, string $public): array
    {
        $manifest = @file_get_contents("$dir/manifest.json");
        $signature = @file_get_contents("$dir/manifest.sig");
        if ($manifest === false || $signature === false) {
            throw new BackupFailure('missing');
        }
        if (strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES || ! sodium_crypto_sign_verify_detached($signature, $manifest, $public)) {
            throw new BackupFailure('signature');
        }
        $data = json_decode($manifest, true);
        if (! is_array($data) || ($data['format'] ?? null) !== Backup::FORMAT || ($data['id'] ?? null) !== $id) {
            throw new BackupFailure('corrupt');
        }
        $hashes = ['manifest.sig' => hash('sha256', $signature), 'manifest.json' => hash('sha256', $manifest)];
        $files = [];
        foreach (['database.bin', 'media.bin'] as $part) {
            $sha256 = @hash_file('sha256', "$dir/$part");
            if ($sha256 === false) {
                throw new BackupFailure('missing');
            }
            if ($sha256 !== ($data['parts'][$part]['sha256'] ?? null)) {
                throw new BackupFailure('corrupt');
            }
            $files[$part] = $sha256;
        }

        return $files + $hashes;
    }

    /** @param array{endpoint:string, bucket:string, key:string, secret:string} $config */
    public static function send(array $config, string $object, string $file, string $sha256): void
    {
        $bytes = filesize($file);
        $md5 = md5_file($file);
        if ($bytes === false || $bytes > self::MAX || $md5 === false) {
            throw new BackupFailure('copy-size');
        }
        // A bucket lock refuses to replace an object, so one that already arrived is left alone.
        if (self::holds(self::request($config, 'HEAD', $object), $md5, $bytes)) {
            return;
        }
        $body = @fopen($file, 'rb');
        if ($body === false) {
            throw new BackupFailure('missing');
        }
        $sent = self::request($config, 'PUT', $object, $sha256, $body);
        if (! $sent->successful() || trim($sent->header('ETag'), '"') !== $md5 || ! self::holds(self::request($config, 'HEAD', $object), $md5, $bytes)) {
            throw new BackupFailure('copy');
        }
    }

    /** @param array{endpoint:string, bucket:string, key:string, secret:string} $config
     * @param  resource|null  $body
     *
     * @phpstan-impure the answer depends on the bucket */
    public static function request(array $config, string $method, string $object, ?string $sha256 = null, $body = null): Response
    {
        $path = '/'.$config['bucket'].'/'.$object;
        $sha256 ??= hash('sha256', '');
        $headers = ['host' => (string) preg_replace('#\Ahttps?://#', '', $config['endpoint']), 'x-amz-content-sha256' => $sha256, 'x-amz-date' => gmdate('Ymd\THis\Z')];
        $client = Http::withOptions(['connect_timeout' => 10, 'timeout' => $body === null ? 60 : 3600, 'allow_redirects' => false])
            ->withHeaders($headers + ['Authorization' => self::authorization($config, 'auto', $method, $path, $headers)]);
        if ($body !== null) {
            $client = $client->withBody(Utils::streamFor($body), 'application/octet-stream');
        }
        try {
            return $client->send($method, $config['endpoint'].$path);
        } catch (Throwable) {
            throw new BackupFailure('copy');
        }
    }

    /**
     * AWS Signature Version 4 for a request without a query string.
     *
     * @param  array{key:string, secret:string}  $config
     * @param  array<string,string>  $headers  lowercase names, including host, x-amz-content-sha256 and x-amz-date
     */
    public static function authorization(array $config, string $region, string $method, string $path, array $headers): string
    {
        ksort($headers);
        $signed = implode(';', array_keys($headers));
        $lines = implode('', array_map(fn (string $name, string $value): string => "$name:$value\n", array_keys($headers), $headers));
        $request = implode("\n", [$method, implode('/', array_map(rawurlencode(...), explode('/', $path))), '', $lines, $signed, $headers['x-amz-content-sha256']]);
        $time = $headers['x-amz-date'];
        $scope = substr($time, 0, 8)."/$region/s3/aws4_request";
        $key = 'AWS4'.$config['secret'];
        foreach (explode('/', $scope) as $part) {
            $key = hash_hmac('sha256', $part, $key, true);
        }
        $signature = hash_hmac('sha256', "AWS4-HMAC-SHA256\n$time\n$scope\n".hash('sha256', $request), $key);

        return "AWS4-HMAC-SHA256 Credential={$config['key']}/$scope,SignedHeaders=$signed,Signature=$signature";
    }

    private static function holds(Response $head, string $md5, int $bytes): bool
    {
        if (! $head->successful() && $head->status() !== 404) {
            throw new BackupFailure('copy');
        }

        return $head->successful() && trim($head->header('ETag'), '"') === $md5 && (int) $head->header('Content-Length') === $bytes;
    }
}
