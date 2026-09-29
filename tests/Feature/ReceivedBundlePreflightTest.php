<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use ZipArchive;

require_once dirname(__DIR__, 2).'/tools/deploy/ReceivedBundlePreflight.php';

final class ReceivedBundlePreflightTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = str_replace('\\', '/', sys_get_temp_dir()).'/crm-preflight-'.bin2hex(random_bytes(8));
        mkdir($this->root, 0700);
        mkdir($this->root.'/inbox', 0700);
        mkdir($this->root.'/private', 0700);
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->root);
    }

    public function test_matching_received_bundle_extracts_to_private_candidate_without_activation(): void
    {
        $this->bundle();
        $digest = hash_file('sha256', $this->root.'/inbox/bundle.zip');

        $candidate = (new \ReceivedBundlePreflight)->extract($this->root.'/inbox', $this->root.'/private', $digest);

        self::assertSame('unique-crc-fixture', file_get_contents($candidate.'/public/index.php'));
        self::assertFileExists($this->root.'/inbox/bundle.zip');
        self::assertFileDoesNotExist($this->root.'/public/index.php');
        self::assertCount(1, glob($this->root.'/private/*'));
    }

    public function test_wrong_expected_digest_rejects_without_extraction_or_copy(): void
    {
        $this->bundle();

        try {
            (new \ReceivedBundlePreflight)->extract($this->root.'/inbox', $this->root.'/private', str_repeat('0', 64));
            self::fail('Mismatched digest was accepted.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('digest', $error->getMessage());
            self::assertSame([], glob($this->root.'/private/*'));
            self::assertFileExists($this->root.'/inbox/bundle.zip');
        }
    }

    public function test_linked_bundle_is_refused_without_touching_target(): void
    {
        $this->bundle();
        $source = $this->root.'/inbox/bundle.zip';
        rename($source, $this->root.'/outside.zip');
        if (! link($this->root.'/outside.zip', $source)) {
            self::markTestSkipped('Hard links unavailable on this filesystem.');
        }

        try {
            (new \ReceivedBundlePreflight)->extract($this->root.'/inbox', $this->root.'/private', hash_file('sha256', $this->root.'/outside.zip'));
            self::fail('Hard-linked bundle was accepted.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('regular file', $error->getMessage());
            self::assertSame([], glob($this->root.'/private/*'));
        }
    }

    public function test_matching_digest_does_not_make_invalid_zip_acceptable(): void
    {
        file_put_contents($this->root.'/inbox/bundle.zip', 'not a zip');
        self::assertTrue(chmod($this->root.'/inbox/bundle.zip', 0600));
        $digest = hash_file('sha256', $this->root.'/inbox/bundle.zip');

        try {
            (new \ReceivedBundlePreflight)->extract($this->root.'/inbox', $this->root.'/private', $digest);
            self::fail('Invalid ZIP was accepted.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('Unreadable bundle', $error->getMessage());
            self::assertSame([], glob($this->root.'/private/*'));
        }
    }

    public function test_bad_entry_crc_leaves_only_an_incomplete_private_candidate(): void
    {
        $this->bundle();
        $path = $this->root.'/inbox/bundle.zip';
        $bytes = file_get_contents($path);
        self::assertSame(1, substr_count($bytes, 'unique-crc-fixture'));
        file_put_contents($path, str_replace('unique-crc-fixture', 'broken-crc-fixture', $bytes));

        try {
            (new \ReceivedBundlePreflight)->extract($this->root.'/inbox', $this->root.'/private', hash_file('sha256', $path));
            self::fail('Corrupt ZIP was accepted.');
        } catch (RuntimeException) {
            self::assertSame([], glob($this->root.'/private/candidate-*'));
            self::assertCount(1, glob($this->root.'/private/incomplete-*'));
        }
    }

    #[DataProvider('unsafeModes')]
    public function test_unsafe_linux_permissions_are_rejected_before_copy(string $target): void
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            self::markTestSkipped('Linux ownership and mode checks are platform-specific.');
        }
        $this->bundle();
        chmod($this->root.'/'.$target, 0777);

        try {
            (new \ReceivedBundlePreflight)->extract($this->root.'/inbox', $this->root.'/private', hash_file('sha256', $this->root.'/inbox/bundle.zip'));
            self::fail('Unsafe permissions were accepted.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('Unsafe', $error->getMessage());
            self::assertSame([], glob($this->root.'/private/*'));
        }
    }

    public static function unsafeModes(): array
    {
        return [
            'inbox' => ['inbox'],
            'candidate root' => ['private'],
            'received bundle' => ['inbox/bundle.zip'],
        ];
    }

    private function bundle(): void
    {
        $zip = new ZipArchive;
        $path = $this->root.'/inbox/bundle.zip';
        self::assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        foreach (['artisan', 'composer.json', 'composer.lock', 'bootstrap/app.php', 'public/index.php', 'vendor/autoload.php'] as $name) {
            self::assertTrue($zip->addFromString($name, $name === 'public/index.php' ? 'unique-crc-fixture' : 'fixture'));
            self::assertTrue($zip->setExternalAttributesName($name, ZipArchive::OPSYS_UNIX, 0100600 << 16));
            if ($name === 'public/index.php') {
                self::assertTrue($zip->setCompressionName($name, ZipArchive::CM_STORE));
            }
        }
        self::assertTrue($zip->close());
        chmod($path, 0600);
    }
}
