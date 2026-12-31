<?php

namespace YSiteKit\StructuredData;

/** A person: an event's organizer or performer, a lecturer. */
final class Person extends Node
{
    public function __construct(
        public readonly ?string $name,
        public readonly ?string $url = null,
    ) {}

    protected function properties(): array
    {
        return ['@type' => 'Person', 'name' => $this->name, 'url' => $this->url];
    }

    public function missing(): array
    {
        return self::empty(['name' => $this->name]);
    }
}
