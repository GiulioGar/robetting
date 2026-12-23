<?php

namespace Tests\Feature;

use App\Models\Competition;
use App\Models\Country;
use App\Models\FootballMatch;
use App\Models\Season;
use App\Models\Team;
use App\View\Composers\HomeCompetitionGroupsComposer;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** UI/UX phase 3 - home hierarchy: eight main competitions always open, "Altre competizioni" grouped by country, closed by default and open on days without main competitions. */
class HomeCompetitionHierarchyTest extends TestCase
{
    use RefreshDatabase;

    private const DAY = '2026-11-21';

    private Team $a;
    private Team $b;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-27 12:00:00', 'Europe/Rome'));
        $c = Country::create(['name' => 'Nowhere', 'football_code' => 'NW']);
        $this->a = Team::create(['name' => 'Team A', 'country_id' => $c->id]);
        $this->b = Team::create(['name' => 'Team B', 'country_id' => $c->id]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function country(string $name, ?string $code): Country
    {
        return Country::firstOrCreate(['name' => $name], ['football_code' => $code]);
    }

    private function match(string $slug, string $name, ?Country $country, string $at = self::DAY . ' 18:00:00'): FootballMatch
    {
        $comp = Competition::where('slug', $slug)->first() ?? Competition::create(['country_id' => $country?->id, 'name' => $name, 'slug' => $slug, 'format' => 'league', 'is_active' => true]);
        $season = Season::firstOrCreate(['competition_id' => $comp->id, 'year_start' => 2026], ['name' => '2026/27', 'year_end' => 2027]);

        return FootballMatch::create(['competition_id' => $comp->id, 'season_id' => $season->id, 'home_team_id' => $this->a->id, 'away_team_id' => $this->b->id,
            'kickoff_at' => Carbon::parse($at, 'Europe/Rome')->utc(), 'status' => 'scheduled']);
    }

    private function html(): string
    {
        return $this->get(route('home', ['date' => self::DAY], absolute: false))->assertOk()->getContent();
    }

    /** @return list<string> data-competition slugs in document order */
    private function slugs(string $html): array
    {
        preg_match_all('/data-competition="([^"]+)"/', $html, $m);

        return $m[1];
    }

    public function test_main_competitions_follow_the_fixed_order_whatever_the_insertion_order_and_only_those_with_matches_appear(): void
    {
        $it = $this->country('Italy', 'IT');
        foreach ([['ligue-1', 'Ligue 1'], ['serie-a', 'Serie A'], ['uefa-conference-league', 'Conference League'], ['bundesliga', 'Bundesliga'],
                  ['uefa-champions-league', 'Champions League'], ['la-liga', 'La Liga'], ['premier-league', 'Premier League'], ['uefa-europa-league', 'Europa League']] as [$slug, $name]) {
            $this->match($slug, $name, $it);
        }
        Competition::create(['country_id' => $it->id, 'name' => 'Empty Cup', 'slug' => 'empty-cup', 'format' => 'cup', 'is_active' => true]);   // no match that day

        $slugs = $this->slugs($this->html());

        $this->assertSame(['uefa-champions-league', 'uefa-europa-league', 'uefa-conference-league', 'premier-league', 'serie-a', 'la-liga', 'bundesliga', 'ligue-1'], $slugs);
        $this->assertStringNotContainsString('data-testid="home-other"', $this->html(), 'no other competition: the block is hidden');
    }

    public function test_competitions_sharing_a_name_stay_separate_and_the_main_league_is_not_swallowed_by_other_competitions(): void
    {
        // Same display name "Premier League": Ukraine's match is the EARLIEST of the day, England's comes later.
        $this->match('ukraine-premier-league', 'Premier League', $this->country('Ukraine', 'UA'), self::DAY . ' 12:00:00');
        $this->match('armenia-premier-league', 'Premier League', $this->country('Armenia', 'AM'), self::DAY . ' 15:00:00');
        $eng = $this->match('premier-league', 'Premier League', $this->country('England', 'GB-ENG'), self::DAY . ' 16:00:00');
        $this->match('serie-a', 'Serie A', $this->country('Italy', 'IT'), self::DAY . ' 18:00:00');

        $html = $this->html();
        $slugs = $this->slugs($html);
        $other = substr($html, strpos($html, 'data-testid="home-other"'));

        $this->assertSame(['premier-league', 'serie-a'], array_slice($slugs, 0, 2), 'England first among the main competitions, before Serie A');
        $this->assertLessThan(strpos($html, 'data-testid="home-other"'), strpos($html, route('matches.show', $eng)));
        $this->assertStringNotContainsString('data-competition="premier-league"', $other);
        $this->assertStringContainsString('data-competition="ukraine-premier-league"', $other);
        $this->assertStringContainsString('data-competition="armenia-premier-league"', $other);
        $this->assertStringContainsString('2 nazioni · 2 competizioni · 2 partite', $html, 'the two foreign leagues are counted as separate competitions');
    }

    public function test_main_groups_are_not_collapsible_and_stay_before_the_other_competitions_block(): void
    {
        $this->match('serie-a', 'Serie A', $this->country('Italy', 'IT'));
        $this->match('hungary-nb-i', 'NB I', $this->country('Hungary', 'HU'));

        $html = $this->html();

        $this->assertLessThan(strpos($html, 'data-testid="home-other"'), strpos($html, 'data-competition="serie-a"'));
        $this->assertGreaterThan(strpos($html, 'data-testid="home-other"'), strpos($html, 'data-competition="hungary-nb-i"'));
        $before = substr($html, 0, strpos($html, '<details class="rb-other"'));
        $this->assertStringNotContainsString('<details', substr($before, strpos($before, 'data-testid="home-main"')), 'main competitions sit in no details element');
    }

    public function test_matches_stay_in_chronological_order_inside_a_competition(): void
    {
        $country = $this->country('Italy', 'IT');
        $late = $this->match('serie-a', 'Serie A', $country, self::DAY . ' 20:45:00');
        $early = $this->match('serie-a', 'Serie A', $country, self::DAY . ' 12:30:00');
        $mid = $this->match('serie-a', 'Serie A', $country, self::DAY . ' 15:00:00');

        $html = $this->html();

        $pos = fn (FootballMatch $m) => strpos($html, route('matches.show', $m));
        $this->assertLessThan($pos($mid), $pos($early));
        $this->assertLessThan($pos($late), $pos($mid));
    }

    public function test_other_competitions_are_grouped_by_country_alphabetically_with_counts_and_closed_by_default(): void
    {
        $this->match('premier-league', 'Premier League', $this->country('England', 'GB-ENG'));
        $cz = $this->country('Czech-Republic', 'CZ');
        $hu = $this->country('Hungary', 'HU');
        $be = $this->country('Belgium', 'BE');
        $this->match('hungary-nb-i', 'NB I', $hu, self::DAY . ' 19:00:00');
        $this->match('test-czech-liga', 'Czech Liga', $cz, self::DAY . ' 17:00:00');
        $this->match('test-czech-liga', 'Czech Liga', $cz, self::DAY . ' 18:00:00');
        $this->match('test-belgium-first', 'Jupiler Pro League', $be, self::DAY . ' 21:00:00');
        $this->match('test-belgium-second', 'Challenger Pro League', $be, self::DAY . ' 20:00:00');

        $html = $this->html();

        $this->assertStringContainsString('3 nazioni · 4 competizioni · 5 partite', $html);
        $this->assertStringContainsString('Altre competizioni', $html);
        $this->assertDoesNotMatchRegularExpression('/<details[^>]*\bopen\b/', $html, 'every details element starts closed');
        preg_match_all('/class="rb-country__name">([^<]+)</', $html, $m);
        $this->assertSame(['Belgium', 'Czech Republic', 'Hungary'], $m[1], 'alphabetical, hyphens shown as spaces');
        preg_match_all('/class="rb-country__count">([^<]+)</', $html, $c);
        $this->assertSame(['2 partite', '2 partite', '1 partita'], $c[1]);
        // competitions of a country are listed directly inside it (alphabetical), each with its matches, no further expansion level
        $from = strpos($html, 'rb-country__name">Belgium');
        $belgium = substr($html, $from, strpos($html, '<details class="rb-country"', $from) - $from);
        $this->assertLessThan(strpos($belgium, 'data-competition="test-belgium-first"'), strpos($belgium, 'data-competition="test-belgium-second"'));
        $this->assertSame(0, substr_count($belgium, '<details'), 'the country body contains competitions and matches, no nested details');
        $this->assertStringNotContainsString('data-competition="premier-league"', substr($html, strpos($html, 'data-testid="home-other"')), 'a main competition never moves into the other block');
    }

    public function test_other_competitions_start_fully_open_when_no_main_competition_plays_that_day(): void
    {
        $this->match('hungary-nb-i', 'NB I', $this->country('Hungary', 'HU'));
        $this->match('test-belgium-first', 'Jupiler Pro League', $this->country('Belgium', 'BE'));
        $this->match('serie-a', 'Serie A', $this->country('Italy', 'IT'), '2026-11-22 18:00:00');   // another day: does not count

        $html = $this->html();

        $this->assertMatchesRegularExpression('/<details class="rb-other"[^>]*\bopen\b/', $html);
        $this->assertSame(2, preg_match_all('/<details class="rb-country"[^>]*\bopen\b/', $html), 'every country is open too');
    }

    public function test_flags_use_the_stored_country_code_and_are_omitted_when_unknown(): void
    {
        $this->match('hungary-nb-i', 'NB I', $this->country('Hungary', 'HU'));
        $this->match('test-scotland-top', 'Premiership', $this->country('Scotland', 'GB-SCT'));
        $this->match('world-friendlies', 'Friendlies', $this->country('World', null));

        $html = $this->html();

        $this->assertStringContainsString('https://media.api-sports.io/flags/hu.svg', $html);
        $this->assertStringContainsString('https://media.api-sports.io/flags/gb-sct.svg', $html);
        $world = substr($html, strpos($html, 'rb-country__name">World') - 400, 420);
        $this->assertStringNotContainsString('flags/', $world, 'no code stored: no flag');
        $this->assertNull(HomeCompetitionGroupsComposer::flagUrl(null));
        $this->assertNull(HomeCompetitionGroupsComposer::flagUrl('../x'));
        $this->assertSame('https://media.api-sports.io/flags/gb-eng.svg', HomeCompetitionGroupsComposer::flagUrl('GB-ENG'));
    }

    public function test_every_match_appears_exactly_once_and_the_set_is_not_widened(): void
    {
        $it = $this->country('Italy', 'IT');
        $m1 = $this->match('serie-a', 'Serie A', $it);
        $m2 = $this->match('hungary-nb-i', 'NB I', $this->country('Hungary', 'HU'));
        $other = $this->match('serie-a', 'Serie A', $it, '2026-11-22 18:00:00');   // another day: never on this page

        $html = $this->get(route('home', ['date' => self::DAY], absolute: false))->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, 'href="' . route('matches.show', $m1) . '"'));
        $this->assertSame(1, substr_count($html, 'href="' . route('matches.show', $m2) . '"'));
        $this->assertStringNotContainsString(route('matches.show', $other), $html);
    }

    public function test_national_league_import_is_grouped_in_the_other_block_when_visible(): void
    {
        config(['api-football.results_only_competitions' => [88 => 'netherlands-eredivisie'], 'api-football.national_import.league_ids' => [88]]);
        $this->match('hungary-nb-i', 'NB I', $this->country('Hungary', 'HU'));
        $nat = $this->match('netherlands-eredivisie', 'Eredivisie', $this->country('Netherlands', 'NL'));
        $this->match('serie-a', 'Serie A', $this->country('Italy', 'IT'));   // a main competition plays: the other block stays closed

        $html = $this->html();

        $this->assertStringContainsString(route('matches.show', $nat), $html);
        $this->assertGreaterThan(strpos($html, 'data-testid="home-other"'), strpos($html, 'data-competition="netherlands-eredivisie"'), 'never among the main competitions');
        $this->assertStringContainsString('2 nazioni · 2 competizioni · 2 partite', $html);
        $this->assertDoesNotMatchRegularExpression('/<details[^>]*\bopen\b/', $html);
    }

    public function test_national_league_import_stays_off_the_home_when_visibility_is_off(): void
    {
        config(['api-football.results_only_competitions' => [88 => 'netherlands-eredivisie'], 'api-football.national_import.league_ids' => [88], 'api-football.national_import.public_visibility' => false]);
        $this->match('hungary-nb-i', 'NB I', $this->country('Hungary', 'HU'));
        $nat = $this->match('netherlands-eredivisie', 'Eredivisie', $this->country('Netherlands', 'NL'));

        $html = $this->html();

        $this->assertStringNotContainsString('netherlands-eredivisie', $html);
        $this->assertStringNotContainsString(route('matches.show', $nat), $html);
        $this->assertStringContainsString('1 nazione · 1 competizione · 1 partita', $html, 'only NB I is counted');
    }

    public function test_query_budget_does_not_grow_with_many_national_competitions(): void
    {
        $slugs = [];
        for ($i = 1; $i <= 12; $i++) {
            $slugs[1000 + $i] = "test-nat-$i";
        }
        config(['api-football.results_only_competitions' => $slugs, 'api-football.national_import.league_ids' => array_keys($slugs)]);
        $this->match('serie-a', 'Serie A', $this->country('Italy', 'IT'));
        $this->match('test-nat-1', 'Nat 1', $this->country('Country 1', 'C1'));
        DB::enableQueryLog();
        $this->html();
        $few = count(DB::getQueryLog());
        foreach (array_slice($slugs, 1) as $i => $slug) {
            $this->match($slug, "Nat $slug", $this->country("Country $slug", null));
        }
        DB::flushQueryLog();
        $this->html();
        $many = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame($few, $many, '12 national competitions cost no extra query');
    }

    public function test_hierarchy_costs_at_most_one_extra_query_and_none_without_other_competitions(): void
    {
        $this->match('serie-a', 'Serie A', $this->country('Italy', 'IT'));
        DB::enableQueryLog();
        $this->html();
        $without = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'left join `countries`'))->count();

        $this->match('hungary-nb-i', 'NB I', $this->country('Hungary', 'HU'));
        $this->match('test-belgium-first', 'Jupiler', $this->country('Belgium', 'BE'));
        DB::flushQueryLog();
        $this->html();
        $with = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'left join `countries`'))->count();
        DB::disableQueryLog();

        $this->assertSame(0, $without);
        $this->assertSame(1, $with, 'one lookup for all countries, not one per competition');
    }

    public function test_changing_the_date_starts_closed_again_and_an_empty_day_keeps_the_empty_state(): void
    {
        $this->match('hungary-nb-i', 'NB I', $this->country('Hungary', 'HU'));
        $this->match('test-belgium-first', 'Jupiler', $this->country('Belgium', 'BE'), '2026-11-22 18:00:00');
        $this->match('serie-a', 'Serie A', $this->country('Italy', 'IT'), '2026-11-22 20:45:00');   // main competition only on the second day

        $day2 = $this->get(route('home', ['date' => '2026-11-22'], absolute: false))->assertOk()->getContent();
        $empty = $this->get(route('home', ['date' => '2026-12-25'], absolute: false))->assertOk()->getContent();

        $this->assertDoesNotMatchRegularExpression('/<details[^>]*\bopen\b/', $day2);
        $this->assertStringContainsString('1 nazione · 1 competizione · 1 partita', $day2);
        $this->assertStringContainsString('Nessuna partita in programma per questo giorno.', $empty);
        $this->assertStringNotContainsString('data-testid="home-other"', $empty);
    }
}
