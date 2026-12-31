<?php

namespace YSiteKit\StructuredData;

use DateTimeInterface;

/**
 * A price: an event's ticket, a rental per day. $availability: InStock,
 * SoldOut, PreOrder, LimitedAvailability... $unit (a UN/CEFACT code: DAY,
 * WEE, MON, HUR) makes it a price per unit; $leaseOut marks a rental
 * (GoodRelations' LeaseOut business function).
 */
final class Offer extends Node
{
    public function __construct(
        public readonly int|float|string|null $price,
        public readonly ?string $currency = 'EUR',
        public readonly ?string $url = null,
        public readonly ?string $availability = null,
        public readonly DateTimeInterface|string|null $validFrom = null,
        public readonly ?string $name = null,
        public readonly ?string $unit = null,
        public readonly bool $leaseOut = false,
    ) {}

    protected function properties(): array
    {
        $price = $this->price === null || $this->price === '' ? null : (is_string($this->price) ? $this->price : (string) round((float) $this->price, 2));

        return [
            '@type' => 'Offer',
            'name' => $this->name,
            'price' => $price,
            'priceCurrency' => $this->currency,
            'priceSpecification' => $this->unit && $price !== null ? [
                '@type' => 'UnitPriceSpecification',
                'price' => $price,
                'priceCurrency' => $this->currency,
                'unitCode' => $this->unit,
            ] : null,
            'businessFunction' => $this->leaseOut ? 'http://purl.org/goodrelations/v1#LeaseOut' : null,
            'availability' => self::enum($this->availability),
            'validFrom' => self::date($this->validFrom),
            'url' => $this->url,
        ];
    }

    public function missing(): array
    {
        return self::empty(['price' => $this->price, 'priceCurrency' => $this->currency]);
    }
}
