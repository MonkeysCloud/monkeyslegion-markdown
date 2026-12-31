<?php
declare(strict_types=1);

namespace MonkeysLegion\Markdown;

/**
 * Turns the text inside a block into HTML.
 *
 * Everything that is not recognised Markdown is escaped, so raw HTML never reaches the page.
 * Bracket and backtick pairs are found in one pass first: hostile input stays fast.
 *
 * @internal
 */
final class InlineParser
{
    private const int MAX_NESTING = 8;
    private const string PUNCTUATION = '!"#$%&\'()*+,-./:;<=>?@[\\]^_`{|}~';

    /** @param array<string, array{url: string, title: string}> $references */
    public function __construct(private array $references = []) {}

    /** @param array<string, array{url: string, title: string}> $references */
    public function withReferences(array $references): self
    {
        return new self($references);
    }

    public static function referenceKey(string $label): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $label)));
    }

    public static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function unescape(string $text): string
    {
        $text = (string) preg_replace('/\\\\([!-\/:-@\[-`{-~])/', '$1', $text);
        return html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /** Returns null for any address that could run code. */
    public static function safeUrl(string $url, bool $image = false): ?string
    {
        // Browsers ignore control characters and spaces inside a scheme, so check without them.
        $compact = (string) preg_replace('/[\x00-\x20\x7F]+|\xC2[\x80-\xA0]/', '', $url);
        if (preg_match('/^([^\/?#]*?):/', $compact, $match) === 1) {
            $allowed = $image ? ['http', 'https'] : ['http', 'https', 'mailto'];
            if (!in_array(strtolower($match[1]), $allowed, true)) {
                return null;
            }
        }
        return (string) preg_replace_callback(
            '/[^!#$%&\'()*+,\-.\/0-9:;=?@A-Z_a-z~]/',
            static fn(array $m): string => rawurlencode($m[0]),
            trim($url),
        );
    }

    public function parse(string $text, bool $insideLink = false, int $depth = 0): string
    {
        $length = strlen($text);
        [$codeEnds, $brackets] = $this->pairs($text);
        /** @var list<string|Delimiter> $nodes */
        $nodes = [];
        $plain = '';
        $flush = static function () use (&$nodes, &$plain): void {
            if ($plain !== '') {
                $nodes[] = self::escape($plain);
                $plain = '';
            }
        };

        for ($i = 0; $i < $length;) {
            $char = $text[$i];
            $next = $text[$i + 1] ?? '';

            if ($char === '\\') {
                if ($next === "\n") {
                    $flush();
                    $nodes[] = "<br>\n";
                    $i += 2 + strspn($text, ' ', $i + 2);
                } elseif ($next !== '' && str_contains(self::PUNCTUATION, $next)) {
                    $plain .= $next;
                    $i += 2;
                } else {
                    $plain .= $char;
                    $i++;
                }
                continue;
            }

            if ($char === "\n") {
                $hard = str_ends_with($plain, '  ');
                $plain = rtrim($plain, ' ');
                $flush();
                $nodes[] = $hard ? "<br>\n" : "\n";
                $i += 1 + strspn($text, ' ', $i + 1);
                continue;
            }

            if ($char === '`') {
                $run = strspn($text, '`', $i);
                if (!isset($codeEnds[$i])) {
                    $plain .= str_repeat('`', $run);
                    $i += $run;
                    continue;
                }
                $flush();
                $code = str_replace("\n", ' ', substr($text, $i + $run, $codeEnds[$i] - $i - $run));
                if (trim($code, ' ') !== '' && $code[0] === ' ' && $code[-1] === ' ') {
                    $code = substr($code, 1, -1);
                }
                $nodes[] = '<code>' . self::escape($code) . '</code>';
                $i = $codeEnds[$i] + $run;
                continue;
            }

            if ($char === '<' && preg_match('/\G<([a-z][a-z0-9+.\-]{1,31}:[^\s<>]*|[\w.!#$%&\'*+\/=?^`{|}~\-]+@[a-z0-9\-]+(?:\.[a-z0-9\-]+)*)>/i', $text, $match, 0, $i) === 1) {
                $isMail = !str_contains($match[1], ':') && str_contains($match[1], '@');
                $url = self::safeUrl(($isMail ? 'mailto:' : '') . $match[1]);
                $flush();
                $label = self::escape($match[1]);
                $nodes[] = $url === null || $insideLink ? $label : '<a href="' . self::escape($url) . '">' . $label . '</a>';
                $i += strlen($match[0]);
                continue;
            }

            $isImage = $char === '!' && $next === '[';
            if (($char === '[' || $isImage) && $depth < self::MAX_NESTING
                && isset($brackets[$i + ($isImage ? 1 : 0)])) {
                $open = $i + ($isImage ? 1 : 0);
                $close = $brackets[$open];
                $target = $this->target($text, $open, $close);
                if ($target !== null) {
                    $label = substr($text, $open + 1, $close - $open - 1);
                    $html = $isImage ? $this->image($label, $target, $depth) : $this->link($label, $target, $insideLink, $depth);
                    if ($html !== null) {
                        $flush();
                        $nodes[] = $html;
                        $i = $target['end'];
                        continue;
                    }
                }
                $plain .= $isImage ? '![' : '[';
                $i = $open + 1;
                continue;
            }

            if ($char === '*' || $char === '_' || ($char === '~' && $next === '~')) {
                $run = strspn($text, $char, $i);
                $flush();
                $nodes[] = $this->delimiter($text, $i, $run, $char);
                $i += $run;
                continue;
            }

            if ($char === '&' && preg_match('/\G&(?:#[0-9]{1,7}|#x[0-9a-f]{1,6}|[a-z][a-z0-9]{1,31});/i', $text, $match, 0, $i) === 1) {
                $decoded = html_entity_decode($match[0], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $plain .= in_array(strtolower($match[0]), ['&#0;', '&#x0;'], true) ? "\u{FFFD}" : $decoded;
                $i += strlen($match[0]);
                continue;
            }

            if ($char === 'h' && !$insideLink && ($i === 0 || preg_match('/[\s*_~(]/', $text[$i - 1]) === 1)
                && preg_match('/\Ghttps?:\/\/[a-z0-9][^\s<]*/i', $text, $match, 0, $i) === 1) {
                $found = $this->trimBareUrl($match[0]);
                $flush();
                $nodes[] = '<a href="' . self::escape((string) self::safeUrl($found)) . '">' . self::escape($found) . '</a>';
                $i += strlen($found);
                continue;
            }

            $plain .= $char;
            $i++;
        }
        $flush();

        return $this->emphasis($nodes);
    }

    /**
     * @return array{array<int, int>, array<int, int>} Closing position of each code span and bracket.
     */
    private function pairs(string $text): array
    {
        /** @var array<int, list<int>> $runs */
        $runs = [];
        preg_match_all('/`+/', $text, $matches, PREG_OFFSET_CAPTURE);
        foreach ($matches[0] as [$run, $position]) {
            $runs[strlen($run)][] = $position;
        }
        $cursor = [];
        $codeEnds = $brackets = $open = [];
        $length = strlen($text);
        for ($i = 0; $i < $length; $i++) {
            $char = $text[$i];
            if ($char === '\\') {
                $i++;
            } elseif ($char === '`') {
                $size = strspn($text, '`', $i);
                $cursor[$size] ??= 0;
                while (isset($runs[$size][$cursor[$size]]) && $runs[$size][$cursor[$size]] <= $i) {
                    $cursor[$size]++;
                }
                $end = $runs[$size][$cursor[$size]] ?? null;
                if ($end !== null) {
                    $codeEnds[$i] = $end;
                    $i = $end;
                }
                $i += $size - 1;
            } elseif ($char === '[') {
                $open[] = $i;
            } elseif ($char === ']' && $open !== []) {
                $brackets[array_pop($open)] = $i;
            }
        }
        return [$codeEnds, $brackets];
    }

    /** @return array{url: string, title: string, end: int}|null */
    private function target(string $text, int $open, int $close): ?array
    {
        $after = $text[$close + 1] ?? '';
        if ($after === '(') {
            $pattern = '/\G\([ \n]*(?:<((?:[^<>\n\\\\]|\\\\.)*+)>|((?:[^\s\\\\()<]|\\\\.|\((?:[^\s\\\\()]|\\\\.)*+\))(?:[^\s\\\\()]|\\\\.|\((?:[^\s\\\\()]|\\\\.)*+\))*+)?)'
                . '(?:[ \n]+(?:"((?:[^"\\\\]|\\\\.)*+)"|\'((?:[^\'\\\\]|\\\\.)*+)\'|\(((?:[^()\\\\]|\\\\.)*+)\)))?[ \n]*\)/s';
            if (preg_match($pattern, $text, $match, PREG_UNMATCHED_AS_NULL, $close + 1) === 1) {
                return [
                    'url' => self::unescape($match[1] ?? $match[2] ?? ''),
                    'title' => self::unescape($match[3] ?? $match[4] ?? $match[5] ?? ''),
                    'end' => $close + 1 + strlen((string) $match[0]),
                ];
            }
        }
        $label = substr($text, $open + 1, $close - $open - 1);
        $end = $close + 1;
        if ($after === '[' && preg_match('/\G\[((?:[^\[\]\\\\]|\\\\.)*+)\]/', $text, $match, 0, $close + 1) === 1) {
            $label = trim($match[1]) === '' ? $label : $match[1];
            $end += strlen($match[0]);
        }
        $reference = $this->references[self::referenceKey($label)] ?? null;
        return $reference === null ? null : $reference + ['end' => $end];
    }

    /** @param array{url: string, title: string, end: int} $target */
    private function link(string $label, array $target, bool $insideLink, int $depth): ?string
    {
        if ($insideLink) {
            return null;
        }
        $inner = $this->parse($label, true, $depth + 1);
        $url = self::safeUrl($target['url']);
        if ($url === null) {
            return $inner; // Keep the words, drop the dangerous address.
        }
        return '<a href="' . self::escape($url) . '"' . self::title($target['title']) . '>' . $inner . '</a>';
    }

    /** @param array{url: string, title: string, end: int} $target */
    private function image(string $label, array $target, int $depth): string
    {
        $alt = self::escape(html_entity_decode(
            strip_tags((string) preg_replace('/<img [^>]*?alt="([^"]*)"[^>]*>/', '$1', $this->parse($label, true, $depth + 1))),
            ENT_QUOTES | ENT_HTML5,
            'UTF-8',
        ));
        $url = self::safeUrl($target['url'], image: true);
        return $url === null ? $alt : '<img src="' . self::escape($url) . '" alt="' . $alt . '"' . self::title($target['title']) . '>';
    }

    private static function title(string $title): string
    {
        return $title === '' ? '' : ' title="' . self::escape($title) . '"';
    }

    private function trimBareUrl(string $url): string
    {
        do {
            $before = $url;
            $url = rtrim($url, '?!.,:*_~\'"');
            if (str_ends_with($url, ')') && substr_count($url, ')') > substr_count($url, '(')) {
                $url = substr($url, 0, -1);
            }
        } while ($url !== $before);
        return $url;
    }

    private function delimiter(string $text, int $position, int $run, string $char): Delimiter
    {
        $before = $position === 0 ? ' ' : (preg_match('/.$/us', substr($text, max(0, $position - 4), min(4, $position)), $m) === 1 ? $m[0] : $text[$position - 1]);
        $after = preg_match('/^./us', substr($text, $position + $run, 4), $m) === 1 ? $m[0] : (substr($text, $position + $run, 1) ?: ' ');
        $spaceBefore = preg_match('/^[\s\p{Z}]$/u', $before) === 1;
        $spaceAfter = preg_match('/^[\s\p{Z}]$/u', $after) === 1;
        $punctuationBefore = preg_match('/^[\p{P}\p{S}]$/u', $before) === 1;
        $punctuationAfter = preg_match('/^[\p{P}\p{S}]$/u', $after) === 1;
        $left = !$spaceAfter && (!$punctuationAfter || $spaceBefore || $punctuationBefore);
        $right = !$spaceBefore && (!$punctuationBefore || $spaceAfter || $punctuationAfter);
        return new Delimiter(
            $char,
            $run,
            $char === '_' ? $left && (!$right || $punctuationBefore) : $left,
            $char === '_' ? $right && (!$left || $punctuationAfter) : $right,
        );
    }

    /** The CommonMark delimiter algorithm. @param list<string|Delimiter> $nodes */
    private function emphasis(array $nodes): string
    {
        /** @var list<int> $stack Positions of delimiters that may still open. */
        $stack = [];
        /** @var array<string, int> $bottom Lowest stack height worth searching, per kind of closer. */
        $bottom = [];
        foreach ($nodes as $index => $closer) {
            if (!$closer instanceof Delimiter) {
                continue;
            }
            while ($closer->closes && $closer->count > 0) {
                $kind = $closer->char . ($closer->opens ? '1' : '0') . $closer->original % 3;
                $found = null;
                for ($s = count($stack) - 1, $low = $bottom[$kind] ?? 0; $s >= $low; $s--) {
                    $opener = $nodes[$stack[$s]];
                    if ($opener instanceof Delimiter && $opener->matches($closer)) {
                        $found = $s;
                        break;
                    }
                }
                if ($found === null) {
                    $bottom[$kind] = count($stack);
                    break;
                }
                /** @var Delimiter $opener */
                $opener = $nodes[$stack[$found]];
                $size = $closer->char === '~' ? 2 : min(2, $opener->count, $closer->count);
                $tag = $closer->char === '~' ? 'del' : ($size === 2 ? 'strong' : 'em');
                $opener->after = "<{$tag}>" . $opener->after;
                $closer->before .= "</{$tag}>";
                $opener->count -= $size;
                $closer->count -= $size;
                $stack = array_slice($stack, 0, $opener->count > 0 ? $found + 1 : $found);
                foreach ($bottom as $key => $height) {
                    $bottom[$key] = min($height, count($stack));
                }
            }
            if ($closer->opens && $closer->count > 0) {
                $stack[] = $index;
            }
        }
        return implode('', array_map(
            static fn(string|Delimiter $node): string => is_string($node)
                ? $node
                : $node->before . str_repeat($node->char, $node->count) . $node->after,
            $nodes,
        ));
    }
}
