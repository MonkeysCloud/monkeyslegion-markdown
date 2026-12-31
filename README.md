# MonKeysLegion Markdown

Pure PHP CommonMark-like Markdown renderer for the MonKeysLegion framework.

## Features

- **No external dependencies** — pure PHP implementation
- **CommonMark** — passes 543 of the 588 official examples outside the raw HTML sections; most of the rest differ on purpose
- **GitHub additions** — strikethrough, task lists, tables, bare links
- **Containers** — `:::note`, `:::tip`, `:::warning`, `:::danger`, `:::tabs`, and your own
- **Safe by default** — raw HTML is escaped; links allow only `http`, `https`, `mailto` and relative addresses
- **Blade integration** — use `@markdown($content)` in templates
- **Fast** — single-pass block parser + inline parser

## Supported Syntax

| Element | Syntax |
|---------|--------|
| Headers (ATX) | `# H1`, `## H2`, ... |
| Headers (Setext) | `===` / `---` |
| Bold | `**bold**` |
| Italic | `*italic*` |
| Strikethrough | `~~text~~` |
| Inline code | `` `code` `` |
| Code blocks | ` ``` ` fenced or 4-space indent |
| Links | `[text](url)` |
| Images | `![alt](url)` |
| Lists | `- item` / `1. item` |
| Blockquotes | `> quote` |
| Horizontal rules | `---` / `***` |

## Installation

```bash
composer require monkeyscloud/monkeyslegion-markdown
```

## Usage

```php
use MonkeysLegion\Markdown\MarkdownRenderer;

$renderer = new MarkdownRenderer();
$html = $renderer->render('# Hello World

This is **bold** and *italic*.

- Item 1
- Item 2
');

echo $html;
```

## Headings and your own containers

```php
$renderer = new MarkdownRenderer(
    containers: ['install' => fn (string $html, string $title): string => '<div class="install">' . $html . '</div>'],
    headingIds: true,
);
$document = $renderer->document($markdown);

$document->html;
$document->headings; // [['level' => 2, 'id' => 'set-up', 'text' => 'Set up'], ...]
```

Escape `$title` before you print it: it is the author's text.

## Changed in 1.0.2

- Raw HTML in the source is now shown as text. Before, it reached the page.
- Links and images with other schemes, such as `javascript:`, keep their text and lose the address.

## In Templates

```php
@markdown($post->body)
```

## License

MIT © MonKeysCloud
