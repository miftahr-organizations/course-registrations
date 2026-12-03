<?php

/**
 * TC03 Availability, UC001 / UC002 Login and Logout. Door: POST /login (rate-limited).
 * Spec: system-specification/test-case/TC03-availability-test.md
 *
 * TC03-04 (the 5 MB part) and TC03-05 (session-row flood) need nginx and the database
 * session driver, so they run against the Docker stack: tests/Stack/tc03-availability.sh
 */
beforeEach(function () {
    $this->fixture = securityFixture();
    $this->studentA = $this->fixture['A'];
});

const IP_X = '203.0.113.10';
const IP_Y = '198.51.100.20';

test('TC03-01 the 11th login attempt within a minute gets 429, and login works again after a minute', function () {
    $wrongCredentials = ['email' => $this->studentA->email, 'password' => 'wrong-password'];
    $this->withServerVariables(['REMOTE_ADDR' => IP_X]);
    for ($attempt = 1; $attempt <= 10; $attempt++) {
        $this->post(route('login.store'), $wrongCredentials)->assertSessionHasErrors('email');
    }

    $this->post(route('login.store'), $wrongCredentials)
        ->assertTooManyRequests()
        ->assertHeader('Retry-After');

    $this->travel(61)->seconds();
    $this->post(route('login.store'), ['email' => $this->studentA->email, 'password' => 'password'])
        ->assertRedirect(route('dashboard'));
});

test('TC03-02 an attacker failing logins with the victim\'s email from another IP does not lock the victim out', function () {
    for ($attempt = 1; $attempt <= 11; $attempt++) {
        $this->withServerVariables(['REMOTE_ADDR' => IP_X])
            ->post(route('login.store'), ['email' => $this->studentA->email, 'password' => 'wrong-password']);
    }

    $this->withServerVariables(['REMOTE_ADDR' => IP_Y])
        ->post(route('login.store'), ['email' => $this->studentA->email, 'password' => 'password'])
        ->assertRedirect(route('dashboard'));

    $this->assertAuthenticatedAs($this->studentA);
});

test('TC03-03 failed logins for other emails do not lock out a student behind the same IP (campus NAT)', function () {
    $this->withServerVariables(['REMOTE_ADDR' => IP_X]);
    for ($attempt = 1; $attempt <= 10; $attempt++) {
        $this->post(route('login.store'), ['email' => "random-{$attempt}@example.com", 'password' => 'wrong-password']);
    }

    $this->post(route('login.store'), ['email' => $this->studentA->email, 'password' => 'password'])
        ->assertRedirect(route('dashboard'));

    $this->assertAuthenticatedAs($this->studentA);
});

test('TC03-04 a 100 KB password gets a normal validation error within 1 second', function () {
    $startedAt = microtime(true);

    $this->post(route('login.store'), ['email' => $this->studentA->email, 'password' => str_repeat('a', 100 * 1024)])
        ->assertRedirect()
        ->assertSessionHasErrors();

    expect(microtime(true) - $startedAt)->toBeLessThan(1.0);
    $this->assertGuest();
});
