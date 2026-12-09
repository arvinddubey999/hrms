<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\RateLimiter;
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
        date_default_timezone_set('Asia/Kolkata');
        Paginator::defaultView('vendor.pagination.custom');

        RateLimiter::for('face-punch', function (Request $request) {
            $key = $request->user()?->id ? 'user_' . $request->user()->id : $request->ip();
            return Limit::perMinute((int) config('face.rate_limit_per_minute', 30))->by($key);
        });
    }
}
