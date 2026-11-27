<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(\App\Services\Analytics\PlayerStatsRequestCache::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        \Illuminate\Support\Facades\View::composer('layouts.app', \App\View\Composers\SiteHeaderComposer::class);
        \Illuminate\Support\Facades\View::composer('matches.index', \App\View\Composers\HomeCompetitionGroupsComposer::class);
    }
}
