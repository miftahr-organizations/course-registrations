<?php

/**
 * TC03 Availability, UC003 Enroll Course (the hot spot). Door: POST /sections/{section}/enrollments.
 * Spec: system-specification/test-case/TC03-availability-test.md
 *
 * TC03-08 (a section lock held for a long time) needs a real MySQL lock and PHP-FPM workers,
 * so it runs against the Docker stack: tests/Stack/tc03-availability.sh
 */
beforeEach(function () {
    $this->fixture = securityFixture();
});

test('TC03-09 a student\'s auto-enroll script gets 429 after 20 enrollment requests per minute, and other students are not affected', function () {
    $this->actingAs($this->fixture['A']);
    for ($request = 1; $request <= 20; $request++) {
        expect($this->postJson(route('enrollments.store', $this->fixture['S11']))->getStatusCode())->toBeIn([201, 422]);
    }

    $this->postJson(route('enrollments.store', $this->fixture['S11']))
        ->assertTooManyRequests()
        ->assertHeader('Retry-After');

    $this->actingAs($this->fixture['B'])->get(route('dashboard'))->assertOk();
});

test('TC03-10 an enroll and drop loop gets 429 after 20 write requests per minute', function () {
    $this->actingAs($this->fixture['A']);
    for ($cycle = 1; $cycle <= 10; $cycle++) {
        $enrollmentId = $this->postJson(route('enrollments.store', $this->fixture['S11']))->assertCreated()->json('data.id');
        $this->deleteJson(route('enrollments.destroy', $enrollmentId))->assertOk();
    }

    $this->postJson(route('enrollments.store', $this->fixture['S11']))->assertTooManyRequests();
});

/**
 * RULE UNCLEAR (ask the supervisor): this test records what the app does TODAY.
 * There is no add/drop deadline and no waitlist, so seats held for weeks can be released
 * at the last minute. If a deadline or a waitlist is added, change this test first.
 */
test('TC03-11 a student can hold seats and drop them all at the end of registration (current behavior)', function () {
    $this->actingAs($this->fixture['A']);
    $heldEnrollmentIds = collect(['S3', 'S4', 'S11'])->map(
        fn (string $section) => $this->postJson(route('enrollments.store', $this->fixture[$section]))->assertCreated()->json('data.id'),
    );
    $this->travel(30)->days();

    $heldEnrollmentIds->each(fn (int $id) => $this->deleteJson(route('enrollments.destroy', $id))->assertOk());

    expect($this->fixture['S4']->enrolledCount())->toBe(0);
});

test('TC03-06 registration opens: 300 students rush one popular section')
    ->todo(note: 'Tier 3 (k6 load test on a dedicated machine): see the example script in TC03-availability-test.md');

test('TC03-07 registration opens: 500 students enroll in their own plan')
    ->todo(note: 'Tier 3 (k6 load test on a dedicated machine)');
