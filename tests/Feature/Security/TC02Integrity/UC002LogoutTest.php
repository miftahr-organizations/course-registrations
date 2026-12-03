<?php

use Illuminate\Support\Facades\Auth;

/**
 * TC02 Integrity, UC002 Logout. Door: POST /logout.
 * Spec: system-specification/test-case/TC02-integrity-test.md
 *
 * TC02-08 (replay the old session cookie) needs the real database session driver and
 * real cookies, so it runs against the Docker stack: tests/Stack/tc02-session.sh
 */
beforeEach(function () {
    $this->fixture = securityFixture();
    $this->credentials = ['email' => $this->fixture['A']->email, 'password' => 'password'];
});

/**
 * Start the next request like a new browser tab that only has the cookies it sends:
 * no logged-in user cached in the guard and nothing left in the session.
 */
function forgetLoginState(): void
{
    Auth::forgetGuards();
    session()->flush();
}

test('TC02-09 the old remember-me cookie no longer logs in after logout', function () {
    $recallerName = Auth::guard()->getRecallerName();
    $rememberCookie = $this->post(route('login.store'), [...$this->credentials, 'remember' => '1'])
        ->getCookie($recallerName)
        ->getValue();
    $tokenBeforeLogout = $this->fixture['A']->fresh()->remember_token;
    forgetLoginState();
    $this->withCookie($recallerName, $rememberCookie)->get(route('dashboard'))->assertOk();

    $this->post(route('logout'))->assertRedirect('/');

    expect($this->fixture['A']->fresh()->remember_token)->not->toBe($tokenBeforeLogout);
    forgetLoginState();
    $this->withCookie($recallerName, $rememberCookie)->get(route('dashboard'))->assertRedirect('/');
    $this->assertGuest();
});

test('TC02-10 a CSRF token from before logout is rejected after logging in again', function () {
    enableCsrfProtection();
    $oldToken = 'token-before-logout';
    $this->actingAs($this->fixture['A'])
        ->withSession(['_token' => $oldToken])
        ->post(route('logout'), ['_token' => $oldToken])
        ->assertRedirect('/');
    $this->post(route('login.store'), [...$this->credentials, '_token' => session()->token()])
        ->assertRedirect(route('dashboard'));

    $this->postJson(route('enrollments.store', $this->fixture['S3']), ['_token' => $oldToken])->assertStatus(419);

    $this->assertDatabaseMissing('enrollments', [
        'student_id' => $this->fixture['A']->id,
        'course_section_id' => $this->fixture['S3']->id,
    ]);
});

test('TC02-11 logout through GET is refused and the user stays logged in', function () {
    $status = $this->actingAs($this->fixture['A'])->get('/logout')->getStatusCode();

    expect($status)->toBeIn([404, 405]);
    $this->assertAuthenticatedAs($this->fixture['A']);
});

test('TC02-12 a logout without the CSRF token gets 419 and the user stays logged in', function (array $headers) {
    enableCsrfProtection();

    $this->actingAs($this->fixture['A'])->withHeaders($headers)->post(route('logout'))->assertStatus(419);

    $this->assertAuthenticatedAs($this->fixture['A']);
})->with('forged requests');
