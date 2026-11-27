<?php

namespace Tests\Feature;

use App\Models\Competition;
use App\Models\Country;
use App\Models\Season;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** UI/UX phase 1 - shared header: logo, navigation, "Competizioni" mega menu data and accessibility hooks. */
class SiteHeaderTest extends TestCase
{
    use RefreshDatabase;

    private function menuHtml(string $html): string
    {
        return substr($html, strpos($html, 'id="rb-mm"'), strpos($html, '</header>') - strpos($html, 'id="rb-mm"'));
    }

    public function test_header_has_logo_navigation_and_accessible_menu_hooks(): void
    {
        $html = $this->get(route('home', absolute: false))->assertOk()->getContent();

        $this->assertStringContainsString('images/branding/logo-header.svg', $html);
        $this->assertStringContainsString('images/branding/logo-symbol.svg', $html);
        $this->assertStringContainsString('css/robetting-portal.css', $html);
        $this->assertStringContainsString('js/robetting-header.js', $html);
        $this->assertStringContainsString('aria-label="Navigazione principale"', $html);
        $this->assertStringContainsString('id="rb-hd-toggle"', $html);
        $this->assertStringContainsString('id="rb-mm-button"', $html);
        $this->assertStringContainsString('aria-haspopup="true"', $html);
        $this->assertStringContainsString('aria-controls="rb-mm"', $html);
        $this->assertMatchesRegularExpression('/<a class="rb-hd__link is-active" href="[^"]*" aria-current="page">Partite<\/a>/', $html);
        foreach (['public/images/branding/logo-header.svg', 'public/images/branding/logo-symbol.svg', 'public/css/robetting-portal.css', 'public/js/robetting-header.js', 'public/fonts/inter-latin.woff2'] as $file) {
            $this->assertFileExists(base_path($file));
        }
    }

    public function test_competitions_menu_lists_the_configured_competitions_from_route_helpers_with_provider_logo_ids(): void
    {
        config([
            'api-football.core_leagues'            => [135 => 'serie-a', 39 => 'premier-league'],
            'api-football.additional_competitions' => [2 => 'uefa-champions-league', 45 => 'fa-cup'],   // the cup is not a menu entry
        ]);

        $menu = $this->menuHtml($this->get(route('home', absolute: false))->assertOk()->getContent());

        $this->assertStringContainsString('Competizioni europee', $menu);
        $this->assertStringContainsString('Campionati principali', $menu);
        foreach (['uefa-champions-league', 'serie-a', 'premier-league'] as $slug) {
            $this->assertStringContainsString('href="' . route('competitions.show', ['competition' => $slug]) . '"', $menu);
        }
        $this->assertStringContainsString('football/leagues/135.png', $menu);
        $this->assertStringContainsString('football/leagues/2.png', $menu);
        foreach (['la-liga', 'bundesliga', 'ligue-1', 'uefa-europa-league', 'fa-cup'] as $slug) {
            $this->assertStringNotContainsString(route('competitions.show', ['competition' => $slug]), $menu, "$slug is not configured: no entry");
        }
    }

    public function test_default_configuration_lists_all_eight_entries_in_the_two_groups(): void
    {
        $menu = $this->menuHtml($this->get(route('home', absolute: false))->assertOk()->getContent());

        $this->assertSame(8, substr_count($menu, 'class="rb-mm__link"'));
        $this->assertLessThan(strpos($menu, 'Campionati principali'), strpos($menu, 'uefa-conference-league'));
        $this->assertGreaterThan(strpos($menu, 'Campionati principali'), strpos($menu, 'premier-league'));
    }

    public function test_header_adds_no_database_query(): void
    {
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->get(route('home', absolute: false))->assertOk();
        $headerQueries = collect(DB::getQueryLog())->pluck('query')->filter(fn ($q) => str_contains($q, 'from `competitions` as `c`') && str_contains($q, 'competition_external_ids'))->count();
        DB::disableQueryLog();

        $this->assertSame(0, $headerQueries, 'the menu data comes from configuration only');
    }

    public function test_unavailable_sections_are_disabled_not_linked(): void
    {
        $html = $this->get(route('home', absolute: false))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<span class="rb-hd__link is-disabled" aria-disabled="true" title="In arrivo">Statistiche<\/span>/', $html);
        $this->assertMatchesRegularExpression('/<span class="rb-hd__link is-disabled" aria-disabled="true" title="In arrivo">Analisi<\/span>/', $html);
        $this->assertDoesNotMatchRegularExpression('/<a [^>]*>(Statistiche|Analisi)<\/a>/', $html);
    }

    public function test_competition_pages_render_the_shared_header_with_competizioni_active(): void
    {
        $country = Country::create(['name' => 'Italy', 'football_code' => 'IT']);
        $c = Competition::create(['country_id' => $country->id, 'name' => 'Serie A', 'slug' => 'serie-a', 'format' => 'league', 'is_active' => true]);
        $season = Season::create(['competition_id' => $c->id, 'name' => '2026/27', 'year_start' => 2026, 'year_end' => 2027, 'is_current' => true]);

        $html = $this->get(route('competitions.seasons.show', ['competition' => 'serie-a', 'season' => $season->year_start], absolute: false))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<button type="button" class="rb-hd__link rb-hd__link--btn is-active" id="rb-mm-button"/', $html);
        $this->assertDoesNotMatchRegularExpression('/class="rb-hd__link is-active"[^>]*>Partite/', $html);
    }

    public function test_menu_is_disabled_not_broken_when_nothing_is_configured(): void
    {
        config(['api-football.core_leagues' => [], 'api-football.additional_competitions' => []]);

        $html = $this->get(route('home', absolute: false))->assertOk()->getContent();

        $this->assertStringContainsString('<span class="rb-hd__link is-disabled" aria-disabled="true">Competizioni</span>', $html);
        $this->assertStringNotContainsString('id="rb-mm"', $html);
    }
}
