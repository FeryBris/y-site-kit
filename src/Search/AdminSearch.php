<?php

namespace YSiteKit\Search;

use Illuminate\Support\Facades\Gate;
use Throwable;
use YSiteKit\Access\Access;
use YSiteKit\Modules;

/**
 * The admin's quick search (Ctrl+K), the `admin-search` module: runs the
 * providers (SearchProviders) the user may see, each for at most
 * `y-site-kit.search.per_provider` results, once the query has
 * `min_length` characters. The answer is the groups that found something,
 * key => results, in the providers' order. A provider that fails is
 * reported and left out - the rest still answer.
 */
final class AdminSearch
{
    public function __construct(private readonly SearchProviders $providers) {}

    /** @return array<string, list<array{title: string, url: string, subtitle: string|null, meta: string|null, type: string|null}>> */
    public function search(string|SearchQuery $query, mixed $user): array
    {
        $query = $query instanceof SearchQuery ? $query : SearchQuery::make($query, $user);

        if (! Modules::enabled(Modules::ADMIN_SEARCH) || ! $user || ! $query->isSearchable()) {
            return [];
        }

        $limit = max(1, (int) config('y-site-kit.search.per_provider', 6));
        $groups = [];

        foreach ($this->visible($user) as $key => $provider) {
            try {
                $results = [];
                foreach ($provider->search($query, $limit) as $result) {
                    $results[] = SearchResult::from($result, $key)->toArray();
                    if (count($results) >= $limit) {
                        break;
                    }
                }
            } catch (Throwable $e) {
                report($e);

                continue;
            }

            if ($results !== []) {
                $groups[$key] = $results;
            }
        }

        return $groups;
    }

    /** @return array<string, SearchProvider> the providers this user may see */
    public function visible(mixed $user): array
    {
        return array_filter($this->providers->all(), fn (SearchProvider $provider) => $this->allows($user, $provider));
    }

    /** @return array<string, string> key => label of the groups this user may see, for the search window's titles */
    public function labels(mixed $user): array
    {
        return array_map(fn (SearchProvider $provider) => $provider->label(), $this->visible($user));
    }

    public function allows(mixed $user, SearchProvider $provider): bool
    {
        if (! $user) {
            return false;
        }

        $permission = $provider->permission();

        if ($permission === null) {
            return true;
        }

        return Modules::enabled(Modules::ACCESS)
            ? Access::allows($user, $permission)
            : Gate::forUser($user)->allows($permission);
    }
}
