<?php

namespace App\View\Composers;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * Hierarchy of the home page (UI/UX phase 3), derived ONLY from the matches the controller already selected for the day
 * (`matchesByCompetition`): same publishable set, same exclusions (the national-league import never reaches this view), same chronological
 * order inside each competition. It adds no match query.
 *
 *  - homeMain  : the eight main competitions (the slugs already used by the header menu, in its order: European first, then the top-5
 *                leagues), only those that have matches on the selected date, always expanded in the view.
 *  - homeOther : every other competition grouped by country (alphabetical), with counts. The only extra query is ONE lookup of the
 *                countries of those competitions, and only when there are any.
 */
class HomeCompetitionGroupsComposer
{
    public function compose(View $view): void
    {
        /** @var Collection $byName */
        $byName = $view->getData()['matchesByCompetition'] ?? collect();

        $entries = $byName->map(fn (Collection $matches) => ['competition' => $matches->first()->competition, 'matches' => $matches])->values();
        $mainOrder = array_keys(SiteHeaderComposer::EUROPEAN + SiteHeaderComposer::MAIN_LEAGUES);

        $main = $entries->filter(fn (array $e) => in_array($e['competition']->slug, $mainOrder, true))
            ->sortBy(fn (array $e) => array_search($e['competition']->slug, $mainOrder, true))
            ->values();
        $others = $entries->reject(fn (array $e) => in_array($e['competition']->slug, $mainOrder, true))->values();

        $view->with([
            'homeMain'  => $main,
            'homeOther' => $this->otherByCountry($others),
        ]);
    }

    /** @param Collection<int, array{competition: object, matches: Collection}> $others */
    private function otherByCountry(Collection $others): array
    {
        if ($others->isEmpty()) {
            return ['countries' => [], 'countryCount' => 0, 'competitionCount' => 0, 'matchCount' => 0];
        }

        $countryOf = DB::table('competitions as c')
            ->leftJoin('countries as co', 'co.id', '=', 'c.country_id')
            ->whereIn('c.id', $others->map(fn (array $e) => $e['competition']->id)->all())
            ->get(['c.id', 'co.id as country_id', 'co.name', 'co.football_code'])
            ->keyBy('id');

        $countries = [];
        foreach ($others as $e) {
            $row = $countryOf->get($e['competition']->id);
            $key = $row?->country_id !== null ? 'c' . $row->country_id : 'none';
            $name = $row?->name !== null ? str_replace('-', ' ', (string) $row->name) : 'Internazionale';
            $countries[$key] ??= ['name' => $name, 'flag' => self::flagUrl($row?->football_code), 'competitions' => [], 'matchCount' => 0];
            $countries[$key]['competitions'][] = $e;
            $countries[$key]['matchCount'] += $e['matches']->count();
        }

        foreach ($countries as &$c) {
            usort($c['competitions'], fn (array $a, array $b) => strnatcasecmp(Str::ascii($a['competition']->name), Str::ascii($b['competition']->name)));
        }
        unset($c);
        uasort($countries, fn (array $a, array $b) => strnatcasecmp(Str::ascii($a['name']), Str::ascii($b['name'])));

        return [
            'countries'        => array_values($countries),
            'countryCount'     => count($countries),
            'competitionCount' => $others->count(),
            'matchCount'       => $others->sum(fn (array $e) => $e['matches']->count()),
        ];
    }

    /** Flag of the provider CDN from the country code already stored (ISO alpha-2 or the provider's GB-ENG style); null when unknown. */
    public static function flagUrl(?string $code): ?string
    {
        if ($code === null || ! preg_match('/^[A-Za-z]{2}(-[A-Za-z]{2,3})?$/', $code)) {
            return null;
        }

        return 'https://media.api-sports.io/flags/' . strtolower($code) . '.svg';
    }
}
