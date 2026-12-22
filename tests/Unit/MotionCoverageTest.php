<?php

namespace Tests\Unit;

use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

/**
 * CRM-V5-22 without a database: the primary lists, refusals and outages use the shared V5 scene component, every scene key
 * exists in motion-scenes.js, and a marked form always reaches the shared busy handler. A form that answers with a file is
 * never marked, because its page stays open and would stay busy.
 */
class MotionCoverageTest extends TestCase
{
    /** @return array<string, string> view path => source */
    private function views(): array
    {
        $views = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views'), \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (str_ends_with($file->getFilename(), '.blade.php')) {
                $views[str_replace('\\', '/', substr($file->getPathname(), strlen(resource_path('views')) + 1))] = file_get_contents($file->getPathname());
            }
        }

        return $views;
    }

    public function test_scenes_are_decorative_known_and_present_on_refusals_and_primary_lists(): void
    {
        $this->assertSame('<div class="motion-scene motion-empty-scene" data-motion-scene="empty" aria-hidden="true"></div>', trim(Blade::render('<x-motion-scene />')));
        $this->assertStringContainsString('class="motion-scene" data-motion-scene="403"', Blade::render('<x-motion-scene name="403" />'));
        $script = file_get_contents(public_path('js/motion-scenes.js'));
        $used = 0;
        foreach ($this->views() as $path => $source) {
            if (preg_match('/(?:\A|\/)forbidden\.blade\.php\z/', $path) === 1) {
                $this->assertStringContainsString('<x-motion-scene name="403" />', $source, $path);
            }
            preg_match_all('/<x-motion-scene name="([^"]+)"/', $source, $names);
            foreach ($names[1] as $name) {
                $this->assertMatchesRegularExpression('/\b'.$name.': \[/', $script, $path);
            }
            $used += substr_count($source, '<x-motion-scene');
            // A page without the shared shell must bring the sheet and the script itself.
            if (str_contains($source, '<x-motion-scene') && str_contains($source, '<html')) {
                $this->assertStringContainsString('css/motion-scenes.css', $source, $path);
                $this->assertStringContainsString('js/motion-scenes.js', $source, $path);
            }
        }
        $this->assertGreaterThan(30, $used);
    }

    public function test_file_answers_are_never_marked_busy(): void
    {
        $views = $this->views();
        $this->assertStringContainsString("exports.workbook'", $views['attendance/exports/index.blade.php']);
        $this->assertStringNotContainsString('data-busy-form', $views['attendance/exports/index.blade.php']);
    }
}
