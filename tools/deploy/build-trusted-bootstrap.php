<?php

declare(strict_types=1);

require_once __DIR__.'/TrustedActivation.php';

// Generated public source only: no downloaded code, server credentials or key values.
$park = PHP_SAPI === 'cli' && count($argv) === 3 && $argv[1] === 'park-old';
$install = PHP_SAPI === 'cli' && count($argv) === 5 && $argv[1] === 'install';
$upgrade = PHP_SAPI === 'cli' && count($argv) === 5 && $argv[1] === 'upgrade';
if (! $park && ! $install && ! $upgrade) {
    fwrite(STDERR, "Usage: build-trusted-bootstrap.php park-old NEW_OUTPUT\n       build-trusted-bootstrap.php install|upgrade MANIFEST EXPECTED_COMMIT NEW_OUTPUT\n");
    exit(64);
}
$manifest = null;
if ($install || $upgrade) {
    $manifest = file_get_contents($argv[2]);
    if (! is_string($manifest) || strlen($manifest) > 16384) {
        throw new RuntimeException('Release manifest unavailable.');
    }
    TrustedActivation::manifest($manifest, $argv[3]);
}
$source = "<?php\ndeclare(strict_types=1);\n";
foreach (['ReleaseBundle.php', 'ReceivedBundlePreflight.php', 'ConsumedInbox.php', 'TrustedActivation.php'] as $name) {
    $part = file_get_contents(__DIR__.'/'.$name);
    if (! is_string($part) || ! str_starts_with($part, '<?php')) {
        throw new RuntimeException('Reviewed deployment source unavailable.');
    }
    $part = str_replace("\r\n", "\n", $part);
    $part = substr($part, strlen("<?php\n"));
    $part = str_replace([
        'declare(strict_types=1);',
        "require_once __DIR__.'/ReleaseBundle.php';",
        "require_once __DIR__.'/ReceivedBundlePreflight.php';",
        "require_once __DIR__.'/ConsumedInbox.php';",
    ], '', $part);
    $source .= $part."\n";
}
$source .= <<<'PHP'

try {
    TrustedActivation::assertTrustedRuntime();
    umask(0077);
    $tool = new TrustedActivation;
PHP;
$method = $upgrade ? 'upgrade' : 'install';
$source .= $park
    ? "\n    \$result = \$tool->park(TrustedActivation::OLD_SHA);\n"
    : "\n    \$manifest = base64_decode(".var_export(base64_encode($manifest), true).", true);\n    \$result = \$tool->".$method.'($manifest, '.var_export($argv[3], true).");\n";
$source .= <<<'PHP'
    echo json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n";
} catch (Throwable $error) {
    file_put_contents('php://stderr', "Trusted install stopped: ".$error->getMessage()."\n");
    exit(78);
}
PHP;
$delimiter = 'CAESAR_TRUSTED_INSTALL';
if (str_contains($source, "\n".$delimiter."\n")) {
    throw new RuntimeException('Installer delimiter collision.');
}
$command = "/usr/local/bin/ea-php84 <<'".$delimiter."'\n".$source."\n".$delimiter."\n";
$path = $park ? $argv[2] : $argv[4];
$output = @fopen($path, 'xb');
if ($output === false) {
    throw new RuntimeException('Command output must be a new file.');
}
try {
    if (! chmod($path, 0600) || fwrite($output, $command) !== strlen($command) || ! fflush($output) || ! fsync($output)) {
        throw new RuntimeException('Command output incomplete; never paste it.');
    }
} finally {
    fclose($output);
}
echo json_encode([
    'mode' => $park ? 'park-old' : $method, 'command_sha256' => hash('sha256', $command),
    'tool_sha256' => hash('sha256', $source),
    'manifest_sha256' => $manifest === null ? null : hash('sha256', $manifest),
], JSON_THROW_ON_ERROR)."\n";
