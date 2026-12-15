<?php

use GeneralPurposeIO\Contracts\I2C\I2CException;
use GeneralPurposeIO\Contracts\NutsAndBolts\Transaction;
use GeneralPurposeIO\Contracts\NutsAndBolts\TransactionOutcome;

beforeEach(fn () => $this->slave = nullI2CTransport());
afterEach(fn () => posix_close($this->slave->fd));

it('refuses a read that would go to more than one place', function () {
    $split = fn (Transaction $reads) => fn () => $this->slave->transact($reads);

    expect($split((new Transaction)->read(2)->readInto(0x1000, 4)))->toThrow(I2CException::class, 'received into one buffer')
        ->and($split((new Transaction)->readInto(0x1000, 4)->read(2)))->toThrow(I2CException::class, 'received into one buffer')
        ->and($split((new Transaction)->readInto(0x1000, 4)->readInto(0x2000, 4)))->toThrow(I2CException::class, 'received into one buffer');
});

it('refuses more joined messages than one transfer takes', function () {
    $transaction = new Transaction;

    foreach (range(0, 21) as $register) {
        $transaction->write(chr($register))->read(1);
    }

    expect(fn () => $this->slave->transact($transaction))->toThrow(I2CException::class, '44 I2C messages');
});

it('answers where the bus refused, and stops there', function () {
    expect($this->slave->transact((new Transaction)->wait(1)->write("\x00")->release()->readInto(0x1000, 4)))
        ->toEqual(TransactionOutcome::refused(1));
});
