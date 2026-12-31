<?php
declare(strict_types=1);

namespace MonkeysLegion\Markdown\Tests\Unit;

use MonkeysLegion\Markdown\MarkdownRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class MarkdownFeaturesTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function samples(): iterable
    {
        yield 'emphasis in code is left alone' => ['`**a** <b>`', '<p><code>**a** &lt;b&gt;</code></p>'];
        yield 'nested emphasis' => ['***a** b*', '<p><em><strong>a</strong> b</em></p>'];
        yield 'snake case' => ['a_b_c', '<p>a_b_c</p>'];
        yield 'strikethrough' => ['~~a~~ ~b~', '<p><del>a</del> ~b~</p>'];
        yield 'badge' => ['[![CI](https://a.test/i.svg)](https://a.test)', '<p><a href="https://a.test"><img src="https://a.test/i.svg" alt="CI"></a></p>'];
        yield 'bare link' => ['See https://a.test/x(y).', '<p>See <a href="https://a.test/x(y)">https://a.test/x(y)</a>.</p>'];
        yield 'relative link' => ['[a](../b.md#c "T")', '<p><a href="../b.md#c" title="T">a</a></p>'];
        yield 'nested list' => ["- a\n  1. b\n- c", "<ul>\n<li>a\n<ol>\n<li>b</li>\n</ol>\n</li>\n<li>c</li>\n</ul>"];
        yield 'task list' => ["- [x] a\n- [ ] b", "<ul>\n<li class=\"task\"><input type=\"checkbox\" disabled checked> a</li>\n<li class=\"task\"><input type=\"checkbox\" disabled> b</li>\n</ul>"];
        yield 'table' => ["| a | b |\n|:--|--:|\n| `x\\|y` | 2 |", "<table>\n<thead>\n<tr>\n<th align=\"left\">a</th>\n<th align=\"right\">b</th>\n</tr>\n</thead>\n<tbody>\n<tr>\n<td align=\"left\"><code>x|y</code></td>\n<td align=\"right\">2</td>\n</tr>\n</tbody>\n</table>"];
        yield 'callout' => [":::warning Careful\nHot **oven**\n:::", "<div class=\"callout callout-warning\">\n<p class=\"callout-title\">Careful</p>\n<p>Hot <strong>oven</strong></p>\n</div>"];
        yield 'tabs keep fences' => [":::tabs\n```php\n:::\n```\n:::\nend", "<div class=\"code-tabs\">\n<pre><code class=\"language-php\">:::\n</code></pre>\n</div>\n<p>end</p>"];
        yield 'unknown container stays text' => [":::nope\na", "<p>:::nope\na</p>"];
    }

    #[Test, DataProvider('samples')]
    public function rendersAsExpected(string $markdown, string $html): void
    {
        self::assertSame($html, new MarkdownRenderer()->render($markdown));
    }

    #[Test]
    public function headingsAreUniqueAndListed(): void
    {
        $document = new MarkdownRenderer(headingIds: true)->document("# Set `up`\n\n## Año 1\n\n## Año 1\n\n## !!!");
        self::assertSame(['set-up', 'año-1', 'año-1-2', 'section'], array_column($document->headings, 'id'));
        self::assertSame('Set up', $document->headings[0]['text']);
        self::assertStringContainsString('<h2 id="año-1-2">Año 1</h2>', $document->html);
    }

    #[Test]
    public function applicationsCanAddContainers(): void
    {
        $renderer = new MarkdownRenderer(['install' => static fn(string $html, string $title): string => "[{$title}]{$html}"]);
        self::assertSame('[x]<p>a</p>', $renderer->render(":::install x\na\n:::"));
    }
}
