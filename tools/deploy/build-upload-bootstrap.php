<?php

declare(strict_types=1);

// Public reviewed source only; generated command contains no key or database secrets.
if (PHP_SAPI !== 'cli' || count($argv) !== 3 || ! preg_match('/\A[a-f0-9]{64}\z/', $argv[1])) {
    fwrite(STDERR, "Usage: build-upload-bootstrap.php EXPECTED_OLD_GATE_SHA256 NEW_OUTPUT\n");
    exit(64);
}
$read = static function (string $name): string {
    $source = file_get_contents(__DIR__.'/'.$name);
    if ($source === false || $source === '') {
        throw new RuntimeException('Required deployment source unavailable.');
    }
    $source = str_replace("\r\n", "\n", $source);

    return str_replace(["<?php\n", 'declare(strict_types=1);', "require_once __DIR__.'/BundleReceiver.php';", "require_once __DIR__.'/UploadInbox.php';"], '', $source);
};
$gate = "<?php\ndeclare(strict_types=1);\n".$read('BundleReceiver.php').$read('UploadInbox.php').$read('upload-gate.php');
$installer = "<?php\ndeclare(strict_types=1);\n".$read('GateUpgrade.php');
$installer .= '$gate = base64_decode('.var_export(chunk_split(base64_encode($gate), 76, "\n"), true).", true);\n";
$installer .= '$expectedHash = '.var_export($argv[1], true).";\n";
$installer .= <<<'PHP'
if (PHP_SAPI !== 'cli' || PHP_OS_FAMILY !== 'Linux' || PHP_VERSION_ID < 80400
    || ! function_exists('posix_geteuid') || posix_geteuid() === 0
    || realpath('/home/caesar') !== '/home/caesar' || fileowner('/home/caesar') !== posix_geteuid()) {
    file_put_contents('php://stderr', "Gate upgrade refused: expected caesar account and PHP8.4+ Linux.\n");
    exit(78);
}
umask(0077);
try {
    echo json_encode((new GateUpgrade)->upgrade('/home/caesar/.caesar-crm-deploy', $expectedHash, $gate), JSON_THROW_ON_ERROR)."\n";
} catch (RuntimeException $error) {
    file_put_contents('php://stderr', $error->getMessage()."\n");
    exit(78);
}
PHP;
if (str_contains($installer, "\nCAESAR_UPLOAD_GATE\n")) {
    throw new RuntimeException('Installer delimiter collision.');
}
$shell = "/usr/local/bin/ea-php84 <<'CAESAR_UPLOAD_GATE'\n".$installer."\nCAESAR_UPLOAD_GATE\n";
$output = fopen($argv[2], 'xb');
if ($output === false) {
    throw new RuntimeException('Output must be new.');
}
try {
    if (fwrite($output, $shell) !== strlen($shell)) {
        throw new RuntimeException('Incomplete command output.');
    }
} finally {
    fclose($output);
}
echo 'Gate SHA256: '.hash('sha256', $gate)."\n";
echo 'Command SHA256: '.hash('sha256', $shell)."\n";
