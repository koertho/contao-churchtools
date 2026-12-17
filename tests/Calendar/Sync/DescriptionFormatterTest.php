<?php

declare(strict_types=1);

namespace Koertho\ContaoChurchTools\Tests\Calendar\Sync;

use Koertho\ContaoChurchTools\Calendar\Sync\DescriptionFormatter;
use PHPUnit\Framework\TestCase;

final class DescriptionFormatterTest extends TestCase
{
    private DescriptionFormatter $formatter;

    protected function setUp(): void
    {
        $this->formatter = new DescriptionFormatter();
    }

    public function testConvertsMarkdownFormattingAndLineBreaks(): void
    {
        $source = implode("\n", [
            'First paragraph with **bold**, *italic* and ~~strike~~.',
            "Line 1\nLine 2\\\nLine 3",
            '',
            '- Item 1',
            '- Item 2',
            '',
            '2. Second item',
            '',
            '[Example](https://example.org "Site") and https://example.org/auto and mail@example.org',
            '',
            '| Col A | Col B |',
            '| --- | --- |',
            '| 1 | 2 |',
        ]);

        $formatted = $this->formatter->format($source);

        self::assertStringContainsString('<p>First paragraph with <strong>bold</strong>, <em>italic</em> and <del>strike</del>.<br />', $formatted);
        self::assertStringContainsString("Line 1<br />\nLine 2<br />\nLine 3</p>", $formatted);
        self::assertStringNotContainsString('<br /><br />', $formatted);
        self::assertStringContainsString("<ul>\n<li>Item 1</li>\n<li>Item 2</li>\n</ul>", $formatted);
        self::assertStringContainsString('<ol start="2">'."\n<li>Second item</li>\n</ol>", $formatted);
        self::assertStringContainsString('<a href="https://example.org" title="Site">Example</a>', $formatted);
        self::assertStringContainsString('<a href="https://example.org/auto">https://example.org/auto</a>', $formatted);
        self::assertStringContainsString('<a href="mailto:mail&#64;example.org">mail&#64;example.org</a>', $formatted);
        self::assertStringContainsString('<table>', $formatted);
        self::assertStringContainsString('<th>Col A</th>', $formatted);
        self::assertStringContainsString('<td>1</td>', $formatted);
    }

    public function testConvertsMixedMarkdownAndSafeHtml(): void
    {
        $source = implode("\n\n", [
            "**Termine:**\\\n• 14.01.2027\\\n• 11.02.2027",
            '<b>Hinweis:</b> <i>Wichtig</i> <a href="https://example.org/info">Details</a>',
            '<br />',
            '*„Suchet der Stadt Bestes“* (Jeremia 29,7)',
        ]);

        $formatted = $this->formatter->format($source);

        self::assertStringContainsString("<p><strong>Termine:</strong><br />\n• 14.01.2027<br />\n• 11.02.2027</p>", $formatted);
        self::assertStringContainsString('<p><b>Hinweis:</b> <i>Wichtig</i> <a href="https://example.org/info">Details</a></p>', $formatted);
        self::assertStringContainsString("\n<br />\n", $formatted);
        self::assertStringContainsString('<p><em>„Suchet der Stadt Bestes“</em> (Jeremia 29,7)</p>', $formatted);
        self::assertStringNotContainsString('&lt;br /&gt;', $formatted);
        self::assertStringNotContainsString('**', $formatted);
    }

    public function testStripsUnsafeHtmlAttributesAndSchemes(): void
    {
        $source = implode("\n\n", [
            'Hello <script>alert(1)</script> **world** <style>body{display:none}</style>',
            '<iframe src="https://evil.example"></iframe><svg onload="alert(1)"></svg><form><input></form>',
            '<b onclick="alert(1)" style="color:red">bold</b>',
            '[click](javascript:alert(1)) <a href="javascript:alert(2)">html</a> [rel](/contao) [ok](https://example.org)',
            'Image ![alt](https://evil.example/p.png) <img src="x" onerror="alert(1)"> end',
            'Before <!-- hidden comment -->Visible',
        ]);

        $formatted = $this->formatter->format($source);

        self::assertStringContainsString('<strong>world</strong>', $formatted);
        self::assertStringContainsString('<b>bold</b>', $formatted);
        self::assertStringContainsString('<a href="https://example.org">ok</a>', $formatted);
        self::assertStringContainsString('<p>Before Visible</p>', $formatted);
        self::assertStringNotContainsString('<script', $formatted);
        self::assertStringNotContainsString('alert(1)', $formatted);
        self::assertStringNotContainsString('<style', $formatted);
        self::assertStringNotContainsString('<iframe', $formatted);
        self::assertStringNotContainsString('<svg', $formatted);
        self::assertStringNotContainsString('<form', $formatted);
        self::assertStringNotContainsString('<input', $formatted);
        self::assertStringNotContainsString('<img', $formatted);
        self::assertStringNotContainsString('onclick', $formatted);
        self::assertStringNotContainsString('style=', $formatted);
        self::assertStringNotContainsString('javascript:', $formatted);
        self::assertStringNotContainsString('href="/contao"', $formatted);
        self::assertStringNotContainsString('hidden comment', $formatted);
    }

    public function testUnwrapsHarmlessWrapperTagsWithoutStyles(): void
    {
        $source = '<span style="color:red">Important</span> <font color="blue">Legacy</font> <section><div>Block</div></section>';

        $formatted = $this->formatter->format($source);

        self::assertStringContainsString('Important Legacy', $formatted);
        self::assertStringContainsString('<div>Block</div>', $formatted);
        self::assertStringNotContainsString('<span', $formatted);
        self::assertStringNotContainsString('<font', $formatted);
        self::assertStringNotContainsString('<section', $formatted);
        self::assertStringNotContainsString('style=', $formatted);
        self::assertStringNotContainsString('color=', $formatted);
    }

    public function testNeutralizesContaoInsertTagsAfterSanitization(): void
    {
        $source = 'Host: {{env::host}} and {<script></script>{user::email}} and [l](https://example.org/{{env::host}})';

        $formatted = $this->formatter->format($source);

        self::assertStringContainsString('&#123;&#123;env::host&#125;&#125;', $formatted);
        self::assertStringContainsString('&#123;&#123;user::email&#125;&#125;', $formatted);
        self::assertStringNotContainsString('{{', $formatted);
        self::assertStringNotContainsString('}}', $formatted);
        self::assertStringNotContainsString('<script', $formatted);
    }

    public function testEmptyWhitespaceAndScriptOnlyInputsReturnEmptyString(): void
    {
        self::assertSame('', $this->formatter->format(''));
        self::assertSame('', $this->formatter->format("   \n\t  "));
        self::assertSame('', $this->formatter->format('<script>alert(1)</script>'));
        self::assertSame('', $this->formatter->sanitize(''));
        self::assertSame('', $this->formatter->sanitize("   \n\t  "));
        self::assertSame('', $this->formatter->sanitize('<script>alert(1)</script>'));
    }

    public function testSanitizeIsIdempotentOnFormattedOutput(): void
    {
        $source = "**Titel:**\nText mit *Kursiv* & <b>HTML</b>\n\n[Link](https://example.org) {{env::host}}";
        $formatted = $this->formatter->format($source);

        self::assertSame($formatted, $this->formatter->sanitize($formatted));
    }

    public function testRejectsOversizedRawInputWithoutSilentTruncation(): void
    {
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('formatting limits');
        $this->formatter->format(str_repeat('a', DescriptionFormatter::MAX_INPUT_BYTES + 1));
    }

    public function testRejectsOversizedConvertedHtmlWithoutSilentTruncation(): void
    {
        $source = str_repeat("https://a.de\n\n", 10_000);
        self::assertLessThanOrEqual(DescriptionFormatter::MAX_INPUT_BYTES, strlen($source));

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('formatting limits');
        $this->formatter->format($source);
    }

    public function testStrippedMarkupLargerThanStorageLimitDoesNotTruncateTrailingText(): void
    {
        $source = '<style>'.str_repeat('a', 70_000)."</style>\n\nKeep me";

        self::assertSame('<p>Keep me</p>', $this->formatter->format($source));
    }
}
