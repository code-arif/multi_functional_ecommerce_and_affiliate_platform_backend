<?php

use Modules\Shipping\Support\Code128;

/** Widths ("321221") to binary modules, bar-first. */
function widthsToBinary(string $widths): string
{
    $binary = '';

    foreach (str_split($widths) as $index => $width) {
        $binary .= str_repeat($index % 2 === 0 ? '1' : '0', (int) $width);
    }

    return $binary;
}

it('encodes the documented Code 128B example with the right checksum', function () {
    $pattern = Code128::pattern('Wikipedia');

    // Start B + 9 characters + checksum, each 11 modules, then the 13-module STOP.
    $this->assertSame(11 * 11 + 13, strlen($pattern));
    $this->assertSame(widthsToBinary('211214'), substr($pattern, 0, 11), 'Start B must lead.');
    // 104 + Σ(value × position) = 3281, and 3281 mod 103 = 88 → pattern 421211.
    $this->assertSame(widthsToBinary('421211'), substr($pattern, 10 * 11, 11));
    $this->assertSame(widthsToBinary('2331112'), substr($pattern, -13), 'STOP must close the symbol.');
});

it('checksums a tracking number correctly', function () {
    $pattern = Code128::pattern('HI345678');

    // 104 + Σ value × position = 953, and 953 mod 103 = 26.
    $this->assertSame(widthsToBinary('321221'), substr($pattern, 9 * 11, 11));
});

it('renders bar cells with a quiet zone, sized to the module count', function () {
    $html = Code128::html('TRK-2026-ABC123');

    expect($html)
        ->toContain('<table')
        ->toContain('table-layout:fixed')
        ->toContain('title="TRK-2026-ABC123"')
        ->not->toContain('<script');

    preg_match_all('/<td style="width:([\d.]+)px;height:44px;background:(#[0-9a-f]{3,6})/', $html, $cells, PREG_SET_ORDER);
    $this->assertGreaterThan(20, count($cells), 'A 15-character tracking number needs many bar runs.');
    $this->assertSame('#fff', $cells[0][2], 'The symbol opens with the quiet zone.');
    $this->assertSame('#fff', end($cells)[2], 'The symbol closes with the quiet zone.');

    // Bar and space widths add up to the declared table width, so nothing is clipped.
    $sum = 0.0;
    foreach ($cells as $cell) {
        $sum += (float) $cell[1];
    }
    preg_match('/width:([\d.]+)px;margin:0 auto/', $html, $table);
    $this->assertEqualsWithDelta((float) $table[1], $sum, 0.5);
});

it('returns nothing for empty input and replaces unencodable bytes', function () {
    $this->assertSame('', Code128::pattern(''));
    $this->assertSame('', Code128::pattern('   '));
    $this->assertSame('', Code128::html(''));

    // Subset B cannot carry a tab or an emoji; both become a dash so the label still prints.
    $normalized = Code128::pattern("AB\tC");
    $this->assertSame(11 * 6 + 13, strlen($normalized), 'Start + 4 characters + checksum + STOP.');
});
