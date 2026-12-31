<?php

namespace YSiteKit\WebVitals;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The numbers for an admin page: p75, the number of values and the rating
 * (good / needs-improvement / poor) per page and metric, for a period and
 * a device (null = both), and a page's p75 per day.
 */
final class WebVitalsReport
{
    public function __construct(
        private readonly CarbonInterface $from,
        private readonly CarbonInterface $to,
        private readonly ?string $device = null,
    ) {}

    public static function lastDays(int $days = 28, ?string $device = null): self
    {
        return new self(now()->subDays($days - 1)->startOfDay(), now()->endOfDay(), $device);
    }

    /**
     * Every page with values, the most measured first.
     *
     * @return Collection<int, array{page: string, samples: int, metrics: array<string, array{p75: ?float, samples: int, rating: ?string}>}>
     */
    public function pages(): Collection
    {
        return $this->rows()->groupBy('page')
            ->map(function (Collection $rows, string $page) {
                $metrics = self::metrics($rows);

                return ['page' => $page, 'samples' => max(array_column($metrics, 'samples')), 'metrics' => $metrics];
            })
            ->sortByDesc('samples')
            ->values();
    }

    /** @return array<string, array{p75: ?float, samples: int, rating: ?string}> the whole site's */
    public function site(): array
    {
        return self::metrics($this->rows());
    }

    /** @return array<string, array{p75: ?float, samples: int, rating: ?string}> */
    public function page(string $page): array
    {
        return self::metrics($this->rows($page));
    }

    /**
     * A page's (or the site's) p75 of one metric per day, the days without values left out.
     *
     * @return list<array{date: string, p75: ?float, samples: int}>
     */
    public function daily(string $metric, ?string $page = null): array
    {
        return $this->rows($page)->where('metric', $metric)->groupBy('date')
            ->map(fn (Collection $rows, string $date) => [
                'date' => $date,
                'p75' => Metric::percentile($metric, self::buckets($rows)),
                'samples' => (int) $rows->sum('hits'),
            ])
            ->sortKeys()
            ->values()
            ->all();
    }

    /** @return array<string, array{p75: ?float, samples: int, rating: ?string}> */
    private static function metrics(Collection $rows): array
    {
        $metrics = [];
        foreach (Metric::all() as $metric) {
            $buckets = self::buckets($rows->where('metric', $metric));
            $p75 = Metric::percentile($metric, $buckets);
            $metrics[$metric] = ['p75' => $p75, 'samples' => array_sum($buckets), 'rating' => Metric::rating($metric, $p75)];
        }

        return $metrics;
    }

    /** @return array<int, int> */
    private static function buckets(Collection $rows): array
    {
        return $rows->groupBy('bucket')->map(fn (Collection $group) => (int) $group->sum('hits'))->all();
    }

    private function rows(?string $page = null): Collection
    {
        return WebVital::query()
            ->whereBetween('date', [$this->from->toDateString(), $this->to->toDateString()])
            ->when($this->device, fn (Builder $q) => $q->where('device', $this->device))
            ->when($page, fn (Builder $q) => $q->where('page', $page))
            ->selectRaw('date, page, metric, bucket, SUM(hits) as hits')
            ->groupBy('date', 'page', 'metric', 'bucket')
            ->toBase()
            ->get()
            ->map(fn ($row) => ['date' => substr((string) $row->date, 0, 10), 'page' => (string) $row->page, 'metric' => (string) $row->metric, 'bucket' => (int) $row->bucket, 'hits' => (int) $row->hits]);
    }
}
