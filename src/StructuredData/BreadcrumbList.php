<?php

namespace YSiteKit\StructuredData;

/**
 * The page's place in the site: [name => url, ...] from the home page
 * down (the current page's url may be null). Positions are counted.
 */
final class BreadcrumbList extends Node
{
    /** @var list<array{name: string, url: ?string}> */
    public readonly array $items;

    /** @param  array<string, ?string>|list<array{name: string, url: ?string}>  $items */
    public function __construct(array $items)
    {
        $list = [];
        foreach ($items as $name => $url) {
            $list[] = is_array($url) ? ['name' => (string) ($url['name'] ?? ''), 'url' => $url['url'] ?? null] : ['name' => (string) $name, 'url' => $url];
        }

        $this->items = array_values(array_filter($list, fn (array $item) => trim($item['name']) !== ''));
    }

    protected function properties(): array
    {
        return [
            '@type' => 'BreadcrumbList',
            'itemListElement' => array_map(fn (array $item, int $index) => [
                '@type' => 'ListItem',
                'position' => $index + 1,
                'name' => $item['name'],
                'item' => $item['url'],
            ], $this->items, array_keys($this->items)),
        ];
    }

    /** Google: at least two items, each with a name, all but the last with its url. */
    public function missing(): array
    {
        if (count($this->items) < 2) {
            return ['itemListElement'];
        }

        foreach (array_slice($this->items, 0, -1) as $item) {
            if (! $item['url']) {
                return ['itemListElement.item'];
            }
        }

        return [];
    }
}
