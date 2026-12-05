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
 * Makes the <img> elements usable by PhpWord.
 *
 * - Only embedded images are kept (data URI). The core already turns attachments, barcodes and
 *   QR codes into such images, and the PDF does not load other ones either. PhpWord would read any
 *   file path or URL of the server otherwise.
 * - PhpWord supports only JPEG, PNG and GIF, and an unsupported image makes the whole document fail.
 *   Other formats (WebP, BMP...) are converted to PNG, and SVG is rasterized (see SvgRasterizer).
 * - PhpWord reads the size only from the width and height attributes, in pixels. They are taken
 *   from the attributes and from the CSS (px, pt, mm, cm, in, %), and set as plain pixel numbers.
 *   Without size, the natural size is used. The width never exceeds the available width.
 * - An image that cannot be used is replaced with its alternative text, if any.
 */
class ImageProcessor
{
    private const MAX_BYTES = 20_000_000;

    public function __construct(private SvgRasterizer $svgRasterizer) {}

    /**
     * @param int $maxWidth The available width in pixels.
     */
    public function process(DOMDocument $dom, int $maxWidth): void
    {
        foreach (iterator_to_array($dom->getElementsByTagName('img')) as $image) {
            if (!$image instanceof DOMElement) {
                continue;
            }

            $converted = $this->convert($image->getAttribute('src'));

            if (!$converted) {
                $this->replaceWithAlt($dom, $image);

                continue;
            }

            [$source, $naturalWidth, $naturalHeight] = $converted;

            $image->setAttribute('src', $source);

            $this->applySize($image, $naturalWidth, $naturalHeight, $maxWidth);
        }
    }

    /**
     * @return ?array{0: string, 1: float, 2: float} A data URI supported by PhpWord, and the natural
     *   size in pixels.
     */
    private function convert(string $source): ?array
    {
        if (!preg_match('#^data:(image/[a-z0-9.+-]+);base64,([A-Za-z0-9+/=\s]+)$#i', trim($source), $matches)) {
            return null;
        }

        $mime = strtolower($matches[1]);
        $contents = base64_decode((string) preg_replace('/\s+/', '', $matches[2]), true);

        if ($contents === false || $contents === '' || strlen($contents) > self::MAX_BYTES) {
            return null;
        }

        if ($mime === 'image/svg+xml' || preg_match('/^\s*(<\?xml[^>]*>\s*)?(<!--.*?-->\s*)*(<!DOCTYPE[^>]*>\s*)?<svg\b/is', $contents)) {
            $result = $this->svgRasterizer->rasterize($contents);

            return $result ? [$this->toDataUri('png', $result['png']), $result['width'], $result['height']] : null;
        }

        $info = @getimagesizefromstring($contents);

        if (!$info || $info[0] < 1 || $info[1] < 1) {
            return null;
        }

        $type = match ($info[2]) {
            IMAGETYPE_JPEG => 'jpeg',
            IMAGETYPE_PNG => 'png',
            IMAGETYPE_GIF => 'gif',
            default => null,
        };

        if ($type) {
            return [$this->toDataUri($type, $contents), (float) $info[0], (float) $info[1]];
        }

        $png = $this->convertToPng($contents);

        return $png ? [$this->toDataUri('png', $png), (float) $info[0], (float) $info[1]] : null;
    }

    /**
     * Any format that GD reads (WebP, BMP, AVIF if available...). The transparency is kept.
     */
    private function convertToPng(string $contents): ?string
    {
        if (!function_exists('imagecreatefromstring')) {
            return null;
        }

        $image = @imagecreatefromstring($contents);

        if (!$image) {
            return null;
        }

        imagealphablending($image, false);
        imagesavealpha($image, true);

        ob_start();

        imagepng($image);

        return (string) ob_get_clean() ?: null;
    }

    private function toDataUri(string $type, string $contents): string
    {
        return 'data:image/' . $type . ';base64,' . base64_encode($contents);
    }

    private function applySize(DOMElement $image, float $naturalWidth, float $naturalHeight, int $maxWidth): void
    {
        $style = $this->parseStyle($image->getAttribute('style'));

        $width = $this->parseLength($style['width'] ?? $image->getAttribute('width'), $maxWidth);
        $height = $this->parseLength($style['height'] ?? $image->getAttribute('height'), null);

        if ($width && !$height) {
            $height = $width * $naturalHeight / $naturalWidth;
        } else if ($height && !$width) {
            $width = $height * $naturalWidth / $naturalHeight;
        } else if (!$width || !$height) {
            $width = $naturalWidth;
            $height = $naturalHeight;
        }

        $limit = $maxWidth;

        $maxStyleWidth = $this->parseLength($style['max-width'] ?? '', $maxWidth);

        if ($maxStyleWidth) {
            $limit = (int) min($limit, $maxStyleWidth);
        }

        if ($limit > 0 && $width > $limit) {
            $height = $height * $limit / $width;
            $width = $limit;
        }

        $image->setAttribute('width', (string) max(1, (int) round($width)));
        $image->setAttribute('height', (string) max(1, (int) round($height)));
    }

    /**
     * @return array<string, string>
     */
    private function parseStyle(string $style): array
    {
        $result = [];

        foreach (explode(';', $style) as $part) {
            $pos = strpos($part, ':');

            if ($pos !== false) {
                $result[strtolower(trim(substr($part, 0, $pos)))] = trim(substr($part, $pos + 1));
            }
        }

        return $result;
    }

    /**
     * A CSS length in pixels. A percentage is relative to $percentBase, when given.
     */
    private function parseLength(string $value, ?int $percentBase): ?float
    {
        if (!preg_match('/^\s*(\d*\.?\d+)\s*(px|pt|mm|cm|in|pc|%|em|rem)?\s*$/i', $value, $m)) {
            return null;
        }

        $number = (float) $m[1];

        $result = match (strtolower($m[2] ?? '')) {
            'pt' => $number * 96 / 72,
            'mm' => $number * 96 / 25.4,
            'cm' => $number * 96 / 2.54,
            'in' => $number * 96,
            'pc' => $number * 16,
            'em', 'rem' => $number * 16,
            '%' => $percentBase ? $percentBase * $number / 100 : null,
            default => $number,
        };

        return $result !== null && $result > 0 ? $result : null;
    }

    private function replaceWithAlt(DOMDocument $dom, DOMElement $image): void
    {
        $alt = trim($image->getAttribute('alt'));

        if ($alt === '') {
            $image->parentNode?->removeChild($image);

            return;
        }

        $image->parentNode?->replaceChild($dom->createTextNode($alt), $image);
    }
}
