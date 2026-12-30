<?php

namespace App\Finance;

/**
 * FIN-V5-29: the spreadsheet editor bundle built by tools/finance-lab/app/build-crm.cjs into public/build/finance-workspace
 * (never committed; the release build produces it). The build writes manifest.json with each file's SHA-256, read here for
 * cache busting instead of hashing a large bundle on every request. Missing or inconsistent output means "not built": the
 * page says so and loads nothing.
 */
final class FinanceWorkspaceAssets
{
    public const DIRECTORY = 'build/finance-workspace';

    private const FILES = ['script' => 'workspace.js', 'style' => 'workspace.css'];

    /** @return array{script: string, style: string}|null versioned URLs of the built bundle, or null when it is not built */
    public static function urls(): ?array
    {
        $manifest = public_path(self::DIRECTORY.'/manifest.json');
        $data = is_file($manifest) ? json_decode((string) file_get_contents($manifest), true) : null;
        $urls = [];
        foreach (self::FILES as $kind => $name) {
            $hash = is_array($data) ? ($data['files'][$name]['sha256'] ?? null) : null;
            if (! is_string($hash) || preg_match('/\A[0-9a-f]{64}\z/', $hash) !== 1 || ! is_file(public_path(self::DIRECTORY.'/'.$name))) {
                return null;
            }
            $urls[$kind] = asset(self::DIRECTORY.'/'.$name).'?v='.substr($hash, 0, 12);
        }

        return $urls;
    }
}
