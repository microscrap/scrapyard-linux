<?php

namespace Microscrap\ScrapyardLinux\UART;

use GeneralPurposeIO\Contracts\UART\UARTException;
use GeneralPurposeIO\UART\UARTTransport;
use Microscrap\ScrapyardLinux\UART\Enums\ModemControl;
use Microscrap\ScrapyardLinux\UART\Enums\ModemLine;

class PosixUARTTransport extends UARTTransport
{
    /**
     * The port's fd as a stream, opened the first time the loop asks. Once open it owns the fd: no dup, so the
     * close-on-exec flag holds, and fclose() is what gives the fd back.
     * @var resource|null
     */
    private $stream = null;

    public function __construct(
        string $device,
        public readonly SerialPort $port,
    ) {
        parent::__construct($device, $port->baud);
    }

    public function handle(): SerialPort
    {
        return $this->port;
    }

    public function path(): string
    {
        return $this->port->path;
    }

    public function dtr(bool $asserted): void
    {
        $this->modemLine(ModemLine::DTR, $asserted);
    }

    public function rts(bool $asserted): void
    {
        $this->modemLine(ModemLine::RTS, $asserted);
    }

    /**
     * VMIN=0: whatever the kernel holds, possibly nothing. A hung-up port (an unplugged ttyUSB) reads 0 bytes while
     * poll calls it ready: a second read tells that apart from bytes that landed after the first one.
     */
    protected function drainBytes(): string
    {
        $bytes = posix_read($this->port->fd, 4096);

        if ($bytes === '' && posix_ppoll($this->port->fd, 0, POLLIN) > 0) {
            $bytes = posix_read($this->port->fd, 4096);

            if ($bytes === '') {
                throw UARTException::readFailed($this->device);
            }
        }

        return $bytes === false ? throw UARTException::readFailed($this->device) : $bytes;
    }

    protected function awaitBytes(int $timeout_ms): void
    {
        posix_ppoll($this->port->fd, $timeout_ms < 0 ? -1 : $timeout_ms * 1_000_000, POLLIN);
    }

    /** n_tty reports POLLOUT only while fewer than 256 bytes are queued, so a TX_CHUNK always fits then. */
    protected function roomNow(): bool
    {
        return posix_ppoll($this->port->fd, 0, POLLOUT) > 0;
    }

    protected function awaitRoom(int $timeout_ms): void
    {
        posix_ppoll($this->port->fd, $timeout_ms < 0 ? -1 : $timeout_ms * 1_000_000, POLLOUT);
    }

    protected function transmit(string $bytes): int
    {
        return posix_write($this->port->fd, $bytes, strlen($bytes));
    }

    protected function purge(): void
    {
        tcflush($this->port->fd, TCIOFLUSH);
    }

    protected function release(): void
    {
        is_null($this->stream) ? posix_close($this->port->fd) : fclose($this->stream);
    }

    protected function intakeStreams(): array
    {
        $this->stream ??= posix_fdopen($this->port->fd, 'r') ?: throw UARTException::intakeStreamFailed($this->device);

        return [$this->stream];
    }

    protected function samplingInterval(): ?float
    {
        return null;
    }

    private function modemLine(ModemLine $line, bool $asserted): void
    {
        $this->ensureOpen();

        $request = $asserted ? ModemControl::TIOCMBIS : ModemControl::TIOCMBIC;

        if (ioctl($this->port->fd, $request->value, ['value' => $line->value], $unused) < 0) {
            throw UARTException::modemLinesUnsupported($this->device, $line->name);
        }
    }
}
