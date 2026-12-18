<?php

namespace App\Providers;

use Illuminate\Support\Facades\URL;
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
        $this->useConfiguredPublicAddress();
    }

    /**
     * Build every URL from APP_URL.
     *
     * The addresses given to Bitrix24 (event and settings handlers) and to Meta (OAuth
     * redirect) must be identical no matter how a request reached the application:
     * through a tunnel, a reverse proxy or from a queue worker.
     */
    private function useConfiguredPublicAddress(): void
    {
        $url = (string) config('app.url');

        if ($url === '') {
            return;
        }

        URL::forceRootUrl($url);

        if (str_starts_with($url, 'https://')) {
            URL::forceScheme('https');
        }
    }
}
