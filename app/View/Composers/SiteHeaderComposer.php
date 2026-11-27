<?php

namespace App\View\Composers;

use Illuminate\Support\Facades\Route;
use Illuminate\View\View;

/**
 * Data of the shared site header (layouts/partials/site-header.blade.php): the competitions of the "Competizioni" mega menu and which
 * top-level entries are available. NO database query and no API call (the layout is rendered on every page): the competitions are the ones
 * already configured in api-football.core_leagues / additional_competitions (slug => provider id, the same slugs the routes use), so no id is
 * hardcoded here; a slug that is not configured is not listed. Logos reuse the provider id with the CDN pattern the home already uses.
 */
class SiteHeaderComposer
{
    /** slug => label, in display order. */
    public const EUROPEAN = [
        'uefa-champions-league'  => 'Champions League',
        'uefa-europa-league'     => 'Europa League',
        'uefa-conference-league' => 'Conference League',
    ];

    public const MAIN_LEAGUES = [
        'premier-league' => 'Premier League',
        'serie-a'        => 'Serie A',
        'la-liga'        => 'La Liga',
        'bundesliga'     => 'Bundesliga',
        'ligue-1'        => 'Ligue 1',
    ];

    public function compose(View $view): void
    {
        $view->with('siteHeader', [
            'groups' => $this->groups(),
            // Not developed yet: rendered as disabled entries until a named route exists.
            'statistics' => Route::has('statistics.index') ? route('statistics.index') : null,
            'analysis'   => Route::has('analysis.index') ? route('analysis.index') : null,
        ]);
    }

    /** @return list<array{title: string, items: list<array{slug: string, label: string, url: string, logo: string|null}>}> */
    private function groups(): array
    {
        $providerIds = array_flip((array) config('api-football.core_leagues', []) + (array) config('api-football.additional_competitions', []));

        $build = function (array $map) use ($providerIds): array {
            $items = [];
            foreach ($map as $slug => $label) {
                if (! isset($providerIds[$slug])) {
                    continue;
                }
                $items[] = [
                    'slug'  => $slug,
                    'label' => $label,
                    'url'   => route('competitions.show', ['competition' => $slug]),
                    'logo'  => 'https://media.api-sports.io/football/leagues/' . rawurlencode((string) $providerIds[$slug]) . '.png',
                ];
            }

            return $items;
        };

        return array_values(array_filter([
            ['title' => 'Competizioni europee', 'items' => $build(self::EUROPEAN)],
            ['title' => 'Campionati principali', 'items' => $build(self::MAIN_LEAGUES)],
        ], fn (array $g) => $g['items'] !== []));
    }
}
