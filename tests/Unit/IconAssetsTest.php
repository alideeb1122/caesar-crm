<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * S19: every Tabler icon a view names is drawn by a bundled stylesheet (the purchased Vuexy extract or the project's own
 * workspace sheet), so no button shows an empty square. Literal class names, vuexy-submit icon="" values and the icon
 * maps of the report exports are covered; a name built at runtime from other values must use names listed here too.
 */
class IconAssetsTest extends TestCase
{
    /** @return array<string, true> */
    private static function defined(): array
    {
        $root = dirname(__DIR__, 2);
        $css = file_get_contents($root.'/public/ui/vuexy/icons.css').file_get_contents($root.'/public/css/vuexy-workspace.css');
        preg_match_all('/\.tabler-([a-z0-9-]+)\s*\{/', $css, $matches);

        return array_fill_keys($matches[1], true);
    }

    public function test_every_icon_named_by_a_view_is_bundled_locally(): void
    {
        $defined = self::defined();
        $missing = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2).'/resources/views', \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $text = file_get_contents($file->getPathname());
            preg_match_all('/tabler-([a-z0-9]+(?:-[a-z0-9]+)*)(?![a-z0-9{-])|<x-vuexy-submit[^>]*\sicon="([a-z0-9-]+)"|\'(?:pdf|xlsx)\' => \'([a-z0-9-]+)\'/', $text, $matches, PREG_SET_ORDER);
            foreach ($matches as $match) {
                $name = $match[3] ?? '' ?: ($match[2] ?? '' ?: $match[1]);
                if (! isset($defined[$name])) {
                    $missing[$name][] = basename($file->getPathname());
                }
            }
        }
        $this->assertSame([], $missing, 'Icons without a bundled glyph render as empty squares.');
    }

    public function test_the_correction_and_export_buttons_use_bundled_icons_without_a_network_fetch(): void
    {
        $defined = self::defined();
        foreach (['edit', 'alert-circle', 'device-floppy', 'table', 'chart-bar'] as $name) {
            $this->assertArrayHasKey($name, $defined);
        }
        $local = file_get_contents(dirname(__DIR__, 2).'/public/css/vuexy-workspace.css');
        $this->assertDoesNotMatchRegularExpression('~url\(["\']?(?:https?:)?//~i', $local);
    }
}
