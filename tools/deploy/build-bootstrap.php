<?php

declare(strict_types=1);

// Produces a paste-once shell command. Reads a public key only, never a private key.
if (PHP_SAPI !== 'cli' || count($argv) !== 3) {
    exit(64);
}
$read = static function (string $path): string {
    $contents = file_get_contents($path);
    if ($contents === false || $contents === '') {
        throw new RuntimeException('Required bootstrap input is missing or empty.');
    }

    return str_replace("\r\n", "\n", $contents);
};
$publicKey = trim($read($argv[1]));
if (! str_starts_with($publicKey, 'ssh-ed25519 ') || str_contains($publicKey, "\n") || str_contains($publicKey, "\r")) {
    throw new RuntimeException('Input must be one public Ed25519 key, not private material.');
}
$source = $read(__DIR__.'/BootstrapInstaller.php');
$gate = $read(__DIR__.'/staging-gate.php');
$payload = $source."\n".'$publicKey = '.var_export($publicKey, true).";\n".'$gate = base64_decode('.var_export(base64_encode($gate), true).", true);\n";
$payload .= <<<'PHP'

if (PHP_SAPI !== 'cli') {
    file_put_contents('php://stderr', "Bootstrap refused: expected CLI interpreter.\n");
    exit(78);
}
if (PHP_VERSION_ID < 80400 || PHP_OS_FAMILY !== 'Linux'
    || ! function_exists('posix_geteuid') || posix_geteuid() === 0
    || realpath('/home/caesar') !== '/home/caesar'
    || fileowner('/home/caesar') !== posix_geteuid()) {
    file_put_contents('php://stderr', "Bootstrap refused: expected caesar account and PHP 8.4+ on Linux.\n");
    exit(78);
}
umask(0077);
try {
    $result = (new BootstrapInstaller)->install('/home/caesar', '/usr/local/bin/ea-php84', $gate, $publicKey);
    echo json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n";
} catch (Throwable $error) {
    file_put_contents('php://stderr', "Bootstrap failed: ".$error->getMessage()."\n");
    exit(1);
}
PHP;
if (str_contains($payload, "\nCAESAR_CRM_BOOTSTRAP\n")) {
    throw new RuntimeException('Bootstrap delimiter collision.');
}
$shell = "/usr/local/bin/ea-php84 <<'CAESAR_CRM_BOOTSTRAP'\n".$payload."\nCAESAR_CRM_BOOTSTRAP\n";
$output = fopen($argv[2], 'x');
if ($output === false) {
    throw new RuntimeException('Output must be a new file.');
}
try {
    if (fwrite($output, $shell) !== strlen($shell)) {
        throw new RuntimeException('Incomplete bootstrap output.');
    }
} finally {
    fclose($output);
}
echo 'Generated probe-only bootstrap: '.$argv[2]."\n";
echo 'Gate SHA-256: '.hash('sha256', $gate)."\n";
echo 'Command SHA-256: '.hash('sha256', $shell)."\n";
