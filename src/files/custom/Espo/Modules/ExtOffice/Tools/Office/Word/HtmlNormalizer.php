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
use DOMXPath;

/**
 * PhpWord's HTML parser requires well-formed XML, ignores <style> blocks and classes,
 * and understands only some CSS notations.
 *
 * This class makes the template CSS usable by PhpWord. It contains no style of its own.
 *
 * - Converts any HTML fragment to a well-formed XHTML fragment.
 * - Copies the rules of the <style> blocks to the style attributes of the matching elements.
 *   Supported selectors: tag, .class, #id, tag.class, descendant ("a b"), and comma lists.
 * - Translates standard CSS to the notation PhpWord expects:
 *   "border: 1px solid #ccc" -> "border: 1px #CCCCCC solid", "#abc" -> "#AABBCC".
 * - Makes the images usable (see ImageProcessor).
 * - Turns into text the tables that PhpWord cannot place (e.g. in a list item), as it would fail.
 */
class HtmlNormalizer
{
    public function __construct(private ImageProcessor $imageProcessor) {}

    /**
     * The CSS of all <style> blocks of the HTML.
     */
    public function extractStyles(string $html): string
    {
        $dom = $this->load($html);

        $css = '';

        foreach ($dom->getElementsByTagName('style') as $node) {
            $css .= "\n" . $node->textContent;
        }

        return $css;
    }

    /**
     * Declarations of the "body" rules of a CSS (e.g. the default font of the document).
     *
     * @return array<string, string>
     */
    public function getBodyDeclarations(string $css): array
    {
        $result = [];

        foreach ($this->parseRules($css) as $rule) {
            if ($rule['selector'] === 'body') {
                $result = array_merge($result, $rule['declarations']);
            }
        }

        return $result;
    }

    /**
     * @param string $css A CSS to apply in addition to the <style> blocks of the HTML.
     * @param int $maxImageWidth The available width for the images, in pixels (0: no limit).
     */
    public function normalize(string $html, string $css = '', int $maxImageWidth = 0): string
    {
        if (trim($html) === '') {
            return '';
        }

        $dom = $this->load($html);

        foreach ($dom->getElementsByTagName('style') as $node) {
            $css .= "\n" . $node->textContent;
        }

        foreach (['style', 'script'] as $tagName) {
            foreach (iterator_to_array($dom->getElementsByTagName($tagName)) as $node) {
                $node->parentNode?->removeChild($node);
            }
        }

        if (trim($css) !== '') {
            $this->inlineCss($dom, $css);
        }

        $this->flattenUnsupportedTables($dom);

        $this->translateStyles($dom);

        $this->imageProcessor->process($dom, $maxImageWidth);

        $body = $dom->getElementsByTagName('body')->item(0);

        if (!$body) {
            return '';
        }

        $output = '';

        foreach ($body->childNodes as $node) {
            $output .= $dom->saveXML($node);
        }

        return $output;
    }

    /**
     * PhpWord fails on a table inside a list item, a link, a span, a heading, etc.
     * Such a table becomes lines of text: the cells of a row are separated with " | ".
     */
    private function flattenUnsupportedTables(DOMDocument $dom): void
    {
        $containers = [
            'li', 'span', 'a', 'b', 'strong', 'i', 'em', 'u', 'sup', 'sub', 'font', 'small',
            'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
        ];

        // From the innermost table, so that the nested ones are handled first.
        $tables = array_reverse(iterator_to_array($dom->getElementsByTagName('table')));

        foreach ($tables as $table) {
            if (!$table instanceof DOMElement || !$table->parentNode) {
                continue;
            }

            $unsupported = false;

            for ($parent = $table->parentNode; $parent instanceof DOMElement; $parent = $parent->parentNode) {
                if (in_array($parent->localName, ['td', 'th', 'body'])) {
                    break;
                }

                if (in_array($parent->localName, $containers)) {
                    $unsupported = true;

                    break;
                }
            }

            if (!$unsupported) {
                continue;
            }

            $span = $dom->createElement('span');

            foreach ($table->getElementsByTagName('tr') as $row) {
                $cells = [];

                foreach ($row->childNodes as $cell) {
                    if ($cell instanceof DOMElement && in_array($cell->localName, ['td', 'th'])) {
                        $cells[] = trim((string) preg_replace('/\s+/', ' ', $cell->textContent));
                    }
                }

                $span->appendChild($dom->createElement('br'));
                $span->appendChild($dom->createTextNode(implode(' | ', array_filter($cells, fn ($c) => $c !== ''))));
            }

            $table->parentNode->replaceChild($span, $table);
        }
    }

    private function load(string $html): DOMDocument
    {
        $dom = new DOMDocument('1.0', 'UTF-8');

        $previous = libxml_use_internal_errors(true);

        $dom->loadHTML(
            '<?xml encoding="UTF-8"><html><body>' . $html . '</body></html>',
            LIBXML_HTML_NODEFDTD
        );

        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $dom;
    }

    /**
     * @return array<int, array{selector: string, declarations: array<string, string>}>
     */
    private function parseRules(string $css): array
    {
        $css = (string) preg_replace('#/\*.*?\*/#s', '', $css);

        if (!preg_match_all('/([^{}]+)\{([^{}]*)\}/', $css, $matches, PREG_SET_ORDER)) {
            return [];
        }

        $rules = [];

        foreach ($matches as $match) {
            $declarations = $this->parseDeclarations($match[2]);

            if ($declarations === []) {
                continue;
            }

            foreach (explode(',', $match[1]) as $selector) {
                $selector = trim($selector);

                if ($selector === '' || $selector[0] === '@') {
                    continue;
                }

                $rules[] = ['selector' => $selector, 'declarations' => $declarations];
            }
        }

        return $rules;
    }

    private function inlineCss(DOMDocument $dom, string $css): void
    {
        $rules = [];

        foreach ($this->parseRules($css) as $order => $rule) {
            $xpath = $this->toXPath($rule['selector']);

            if ($xpath === null) {
                continue;
            }

            $rules[] = [
                'xpath' => $xpath,
                'specificity' => $this->getSpecificity($rule['selector']),
                'order' => $order,
                'declarations' => $rule['declarations'],
            ];
        }

        usort($rules, fn ($a, $b) => [$a['specificity'], $a['order']] <=> [$b['specificity'], $b['order']]);

        $domXPath = new DOMXPath($dom);

        /** @var array<int, array{0: DOMElement, 1: array<string, string>}> $map */
        $map = [];

        foreach ($rules as $rule) {
            $nodes = @$domXPath->query($rule['xpath']);

            if (!$nodes) {
                continue;
            }

            foreach ($nodes as $node) {
                if (!$node instanceof DOMElement) {
                    continue;
                }

                $key = spl_object_id($node);

                $map[$key][0] = $node;
                $map[$key][1] = array_merge($map[$key][1] ?? [], $rule['declarations']);
            }
        }

        foreach ($map as [$node, $declarations]) {
            // The inline style wins over the rules.
            $merged = array_merge($declarations, $this->parseDeclarations($node->getAttribute('style')));

            $node->setAttribute('style', $this->composeDeclarations($merged));
        }
    }

    /**
     * Translates the standard CSS notations that PhpWord does not understand.
     */
    private function translateStyles(DOMDocument $dom): void
    {
        $xpath = new DOMXPath($dom);

        foreach ($xpath->query('//*[@style]') ?: [] as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }

            $declarations = $this->parseDeclarations($node->getAttribute('style'));

            foreach ($declarations as $property => $value) {
                // PhpWord (Word) does not accept shortened hex colors.
                $value = (string) preg_replace_callback(
                    '/#([0-9a-f])([0-9a-f])([0-9a-f])\b/i',
                    fn ($m) => '#' . $m[1] . $m[1] . $m[2] . $m[2] . $m[3] . $m[3],
                    $value
                );

                if (preg_match('/^border(-top|-right|-bottom|-left)?$/', $property)) {
                    $value = $this->translateBorder($value);
                }

                $declarations[$property] = $value;
            }

            $node->setAttribute('style', $this->composeDeclarations($declarations));
        }

        // PhpWord makes a cell inherit the style of its table, including the table width
        // (every cell would get the width of the whole table). A width of 0 stops that:
        // the engine then computes the cell widths, and keeps those set by the template.
        foreach ($xpath->query('//td | //th') ?: [] as $node) {
            if (!$node instanceof DOMElement || $node->hasAttribute('width')) {
                continue;
            }

            $declarations = $this->parseDeclarations($node->getAttribute('style'));

            if (!isset($declarations['width'])) {
                $declarations['width'] = '0';

                $node->setAttribute('style', $this->composeDeclarations($declarations));
            }
        }
    }

    /**
     * "1px solid #ccc" (any order) -> "1px #CCCCCC solid" (the order PhpWord expects).
     */
    private function translateBorder(string $value): string
    {
        $width = null;
        $style = null;
        $color = null;

        foreach (preg_split('/\s+/', trim($value)) ?: [] as $part) {
            if (preg_match('/^\d+(\.\d+)?(px|pt|em|cm|mm)?$/i', $part)) {
                $width = $part;
            } else if (in_array(strtolower($part), ['none', 'solid', 'dashed', 'dotted', 'double', 'hidden'])) {
                $style = strtolower($part);
            } else {
                $color = $part;
            }
        }

        if ($width === null || $style === null) {
            return $value;
        }

        if ($style === 'none' || $style === 'hidden') {
            return '0px #000000 none';
        }

        return $width . ' ' . ($color ?? '#000000') . ' ' . $style;
    }

    /**
     * @return array<string, string>
     */
    private function parseDeclarations(string $text): array
    {
        $result = [];

        foreach (explode(';', $text) as $part) {
            $pos = strpos($part, ':');

            if ($pos === false) {
                continue;
            }

            $property = strtolower(trim(substr($part, 0, $pos)));
            $value = trim((string) preg_replace('/\s*!important\s*$/i', '', substr($part, $pos + 1)));

            if ($property !== '' && $value !== '') {
                $result[$property] = $value;
            }
        }

        return $result;
    }

    /**
     * @param array<string, string> $declarations
     */
    private function composeDeclarations(array $declarations): string
    {
        $style = '';

        foreach ($declarations as $property => $value) {
            $style .= $property . ':' . $value . ';';
        }

        return $style;
    }

    private function getSpecificity(string $selector): int
    {
        return substr_count($selector, '#') * 100 +
            substr_count($selector, '.') * 10 +
            preg_match_all('/(^|\s)[a-z][a-z0-9]*/i', $selector);
    }

    private function toXPath(string $selector): ?string
    {
        $parts = preg_split('/\s+/', trim($selector)) ?: [];

        $xpath = '';

        foreach ($parts as $part) {
            if (!preg_match('/^([a-z][a-z0-9]*|\*)?((?:[.#][\w-]+)*)$/i', $part, $m)) {
                // Unsupported selector (>, +, :hover, [attr]...).
                return null;
            }

            $tag = $m[1] !== '' ? strtolower($m[1]) : '*';

            $conditions = '';

            if (preg_match_all('/([.#])([\w-]+)/', $m[2], $items, PREG_SET_ORDER)) {
                foreach ($items as $item) {
                    $conditions .= $item[1] === '.' ?
                        "[contains(concat(' ', normalize-space(@class), ' '), ' {$item[2]} ')]" :
                        "[@id='{$item[2]}']";
                }
            }

            $xpath .= '//' . $tag . $conditions;
        }

        return $xpath === '' ? null : '/' . $xpath;
    }
}
