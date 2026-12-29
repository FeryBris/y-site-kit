<?php

namespace YSiteKit\Tests\Fixtures;

use RuntimeException;
use YSiteKit\Search\SearchProvider;
use YSiteKit\Search\SearchQuery;
use YSiteKit\Search\SearchResult;

/** A quick-search group for AdminSearchTest: titles matched with TextMatch, or 20 hits, or a failure. */
class TestSearchProvider implements SearchProvider
{
    public int $calls = 0;

    public ?int $limit = null;

    /** @param  list<string>  $titles */
    public function __construct(
        private string $key = 'articles',
        private ?string $permission = null,
        private array $titles = ['Workshop Žilina', 'Dieťa a hra', 'Leto v Žiline'],
        private bool $fails = false,
    ) {}

    public function key(): string
    {
        return $this->key;
    }

    public function label(): string
    {
        return ucfirst($this->key);
    }

    public function permission(): ?string
    {
        return $this->permission;
    }

    public function search(SearchQuery $query, int $limit): iterable
    {
        $this->calls++;
        $this->limit = $limit;

        if ($this->fails) {
            throw new RuntimeException('The search failed.');
        }

        foreach ($this->titles as $i => $title) {
            if ($query->matches($title)) {
                yield $i % 2 === 0
                    ? new SearchResult($title, "https://example.test/{$this->key}/{$i}", 'meta '.$i)
                    : ['title' => $title, 'url' => "https://example.test/{$this->key}/{$i}", 'meta' => 'meta '.$i];
            }
        }
    }
}
