<?php

namespace YSiteKit\StructuredData;

use DateTimeInterface;

/**
 * A match: an Event with the home and away teams (and both as competitors).
 * schema.org has no score property - a played match's $result ("3:1") goes
 * into the description: "Home 3:1 Away", before any description given.
 */
final class SportsEvent extends Event
{
    /**
     * @param  list<string>|string|null  $image
     * @param  Offer|list<Offer>|null  $offers
     */
    public function __construct(
        ?string $name,
        DateTimeInterface|string|null $start,
        Place|VirtualLocation|array|null $location,
        public readonly SportsTeam|string|null $homeTeam = null,
        public readonly SportsTeam|string|null $awayTeam = null,
        public readonly ?string $result = null,
        public readonly ?string $sport = null,
        DateTimeInterface|string|null $end = null,
        ?string $description = null,
        array|string|null $image = null,
        ?string $url = null,
        Offer|array|null $offers = null,
        Organization|Person|null $organizer = null,
        ?string $status = null,
    ) {
        parent::__construct(name: $name, start: $start, location: $location, end: $end, description: $description, image: $image, url: $url, offers: $offers, organizer: $organizer, status: $status);
    }

    protected function type(): string
    {
        return 'SportsEvent';
    }

    private static function team(SportsTeam|string|null $team): ?SportsTeam
    {
        return is_string($team) ? new SportsTeam($team) : $team;
    }

    protected function properties(): array
    {
        $home = self::team($this->homeTeam);
        $away = self::team($this->awayTeam);
        $score = $this->result && $home && $away ? "{$home->name} {$this->result} {$away->name}" : null;

        return [
            ...parent::properties(),
            'description' => implode(' - ', array_filter([$score, $this->description])) ?: null,
            'sport' => $this->sport,
            'homeTeam' => $home,
            'awayTeam' => $away,
            'competitor' => array_values(array_filter([$home, $away])),
        ];
    }
}
