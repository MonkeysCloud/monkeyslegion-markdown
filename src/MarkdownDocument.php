<?php
declare(strict_types=1);

namespace MonkeysLegion\Markdown;

/** Rendered HTML and the headings found in it, in order, for a table of contents. */
final readonly class MarkdownDocument
{
    /** @param list<array{level: int, id: string, text: string}> $headings */
    public function __construct(
        public string $html,
        public array $headings,
    ) {}
}
