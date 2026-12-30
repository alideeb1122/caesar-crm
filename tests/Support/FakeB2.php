<?php

namespace Tests\Support;

use Aws\CommandInterface;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use Closure;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\RequestInterface;

/**
 * RES-B2-30: an in-memory versioned bucket behind the real AWS SDK S3 client (its validation, serialization and signing still
 * run); only the HTTP send is replaced, so no network is used. Like B2 it keeps every version, checks Content-MD5 and adds a
 * delete marker for a delete without a version ID. Failures are injected per operation with an AWS error code.
 */
final class FakeB2
{
    public const SECRET = 'fake-b2-secret-never-shown';

    /** @var array<string, array<string, array{bytes: ?string, metadata: array, marker: bool}>> key => version ID => entry, oldest first */
    public array $objects = [];

    /** @var list<array{0: string, 1: array}> operation name and its parameters without the body */
    public array $calls = [];

    /** @var array<string, string> operation name => AWS error code it fails with */
    public array $failures = [];

    /** Runs after a stored PutObject, before the SDK returns: lets a test interleave another writer, such as the cleanup. */
    public ?Closure $afterPut = null;

    private int $version = 0;

    /** Configures enabled B2 settings and binds the S3 client seam to this fake. */
    public static function bind(bool $enabled = true): self
    {
        $fake = new self;
        config()->set('reservations.b2', ['enabled' => $enabled, 'key_id' => 'fake-key-id', 'secret' => self::SECRET, 'bucket' => 'crm-fake-bucket',
            'region' => 'eu-central-003', 'endpoint' => 'https://s3.eu-central-003.backblazeb2.com'] + (array) config('reservations.b2'));
        app()->bind(S3Client::class, fn ($app, array $parameters): S3Client => new S3Client(['handler' => $fake->handle(...)] + $parameters['args']));

        return $fake;
    }

    /** Adds a version (or a delete marker) to a key directly, as another writer or a hide would. */
    public function addVersion(string $key, ?string $bytes, bool $marker = false): string
    {
        $id = 'v'.(++$this->version);
        $this->objects[$key][$id] = ['bytes' => $bytes, 'metadata' => [], 'marker' => $marker];

        return $id;
    }

    /** @return list<string> keys with at least one version or marker */
    public function keys(): array
    {
        return array_keys(array_filter($this->objects));
    }

    /** @return list<string> */
    public function operations(): array
    {
        return array_column($this->calls, 0);
    }

    public function handle(CommandInterface $command, ?RequestInterface $request = null): PromiseInterface
    {
        $name = $command->getName();
        $args = $command->toArray();
        $body = $args['Body'] ?? null;
        unset($args['Body'], $args['@http'], $args['@context']);
        $this->calls[] = [$name, $args];
        if (isset($this->failures[$name])) {
            return $this->error($command, $this->failures[$name], 500);
        }
        $key = $args['Key'] ?? null;
        $latest = $key === null ? null : $this->latest($key);

        return match ($name) {
            'PutObject' => $this->put($command, $key, $request?->getBody() ?? $body, $args),
            'HeadObject' => $latest === null ? $this->error($command, 'NotFound', 404)
                : Create::promiseFor(new Result(['ContentLength' => strlen($latest['bytes']), 'Metadata' => $latest['metadata']])),
            'GetObject' => $latest === null ? $this->error($command, 'NoSuchKey', 404)
                : Create::promiseFor(new Result(['Body' => Utils::streamFor($latest['bytes']), 'ContentLength' => strlen($latest['bytes'])])),
            'DeleteObject' => $this->delete($key, $args['VersionId'] ?? null),
            'ListObjectVersions' => Create::promiseFor(new Result($this->list((string) ($args['Prefix'] ?? '')))),
            default => $this->error($command, 'NotImplemented', 501),
        };
    }

    private function put(CommandInterface $command, string $key, mixed $body, array $args): PromiseInterface
    {
        $stream = Utils::streamFor($body);
        if ($stream->isSeekable()) {
            $stream->rewind();
        }
        $bytes = $stream->getContents();
        if (isset($args['ContentMD5']) && ! hash_equals($args['ContentMD5'], base64_encode(md5($bytes, true)))) {
            return $this->error($command, 'BadDigest', 400);
        }
        $id = 'v'.(++$this->version);
        $this->objects[$key][$id] = ['bytes' => $bytes, 'metadata' => $args['Metadata'] ?? [], 'marker' => false];
        if ($this->afterPut !== null) {
            ($this->afterPut)();
        }

        return Create::promiseFor(new Result(['VersionId' => $id]));
    }

    private function delete(string $key, ?string $version): PromiseInterface
    {
        if ($version === null) {
            $this->addVersion($key, null, true);
        } else {
            unset($this->objects[$key][$version]);
        }

        return Create::promiseFor(new Result([]));
    }

    private function list(string $prefix): array
    {
        $versions = [];
        $markers = [];
        foreach ($this->objects as $key => $entries) {
            if (! str_starts_with($key, $prefix)) {
                continue;
            }
            foreach ($entries as $id => $entry) {
                if ($entry['marker']) {
                    $markers[] = ['Key' => $key, 'VersionId' => (string) $id];
                } else {
                    $versions[] = ['Key' => $key, 'VersionId' => (string) $id, 'Size' => strlen((string) $entry['bytes'])];
                }
            }
        }

        return ['Versions' => $versions, 'DeleteMarkers' => $markers, 'IsTruncated' => false];
    }

    /** @return array{bytes: string, metadata: array}|null the newest version unless it is a delete marker */
    private function latest(string $key): ?array
    {
        $entries = $this->objects[$key] ?? [];
        $last = $entries === [] ? null : end($entries);

        return $last === null || $last['marker'] ? null : $last;
    }

    private function error(CommandInterface $command, string $code, int $status): PromiseInterface
    {
        return Create::rejectionFor(new S3Exception('Fake B2 '.$code.' at https://s3.eu-central-003.backblazeb2.com/crm-fake-bucket', $command,
            ['code' => $code, 'response' => new Response($status)]));
    }
}
