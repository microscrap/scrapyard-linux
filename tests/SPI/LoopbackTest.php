<?php

use GeneralPurposeIO\Contracts\NutsAndBolts\Transaction;
use GeneralPurposeIO\Contracts\SPI\SPIEndianness;
use GeneralPurposeIO\Contracts\SPI\SPIException;
use Microscrap\ScrapyardLinux\SPI\PosixSPIConnectionDriver;
use Microscrap\ScrapyardLinux\SPI\PosixSPITransport;

/**
 * The chip select named by SCRAPYARD_SPI ("0.1" for /dev/spidev0.1), with the controller feeding its own output back
 * in. Bytes still leave on MOSI, so name one with nothing wired to it.
 */
function loopedSlave(?callable $configure = null): PosixSPITransport
{
    $bench = getenv('SCRAPYARD_SPI');

    if ($bench === false || $bench === '') {
        test()->markTestSkipped('set SCRAPYARD_SPI, such as 0.1, to run this on a real bus with nothing wired to that chip select');
    }

    [$bus, $chip_select] = array_map('intval', explode('.', $bench));
    $driver = test()->driver = new PosixSPIConnectionDriver;
    test()->bus = $bus;
    $factory = $driver->connectTo($bus)->speed(8_000_000);
    $configure && $configure($factory);
    $factory->register();

    $slave = $driver->device($bus, $chip_select);
    Chardev\SPI_IOC_RD_MODE32($slave->handle()->fd, $mode);

    if (Chardev\SPI_IOC_WR_MODE32($slave->handle()->fd, $mode | Chardev\SPI_LOOP) === -1) {
        test()->markTestSkipped('this controller has no loopback');
    }

    return $slave;
}

afterEach(function () {
    if (isset($this->driver)) {
        $this->driver->disconnect($this->bus);
    }
});

it('carries bytes from PHP and from memory out, and back into both, over more than one message', function () {
    $slave = loopedSlave();
    $length = 150_000;
    $picture = random_bytes($length);
    [$from, $into] = [posi_mem_alloc($length), posi_mem_alloc($length)];
    posi_mem_write($from, $picture);

    $outcome = $slave->transact((new Transaction)->exchange("\xDE\xAD\xBE\xEF")->exchangeInto($from, $into, $length)->exchange("\x01"));
    $came_back = posi_mem_read($into, $length);
    posi_mem_free($from);
    posi_mem_free($into);

    expect($outcome->completed)->toBeTrue()
        ->and($outcome->reads)->toBe(["\xDE\xAD\xBE\xEF", "\x01"])
        ->and($came_back === $picture)->toBeTrue();
});

it('sends LSB first whether or not the controller can', function () {
    $slave = loopedSlave(fn ($factory) => $factory->endianness(SPIEndianness::LSB));

    expect($slave->transfer("\x01\x80\xF0"))->toBe([0x01, 0x80, 0xF0]);
});

it('gives one chip select its fd back on close(), and opens the bus again after disconnect()', function () {
    $slave = loopedSlave();
    $slave->close();

    expect(Chardev\SPI_IOC_RD_MODE32($slave->handle()->fd, $mode))->toBe(-1)
        ->and(fn () => $slave->write("\x00"))->toThrow(SPIException::class, 'is closed.');

    $this->driver->disconnect($this->bus);

    expect(loopedSlave()->transfer("\x5A"))->toBe([0x5A]);
});

it('never lets a child process inherit the device', function () {
    loopedSlave();

    expect((string) shell_exec('ls -l /proc/self/fd 2>/dev/null'))->not->toContain('/dev/spidev');
});
