<?php

namespace YSiteKit\StructuredData;

/** An online event's place: the address where it's watched or joined. */
final class VirtualLocation extends Node
{
    public function __construct(public readonly ?string $url) {}

    protected function properties(): array
    {
        return ['@type' => 'VirtualLocation', 'url' => $this->url];
    }

    public function missing(): array
    {
        return self::empty(['url' => $this->url]);
    }
}
