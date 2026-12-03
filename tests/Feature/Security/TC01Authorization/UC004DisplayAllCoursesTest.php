<?php

/**
 * TC01 Authorization, asset "Available Course" (UC004).
 * Spec: system-specification/test-case/TC01-authorization-test.md
 */
beforeEach(function () {
    $this->fixture = securityFixture();
});

test('TC01-03 a student views the open sections', function () {
    $this->actingAs($this->fixture['A'])
        ->get(route('sections.index'))
        ->assertOk()
        ->assertSee(['SEC-S01', 'SEC-S02', 'SEC-S03']);
});

test('TC01-04 a guest viewing the open sections is redirected to the login page', function () {
    $this->get(route('sections.index'))->assertRedirect('/');
});

test('TC01-05 the section list shows the lecturer name but no personal data', function () {
    $lecturer = $this->fixture['L1'];

    $this->actingAs($this->fixture['A'])
        ->get(route('sections.index'))
        ->assertOk()
        ->assertSee($lecturer->name)
        ->assertDontSee($lecturer->email)
        ->assertDontSee($lecturer->nidn)
        ->assertDontSee($this->fixture['B']->name);
});
