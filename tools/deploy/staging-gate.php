<?php

declare(strict_types=1);

// SSH invokes this file directly; never interpret or execute the supplied command.
if (PHP_SAPI !== 'cli') {
    exit(64);
}

if (getenv('SSH_ORIGINAL_COMMAND') !== 'crm-staging-probe') {
    fwrite(STDERR, "Deployment command denied.\n");
    exit(64);
}

$required = ['ctype', 'curl', 'dom', 'fileinfo', 'filter', 'hash', 'mbstring', 'openssl', 'pdo_mysql', 'session', 'tokenizer', 'xml'];
$missing = array_values(array_filter($required, fn (string $extension): bool => ! extension_loaded($extension)));
$ready = PHP_VERSION_ID >= 80400 && $missing === [];

echo json_encode([
    'protocol' => 1,
    'mode' => 'probe-only',
    'ready' => $ready,
    'php' => PHP_VERSION,
    'missing_extensions' => $missing,
], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n";

exit($ready ? 0 : 78);
