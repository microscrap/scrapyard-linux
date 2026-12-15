<?php

use GeneralPurposeIO\Contracts\I2C\I2CException;
use GeneralPurposeIO\Contracts\I2C\WritesLeadFromMemory;
use GeneralPurposeIO\Contracts\NutsAndBolts\WritesFromMemory;
use Microscrap\ScrapyardLinux\I2C\PosixI2CTransport;

it('sends from memory, with and without a lead', function () {
    $transport = nullI2CTransport();

    expect($transport)->toBeInstanceOf(WritesFromMemory::class)
        ->and($transport)->toBeInstanceOf(WritesLeadFromMemory::class);

    posix_close($transport->fd);
});

it('answers -1 and sends nothing when the kernel refuses its address', function () {
    $transport = nullI2CTransport();
    $span = posi_mem_alloc(4);

    expect($transport->writeLeadFrom("\x40", [[$span, 4]]))->toBe(-1)
        ->and($transport->writeLeadFrom([0x40], [[$span, 4]]))->toBe(-1)
        ->and($transport->writeFrom([[$span, 4]]))->toBe(-1);

    posi_mem_free($span);
    posix_close($transport->fd);
});

it('refuses a lead and spans longer than one I2C message before it looks at the bus', function () {
    $transport = nullI2CTransport();
    $span = posi_mem_alloc(4);

    expect(fn () => $transport->writeLeadFrom("\x40", [[$span, 8192]]))->toThrow(I2CException::class, '8193 bytes is longer than the 8192-byte I2C message limit.')
        ->and(fn () => $transport->writeFrom([[$span, 8192], [$span, 1]]))->toThrow(I2CException::class, '8193 bytes');

    posi_mem_free($span);
    posix_close($transport->fd);
});
