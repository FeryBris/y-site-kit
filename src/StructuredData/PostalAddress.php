<?php

namespace YSiteKit\StructuredData;

/** An address: street, town, postal code, country (ISO code: SK, CZ). */
final class PostalAddress extends Node
{
    public function __construct(
        public readonly ?string $street = null,
        public readonly ?string $locality = null,
        public readonly ?string $postalCode = null,
        public readonly ?string $country = null,
        public readonly ?string $region = null,
    ) {}

    protected function properties(): array
    {
        return [
            '@type' => 'PostalAddress',
            'streetAddress' => $this->street,
            'addressLocality' => $this->locality,
            'postalCode' => $this->postalCode,
            'addressRegion' => $this->region,
            'addressCountry' => $this->country,
        ];
    }
}
