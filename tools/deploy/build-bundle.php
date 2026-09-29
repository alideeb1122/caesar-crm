<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli' || count($argv) !== 4 || ! class_exists(ZipArchive::class)) {
    file_put_contents('php://stderr', "Usage: PHP with zip build-bundle.php CLEAN_SOURCE NEW_OUTPUT FULL_COMMIT\n");
    exit(64);
}
require_once __DIR__.'/ReleaseBuilder.php';

try {
    (new ReleaseBuilder)->build($argv[1], $argv[2], $argv[3]);
    echo "Bundle and manifest verified; not uploaded or activated.\n";
} catch (RuntimeException|JsonException $error) {
    file_put_contents('php://stderr', $error->getMessage()."\n");
    file_put_contents('php://stderr', "Failed output is incomplete: never upload or activate it.\n");
    exit(78);
}
