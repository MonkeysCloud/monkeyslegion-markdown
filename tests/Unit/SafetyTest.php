<?php
declare(strict_types=1);

namespace MonkeysLegion\Markdown\Tests\Unit;

use MonkeysLegion\Markdown\MarkdownRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SafetyTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function harmful(): iterable
    {
        yield 'script tag' => ['<script>alert(1)</script>'];
        yield 'inline handler' => ['Hi <img src=x onerror=alert(1)>'];
        yield 'javascript link' => ['[x](javascript:alert(1))'];
        yield 'mixed case' => ['[x](JaVaScRiPt:alert(1))'];
        yield 'entity in scheme' => ['[x](java&#x09;script:alert(1))'];
        yield 'entity colon' => ['[x](javascript&colon;alert(1))'];
        yield 'escaped colon' => ['[x](javascript\\:alert(1))'];
        yield 'leading control character' => ["[x](<\x01javascript:alert(1)>)"];
        yield 'data address' => ['[x](data:text/html;base64,PHNjcmlwdD4=)'];
        yield 'vbscript' => ['[x](vbscript:msgbox(1))'];
        yield 'image script' => ['![x](javascript:alert(1))'];
        yield 'image data' => ['![x](data:image/svg+xml;base64,AAAA)'];
        yield 'autolink' => ['<javascript:alert(1)>'];
        yield 'reference' => ["[x][a]\n\n[a]: javascript:alert(1)"];
        yield 'quote break-out in address' => ['[x](https://a.test/"onmouseover="alert(1))'];
        yield 'quote break-out in title' => ['[x](https://a.test "a\\" onmouseover=\\"alert(1)")'];
        yield 'quote break-out in alt' => ['![a" onerror="alert(1)](https://a.test/x.png)'];
        yield 'code language' => ["```php\" onclick=\"alert(1)\nx\n```"];
        yield 'callout title' => [":::tip <img src=x onerror=alert(1)>\nx\n:::"];
        yield 'table cell' => ["|a|\n|-|\n|<svg onload=alert(1)>|"];
        yield 'heading' => ['# <svg onload=alert(1)>'];
        yield 'code' => ['`<script>alert(1)</script>`'];
        yield 'broken utf-8' => ["\xC3\x28<script>alert(1)</script>"];
    }

    #[Test, DataProvider('harmful')]
    public function outputCannotRunCode(string $markdown): void
    {
        $html = new MarkdownRenderer()->render($markdown);
        $page = new \DOMDocument();
        @$page->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>');
        $safe = ['p', 'a', 'img', 'code', 'pre', 'h1', 'table', 'thead', 'tbody', 'tr', 'th', 'td', 'div', 'html', 'body'];
        foreach ($page->getElementsByTagName('*') as $element) {
            self::assertContains($element->tagName, $safe, $html);
            foreach ($element->attributes as $attribute) {
                self::assertStringStartsNotWith('on', $attribute->nodeName, $html);
                if (in_array($attribute->nodeName, ['href', 'src'], true)) {
                    self::assertMatchesRegularExpression('/^https?:\/\//', (string) $attribute->nodeValue, $html);
                }
            }
        }
        self::assertNotSame('', $html);
    }

    /** @return iterable<string, array{string}> */
    public static function slow(): iterable
    {
        yield 'open brackets' => [str_repeat('[', 50_000)];
        yield 'bracket pairs' => [str_repeat('[a](', 20_000)];
        yield 'nested pairs' => [str_repeat('[', 10_000) . 'a' . str_repeat(']', 10_000)];
        yield 'image pairs' => [str_repeat('![', 5_000) . 'a' . str_repeat('](b)', 5_000)];
        yield 'stars' => [str_repeat('*a **b ', 15_000)];
        yield 'star run' => [str_repeat('*', 50_000) . 'a' . str_repeat('*', 50_000)];
        yield 'backticks' => [implode(' ', array_map(static fn(int $n): string => str_repeat('`', $n), range(1, 400)))];
        yield 'quotes' => [str_repeat('>', 20_000) . 'a'];
        yield 'nested lists' => [implode("\n", array_map(static fn(int $n): string => str_repeat('  ', $n) . '- a', range(0, 400)))];
        yield 'containers' => [str_repeat(":::tip\n", 3_000)];
        yield 'less than' => [str_repeat('<a', 30_000)];
        yield 'parentheses' => ['[a](' . str_repeat('(', 30_000)];
        yield 'table pipes' => [str_repeat('|', 20_000) . "\n" . str_repeat('|', 20_000)];
        yield 'long heading spaces' => ['# a' . str_repeat(' ', 50_000) . 'b'];
        yield 'tabs' => [str_repeat("\t", 20_000) . 'a'];
    }

    #[Test, DataProvider('slow')]
    public function hostileInputStaysFast(string $markdown): void
    {
        $start = hrtime(true);
        new MarkdownRenderer()->render($markdown);
        self::assertLessThan(1.0, (hrtime(true) - $start) / 1e9);
    }
}
