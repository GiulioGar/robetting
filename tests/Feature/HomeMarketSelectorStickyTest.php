<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Home: the statistical market / threshold selector is sticky (CSS), keeps plain GET links and ships the scroll-preserving script. */
class HomeMarketSelectorStickyTest extends TestCase
{
    use RefreshDatabase;

    public function test_selector_is_sticky_under_the_header_and_links_stay_plain_get(): void
    {
        $html = $this->get(route('home', ['date' => '2026-11-29']))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/\.rb-mk \{ position: sticky; top: calc\(var\(--rbp-header-h, 76px\) \+ \.5rem\); z-index: 20;/', $html);
        $this->assertStringContainsString('data-testid="home-market-selector"', $html);
        $this->assertStringContainsString('data-market-option="goal"', $html);
        $this->assertMatchesRegularExpression('/<a class="rb-mk__chip[^"]*" href="[^"]*date=2026-11-29[^"]*" data-line-option=/', $html);
        $this->assertStringContainsString('js/robetting-market-sticky.js', $html);
        $this->assertStringNotContainsString('fetch(', $html);
    }

    public function test_compact_phone_rules_keep_every_market_and_threshold_reachable(): void
    {
        $html = $this->get(route('home'))->assertOk()->getContent();

        $this->assertStringContainsString('grid-template-columns: repeat(6, minmax(0, 1fr))', $html);   // all six thresholds in one row
        $this->assertStringContainsString('.rb-mk__title { position: absolute;', $html);                  // heading kept for assistive tech
        $this->assertSame(6, substr_count($html, 'data-line-option='));   // GOAL: five Over/Under lines + G/G
    }

    public function test_scroll_script_is_plain_and_does_not_touch_urls_or_history(): void
    {
        $js = file_get_contents(public_path('js/robetting-market-sticky.js'));

        $this->assertStringContainsString('sessionStorage', $js);
        $this->assertStringNotContainsString('pushState', $js);
        $this->assertStringNotContainsString('replaceState', $js);
        $this->assertStringNotContainsString('preventDefault', $js);
        $this->assertStringNotContainsString('XMLHttpRequest', $js);
        $this->assertStringContainsString("navType !== 'navigate'", $js);   // reload and other navigations never inherit a stored anchor
        $this->assertStringContainsString("'back_forward'", $js);            // back/forward has its own per-URL restore
        $this->assertStringContainsString('saved.date !== dateOf(location.href)', $js);   // a different day never inherits the open groups
    }

    public function test_national_groups_carry_a_stable_key_and_the_main_competitions_are_not_collapsible(): void
    {
        $blade = file_get_contents(resource_path('views/matches/index.blade.php'));

        $this->assertStringContainsString('data-country="{{ \Illuminate\Support\Str::slug($country[\'name\']) }}"', $blade);
        $this->assertStringContainsString('details.rb-country[data-country]', file_get_contents(public_path('js/robetting-market-sticky.js')));
    }
}
