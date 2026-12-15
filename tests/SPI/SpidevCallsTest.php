<?php

use GeneralPurposeIO\Contracts\NutsAndBolts\Transaction;
use GeneralPurposeIO\Contracts\NutsAndBolts\TransactionOutcome;
use GeneralPurposeIO\Contracts\SPI\SPIException;
use GeneralPurposeIO\NutsAndBolts\TransactionRunner;
use Microscrap\ScrapyardLinux\SPI\SpidevBusLock;
use Microscrap\ScrapyardLinux\Tests\Fixtures\LoggedLine;
use Microscrap\ScrapyardLinux\Tests\Fixtures\RecordedSPITransport;

beforeEach(fn () => $this->slave = RecordedSPITransport::on(92));

afterEach(function () {
    if (is_file(SpidevBusLock::path(92))) {
        unlink(SpidevBusLock::path(92));
    }
});

it('sends a panel a window and its pixels in one selection, the DC pin moving between messages', function () {
    $dc = new LoggedLine($this->slave);

    $outcome = TransactionRunner::run($this->slave, (new Transaction)
        ->line($dc, false)->write("\x2A")
        ->line($dc, true)->write("\x00\x00\x00\xEF")
        ->line($dc, false)->write("\x2C")
        ->line($dc, true)->writeFrom(0x10000, 5000));

    expect($outcome)->toEqual(TransactionOutcome::completed())
        ->and($this->slave->log)->toBe([
            'dc low', 'out:2a cs+',
            'dc high', 'out:000000ef cs+',
            'dc low', 'out:2c cs+',
            'dc high', 'from:10000+4096 cs+', 'from:11000+904',
        ]);
});

it('puts everything between two pin changes in one message, and lets chip select go with the last one', function () {
    $outcome = TransactionRunner::run($this->slave, (new Transaction)
        ->write("\x0B\x00")->read(3)->readInto(0x2000, 64)->exchange("\x01\x02")->exchangeInto(0x3000, 0x4000, 8));

    expect($outcome)->toEqual(TransactionOutcome::completed(["\xA5\xA5\xA5", "\xA5\xA5"]))
        ->and($this->slave->log)->toBe(['out:0b00 in:3 into:2000+64 out:0102/in from:3000+8/into:4000']);
});

it('raises chip select at a release(), and holds it through a wait()', function () {
    TransactionRunner::run($this->slave, (new Transaction)->write("\x06")->release()->write("\x20")->wait(1)->read(1));

    expect($this->slave->log)->toBe(['out:06', 'out:20 cs+', 'in:1']);
});

it('names the segment the kernel refused, keeps what came in before it, and lets chip select go', function () {
    $this->slave->refuses = 2;

    $outcome = TransactionRunner::run($this->slave, (new Transaction)->write("\x9F")->read(3)->wait(1)->read(6000)->write("\x01"));

    expect($outcome)->toEqual(TransactionOutcome::refused(3, ["\xA5\xA5\xA5"]))
        ->and($this->slave->log)->toBe(['out:9f in:3 cs+', 'in:4096 cs+', 'in:1904 out:01', 'let go']);
});

it('lets chip select go when a pin cannot be moved', function () {
    $dc = new LoggedLine($this->slave);
    $broken = new class extends \GeneralPurposeIO\Digital\DigitalOutputTransport {
        public function __construct() { parent::__construct(4); }

        public function read(): bool { return false; }

        public function write(bool $state): bool { throw new RuntimeException('the line is gone'); }

        protected function release(): void {}
    };

    expect(fn () => $this->slave->transact((new Transaction)->line($dc, false)->write("\x2C")->line($broken, true)->write("\x00")))
        ->toThrow(RuntimeException::class, 'the line is gone')
        ->and($this->slave->log)->toBe(['dc low', 'out:2c cs+', 'let go']);
});

it('leaves chip select to a select() around it', function () {
    $this->slave->select(function (RecordedSPITransport $slave): void {
        $slave->write("\x0B");
        $slave->transact((new Transaction)->write("\x01")->read(1));
    });

    expect($this->slave->log)->toBe(['out:0b cs+', 'out:01 in:1 cs+', 'let go']);
});

it('sends a read, a write, a transfer and a writeRead as one selection each', function () {
    expect($this->slave->read(2))->toBe([0xA5, 0xA5])
        ->and($this->slave->write([0x01, 0x02]))->toBe(2)
        ->and($this->slave->transfer("\x03"))->toBe([0xA5])
        ->and($this->slave->writeRead("\x0B", 2))->toBe([0xA5, 0xA5])
        ->and($this->slave->writeFrom([[0x1000, 100], [0x2000, 100]]))->toBe(200)
        ->and($this->slave->log)->toBe(['in:2', 'out:0102', 'out:03/in', 'out:0b in:2', 'from:1000+100 from:2000+100']);
});

it('sends nothing for nothing', function () {
    expect($this->slave->write(''))->toBe(0)
        ->and($this->slave->writeFrom([]))->toBe(0)
        ->and($this->slave->log)->toBe([]);
});

it('counts each transfer rounded up to 128 bytes, as spidev does, and fills every message', function () {
    $this->slave->writeFrom([[0x1000, 960], [0x10000, 5000]]);
    $rows = RecordedSPITransport::on(92);
    $rows->writeFrom(array_map(fn (int $row): array => [0x1000 + $row * 960, 100], range(0, 39)));

    expect($this->slave->log)->toBe(['from:1000+960 from:10000+3072 cs+', 'from:10c00+1928'])
        ->and(array_map(fn (string $message): int => substr_count($message, 'from:'), $rows->log))->toBe([32, 8]);
});

it('caps a message at the 511 transfers one request can carry', function () {
    $slave = RecordedSPITransport::on(92, bufsiz: 131_072);
    $slave->writeFrom(array_map(fn (int $row): array => [0x1000 + $row * 64, 4], range(0, 599)));

    expect(array_map(fn (string $message): int => substr_count($message, 'from:'), $slave->log))->toBe([511, 89]);
});

it('refuses memory before anything is sent when it reverses bits in software', function () {
    $slave = RecordedSPITransport::on(92, reverse_bits: true);

    expect(fn () => $slave->writeFrom([[0x1000, 4]]))->toThrow(SPIException::class, 'reverses bits')
        ->and(fn () => $slave->transact((new Transaction)->write("\x01")->readInto(0x1000, 4)))->toThrow(SPIException::class, 'reverses bits')
        ->and($slave->log)->toBe([]);
});
