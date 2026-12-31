<?php

namespace YSiteKit\WeeklySummary;

/** A section of the weekly summary: its title, its lines and a link to the admin page. */
final class SummarySection
{
    /** @param  list<string>  $lines */
    public function __construct(
        public readonly string $title,
        public readonly array $lines = [],
        public readonly ?string $link = null,
        public readonly ?string $linkLabel = null,
    ) {}

    public function isEmpty(): bool
    {
        return array_filter($this->lines, fn ($line) => trim((string) $line) !== '') === [];
    }

    /** @return array{title: string, lines: list<string>, link: ?string, link_label: ?string} */
    public function toArray(): array
    {
        return ['title' => $this->title, 'lines' => array_values($this->lines), 'link' => $this->link, 'link_label' => $this->linkLabel];
    }
}
