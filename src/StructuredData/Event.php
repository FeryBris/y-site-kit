<?php

namespace YSiteKit\StructuredData;

use DateTimeInterface;

/**
 * An event (Google's Event rich result: name, startDate and location are
 * required). The location decides the attendance mode: a Place - offline,
 * a VirtualLocation - online, both - mixed. $status: EventScheduled,
 * EventCancelled, EventPostponed, EventRescheduled, EventMovedOnline.
 */
class Event extends Node
{
    /**
     * @param  Place|VirtualLocation|list<Place|VirtualLocation>|null  $location
     * @param  list<string>|string|null  $image
     * @param  Offer|list<Offer>|null  $offers
     * @param  Organization|Person|list<Organization|Person>|null  $performer
     */
    public function __construct(
        public readonly ?string $name,
        public readonly DateTimeInterface|string|null $start,
        public readonly Place|VirtualLocation|array|null $location,
        public readonly DateTimeInterface|string|null $end = null,
        public readonly ?string $description = null,
        public readonly array|string|null $image = null,
        public readonly ?string $url = null,
        public readonly Offer|array|null $offers = null,
        public readonly Organization|Person|null $organizer = null,
        public readonly Organization|Person|array|null $performer = null,
        public readonly ?string $status = null,
    ) {}

    protected function type(): string
    {
        return 'Event';
    }

    /** @return list<Place|VirtualLocation> */
    protected function locations(): array
    {
        return $this->location === null ? [] : (is_array($this->location) ? array_values($this->location) : [$this->location]);
    }

    protected function attendanceMode(): ?string
    {
        $online = $offline = false;
        foreach ($this->locations() as $location) {
            $location instanceof VirtualLocation ? $online = true : $offline = true;
        }

        return match (true) {
            $online && $offline => 'MixedEventAttendanceMode',
            $online => 'OnlineEventAttendanceMode',
            $offline => 'OfflineEventAttendanceMode',
            default => null,
        };
    }

    protected function properties(): array
    {
        $locations = $this->locations();

        return [
            '@type' => $this->type(),
            'name' => $this->name,
            'description' => $this->description,
            'startDate' => self::date($this->start),
            'endDate' => self::date($this->end),
            'eventStatus' => self::enum($this->status ?? 'EventScheduled'),
            'eventAttendanceMode' => self::enum($this->attendanceMode()),
            'location' => count($locations) === 1 ? $locations[0] : $locations,
            'image' => $this->image === null ? null : (array) $this->image,
            'url' => $this->url,
            'offers' => $this->offers,
            'organizer' => $this->organizer,
            'performer' => $this->performer,
        ];
    }

    public function missing(): array
    {
        $missing = self::empty(['name' => $this->name, 'startDate' => $this->start, 'location' => $this->locations()]);

        foreach ($this->locations() as $location) {
            foreach ($location->missing() as $property) {
                $missing[] = "location.{$property}";
            }
        }

        foreach ($this->offers === null ? [] : (is_array($this->offers) ? $this->offers : [$this->offers]) as $offer) {
            foreach ($offer->missing() as $property) {
                $missing[] = "offers.{$property}";
            }
        }

        return array_values(array_unique($missing));
    }
}
