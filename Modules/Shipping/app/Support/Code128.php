<?php

namespace Modules\Shipping\Support;

/**
 * Code 128 (subset B) barcode, rendered as inline SVG.
 *
 * Subset B covers printable ASCII 32–126, which is everything a tracking
 * number realistically contains. The symbol is emitted as a one-row table of
 * bar/space cells rather than inline SVG: this DomPDF build silently drops an
 * inline `<svg>` (the page renders empty), while fixed-width table cells are
 * drawn as real vector rectangles, so the bars survive rasterising and stay
 * scannable. Unsupported bytes become `-` rather than throwing: a label with a
 * slightly altered code is still useful, a 500 while packing is not.
 *
 * Checksum: (start + Σ value × position) mod 103, then the STOP pattern.
 */
class Code128
{
    private const START_B = 104;
    private const STOP = 106;

    /** Bar/space widths per code, alternating bar-first. Index is the code value. */
    private const PATTERNS = [
        '212222', '222122', '222221', '121223', '121322', '131222', '122213', '122312',
        '132212', '221213', '221312', '231212', '112232', '122132', '122231', '113222',
        '123122', '123221', '223211', '221132', '221231', '213212', '223112', '312131',
        '311222', '321122', '321221', '312212', '322112', '322211', '212123', '212321',
        '232121', '111323', '131123', '131321', '112313', '132113', '132311', '211313',
        '231113', '231311', '112133', '112331', '132131', '113123', '113321', '133121',
        '313121', '211331', '231131', '213113', '213311', '213131', '311123', '311321',
        '331121', '312113', '312311', '332111', '314111', '221411', '431111', '111224',
        '111422', '121124', '121421', '141122', '141221', '112214', '112412', '122114',
        '122411', '142112', '142211', '241211', '221114', '413111', '241112', '134111',
        '111242', '121142', '121241', '114212', '124112', '124211', '411212', '421112',
        '421211', '212141', '214121', '412121', '111143', '111341', '131141', '114113',
        '114311', '411113', '411311', '113141', '114131', '311141', '411131', '211412',
        '211214', '211232', '2331112',
    ];

    /**
     * Binary module string for the value (`1` = bar, `0` = space), or '' when
     * there is nothing to encode.
     */
    public static function pattern(string $value): string
    {
        $data = self::normalize($value);

        if ($data === '') {
            return '';
        }

        $codes = [self::START_B];
        $checksum = self::START_B;

        foreach (str_split($data) as $index => $char) {
            $code = ord($char) - 32;
            $checksum += $code * ($index + 1);
            $codes[] = $code;
        }

        $codes[] = $checksum % 103;
        $codes[] = self::STOP;

        $binary = '';

        foreach ($codes as $code) {
            foreach (str_split(self::PATTERNS[$code]) as $position => $width) {
                $binary .= str_repeat($position % 2 === 0 ? '1' : '0', (int) $width);
            }
        }

        return $binary;
    }

    /**
     * HTML bars for the value, sized to fit `$maxWidth` (CSS px) with a 10
     * module quiet zone on each side.
     */
    public static function html(string $value, int $barHeight = 44, float $maxWidth = 340.0): string
    {
        $pattern = self::pattern($value);

        if ($pattern === '') {
            return '';
        }

        $quiet = 10;
        $modules = strlen($pattern) + $quiet * 2;
        $moduleWidth = max(0.6, min(2.0, round($maxWidth / $modules, 3)));
        $width = round($modules * $moduleWidth, 2);

        $cells = [self::cell($quiet * $moduleWidth, $barHeight, false)];
        $length = strlen($pattern);

        for ($i = 0; $i < $length;) {
            $run = 1;

            while ($i + $run < $length && $pattern[$i + $run] === $pattern[$i]) {
                $run++;
            }

            $cells[] = self::cell($run * $moduleWidth, $barHeight, $pattern[$i] === '1');
            $i += $run;
        }

        $cells[] = self::cell($quiet * $moduleWidth, $barHeight, false);

        return '<table cellpadding="0" cellspacing="0" title="' . htmlspecialchars($value, ENT_QUOTES, 'UTF-8') . '"'
            . ' style="border-collapse:collapse;table-layout:fixed;width:' . $width . 'px;margin:0 auto;">'
            . '<tr>' . implode('', $cells) . '</tr></table>';
    }

    private static function cell(float $width, int $height, bool $isBar): string
    {
        return sprintf(
            '<td style="width:%spx;height:%dpx;background:%s;padding:0;margin:0;font-size:0;line-height:0;"></td>',
            round($width, 2),
            $height,
            $isBar ? '#000' : '#fff'
        );
    }

    /**
     * Subset B only: keep printable ASCII, replace anything else.
     */
    private static function normalize(string $value): string
    {
        $value = trim($value);

        if ($value === '') {
            return '';
        }

        $safe = '';

        foreach (str_split($value) as $char) {
            $ord = ord($char);
            $safe .= ($ord >= 32 && $ord <= 126) ? $char : '-';
        }

        return $safe;
    }
}
