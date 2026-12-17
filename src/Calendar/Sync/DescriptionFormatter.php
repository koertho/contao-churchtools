<?php

declare(strict_types=1);

namespace Koertho\ContaoChurchTools\Calendar\Sync;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\Autolink\AutolinkExtension;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\Strikethrough\StrikethroughExtension;
use League\CommonMark\Extension\Table\TableExtension;
use League\CommonMark\MarkdownConverter;
use League\CommonMark\Util\HtmlFilter;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/** Converts ChurchTools Markdown and safe HTML into sanitized, insert-tag-safe HTML. */
final class DescriptionFormatter
{
    public const MAX_INPUT_BYTES = 262_144;

    private const ALLOWED_ELEMENTS = [
        'p', 'br', 'hr', 'div',
        'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
        'ul', 'li', 'blockquote', 'pre', 'code',
        'table', 'thead', 'tbody', 'tfoot', 'tr',
        'dl', 'dt', 'dd',
        'strong', 'b', 'em', 'i', 'u', 's', 'del', 'ins',
        'sub', 'sup', 'small', 'mark', 'q', 'cite', 'kbd', 'wbr',
    ];

    private const UNWRAPPED_ELEMENTS = [
        'span', 'font', 'section', 'article', 'header', 'footer', 'main', 'center',
    ];

    private ?MarkdownConverter $converter = null;
    private ?HtmlSanitizer $sanitizer = null;

    /** Converts Markdown and mixed source HTML to sanitized HTML. */
    public function format(string $source): string
    {
        if (strlen($source) > self::MAX_INPUT_BYTES) {
            throw new \DomainException('Source description exceeds supported formatting limits.');
        }

        if (trim($source) === '') {
            return '';
        }

        $html = $this->converter()->convert($source)->getContent();
        if (strlen($html) > self::MAX_INPUT_BYTES) {
            throw new \DomainException('Source description exceeds supported formatting limits.');
        }

        return $this->sanitize($html);
    }

    /** Sanitizes HTML and neutralizes Contao insert-tag braces without parsing Markdown. */
    public function sanitize(string $html): string
    {
        if (trim($html) === '') {
            return '';
        }

        $clean = trim($this->sanitizer()->sanitize($html));

        return $clean === '' ? '' : str_replace(['{', '}'], ['&#123;', '&#125;'], $clean);
    }

    private function converter(): MarkdownConverter
    {
        if ($this->converter !== null) {
            return $this->converter;
        }

        $environment = new Environment([
            'html_input' => HtmlFilter::ALLOW,
            'allow_unsafe_links' => false,
            'max_nesting_level' => 25,
            'max_delimiters_per_line' => 500,
            'table' => [
                'max_autocompleted_cells' => 1_000,
            ],
            'renderer' => [
                'soft_break' => "<br>\n",
            ],
        ]);

        $environment->addExtension(new CommonMarkCoreExtension());
        $environment->addExtension(new AutolinkExtension());
        $environment->addExtension(new StrikethroughExtension());
        $environment->addExtension(new TableExtension());

        return $this->converter = new MarkdownConverter($environment);
    }

    private function sanitizer(): HtmlSanitizer
    {
        if ($this->sanitizer !== null) {
            return $this->sanitizer;
        }

        $config = (new HtmlSanitizerConfig())
            ->withMaxInputLength(self::MAX_INPUT_BYTES)
            ->allowLinkSchemes(['http', 'https', 'mailto', 'tel'])
            ->allowRelativeLinks(false)
            ->allowElement('a', ['href', 'title'])
            ->allowElement('abbr', ['title'])
            ->allowElement('ol', ['start'])
            ->allowElement('th', ['colspan', 'rowspan'])
            ->allowElement('td', ['colspan', 'rowspan']);

        foreach (self::ALLOWED_ELEMENTS as $element) {
            $config = $config->allowElement($element);
        }

        foreach (self::UNWRAPPED_ELEMENTS as $element) {
            $config = $config->blockElement($element);
        }

        return $this->sanitizer = new HtmlSanitizer($config);
    }
}
