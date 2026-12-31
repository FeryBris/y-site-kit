<?php

namespace YSiteKit\PageViews;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * Návštevnosť's filters (from scapt): the period - today, the last 7 / 30
 * days, the last year, or a month back to the first visit kept - the device,
 * the page and the country (when the site keeps countries, VisitCountry).
 * Read from the address, applied onto a visits query, and the period's chart
 * (per day, per month for the year).
 *
 * The periods are whole days with today the last one, so the chart's columns
 * add up to the numbers. The address's names and values are the kit's
 * Slovak ones (?obdobie=30&zariadenie=mobile&stranka=web.home.index&krajina=SK),
 * a site may rename them in page_views.filters; the labels come from the
 * kit's lang (sk, cs, en) in the app's locale.
 */
final class VisitFilters
{
    /** The kit's names of the periods (a month is "2026-12"). */
    public const PERIODS = ['today', '7d', '30d', 'year'];

    public const DEVICES = ['desktop', 'mobile', 'tablet'];

    /** The address's names of the filters, unless page_views.filters.query renames them. */
    public const QUERY = ['period' => 'obdobie', 'device' => 'zariadenie', 'page' => 'stranka', 'country' => 'krajina'];

    /** A period's value in the address, unless page_views.filters.periods renames it. */
    public const PERIOD_VALUES = ['today' => 'dnes', '7d' => '7', '30d' => '30', 'year' => 'rok'];

    /** Each is the address's value, or '' for none (the whole time, every device...). */
    public function __construct(
        public readonly string $period = '',
        public readonly string $device = '',
        public readonly string $page = '',
        public readonly string $country = '',
    ) {}

    /**
     * The filters from the address; a value not among the choices is left out.
     *
     * @param  array<string, string>|null  $periods  the periods to choose from (periods()), null for all of them
     * @param  string  $defaultPeriod  without a period in the address ('' - the whole time)
     */
    public static function fromRequest(Request $request, ?array $periods = null, string $defaultPeriod = ''): self
    {
        $value = function (string $filter) use ($request): string {
            $value = $request->query(self::queryName($filter));

            return is_string($value) ? trim($value) : '';
        };

        $period = $value('period');
        $page = $value('page');
        $country = strtoupper($value('country'));

        return new self(
            period: array_key_exists($period, $periods ?? self::periods()) ? $period : $defaultPeriod,
            device: in_array($value('device'), self::DEVICES, true) ? $value('device') : '',
            // A page the visits have (pages() names them for the choice).
            page: $page !== '' && strlen($page) <= 255 && PageView::query()->real()->where('page_key', $page)->exists() ? $page : '',
            country: VisitCountry::isEnabled() && preg_match('/^[A-Z]{2}$/', $country) ? $country : '',
        );
    }

    /** The same filters with another period ('' - the whole time). */
    public function withPeriod(string $period): self
    {
        return new self($period, $this->device, $this->page, $this->country);
    }

    /** Narrows the visits to the filters (the period only with $withPeriod). */
    public function apply(Builder $query, bool $withPeriod = true): Builder
    {
        $column = fn (string $name) => $query->qualifyColumn($name);

        return $query
            ->when($withPeriod && $this->period !== '', fn (Builder $q) => $q->whereBetween($column('created_at'), self::range($this->period)))
            ->when($this->device !== '', fn (Builder $q) => $q->where($column('device_type'), $this->device))
            ->when($this->page !== '', fn (Builder $q) => $q->where($column('page_key'), $this->page))
            ->when($this->country !== '' && VisitCountry::isEnabled(), fn (Builder $q) => $q->where($column('country'), $this->country));
    }

    /** @return array{period: string, device: string, page: string, country: string} */
    public function toArray(): array
    {
        return ['period' => $this->period, 'device' => $this->device, 'page' => $this->page, 'country' => $this->country];
    }

    /** The filters set, as the address has them - for a link keeping them. */
    public function query(): array
    {
        return collect($this->toArray())
            ->filter(fn (string $value) => $value !== '')
            ->mapWithKeys(fn (string $value, string $filter) => [self::queryName($filter) => $value])
            ->all();
    }

    /** How many filters are set besides the period. */
    public function activeCount(): int
    {
        return count(array_filter([$this->device, $this->page, $this->country], fn (string $value) => $value !== ''));
    }

    /** 'period', 'device', 'page' or 'country' -> its name in the address. */
    public static function queryName(string $filter): string
    {
        return (string) (config("y-site-kit.page_views.filters.query.{$filter}") ?? self::QUERY[$filter]);
    }

    /** A kit period ('today', '7d', '30d', 'year') -> its value in the address. */
    public static function periodValue(string $period): string
    {
        return (string) (config("y-site-kit.page_views.filters.periods.{$period}") ?? self::PERIOD_VALUES[$period]);
    }

    /**
     * The periods to choose from, value => label: today, 7 and 30 days, the year,
     * then the months from this one back to the first visit ("2026-12" => "december 2026").
     *
     * @param  Builder|null  $visits  whose first visit the months go back to (the real visits by default)
     * @return array<string, string>
     */
    public static function periods(bool $withToday = true, bool $withMonths = true, ?Builder $visits = null): array
    {
        $periods = [];
        foreach (self::PERIODS as $period) {
            if ($period !== 'today' || $withToday) {
                $periods[self::periodValue($period)] = __("y-site-kit::page-views.periods.{$period}");
            }
        }

        return $withMonths ? $periods + self::months($visits) : $periods;
    }

    /** @return array<string, string> "2026-12" => "december 2026", newest first */
    public static function months(?Builder $visits = null): array
    {
        $first = ($visits ?? PageView::query()->real())->min('created_at');
        $month = CarbonImmutable::now()->locale(app()->getLocale())->startOfMonth();
        $last = $first ? CarbonImmutable::parse($first)->startOfMonth() : $month;

        for ($months = []; $month >= $last; $month = $month->subMonth()) {
            $months[$month->format('Y-m')] = $month->translatedFormat('F Y');
        }

        return $months;
    }

    /** @return array<string, string> 'desktop' => 'Počítač'... */
    public static function devices(): array
    {
        return collect(self::DEVICES)->mapWithKeys(fn (string $device) => [$device => __("y-site-kit::page-views.devices.{$device}")])->all();
    }

    /**
     * The pages the visits have, by title.
     *
     * @param  callable(string): ?string|null  $title  a page key's title (the key itself without one)
     * @return array<string, string>
     */
    public static function pages(?callable $title = null, ?Builder $visits = null): array
    {
        return ($visits ?? PageView::query()->real())->whereNotNull('page_key')->distinct()->pluck('page_key')
            ->mapWithKeys(fn (string $key) => [$key => ($title ? $title($key) : null) ?: $key])
            ->pipe(fn ($names) => self::byName($names->all()));
    }

    /** @return array<string, string> the countries the visits have, 'SK' => 'Slovensko', by name; [] when the site keeps none */
    public static function countries(?Builder $visits = null): array
    {
        if (! VisitCountry::isEnabled()) {
            return [];
        }

        return ($visits ?? PageView::query()->real())->whereNotNull('country')->distinct()->pluck('country')
            ->mapWithKeys(fn (string $code) => [$code => self::countryName($code)])
            ->pipe(fn ($names) => self::byName($names->all()));
    }

    /** 'CZ' -> 'Česko' in the app's language (the code without the intl extension). */
    public static function countryName(string $code): string
    {
        return class_exists(\Locale::class) ? (\Locale::getDisplayRegion('-'.$code, app()->getLocale()) ?: $code) : $code;
    }

    /**
     * value => label as a list for a select.
     *
     * @param  array<string, string>  $options
     * @return list<array{value: string, label: string}>
     */
    public static function options(array $options): array
    {
        return collect($options)->map(fn ($label, $value) => ['value' => (string) $value, 'label' => (string) $label])->values()->all();
    }

    /**
     * A period's first and last moment - whole days, today the last one.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public static function range(string $period): array
    {
        $today = CarbonImmutable::today();

        return match (self::kitPeriod($period)) {
            'today' => [$today, $today->endOfDay()],
            '7d' => [$today->subDays(6), $today->endOfDay()],
            '30d' => [$today->subDays(29), $today->endOfDay()],
            'year' => [$today->startOfMonth()->subMonths(11), $today->endOfDay()],
            default => preg_match('/^\d{4}-\d{2}$/', $period)
                ? [
                    CarbonImmutable::createFromFormat('!Y-m', $period),
                    CarbonImmutable::createFromFormat('!Y-m', $period)->endOfMonth()->min($today->endOfDay()),
                ]
                // The whole time: from the first visit kept.
                : [CarbonImmutable::parse(PageView::query()->min('created_at') ?? $today)->startOfDay(), $today->endOfDay()],
        };
    }

    /** Whether the period's chart has a column per month (the year), not per day. */
    public static function isByMonth(string $period): bool
    {
        return self::kitPeriod($period) === 'year';
    }

    /**
     * The period's columns, oldest first, the empty ones too: days, or months for the
     * year. The visits' other filters are the caller's.
     *
     * @return list<array{date: string, label: string, title: string, views: int, visitors: int}>
     */
    public static function chart(Builder $visits, string $period): array
    {
        [$from, $to] = self::range($period);
        $isByMonth = self::isByMonth($period);
        $createdAt = $visits->qualifyColumn('created_at');
        // "2026-12" or "2026-12-19" - the start of the date's text, in MySQL and SQLite alike.
        $length = $isByMonth ? 7 : 10;
        $from = $from->locale(app()->getLocale());
        $visitor = PageView::visitorKey($visits->getModel()->getTable());

        $rows = $visits->whereBetween($createdAt, [$from, $to])
            ->selectRaw("SUBSTR({$createdAt}, 1, {$length}) as date, COUNT(*) as views, COUNT(DISTINCT {$visitor}) as visitors")
            ->groupBy('date')
            ->toBase()
            ->get()
            ->keyBy('date');

        for ($columns = [], $at = $from; $at <= $to; $at = $isByMonth ? $at->addMonth() : $at->addDay()) {
            $date = $at->format($isByMonth ? 'Y-m' : 'Y-m-d');
            $columns[] = [
                'date' => $date,
                'label' => $isByMonth ? $at->translatedFormat('M') : $at->format('j'),
                'title' => $isByMonth ? $at->translatedFormat('F Y') : $at->translatedFormat(__('y-site-kit::page-views.day_format')),
                'views' => (int) ($rows[$date]->views ?? 0),
                'visitors' => (int) ($rows[$date]->visitors ?? 0),
            ];
        }

        return $columns;
    }

    /** Sorted by name in the app's language ("Česko" before "Slovensko"). */
    private static function byName(array $names): array
    {
        class_exists(\Collator::class) ? (new \Collator(app()->getLocale()))->asort($names) : asort($names, SORT_NATURAL | SORT_FLAG_CASE);

        return $names;
    }

    /** The address's value -> the kit's period ('today'...), or null for a month / none. */
    private static function kitPeriod(string $period): ?string
    {
        foreach (self::PERIODS as $kit) {
            if (self::periodValue($kit) === $period) {
                return $kit;
            }
        }

        return null;
    }
}
