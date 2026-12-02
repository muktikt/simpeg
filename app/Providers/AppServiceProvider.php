<?php

namespace App\Providers;

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

require_once __DIR__.'/../helpers.php';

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
        // Paksa HTTPS di production, APP_URL HTTPS, atau host non-lokal (Traefik Dokploy)
        if ($this->app->environment('production')
            || str_starts_with((string) config('app.url'), 'https://')
            || ! in_array(request()->getHost(), ['127.0.0.1', 'localhost'], true)) {
            URL::forceScheme('https');
        }

        Blade::directive('tglIndo', function ($expression) {
            return "<?php echo formatTglIndo($expression); ?>";
        });
    }
}
