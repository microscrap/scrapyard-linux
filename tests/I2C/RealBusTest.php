<?php

use GeneralPurposeIO\Contracts\NutsAndBolts\Transaction;
use Microscrap\ScrapyardLinux\I2C\PosixI2CConnectionDriver;

/** SCRAPYARD_I2C names a bus with an SSD1306 at 0x3C and nothing at 0x3D: "1" for /dev/i2c-1. */
beforeEach(function () {
    $bus = getenv('SCRAPYARD_I2C');

    if ($bus === false || $bus === '') {
        $this->markTestSkipped('set SCRAPYARD_I2C, such as 1, to run this on a real bus with an SSD1306 at 0x3C');
    }

    $this->bus = (int) $bus;
    $this->driver = new PosixI2CConnectionDriver;
    $this->driver->connectTo($this->bus)->register();
});

afterEach(function () {
    if (isset($this->driver)) {
        $this->driver->disconnect($this->bus);
    }
});

it('finds the chip that is there and not one that is not', function () {
    expect($this->driver->device($this->bus, 0x3C)->probe())->toBeTrue()
        ->and($this->driver->device($this->bus, 0x3D)->probe())->toBeFalse();
});

it('reads the panel\'s status into PHP and into memory, and writes to it from both', function () {
    $panel = $this->driver->device($this->bus, 0x3C);
    $memory = posi_mem_alloc(2);

    // 0x00 starts commands, 0xE3 is NOP; a plain read answers the status register
    posi_mem_write($memory, "\xE3\xE3");
    $outcome = $panel->transact((new Transaction)
        ->write("\x00\xE3")->release()
        ->write("\x00")->writeFrom($memory, 2)->release()
        ->read(1)->release()
        ->readInto($memory, 1));
    $stored = posi_mem_read($memory, 1);
    posi_mem_free($memory);

    expect($outcome->completed)->toBeTrue()
        ->and($outcome->reads)->toHaveCount(1)
        ->and($stored)->toBe($outcome->reads[0])
        ->and($panel->read(1))->toBe([ord($stored)])
        ->and($panel->writeLeadFrom("\x00", []))->toBe(1);
});

it('names the message an absent chip did not acknowledge', function () {
    $nobody = $this->driver->device($this->bus, 0x3D);

    expect($nobody->transact((new Transaction)->wait(1)->write("\x00")->write("\xE3"))->failed_at)->toBe(1)
        ->and($nobody->write("\x00\xE3"))->toBe(-1)
        ->and($nobody->read(1))->toBeFalse()
        ->and($nobody->writeRead("\x00", 1))->toBeFalse();
});
