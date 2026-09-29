<?php

declare(strict_types=1);

// Local/server CLI harness only; not installed or reachable through the SSH gate.
if (PHP_SAPI !== 'cli' || PHP_OS_FAMILY !== 'Linux' || count($argv) !== 3 || ! function_exists('posix_geteuid')) {
    file_put_contents('php://stderr', "Usage: Linux PHP receive-bundle.php CANONICAL_PRIVATE_INBOX SHA256 < bundle.zip\n");
    exit(64);
}
require_once __DIR__.'/BundleReceiver.php';

ini_set('display_errors', 'stderr');
umask(0077);
try {
    (new BundleReceiver)->receive(STDIN, $argv[1], $argv[2], hrtime(true) / 1e9 + BundleReceiver::TIMEOUT_SECONDS);
    echo "Bundle received and hash verified only; not extracted or activated.\n";
} catch (RuntimeException $error) {
    file_put_contents('php://stderr', $error->getMessage()."\n");
    exit(78);
}
