<?php

namespace App\Reservations;

use RuntimeException;

/**
 * TKT-PDF-INTAKE: the visible text rows of a ticket PDF, read in PHP with zlib and mbstring only (no external program, service
 * or AI). Objects are found by scanning the bytes, so classic and compressed (object stream) cross-references read alike, and
 * pages are followed from the catalog. Text is placed by position: each returned line is one visual row, and runs far apart on
 * a row are joined by three spaces, so callers can tell table cells from words. Fonts map through ToUnicode, a simple font's
 * encoding, or nothing (that text is dropped rather than guessed).
 *
 * Every limit is fixed: pages, objects, decompressed bytes and content operators. An encrypted, malformed or over-limit file
 * throws a RuntimeException with ENCRYPTED, MALFORMED or TOO_COMPLEX as its code; an image-only PDF returns no lines.
 */
final class TicketPdfText
{
    public const ENCRYPTED = 1;

    public const MALFORMED = 2;

    public const TOO_COMPLEX = 3;

    /** Tickets are one to three pages; later pages are only conditions. */
    public const MAX_PAGES = 4;

    private const MAX_OBJECTS = 20000;

    /** Decompressed bytes across every stream of one file, checked while inflating. */
    private const MAX_INFLATED = 16777216;

    private const MAX_OPERATIONS = 500000;

    private const MAX_RUNS = 40000;

    /** Width and character-map entries across every font of one file, so many large fonts cannot exhaust memory. */
    private const MAX_FONT_ENTRIES = 262144;

    private const MAX_DEPTH = 24;

    private const WHITESPACE = " \t\r\n\f\0";

    private const DELIMITERS = " \t\r\n\f\0()<>[]{}/%";

    private const IDENTITY = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];

    /** Glyph names of the simple-font Differences seen in practice; anything else maps through uniXXXX or is dropped. */
    private const GLYPHS = [
        'space' => ' ', 'exclam' => '!', 'quotedbl' => '"', 'numbersign' => '#', 'dollar' => '$', 'percent' => '%', 'ampersand' => '&',
        'quotesingle' => "'", 'quoteright' => "'", 'quoteleft' => "'", 'parenleft' => '(', 'parenright' => ')', 'asterisk' => '*', 'plus' => '+',
        'comma' => ',', 'hyphen' => '-', 'minus' => '-', 'period' => '.', 'slash' => '/', 'colon' => ':', 'semicolon' => ';', 'less' => '<',
        'equal' => '=', 'greater' => '>', 'question' => '?', 'at' => '@', 'bracketleft' => '[', 'backslash' => '\\', 'bracketright' => ']',
        'underscore' => '_', 'braceleft' => '{', 'bar' => '|', 'braceright' => '}', 'asciitilde' => '~', 'endash' => '-', 'emdash' => '-',
        'bullet' => '•', 'nbspace' => ' ', 'zero' => '0', 'one' => '1', 'two' => '2', 'three' => '3', 'four' => '4', 'five' => '5',
        'six' => '6', 'seven' => '7', 'eight' => '8', 'nine' => '9',
    ];

    private string $pdf = '';

    /** @var array<int, array{0: mixed, 1: ?string}> object number => [value, raw stream bytes] */
    private array $objects = [];

    /** @var array<int, ?string> */
    private array $decoded = [];

    /** @var array<string, array> */
    private array $fonts = [];

    private int $inflated = 0;

    private int $operations = 0;

    private int $fontEntries = 0;

    /** @var ?array<int, string> the WinAnsi table, built once per process */
    private static ?array $winAnsi = null;

    /** @var list<array{0: float, 1: float, 2: float, 3: float, 4: string}> x0, x1, y, size, text */
    private array $runs = [];

    /** @return list<string> */
    public function lines(string $pdf): array
    {
        [$this->pdf, $this->objects, $this->decoded, $this->fonts, $this->inflated, $this->operations, $this->fontEntries] = [$pdf, [], [], [], 0, 0, 0];
        $header = strpos(substr($pdf, 0, 1024), '%PDF-');
        if ($header === false) {
            throw new RuntimeException('Not a PDF.', self::MALFORMED);
        }
        $this->scan();
        if ($this->encrypted()) {
            throw new RuntimeException('Encrypted PDF.', self::ENCRYPTED);
        }
        $pages = $this->pages();
        if ($pages === []) {
            throw new RuntimeException('No pages.', self::MALFORMED);
        }
        $lines = [];
        foreach ($pages as [$page, $resources]) {
            $this->runs = [];
            $this->render($this->contents($page), $resources, self::IDENTITY, 0);
            array_push($lines, ...$this->rows());
        }

        return $lines;
    }

    /** Every "N G obj" in file order (later definitions win), then the objects packed in object streams. */
    private function scan(): void
    {
        preg_match_all('/(?<![0-9])([0-9]{1,7})[ \t\r\n\f\0]+[0-9]{1,5}[ \t\r\n\f\0]+obj(?![^ \t\r\n\f\0()<>\[\]{}\/%])/', $this->pdf, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);
        if (count($matches) > self::MAX_OBJECTS) {
            throw new RuntimeException('Too many objects.', self::TOO_COMPLEX);
        }
        $end = 0;
        foreach ($matches as $match) {
            if ($match[0][1] < $end) {
                continue;
            }
            $pos = $match[0][1] + strlen($match[0][0]);
            try {
                $value = $this->value($this->pdf, $pos, 0);
            } catch (RuntimeException $error) {
                if ($error->getCode() === self::TOO_COMPLEX) {
                    throw $error;
                }

                continue;
            }
            $stream = null;
            if ($this->isDict($value) && preg_match('/\G[ \t\r\n\f\0]*stream(?:\r\n|\n|\r)/', $this->pdf, $keyword, 0, $pos) === 1) {
                $start = $pos + strlen($keyword[0]);
                $length = $value['Length'] ?? null;
                if (is_int($length) && $length >= 0 && preg_match('/\G[ \t\r\n\f\0]*endstream/', $this->pdf, $close, 0, $start + $length) === 1) {
                    $stream = substr($this->pdf, $start, $length);
                    $pos = $start + $length + strlen($close[0]);
                } else {
                    // An indirect or wrong Length: the data runs to the keyword, without its end-of-line marker.
                    $stop = strpos($this->pdf, 'endstream', $start);
                    if ($stop === false) {
                        continue;
                    }
                    $stream = preg_replace('/(?:\r\n|\n|\r)\z/', '', substr($this->pdf, $start, $stop - $start));
                    $pos = $stop + 9;
                }
            }
            $this->objects[(int) $match[1][0]] = [$value, $stream];
            $end = $pos;
        }
        $direct = $this->objects;
        foreach ($direct as $number => [$dict, $stream]) {
            if ($stream === null || ($dict['Type'] ?? null) !== '/ObjStm' || ! is_int($dict['N'] ?? null) || ! is_int($dict['First'] ?? null)) {
                continue;
            }
            $data = $this->stream($number);
            if ($data === null || $dict['First'] > strlen($data) || count($this->objects) + $dict['N'] > self::MAX_OBJECTS) {
                continue;
            }
            preg_match_all('/[0-9]+/', substr($data, 0, $dict['First']), $header);
            $pairs = array_chunk(array_map('intval', $header[0]), 2);
            foreach (array_slice($pairs, 0, $dict['N']) as $pair) {
                if (count($pair) !== 2 || isset($direct[$pair[0]])) {
                    continue;
                }
                $pos = $dict['First'] + $pair[1];
                try {
                    $this->objects[$pair[0]] = [$this->value($data, $pos, 0), null];
                } catch (RuntimeException $error) {
                    if ($error->getCode() === self::TOO_COMPLEX) {
                        throw $error;
                    }
                }
            }
        }
    }

    /** An /Encrypt entry in any trailer or cross-reference stream dictionary. */
    private function encrypted(): bool
    {
        foreach ($this->objects as [$value]) {
            if ($this->isDict($value) && ($value['Type'] ?? null) === '/XRef' && isset($value['Encrypt'])) {
                return true;
            }
        }
        // A trailer dictionary is small: each candidate is parsed from a bounded window, and only the first few are tried.
        $offset = 0;
        for ($tries = 0; $tries < 32 && ($found = strpos($this->pdf, 'trailer', $offset)) !== false; $tries++) {
            $offset = $found + 7;
            $window = substr($this->pdf, $offset, 4096);
            $pos = 0;
            try {
                $trailer = $this->value($window, $pos, 0);
            } catch (RuntimeException) {
                continue;
            }
            if ($this->isDict($trailer) && isset($trailer['Encrypt'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Up to MAX_PAGES pages in document order with their (inherited) resources: from the last catalog's page tree, or every
     * page object by number when no usable tree exists.
     *
     * @return list<array{0: array, 1: array}>
     */
    private function pages(): array
    {
        $pages = [];
        $catalog = null;
        foreach ($this->objects as [$value]) {
            if ($this->isDict($value) && ($value['Type'] ?? null) === '/Catalog') {
                $catalog = $value;
            }
        }
        if ($catalog !== null) {
            $seen = [];
            $this->walk($catalog['Pages'] ?? null, [], $pages, $seen, 0);
        }
        if ($pages === []) {
            ksort($this->objects);
            foreach ($this->objects as [$value]) {
                if ($this->isDict($value) && ($value['Type'] ?? null) === '/Page' && count($pages) < self::MAX_PAGES) {
                    $pages[] = [$value, $this->dict($value['Resources'] ?? null)];
                }
            }
        }

        return $pages;
    }

    private function walk(mixed $node, array $resources, array &$pages, array &$seen, int $depth): void
    {
        if (is_string($node) && str_starts_with($node, 'R')) {
            if (isset($seen[$node])) {
                return;
            }
            $seen[$node] = true;
        }
        $node = $this->resolve($node);
        if (! $this->isDict($node) || $depth > self::MAX_DEPTH || count($pages) >= self::MAX_PAGES) {
            return;
        }
        $resources = isset($node['Resources']) ? $this->dict($node['Resources']) : $resources;
        if (isset($node['Kids'])) {
            foreach ($this->list($node['Kids']) as $kid) {
                $this->walk($kid, $resources, $pages, $seen, $depth + 1);
            }
        } elseif (($node['Type'] ?? '/Page') === '/Page') {
            $pages[] = [$node, $resources];
        }
    }

    /** The page's content streams, decoded and joined; an unreadable stream contributes nothing. */
    private function contents(array $page): string
    {
        // One stream reference, or an array (possibly itself referenced) of stream references.
        $contents = $page['Contents'] ?? null;
        $resolved = $this->resolve($contents);
        $refs = is_array($resolved) && array_is_list($resolved) && $resolved !== [] ? $resolved : [$contents];
        $parts = [];
        foreach ($refs as $ref) {
            $parts[] = is_string($ref) && str_starts_with($ref, 'R') ? ($this->stream((int) substr($ref, 1)) ?? '') : '';
        }

        return implode("\n", $parts);
    }

    /**
     * Interprets the text and graphics-state operators of one content stream (and its form XObjects, two levels deep). Only
     * text positions matter: each shown string becomes a run at its start point in page space with its advance.
     */
    private function render(string $content, array $resources, array $ctm, int $depth): void
    {
        $fonts = $this->dict($resources['Font'] ?? null);
        $xobjects = $this->dict($resources['XObject'] ?? null);
        $state = ['ctm' => $ctm, 'font' => null, 'size' => 0.0, 'tc' => 0.0, 'tw' => 0.0, 'th' => 1.0, 'leading' => 0.0];
        $saved = [];
        $tm = $tlm = self::IDENTITY;
        $operands = [];
        $pos = 0;
        while (($token = $this->token($content, $pos)) !== null) {
            if (++$this->operations > self::MAX_OPERATIONS) {
                throw new RuntimeException('Too many operations.', self::TOO_COMPLEX);
            }
            [$type, $word] = $token;
            if ($type !== 'op') {
                // Operand arrays and dictionaries (TJ, BDC) are re-read from their opening delimiter as one value.
                $pos -= match ($type) {
                    '[' => 1, '<<' => 2, default => 0,
                };
                try {
                    $operands[] = in_array($type, ['[', '<<'], true) ? $this->value($content, $pos, 0) : $this->scalar($token);
                } catch (RuntimeException $error) {
                    if ($error->getCode() === self::TOO_COMPLEX) {
                        throw $error;
                    }

                    return;
                }

                continue;
            }
            $number = fn (int $index): float => is_int($operands[$index] ?? null) || is_float($operands[$index] ?? null) ? (float) $operands[$index] : 0.0;
            switch ($word) {
                case 'q':
                    $saved[] = $state;
                    break;
                case 'Q':
                    $state = array_pop($saved) ?? $state;
                    break;
                case 'cm':
                    if (count($operands) === 6) {
                        $state['ctm'] = $this->multiply(array_map(fn (int $i): float => $number($i), range(0, 5)), $state['ctm']);
                    }
                    break;
                case 'BT':
                    $tm = $tlm = self::IDENTITY;
                    break;
                case 'Tf':
                    $state['font'] = $fonts[ltrim((string) ($operands[0] ?? ''), '/')] ?? null;
                    $state['size'] = $number(1);
                    break;
                case 'Tc':
                    $state['tc'] = $number(0);
                    break;
                case 'Tw':
                    $state['tw'] = $number(0);
                    break;
                case 'Tz':
                    $state['th'] = $number(0) / 100;
                    break;
                case 'TL':
                    $state['leading'] = $number(0);
                    break;
                case 'TD':
                    $state['leading'] = -$number(1);
                    $tm = $tlm = $this->multiply([1.0, 0.0, 0.0, 1.0, $number(0), $number(1)], $tlm);
                    break;
                case 'Td':
                    $tm = $tlm = $this->multiply([1.0, 0.0, 0.0, 1.0, $number(0), $number(1)], $tlm);
                    break;
                case 'Tm':
                    if (count($operands) === 6) {
                        $tm = $tlm = array_map(fn (int $i): float => $number($i), range(0, 5));
                    }
                    break;
                case 'T*':
                    $tm = $tlm = $this->multiply([1.0, 0.0, 0.0, 1.0, 0.0, -$state['leading']], $tlm);
                    break;
                case "'":
                case '"':
                    if ($word === '"') {
                        [$state['tw'], $state['tc']] = [$number(0), $number(1)];
                    }
                    $tm = $tlm = $this->multiply([1.0, 0.0, 0.0, 1.0, 0.0, -$state['leading']], $tlm);
                    $tm = $this->show(end($operands), $state, $tm);
                    break;
                case 'Tj':
                    $tm = $this->show($operands[0] ?? null, $state, $tm);
                    break;
                case 'TJ':
                    foreach (is_array($operands[0] ?? null) ? $operands[0] : [] as $item) {
                        $tm = is_int($item) || is_float($item)
                            ? $this->multiply([1.0, 0.0, 0.0, 1.0, -$item / 1000 * $state['size'] * $state['th'], 0.0], $tm)
                            : $this->show($item, $state, $tm);
                    }
                    break;
                case 'Do':
                    $ref = $xobjects[ltrim((string) ($operands[0] ?? ''), '/')] ?? null;
                    $form = is_string($ref) && str_starts_with($ref, 'R') ? ($this->objects[(int) substr($ref, 1)] ?? null) : null;
                    if ($depth < 2 && $form !== null && $this->isDict($form[0]) && ($form[0]['Subtype'] ?? null) === '/Form') {
                        $matrix = array_map('floatval', array_slice(array_pad($this->list($form[0]['Matrix'] ?? null), 6, 0), 0, 6));
                        $matrix = $matrix === [0.0, 0.0, 0.0, 0.0, 0.0, 0.0] ? self::IDENTITY : $matrix;
                        $this->render($this->stream((int) substr($ref, 1)) ?? '', isset($form[0]['Resources']) ? $this->dict($form[0]['Resources']) : $resources,
                            $this->multiply($matrix, $state['ctm']), $depth + 1);
                    }
                    break;
                case 'BI':
                    // Inline image data is binary: skip from ID to the EI that ends it.
                    $data = strpos($content, 'ID', $pos);
                    $close = $data === false ? false : preg_match('/[ \t\r\n\f\0]EI(?=[ \t\r\n\f\0]|\z)/', $content, $found, PREG_OFFSET_CAPTURE, $data + 3);
                    $pos = $close === 1 ? $found[0][1] + 3 : strlen($content);
                    break;
            }
            $operands = [];
        }
    }

    /** Records one shown string and returns the text matrix advanced past it. */
    private function show(mixed $string, array $state, array $tm): array
    {
        if (! is_string($string) || ! str_starts_with($string, '(') || $state['font'] === null) {
            return $tm;
        }
        $font = $this->font($state['font']);
        $bytes = substr($string, 1);
        $codes = $font['bytes'] === 2 ? array_map(fn (string $pair): int => (ord($pair[0]) << 8) | ord($pair[1] ?? "\0"), str_split($bytes, 2))
            : array_map('ord', str_split($bytes));
        $text = '';
        $advance = 0.0;
        foreach ($bytes === '' ? [] : $codes as $code) {
            $text .= $font['map'][$code] ?? '';
            $width = $font['widths'][$code] ?? $font['default'];
            $advance += ($width / 1000 * $state['size'] + $state['tc'] + ($font['bytes'] === 1 && $code === 32 ? $state['tw'] : 0.0)) * $state['th'];
        }
        $matrix = $this->multiply($tm, $state['ctm']);
        $text = preg_replace('/[\p{Cc}\p{Cf}]+/u', '', mb_scrub($text, 'UTF-8')) ?? '';
        if (trim($text) !== '') {
            if (count($this->runs) >= self::MAX_RUNS) {
                throw new RuntimeException('Too much text.', self::TOO_COMPLEX);
            }
            $size = abs($state['size']) * hypot($matrix[2], $matrix[3]);
            $this->runs[] = [$matrix[4], $advance * $matrix[0] + $matrix[4], $matrix[5], $size > 0 ? $size : 1.0, $text];
        }

        return $this->multiply([1.0, 0.0, 0.0, 1.0, $advance, 0.0], $tm);
    }

    /**
     * The page's runs as visual rows, top to bottom: runs on one baseline (within 40% of the smaller size) are ordered left to
     * right; a gap wider than 1.2 times the size becomes a three-space cell break, a smaller visible gap one space.
     *
     * @return list<string>
     */
    private function rows(): array
    {
        $runs = $this->runs;
        usort($runs, fn (array $a, array $b): int => [$b[2], $a[0]] <=> [$a[2], $b[0]]);
        $groups = [];
        foreach ($runs as $run) {
            $last = array_key_last($groups);
            if ($last !== null && abs($groups[$last][0][2] - $run[2]) <= 0.4 * min($groups[$last][0][3], $run[3])) {
                $groups[$last][] = $run;
            } else {
                $groups[] = [$run];
            }
        }
        $lines = [];
        foreach ($groups as $group) {
            usort($group, fn (array $a, array $b): int => $a[0] <=> $b[0]);
            $line = '';
            $end = null;
            foreach ($group as [$x0, $x1, , $size, $text]) {
                if ($end !== null) {
                    $gap = $x0 - $end;
                    $line .= $gap > 1.2 * $size ? '   ' : ($gap > 0.15 * $size ? ' ' : '');
                }
                $line .= $text;
                $end = $end === null ? max($x0, $x1) : max($end, $x0, $x1);
            }
            $lines[] = rtrim($line);
        }

        return $lines;
    }

    /**
     * How a font's codes become text and advance: ToUnicode first; a simple font's WinAnsi-like encoding and Differences;
     * a composite font without ToUnicode yields no text. Widths come from Widths or W, with the declared default.
     *
     * @return array{bytes: int, map: array<int, string>, widths: array<int, float>, default: float}
     */
    private function font(mixed $ref): array
    {
        $key = is_string($ref) ? $ref : md5(serialize($ref));
        if (isset($this->fonts[$key])) {
            return $this->fonts[$key];
        }
        $font = $this->dict($ref);
        $composite = ($font['Subtype'] ?? null) === '/Type0';
        $info = ['bytes' => $composite ? 2 : 1, 'map' => [], 'widths' => [], 'default' => $composite ? 1000.0 : 500.0];
        if ($composite) {
            $descendant = $this->dict($this->list($font['DescendantFonts'] ?? null)[0] ?? null);
            $info['default'] = (float) ($this->resolve($descendant['DW'] ?? null) ?? 1000);
            $info['widths'] = $this->cidWidths($this->list($descendant['W'] ?? null));
        } else {
            $first = $this->resolve($font['FirstChar'] ?? null);
            foreach (is_int($first) ? $this->list($font['Widths'] ?? null) : [] as $index => $width) {
                $width = $this->resolve($width);
                if (is_int($width) || is_float($width)) {
                    $info['widths'][$first + $index] = (float) $width;
                }
            }
            $missing = $this->resolve($this->dict($font['FontDescriptor'] ?? null)['MissingWidth'] ?? null);
            $info['default'] = is_int($missing) || is_float($missing) ? (float) $missing : 500.0;
            $info['map'] = $this->simpleEncoding($this->resolve($font['Encoding'] ?? null));
        }
        $toUnicode = $font['ToUnicode'] ?? null;
        if (is_string($toUnicode) && str_starts_with($toUnicode, 'R')) {
            [$map, $bytes] = $this->cmap($this->stream((int) substr($toUnicode, 1)) ?? '');
            $info['map'] = $map + $info['map'];
            $info['bytes'] = $bytes ?? $info['bytes'];
        }

        return $this->fonts[$key] = $info;
    }

    /** @return array<int, float> */
    private function cidWidths(array $entries): array
    {
        $widths = [];
        for ($i = 0; $i + 1 < count($entries); $i++) {
            $first = $this->resolve($entries[$i]);
            $next = $this->resolve($entries[$i + 1]);
            if (! is_int($first)) {
                continue;
            }
            if (is_array($next)) {
                $this->spend(count($next));
                foreach ($next as $offset => $width) {
                    $widths[$first + $offset] = (float) $this->resolve($width);
                }
                $i++;
            } elseif (is_int($next) && isset($entries[$i + 2])) {
                $this->spend($next - $first + 1);
                for ($code = $first; $code <= $next; $code++) {
                    $widths[$code] = (float) $this->resolve($entries[$i + 2]);
                }
                $i += 2;
            }
        }

        return $widths;
    }

    /** Counts font table entries against the per-file budget. */
    private function spend(int $entries): void
    {
        $this->fontEntries += max(0, $entries);
        if ($this->fontEntries > self::MAX_FONT_ENTRIES) {
            throw new RuntimeException('Font tables too large.', self::TOO_COMPLEX);
        }
    }

    /** @return array<int, string> */
    private function simpleEncoding(mixed $encoding): array
    {
        if (self::$winAnsi === null) {
            self::$winAnsi = [];
            for ($code = 32; $code < 256; $code++) {
                self::$winAnsi[$code] = mb_convert_encoding(chr($code), 'UTF-8', 'Windows-1252');
            }
        }
        $map = self::$winAnsi;
        if ($this->isDict($encoding)) {
            $code = null;
            foreach ($this->list($encoding['Differences'] ?? null) as $entry) {
                if (is_int($entry)) {
                    $code = $entry;
                } elseif (is_string($entry) && str_starts_with($entry, '/') && $code !== null && $code < 256) {
                    $map[$code++] = $this->glyph(substr($entry, 1));
                }
            }
        }

        return $map;
    }

    private function glyph(string $name): string
    {
        $base = explode('.', $name)[0];
        if (preg_match('/\A(?:uni([0-9A-F]{4})|u([0-9A-F]{4,6}))\z/', $base, $match) === 1) {
            $point = hexdec($match[1] !== '' ? $match[1] : $match[2]);

            return $point <= 0x10FFFF ? mb_chr($point, 'UTF-8') : '';
        }

        return self::GLYPHS[$base] ?? (preg_match('/\A[A-Za-z]\z/', $base) === 1 ? $base : '');
    }

    /**
     * A ToUnicode CMap: bfchar and bfrange entries (within the font entry budget) and the code byte length from its codespace
     * ranges.
     *
     * @return array{0: array<int, string>, 1: ?int}
     */
    private function cmap(string $data): array
    {
        $map = [];
        $bytes = null;
        if (preg_match_all('/begincodespacerange(.*?)endcodespacerange/s', $data, $spaces) > 0) {
            preg_match_all('/<([0-9A-Fa-f]+)>/', implode(' ', $spaces[1]), $codes);
            $lengths = array_map(fn (string $hex): int => intdiv(strlen($hex) + 1, 2), $codes[1]);
            $bytes = $lengths === [] ? null : min(2, max($lengths));
        }
        $unicode = fn (string $hex): string => mb_convert_encoding(hex2bin(strlen($hex) % 2 === 1 ? $hex.'0' : $hex) ?: '', 'UTF-8', 'UTF-16BE');
        preg_match_all('/beginbfchar(.*?)endbfchar/s', $data, $blocks);
        foreach ($blocks[1] as $block) {
            preg_match_all('/<([0-9A-Fa-f]{1,8})>\s*<([0-9A-Fa-f]*)>/', $block, $pairs, PREG_SET_ORDER);
            $this->spend(count($pairs));
            foreach ($pairs as [, $source, $target]) {
                $map[hexdec($source)] = $unicode($target);
            }
        }
        preg_match_all('/beginbfrange(.*?)endbfrange/s', $data, $blocks);
        foreach ($blocks[1] as $block) {
            preg_match_all('/<([0-9A-Fa-f]{1,8})>\s*<([0-9A-Fa-f]{1,8})>\s*(<[0-9A-Fa-f]*>|\[[^\]]*\])/', $block, $ranges, PREG_SET_ORDER);
            foreach ($ranges as [, $low, $high, $target]) {
                [$low, $high] = [hexdec($low), hexdec($high)];
                if (! is_int($low) || ! is_int($high) || $high < $low) {
                    continue;
                }
                $this->spend($high - $low + 1);
                if ($target[0] === '[') {
                    preg_match_all('/<([0-9A-Fa-f]*)>/', $target, $targets);
                    foreach ($targets[1] as $offset => $hex) {
                        $map[$low + $offset] = $unicode($hex);
                    }

                    continue;
                }
                // The last UTF-16 unit of the destination counts up with the source code.
                $hex = trim($target, '<>');
                $prefix = substr($hex, 0, -4);
                $last = hexdec(substr($hex, -4));
                for ($code = $low; $code <= $high; $code++) {
                    $map[$code] = $unicode($prefix.str_pad(dechex(($last + $code - $low) & 0xFFFF), 4, '0', STR_PAD_LEFT));
                }
            }
        }

        return [$map, $bytes];
    }

    /** One object's stream, decoded through its filters once; null when absent or not decodable here. */
    private function stream(int $number): ?string
    {
        if (array_key_exists($number, $this->decoded)) {
            return $this->decoded[$number];
        }
        [$dict, $data] = $this->objects[$number] ?? [null, null];
        if ($data === null || ! $this->isDict($dict)) {
            return $this->decoded[$number] = null;
        }
        $filters = $this->resolve($dict['Filter'] ?? null);
        $filters = is_array($filters) ? $filters : ($filters === null ? [] : [$filters]);
        $parameters = $this->resolve($dict['DecodeParms'] ?? null);
        foreach ($filters as $index => $filter) {
            $parameter = $this->dict(is_array($parameters) && array_is_list($parameters) ? ($parameters[$index] ?? null) : $parameters);
            if ($data === null || (int) ($parameter['Predictor'] ?? 1) > 1) {
                // Predictors only appear on image and cross-reference data, which carry no page text.
                return $this->decoded[$number] = null;
            }
            $data = match ($filter) {
                '/FlateDecode', '/Fl' => $this->inflate($data),
                '/ASCIIHexDecode', '/AHx' => hex2bin(($hex = preg_replace('/[^0-9A-Fa-f]/', '', explode('>', $data)[0])).(strlen($hex) % 2 === 1 ? '0' : '')) ?: null,
                default => null,
            };
        }

        return $this->decoded[$number] = $data;
    }

    /** zlib in 4 KiB steps, so a small stream that expands without bound stops at MAX_INFLATED; a damaged tail keeps what decoded. */
    private function inflate(string $data): ?string
    {
        $context = inflate_init(ZLIB_ENCODING_DEFLATE);
        $output = '';
        for ($offset = 0; $offset < strlen($data); $offset += 4096) {
            $part = @inflate_add($context, substr($data, $offset, 4096), ZLIB_SYNC_FLUSH);
            if ($part === false) {
                break;
            }
            $output .= $part;
            if ($this->inflated + strlen($output) > self::MAX_INFLATED) {
                throw new RuntimeException('Decompressed data too large.', self::TOO_COMPLEX);
            }
        }
        $this->inflated += strlen($output);

        return $output === '' ? null : $output;
    }

    /**
     * One PDF value at $pos: int/float, bool, null, a name as "/Name", a string as "(" + bytes, a reference as "R" + number,
     * an array as a list and a dictionary as an array keyed by name without the slash.
     */
    private function value(string $data, int &$pos, int $depth): mixed
    {
        if ($depth > self::MAX_DEPTH) {
            throw new RuntimeException('Nesting too deep.', self::TOO_COMPLEX);
        }
        $token = $this->token($data, $pos);
        if ($token === null) {
            throw new RuntimeException('Unexpected end.', self::MALFORMED);
        }
        switch ($token[0]) {
            case '[':
                $list = [];
                while (true) {
                    $before = $pos;
                    $next = $this->token($data, $pos);
                    if ($next === null) {
                        throw new RuntimeException('Unclosed array.', self::MALFORMED);
                    }
                    if ($next[0] === ']') {
                        return $list;
                    }
                    $pos = $before;
                    $list[] = $this->value($data, $pos, $depth + 1);
                }
            case '<<':
                $dict = [];
                while (true) {
                    $key = $this->token($data, $pos);
                    if ($key === null || ! in_array($key[0], ['name', '>>'], true)) {
                        throw new RuntimeException('Bad dictionary.', self::MALFORMED);
                    }
                    if ($key[0] === '>>') {
                        return $dict;
                    }
                    $dict[$key[1]] = $this->value($data, $pos, $depth + 1);
                }
            case 'num':
                if (is_int($token[1])) {
                    // "N G R" is a reference; anything else leaves the position after the number.
                    $after = $pos;
                    $generation = $this->token($data, $pos);
                    $keyword = $generation !== null && $generation[0] === 'num' && is_int($generation[1]) ? $this->token($data, $pos) : null;
                    if ($keyword === ['op', 'R']) {
                        return 'R'.$token[1];
                    }
                    $pos = $after;
                }

                return $token[1];
            default:
                return $this->scalar($token);
        }
    }

    private function scalar(array $token): mixed
    {
        return match (true) {
            $token[0] === 'num' => $token[1],
            $token[0] === 'str' => '('.$token[1],
            $token[0] === 'name' => '/'.$token[1],
            $token === ['op', 'true'] => true,
            $token === ['op', 'false'] => false,
            $token === ['op', 'null'] => null,
            default => throw new RuntimeException('Unexpected token.', self::MALFORMED),
        };
    }

    /**
     * The next token after whitespace and comments: [type, value] with types num, str, name, op, [, ], <<, >>, {, }.
     *
     * @return ?array{0: string, 1: mixed}
     */
    private function token(string $data, int &$pos): ?array
    {
        $length = strlen($data);
        while ($pos < $length) {
            $pos += strspn($data, self::WHITESPACE, $pos);
            if ($pos < $length && $data[$pos] === '%') {
                $pos += strcspn($data, "\r\n", $pos);

                continue;
            }
            break;
        }
        if ($pos >= $length) {
            return null;
        }
        $char = $data[$pos];
        if ($char === '(') {
            return ['str', $this->literal($data, $pos)];
        }
        if ($char === '<' || $char === '>') {
            if (($data[$pos + 1] ?? '') === $char) {
                $pos += 2;

                return [$char.$char, null];
            }
            if ($char === '>') {
                $pos++;

                return ['op', '>'];
            }
            $close = strpos($data, '>', $pos);
            $hex = preg_replace('/[^0-9A-Fa-f]/', '', substr($data, $pos + 1, ($close === false ? $length : $close) - $pos - 1));
            $pos = $close === false ? $length : $close + 1;

            return ['str', (string) hex2bin(strlen($hex) % 2 === 1 ? $hex.'0' : $hex)];
        }
        if (in_array($char, ['[', ']', '{', '}'], true)) {
            $pos++;

            return [$char, null];
        }
        if ($char === '/') {
            $span = strcspn($data, self::DELIMITERS, $pos + 1);
            $name = preg_replace_callback('/#([0-9A-Fa-f]{2})/', fn (array $m): string => chr(hexdec($m[1])), substr($data, $pos + 1, $span));
            $pos += $span + 1;

            return ['name', $name];
        }
        $span = max(1, strcspn($data, self::DELIMITERS, $pos));
        $word = substr($data, $pos, $span);
        $pos += $span;
        if (preg_match('/\A[+-]?(?:[0-9]+\.?[0-9]*|\.[0-9]+)\z/', $word) === 1) {
            return ['num', str_contains($word, '.') ? (float) $word : (int) $word];
        }

        return ['op', $word];
    }

    /** A literal string with balanced parentheses and its escapes, as raw bytes. */
    private function literal(string $data, int &$pos): string
    {
        $length = strlen($data);
        $pos++;
        $depth = 1;
        $bytes = '';
        while ($pos < $length) {
            $span = strcspn($data, '()\\', $pos);
            $bytes .= substr($data, $pos, $span);
            $pos += $span;
            if ($pos >= $length) {
                break;
            }
            $char = $data[$pos++];
            if ($char === '(') {
                $depth++;
                $bytes .= '(';
            } elseif ($char === ')') {
                if (--$depth === 0) {
                    return $bytes;
                }
                $bytes .= ')';
            } else {
                $next = $data[$pos] ?? '';
                if (preg_match('/\G[0-7]{1,3}/', $data, $octal, 0, $pos) === 1) {
                    $bytes .= chr(octdec($octal[0]) & 0xFF);
                    $pos += strlen($octal[0]);
                } elseif ($next === "\r" || $next === "\n") {
                    $pos += $next === "\r" && ($data[$pos + 1] ?? '') === "\n" ? 2 : 1;
                } else {
                    $bytes .= ['n' => "\n", 'r' => "\r", 't' => "\t", 'b' => "\x08", 'f' => "\f"][$next] ?? $next;
                    $pos++;
                }
            }
        }

        return $bytes;
    }

    private function multiply(array $m, array $n): array
    {
        return [
            $m[0] * $n[0] + $m[1] * $n[2], $m[0] * $n[1] + $m[1] * $n[3],
            $m[2] * $n[0] + $m[3] * $n[2], $m[2] * $n[1] + $m[3] * $n[3],
            $m[4] * $n[0] + $m[5] * $n[2] + $n[4], $m[4] * $n[1] + $m[5] * $n[3] + $n[5],
        ];
    }

    /** Follows references (a few hops at most) to the value. */
    private function resolve(mixed $value): mixed
    {
        for ($hop = 0; $hop < 8 && is_string($value) && str_starts_with($value, 'R'); $hop++) {
            $value = $this->objects[(int) substr($value, 1)][0] ?? null;
        }

        return $value;
    }

    private function dict(mixed $value): array
    {
        $value = $this->resolve($value);

        return $this->isDict($value) ? $value : [];
    }

    private function list(mixed $value): array
    {
        $value = $this->resolve($value);

        return is_array($value) && array_is_list($value) ? $value : [];
    }

    private function isDict(mixed $value): bool
    {
        return is_array($value) && ($value === [] || ! array_is_list($value));
    }
}
