<?php

use GeneralPurposeIO\Contracts\Memory\MemoryException;
use GeneralPurposeIO\Contracts\Memory\Scanout;
use Microscrap\ScrapyardLinux\Memory\FbdevMemoryDriver;
use Microscrap\ScrapyardLinux\Memory\KmsMemoryDriver;

/*
| These draw on the display an environment variable names, and skip without it: SCRAPYARD_KMS=SPI-1 on a console
| boot, SCRAPYARD_FB=0.
*/

function openDescriptors(): int
{
    return count(scandir('/proc/self/fd'));
}

/** One color over the rows given, as a painter would leave it. */
function paintRows(Scanout $scanout, string $pixel, int $from, int $rows): void
{
    $row = str_repeat($pixel, $scanout->width());

    for ($y = $from; $y < $from + $rows; $y++) {
        posi_mem_write($scanout->region()->address, $row, $y * $scanout->pitch());
    }
}

it('shows a buffer on a connector, sends what changed, and gives the card back', function (): void {
    $name = getenv('SCRAPYARD_KMS') ?: $this->markTestSkipped('set SCRAPYARD_KMS to a connector this may draw on');
    $descriptors = openDescriptors();
    $kms = new KmsMemoryDriver;

    foreach (['first', 'again'] as $round) {
        $scanout = $kms->connectTo($name)->register()->scanout($name);
        [$width, $height] = [$scanout->width(), $scanout->height()];

        expect(drmGetFormatName($scanout->fourcc()))->toBe('XR24')
            ->and($scanout->pitch())->toBeGreaterThanOrEqual($width * 4)
            ->and($scanout->region()->length)->toBe($scanout->pitch() * $height);

        paintRows($scanout, "\0\0\xFF\0", 0, $height);
        $scanout->present();
        paintRows($scanout, "\0\xFF\0\0", 0, intdiv($height, 4));
        $scanout->present([[0, 0, $width, intdiv($height, 4)]]);

        expect(fn () => $scanout->present([[1, 0, $width, 1]]))->toThrow(MemoryException::class, 'is not on the display');

        $kms->disconnect($name);
        expect(openDescriptors())->toBe($descriptors, $round)
            ->and(fn () => $scanout->present())->toThrow(MemoryException::class, 'was released');
    }
});

it('refuses a connector no card has, and leaves no card open', function (): void {
    $descriptors = openDescriptors();

    // The search reads every card. Where this user may not open one, as outside the video group, that card is the reason.
    $closed = array_values(array_filter(glob('/dev/dri/card*'), fn (string $path): bool => ! is_readable($path) || ! is_writable($path)));
    $reason = $closed === [] ? 'no card has a connector of that name' : "{$closed[0]}: Permission denied";

    expect(fn () => (new KmsMemoryDriver)->connectTo('Nowhere-1')->register())->toThrow(MemoryException::class, $reason)
        ->and(openDescriptors())->toBe($descriptors);
});

it('refuses a display a desktop session holds', function (): void {
    $name = getenv('SCRAPYARD_KMS_HELD') ?: $this->markTestSkipped('set SCRAPYARD_KMS_HELD to a connector a desktop is showing on');
    $descriptors = openDescriptors();

    expect(fn () => (new KmsMemoryDriver)->connectTo($name)->register())->toThrow(MemoryException::class, 'another program')
        ->and(openDescriptors())->toBe($descriptors);
});

it('lends a framebuffer device as its driver lays it out', function (): void {
    $number = getenv('SCRAPYARD_FB');

    if ($number === false) {
        $this->markTestSkipped('set SCRAPYARD_FB to the number of a framebuffer this may read');
    }

    $scanout = (new FbdevMemoryDriver)->connectTo((int) $number)->register()->scanout((int) $number);
    [$width, $height] = array_map(intval(...), explode(',', file_get_contents("/sys/class/graphics/fb{$number}/virtual_size")));
    $bits = (int) file_get_contents("/sys/class/graphics/fb{$number}/bits_per_pixel");

    expect($scanout->width())->toBe($width)
        ->and($scanout->height())->toBeLessThanOrEqual($height)
        ->and($scanout->pitch())->toBe((int) file_get_contents("/sys/class/graphics/fb{$number}/stride"))
        ->and(drmGetFormatName($scanout->fourcc()))->toBe($bits === 16 ? 'RG16' : 'XR24')
        ->and(strlen(posi_mem_read($scanout->region()->address, $scanout->region()->length)))->toBe($scanout->pitch() * $scanout->height());

    $scanout->present();
    $scanout->release();
});
