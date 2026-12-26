<?php

namespace YSiteKit\Console;

/** HEALTH_STATUS_TOKEN - the token for GET /health/status. */
class GenerateHealthStatusToken extends GenerateEnvToken
{
    protected $signature = 'health:token
        {--show : Only print a new token, don\'t change .env}
        {--force : Replace an existing token without asking}';

    protected $description = 'Set HEALTH_STATUS_TOKEN in .env - the token for GET /health/status';

    protected function envKey(): string
    {
        return 'HEALTH_STATUS_TOKEN';
    }

    protected function configKey(): string
    {
        return 'services.health_status.token';
    }

    protected function replaceWarning(): string
    {
        return 'The monitoring hub needs the new one then.';
    }

    protected function report(string $token): void
    {
        $this->components->info('HEALTH_STATUS_TOKEN set in .env. Use it in the monitoring hub:');
        $this->line($token);
    }
}
