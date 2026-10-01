<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use ZipArchive;

require_once dirname(__DIR__, 2).'/tools/deploy/ConsumedInbox.php';
require_once dirname(__DIR__, 2).'/tools/deploy/UploadInbox.php';

final class ConsumedInboxTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = str_replace('\\', '/', sys_get_temp_dir()).'/crm-consume-'.bin2hex(random_bytes(8));
        mkdir($this->root, 0700);
        mkdir($this->root.'/inbox', 0700);
        mkdir($this->root.'/private', 0700);
        file_put_contents($this->root.'/upload.lock', '');
        chmod($this->root.'/upload.lock', 0600);
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->root);
    }

    public function test_verified_bundle_moves_beside_candidate_and_next_upload_can_start(): void
    {
        $this->bundle();
        $source = $this->root.'/inbox/bundle.zip';
        $digest = hash_file('sha256', $source);

        $candidate = (new \ConsumedInbox)->consume($this->root, $this->root.'/private', $digest);

        self::assertSame('verified-app', file_get_contents($candidate.'/public/index.php'));
        $identifier = substr(basename($candidate), strlen('candidate-'));
        $received = $this->root.'/private/received-'.$identifier.'.zip';
        self::assertFileExists($received);
        self::assertSame($digest, hash_file('sha256', $received));
        self::assertFileDoesNotExist($source);

        $input = tmpfile();
        fwrite($input, 'next bundle bytes');
        rewind($input);
        try {
            (new \UploadInbox)->receive($input, $this->root, hash('sha256', 'next bundle bytes'));
        } finally {
            fclose($input);
        }
        self::assertSame('next bundle bytes', file_get_contents($source));
    }

    public function test_wrong_approved_digest_leaves_inbox_occupied_without_candidate(): void
    {
        $this->bundle();
        $source = $this->root.'/inbox/bundle.zip';
        $original = hash_file('sha256', $source);

        try {
            (new \ConsumedInbox)->consume($this->root, $this->root.'/private', str_repeat('0', 64));
            self::fail('Wrong approved digest was accepted.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('digest', $error->getMessage());
            self::assertSame($original, hash_file('sha256', $source));
            self::assertSame([], glob($this->root.'/private/*'));
        }
    }

    public function test_active_upload_lock_refuses_consumption_without_changes(): void
    {
        $this->bundle();
        $source = $this->root.'/inbox/bundle.zip';
        $lock = fopen($this->root.'/upload.lock', 'c+b');
        flock($lock, LOCK_EX);
        try {
            try {
                (new \ConsumedInbox)->consume($this->root, $this->root.'/private', hash_file('sha256', $source));
                self::fail('Concurrent consumption was accepted.');
            } catch (RuntimeException $error) {
                self::assertStringContainsString('Another upload is active', $error->getMessage());
                self::assertFileExists($source);
                self::assertSame([], glob($this->root.'/private/*'));
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function test_private_preflight_residue_refuses_consumption_before_copy(): void
    {
        $this->bundle();
        mkdir($this->root.'/private/incomplete-old', 0700);
        $source = $this->root.'/inbox/bundle.zip';

        try {
            (new \ConsumedInbox)->consume($this->root, $this->root.'/private', hash_file('sha256', $source));
            self::fail('Preflight residue was ignored.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('residue', $error->getMessage());
            self::assertFileExists($source);
            self::assertSame([], glob($this->root.'/private/candidate-*'));
        }
    }

    public function test_orphan_candidate_refuses_next_consumption(): void
    {
        $this->bundle();
        $source = $this->root.'/inbox/bundle.zip';
        mkdir($this->root.'/private/candidate-'.str_repeat('a', 32), 0700);

        $this->assertCannotConsumeWithoutMoving($source, 'regular file');
    }

    public function test_orphan_received_archive_refuses_next_consumption(): void
    {
        $this->bundle();
        $source = $this->root.'/inbox/bundle.zip';
        $received = $this->root.'/private/received-'.str_repeat('a', 32).'.zip';
        copy($source, $received);
        chmod($received, 0600);

        $this->assertCannotConsumeWithoutMoving($source, 'canonical path');
    }

    public function test_complete_pair_allows_a_later_bundle_to_be_consumed(): void
    {
        $this->bundle();
        $source = $this->root.'/inbox/bundle.zip';
        (new \ConsumedInbox)->consume($this->root, $this->root.'/private', hash_file('sha256', $source));
        $this->bundle();

        $second = (new \ConsumedInbox)->consume($this->root, $this->root.'/private', hash_file('sha256', $source));

        self::assertDirectoryExists($second);
        self::assertCount(2, glob($this->root.'/private/candidate-*'));
        self::assertCount(2, glob($this->root.'/private/received-*.zip'));
        self::assertFileDoesNotExist($source);
    }

    public function test_missing_upload_lock_is_not_created(): void
    {
        $this->bundle();
        $source = $this->root.'/inbox/bundle.zip';
        unlink($this->root.'/upload.lock');

        $this->assertCannotConsumeWithoutMoving($source, 'regular file');
        self::assertFileDoesNotExist($this->root.'/upload.lock');
    }

    public function test_bad_zip_integrity_keeps_inbox_and_only_incomplete_private_candidate(): void
    {
        $this->bundle();
        $source = $this->root.'/inbox/bundle.zip';
        $bytes = file_get_contents($source);
        self::assertSame(1, substr_count($bytes, 'verified-app'));
        file_put_contents($source, str_replace('verified-app', 'altered--app', $bytes));

        try {
            (new \ConsumedInbox)->consume($this->root, $this->root.'/private', hash_file('sha256', $source));
            self::fail('Corrupt ZIP was accepted.');
        } catch (RuntimeException) {
            self::assertFileExists($source);
            self::assertSame([], glob($this->root.'/private/candidate-*'));
            self::assertSame([], glob($this->root.'/private/received-*'));
            self::assertCount(1, glob($this->root.'/private/incomplete-*'));
        }
    }

    public function test_hard_linked_received_bundle_is_refused(): void
    {
        $this->bundle();
        $source = $this->root.'/inbox/bundle.zip';
        $outside = $this->root.'/outside.zip';
        rename($source, $outside);
        if (! link($outside, $source)) {
            self::markTestSkipped('Hard links unavailable on this filesystem.');
        }

        try {
            (new \ConsumedInbox)->consume($this->root, $this->root.'/private', hash_file('sha256', $outside));
            self::fail('Hard-linked received bundle was accepted.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('regular file', $error->getMessage());
            self::assertFileExists($outside);
            self::assertSame([], glob($this->root.'/private/*'));
        }
    }

    public function test_unsafe_linux_bundle_mode_is_refused_without_moving_it(): void
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            self::markTestSkipped('Linux mode check.');
        }
        $this->bundle();
        $source = $this->root.'/inbox/bundle.zip';
        chmod($source, 0644);

        try {
            (new \ConsumedInbox)->consume($this->root, $this->root.'/private', hash_file('sha256', $source));
            self::fail('Unsafe received bundle mode was accepted.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('Unsafe', $error->getMessage());
            self::assertFileExists($source);
            self::assertSame([], glob($this->root.'/private/*'));
        }
    }

    private function bundle(): void
    {
        $zip = new ZipArchive;
        $path = $this->root.'/inbox/bundle.zip';
        self::assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        foreach (['artisan', 'composer.json', 'composer.lock', 'bootstrap/app.php', 'public/index.php', 'vendor/autoload.php'] as $name) {
            self::assertTrue($zip->addFromString($name, $name === 'public/index.php' ? 'verified-app' : 'fixture'));
            self::assertTrue($zip->setExternalAttributesName($name, ZipArchive::OPSYS_UNIX, 0100600 << 16));
            if ($name === 'public/index.php') {
                self::assertTrue($zip->setCompressionName($name, ZipArchive::CM_STORE));
            }
        }
        self::assertTrue($zip->close());
        chmod($path, 0600);
    }

    private function assertCannotConsumeWithoutMoving(string $source, string $expectedMessage): void
    {
        $digest = hash_file('sha256', $source);
        $before = $this->privateEntries();
        try {
            (new \ConsumedInbox)->consume($this->root, $this->root.'/private', $digest);
            self::fail('Unsafe private state was accepted.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString($expectedMessage, $error->getMessage());
            self::assertSame($digest, hash_file('sha256', $source));
            self::assertSame($before, $this->privateEntries());
        }
    }

    private function privateEntries(): array
    {
        $entries = glob($this->root.'/private/*');
        sort($entries);

        return $entries;
    }
}
