<?php

namespace YSiteKit\StructuredData;

/**
 * Questions and their answers (FAQPage: at least one question, each with
 * its answer). An answer may hold simple HTML (links, lists, <b>); Google
 * shows only those tags.
 */
final class FaqPage extends Node
{
    /** @var list<array{question: string, answer: string}> */
    public readonly array $questions;

    /** @param  array<string, string>|list<array{question: string, answer: string}>  $questions  question => answer, or pairs */
    public function __construct(array $questions)
    {
        $pairs = [];
        foreach ($questions as $question => $answer) {
            $pairs[] = is_array($answer)
                ? ['question' => trim((string) ($answer['question'] ?? '')), 'answer' => trim((string) ($answer['answer'] ?? ''))]
                : ['question' => trim((string) $question), 'answer' => trim((string) $answer)];
        }

        $this->questions = array_values(array_filter($pairs, fn (array $pair) => $pair['question'] !== '' && $pair['answer'] !== ''));
    }

    protected function properties(): array
    {
        return [
            '@type' => 'FAQPage',
            'mainEntity' => array_map(fn (array $pair) => [
                '@type' => 'Question',
                'name' => $pair['question'],
                'acceptedAnswer' => ['@type' => 'Answer', 'text' => $pair['answer']],
            ], $this->questions),
        ];
    }

    public function missing(): array
    {
        return $this->questions === [] ? ['mainEntity'] : [];
    }
}
