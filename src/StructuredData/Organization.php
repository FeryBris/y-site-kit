<?php

namespace YSiteKit\StructuredData;

/**
 * The site's organisation (or an event's organizer, a rental's brand).
 * $id ("https://example.sk/#organization") lets other nodes point to it.
 */
final class Organization extends Node
{
    /** @param  list<string>  $sameAs  its profiles: Facebook, Instagram... */
    public function __construct(
        public readonly ?string $name,
        public readonly ?string $url = null,
        public readonly ?string $logo = null,
        public readonly array $sameAs = [],
        public readonly ?string $email = null,
        public readonly ?string $telephone = null,
        public readonly PostalAddress|string|null $address = null,
        public readonly ?string $id = null,
        public readonly string $type = 'Organization',
    ) {}

    protected function properties(): array
    {
        return [
            '@type' => $this->type,
            '@id' => $this->id,
            'name' => $this->name,
            'url' => $this->url,
            'logo' => $this->logo,
            'email' => $this->email,
            'telephone' => $this->telephone,
            'address' => $this->address,
            'sameAs' => array_values($this->sameAs),
        ];
    }

    public function missing(): array
    {
        return self::empty(['name' => $this->name]);
    }
}
