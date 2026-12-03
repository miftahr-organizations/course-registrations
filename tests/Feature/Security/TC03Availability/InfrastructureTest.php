<?php

use Illuminate\Support\Facades\DB;

/**
 * TC03 Availability, infrastructure (nginx -> PHP-FPM -> MySQL).
 * Spec: system-specification/test-case/TC03-availability-test.md
 *
 * TC03-19 (huge body), TC03-20 and TC03-21 (MySQL down and back) run against the Docker
 * stack: tests/Stack/tc03-availability.sh. Here only the health check logic is tested.
 */
test('TC03-20 the health check reports down when the database does not answer', function () {
    config(['app.debug' => false]);
    DB::partialMock()->shouldReceive('select')->andThrow(new RuntimeException('SQLSTATE[HY000] [2002] Connection refused'));

    $this->getJson('/up')
        ->assertInternalServerError()
        ->assertJsonPath('status', 'down');
});

test('TC03-20 the health check reports up when the database answers (control)', function () {
    $this->getJson('/up')->assertOk()->assertJsonPath('status', 'up');
});

test('TC03-17 Slowloris (slow headers) does not starve the canary')
    ->todo(note: 'Tier 3: slowhttptest -c 1000 -H -i 10 -r 200 -l 120 -u http://localhost:8000/');

test('TC03-18 slow body (R.U.D.Y.) does not starve the canary')
    ->todo(note: 'Tier 3: slowhttptest -c 1000 -B -i 10 -r 200 -l 120 -u http://localhost:8000/login');

test('TC03-22 logs rotate and production logs warnings and above only')
    ->todo(note: 'Manual config review of the production .env: LOG_STACK=daily, LOG_DAILY_DAYS=14, LOG_LEVEL=warning');

/**
 * RULE UNCLEAR (ask the supervisor): today there is no backup job at all, only the
 * mysql-data Docker volume, so there is no current behavior to record yet.
 */
test('TC03-23 backup and restore drill within the RTO')
    ->todo(note: 'Rule unclear: decide RPO/RTO and who runs the backup, then run the drill from the TC03 spec');
