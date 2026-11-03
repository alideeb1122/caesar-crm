<?php

namespace App\Attendance\Exports;

use Mpdf\AssetFetcher;
use Mpdf\Exception\AssetFetchingException;
use Mpdf\File\LocalContentLoaderInterface;
use Mpdf\Http\ClientInterface;
use Psr\Http\Message\RequestInterface;

/**
 * mPDF's asset, local file and HTTP services for an export, injected per document: every fetch is refused, so no image,
 * stylesheet or URL reaches the network or the file system. mPDF 8.3.1 types its CSS parser, CSS loader and image processor
 * against the concrete AssetFetcher, so this extends it; the parent constructor (an Mpdf, a loader, a client) is deliberately
 * not called because every entry point that would use them is overridden to throw the AssetFetchingException the parent
 * contract already allows. The only image is the trusted logo, passed as bytes through mPDF's imageVars, and the fonts are
 * read from constant paths by mPDF's font loader, not through these services.
 */
final class DeniedPdfAssets extends AssetFetcher implements ClientInterface, LocalContentLoaderInterface
{
    /** @var list<string> every refused source, for the caller to check */
    public array $refused = [];

    public function __construct() {}

    public function fetchDataFromPath($path, $originalSrc = null)
    {
        $this->deny((string) ($originalSrc ?? $path));
    }

    public function fetchLocalContent($path, $originalSrc)
    {
        $this->deny((string) ($originalSrc ?? $path));
    }

    public function fetchRemoteContent($path)
    {
        $this->deny((string) $path);
    }

    public function sendRequest(RequestInterface $request)
    {
        $this->deny((string) $request->getUri());
    }

    public function load($path)
    {
        $this->deny((string) $path);
    }

    private function deny(string $source): never
    {
        $this->refused[] = $source;

        throw new AssetFetchingException('Attendance exports fetch no external or local assets.');
    }
}
