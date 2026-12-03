<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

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
        $this->configureRateLimiting();

        // GET /up must fail when the database fails, or a load balancer keeps sending users
        // to a server where every real page is broken (TC03-20).
        Event::listen(DiagnosingHealth::class, fn () => DB::select('select 1'));
    }

    private function configureRateLimiting(): void
    {
        // 10 tries per minute for one email from one IP. Keyed by email AND IP, so an attacker
        // only blocks their own guesses: not the victim on another IP (TC03-02), and not
        // everybody else behind the same campus Wi-Fi (TC03-03).
        RateLimiter::for('login', function (Request $request): Limit {
            $email = $request->input('email');

            return Limit::perMinute(10)->by(Str::transliterate(Str::lower(is_string($email) ? $email : '').'|'.$request->ip()));
        });

        // Every logged-in page and API call: generous for a person, a wall for a script (TC03-15).
        RateLimiter::for('per-user', fn (Request $request): Limit => Limit::perMinute(120)->by($request->user()?->id ?: $request->ip()));

        // Enroll and drop take the section lock, so they get a tighter limit (TC03-09, TC03-10).
        RateLimiter::for('enrollment-writes', fn (Request $request): Limit => Limit::perMinute(20)->by($request->user()?->id ?: $request->ip()));
    }
}
