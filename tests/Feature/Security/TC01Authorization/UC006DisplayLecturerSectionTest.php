<?php

/**
 * TC01 Authorization, assets "Taught Sections List" and "Students in a Section (Roster)" (UC006).
 * Spec: system-specification/test-case/TC01-authorization-test.md
 */
beforeEach(function () {
    $this->fixture = securityFixture();
});

describe('taught sections list', function () {
    test('TC01-30 a lecturer sees the sections they teach and not the others', function () {
        $this->actingAs($this->fixture['L1'])
            ->get(route('teaching.index'))
            ->assertOk()
            ->assertSee('SEC-S01')
            ->assertDontSee('SEC-S02');
    });

    test('TC01-31 a student gets 403 on the lecturer page', function () {
        $this->actingAs($this->fixture['A'])->get(route('teaching.index'))->assertForbidden();
    });

    test('TC01-32 a guest opening the lecturer page is redirected to the login page', function () {
        $this->get(route('teaching.index'))->assertRedirect('/');
    });
});

describe('section roster', function () {
    test('TC01-33 a lecturer sees the NIM and name of their students but not the email', function () {
        $student = $this->fixture['A'];

        $this->actingAs($this->fixture['L1'])
            ->get(route('teaching.show', $this->fixture['S1']))
            ->assertOk()
            ->assertSee([$student->nim, $student->name])
            ->assertDontSee($student->email);
    });

    test('TC01-34..36 a user who does not teach the section gets 403 on its roster', function (string $actor) {
        $this->actingAs($this->fixture[$actor])
            ->get(route('teaching.show', $this->fixture['S1']))
            ->assertForbidden();
    })->with([
        'TC01-34 another lecturer (IDOR)' => 'L2',
        'TC01-35 a student' => 'A',
        'TC01-36 an admin (least privilege)' => 'Admin',
    ]);

    test('TC01-37 a guest opening a roster is redirected to the login page', function () {
        $this->get(route('teaching.show', $this->fixture['S1']))->assertRedirect('/');
    });
});
