<?php

namespace App\Providers;

use App\Services\PermissionService;
use App\Services\SiteContentService;
use App\Support\ProductionConfigGuard;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(PermissionService::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        ProductionConfigGuard::assertSafe();

        if (request()->server('HTTP_X_FORWARDED_PROTO') === 'https' || request()->isSecure() || app()->environment('production')) {
            URL::forceScheme('https');
        }

        View::composer('frontend.*', function ($view) {
            $view->with('cms', SiteContentService::getSettings());
        });
    }
}
