<?php

namespace Microscrap\ScrapyardLinux\I2C;

use Chardev;
use GeneralPurposeIO\Contracts\I2C\I2CException;
use GeneralPurposeIO\Contracts\I2C\WritesLeadFromMemory;
use GeneralPurposeIO\Contracts\NutsAndBolts\SegmentKind;
use GeneralPurposeIO\Contracts\NutsAndBolts\Transaction;
use GeneralPurposeIO\Contracts\NutsAndBolts\TransactionOutcome;
use GeneralPurposeIO\Contracts\NutsAndBolts\TransactionSegment;
use GeneralPurposeIO\Contracts\NutsAndBolts\Transacts;
use GeneralPurposeIO\Contracts\NutsAndBolts\WritesFromMemory;
use GeneralPurposeIO\I2C\I2CTransport;
use GeneralPurposeIO\NutsAndBolts\I2CMessage;
use GeneralPurposeIO\NutsAndBolts\I2CMessages;
use Microscrap\ScrapyardLinux\I2C\Enums\I2CRdwrIoctlMaxMsgs;

/**
 * One slave on /dev/i2c-N, whose fd every slave on the bus shares. Every transfer is an I2C_RDWR, whose messages
 * carry the address themselves, so no slave's call depends on another's. A message that is one span of memory is sent
 * from it, or received into it, by the kernel; PHP never holds its bytes.
 */
class PosixI2CTransport extends I2CTransport implements Transacts, WritesFromMemory, WritesLeadFromMemory
{
    /** The kernel said no driver of its own holds this address. */
    private bool $unclaimed = false;

    public function __construct(
        int $address,
        public readonly int $fd
    ) {
        parent::__construct($address);
    }

    public function handle(): int
    {
        return $this->fd;
    }

    /**
     * Whether a chip answers, asked the way i2cdetect asks: an empty write, or a one-byte read where an empty write
     * could corrupt an EEPROM or the adapter cannot send one.
     */
    public function probe(): bool
    {
        $this->ensureOpen();
        $this->awaitTurn();

        if (Chardev\I2C_SLAVE($this->fd, $this->address) === -1 || Chardev\I2C_FUNCS($this->fd, $functions) === -1) {
            return false;
        }

        $eeprom = ($this->address >= 0x30 && $this->address <= 0x37) || ($this->address >= 0x50 && $this->address <= 0x5F);

        if (! $eeprom && ($functions & Chardev\I2C_FUNC_SMBUS_QUICK) !== 0) {
            $nothing = null;

            return Chardev\I2C_SMBUS($this->fd, Chardev\I2C_SMBUS_WRITE, 0, Chardev\I2C_SMBUS_QUICK, $nothing) !== -1;
        }

        $byte = "\0";

        return Chardev\I2C_SMBUS($this->fd, Chardev\I2C_SMBUS_READ, 0, Chardev\I2C_SMBUS_BYTE, $byte) !== -1;
    }

    public function read(int $len): array|false
    {
        $this->ensureOpen();
        $this->ensureFits($len);
        $this->awaitTurn();

        if (! $this->unclaimed()) {
            return false;
        }

        $messages = new Chardev\I2cMessages(1);
        $this->reads($messages, 0, $len);

        return $this->send($messages) ? bytes2array($messages->received(0)) : false;
    }

    public function write(array|string $data): int
    {
        return $this->writeLeadFrom($data, []);
    }

    public function writeRead(array|string $bytes_to_write, int $bytes_to_read): array|false
    {
        $out = is_array($bytes_to_write) ? array2bytes($bytes_to_write) : $bytes_to_write;

        $this->ensureOpen();
        $this->ensureFits(strlen($out));
        $this->ensureFits($bytes_to_read);
        $this->awaitTurn();

        $messages = new Chardev\I2cMessages(2);
        $this->writes($messages, 0, $out);
        $this->reads($messages, 1, $bytes_to_read);

        return $this->send($messages) ? bytes2array($messages->received(1)) : false;
    }

    /** The bytes at each [address, length] span, in order, as one write message. */
    public function writeFrom(array $spans): int
    {
        return $this->writeLeadFrom('', $spans);
    }

    /**
     * $lead, then the bytes at each [address, length] span, as one write message (one START). -1 when the kernel
     * refuses this transport's address or the transfer.
     */
    public function writeLeadFrom(array|string $lead, array $spans): int
    {
        $lead = is_array($lead) ? array2bytes($lead) : $lead;
        $length = strlen($lead) + array_sum(array_column($spans, 1));

        $this->ensureOpen();
        $this->ensureFits($length);
        $this->awaitTurn();

        if (! $this->unclaimed()) {
            return -1;
        }

        $messages = new Chardev\I2cMessages(1);

        if ($lead === '' && count($spans) === 1) {
            $messages->set(0, $this->address, 0, $length, $spans[0][0]);
        } else {
            $this->writes($messages, 0, $lead);
            $at = strlen($lead);

            foreach ($spans as [$address, $bytes]) {
                $messages->copy(0, $at, $address, $bytes);
                $at += $bytes;
            }
        }

        return $this->send($messages) ? $length : -1;
    }

    /** Each chunk is its own message; batches of 42 messages per transfer, a STOP between batches. */
    public function bulkWrite(array|string $messages): array|false
    {
        $this->ensureOpen();

        $chunks = static::normalizeBulkMessages($messages);

        foreach ($chunks as $chunk) {
            $this->ensureFits(strlen($chunk));
        }

        $this->awaitTurn();

        foreach (array_chunk($chunks, I2CRdwrIoctlMaxMsgs::MAX_MESSAGES_PER_TRANSFER->value) as $batch) {
            $transfer = new Chardev\I2cMessages(count($batch));

            foreach ($batch as $i => $chunk) {
                $this->writes($transfer, $i, $chunk);
            }

            if (! $this->send($transfer)) {
                return false;
            }
        }

        return array_map('strlen', $chunks);
    }

    /** Each group of messages is one I2C_RDWR: a START, a repeated START between messages, and a STOP. */
    public function transact(Transaction $transaction): TransactionOutcome
    {
        $steps = I2CMessages::of($transaction, static::class);

        foreach ($steps as $step) {
            if (is_array($step)) {
                $this->ensureSendable($step);
            }
        }

        $this->ensureOpen();
        $this->awaitTurn();

        $reads = [];

        foreach ($steps as $position => $step) {
            if ($step instanceof TransactionSegment) {
                $step->kind === SegmentKind::LINE ? $step->line->write($step->level) : usleep($step->microseconds);

                continue;
            }

            if (! $this->unclaimed() || ! $this->group($step, $reads)) {
                return TransactionOutcome::refused($position, $reads);
            }
        }

        return TransactionOutcome::completed($reads);
    }

    /** The fd belongs to the bus; the driver's disconnect() closes it. */
    protected function release(): void {}

    protected function send(Chardev\I2cMessages $messages): bool
    {
        return Chardev\I2C_RDWR($this->fd, $messages) !== -1;
    }

    /**
     * What one I2C_RDWR can carry.
     *
     * @param  non-empty-list<I2CMessage>  $messages
     */
    private function ensureSendable(array $messages): void
    {
        $most = I2CRdwrIoctlMaxMsgs::MAX_MESSAGES_PER_TRANSFER->value;

        if (count($messages) > $most) {
            throw I2CException::tooManyMessages(count($messages), $most);
        }

        foreach ($messages as $message) {
            $next = null;

            foreach ($message->reads ? $message->segments : [] as $segment) {
                // one message is received into one buffer
                if (! is_null($next) && $segment->into !== $next) {
                    throw I2CException::readScattered();
                }

                $next = $segment->into === 0 ? 0 : $segment->into + $segment->length;
            }
        }
    }

    /**
     * @param  non-empty-list<I2CMessage>  $group
     * @param  list<string>  $reads  what came in so far, one per read() segment
     */
    private function group(array $group, array &$reads): bool
    {
        $messages = new Chardev\I2cMessages(count($group));

        foreach ($group as $i => $message) {
            $first = $message->segments[array_key_first($message->segments)];

            match (true) {
                $first->into !== 0 => $messages->set($i, $this->address, Chardev\I2C_M_RD, $message->length(), $first->into),
                $message->reads => $this->reads($messages, $i, $message->length()),
                $first->from !== 0 && count($message->segments) === 1 => $messages->set($i, $this->address, 0, $first->length, $first->from),
                default => $this->gather($messages, $i, $message),
            };
        }

        if (! $this->send($messages)) {
            return false;
        }

        foreach ($group as $i => $message) {
            $received = $message->reads ? $messages->received($i) : null;
            $at = 0;

            foreach (is_null($received) ? [] : $message->segments as $segment) {
                $reads[] = substr($received, $at, $segment->length);
                $at += $segment->length;
            }
        }

        return true;
    }

    /** One write message out of PHP's bytes and memory, in order: zeros hold memory's place until it is copied in. */
    private function gather(Chardev\I2cMessages $messages, int $index, I2CMessage $message): void
    {
        $bytes = '';
        $spans = [];

        foreach ($message->segments as $segment) {
            if ($segment->kind === SegmentKind::WRITE_FROM) {
                $spans[] = [strlen($bytes), $segment->from, $segment->length];
            }

            $bytes .= $segment->kind === SegmentKind::WRITE_FROM ? str_repeat("\0", $segment->length) : $segment->bytes;
        }

        $this->writes($messages, $index, $bytes);

        foreach ($spans as [$at, $from, $length]) {
            $messages->copy($index, $at, $from, $length);
        }
    }

    private function writes(Chardev\I2cMessages $messages, int $index, string $bytes): void
    {
        $messages->set($index, $this->address, 0, 0, 0);
        $messages->bytes($index, $bytes);
    }

    private function reads(Chardev\I2cMessages $messages, int $index, int $length): void
    {
        $messages->set($index, $this->address, Chardev\I2C_M_RD, 0, 0);
        $messages->reads($index, $length);
    }

    /**
     * I2C_RDWR does not look at who else uses an address, so a chip a kernel driver holds would be talked over.
     * I2C_SLAVE does look, as i2ctransfer relies on. Asked until the kernel says yes once.
     */
    private function unclaimed(): bool
    {
        return $this->unclaimed = $this->unclaimed || Chardev\I2C_SLAVE($this->fd, $this->address) !== -1;
    }
}
