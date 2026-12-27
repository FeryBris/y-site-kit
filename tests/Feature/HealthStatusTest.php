<?php

use YSiteKit\Health\SiteStatus;
use YSiteKit\Health\StatusResponse;
use YSiteKit\Tests\Fixtures\TestSystemStatus;

beforeEach(fn () => config(['services.health_status.token' => 'hub-token']));

function kitStatus(?string $token = 'hub-token')
{
    return test()->withHeaders($token ? ['Authorization' => "Bearer {$token}"] : [])->getJson('/health/status');
}

it('does not exist without a token set, and needs the right one', function () {
    kitStatus()->assertOk();
    kitStatus('wrong')->assertUnauthorized();
    kitStatus(null)->assertUnauthorized();

    config(['services.health_status.token' => null]);
    kitStatus()->assertNotFound();
});

it('answers only the allowed IPs when HEALTH_STATUS_IPS is set - a 404 for the rest, even with the token', function () {
    config(['services.health_status.ips' => '203.0.113.7, 2001:db8::/32']);

    test()->withServerVariables(['REMOTE_ADDR' => '198.51.100.1']);
    kitStatus()->assertNotFound();

    test()->withServerVariables(['REMOTE_ADDR' => '203.0.113.7']);
    kitStatus()->assertOk();

    test()->withServerVariables(['REMOTE_ADDR' => '2001:db8::1']);
    kitStatus()->assertOk();
});

it('wraps the site\'s parts in the envelope the hub reads, the worst check as the status', function () {
    $answer = kitStatus()
        ->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonPath('version', StatusResponse::VERSION)
        ->assertJsonPath('app.name', 'Test')
        ->assertJsonPath('queue.failed', 1)
        ->assertJsonStructure(['features', 'kitVersion', 'generatedAt', 'durationMs', 'checks' => [['key', 'status', 'detail']]])
        ->json();

    // The failing part: null, its check an error - and the error wins.
    expect($answer['broken'])->toBeNull()
        ->and($answer['status'])->toBe('error')
        ->and($answer['checks'])->toContain(['key' => 'disk', 'status' => 'error', 'detail' => 'RuntimeException'])
        ->and($answer['checks'])->toContain(['key' => 'failedJobs', 'status' => 'warning', 'detail' => '1 failed'])
        ->and($answer['features'])->toContain('HLT')
        ->and($answer['features'])->toBe(collect($answer['features'])->sort()->values()->all());
});

it('ranks the checks: ok, then warning, then error', function () {
    expect((new StatusResponse)->status())->toBe('ok')
        ->and((new StatusResponse)->check('a', 'ok')->check('b', 'warning')->status())->toBe('warning')
        ->and((new StatusResponse)->check('a', 'error')->check('b', 'warning')->status())->toBe('error');
});

it('reads the site\'s state for its own pages, fresh each time, in the same shape', function () {
    $system = app(SiteStatus::class);
    $state = $system->read();

    expect($system)->toBeInstanceOf(TestSystemStatus::class)
        ->and($state['status'])->toBe('error')
        ->and($state['parts'])->toBe(['app' => ['name' => 'Test'], 'queue' => ['failed' => 1], 'broken' => null])
        ->and($state['checks'])->toHaveCount(3)
        ->and($system->read()['checks'])->toHaveCount(3)
        ->and($system->reads)->toBe(2);
});
