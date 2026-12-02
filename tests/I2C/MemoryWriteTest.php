<?php

use GeneralPurposeIO\Contracts\I2C\I2CException;
use GeneralPurposeIO\Contracts\I2C\WritesLeadFromMemory;
use GeneralPurposeIO\Contracts\NutsAndBolts\WritesFromMemory;
use Microscrap\ScrapyardLinux\I2C\PosixI2CTransport;

/** A transport on /dev/null: the kernel refuses I2C_SLAVE there, as it would an address nothing on the bus answers to. */
function nullI2CTransport(): PosixI2CTransport
{
    $fd = posix_open('/dev/null', O_RDWR);

    return new PosixI2CTransport(0x3C, $fd);
}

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
