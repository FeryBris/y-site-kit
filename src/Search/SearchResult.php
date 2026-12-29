<?php

namespace YSiteKit\Search;

/**
 * One match: its title, the page it opens, a line under it (a date, an
 * e-mail, "koncept") and its type (the provider's key unless set). In the
 * answer `subtitle` goes out as `meta` too - the name the sites' search
 * window reads.
 */
final class SearchResult
{
    public function __construct(
        public readonly string $title,
        public readonly string $url,
        public readonly ?string $subtitle = null,
        public readonly ?string $type = null,
    ) {}

    /** @param  self|array<string, mixed>  $result */
    public static function from(self|array $result, ?string $type = null): self
    {
        if ($result instanceof self) {
            return $result->type === null && $type !== null ? new self($result->title, $result->url, $result->subtitle, $type) : $result;
        }

        $subtitle = $result['subtitle'] ?? $result['meta'] ?? null;

        return new self(
            (string) ($result['title'] ?? ''),
            (string) ($result['url'] ?? ''),
            $subtitle === null || $subtitle === '' ? null : (string) $subtitle,
            isset($result['type']) ? (string) $result['type'] : $type,
        );
    }

    /** @return array{title: string, url: string, subtitle: string|null, meta: string|null, type: string|null} */
    public function toArray(): array
    {
        return [
            'title' => $this->title,
            'url' => $this->url,
            'subtitle' => $this->subtitle,
            'meta' => $this->subtitle,
            'type' => $this->type,
        ];
    }
}
