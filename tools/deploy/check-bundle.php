<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli' || count($argv) !== 3 || ! class_exists(ZipArchive::class)) {
    file_put_contents('php://stderr', "Usage: PHP with zip check-bundle.php BUNDLE.zip NEW_PRIVATE_SCRATCH\n");
    exit(64);
}
require_once __DIR__.'/ReleaseBundle.php';

try {
    (new ReleaseBundle)->extract($argv[1], str_replace('\\', '/', $argv[2]));
    echo "Bundle extracted to private scratch only; not activated.\n";
} catch (RuntimeException $error) {
    file_put_contents('php://stderr', $error->getMessage()."\n");
    file_put_contents('php://stderr', "Any created scratch is incomplete: discard it; never activate it.\n");
    exit(78);
}
