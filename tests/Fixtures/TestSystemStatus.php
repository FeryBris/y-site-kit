<?php

namespace YSiteKit\Tests\Fixtures;

use RuntimeException;
use YSiteKit\Health\SiteStatus;

/** A site's SystemStatus, as the projects write it. */
class TestSystemStatus extends SiteStatus
{
    public int $reads = 0;

    protected function collect(): void
    {
        $this->reads++;
        $this->check('debug', 'ok');
        $this->part('app', 'app', fn () => ['name' => 'Test']);
        $this->part('queue', 'queue', fn () => $this->queue());
        $this->part('broken', 'disk', fn () => throw new RuntimeException('no disk'));
    }

    private function queue(): array
    {
        $this->check('failedJobs', 'warning', '1 failed');

        return ['failed' => 1];
    }
}
