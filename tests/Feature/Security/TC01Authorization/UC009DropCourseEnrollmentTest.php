<?php

/**
 * TC01 Authorization, asset "Drop Course" (UC009).
 * Spec: system-specification/test-case/TC01-authorization-test.md
 */
beforeEach(function () {
    $this->fixture = securityFixture();
});

test('TC01-18 a student drops their own enrollment', function () {
    $this->actingAs($this->fixture['A'])
        ->deleteJson(route('enrollments.destroy', $this->fixture['E1']))
        ->assertOk();

    $this->assertDatabaseHas('enrollments', ['id' => $this->fixture['E1']->id, 'status' => 'dropped']);
});

test('TC01-19..21 a user who does not own the enrollment gets 403 and it stays enrolled', function (string $actor) {
    $this->actingAs($this->fixture[$actor])
        ->deleteJson(route('enrollments.destroy', $this->fixture['E1']))
        ->assertForbidden();

    $this->assertDatabaseHas('enrollments', ['id' => $this->fixture['E1']->id, 'status' => 'enrolled']);
})->with([
    'TC01-19 another student (IDOR)' => 'B',
    'TC01-20 the section lecturer' => 'L1',
    'TC01-21 an admin (least privilege)' => 'Admin',
]);

test('TC01-22 a guest gets 401 when dropping and the enrollment stays enrolled', function () {
    $this->deleteJson(route('enrollments.destroy', $this->fixture['E1']))->assertUnauthorized();

    $this->assertDatabaseHas('enrollments', ['id' => $this->fixture['E1']->id, 'status' => 'enrolled']);
});
