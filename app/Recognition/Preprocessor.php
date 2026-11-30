<?php

namespace App\Recognition;

use App\Exceptions\UnreadableImageException;
use Closure;
use GdImage;

/**
 * PHP/GD implementation of preprocess.json, bit-identical to training/khcr/preprocess.py.
 *
 * Pixel planes are byte strings (one byte per pixel, row-major) to keep memory low for
 * large uploads; integer totals are exact, so the result matches Python and JavaScript.
 */
final readonly class Preprocessor
{
    public function __construct(private PreprocessConfig $config) {}

    /**
     * Preprocess the image file at the given path.
     *
     * @throws UnreadableImageException
     */
    public function process(string $path): PreprocessedImage
    {
        $bytes = is_file($path) ? file_get_contents($path) : false;
        $image = $bytes === false || $bytes === '' ? false : @imagecreatefromstring($bytes);

        if (! $image instanceof GdImage) {
            throw new UnreadableImageException('The file is not a readable image.');
        }

        return $this->processImage($this->applyExifOrientation($image, $path, $bytes));
    }

    public function processImage(GdImage $image): PreprocessedImage
    {
        [$gray, $width, $height] = $this->grayscale($image);
        [$gray, $width, $height] = $this->limitSize($gray, $width, $height);

        $frame = $this->frameWidth($width, $height);
        [$borderSum, $borderCount] = $this->borderStats($gray, $width, $height, $frame);
        $inverted = $borderSum < $this->config->polarityThreshold * $borderCount;

        if ($inverted) {
            $gray = $this->invert($gray);
            $borderSum = 255 * $borderCount - $borderSum;
        }

        $split = $this->otsu($this->histogram($gray));

        if ($split === null || $this->config->minContrast > $split[2] - $split[1]) {
            return PreprocessedImage::blank($this->config->size, $inverted);
        }

        $threshold = $split[0];
        $rawInk = $this->inkMask($gray, $threshold);
        $ink = $this->removeEdgeComponents($rawInk, $width, $height, $frame);

        $bbox = $this->inkBoundingBox($ink, $width, $height);

        if ($bbox === null) {
            return PreprocessedImage::blank($this->config->size, $inverted);
        }

        $background = $this->config->binarize ? 255 : intdiv(2 * $borderSum + $borderCount, 2 * $borderCount);
        [$square, $side] = $this->padToSquare($gray, $rawInk, $ink, $width, $bbox, $background);

        return new PreprocessedImage(
            totals: $this->areaTotals($square, $side, $side, $this->config->size, $this->config->size),
            denominator: $side * $side * 255,
            size: $this->config->size,
            blank: false,
            inverted: $inverted,
        );
    }

    /**
     * Rotate or flip a JPEG according to its EXIF orientation, like PIL's exif_transpose.
     */
    private function applyExifOrientation(GdImage $image, string $path, string $bytes): GdImage
    {
        if (! str_starts_with($bytes, "\xFF\xD8") || ! function_exists('exif_read_data')) {
            return $image;
        }

        $exif = @exif_read_data($path);
        $orientation = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;

        if (in_array($orientation, [2, 5, 7], true)) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        } elseif ($orientation === 4) {
            imageflip($image, IMG_FLIP_VERTICAL);
        }

        $oriented = match ($orientation) {
            3 => imagerotate($image, 180, 0),
            5, 8 => imagerotate($image, 90, 0),
            6, 7 => imagerotate($image, 270, 0),
            default => $image,
        };

        return $oriented instanceof GdImage ? $oriented : $image;
    }

    /**
     * Composite over white, then integer luma.
     *
     * GD keeps 7-bit alpha, which is mapped back to 0..255; fully opaque and fully
     * transparent pixels are exact, partial transparency can differ by a step.
     *
     * @return array{string, int, int}
     */
    private function grayscale(GdImage $image): array
    {
        if (! imageistruecolor($image)) {
            imagepalettetotruecolor($image);
        }

        $width = imagesx($image);
        $height = imagesy($image);
        $gray = '';

        for ($y = 0; $y < $height; $y++) {
            $row = [];

            for ($x = 0; $x < $width; $x++) {
                $color = imagecolorat($image, $x, $y);
                $alpha = 255 - intdiv((($color >> 24) & 0x7F) * 255 + 63, 127);
                $red = intdiv((($color >> 16) & 0xFF) * $alpha + 255 * (255 - $alpha) + 127, 255);
                $green = intdiv((($color >> 8) & 0xFF) * $alpha + 255 * (255 - $alpha) + 127, 255);
                $blue = intdiv(($color & 0xFF) * $alpha + 255 * (255 - $alpha) + 127, 255);
                $row[] = intdiv(299 * $red + 587 * $green + 114 * $blue + 500, 1000);
            }

            $gray .= pack('C*', ...$row);
        }

        return [$gray, $width, $height];
    }

    /**
     * Area-downscale so the longer side is at most max_side, rounding half up.
     *
     * @return array{string, int, int}
     */
    private function limitSize(string $gray, int $width, int $height): array
    {
        $longest = max($width, $height);

        if ($longest <= $this->config->maxSide) {
            return [$gray, $width, $height];
        }

        $outWidth = max(1, intdiv($width * $this->config->maxSide, $longest));
        $outHeight = max(1, intdiv($height * $this->config->maxSide, $longest));
        $denominator = $width * $height;
        $limited = '';

        $this->areaResize($gray, $width, $height, $outWidth, $outHeight, function (array $row) use (&$limited, $denominator): void {
            $limited .= pack('C*', ...array_map(fn (int $total): int => intdiv(2 * $total + $denominator, 2 * $denominator), $row));
        });

        return [$limited, $outWidth, $outHeight];
    }

    private function frameWidth(int $width, int $height): int
    {
        return max(1, (int) floor(min($width, $height) * $this->config->borderRatio));
    }

    private function inFrame(int $x, int $y, int $width, int $height, int $frame): bool
    {
        return $x < $frame || $x >= $width - $frame || $y < $frame || $y >= $height - $frame;
    }

    /**
     * @return array{int, int} Sum and count of the border-frame pixels.
     */
    private function borderStats(string $gray, int $width, int $height, int $frame): array
    {
        $sum = 0;
        $count = 0;

        for ($y = 0; $y < $height; $y++) {
            $offset = $y * $width;

            for ($x = 0; $x < $width; $x++) {
                if ($this->inFrame($x, $y, $width, $height, $frame)) {
                    $sum += ord($gray[$offset + $x]);
                    $count++;
                }
            }
        }

        return [$sum, $count];
    }

    private function invert(string $gray): string
    {
        return strtr($gray, pack('C*', ...range(0, 255)), pack('C*', ...range(255, 0, -1)));
    }

    /**
     * @return list<int>
     */
    private function histogram(string $gray): array
    {
        $counts = count_chars($gray, 1);

        return array_map(fn (int $value): int => $counts[$value] ?? 0, range(0, 255));
    }

    /**
     * Otsu's threshold with the same evaluation order as the Python reference.
     *
     * @param  list<int>  $histogram
     * @return array{int, float, float}|null Threshold, mean of the ink class, mean of the background class.
     */
    private function otsu(array $histogram): ?array
    {
        $total = array_sum($histogram);
        $sumAll = 0;

        foreach ($histogram as $value => $count) {
            $sumAll += $value * $count;
        }

        $weightB = 0;
        $sumB = 0;
        $best = -1.0;
        $result = null;

        for ($i = 0; $i < 256; $i++) {
            $weightB += $histogram[$i];

            if ($weightB === 0) {
                continue;
            }

            $weightF = $total - $weightB;

            if ($weightF === 0) {
                break;
            }

            $sumB += $i * $histogram[$i];
            $meanB = (float) $sumB / $weightB;
            $meanF = (float) ($sumAll - $sumB) / $weightF;
            $diff = $meanB - $meanF;
            $between = ($weightB * $weightF) * $diff * $diff;

            if ($between > $best) {
                $best = $between;
                $result = [$i, $meanB, $meanF];
            }
        }

        return $result;
    }

    /**
     * "\1" where the pixel is ink (gray <= threshold), "\0" elsewhere.
     */
    private function inkMask(string $gray, int $threshold): string
    {
        $map = '';

        for ($value = 0; $value < 256; $value++) {
            $map .= $value <= $threshold ? "\1" : "\0";
        }

        return strtr($gray, pack('C*', ...range(0, 255)), $map);
    }

    /**
     * Remove 8-connected ink components that touch the border frame and hold
     * fewer than edge_component_ratio of all ink pixels.
     */
    private function removeEdgeComponents(string $ink, int $width, int $height, int $frame): string
    {
        if ($this->config->edgeComponentRatio <= 0) {
            return $ink;
        }

        $length = strlen($ink);
        /** @var array<int, int> $labels */
        $labels = [];
        /** @var list<list<int>> $components */
        $components = [];
        /** @var list<bool> $touching */
        $touching = [];
        $totalInk = 0;

        for ($start = 0; $start < $length; $start++) {
            if ($ink[$start] !== "\1" || isset($labels[$start])) {
                continue;
            }

            $label = count($components);
            $labels[$start] = $label;
            $stack = [$start];
            $pixels = [];
            $touchesFrame = false;

            while ($stack !== []) {
                $index = array_pop($stack);
                $pixels[] = $index;
                $x = $index % $width;
                $y = intdiv($index, $width);
                $touchesFrame = $touchesFrame || $this->inFrame($x, $y, $width, $height, $frame);

                for ($dy = -1; $dy <= 1; $dy++) {
                    $ny = $y + $dy;

                    if ($ny < 0 || $ny >= $height) {
                        continue;
                    }

                    for ($dx = -1; $dx <= 1; $dx++) {
                        $nx = $x + $dx;

                        if ($nx < 0 || $nx >= $width) {
                            continue;
                        }

                        $neighbour = $ny * $width + $nx;

                        if ($ink[$neighbour] === "\1" && ! isset($labels[$neighbour])) {
                            $labels[$neighbour] = $label;
                            $stack[] = $neighbour;
                        }
                    }
                }
            }

            $components[] = $pixels;
            $touching[] = $touchesFrame;
            $totalInk += count($pixels);
        }

        foreach ($components as $label => $pixels) {
            if ($touching[$label] && count($pixels) < $this->config->edgeComponentRatio * $totalInk) {
                foreach ($pixels as $index) {
                    $ink[$index] = "\0";
                }
            }
        }

        return $ink;
    }

    /**
     * @return array{int, int, int, int}|null x0, y0, x1, y1 (inclusive)
     */
    private function inkBoundingBox(string $ink, int $width, int $height): ?array
    {
        $minCount = max(1, (int) floor(max($width, $height) * $this->config->minInkRatio));
        $rows = array_fill(0, $height, 0);
        $columns = array_fill(0, $width, 0);

        for ($y = 0; $y < $height; $y++) {
            $offset = $y * $width;
            $rows[$y] = substr_count($ink, "\1", $offset, $width);

            if ($rows[$y] === 0) {
                continue;
            }

            for ($x = 0; $x < $width; $x++) {
                if ($ink[$offset + $x] === "\1") {
                    $columns[$x]++;
                }
            }
        }

        $inkRows = array_keys(array_filter($rows, fn (int $count): bool => $count >= $minCount));
        $inkColumns = array_keys(array_filter($columns, fn (int $count): bool => $count >= $minCount));

        if ($inkRows === [] || $inkColumns === []) {
            return null;
        }

        return [$inkColumns[0], $inkRows[0], $inkColumns[count($inkColumns) - 1], $inkRows[count($inkRows) - 1]];
    }

    /**
     * Copy the ink box, centred, onto a square background canvas with a margin.
     *
     * @param  array{int, int, int, int}  $bbox
     * @return array{string, int} The square plane and its side length.
     */
    private function padToSquare(string $gray, string $rawInk, string $ink, int $width, array $bbox, int $background): array
    {
        [$x0, $y0, $x1, $y1] = $bbox;
        $boxWidth = $x1 - $x0 + 1;
        $boxHeight = $y1 - $y0 + 1;
        $side = max($boxWidth, $boxHeight);
        $margin = (int) floor($side * $this->config->marginRatio);
        $square = $side + 2 * $margin;
        $offsetX = $margin + intdiv($side - $boxWidth, 2);
        $offsetY = $margin + intdiv($side - $boxHeight, 2);
        $backgroundByte = pack('C', $background);

        $rows = [];

        for ($y = 0; $y < $square; $y++) {
            $sourceY = $y - $offsetY + $y0;

            if ($y < $offsetY || $y >= $offsetY + $boxHeight) {
                $rows[] = str_repeat($backgroundByte, $square);

                continue;
            }

            $row = str_repeat($backgroundByte, $offsetX);

            for ($x = $x0; $x <= $x1; $x++) {
                $index = $sourceY * $width + $x;

                if ($this->config->binarize) {
                    $row .= $ink[$index] === "\1" ? "\0" : "\xFF";
                } else {
                    $row .= $rawInk[$index] === "\1" && $ink[$index] === "\0" ? $backgroundByte : $gray[$index];
                }
            }

            $rows[] = $row.str_repeat($backgroundByte, $square - $offsetX - $boxWidth);
        }

        return [implode('', $rows), $square];
    }

    /**
     * Exact area resampling: integer sums with overlap weights (divide by width * height for the mean).
     *
     * @return list<int>
     */
    private function areaTotals(string $source, int $width, int $height, int $outWidth, int $outHeight): array
    {
        $totals = [];

        $this->areaResize($source, $width, $height, $outWidth, $outHeight, function (array $row) use (&$totals): void {
            array_push($totals, ...$row);
        });

        return $totals;
    }

    /**
     * Stream the area-resampled totals one output row at a time, so memory stays
     * proportional to one row even for large uploads.
     *
     * @param  Closure(list<int>): void  $emit  Called once per output row, top to bottom.
     */
    private function areaResize(string $source, int $width, int $height, int $outWidth, int $outHeight, Closure $emit): void
    {
        $weightsX = $this->areaWeights($width, $outWidth);
        $cachedY = -1;
        $cachedRow = [];

        foreach ($this->areaWeights($height, $outHeight) as [$start, $weights]) {
            $row = array_fill(0, $outWidth, 0);

            foreach ($weights as $k => $weight) {
                $y = $start + $k;

                if ($y !== $cachedY) {
                    $cachedRow = $this->resizeRow($source, $y * $width, $weightsX);
                    $cachedY = $y;
                }

                $row = array_map(fn (int $sum, int $value): int => $sum + $weight * $value, $row, $cachedRow);
            }

            $emit($row);
        }
    }

    /**
     * One source row, area-resampled horizontally.
     *
     * @param  list<array{int, list<int>}>  $weightsX
     * @return list<int>
     */
    private function resizeRow(string $source, int $offset, array $weightsX): array
    {
        $row = [];

        foreach ($weightsX as [$start, $weights]) {
            $sum = 0;

            foreach ($weights as $k => $weight) {
                $sum += $weight * ord($source[$offset + $start + $k]);
            }

            $row[] = $sum;
        }

        return $row;
    }

    /**
     * For each output pixel i, the first source index and the integer overlaps of
     * [i * source, (i + 1) * source) with [j * target, (j + 1) * target).
     *
     * @return list<array{int, list<int>}>
     */
    private function areaWeights(int $source, int $target): array
    {
        $result = [];

        for ($i = 0; $i < $target; $i++) {
            $low = $i * $source;
            $high = ($i + 1) * $source;
            $first = intdiv($low, $target);
            $last = intdiv($high - 1, $target);
            $weights = [];

            for ($j = $first; $j <= $last; $j++) {
                $weights[] = min($high, ($j + 1) * $target) - max($low, $j * $target);
            }

            $result[] = [$first, $weights];
        }

        return $result;
    }
}
