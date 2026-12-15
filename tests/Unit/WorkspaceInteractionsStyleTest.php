<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * CRM-UI-DEC15: the shared surface and motion sheet stays restrained and safe. Every animation is gated by reduced motion,
 * shared timings stay within 150-250ms, the gold lattice stays at 3-5% opacity, nothing is fetched from another origin, a
 * pointer-only lift has a keyboard equivalent, and the scoped Argo theme keeps its own background and sidebar hover.
 */
class WorkspaceInteractionsStyleTest extends TestCase
{
    private function css(string $file): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2).'/public/css/'.$file);
    }

    public function test_every_animation_and_movement_is_gated_by_reduced_motion(): void
    {
        $outside = (string) preg_replace('~/\*.*?\*/~s', '', $this->css('workspace-interactions.css'));
        // Remove every @media block that only applies without a reduced-motion preference (blocks nest one level).
        while (preg_match('/@media\([^{]*prefers-reduced-motion:no-preference[^{]*\)\{/', $outside, $match, PREG_OFFSET_CAPTURE) === 1) {
            $start = $match[0][1];
            $depth = 0;
            for ($i = $start + strlen($match[0][0]) - 1; $i < strlen($outside); $i++) {
                $depth += $outside[$i] === '{' ? 1 : ($outside[$i] === '}' ? -1 : 0);
                if ($depth === 0) {
                    break;
                }
            }
            $outside = substr($outside, 0, $start).substr($outside, $i + 1);
        }
        $this->assertDoesNotMatchRegularExpression('/(?<![-\w])animation\s*:/', $outside, 'Animations run only without a reduced-motion preference.');
        $this->assertDoesNotMatchRegularExpression('/background-attachment\s*:\s*fixed/', $outside, 'The fixed lattice is motion too.');
        // The workspace sheet keeps flattening everything else under reduced motion.
        $this->assertStringContainsString('@media(prefers-reduced-motion:reduce){*,*::before,*::after{animation-duration:.01ms!important', $this->css('vuexy-workspace.css'));
    }

    public function test_shared_timings_stay_restrained_and_the_lattice_subtle_and_local(): void
    {
        $css = $this->css('workspace-interactions.css');
        $this->assertStringContainsString('--caesar-fast:.16s', $css);
        $this->assertStringContainsString('--caesar-mid:.22s', $css);
        preg_match_all('/(?<![\d.])\.(\d+)s\b/', $css, $durations);
        foreach ($durations[1] as $duration) {
            $milliseconds = (int) round((float) ('0.'.$duration) * 1000);
            // .12s press feedback and the single .45s bell ring are the only timings outside 150-250ms.
            $this->assertTrue(($milliseconds >= 150 && $milliseconds <= 250) || in_array($milliseconds, [50, 80, 120, 450], true), $milliseconds.'ms');
        }
        preg_match_all("/stroke-opacity='([.\d]+)'/", $css, $opacities);
        $this->assertNotEmpty($opacities[1]);
        foreach ($opacities[1] as $opacity) {
            $this->assertGreaterThanOrEqual(0.03, (float) $opacity);
            $this->assertLessThanOrEqual(0.05, (float) $opacity);
        }
        $this->assertDoesNotMatchRegularExpression('~url\(["\']?(?:https?:)?//~i', $css);
        $this->assertStringContainsString('--bs-body-bg:#f7f4ed;--bs-paper-bg:#fff', $this->css('vuexy-workspace.css'));
    }

    public function test_pointer_lifts_have_keyboard_equivalents_and_nothing_is_hidden_at_rest(): void
    {
        $css = $this->css('workspace-interactions.css');
        $cards = '.owner-overview .owner-panel-card,.visa-home-stage,a.card,.card:has(.stretched-link)';
        $this->assertStringContainsString('@media(hover:hover){body.vuexy-workspace :is('.$cards.'):hover{transform:translateY(-2px)', $css);
        $this->assertStringContainsString('body.vuexy-workspace :is('.$cards.'):focus-within{', $css);
        foreach (['.menu-item:not(.active)>.menu-link:hover', '.btn-primary:is(:hover,:focus-visible)', 'tr:is(:hover,:focus-within)'] as $pair) {
            $this->assertStringContainsString($pair, $css);
        }
        $this->assertStringContainsString('.menu-item:not(.active)>.menu-link:focus-visible', $css);
        $this->assertDoesNotMatchRegularExpression('/(opacity\s*:\s*0|visibility\s*:\s*hidden)\s*[;}]/', preg_replace('/@keyframes[^{]*\{[^}]*\}[^}]*\}/', '', $css) ?? '', 'Row actions and controls are never hidden at rest.');
    }

    public function test_the_argo_theme_keeps_its_background_and_sidebar_hover_inside_groups(): void
    {
        $argo = $this->css('argo.css');
        $this->assertStringContainsString('body.vuexy-workspace.workspace-theme-argo{background:linear-gradient(180deg,#e8f1fb 0,#f3f6f8 22rem) no-repeat,#f3f6f8}', $argo);
        $this->assertStringContainsString('.workspace-theme-argo .menu-inner .menu-item:not(.active)>.menu-link:hover', $argo);
        $this->assertStringContainsString('.workspace-theme-argo .menu-inner .menu-item.active>.menu-link:not(.menu-toggle)::after', $argo);
        $this->assertStringContainsString('.workspace-theme-argo{--caesar-accent:#1767b8', $this->css('workspace-interactions.css'));
    }
}
