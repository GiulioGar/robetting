<?php

namespace Tests\Feature;

use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** UI/UX phase 2 - home structure and weekly calendar (server-rendered window, URL date, timezone, month/year changes). */
class HomeCalendarTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-27 12:00:00', 'Europe/Rome'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return list<string> the 7 Y-m-d dates of the calendar strip, in order */
    private function windowDates(string $html): array
    {
        $strip = substr($html, strpos($html, 'data-rb-cal-days'), strpos($html, 'data-rb-cal-next') - strpos($html, 'data-rb-cal-days'));
        preg_match_all('/class="rb-cal__day[^"]*" href="[^"]*date=(\d{4}-\d{2}-\d{2})"/', $strip, $m);

        return $m[1];
    }

    public function test_initial_window_is_two_days_before_today_and_four_after_with_today_labelled_and_selected(): void
    {
        $html = $this->get(route('home', absolute: false))->assertOk()->getContent();

        $this->assertSame(['2026-11-25', '2026-11-26', '2026-11-27', '2026-11-28', '2026-11-29', '2026-11-30', '2026-12-01'], $this->windowDates($html));
        $this->assertMatchesRegularExpression('/class="rb-cal__day is-selected is-today" href="[^"]*date=2026-11-27"[^>]*aria-current="date"/s', $html);
        $this->assertStringContainsString('<span class="rb-cal__dow">Oggi</span>', $html);
        $this->assertStringContainsString('<span class="rb-cal__dow">Mer</span>', $html);   // 25/11/2026 is a Wednesday
        $this->assertSame(1, substr_count($html, 'aria-current="date"'));
    }

    public function test_a_date_outside_the_window_gets_a_window_around_it_with_the_selected_day_inside(): void
    {
        $html = $this->get(route('home', ['date' => '2026-11-10'], absolute: false))->assertOk()->getContent();

        $this->assertSame(['2026-11-08', '2026-11-09', '2026-11-10', '2026-11-11', '2026-11-12', '2026-11-13', '2026-11-14'], $this->windowDates($html));
        $this->assertMatchesRegularExpression('/class="rb-cal__day is-selected" href="[^"]*date=2026-11-10"/', $html);
        $this->assertStringNotContainsString('is-today', substr($html, strpos($html, 'data-rb-cal-days'), 2500), 'today is not in this window');
        $this->assertStringContainsString('data-selected="2026-11-10"', $html);
    }

    public function test_a_date_inside_the_initial_window_keeps_the_initial_window(): void
    {
        $html = $this->get(route('home', ['date' => '2026-12-01'], absolute: false))->assertOk()->getContent();

        $this->assertSame(['2026-11-25', '2026-11-26', '2026-11-27', '2026-11-28', '2026-11-29', '2026-11-30', '2026-12-01'], $this->windowDates($html));
        $this->assertMatchesRegularExpression('/class="rb-cal__day is-selected" href="[^"]*date=2026-12-01"/', $html);
        $this->assertMatchesRegularExpression('/class="rb-cal__day is-today" href="[^"]*date=2026-11-27"/', $html);
    }

    public function test_month_and_year_changes_are_handled_with_italian_labels(): void
    {
        $html = $this->get(route('home', ['date' => '2026-12-31'], absolute: false))->assertOk()->getContent();

        $this->assertSame(['2026-12-29', '2026-12-30', '2026-12-31', '2027-01-01', '2027-01-02', '2027-01-03', '2027-01-04'], $this->windowDates($html));
        $this->assertStringContainsString('<span class="rb-cal__mon">dic</span>', $html);
        $this->assertStringContainsString('<span class="rb-cal__mon">gen</span>', $html);
        $this->assertStringContainsString('aria-label="Venerdì 1 gennaio 2027"', $html);
        // leap-year February boundary
        $leap = $this->get(route('home', ['date' => '2028-02-29'], absolute: false))->assertOk()->getContent();
        $this->assertSame(['2028-02-27', '2028-02-28', '2028-02-29', '2028-03-01', '2028-03-02', '2028-03-03', '2028-03-04'], $this->windowDates($leap));
    }

    public function test_controls_are_labelled_links_and_a_date_form_that_reuse_the_existing_route_and_parameter(): void
    {
        $html = $this->get(route('home', ['date' => '2026-11-10'], absolute: false))->assertOk()->getContent();

        $this->assertStringContainsString('aria-label="Calendario partite"', $html);
        $this->assertStringContainsString('aria-label="Giorni precedenti (7 giorni indietro)"', $html);
        $this->assertStringContainsString('aria-label="Giorni successivi (7 giorni avanti)"', $html);
        // no-JS fallback of the arrows: same ?date= navigation, 7 days from the selected date
        $this->assertStringContainsString('href="' . route('home', ['date' => '2026-11-03']) . '" data-rb-cal-prev', $html);
        $this->assertStringContainsString('href="' . route('home', ['date' => '2026-11-17']) . '" data-rb-cal-next', $html);
        $this->assertStringContainsString('href="' . route('home') . '" data-rb-cal-today>Oggi</a>', $html);
        $this->assertStringContainsString('<label class="visually-hidden" for="rb-cal-date">Scegli una data</label>', $html);
        $this->assertMatchesRegularExpression('/<form method="get" action="[^"]*" class="rb-cal__picker"[^>]*>.*name="date" value="2026-11-10"/s', $html);
        $this->assertStringContainsString('js/robetting-calendar.js', $html);
        $this->assertFileExists(base_path('public/js/robetting-calendar.js'));
    }

    public function test_every_day_link_leads_to_a_working_date_page(): void
    {
        $this->get(route('home', ['date' => '2026-12-31'], absolute: false))->assertOk();
        $this->get(route('home', ['date' => '2027-01-01'], absolute: false))->assertOk()->assertSee('1/01/2027', false);
    }

    public function test_home_structure_has_a_title_on_light_background_two_columns_and_no_old_banner_or_competitions_card(): void
    {
        $html = $this->get(route('home', ['date' => '2026-11-21'], absolute: false))->assertOk()->getContent();

        $this->assertStringContainsString('<main class="rb-container pb-5">', $html);
        $this->assertStringContainsString('class="rb-home__grid"', $html);
        $this->assertStringContainsString('<h1>Partite del giorno</h1>', $html);
        $this->assertStringContainsString('21/11/2026', $html);
        $this->assertStringNotContainsString('rb-home__head', $html, 'the green striped banner is gone');
        $this->assertStringNotContainsString('data-testid="home-competitions"', $html, 'the Competizioni card is in the main menu');
        $this->assertStringNotContainsString('Giorno precedente', $html);
        $this->assertStringContainsString('data-testid="home-tips"', $html);
        $this->assertStringContainsString('images/robetting.png', $html, 'the original mascot stays');
        $this->assertStringContainsString('Nessun consiglio pubblicato al momento', $html);
        // the tips column opens at the same grid row as the title column
        $this->assertLessThan(strpos($html, 'data-testid="home-sidebar"'), strpos($html, 'data-testid="home-header"'));
    }

    public function test_subtitle_shows_the_long_date_and_the_match_count_without_the_numeric_duplicate(): void
    {
        $html = $this->get(route('home', ['date' => '2026-11-27'], absolute: false))->assertOk()->getContent();
        preg_match('/class="rb-home__sub">(.*?)<\/div>/s', $html, $m);
        $sub = $m[1];

        $this->assertSame('Venerdì 27 novembre 2026', trim(strip_tags($sub)), 'no matches that day: the date alone');
        $this->assertStringNotContainsString('27/11/2026', $sub);
        $this->assertStringContainsString('<time datetime="2026-11-27">', $sub);
    }

    public function test_other_pages_keep_the_standard_container(): void
    {
        $this->assertTrue(true);
        $layout = file_get_contents(base_path('resources/views/layouts/app.blade.php'));
        $this->assertStringContainsString("@yield('main_class', 'container-xl')", $layout);
    }
}
