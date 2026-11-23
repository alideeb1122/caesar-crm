<?php

namespace App\Visa;

/**
 * VISA-PASSPORT-READER: the self-hosted browser files of the on-device passport number reader, served from public/ only.
 * PDF.js comes from pdfjs-dist's legacy build; the English OCR model is tesseract.js-data-eng 1.0.0 (4.0.0_best_int).
 * If any reader asset is missing, leave the manual entry form usable.
 */
final class PassportReaderAssets
{
    private const PDFJS = 'ui/passport-reader/pdfjs-6.5.438/';

    private const TESSERACT = 'ui/passport-reader/tesseract-7.0.0/';

    /** Script data key => public file; a directory entry is checked through the files the libraries fetch from it. */
    public const FILES = [
        'pdf' => self::PDFJS.'pdf.min.js',
        'pdfWorker' => self::PDFJS.'pdf.worker.min.js',
        'pdfWasm' => self::PDFJS.'wasm/',
        'ocr' => self::TESSERACT.'tesseract.min.js',
        'ocrWorker' => self::TESSERACT.'worker.min.js',
        'ocrCore' => self::TESSERACT.'tesseract-core-simd-lstm.wasm.js',
        'ocrLang' => self::TESSERACT,
    ];

    private const DIRECTORY_FILES = [
        'pdfWasm' => ['openjpeg.wasm', 'jbig2.wasm'],
        'ocrLang' => ['eng.traineddata.gz'],
    ];

    /** @return array<string, string>|null absolute same-site URLs for the reader script, or null when it must stay off */
    public static function urls(): ?array
    {
        if (! is_file(public_path('js/visa-passport-reader.js'))) {
            return null;
        }

        $urls = [];
        foreach (self::FILES as $key => $path) {
            foreach (self::DIRECTORY_FILES[$key] ?? [''] as $file) {
                if (! is_file(public_path($path.$file))) {
                    return null;
                }
            }
            // asset() trims slashes; PDF.js appends file names to its wasm directory, Tesseract.js joins its own.
            $urls[$key] = asset($path).($key === 'pdfWasm' ? '/' : '');
        }

        return $urls;
    }
}
