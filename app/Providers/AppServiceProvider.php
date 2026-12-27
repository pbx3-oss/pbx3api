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
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        foreach ([
            \App\Models\Extension::class,
            \App\Models\IpPhone::class,
            \App\Models\Queue::class,
            \App\Models\Ivr::class,
            \App\Models\IvrMenu::class,
            \App\Models\InboundRoute::class,
            \App\Models\RouteProfileLine::class,
        ] as $model) {
            $model::saving(function ($record) {
                \App\Services\Tenant\ForwardingDestination::model($record);
            });
        }
    }
}
