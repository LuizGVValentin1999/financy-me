<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Vite;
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
        Vite::prefetch(concurrency: 3);

        // Entrar em casa existente (codigo + senha): limita tentativas para
        // evitar forca bruta. No cadastro so conta quando house_action=join.
        RateLimiter::for('house-join', function (Request $request) {
            if ($request->is('register') && $request->input('house_action') !== 'join') {
                return Limit::none();
            }

            return Limit::perMinute(5)->by(
                'house-join|'.($request->user()?->id ?? 'guest').'|'.$request->ip(),
            );
        });
    }
}
