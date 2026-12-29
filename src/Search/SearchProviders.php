<?php

namespace YSiteKit\Search;

use InvalidArgumentException;

/**
 * The quick search's groups, in the order they show: the classes in
 * `y-site-kit.search.providers`, then those a service provider adds
 * (app(SearchProviders::class)->add(...)). A provider with a key already
 * listed takes that one's place - a site replaces a shared group so.
 */
final class SearchProviders
{
    /** @var list<class-string<SearchProvider>|SearchProvider> */
    private array $added = [];

    /** @param  class-string<SearchProvider>|SearchProvider  ...$providers */
    public function add(string|SearchProvider ...$providers): self
    {
        array_push($this->added, ...$providers);

        return $this;
    }

    /** @return array<string, SearchProvider> key => provider */
    public function all(): array
    {
        $providers = [];

        foreach ([...array_values((array) config('y-site-kit.search.providers', [])), ...$this->added] as $provider) {
            $provider = is_string($provider) ? app($provider) : $provider;

            if (! $provider instanceof SearchProvider) {
                throw new InvalidArgumentException(get_debug_type($provider).' is not a '.SearchProvider::class.'.');
            }

            $providers[$provider->key()] = $provider;
        }

        return $providers;
    }
}
