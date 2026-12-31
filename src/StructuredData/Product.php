<?php

namespace YSiteKit\StructuredData;

/**
 * Something offered - a caravan for rent with its price per day
 * (new Offer(89, unit: 'DAY', leaseOut: true)). Google needs the name and
 * an offer (or reviews); each offer its price and currency.
 */
final class Product extends Node
{
    /**
     * @param  list<string>|string|null  $image
     * @param  Offer|list<Offer>|null  $offers
     */
    public function __construct(
        public readonly ?string $name,
        public readonly Offer|array|null $offers = null,
        public readonly ?string $description = null,
        public readonly array|string|null $image = null,
        public readonly ?string $url = null,
        public readonly Organization|string|null $brand = null,
        public readonly ?string $sku = null,
    ) {}

    /** @return list<Offer> */
    private function offerList(): array
    {
        return $this->offers === null ? [] : (is_array($this->offers) ? array_values($this->offers) : [$this->offers]);
    }

    protected function properties(): array
    {
        $offers = $this->offerList();

        return [
            '@type' => 'Product',
            'name' => $this->name,
            'description' => $this->description,
            'image' => $this->image === null ? null : (array) $this->image,
            'url' => $this->url,
            'sku' => $this->sku,
            'brand' => is_string($this->brand) ? ['@type' => 'Brand', 'name' => $this->brand] : $this->brand,
            'offers' => count($offers) === 1 ? $offers[0] : $offers,
        ];
    }

    public function missing(): array
    {
        $missing = self::empty(['name' => $this->name, 'offers' => $this->offerList()]);

        foreach ($this->offerList() as $offer) {
            foreach ($offer->missing() as $property) {
                $missing[] = "offers.{$property}";
            }
        }

        return $missing;
    }
}
