<?php

use App\Enums\UserRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * TC02 Integrity, UC001 Login. Door: POST /login.
 * Spec: system-specification/test-case/TC02-integrity-test.md
 */
beforeEach(function () {
    $this->fixture = securityFixture();
    $this->credentials = ['email' => $this->fixture['A']->email, 'password' => 'password'];
});

test('TC02-01 extra role and id fields at login cannot choose the user or the role', function () {
    $this->post(route('login.store'), [...$this->credentials, 'role' => 'admin', 'id' => $this->fixture['Admin']->id])
        ->assertRedirect(route('dashboard'));

    $this->assertAuthenticatedAs($this->fixture['A']);
    expect($this->fixture['A']->fresh()->role)->toBe(UserRole::Student);
    $this->get(route('teaching.index'))->assertForbidden();
});

test('TC02-02 SQL injection in the password is rejected as wrong credentials', function () {
    $this->post(route('login.store'), ['email' => $this->fixture['A']->email, 'password' => "' OR '1'='1"])
        ->assertSessionHasErrors(['email' => 'These credentials do not match our records.']);

    $this->assertGuest();
});

test('TC02-03 SQL injection in the email is rejected by validation', function () {
    $this->post(route('login.store'), ['email' => "' OR 1=1 -- ", 'password' => 'password'])
        ->assertSessionHasErrors('email');

    $this->assertGuest();
});

test('TC02-04 a password sent as an array is rejected by validation, not a 500', function () {
    $this->post(route('login.store'), ['email' => $this->fixture['A']->email, 'password' => ['x']])
        ->assertRedirect()
        ->assertSessionHasErrors('password');

    $this->assertGuest();
});

test('TC02-05 a session id planted before login is replaced after login (session fixation)', function () {
    $plantedSessionId = Str::random(40);

    $this->withCookie(config('session.cookie'), $plantedSessionId)->get('/')->assertOk();
    expect(session()->getId())->toBe($plantedSessionId);

    $this->withCookie(config('session.cookie'), $plantedSessionId)
        ->post(route('login.store'), $this->credentials)
        ->assertRedirect(route('dashboard'));

    $this->assertAuthenticatedAs($this->fixture['A']);
    expect(session()->getId())->not->toBe($plantedSessionId);
});

test('TC02-06 the password is stored only as a bcrypt hash', function () {
    $storedPassword = DB::table('users')->where('id', $this->fixture['A']->id)->value('password');

    expect($storedPassword)->not->toBe('password')->toStartWith('$2y$');
    expect(Hash::check('password', $storedPassword))->toBeTrue();
});

describe('TC02-07 login CSRF', function () {
    beforeEach(fn () => enableCsrfProtection());

    test('a login without the CSRF token gets 419 and stays a guest', function (array $headers) {
        $this->withHeaders($headers)->post(route('login.store'), $this->credentials)->assertStatus(419);

        $this->assertGuest();
    })->with('forged requests');

    test('a login with the CSRF token of the session still works (control)', function () {
        $this->withSession(['_token' => 'login-form-token'])
            ->post(route('login.store'), [...$this->credentials, '_token' => 'login-form-token'])
            ->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($this->fixture['A']);
    });
});
