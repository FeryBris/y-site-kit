<?php

namespace YSiteKit\StructuredData;

use DateTimeInterface;
use Illuminate\Support\Carbon;
use JsonSerializable;

/**
 * A schema.org node for JSON-LD (rich results). toJsonLd() gives the array
 * - empty values left out, nested nodes without their own @context - for
 * the site's Seo::graph() / jsonLd prop or JsonLd::script(); missing() lists
 * the properties Google's rich results require that are empty, so a test
 * or the admin can say why a page shows no rich result.
 */
abstract class Node implements JsonSerializable
{
    /** @return array<string, mixed> The node's properties (@type included), nulls allowed. */
    abstract protected function properties(): array;

    /** @return list<string> Google's required properties that are empty. */
    public function missing(): array
    {
        return [];
    }

    public function isComplete(): bool
    {
        return $this->missing() === [];
    }

    /** @return array<string, mixed> */
    public function toJsonLd(bool $context = true): array
    {
        $data = self::clean($this->properties());

        return $context ? ['@context' => 'https://schema.org', ...$data] : $data;
    }

    public function jsonSerialize(): array
    {
        return $this->toJsonLd();
    }

    /** Nested nodes as plain arrays without @context, nulls / empty strings / empty lists dropped. */
    protected static function clean(array $data): array
    {
        $clean = [];

        foreach ($data as $key => $value) {
            if ($value instanceof Node) {
                $value = $value->toJsonLd(false);
            } elseif (is_array($value)) {
                $value = self::clean($value);
            }

            if ($value === null || $value === '' || $value === []) {
                continue;
            }

            $clean[$key] = $value;
        }

        return array_is_list($data) ? array_values($clean) : $clean;
    }

    /** An ISO 8601 date-time with its offset (app.timezone for a string); a plain "2027-05-01" stays a date. */
    protected static function date(DateTimeInterface|string|null $date): ?string
    {
        if ($date === null || $date === '') {
            return null;
        }

        if (is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return $date;
        }

        // A string is the site's local time; a date object keeps its own zone.
        return (is_string($date) ? Carbon::parse($date, (string) config('app.timezone', 'UTC')) : Carbon::instance($date))->toIso8601String();
    }

    /** "InStock" / "https://schema.org/InStock" -> the full URL schema.org enumerations use. */
    protected static function enum(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return str_starts_with($value, 'http') ? $value : 'https://schema.org/'.$value;
    }

    /** @param  array<string, mixed>  $values */
    protected static function empty(array $values): array
    {
        return array_keys(array_filter($values, fn ($value) => $value === null || $value === '' || $value === []));
    }
}
