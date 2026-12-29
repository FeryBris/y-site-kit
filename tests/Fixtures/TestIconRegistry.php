<?php

namespace YSiteKit\Tests\Fixtures;

/** An icon registry for UiTextsTest: an unknown icon is dropped. */
class TestIconRegistry
{
    public static function payload(?array $icon): ?array
    {
        return ($icon['name'] ?? null) === 'unknown' ? null : [...$icon, 'svg' => "<svg>{$icon['name']}</svg>"];
    }
}
