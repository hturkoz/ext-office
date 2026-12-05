<?php
/**
 * This file is part of the Hanefi Turkoz - ext-office - EspoCRM extension.
 *
 * Hanefi Turkoz - hanefi.turkoz@gmail.com
 * Copyright (C) 2026 - * Hanefi Turkoz
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 *
 * The interactive user interfaces in modified source and object code versions
 * of this program must display Appropriate Legal Notices, as required under
 * Section 5 of the GNU Affero General Public License version 3.
 */

namespace Espo\Modules\ExtOffice\Tools\Office\Word;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Log;
use Espo\Modules\ExtOffice\Tools\Office\Engine;
use Espo\ORM\Entity;
use Espo\Tools\Pdf\Data;
use Espo\Tools\Pdf\Dompdf\HtmlComposer;
use Espo\Tools\Pdf\Params;
use Espo\Tools\Pdf\Template;
use PhpOffice\PhpWord\Element\AbstractContainer;
use PhpOffice\PhpWord\Element\Table;
use PhpOffice\PhpWord\Element\Section;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\Settings;
use PhpOffice\PhpWord\Shared\Converter;
use PhpOffice\PhpWord\Shared\Html;
use PhpOffice\PhpWord\SimpleType\TblWidth;
use PhpOffice\PhpWord\Style\Table as TableStyle;
use RuntimeException;
use ZipArchive;

/**
 * Prints an entity to a Word document (docx).
 *
 * It honors the parameters of the Template, like the PDF engines do: the body, the header and
 * the footer (with their positions), the page format and orientation, the margins, the font,
 * the title, and the CSS ("style" field).
 *
 * The code contains no style of its own: fonts, colors, sizes, borders and column widths
 * come from the CSS of the template (the "style" field, a <style> block, classes, style attributes).
 */
class WordEngine implements Engine
{
    private const WORD_NS = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    private const VML_NS = 'urn:schemas-microsoft-com:vml';

    /** The default left + right margins of a Word cell, in twips. */
    private const CELL_PADDING = 216;

    /** Replaces the page number tag of the header / footer, until it is turned into a Word field. */
    private const PAGE_NUMBER_TOKEN = '%%PAGE_NUMBER%%';

    /** `<br pagebreak="true">` (the core turns it into the div) or a div with a CSS page-break. */
    private const PAGE_BREAK_PATTERN =
        '#<br\s+pagebreak\s*=\s*["\']true["\']\s*/?>|<div[^>]*page-break-(?:after|before)\s*:\s*always[^>]*>\s*</div>#i';

    public function __construct(
        private HtmlComposer $htmlComposer,
        private HtmlNormalizer $htmlNormalizer,
        private Config $config,
        private Log $log,
    ) {}

    public function print(Template $template, Entity $entity, Params $params, Data $data): string
    {
        // Placeholders ({{...}}, #each, iterate, #if, formulas, lookups) are resolved by the core,
        // as well as the title, and the CSS: the core one and the "style" field of the template.
        $headHtml = $this->htmlComposer->composeHead($template, $entity);
        $headerFooterHtml = $this->htmlComposer->composeHeaderFooter($template, $entity, $params, $data);
        $mainHtml = $this->htmlComposer->composeMain($template, $entity, $params, $data);

        // Without escaping, a "&" or a "<" in the data makes the document invalid.
        $previousEscaping = Settings::isOutputEscapingEnabled();
        $previousTempDir = Settings::getTempDir();

        // PhpWord writes a file for every image and never removes it: a directory of its own.
        $tempDir = $this->createTempDir();

        Settings::setOutputEscapingEnabled(true);
        Settings::setTempDir($tempDir);

        try {
            return $this->build($template, $headHtml, $headerFooterHtml, $mainHtml);
        } finally {
            Settings::setOutputEscapingEnabled($previousEscaping);
            Settings::setTempDir($previousTempDir);

            $this->removeTempDir($tempDir);
        }
    }

    private function createTempDir(): string
    {
        $path = sys_get_temp_dir() . '/espo-office-' . bin2hex(random_bytes(8));

        if (!mkdir($path, 0700) && !is_dir($path)) {
            throw new RuntimeException("Could not create a temp directory.");
        }

        return $path;
    }

    private function removeTempDir(string $path): void
    {
        foreach (glob($path . '/*') ?: [] as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }

        @rmdir($path);
    }

    private function build(Template $template, string $headHtml, string $headerFooterHtml, string $mainHtml): string
    {
        // The CSS of the core and of the template, then the <style> blocks of the body.
        // They are read from the whole HTML, so that they also apply after a page break.
        $css = $this->htmlNormalizer->extractStyles($headHtml) .
            $this->htmlNormalizer->extractStyles($mainHtml);

        $phpWord = new PhpWord();

        $this->applyDocumentDefaults($phpWord, $template, $css);
        $this->applyTitle($phpWord, $headHtml);

        // h1-h6 reference the styles "Heading1".."Heading6": they must exist, otherwise some
        // readers lose the page breaks. They carry no formatting, the look comes from the CSS.
        for ($level = 1; $level <= 6; $level++) {
            $phpWord->addTitleStyle($level, [], []);
        }

        $section = $phpWord->addSection($this->getSectionOptions($template));

        $sectionStyle = $section->getStyle();

        $contentWidth = (int) ($sectionStyle->getPageSizeW()
            - $sectionStyle->getMarginLeft()
            - $sectionStyle->getMarginRight());

        // The width available for the images, in pixels (1 px = 15 twips).
        $imageWidth = (int) floor($contentWidth / 15);

        $this->addHeaderAndFooter($section, $headerFooterHtml, $css, $imageWidth);

        $chunks = preg_split(self::PAGE_BREAK_PATTERN, $mainHtml) ?: [$mainHtml];

        foreach ($chunks as $i => $chunk) {
            if ($i > 0) {
                $section->addPageBreak();
            }

            $html = $this->htmlNormalizer->normalize($chunk, $css, $imageWidth);

            if ($html === '') {
                continue;
            }

            $this->addHtml($section, $html);
        }

        $this->prepareTables($section->getElements());

        return $this->write($phpWord, $contentWidth);
    }

    /**
     * Converts an HTML to elements. A content that PhpWord cannot convert must not make the whole
     * document fail: what was added of it is removed, and its text is added instead.
     */
    private function addHtml(AbstractContainer $container, string $html): void
    {
        $count = $container->countElements();

        try {
            // Preserve the white spaces: otherwise "<b>a</b> <i>b</i>" loses its space.
            Html::addHtml($container, $html, false, true);
        } catch (\Throwable $e) {
            $this->log->warning("Print to Word: a part of the template could not be converted, " .
                "only its text is printed. " . $e->getMessage());

            if (!$this->removeElementsAfter($container, $count)) {
                return;
            }

            foreach ($this->toLines($html) as $line) {
                $container->addText($line);
            }
        }
    }

    /**
     * @return bool False if the elements could not be removed (the text is then not added twice).
     */
    private function removeElementsAfter(AbstractContainer $container, int $count): bool
    {
        if (!property_exists(AbstractContainer::class, 'elements')) {
            return false;
        }

        \Closure::bind(function () use ($count): void {
            /** @noinspection PhpUndefinedFieldInspection */
            $this->elements = array_slice($this->elements, 0, $count);
        }, $container, AbstractContainer::class)();

        return true;
    }

    /**
     * @return string[]
     */
    private function toLines(string $html): array
    {
        $html = (string) preg_replace('#</?(br|p|div|tr|li|h[1-6]|table)\b[^>]*>#i', "\n", $html);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return array_values(array_filter(
            array_map(fn ($line) => trim((string) preg_replace('/[ \t]+/', ' ', $line)), explode("\n", $text)),
            fn ($line) => $line !== ''
        ));
    }

    /**
     * Page format (a standard one, or custom), orientation, margins, header and footer positions.
     * The template values are in millimeters.
     *
     * @return array<string, mixed>
     */
    private function getSectionOptions(Template $template): array
    {
        $options = [];

        // The sizes come before the orientation, which swaps them if needed.
        if ($template->getPageFormat() === Template::PAGE_FORMAT_CUSTOM) {
            $options['pageSizeW'] = $this->mmToTwip($template->getPageWidth());
            $options['pageSizeH'] = $this->mmToTwip($template->getPageHeight());
        } else {
            $options['paperSize'] = $template->getPageFormat();
        }

        $options['orientation'] = $template->getPageOrientation() === Template::PAGE_ORIENTATION_PORTRAIT ?
            'portrait' : 'landscape';

        $options['marginTop'] = $this->mmToTwip($template->getTopMargin());
        $options['marginBottom'] = $this->mmToTwip($template->getBottomMargin());
        $options['marginLeft'] = $this->mmToTwip($template->getLeftMargin());
        $options['marginRight'] = $this->mmToTwip($template->getRightMargin());

        // Distance from the page edge to the header / the footer.
        if ($template->getHeaderPosition() > 0) {
            $options['headerHeight'] = $this->mmToTwip($template->getHeaderPosition());
        }

        if ($template->getFooterPosition() > 0) {
            $options['footerHeight'] = $this->mmToTwip($template->getFooterPosition());
        }

        return $options;
    }

    private function mmToTwip(float $value): int
    {
        return (int) round(Converter::cmToTwip($value / 10));
    }

    /**
     * The document title (the core renders its placeholders).
     */
    private function applyTitle(PhpWord $phpWord, string $headHtml): void
    {
        if (!preg_match('#<title>(.*?)</title>#s', $headHtml, $matches)) {
            return;
        }

        $title = html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');

        $phpWord->getDocInfo()->setTitle($title);
    }

    /**
     * The header and the footer are rendered by the core (<header>...</header><footer>...</footer>),
     * only if the template prints them.
     */
    private function addHeaderAndFooter(Section $section, string $headerFooterHtml, string $css, int $imageWidth): void
    {
        $tag = '<span class="page-number"></span>';

        if (preg_match('#<header>(.*?)</header>#s', $headerFooterHtml, $matches)) {
            $html = $this->htmlNormalizer->normalize(
                str_replace($tag, self::PAGE_NUMBER_TOKEN, $matches[1]),
                $css,
                $imageWidth
            );

            if ($html !== '') {
                $header = $section->addHeader();

                $this->addHtml($header, $html);

                $this->prepareTables($header->getElements());
            }
        }

        if (preg_match('#<footer>(.*?)</footer>#s', $headerFooterHtml, $matches)) {
            $html = $this->htmlNormalizer->normalize(
                str_replace($tag, self::PAGE_NUMBER_TOKEN, $matches[1]),
                $css,
                $imageWidth
            );

            if ($html !== '') {
                $footer = $section->addFooter();

                $this->addHtml($footer, $html);

                $this->prepareTables($footer->getElements());
            }
        }
    }

    /**
     * The default font of the document: the "body" rule of the CSS, then the font of the template,
     * then the font set in the settings (the same order as for the PDF).
     * The default size is the one of the "body" rule of the CSS (the core sets it from the settings).
     */
    private function applyDocumentDefaults(PhpWord $phpWord, Template $template, string $css): void
    {
        $body = $this->htmlNormalizer->getBodyDeclarations($css);

        $family = $body['font-family'] ?? $template->getFontFace() ?? $this->config->get('pdfFontFace');

        if ($family) {
            $name = trim(explode(',', (string) $family)[0], " \t\"'");

            if ($name !== '') {
                $phpWord->setDefaultFontName($name);
            }
        }

        $size = $body['font-size'] ?? null;

        if ($size && preg_match('/^\d+(\.\d+)?(px|pt|em|cm|mm)?$/i', $size)) {
            $points = Converter::cssToPoint($size);

            if ($points > 0) {
                $phpWord->setDefaultFontSize($points);
            }
        }
    }

    /**
     * Every table gets a width (so that it is written) and a fixed layout.
     * The widths are computed later, in the generated XML.
     *
     * @param iterable<mixed> $elements
     */
    private function prepareTables(iterable $elements): void
    {
        foreach ($elements as $element) {
            if (!$element instanceof Table) {
                continue;
            }

            $style = $element->getStyle();

            if ($style instanceof TableStyle) {
                if (!$style->getWidth()) {
                    $style->setUnit(TblWidth::PERCENT);
                    $style->setWidth(5000); // 100% (fiftieths of a percent).
                }

                $style->setLayout(TableStyle::LAYOUT_FIXED);
            }

            foreach ($element->getRows() as $row) {
                foreach ($row->getCells() as $cell) {
                    $this->prepareTables($cell->getElements());
                }
            }
        }
    }

    private function write(PhpWord $phpWord, int $contentWidth): string
    {
        $path = tempnam(sys_get_temp_dir(), 'espo-office-');

        if ($path === false) {
            throw new RuntimeException("Could not create a temp file.");
        }

        try {
            IOFactory::createWriter($phpWord, 'Word2007')->save($path);

            $this->fixDocumentXml($path, $contentWidth);

            $contents = file_get_contents($path);

            if ($contents === false) {
                throw new RuntimeException("Could not read the generated file.");
            }

            return $contents;
        } finally {
            @unlink($path);
        }
    }

    /**
     * The generated XML is fixed in the document, the headers and the footers:
     * - table widths: PhpWord writes them in a way that Word does not render well (the table grid
     *   has no width, and a width in percent has no meaning for a fixed layout). Every table gets
     *   its final width in twips: the width of the template (e.g. 100%, 80%) relative to the
     *   available width, and for the columns the widths set in the template (e.g. 35%), the other
     *   columns sharing the rest equally;
     * - w:noWrap is dropped, so that text can wrap in cells;
     * - the page number tag of the header / footer becomes a Word field;
     * - the page size and the margins are whole numbers, as Word requires.
     */
    private function fixDocumentXml(string $path, int $contentWidth): void
    {
        $zip = new ZipArchive();

        if ($zip->open($path) !== true) {
            throw new RuntimeException("Could not open the generated file.");
        }

        $names = [];

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);

            if (preg_match('#^word/(document|header\d*|footer\d*)\.xml$#', $name)) {
                $names[] = $name;
            }
        }

        foreach ($names as $name) {
            $this->fixPart($zip, $name, $contentWidth);
        }

        $zip->close();
    }

    private function fixPart(ZipArchive $zip, string $name, int $contentWidth): void
    {
        $xml = $zip->getFromName($name);

        if ($xml === false) {
            return;
        }

        $dom = new DOMDocument();

        if (!$dom->loadXML($xml)) {
            return;
        }

        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('w', self::WORD_NS);
        $xpath->registerNamespace('v', self::VML_NS);

        foreach (iterator_to_array($xpath->query('//w:noWrap') ?: []) as $node) {
            $node->parentNode?->removeChild($node);
        }

        foreach ($xpath->query('//w:pgSz | //w:pgMar') ?: [] as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }

            foreach (iterator_to_array($node->attributes) as $attribute) {
                if (is_numeric($attribute->value)) {
                    $attribute->value = (string) (int) round((float) $attribute->value);
                }
            }
        }

        $this->replacePageNumbers($dom, $xpath);

        if ($contentWidth > 0) {
            foreach ($xpath->query('//w:tbl[not(ancestor::w:tbl)]') ?: [] as $table) {
                $this->fixTable($dom, $xpath, $table, $contentWidth);
            }
        }

        $zip->addFromString($name, (string) $dom->saveXML());
    }

    /**
     * Turns the page number token into a PAGE field. The formatting of the run is kept.
     */
    private function replacePageNumbers(DOMDocument $dom, DOMXPath $xpath): void
    {
        $runs = $xpath->query("//w:r[w:t[contains(., '" . self::PAGE_NUMBER_TOKEN . "')]]");

        foreach ($runs ? iterator_to_array($runs) : [] as $run) {
            $textNode = $xpath->query('w:t', $run)->item(0);

            if (!$textNode || !$run->parentNode) {
                continue;
            }

            $parts = explode(self::PAGE_NUMBER_TOKEN, $textNode->textContent);

            foreach ($parts as $i => $part) {
                if ($part !== '') {
                    $copy = $run->cloneNode(true);

                    $copyText = $xpath->query('w:t', $copy)->item(0);

                    while ($copyText->firstChild) {
                        $copyText->removeChild($copyText->firstChild);
                    }

                    $copyText->appendChild($dom->createTextNode($part));

                    $run->parentNode->insertBefore($copy, $run);
                }

                if ($i < count($parts) - 1) {
                    $field = $dom->createElementNS(self::WORD_NS, 'w:fldSimple');
                    $field->setAttributeNS(self::WORD_NS, 'w:instr', ' PAGE ');

                    $fieldRun = $dom->createElementNS(self::WORD_NS, 'w:r');

                    $properties = $xpath->query('w:rPr', $run)->item(0);

                    if ($properties) {
                        $fieldRun->appendChild($properties->cloneNode(true));
                    }

                    $text = $dom->createElementNS(self::WORD_NS, 'w:t');
                    $text->appendChild($dom->createTextNode('1'));

                    $fieldRun->appendChild($text);
                    $field->appendChild($fieldRun);

                    $run->parentNode->insertBefore($field, $run);
                }
            }

            $run->parentNode->removeChild($run);
        }
    }

    private function fixTable(DOMDocument $dom, DOMXPath $xpath, DOMNode $table, int $availableWidth): void
    {
        $tableWidth = $this->fixTableWidth($xpath, $table, $availableWidth);

        $rows = $xpath->query('w:tr', $table);
        $grid = $xpath->query('w:tblGrid', $table)->item(0);

        if (!$rows || !$rows->length || !$grid instanceof DOMElement) {
            return;
        }

        $widths = $this->getColumnWidths($xpath, $rows->item(0), $tableWidth);

        if ($widths === []) {
            return;
        }

        while ($grid->firstChild) {
            $grid->removeChild($grid->firstChild);
        }

        foreach ($widths as $width) {
            $col = $dom->createElementNS(self::WORD_NS, 'w:gridCol');
            $col->setAttributeNS(self::WORD_NS, 'w:w', (string) $width);

            $grid->appendChild($col);
        }

        foreach ($rows as $row) {
            $index = 0;

            foreach ($xpath->query('w:tc', $row) ?: [] as $cell) {
                $span = $this->getSpan($xpath, $cell);

                $cellWidth = (int) array_sum(array_slice($widths, $index, $span));

                $index += $span;

                $this->setCellWidth($dom, $xpath, $cell, $cellWidth);
                $this->capImages($xpath, $cell, $cellWidth);

                // Tables nested in the cell: relative to the cell.
                foreach ($xpath->query('w:tbl', $cell) ?: [] as $nested) {
                    $this->fixTable($dom, $xpath, $nested, $cellWidth);
                }
            }
        }
    }

    /**
     * @return int The table width, in twips.
     */
    private function fixTableWidth(DOMXPath $xpath, DOMNode $table, int $availableWidth): int
    {
        $node = $xpath->query('w:tblPr/w:tblW', $table)->item(0);

        if (!$node instanceof DOMElement) {
            return $availableWidth;
        }

        $width = (int) $node->getAttributeNS(self::WORD_NS, 'w');
        $type = $node->getAttributeNS(self::WORD_NS, 'type');

        $result = $availableWidth;

        if ($width > 0 && $type === 'dxa') {
            $result = min($width, $availableWidth);
        }

        if ($width > 0 && $type === 'pct') {
            $result = (int) round($availableWidth * $width / 5000);
        }

        $node->setAttributeNS(self::WORD_NS, 'w:w', (string) $result);
        $node->setAttributeNS(self::WORD_NS, 'w:type', 'dxa');

        return $result;
    }

    /**
     * Column widths (twips), taken from the first row.
     * Widths set in the template are kept, other columns share what is left equally.
     *
     * @return int[]
     */
    private function getColumnWidths(DOMXPath $xpath, DOMNode $firstRow, int $tableWidth): array
    {
        $known = [];

        foreach ($xpath->query('w:tc', $firstRow) ?: [] as $cell) {
            $span = $this->getSpan($xpath, $cell);
            $width = $this->getExplicitCellWidth($xpath, $cell, $tableWidth);

            for ($i = 0; $i < $span; $i++) {
                $known[] = $width !== null ? (int) round($width / $span) : null;
            }
        }

        if ($known === []) {
            return [];
        }

        $unknownKeys = array_keys(array_filter($known, fn ($w) => $w === null));

        if ($unknownKeys === []) {
            return $known;
        }

        $each = intdiv(max(0, $tableWidth - (int) array_sum($known)), count($unknownKeys));

        foreach ($unknownKeys as $key) {
            $known[$key] = $each;
        }

        return $known;
    }

    private function getExplicitCellWidth(DOMXPath $xpath, DOMNode $cell, int $tableWidth): ?int
    {
        $node = $xpath->query('w:tcPr/w:tcW', $cell)->item(0);

        if (!$node instanceof DOMElement) {
            return null;
        }

        $width = (int) $node->getAttributeNS(self::WORD_NS, 'w');

        if ($width <= 0) {
            return null;
        }

        return match ($node->getAttributeNS(self::WORD_NS, 'type')) {
            'pct' => (int) round($tableWidth * $width / 5000),
            'dxa' => $width,
            default => null,
        };
    }

    private function getSpan(DOMXPath $xpath, DOMNode $cell): int
    {
        $node = $xpath->query('w:tcPr/w:gridSpan', $cell)->item(0);

        return $node instanceof DOMElement ?
            max(1, (int) $node->getAttributeNS(self::WORD_NS, 'val')) : 1;
    }

    /**
     * An image of a cell does not exceed the cell (the page width was applied before).
     */
    private function capImages(DOMXPath $xpath, DOMNode $cell, int $cellWidth): void
    {
        // 1 px = 15 twips.
        $maxWidth = (int) floor(max(0, $cellWidth - self::CELL_PADDING) / 15);

        if ($maxWidth <= 0) {
            return;
        }

        foreach ($xpath->query('w:p/w:r/w:pict/v:shape', $cell) ?: [] as $shape) {
            if (!$shape instanceof DOMElement) {
                continue;
            }

            $style = $shape->getAttribute('style');

            if (
                !preg_match('/width:\s*([\d.]+)px/', $style, $width) ||
                !preg_match('/height:\s*([\d.]+)px/', $style, $height) ||
                (float) $width[1] <= $maxWidth
            ) {
                continue;
            }

            $newHeight = max(1, (int) round((float) $height[1] * $maxWidth / (float) $width[1]));

            $style = (string) preg_replace('/width:\s*[\d.]+px/', 'width:' . $maxWidth . 'px', $style, 1);
            $style = (string) preg_replace('/height:\s*[\d.]+px/', 'height:' . $newHeight . 'px', $style, 1);

            $shape->setAttribute('style', $style);
        }
    }

    private function setCellWidth(DOMDocument $dom, DOMXPath $xpath, DOMNode $cell, int $width): void
    {
        $node = $xpath->query('w:tcPr/w:tcW', $cell)->item(0);

        if (!$node instanceof DOMElement) {
            $properties = $xpath->query('w:tcPr', $cell)->item(0);

            if (!$properties instanceof DOMElement) {
                $properties = $dom->createElementNS(self::WORD_NS, 'w:tcPr');

                $cell->insertBefore($properties, $cell->firstChild);
            }

            $node = $dom->createElementNS(self::WORD_NS, 'w:tcW');

            // w:tcW comes first in w:tcPr.
            $properties->insertBefore($node, $properties->firstChild);
        }

        $node->setAttributeNS(self::WORD_NS, 'w:w', (string) $width);
        $node->setAttributeNS(self::WORD_NS, 'w:type', 'dxa');
    }
}
