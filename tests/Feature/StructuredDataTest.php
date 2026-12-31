<?php

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Blade;
use YSiteKit\StructuredData\BreadcrumbList;
use YSiteKit\StructuredData\Event;
use YSiteKit\StructuredData\FaqPage;
use YSiteKit\StructuredData\JsonLd;
use YSiteKit\StructuredData\Offer;
use YSiteKit\StructuredData\Organization;
use YSiteKit\StructuredData\Person;
use YSiteKit\StructuredData\Place;
use YSiteKit\StructuredData\PostalAddress;
use YSiteKit\StructuredData\Product;
use YSiteKit\StructuredData\SportsEvent;
use YSiteKit\StructuredData\SportsTeam;
use YSiteKit\StructuredData\VirtualLocation;

beforeEach(fn () => config(['app.timezone' => 'Europe/Bratislava']));

function institute(): Place
{
    return new Place('Inštitút', new PostalAddress('Hlavná 1', 'Bratislava', '811 01', 'SK'));
}

it('builds an offline Event with the properties Google requires and recommends', function () {
    $event = new Event(
        name: 'Výcvik v terapii',
        start: Carbon::parse('2027-05-01 09:00', 'Europe/Bratislava'),
        location: institute(),
        end: '2027-05-02 17:00',
        description: 'Dvojdňový výcvik',
        image: 'https://example.sk/a.jpg',
        url: 'https://example.sk/podujatia/vycvik',
        offers: new Offer(120, availability: 'InStock', url: 'https://example.sk/podujatia/vycvik'),
        organizer: new Organization('Inštitút', 'https://example.sk'),
        performer: new Person('Mgr. Jana Nová'),
    );

    expect($event->missing())->toBe([])
        ->and($event->toJsonLd())->toBe([
            '@context' => 'https://schema.org',
            '@type' => 'Event',
            'name' => 'Výcvik v terapii',
            'description' => 'Dvojdňový výcvik',
            'startDate' => '2027-05-01T09:00:00+02:00',
            'endDate' => '2027-05-02T17:00:00+02:00',
            'eventStatus' => 'https://schema.org/EventScheduled',
            'eventAttendanceMode' => 'https://schema.org/OfflineEventAttendanceMode',
            'location' => [
                '@type' => 'Place',
                'name' => 'Inštitút',
                'address' => ['@type' => 'PostalAddress', 'streetAddress' => 'Hlavná 1', 'addressLocality' => 'Bratislava', 'postalCode' => '811 01', 'addressCountry' => 'SK'],
            ],
            'image' => ['https://example.sk/a.jpg'],
            'url' => 'https://example.sk/podujatia/vycvik',
            'offers' => ['@type' => 'Offer', 'price' => '120', 'priceCurrency' => 'EUR', 'availability' => 'https://schema.org/InStock', 'url' => 'https://example.sk/podujatia/vycvik'],
            'organizer' => ['@type' => 'Organization', 'name' => 'Inštitút', 'url' => 'https://example.sk'],
            'performer' => ['@type' => 'Person', 'name' => 'Mgr. Jana Nová'],
        ]);
});

it('marks an online and a mixed event, and a cancelled one', function () {
    $online = new Event('Webinár', '2027-03-01 18:00', new VirtualLocation('https://zoom.us/j/1'), status: 'EventCancelled');
    $mixed = new Event('Konferencia', '2027-04-01', [institute(), new VirtualLocation('https://youtube.com/live')]);

    expect($online->toJsonLd())->toMatchArray([
        'eventAttendanceMode' => 'https://schema.org/OnlineEventAttendanceMode',
        'eventStatus' => 'https://schema.org/EventCancelled',
        'location' => ['@type' => 'VirtualLocation', 'url' => 'https://zoom.us/j/1'],
    ])
        ->and($mixed->toJsonLd()['eventAttendanceMode'])->toBe('https://schema.org/MixedEventAttendanceMode')
        ->and($mixed->toJsonLd()['startDate'])->toBe('2027-04-01')
        ->and($mixed->toJsonLd()['location'])->toHaveCount(2)
        ->and($mixed->missing())->toBe([]);
});

it('lists what an Event lacks for a rich result', function () {
    expect((new Event(null, null, null))->missing())->toBe(['name', 'startDate', 'location'])
        ->and((new Event('A', '2027-01-01', new Place('Niekde'), offers: new Offer(null)))->missing())->toBe(['location.address', 'offers.price'])
        ->and((new Event('A', '2027-01-01', new VirtualLocation(null)))->missing())->toBe(['location.url']);
});

it('builds a SportsEvent with the teams and the result', function () {
    $match = new SportsEvent(
        name: 'TJ Oľšavica - FK Lipany',
        start: '2027-04-10 16:30',
        location: new Place('Ihrisko Oľšavica', 'Oľšavica 1, 053 61'),
        homeTeam: 'TJ Oľšavica',
        awayTeam: new SportsTeam('FK Lipany', logo: 'https://example.sk/lipany.png'),
        result: '3:1',
        sport: 'Soccer',
        description: '7. kolo',
    );
    $data = $match->toJsonLd();

    expect($match->missing())->toBe([])
        ->and($data['@type'])->toBe('SportsEvent')
        ->and($data['homeTeam'])->toBe(['@type' => 'SportsTeam', 'name' => 'TJ Oľšavica'])
        ->and($data['awayTeam'])->toBe(['@type' => 'SportsTeam', 'name' => 'FK Lipany', 'logo' => 'https://example.sk/lipany.png'])
        ->and($data['competitor'])->toHaveCount(2)
        ->and($data['description'])->toBe('TJ Oľšavica 3:1 FK Lipany - 7. kolo')
        ->and($data['sport'])->toBe('Soccer')
        ->and($data['location']['address'])->toBe('Oľšavica 1, 053 61');
});

it('builds a FAQPage from questions and answers, empty ones left out', function () {
    $faq = new FaqPage(['Je v cene poistenie?' => 'Áno, <b>havarijné</b>.', 'Prázdna?' => '', ['question' => 'Zvieratá?', 'answer' => 'Po dohode.']]);

    expect($faq->toJsonLd()['mainEntity'])->toBe([
        ['@type' => 'Question', 'name' => 'Je v cene poistenie?', 'acceptedAnswer' => ['@type' => 'Answer', 'text' => 'Áno, <b>havarijné</b>.']],
        ['@type' => 'Question', 'name' => 'Zvieratá?', 'acceptedAnswer' => ['@type' => 'Answer', 'text' => 'Po dohode.']],
    ])
        ->and($faq->missing())->toBe([])
        ->and((new FaqPage([]))->missing())->toBe(['mainEntity']);
});

it('builds a rental Product with a price per day', function () {
    $caravan = new Product(
        name: 'Karavan Adria',
        offers: new Offer(89.5, unit: 'DAY', leaseOut: true, availability: 'InStock'),
        image: ['https://example.sk/k.jpg'],
        brand: 'Adria',
    );

    expect($caravan->missing())->toBe([])
        ->and($caravan->toJsonLd()['offers'])->toBe([
            '@type' => 'Offer',
            'price' => '89.5',
            'priceCurrency' => 'EUR',
            'priceSpecification' => ['@type' => 'UnitPriceSpecification', 'price' => '89.5', 'priceCurrency' => 'EUR', 'unitCode' => 'DAY'],
            'businessFunction' => 'http://purl.org/goodrelations/v1#LeaseOut',
            'availability' => 'https://schema.org/InStock',
        ])
        ->and($caravan->toJsonLd()['brand'])->toBe(['@type' => 'Brand', 'name' => 'Adria'])
        ->and((new Product('Bez ceny'))->missing())->toBe(['offers'])
        ->and((new Product('X', new Offer(10, currency: null)))->missing())->toBe(['offers.priceCurrency']);
});

it('builds the Organization and the BreadcrumbList', function () {
    $organization = new Organization('Karavany', 'https://example.sk', 'https://example.sk/logo.png', ['https://facebook.com/karavany'], id: 'https://example.sk/#organization', telephone: '+421 900 000 000');
    $breadcrumbs = new BreadcrumbList(['Domov' => 'https://example.sk/', 'Podujatia' => 'https://example.sk/podujatia', 'Výcvik' => null]);

    expect($organization->toJsonLd())->toMatchArray(['@id' => 'https://example.sk/#organization', 'logo' => 'https://example.sk/logo.png', 'sameAs' => ['https://facebook.com/karavany']])
        ->and($organization->missing())->toBe([])
        ->and($breadcrumbs->toJsonLd()['itemListElement'][2])->toBe(['@type' => 'ListItem', 'position' => 3, 'name' => 'Výcvik'])
        ->and($breadcrumbs->toJsonLd()['itemListElement'][0]['item'])->toBe('https://example.sk/')
        ->and($breadcrumbs->missing())->toBe([])
        ->and((new BreadcrumbList(['Domov' => '/']))->missing())->toBe(['itemListElement'])
        ->and((new BreadcrumbList(['Domov' => null, 'A' => null]))->missing())->toBe(['itemListElement.item']);
});

it('prints the script safely escaped, in PHP and in Blade', function () {
    $event = new Event('</script><script>alert(1)</script> & "rock"', '2027-01-01', institute());

    $html = (string) JsonLd::script($event, null, new FaqPage([]));
    $blade = Blade::render('@jsonLd($event)', ['event' => $event]);

    expect($html)->toStartWith('<script type="application/ld+json">{"@context":"https://schema.org"')
        ->and(substr_count($html, '<script'))->toBe(2)
        ->and($html)->not->toContain('</script><script>')
        ->and($html)->toContain('\u003C/script\u003E')
        ->and($html)->toContain('\u0026')
        ->and(json_decode(strip_tags(explode("\n", $html)[0]), true)['name'])->toBe('</script><script>alert(1)</script> & "rock"')
        ->and(trim($blade))->toBe(trim((string) JsonLd::script($event)));
});

it('joins nodes into one graph', function () {
    $graph = JsonLd::graph(new Organization('A', id: 'https://a.sk/#organization'), null, ['@context' => 'https://schema.org', '@type' => 'WebSite', 'name' => 'A']);

    expect($graph['@context'])->toBe('https://schema.org')
        ->and($graph['@graph'])->toBe([
            ['@type' => 'Organization', '@id' => 'https://a.sk/#organization', 'name' => 'A'],
            ['@type' => 'WebSite', 'name' => 'A'],
        ]);
});
