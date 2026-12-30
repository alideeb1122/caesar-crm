<?php

namespace App\Reservations;

use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use GuzzleHttp\Psr7\StreamWrapper;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * RES-B2-30: where the private bytes of one reservation attachment live. Each row names its own backend: 'local' (the private
 * reservation_attachments disk: every file saved before B2 and every file while B2 is off) or 'b2' (a private Backblaze B2
 * bucket through the AWS SDK S3 client; nothing is signed here). Which backend a new file uses is TicketPendingUploads' choice
 * with ReservationStorageHealth; switching never moves, rewrites or deletes an existing file except through the verified
 * background offload. Errors and logs name an AWS error code at most, never a credential, endpoint, bucket or storage key.
 * Callers authorize first; nothing here checks scope.
 */
final class ReservationAttachmentStore
{
    public const LOCAL = 'local';

    public const B2 = 'b2';

    /** Lifetime of a presigned download link, issued only after the scoped download authorized the reader. */
    public const DOWNLOAD_MINUTES = 5;

    private const KEY = '/\A[0-9a-f]{64}\z/';

    /** Synthetic objects of the connection check: never a 64-hex attachment key, so never a real file. */
    private const CHECK_PREFIX = 'crm-connection-check/';

    private ?S3Client $client = null;

    /**
     * Writes one inspected file under a new key and proves the stored copy: locally by re-hashing it, on B2 by a Content-MD5
     * the service checks on receipt, then the stored size and SHA-256 metadata. Throws on any failure; the caller discards.
     */
    public function write(string $backend, string $key, string $source, string $sha256, string $mime): void
    {
        $stream = @fopen($source, 'rb');
        if ($stream === false) {
            throw new RuntimeException('Uploaded ticket file could not be read for staging.');
        }
        try {
            if ($backend === self::LOCAL) {
                $disk = Storage::disk(TicketPendingUploads::DISK);
                $disk->writeStream($key, $stream);
                if (hash_file('sha256', $disk->path($key)) !== $sha256) {
                    throw new RuntimeException('Staged ticket file content changed during upload.');
                }

                return;
            }
            $this->requireB2($backend);
            $size = filesize($source);
            $md5 = hash_file('md5', $source, true);
            if ($size === false || $md5 === false || hash_file('sha256', $source) !== $sha256) {
                throw new RuntimeException('Staged ticket file content changed during upload.');
            }
            // A change after these hashes fails the service's own Content-MD5 check, so nothing unverified is stored.
            $this->call('PutObject', fn (S3Client $s3) => $s3->putObject($this->object($key) + [
                'Body' => $stream, 'ContentLength' => $size, 'ContentMD5' => base64_encode($md5), 'ContentType' => $mime,
                'ContentDisposition' => 'attachment', 'CacheControl' => 'no-store, private', 'Metadata' => ['sha256' => $sha256],
            ]));
            if (! $this->matches($key, $size, $sha256)) {
                throw new RuntimeException('Staged ticket file content changed during upload.');
            }
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    /**
     * A readable stream of the stored bytes, or null when the object is missing; the caller still checks size and SHA-256.
     * Throws when the backend cannot be read, which callers report as unreadable rather than missing.
     *
     * @return resource|null
     */
    public function stream(object $file)
    {
        $key = $this->key($file->storage_key);
        if (($file->storage_backend ?? self::LOCAL) === self::LOCAL) {
            $path = Storage::disk(TicketPendingUploads::DISK)->path($key);
            $stream = is_file($path) && ! is_link($path) ? @fopen($path, 'rb') : false;

            return $stream === false ? null : $stream;
        }
        $this->requireB2($file->storage_backend);
        try {
            $result = $this->client()->getObject($this->object($key));
        } catch (S3Exception $error) {
            if ($this->missing($error)) {
                return null;
            }
            throw $this->failure('GetObject', $error);
        }

        return StreamWrapper::getResource($result['Body']);
    }

    /** Whether the stored bytes still have the recorded size and SHA-256; a missing or unreadable copy is false. */
    public function verify(object $file): bool
    {
        try {
            $stream = $this->stream($file);
        } catch (Throwable) {
            return false;
        }
        if ($stream === null) {
            return false;
        }
        try {
            $hash = hash_init('sha256');
            $size = 0;
            while (! feof($stream) && $size <= (int) $file->size_bytes) {
                $chunk = fread($stream, 65536);
                if ($chunk === false) {
                    return false;
                }
                $size += strlen($chunk);
                hash_update($hash, $chunk);
            }

            return $size === (int) $file->size_bytes && hash_equals($file->sha256, hash_final($hash));
        } finally {
            fclose($stream);
        }
    }

    /**
     * A short-lived presigned GET for one authorized B2 file, or null when its object is missing or no longer has the recorded
     * size and SHA-256 metadata. The bytes never pass this server; their integrity rests on the upload's Content-MD5 check.
     */
    public function downloadUrl(object $file, string $name, string $mime): ?string
    {
        $key = $this->key($file->storage_key);
        $this->requireB2($file->storage_backend);
        if (! $this->matches($key, (int) $file->size_bytes, $file->sha256)) {
            return null;
        }
        $command = $this->client()->getCommand('GetObject', $this->object($key) + [
            'ResponseContentType' => $mime, 'ResponseCacheControl' => 'no-store, private',
            'ResponseContentDisposition' => 'attachment; filename="'.preg_replace('/[^A-Za-z0-9._-]/', '_', $name).'"; filename*=UTF-8\'\''.rawurlencode($name),
        ]);

        return (string) $this->client()->createPresignedRequest($command, '+'.self::DOWNLOAD_MINUTES.' minutes')->getUri();
    }

    /**
     * Removes the bytes of one key and proves they are gone. B2 keeps every version, so each version and delete marker of
     * exactly this key is deleted by its version ID (a plain delete would only hide it), then the listing must be empty.
     * Already gone is success, so a repeat is harmless. Throws on any failure or remaining version.
     */
    public function remove(string $backend, string $key): void
    {
        $key = $this->key($key);
        if ($backend === self::LOCAL) {
            $path = Storage::disk(TicketPendingUploads::DISK)->path($key);
            if (is_link($path)) {
                throw new RuntimeException('Refusing to remove a linked reservation file.');
            }
            if (is_file($path) && ! @unlink($path)) {
                throw new RuntimeException('Reservation file could not be removed.');
            }
            clearstatcache(true, $path);
            if (file_exists($path)) {
                throw new RuntimeException('Reservation file is still present after removal.');
            }

            return;
        }
        $this->requireB2($backend);
        $this->removeVersions($key);
    }

    /**
     * The Artisan connection check: put, head, get, presign and version-specific delete of one random synthetic object outside
     * the attachment key space, then a listing that must be empty. Returns each step's outcome; only AWS error codes are shown.
     * The synthetic object is removed even after a failed step. It works before B2 is enabled, so credentials can be tested first.
     *
     * @return list<array{step: string, ok: bool, detail: string}>
     */
    public function check(): array
    {
        $key = self::CHECK_PREFIX.bin2hex(random_bytes(16));
        $bytes = random_bytes(1024);
        $sha256 = hash('sha256', $bytes);
        $steps = [];
        $run = function (string $step, callable $action) use (&$steps): bool {
            try {
                $action();
                $steps[] = ['step' => $step, 'ok' => true, 'detail' => 'ok'];

                return true;
            } catch (Throwable $error) {
                $steps[] = ['step' => $step, 'ok' => false, 'detail' => $error instanceof S3Exception ? (string) ($error->getAwsErrorCode() ?? 'error') : ($error->getMessage() === 'Reservation B2 storage is not configured.' ? $error->getMessage() : 'check failed')];

                return false;
            }
        };
        if (! $run('configuration', fn () => $this->client())) {
            return $steps;
        }
        try {
            $run('put', fn () => $this->client()->putObject($this->object($key) + ['Body' => $bytes, 'ContentMD5' => base64_encode(md5($bytes, true)),
                'ContentType' => 'application/octet-stream', 'Metadata' => ['sha256' => $sha256]]))
                && $run('head', fn () => $this->matches($key, strlen($bytes), $sha256) ?: throw new RuntimeException('size or checksum differs'))
                && $run('get', fn () => hash('sha256', (string) $this->client()->getObject($this->object($key))['Body']) === $sha256 ?: throw new RuntimeException('content differs'))
                && $run('presign', fn () => $this->client()->createPresignedRequest($this->client()->getCommand('GetObject', $this->object($key)), '+1 minutes'));
        } finally {
            $run('delete', fn () => $this->removeVersions($key));
        }

        return $steps;
    }

    /** The private local path of an attachment key, for the background offload's source. */
    public function localPath(string $key): string
    {
        return Storage::disk(TicketPendingUploads::DISK)->path($this->key($key));
    }

    /**
     * Background capacity measurement: the bytes of every version in the bucket (delete markers have none), page by page.
     * Throws on any failure or more than $maxPages pages, so a partial sum is never taken as the usage.
     */
    public function bucketBytes(int $maxPages = 1000): int
    {
        $bytes = 0;
        $marker = [];
        for ($page = 0; $page < $maxPages; $page++) {
            $result = $this->call('ListObjectVersions', fn (S3Client $s3) => $s3->listObjectVersions(['Bucket' => $this->bucket(), 'MaxKeys' => 1000] + $marker));
            foreach ($result['Versions'] ?? [] as $version) {
                $bytes += (int) ($version['Size'] ?? 0);
            }
            if (! ($result['IsTruncated'] ?? false)) {
                return $bytes;
            }
            $marker = ['KeyMarker' => (string) ($result['NextKeyMarker'] ?? ''), 'VersionIdMarker' => (string) ($result['NextVersionIdMarker'] ?? '')];
        }
        throw new RuntimeException('Reservation B2 bucket listing exceeded its page bound.');
    }

    /** Check bucket reachability after a failure without uploading or fetching customer data. */
    public function probe(): void
    {
        $this->call('ListObjectVersions', fn (S3Client $s3) => $s3->listObjectVersions([
            'Bucket' => $this->bucket(), 'Prefix' => self::CHECK_PREFIX, 'MaxKeys' => 1,
        ]));
    }

    private function removeVersions(string $key): void
    {
        foreach ($this->versions($key) as $version) {
            $this->call('DeleteObject', fn (S3Client $s3) => $s3->deleteObject($this->object($key) + ['VersionId' => $version]));
        }
        if ($this->versions($key) !== []) {
            throw new RuntimeException('Reservation file versions remain after removal.');
        }
    }

    /** @return list<string> version IDs of every version and delete marker of exactly this key */
    private function versions(string $key): array
    {
        $result = $this->call('ListObjectVersions', fn (S3Client $s3) => $s3->listObjectVersions(['Bucket' => $this->bucket(), 'Prefix' => $key, 'MaxKeys' => 1000]));
        if ($result['IsTruncated'] ?? false) {
            throw new RuntimeException('Unexpected number of reservation file versions.');
        }
        $versions = [];
        foreach ([...($result['Versions'] ?? []), ...($result['DeleteMarkers'] ?? [])] as $entry) {
            if (($entry['Key'] ?? null) === $key) {
                if (! is_string($entry['VersionId'] ?? null) || $entry['VersionId'] === '' || $entry['VersionId'] === 'null') {
                    throw new RuntimeException('Reservation file version has no ID.');
                }
                $versions[] = $entry['VersionId'];
            }
        }

        return $versions;
    }

    /** Whether the object exists with the recorded size and SHA-256 metadata; a missing object is false, other errors throw. */
    private function matches(string $key, int $size, string $sha256): bool
    {
        try {
            $head = $this->client()->headObject($this->object($key));
        } catch (S3Exception $error) {
            if ($this->missing($error)) {
                return false;
            }
            throw $this->failure('HeadObject', $error);
        }

        return (int) ($head['ContentLength'] ?? -1) === $size && hash_equals($sha256, (string) ($head['Metadata']['sha256'] ?? ''));
    }

    private function call(string $operation, callable $action): mixed
    {
        try {
            return $action($this->client());
        } catch (S3Exception $error) {
            throw $this->failure($operation, $error);
        }
    }

    /** The original exception is not chained: its message names the endpoint, bucket and key. */
    private function failure(string $operation, S3Exception $error): RuntimeException
    {
        return new RuntimeException('Reservation B2 '.$operation.' failed: '.($error->getAwsErrorCode() ?? 'error').'.');
    }

    private function missing(S3Exception $error): bool
    {
        return $error->getStatusCode() === 404 || in_array($error->getAwsErrorCode(), ['NoSuchKey', 'NotFound'], true);
    }

    private function key(mixed $key): string
    {
        if (! is_string($key) || preg_match(self::KEY, $key) !== 1) {
            throw new RuntimeException('Refusing a key not produced by ticket intake.');
        }

        return $key;
    }

    private function requireB2(mixed $backend): void
    {
        if ($backend !== self::B2) {
            throw new RuntimeException('Unknown reservation file backend.');
        }
    }

    /** @return array{Bucket: string, Key: string} */
    private function object(string $key): array
    {
        return ['Bucket' => $this->bucket(), 'Key' => $key];
    }

    private function bucket(): string
    {
        return (string) config('reservations.b2.bucket');
    }

    /**
     * The S3 client from the RESERVATION_B2_* settings; the container seam lets tests bind an in-memory handler. Checksums
     * follow the S3-compatible "when required" mode, since this code sends its own Content-MD5.
     */
    private function client(): S3Client
    {
        if ($this->client !== null) {
            return $this->client;
        }
        $config = config('reservations.b2');
        foreach (['key_id', 'secret', 'bucket', 'region', 'endpoint'] as $name) {
            if (! is_string($config[$name] ?? null) || trim($config[$name]) === '') {
                throw new RuntimeException('Reservation B2 storage is not configured.');
            }
        }
        if (! str_starts_with($config['endpoint'], 'https://')) {
            throw new RuntimeException('Reservation B2 endpoint must use HTTPS.');
        }
        $timeout = max(1, min(60, (int) ($config['timeout_seconds'] ?? 10)));

        return $this->client = app()->make(S3Client::class, ['args' => [
            'version' => 'latest', 'region' => $config['region'], 'endpoint' => $config['endpoint'], 'use_path_style_endpoint' => true,
            'credentials' => ['key' => $config['key_id'], 'secret' => $config['secret']],
            'request_checksum_calculation' => 'when_required', 'response_checksum_validation' => 'when_required',
            'http' => ['connect_timeout' => min(5, $timeout), 'timeout' => $timeout], 'retries' => 1,
        ]]);
    }
}
