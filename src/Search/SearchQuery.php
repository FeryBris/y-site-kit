<?php

namespace YSiteKit\Search;

use Stringable;

/**
 * What was typed into the quick search and by whom: the text as typed
 * (trimmed, at most `y-site-kit.search.max_length` characters), its words
 * for TextMatch, and a LIKE pattern for the providers that search in SQL.
 */
final class SearchQuery implements Stringable
{
    /** @var list<string> */
    public readonly array $terms;

    public function __construct(
        public readonly string $text,
        public readonly mixed $user = null,
        ?int $minLength = null,
    ) {
        $this->terms = TextMatch::terms($text, $minLength);
    }

    public static function make(string $text, mixed $user = null): self
    {
        $max = (int) config('y-site-kit.search.max_length', 100);

        return new self(mb_substr(trim($text), 0, max(1, $max)), $user, (int) config('y-site-kit.search.min_length', TextMatch::MIN_LENGTH));
    }

    /** Long enough to search (at least the minimum length, accents and spaces aside). */
    public function isSearchable(): bool
    {
        return $this->terms !== [];
    }

    /** A LIKE pattern for the whole text (its % and _ taken literally). */
    public function like(): string
    {
        return TextMatch::like($this->text);
    }

    /** @return list<string> the text's words as typed, for a LIKE per word ("jana nov" finds Jana Nováková) */
    public function words(): array
    {
        return array_values(array_filter(preg_split('/\s+/u', $this->text) ?: [], fn (string $word) => $word !== ''));
    }

    /** Every word of the query somewhere in the texts, case and accents ignored. */
    public function matches(mixed ...$texts): bool
    {
        return TextMatch::matches($this->terms, ...$texts);
    }

    public function __toString(): string
    {
        return $this->text;
    }
}
