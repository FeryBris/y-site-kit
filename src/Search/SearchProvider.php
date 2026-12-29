<?php

namespace YSiteKit\Search;

/**
 * One group of results in the admin's quick search (AdminSearch) - the site
 * lists its providers in `y-site-kit.search.providers` or adds them with
 * SearchProviders::add() from a service provider.
 */
interface SearchProvider
{
    /** The group's key in the answer (pages, articles, users ...); one provider per key. */
    public function key(): string;

    /** The group's title in the search window (Články, Používatelia ...). */
    public function label(): string;

    /**
     * Who sees the group: an admin route name - the page its results open -
     * checked with Access::allows() under the access module, else as a Gate
     * ability; null for everyone who may use the search (a provider that
     * checks each result itself, such as the admin pages, uses $query->user).
     */
    public function permission(): ?string;

    /**
     * The matches, best first; the search keeps the first $limit.
     *
     * @return iterable<SearchResult|array{title: string, url: string, subtitle?: string|null, meta?: string|null, type?: string|null}>
     */
    public function search(SearchQuery $query, int $limit): iterable;
}
