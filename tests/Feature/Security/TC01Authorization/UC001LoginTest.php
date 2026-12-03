<?php

/**
 * TC01 Authorization, asset "Dashboard" (the landing page after UC001 Login).
 * Spec: system-specification/test-case/TC01-authorization-test.md
 */
beforeEach(function () {
    $this->fixture = securityFixture();
});

test('TC01-01 a student opens the dashboard and sees the student menu', function () {
    $this->actingAs($this->fixture['A'])
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSee('My enrollments (KRS)');
});

test('TC01-02 a guest opening the dashboard is redirected to the login page', function () {
    $this->get(route('dashboard'))->assertRedirect('/');
});
