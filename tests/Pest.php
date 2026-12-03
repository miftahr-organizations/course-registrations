<?php

use Database\Seeders\SecurityTestSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function something()
{
    // ..
}

/**
 * The named test data of the security test cases (Student A, S1, E1, G1, ...).
 * See database/seeders/SecurityTestSeeder.php and system-specification/test-case/.
 *
 * @return array<string, Model>
 */
function securityFixture(): array
{
    return SecurityTestSeeder::build();
}

/**
 * Laravel skips the CSRF check while tests run, so a missing token can never give 419.
 * This puts the real check back for the rest of the test (used by the "Forge" cases).
 */
function enableCsrfProtection(): void
{
    app()->bind(PreventRequestForgery::class, fn ($app) => new class($app, $app['encrypter']) extends PreventRequestForgery
    {
        protected function runningUnitTests(): bool
        {
            return false;
        }
    });
}

/**
 * How a forged request reaches the app: from a client that sends no CSRF token, and from a
 * browser on another site (the browser itself adds "Sec-Fetch-Site: cross-site").
 */
dataset('forged requests', [
    'no CSRF token' => [[]],
    'no CSRF token, cross-site browser request' => [['Sec-Fetch-Site' => 'cross-site']],
]);

/**
 * Number of database queries the given request makes (TC03 "Heavy": no N+1 queries).
 */
function countQueries(Closure $request): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $request();
    DB::disableQueryLog();

    return count(DB::getQueryLog());
}
