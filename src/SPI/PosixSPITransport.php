<?php

namespace Microscrap\ScrapyardLinux\SPI;

use Chardev;
use Closure;
use GeneralPurposeIO\Contracts\NutsAndBolts\SegmentKind;
use GeneralPurposeIO\Contracts\NutsAndBolts\Transaction;
use GeneralPurposeIO\Contracts\NutsAndBolts\TransactionOutcome;
use GeneralPurposeIO\Contracts\NutsAndBolts\TransactionSegment;
use GeneralPurposeIO\Contracts\NutsAndBolts\Transacts;
use GeneralPurposeIO\Contracts\NutsAndBolts\WritesFromMemory;
use GeneralPurposeIO\Contracts\SPI\SPIException;
use GeneralPurposeIO\SPI\SPITransport;

/**
 * One /dev/spidev<bus>.<cs>. Every call is a run of steps: spidev messages of at most the kernel's bufsiz, with pin
 * changes and pauses between them. Chip select stays asserted from a run's first message to its last step (cs_change
 * on each message's last transfer), so a call of any length is one selection on the wire. Inside select() it stays
 * asserted after the last too, and endSelection() lets it go. Every run, and a whole select(), holds the bus lock, so
 * no other process drives another chip select meanwhile. spidev keeps speed and word size per device for every fd in
 * every process, and any open (a pool worker's included) rewrites them, so every transfer carries this slave's clock
 * and the bus word size itself. Memory named by address goes straight to the kernel; PHP never holds its bytes.
 */
class PosixSPITransport extends SPITransport implements Transacts, WritesFromMemory
{
    /** A message left chip select asserted: it has to be let go. */
    private bool $holding = false;

    public function __construct(
        int $chip_select,
        protected readonly Spidev $handle,
        private readonly int $bus,
        private readonly int $max_message = SpidevLimit::BUFSIZ->value,
        private readonly bool $reverse_bits = false,
    ) {
        parent::__construct($chip_select);
    }

    public function handle(): Spidev
    {
        return $this->handle;
    }

    /** The kernel checks the clock (spi_setup); from then on every transfer of this slave carries it. */
    public function speed(int $hz): static
    {
        $this->ensureOpen();

        if (Chardev\SPI_IOC_WR_MAX_SPEED_HZ($this->handle->fd, $hz) === -1) {
            throw SPIException::speedRefused($this->handle->path, $hz);
        }

        $this->hz = $hz;

        return $this;
    }

    public function read(int $len): array|false
    {
        return $this->bytesIn($this->send([new SpidevPart(0, $len, returned: true)]));
    }

    public function write(array|string $data): int
    {
        $data = is_array($data) ? array2bytes($data) : $data;

        return $this->send([new SpidevPart(0, strlen($data), $data)])->completed ? strlen($data) : -1;
    }

    public function transfer(array|string $data): array|false
    {
        $data = is_array($data) ? array2bytes($data) : $data;

        return $this->bytesIn($this->send([new SpidevPart(0, strlen($data), $data, returned: true)]));
    }

    public function writeRead(array|string $bytes_to_write, int $bytes_to_read): array|false
    {
        $out = is_array($bytes_to_write) ? array2bytes($bytes_to_write) : $bytes_to_write;

        return $this->bytesIn($this->send([new SpidevPart(0, strlen($out), $out), new SpidevPart(1, $bytes_to_read, returned: true)]));
    }

    /**
     * $spans ([address, length]) straight out of memory, in order, as one selection.
     *
     * @param  list<array{int, int}>  $spans
     *
     * @throws SPIException when this slave reverses bits in software
     */
    public function writeFrom(array $spans): int
    {
        $this->ensureReachesMemory();

        $parts = [];

        foreach ($spans as $i => [$address, $length]) {
            $parts[] = new SpidevPart($i, $length, from: $address);
        }

        return $this->send($parts)->completed ? array_sum(array_column($spans, 1)) : -1;
    }

    /** One selection per stretch between release() segments. Inside select(), chip select stays that select()'s. */
    public function transact(Transaction $transaction): TransactionOutcome
    {
        if ($transaction->addressesMemory()) {
            $this->ensureReachesMemory();
        }

        $this->ensureOpen();

        $selections = $this->selections($transaction);

        // a line's own write may hand the stack to another fiber: select() keeps the bus this slave's meanwhile
        return $transaction->movesLines() && ! $this->selected()
            ? $this->select(fn (): TransactionOutcome => $this->run($selections, false))
            : $this->run($selections, $this->selected());
    }

    /** Chip select asserts with the first message; nothing to send yet. */
    protected function beginSelection(): void {}

    protected function endSelection(): void
    {
        $this->letGoOfChipSelect();
    }

    /** A whole selection holds the bus lock, chip select down to chip select up. */
    protected function whileSelected(Closure $selection): mixed
    {
        return SpidevBusLock::for($this->bus)->around($this, $selection);
    }

    protected function release(): void
    {
        posix_close($this->handle->fd);
    }

    /**
     * One SPI_IOC_MESSAGE. $hold leaves chip select asserted after it.
     *
     * @param  non-empty-list<SpidevPart>  $message
     * @return array<int, string>|false what came in, by the index of each part that returns it; false when the kernel refused the message
     */
    protected function message(array $message, bool $hold): array|false
    {
        $transfers = new Chardev\SpiTransfers(count($message));
        $last = array_key_last($message);

        foreach ($message as $i => $part) {
            $transfers->set($i, $part->from, $part->into, $part->length, $this->hz ?? $this->handle->speed, 0, $this->handle->bits_per_word, (int) ($hold && $i === $last), 0, 0, 0);

            if ($part->bytes !== '') {
                $transfers->bytes($i, $this->bits($part->bytes));
            }

            if ($part->returned) {
                $transfers->reads($i, $part->length);
            }
        }

        if (Chardev\SPI_IOC_MESSAGE($this->handle->fd, $transfers) === -1) {
            return false;
        }

        $in = [];

        foreach ($message as $i => $part) {
            if ($part->returned) {
                $in[$i] = $this->bits($transfers->received($i));
            }
        }

        return $in;
    }

    /** @param  list<SpidevPart>  $parts */
    private function send(array $parts): TransactionOutcome
    {
        $this->ensureOpen();

        return $this->run([SpidevMessages::of($parts, $this->max_message)], $this->selected());
    }

    /**
     * Runs each selection's steps. Chip select goes up after a selection's last step, unless $held: then it belongs
     * to a select() around this call.
     *
     * @param  list<list<non-empty-list<SpidevPart>|TransactionSegment>>  $selections
     */
    private function run(array $selections, bool $held): TransactionOutcome
    {
        return SpidevBusLock::for($this->bus)->around($this, function () use ($selections, $held): TransactionOutcome {
            $reads = [];

            foreach ($selections as $steps) {
                try {
                    $refused = $this->steps($steps, $held, $reads);
                } finally {
                    if (! $held) {
                        $this->letGoOfChipSelect();
                    }
                }

                if ($refused !== -1) {
                    unset($reads[$refused]);        // a read cut over several messages came in only in part

                    return TransactionOutcome::refused($refused, array_values($reads));
                }
            }

            return TransactionOutcome::completed(array_values($reads));
        });
    }

    /**
     * @param  list<non-empty-list<SpidevPart>|TransactionSegment>  $steps
     * @param  array<int, string>  $reads  what came in, by segment
     * @return int the first segment of the message the kernel refused; -1 for none
     */
    private function steps(array $steps, bool $held, array &$reads): int
    {
        $last = array_key_last($steps);

        foreach ($steps as $i => $step) {
            if ($step instanceof TransactionSegment) {
                $step->kind === SegmentKind::LINE ? $step->line->write($step->level) : usleep($step->microseconds);

                continue;
            }

            $hold = $held || $i !== $last;
            $in = $this->message($step, $hold);

            if ($in === false) {
                return $step[0]->segment;
            }

            $this->holding = $hold;

            foreach ($in as $part => $bytes) {
                $reads[$step[$part]->segment] = ($reads[$step[$part]->segment] ?? '').$bytes;
            }
        }

        return -1;
    }

    /** @return list<list<non-empty-list<SpidevPart>|TransactionSegment>> each selection's messages, pin changes and pauses, in order */
    private function selections(Transaction $transaction): array
    {
        $selections = [[]];
        $parts = [];

        $flush = function () use (&$selections, &$parts): void {
            array_push($selections[array_key_last($selections)], ...SpidevMessages::of($parts, $this->max_message));
            $parts = [];
        };

        foreach ($transaction->segments() as $position => $segment) {
            if ($segment->length > 0) {
                $parts[] = SpidevPart::of($position, $segment);

                continue;
            }

            $flush();

            if ($segment->kind === SegmentKind::RELEASE) {
                $selections[] = [];
            } else {
                $selections[array_key_last($selections)][] = $segment;
            }
        }

        $flush();

        return $selections;
    }

    private function bytesIn(TransactionOutcome $outcome): array|false
    {
        return $outcome->completed ? bytes2array(implode('', $outcome->reads)) : false;
    }

    /** A zero-length message without cs_change: chip select goes up. Nothing to send when no message left it down. */
    private function letGoOfChipSelect(): void
    {
        if (! $this->holding) {
            return;
        }

        $this->holding = false;
        $this->message([new SpidevPart(0, 0)], false);
    }

    private function ensureReachesMemory(): void
    {
        if ($this->reverse_bits) {
            throw SPIException::memoryNeedsNativeBitOrder($this->handle->path);
        }
    }

    private function bits(string $bytes): string
    {
        return $this->reverse_bits ? BitOrder::reversed($bytes) : $bytes;
    }
}
