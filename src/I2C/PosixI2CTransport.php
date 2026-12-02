<?php

namespace Microscrap\ScrapyardLinux\I2C;

use Microscrap\Bindings\I2C\Bus;
use GeneralPurposeIO\Contracts\I2C\WritesLeadFromMemory;
use GeneralPurposeIO\Contracts\NutsAndBolts\WritesFromMemory;
use GeneralPurposeIO\I2C\I2CTransport;
use Microscrap\Bindings\I2C\Enums\I2CMsgFlag;
use Microscrap\Bindings\I2C\DataObjects\I2CBus;
use Microscrap\Bindings\I2C\Enums\SMBusReadWrite;
use Microscrap\ScrapyardLinux\I2C\Enums\I2CRdwrIoctlMaxMsgs;

class PosixI2CTransport extends I2CTransport implements WritesFromMemory, WritesLeadFromMemory
{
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

    public function probe(): bool
    {
        $this->ensureOpen();
        $this->awaitTurn();

        $bus = new I2CBus($this->fd, '', $this->address);

        if (Bus::i2cSetSlaveAddr($bus, $this->address) !== 0) {
            return false;
        }

        if (function_exists('i2c_smbus_write_quick')) {
            return i2c_smbus_write_quick($bus, SMBusReadWrite::WRITE) === 0;
        }

        // Fallback when SMBus helpers are unavailable: empty write transaction.
        return i2c_write($bus, '') >= 0;
    }

    public function read(int $len): array|false
    {
        $this->ensureOpen();
        $this->ensureFits($len);
        $this->awaitTurn();

        $bus = $this->addressedBus();

        if (is_null($bus)) {
            return false;
        }

        $bytes = i2c_read($bus, $len);

        if ($bytes === false) {
            return false;
        }

        return bytes2array($bytes);
    }

    public function write(array|string $data): int
    {
        if (is_array($data)) {
            $data = array2bytes($data);
        }

        $this->ensureOpen();
        $this->ensureFits(strlen($data));
        $this->awaitTurn();

        $bus = $this->addressedBus();

        if (is_null($bus)) {
            return -1;
        }

        return i2c_write($bus, $data);
    }

    public function writeRead(array|string $bytes_to_write, int $bytes_to_read): array|false
    {
        $write_bytes = is_array($bytes_to_write) ? array2bytes($bytes_to_write) : $bytes_to_write;

        $this->ensureOpen();
        $this->ensureFits(strlen($write_bytes));
        $this->ensureFits($bytes_to_read);
        $this->awaitTurn();

        $bus = new I2CBus($this->fd, "", $this->address);

        $result = i2c_rdwr($bus, [
            ['flags' => 0, 'data' => $write_bytes],
            ['flags' => I2CMsgFlag::M_RD->value, 'len' => $bytes_to_read],
        ]);

        if ($result === false) {
            return false;
        }

        return bytes2array($result);
    }

    /** The bytes at each [address, length] span, in order, as one write message. */
    public function writeFrom(array $spans): int
    {
        return $this->writeLeadFrom('', $spans);
    }

    /**
     * $lead, then the bytes at each [address, length] span, as one write
     * message (one START) gathered natively by i2c_write_from(); no PHP string
     * holds the span bytes. -1 when the kernel refuses this transport's
     * address or the transfer.
     */
    public function writeLeadFrom(array|string $lead, array $spans): int
    {
        $bytes = is_array($lead) ? array2bytes($lead) : $lead;

        $this->ensureOpen();
        $this->ensureFits(strlen($bytes) + array_sum(array_column($spans, 1)));
        $this->awaitTurn();

        $bus = $this->addressedBus();

        if (is_null($bus)) {
            return -1;
        }

        return i2c_write_from($bus, $bytes, $spans);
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

        if (count($chunks) === 0) {
            return [];
        }

        $bus = new I2CBus($this->fd, "", $this->address);

        foreach (array_chunk($chunks, I2CRdwrIoctlMaxMsgs::MAX_MESSAGES_PER_TRANSFER->value) as $batch) {
            $result = i2c_rdwr($bus, array_map(
                static fn (string $chunk): array => ['flags' => 0, 'data' => $chunk],
                $batch,
            ));

            if ($result === false) {
                return false;
            }
        }

        return array_map('strlen', $chunks);
    }

    /**
     * Plain read()/write() on an i2c-dev descriptor go to the descriptor's
     * current slave, and every transport on a bus shares one descriptor.
     * Select this transport's address before each plain transfer; null when
     * the kernel refuses it.
     */
    protected function addressedBus(): ?I2CBus
    {
        $bus = new I2CBus($this->fd, '', $this->address);

        return Bus::i2cSetSlaveAddr($bus, $this->address) === 0 ? $bus : null;
    }

    /** The fd belongs to the bus; the driver's disconnect() closes it. */
    protected function release(): void {}
}
