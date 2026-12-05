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

/**
 * Converts a simple SVG to a PNG, with GD. Word cannot use SVG images here.
 *
 * It supports what the core generates for barcodes and QR codes: rect, polygon and rectilinear
 * paths (M, L, H, V, Z, absolute and relative), with fill colors. Anything else (curves,
 * gradients, text, transforms, circles...) is not supported: the conversion then returns null,
 * as a partial rendering would be misleading.
 */
class SvgRasterizer
{
    private const MAX_BYTES = 2_000_000;
    private const MAX_SHAPES = 100_000;
    private const MAX_CANVAS_PIXELS = 4_000_000;
    /** The wanted pixel size of the longest side, at least (the scale is an integer: crisp edges). */
    private const TARGET_SIDE = 400;

    private bool $unsupported = false;
    private int $shapeCount = 0;
    /** @var array<string, string> Fill colors of the CSS rules: ".class" or "tag" => color. */
    private array $rules = [];

    /**
     * @return ?array{png: string, width: float, height: float} The PNG contents, and the nominal
     *   size of the SVG in pixels.
     */
    public function rasterize(string $svg): ?array
    {
        if (!function_exists('imagecreatetruecolor') || strlen($svg) > self::MAX_BYTES) {
            return null;
        }

        $this->unsupported = false;
        $this->shapeCount = 0;
        $this->rules = [];

        $dom = new DOMDocument();

        $previous = libxml_use_internal_errors(true);

        // No entity substitution and no network: an SVG comes from the data.
        $loaded = $dom->loadXML($svg, LIBXML_NONET | LIBXML_NOWARNING | LIBXML_NOERROR);

        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $root = $dom->documentElement;

        if (!$loaded || !$root || $root->localName !== 'svg') {
            return null;
        }

        $viewBox = $this->parseViewBox($root->getAttribute('viewBox'));
        $width = $this->parseLength($root->getAttribute('width'));
        $height = $this->parseLength($root->getAttribute('height'));

        if ($viewBox && !$width && !$height) {
            [$width, $height] = [$viewBox[2], $viewBox[3]];
        } else if ($viewBox && $width && !$height) {
            $height = $width * $viewBox[3] / $viewBox[2];
        } else if ($viewBox && $height && !$width) {
            $width = $height * $viewBox[2] / $viewBox[3];
        }

        if (!$width || !$height) {
            return null;
        }

        $viewBox ??= [0.0, 0.0, $width, $height];

        $factor = max(1, (int) ceil(self::TARGET_SIDE / max($width, $height)));

        $pixelWidth = (int) round($width * $factor);
        $pixelHeight = (int) round($height * $factor);

        if ($pixelWidth < 1 || $pixelHeight < 1 || $pixelWidth * $pixelHeight > self::MAX_CANVAS_PIXELS) {
            return null;
        }

        $this->readRules($root);

        $image = imagecreatetruecolor($pixelWidth, $pixelHeight);

        if (!$image) {
            return null;
        }

        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, (int) imagecolorallocatealpha($image, 255, 255, 255, 127));

        $map = [
            'minX' => $viewBox[0],
            'minY' => $viewBox[1],
            'sx' => $pixelWidth / $viewBox[2],
            'sy' => $pixelHeight / $viewBox[3],
        ];

        $drawn = 0;

        $this->walk($root, $image, $map, '#000000', $drawn);

        if ($this->unsupported || $drawn === 0) {
            return null;
        }

        ob_start();

        imagepng($image);

        $png = (string) ob_get_clean();

        return ['png' => $png, 'width' => (float) $width, 'height' => (float) $height];
    }

    /**
     * @param array{minX: float, minY: float, sx: float, sy: float} $map
     */
    private function walk(DOMElement $element, \GdImage $image, array $map, ?string $inheritedFill, int &$drawn): void
    {
        foreach ($element->childNodes as $node) {
            if (!$node instanceof DOMElement || $this->unsupported) {
                continue;
            }

            $name = $node->localName;

            if (in_array($name, ['desc', 'title', 'metadata', 'defs', 'style'])) {
                continue;
            }

            if ($node->hasAttribute('transform')) {
                $this->unsupported = true;

                return;
            }

            $fill = $this->getFill($node, $inheritedFill);

            if ($name === 'g') {
                $this->walk($node, $image, $map, $fill, $drawn);

                continue;
            }

            if ($fill === null) {
                // fill: none
                continue;
            }

            $polygons = match ($name) {
                'rect' => $this->getRectPolygons($node),
                'polygon' => $this->getPolygonPolygons($node),
                'path' => $this->getPathPolygons($node),
                default => null,
            };

            if ($polygons === null) {
                $this->unsupported = true;

                return;
            }

            $color = $this->allocateColor($image, $fill);

            foreach ($polygons as $points) {
                if (++$this->shapeCount > self::MAX_SHAPES) {
                    $this->unsupported = true;

                    return;
                }

                $this->fillPolygon($image, $points, $map, $color);

                $drawn++;
            }
        }
    }

    /**
     * @return ?array<int, array<int, array{0: float, 1: float}>>
     */
    private function getRectPolygons(DOMElement $element): ?array
    {
        $x = $this->parseLength($element->getAttribute('x')) ?? 0.0;
        $y = $this->parseLength($element->getAttribute('y')) ?? 0.0;
        $width = $this->parseLength($element->getAttribute('width'));
        $height = $this->parseLength($element->getAttribute('height'));

        if ($width === null || $height === null || $element->hasAttribute('rx') || $element->hasAttribute('ry')) {
            return null;
        }

        return [[[$x, $y], [$x + $width, $y], [$x + $width, $y + $height], [$x, $y + $height]]];
    }

    /**
     * @return ?array<int, array<int, array{0: float, 1: float}>>
     */
    private function getPolygonPolygons(DOMElement $element): ?array
    {
        preg_match_all('/-?\d*\.?\d+(?:e[-+]?\d+)?/i', $element->getAttribute('points'), $matches);

        $numbers = array_map('floatval', $matches[0]);

        if (count($numbers) < 6 || count($numbers) % 2) {
            return null;
        }

        $points = [];

        for ($i = 0; $i < count($numbers); $i += 2) {
            $points[] = [$numbers[$i], $numbers[$i + 1]];
        }

        return [$points];
    }

    /**
     * Only straight rectilinear commands: M, L, H, V, Z (absolute and relative).
     *
     * @return ?array<int, array<int, array{0: float, 1: float}>>
     */
    private function getPathPolygons(DOMElement $element): ?array
    {
        $d = $element->getAttribute('d');

        if (!preg_match_all('/([A-Za-z])|(-?\d*\.?\d+(?:e[-+]?\d+)?)/', $d, $matches, PREG_SET_ORDER)) {
            return null;
        }

        $tokens = [];

        foreach ($matches as $match) {
            $tokens[] = ($match[1] ?? '') !== '' ? $match[1] : (float) $match[2];
        }

        $polygons = [];
        $current = [];
        $x = 0.0;
        $y = 0.0;
        $command = null;
        $i = 0;
        $count = count($tokens);

        $flush = function () use (&$polygons, &$current): void {
            if (count($current) >= 3) {
                $polygons[] = $current;
            }

            $current = [];
        };

        while ($i < $count) {
            if (is_string($tokens[$i])) {
                $command = $tokens[$i++];

                if ($command === 'Z' || $command === 'z') {
                    $flush();

                    continue;
                }

                if (!in_array($command, ['M', 'm', 'L', 'l', 'H', 'h', 'V', 'v'])) {
                    return null;
                }
            }

            if ($command === null) {
                return null;
            }

            $relative = ctype_lower($command);
            $upper = strtoupper($command);

            if ($upper === 'H' || $upper === 'V') {
                if ($i >= $count || is_string($tokens[$i])) {
                    return null;
                }

                $value = $tokens[$i++];

                if ($upper === 'H') {
                    $x = $relative ? $x + $value : $value;
                } else {
                    $y = $relative ? $y + $value : $value;
                }

                $current[] = [$x, $y];

                continue;
            }

            if ($i + 1 >= $count || is_string($tokens[$i]) || is_string($tokens[$i + 1])) {
                return null;
            }

            $px = $tokens[$i++];
            $py = $tokens[$i++];

            $x = $relative ? $x + $px : $px;
            $y = $relative ? $y + $py : $py;

            if ($upper === 'M') {
                $flush();

                // The next pairs of an M are lines.
                $command = $relative ? 'l' : 'L';
            }

            $current[] = [$x, $y];
        }

        $flush();

        return $polygons;
    }

    /**
     * @param array<int, array{0: float, 1: float}> $points
     * @param array{minX: float, minY: float, sx: float, sy: float} $map
     */
    private function fillPolygon(\GdImage $image, array $points, array $map, int $color): void
    {
        $pixels = [];

        foreach ($points as [$x, $y]) {
            $pixels[] = [($x - $map['minX']) * $map['sx'], ($y - $map['minY']) * $map['sy']];
        }

        $xs = array_column($pixels, 0);
        $ys = array_column($pixels, 1);

        if ($this->isAxisAlignedRectangle($pixels)) {
            // The far edge is excluded, so that the adjacent shapes do not overlap.
            $x1 = (int) round(min($xs));
            $y1 = (int) round(min($ys));
            $x2 = max($x1, (int) round(max($xs)) - 1);
            $y2 = max($y1, (int) round(max($ys)) - 1);

            imagefilledrectangle($image, $x1, $y1, $x2, $y2, $color);

            return;
        }

        $flat = [];

        foreach ($pixels as [$x, $y]) {
            $flat[] = (int) round($x);
            $flat[] = (int) round($y);
        }

        imagefilledpolygon($image, $flat, $color);
    }

    /**
     * @param array<int, array{0: float, 1: float}> $pixels
     */
    private function isAxisAlignedRectangle(array $pixels): bool
    {
        if (count($pixels) !== 4) {
            return false;
        }

        $xs = array_unique(array_map(fn ($p) => round($p[0], 4), $pixels));
        $ys = array_unique(array_map(fn ($p) => round($p[1], 4), $pixels));

        return count($xs) === 2 && count($ys) === 2;
    }

    /**
     * The fill of an element: style, then attribute, then CSS rules, then the inherited one.
     * Null means no fill.
     */
    private function getFill(DOMElement $element, ?string $inherited): ?string
    {
        $value = null;

        if (preg_match('/(?:^|;)\s*fill\s*:\s*([^;]+)/i', $element->getAttribute('style'), $m)) {
            $value = trim($m[1]);
        } else if ($element->hasAttribute('fill')) {
            $value = trim($element->getAttribute('fill'));
        } else {
            foreach (preg_split('/\s+/', trim($element->getAttribute('class'))) ?: [] as $class) {
                if ($class !== '' && isset($this->rules['.' . $class])) {
                    $value = $this->rules['.' . $class];
                }
            }

            $value ??= $this->rules[$element->localName] ?? null;
        }

        if ($value === null || $value === '' || strtolower($value) === 'inherit') {
            return $inherited;
        }

        $lower = strtolower($value);

        if ($lower === 'none' || $lower === 'transparent') {
            return null;
        }

        return $value;
    }

    private function readRules(DOMElement $root): void
    {
        foreach ($root->getElementsByTagName('style') as $style) {
            if (!preg_match_all('/([^{}]+)\{([^{}]*)\}/', $style->textContent, $matches, PREG_SET_ORDER)) {
                continue;
            }

            foreach ($matches as $match) {
                if (!preg_match('/(?:^|;)\s*fill\s*:\s*([^;]+)/i', $match[2], $m)) {
                    continue;
                }

                foreach (explode(',', $match[1]) as $selector) {
                    $this->rules[trim($selector)] = trim($m[1]);
                }
            }
        }
    }

    private function allocateColor(\GdImage $image, string $color): int
    {
        [$r, $g, $b] = $this->parseColor($color);

        return (int) imagecolorallocate($image, $r, $g, $b);
    }

    /**
     * @return array{0: int, 1: int, 2: int}
     */
    private function parseColor(string $color): array
    {
        $color = strtolower(trim($color));

        if (preg_match('/^#([0-9a-f]{3})$/', $color, $m)) {
            return [
                (int) hexdec($m[1][0] . $m[1][0]),
                (int) hexdec($m[1][1] . $m[1][1]),
                (int) hexdec($m[1][2] . $m[1][2]),
            ];
        }

        if (preg_match('/^#([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})/', $color, $m)) {
            return [(int) hexdec($m[1]), (int) hexdec($m[2]), (int) hexdec($m[3])];
        }

        if (preg_match('/^rgb\(\s*(\d+)\s*,\s*(\d+)\s*,\s*(\d+)\s*\)$/', $color, $m)) {
            return [min(255, (int) $m[1]), min(255, (int) $m[2]), min(255, (int) $m[3])];
        }

        return match ($color) {
            'white' => [255, 255, 255],
            'red' => [255, 0, 0],
            'green' => [0, 128, 0],
            'blue' => [0, 0, 255],
            default => [0, 0, 0],
        };
    }

    /**
     * @return ?array{0: float, 1: float, 2: float, 3: float}
     */
    private function parseViewBox(string $value): ?array
    {
        $parts = preg_split('/[\s,]+/', trim($value)) ?: [];

        if (count($parts) !== 4 || (float) $parts[2] <= 0 || (float) $parts[3] <= 0) {
            return null;
        }

        return [(float) $parts[0], (float) $parts[1], (float) $parts[2], (float) $parts[3]];
    }

    /**
     * A length in user units (pixels). Percentages are not supported.
     */
    private function parseLength(string $value): ?float
    {
        if (!preg_match('/^\s*(-?\d*\.?\d+)\s*(px|pt)?\s*$/i', $value, $m)) {
            return null;
        }

        $number = (float) $m[1];

        return strtolower($m[2] ?? '') === 'pt' ? $number * 96 / 72 : $number;
    }
}
