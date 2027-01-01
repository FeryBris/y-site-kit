<?php

namespace YSiteKit\Features;

/** The stored switches, read once per request or queued job (a scoped instance). */
final class FeatureStore
{
    /** @var array<string, bool>|null */
    public ?array $rows = null;

    public bool $loading = false;
}
