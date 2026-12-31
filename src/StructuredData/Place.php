<?php

namespace YSiteKit\StructuredData;

/** Where an event happens - Google needs its address (a PostalAddress or the address as one line). */
final class Place extends Node
{
    public function __construct(
        public readonly ?string $name,
        public readonly PostalAddress|string|null $address = null,
        public readonly ?string $url = null,
    ) {}

    protected function properties(): array
    {
        return ['@type' => 'Place', 'name' => $this->name, 'address' => $this->address, 'url' => $this->url];
    }

    public function missing(): array
    {
        return self::empty(['address' => $this->address]);
    }
}
