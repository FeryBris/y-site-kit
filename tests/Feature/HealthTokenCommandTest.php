<?php

beforeEach(function () {
    $this->env = sys_get_temp_dir().'/kit-env-'.uniqid();
    mkdir($this->env);
    file_put_contents($this->env.'/.env', "APP_NAME=Test\n");
    $this->app->useEnvironmentPath($this->env);
});

afterEach(fn () => exec('rm -rf '.escapeshellarg($this->env)));

it('writes HEALTH_STATUS_TOKEN into .env and asks before replacing it', function () {
    $this->artisan('health:token')->assertSuccessful();

    $env = file_get_contents($this->env.'/.env');
    expect($env)->toMatch('/^HEALTH_STATUS_TOKEN=[A-Za-z0-9]{64}$/m')
        ->and(config('services.health_status.token'))->toHaveLength(64);

    $this->artisan('health:token')->expectsConfirmation(
        'HEALTH_STATUS_TOKEN is already set. Replace it? The monitoring hub needs the new one then.', 'no'
    )->assertFailed();
    expect(file_get_contents($this->env.'/.env'))->toBe($env);

    $this->artisan('health:token --force')->assertSuccessful();
    expect(file_get_contents($this->env.'/.env'))->not->toBe($env)
        ->and(substr_count(file_get_contents($this->env.'/.env'), 'HEALTH_STATUS_TOKEN='))->toBe(1);
});

it('only prints a token with --show', function () {
    $this->artisan('health:token --show')->assertSuccessful();

    expect(file_get_contents($this->env.'/.env'))->toBe("APP_NAME=Test\n");
});

it('fills an empty HEALTH_STATUS_TOKEN= line in place, the other lines in their order', function () {
    file_put_contents($this->env.'/.env', "CRON_TIME_BUDGET=15\nHEALTH_STATUS_TOKEN=\nMAIL_LOG_RETENTION_MONTHS=12\n");

    $this->artisan('health:token')->assertSuccessful();

    expect(file_get_contents($this->env.'/.env'))->toMatch('/^CRON_TIME_BUDGET=15\nHEALTH_STATUS_TOKEN=[A-Za-z0-9]{64}\nMAIL_LOG_RETENTION_MONTHS=12\n$/');
});
