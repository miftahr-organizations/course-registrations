<?php

/**
 * TC01 Authorization, asset "Grade List + GPA (KHS)" (UC007).
 * Spec: system-specification/test-case/TC01-authorization-test.md
 */
beforeEach(function () {
    $this->fixture = securityFixture();
});

test('TC01-23 a student sees their own grades and not another student\'s', function () {
    $response = $this->actingAs($this->fixture['A'])->getJson(route('grades.index'));

    $response->assertOk();
    expect($response->json('data.*.id'))
        ->toContain($this->fixture['G1']->id)
        ->not->toContain($this->fixture['G2']->id);
});

test('TC01-24 a guest gets 401 on the grade list', function () {
    $this->getJson(route('grades.index'))->assertUnauthorized();
});
