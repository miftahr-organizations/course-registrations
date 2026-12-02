<?php

use App\Models\User;
use Faker\Generator;

// Production installs Composer packages with --no-dev, so Faker (and therefore model factories)
// is not available there. The demo seeder must run without it: deploy/deploy.sh seed.
test('the demo seeder does not need Faker', function () {
    // fake() resolves "Faker\Generator:<locale>" from the container: make any use of it fail
    app()->bind(Generator::class.':'.config('app.faker_locale'), function () {
        throw new RuntimeException('The demo seeder must not use Faker (not installed in production)');
    });

    $this->seed();

    expect(User::count())->toBe(8);
});
