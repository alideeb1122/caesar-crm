<?php

declare(strict_types=1);

require_once __DIR__.'/UploadInbox.php';

if (PHP_SAPI !== 'cli') {
    exit(64);
}
$command = getenv('SSH_ORIGINAL_COMMAND');
if ($command === 'crm-staging-probe') {
    $required = ['ctype', 'curl', 'dom', 'fileinfo', 'filter', 'hash', 'mbstring', 'openssl', 'pdo_mysql', 'session', 'tokenizer', 'xml'];
    $missing = array_values(array_filter($required, fn (string $extension): bool => ! extension_loaded($extension)));
    $ready = PHP_VERSION_ID >= 80400 && $missing === [] && PHP_OS_FAMILY === 'Linux' && function_exists('posix_geteuid');
    echo json_encode(['protocol' => 2, 'mode' => 'upload-only', 'ready' => $ready, 'php' => PHP_VERSION, 'missing_extensions' => $missing], JSON_THROW_ON_ERROR)."\n";
    exit($ready ? 0 : 78);
}
if (! is_string($command) || ! preg_match('/\Acrm-staging-upload ([a-f0-9]{64})\z/', $command, $request)) {
    fwrite(STDERR, "Deployment command denied.\n");
    exit(64);
}
if (PHP_OS_FAMILY !== 'Linux' || PHP_VERSION_ID < 80400 || ! function_exists('posix_geteuid')
    || posix_geteuid() === 0 || realpath('/home/caesar') !== '/home/caesar' || fileowner('/home/caesar') !== posix_geteuid()) {
    fwrite(STDERR, "Upload runtime/account unavailable.\n");
    exit(78);
}
umask(0077);
ini_set('display_errors', 'stderr');
try {
    (new UploadInbox)->receive(STDIN, '/home/caesar/.caesar-crm-deploy', $request[1]);
    echo json_encode(['status' => 'received-not-activated', 'sha256' => $request[1]], JSON_THROW_ON_ERROR)."\n";
} catch (RuntimeException $error) {
    fwrite(STDERR, $error->getMessage()."\n");
    exit(78);
}
