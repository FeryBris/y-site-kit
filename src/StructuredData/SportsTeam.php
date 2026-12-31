<?php

namespace YSiteKit\StructuredData;

/** A team in a match. */
final class SportsTeam extends Node
{
    public function __construct(
        public readonly ?string $name,
        public readonly ?string $url = null,
        public readonly ?string $logo = null,
    ) {}

    protected function properties(): array
    {
        return ['@type' => 'SportsTeam', 'name' => $this->name, 'url' => $this->url, 'logo' => $this->logo];
    }

    public function missing(): array
    {
        return self::empty(['name' => $this->name]);
    }
}
