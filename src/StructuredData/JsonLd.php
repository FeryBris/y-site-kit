<?php

namespace YSiteKit\StructuredData;

use Illuminate\Support\HtmlString;

/**
 * Printing JSON-LD safely: <, >, & and ' as \u escapes, so a "</script>"
 * in a title can't end the tag. In Blade: @jsonLd($event, $breadcrumbs) or
 * {{ JsonLd::script($event) }}; an Inertia site passes the nodes'
 * toJsonLd() arrays to its jsonLd view data / Seo::graph().
 */
final class JsonLd
{
    public const FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_THROW_ON_ERROR;

    public static function encode(Node|array $node): string
    {
        return json_encode($node instanceof Node ? $node->toJsonLd() : $node, self::FLAGS);
    }

    /** One <script type="application/ld+json"> per node; null / empty ones left out. */
    public static function script(Node|array|null ...$nodes): HtmlString
    {
        $html = '';
        foreach ($nodes as $node) {
            if ($node === null || $node === []) {
                continue;
            }
            $html .= '<script type="application/ld+json">'.self::encode($node).'</script>'."\n";
        }

        return new HtmlString($html);
    }

    /**
     * The nodes as one graph (one script, nodes pointing to each other by @id).
     *
     * @return array{'@context': string, '@graph': list<array<string, mixed>>}
     */
    public static function graph(Node|array|null ...$nodes): array
    {
        $graph = [];
        foreach ($nodes as $node) {
            if ($node === null || $node === []) {
                continue;
            }
            $data = $node instanceof Node ? $node->toJsonLd(false) : $node;
            unset($data['@context']);
            $graph[] = $data;
        }

        return ['@context' => 'https://schema.org', '@graph' => $graph];
    }
}
