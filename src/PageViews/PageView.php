<?php

namespace YSiteKit\PageViews;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Expression;

/**
 * One visit (PageViewRecorder). The site's model extends it (its table,
 * factory, relations) and is named in page_views.model. The scopes:
 * humans() - people on a page that exists; robots(); errors() - the error
 * page (attemptedUrl kept); suspicious() - attack probes; real() - the
 * visits that count: people, not suspicious.
 */
class PageView extends Model
{
    use MassPrunable;

    protected $table = 'page_views';

    protected $fillable = [
        'user_id',
        'session_id',
        'page_key',
        'url',
        'attempted_url',
        'method',
        'ip',
        'visitor',
        'user_agent',
        'referrer',
        'accept_language',
        'country',
        'device_type',
        'browser',
        'browser_version',
        'platform',
        'platform_version',
        'robot',
        'status',
        'is_suspicious',
    ];

    /**
     * What's old (y-site-kit:prune): visits older than `page_views.keep_months`
     * (14) - the privacy policy says how long they're kept.
     */
    public function prunable(): Builder
    {
        return static::query()->where('created_at', '<', now()->subMonths((int) config('y-site-kit.page_views.keep_months', 14)));
    }

    /** An attack probe is marked as it's stored, however it's stored (the threats module). */
    protected static function booted(): void
    {
        static::creating(function (PageView $view): void {
            // Given on purpose (a factory, a test) - kept.
            if ($view->isDirty('is_suspicious')) {
                return;
            }

            $view->is_suspicious = PageViewRecorder::isSuspicious([
                'url' => null, 'attempted_url' => null, 'page_key' => null, ...$view->getAttributes(),
            ]);
        });
    }

    protected function casts(): array
    {
        return ['is_suspicious' => 'boolean'];
    }

    public function scopeReal(Builder $query): void
    {
        $query->humans()
            ->where('is_suspicious', false)
            ->where(fn (Builder $q) => $q->whereNull('page_key')->orWhere('page_key', 'not like', 'admin.%'))
            // Visits stored before the sign-in pages were skipped (PageViewRecorder::isSkipped).
            ->where(fn (Builder $q) => $q->whereNull('page_key')->orWhere(function (Builder $q) {
                foreach ((array) config('y-site-kit.page_views.skip_pages', ['auth.*']) as $pattern) {
                    $q->where('page_key', 'not like', str_replace('*', '%', $pattern));
                }
            }));
    }

    public function scopeSuspicious(Builder $query): void
    {
        $query->where('is_suspicious', true);
    }

    public function scopeHumans(Builder $query): void
    {
        $query
            ->where(fn (Builder $q) => $q->whereNull('robot')->orWhereIn('robot', ['', '0']))
            ->where(fn (Builder $q) => $q->whereNull('page_key')->orWhere('page_key', '!=', self::errorPage()));
    }

    public function scopeRobots(Builder $query): void
    {
        $query->whereNotNull('robot')->whereNotIn('robot', ['', '0']);
    }

    public function scopeErrors(Builder $query): void
    {
        $query->where('page_key', self::errorPage());
    }

    /**
     * What tells visitors apart in a count - COUNT(DISTINCT ...): the
     * `visitor` hash when the table has it (short addresses, ShortIp), the
     * address for rows stored before it; just the address without the column.
     */
    public static function visitorKey(?string $table = null): string
    {
        $prefix = $table !== null ? "{$table}." : '';

        return ShortIp::hasColumn($table ?? (new (ShortIp::model()))->getTable())
            ? "COALESCE({$prefix}visitor, {$prefix}ip)"
            : "{$prefix}ip";
    }

    /** The unique visitors among these visits (instead of distinct('ip')->count('ip')). */
    public static function countVisitors(Builder $visits): int
    {
        $table = $visits->getModel()->getTable();

        return (int) $visits->toBase()->distinct()->count(new Expression(self::visitorKey($table)));
    }

    public static function errorPage(): string
    {
        return (string) config('y-site-kit.page_views.error_page', 'web.error.index');
    }
}
