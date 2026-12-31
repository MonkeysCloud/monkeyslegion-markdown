<?php
declare(strict_types=1);

namespace MonkeysLegion\Markdown;

/**
 * MonkeysLegion Framework — Markdown Package
 *
 * CommonMark with the GitHub additions people expect: tables, task lists, strikethrough and
 * bare links, plus ::: containers. Pure PHP, no dependencies.
 *
 * The output is safe to show without another cleaning step: raw HTML is escaped, and links
 * may only use http, https, mailto or a relative address.
 *
 * @copyright 2026 MonkeysCloud Team
 * @license   MIT
 */
final class MarkdownRenderer
{
    private const int MAX_DEPTH = 24;
    private const string LIST_ITEM = '/^( {0,3})([-*+]|\d{1,9}[.)])(?=[ ]|$)( *)(.*)$/';
    private const string FENCE = '/^( {0,3})(`{3,}|~{3,})[ ]*(.*)$/';
    private const string RULE = '/^ {0,3}([-*_])(?:[ ]*\1){2,}[ ]*$/';
    private const string HEADING = '/^ {0,3}(#{1,6})(?:[ ](.*))?$/';

    private InlineParser $inline;

    /** @var list<array{level: int, id: string, text: string}> */
    private array $headings = [];

    /** @var array<string, true> */
    private array $usedIds = [];

    /** @var array<string, \Closure(string $html, string $title): string> */
    private readonly array $containers;

    /**
     * @param array<string, \Closure(string $html, string $title): string> $containers
     *        Extra ::: blocks by name. Escape the title: it is the author's text.
     * @param bool $headingIds Give headings an id, so they can be linked. document() then lists them.
     */
    public function __construct(array $containers = [], private readonly bool $headingIds = false)
    {
        $callouts = [];
        foreach (['note' => 'Note', 'tip' => 'Tip', 'warning' => 'Warning', 'danger' => 'Danger'] as $name => $label) {
            $callouts[$name] = static fn(string $html, string $title): string => sprintf(
                "<div class=\"callout callout-%s\">\n<p class=\"callout-title\">%s</p>\n%s\n</div>",
                $name,
                InlineParser::escape($title === '' ? $label : $title),
                $html,
            );
        }
        $callouts['tabs'] = static fn(string $html, string $title): string => "<div class=\"code-tabs\">\n{$html}\n</div>";
        $this->containers = $containers + $callouts;
        $this->inline = new InlineParser();
    }

    public function render(string $markdown): string
    {
        return $this->document($markdown)->html;
    }

    /** Render and also return the headings, for a table of contents. */
    public function document(string $markdown): MarkdownDocument
    {
        $this->headings = $this->usedIds = [];
        $text = str_replace(["\r\n", "\r", "\0"], ["\n", "\n", "\u{FFFD}"], $markdown);
        if (!mb_check_encoding($text, 'UTF-8')) {
            $text = mb_scrub($text, 'UTF-8');
        }
        $lines = array_map(self::expandTabs(...), explode("\n", rtrim($text, "\n")));
        $references = [];
        $lines = $this->takeReferences($lines, $references);
        $this->inline = new InlineParser($references);

        return new MarkdownDocument($this->blocks($lines, 0), $this->headings);
    }

    /** @param list<string> $lines */
    private function blocks(array $lines, int $depth, bool $tight = false): string
    {
        $html = [];
        $paragraph = [];
        $count = count($lines);
        $flush = function () use (&$html, &$paragraph, $tight): void {
            if ($paragraph !== []) {
                $text = $this->inline->parse(rtrim(implode("\n", array_map(ltrim(...), $paragraph))));
                $html[] = $tight ? $text : "<p>{$text}</p>";
                $paragraph = [];
            }
        };

        for ($i = 0; $i < $count;) {
            $line = $lines[$i];

            if (trim($line) === '') {
                $flush();
                $i++;
                continue;
            }

            if (str_starts_with($line, '    ') && $paragraph === []) {
                $code = [];
                while ($i < $count && (str_starts_with($lines[$i], '    ') || trim($lines[$i]) === '')) {
                    $code[] = substr($lines[$i++], 4);
                }
                while ($code !== [] && trim($code[array_key_last($code)]) === '') {
                    array_pop($code);
                }
                $html[] = '<pre><code>' . InlineParser::escape(implode("\n", $code)) . "\n</code></pre>";
                continue;
            }

            if ($this->isFence($line, $fence)) {
                $flush();
                $html[] = $this->fence($lines, $i, $fence);
                continue;
            }

            if (preg_match('/^ {0,3}<!--/', $line) === 1 && $paragraph === []) {
                while ($i < $count && !str_contains($lines[$i], '-->')) {
                    $i++;
                }
                $i++;
                continue;
            }

            if (preg_match('/^ {0,3}(:{3,})[ ]*([a-z][a-z0-9-]*)[ ]*(.*)$/', $line, $match) === 1
                && isset($this->containers[$match[2]]) && $depth < self::MAX_DEPTH) {
                $flush();
                $inner = $this->takeContainer($lines, $i, strlen($match[1]));
                $html[] = $this->containers[$match[2]]($this->blocks($inner, $depth + 1), trim($match[3]));
                continue;
            }

            if ($paragraph !== [] && preg_match('/^ {0,3}(=+|-+)[ ]*$/', $line, $match) === 1) {
                $text = rtrim(implode("\n", array_map(ltrim(...), $paragraph)));
                $paragraph = [];
                $html[] = $this->heading($match[1][0] === '=' ? 1 : 2, $text);
                $i++;
                continue;
            }

            if (preg_match(self::HEADING, $line, $match) === 1) {
                $flush();
                $html[] = $this->heading(strlen($match[1]), self::headingText($match[2] ?? ''));
                $i++;
                continue;
            }

            if (preg_match(self::RULE, $line) === 1) {
                $flush();
                $html[] = '<hr>';
                $i++;
                continue;
            }

            if (preg_match('/^ {0,3}>/', $line) === 1 && $depth < self::MAX_DEPTH) {
                $flush();
                $html[] = "<blockquote>\n" . $this->blocks($this->takeQuote($lines, $i), $depth + 1) . "\n</blockquote>";
                continue;
            }

            if (preg_match(self::LIST_ITEM, $line, $match) === 1 && $depth < self::MAX_DEPTH
                && ($paragraph === [] || $this->interrupts($match))) {
                $flush();
                $html[] = $this->list($lines, $i, $depth);
                continue;
            }

            if ($paragraph === [] && isset($lines[$i + 1]) && ($table = $this->table($lines, $i)) !== null) {
                $html[] = $table;
                continue;
            }

            $paragraph[] = $line;
            $i++;
        }
        $flush();

        return implode("\n", $html);
    }

    /** @param array<array-key, string> $match */
    private function interrupts(array $match): bool
    {
        return $match[4] !== '' && (!ctype_digit($match[2][0]) || (int) $match[2] === 1);
    }

    private function startsBlock(string $line): bool
    {
        return preg_match(self::HEADING, $line) === 1
            || preg_match(self::RULE, $line) === 1
            || $this->isFence($line, $fence)
            || preg_match('/^ {0,3}(?:>|:{3,})/', $line) === 1
            || (preg_match(self::LIST_ITEM, $line, $match) === 1 && $this->interrupts($match));
    }

    private function heading(int $level, string $text): string
    {
        $html = $this->inline->parse($text);
        if (!$this->headingIds) {
            return "<h{$level}>{$html}</h{$level}>";
        }
        $words = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $slug = trim((string) preg_replace('/[^\p{L}\p{N}]+/u', '-', mb_strtolower($words)), '-');
        $slug = $slug === '' ? 'section' : $slug;
        for ($id = $slug, $n = 2; isset($this->usedIds[$id]); $n++) {
            $id = "{$slug}-{$n}";
        }
        $this->usedIds[$id] = true;
        $this->headings[] = ['level' => $level, 'id' => $id, 'text' => $words];
        return "<h{$level} id=\"" . InlineParser::escape($id) . "\">{$html}</h{$level}>";
    }

    /** Removes the optional closing #s. */
    private static function headingText(string $text): string
    {
        $text = trim($text);
        $open = rtrim($text, '#');
        return $open === '' || str_ends_with($open, ' ') ? rtrim($open) : $text;
    }

    /** @param array{indent: int, marker: string, info: string}|null $fence */
    private function isFence(string $line, ?array &$fence): bool
    {
        if (preg_match(self::FENCE, $line, $match) !== 1 || ($match[2][0] === '`' && str_contains($match[3], '`'))) {
            return false;
        }
        $fence = ['indent' => strlen($match[1]), 'marker' => $match[2], 'info' => trim($match[3])];
        return true;
    }

    /**
     * @param list<string> $lines
     * @param array{indent: int, marker: string, info: string} $fence
     */
    private function fence(array $lines, int &$i, array $fence): string
    {
        $close = sprintf('/^ {0,3}%s{%d,}[ ]*$/', preg_quote($fence['marker'][0], '/'), strlen($fence['marker']));
        $code = '';
        for ($i++; $i < count($lines); $i++) {
            if (preg_match($close, $lines[$i]) === 1) {
                $i++;
                break;
            }
            $code .= substr($lines[$i], min($fence['indent'], strspn($lines[$i], ' '))) . "\n";
        }
        $language = preg_split('/\s+/', InlineParser::unescape($fence['info']))[0] ?? '';
        $class = $language === '' ? '' : ' class="language-' . InlineParser::escape($language) . '"';
        return "<pre><code{$class}>" . InlineParser::escape($code) . '</code></pre>';
    }

    /** @param list<string> $lines @return list<string> */
    private function takeContainer(array $lines, int &$i, int $colons): array
    {
        $inner = [];
        $open = 0;
        $fence = null;
        for ($i++; $i < count($lines); $i++) {
            $line = $lines[$i];
            if ($fence !== null) {
                if (preg_match('/^ {0,3}' . preg_quote($fence['marker'][0], '/') . '{' . strlen($fence['marker']) . ',}[ ]*$/', $line) === 1) {
                    $fence = null;
                }
            } elseif (!$this->isFence($line, $fence)) {
                if (preg_match('/^ {0,3}:{3,}[ ]*[a-z]/', $line) === 1) {
                    $open++;
                } elseif (preg_match('/^ {0,3}(:{3,})[ ]*$/', $line, $match) === 1) {
                    if ($open === 0 && strlen($match[1]) >= $colons) {
                        $i++;
                        break;
                    }
                    $open = max(0, $open - 1);
                }
            }
            $inner[] = $line;
        }
        return $inner;
    }

    /** @param list<string> $lines @return list<string> */
    private function takeQuote(array $lines, int &$i): array
    {
        $inner = [];
        $lazy = false;
        for (; $i < count($lines); $i++) {
            $line = $lines[$i];
            if (preg_match('/^ {0,3}>[ ]?(.*)$/', $line, $match) === 1) {
                $inner[] = $match[1];
                $lazy = $this->isParagraphText($match[1], $lazy);
            } elseif ($lazy && trim($line) !== '' && !$this->startsBlock($line)) {
                // Keep a lone === or --- as text: it does not belong to the quote.
                $inner[] = preg_match('/^ {0,3}(=+|-+)[ ]*$/', $line) === 1 ? '\\' . ltrim($line) : ltrim($line);
            } else {
                break;
            }
        }
        return $inner;
    }

    /** Can the next line continue this one's paragraph without its marker? */
    private function isParagraphText(string $line, bool $inParagraph): bool
    {
        for ($n = 0; $n < self::MAX_DEPTH && preg_match('/^ {0,3}(?:>[ ]?|(?:[-*+]|\d{1,9}[.)])[ ]{1,4})(.*)$/', $line, $match) === 1 && preg_match(self::RULE, $line) !== 1; $n++) {
            $line = $match[1];
            $inParagraph = false;
        }
        return trim($line) !== ''
            && preg_match(self::HEADING, $line) !== 1
            && preg_match(self::RULE, $line) !== 1
            && !$this->isFence($line, $fence)
            && ($inParagraph || !str_starts_with($line, '    '));
    }

    /** @param list<string> $lines */
    private function list(array $lines, int &$i, int $depth): string
    {
        preg_match(self::LIST_ITEM, $lines[$i], $first);
        /** @var array<int, string> $first */
        $kind = $first[2][-1];
        $ordered = ctype_digit($first[2][0]);
        /** @var list<list<string>> $items */
        $items = [];
        $loose = false;
        $count = count($lines);

        while ($i < $count && preg_match(self::LIST_ITEM, $lines[$i], $match) === 1
            && $match[2][-1] === $kind && preg_match(self::RULE, $lines[$i]) !== 1) {
            $spaces = strlen($match[3]);
            $padding = $match[4] === '' || $spaces > 4 ? 1 : $spaces;
            $indent = strlen($match[1]) + strlen($match[2]) + $padding;
            $item = [$match[4] === '' ? '' : str_repeat(' ', max(0, $spaces - $padding)) . $match[4]];
            $lazy = $this->isParagraphText($item[0], false);
            $blank = 0;
            $fence = null;
            $this->isFence($item[0], $fence);

            for ($i++; $i < $count; $i++) {
                $line = $lines[$i];
                if (trim($line) === '') {
                    if ($item === ['']) {
                        break; // An empty item ends at the first blank line.
                    }
                    $blank++;
                    $lazy = false;
                    continue;
                }
                $isInside = strspn($line, ' ') >= $indent;
                if (!$isInside && (!$lazy || $blank > 0 || $this->startsBlock($line) || preg_match(self::LIST_ITEM, $line) === 1)) {
                    break;
                }
                $content = $isInside ? substr($line, $indent) : ltrim($line);
                if ($blank > 0) {
                    // A blank line directly inside the item makes the list loose; one in code does not.
                    $loose = $loose || ($fence === null && !$this->belongsToNested($item, $content));
                    array_push($item, ...array_fill(0, $blank, ''));
                    $blank = 0;
                }
                if ($fence !== null) {
                    if (preg_match('/^ {0,3}' . preg_quote($fence['marker'][0], '/') . '{' . strlen($fence['marker']) . ',}[ ]*$/', $content) === 1) {
                        $fence = null;
                    }
                    $lazy = false;
                } else {
                    $lazy = $this->isFence($content, $fence) ? false : $this->isParagraphText($content, $lazy);
                }
                $item[] = $content;
            }
            $items[] = $item;
            if ($i < $count && $blank > 0 || $i < $count && trim($lines[$i]) === '') {
                while ($i < $count && trim($lines[$i]) === '') {
                    $i++;
                }
                $loose = $loose || ($i < $count && preg_match(self::LIST_ITEM, $lines[$i], $next) === 1
                    && $next[2][-1] === $kind && preg_match(self::RULE, $lines[$i]) !== 1);
            }
        }

        $html = '';
        foreach ($items as $item) {
            $task = '';
            if (preg_match('/^\[([ xX])\][ ]+(?=\S)/', $item[0], $match) === 1) {
                $task = '<input type="checkbox" disabled' . ($match[1] === ' ' ? '' : ' checked') . '> ';
                $item[0] = substr($item[0], strlen($match[0]));
            }
            $body = $this->blocks($item, $depth + 1, !$loose);
            if ($task !== '') {
                $body = str_starts_with($body, '<p>') ? '<p>' . $task . substr($body, 3) : $task . $body;
            }
            $before = preg_match('/^<(?:p|ul|ol|pre|blockquote|h[1-6]|hr|table|div)\b/', $body) === 1 ? "\n" : '';
            $after = preg_match('/<\/(?:p|ul|ol|pre|blockquote|h[1-6]|table|div)>$|<hr>$/', $body) === 1 ? "\n" : '';
            $html .= '<li' . ($task === '' ? '' : ' class="task"') . ">{$before}{$body}{$after}</li>\n";
        }
        $start = (int) $first[2];
        return $ordered
            ? '<ol' . ($start === 1 ? '' : " start=\"{$start}\"") . ">\n{$html}</ol>"
            : "<ul>\n{$html}</ul>";
    }

    /** Is a line after a blank one part of a list nested in this item, not of the item itself? @param list<string> $item */
    private function belongsToNested(array $item, string $content): bool
    {
        for ($k = count($item) - 1; $k >= 0; $k--) {
            if (preg_match(self::LIST_ITEM, $item[$k], $match) === 1) {
                return strspn($content, ' ') >= strlen($match[1]) + strlen($match[2]) + 1
                    || (preg_match(self::LIST_ITEM, $content, $next) === 1 && $next[2][-1] === $match[2][-1]);
            }
            if ($item[$k] !== '' && $item[$k][0] !== ' ') {
                return false;
            }
        }
        return false;
    }

    /** @param list<string> $lines */
    private function table(array $lines, int &$i): ?string
    {
        if (!str_contains($lines[$i], '|')
            || preg_match('/^ {0,3}\|?[ ]*:?-+:?[ ]*(?:\|[ ]*:?-+:?[ ]*)*\|?[ ]*$/', $lines[$i + 1]) !== 1) {
            return null;
        }
        $head = self::cells($lines[$i]);
        $align = array_map(static fn(string $cell): string => match (true) {
            str_starts_with($cell, ':') && str_ends_with($cell, ':') => ' align="center"',
            str_ends_with($cell, ':') => ' align="right"',
            str_starts_with($cell, ':') => ' align="left"',
            default => '',
        }, self::cells($lines[$i + 1]));
        if (count($head) !== count($align)) {
            return null;
        }
        $row = function (array $cells, string $tag) use ($align): string {
            $html = '';
            foreach ($align as $column => $attribute) {
                $cell = $cells[$column] ?? '';
                $html .= "<{$tag}{$attribute}>" . $this->inline->parse(is_string($cell) ? $cell : '') . "</{$tag}>\n";
            }
            return "<tr>\n{$html}</tr>\n";
        };
        $html = "<table>\n<thead>\n" . $row($head, 'th') . "</thead>\n";
        $body = '';
        for ($i += 2; $i < count($lines) && trim($lines[$i]) !== '' && !$this->startsBlock($lines[$i]); $i++) {
            $body .= $row(self::cells($lines[$i]), 'td');
        }
        return $html . ($body === '' ? '' : "<tbody>\n{$body}</tbody>\n") . '</table>';
    }

    /** @return list<string> */
    private static function cells(string $line): array
    {
        $line = (string) preg_replace('/^\|/', '', trim($line));
        $line = (string) preg_replace('/(?<!\\\\)\|$/', '', $line);
        $cells = preg_split('/(?<!\\\\)\|/', $line);
        return array_map(static fn(string $cell): string => str_replace('\|', '|', trim($cell)), $cells === false ? [] : $cells);
    }

    /**
     * Removes `[name]: address "title"` lines and remembers them.
     *
     * @param list<string> $lines
     * @param array<string, array{url: string, title: string}> $references
     * @return list<string>
     */
    private function takeReferences(array $lines, array &$references): array
    {
        $kept = [];
        $fence = null;
        $inParagraph = false;
        foreach ($lines as $line) {
            if ($fence !== null) {
                if (preg_match('/^[ >]*' . preg_quote($fence['marker'][0], '/') . '{' . strlen($fence['marker']) . ',}[ ]*$/', $line) === 1) {
                    $fence = null;
                }
            } elseif (!$this->isFence($line, $fence) && !$inParagraph
                && preg_match('/^ {0,3}\[((?:[^\[\]\\\\]|\\\\.){1,999})\]:[ ]*(?:<([^<>]*)>|([^\s<]\S*))(?:[ ]+(?:"([^"]*)"|\'([^\']*)\'|\(([^()]*)\)))?[ ]*$/', $line, $match, PREG_UNMATCHED_AS_NULL) === 1
                && trim((string) $match[1]) !== '') {
                $references[InlineParser::referenceKey((string) $match[1])] ??= [
                    'url' => InlineParser::unescape($match[2] ?? $match[3] ?? ''),
                    'title' => InlineParser::unescape($match[4] ?? $match[5] ?? $match[6] ?? ''),
                ];
                continue;
            }
            $inParagraph = trim($line) !== '' && $fence === null && !$this->startsBlock($line);
            $kept[] = $line;
        }
        return $kept;
    }

    private static function expandTabs(string $line): string
    {
        while (($position = strpos($line, "\t")) !== false && trim(substr($line, 0, $position), " >#-*+0123456789.)") === '') {
            $line = substr($line, 0, $position) . str_repeat(' ', 4 - $position % 4) . substr($line, $position + 1);
        }
        return $line;
    }
}
