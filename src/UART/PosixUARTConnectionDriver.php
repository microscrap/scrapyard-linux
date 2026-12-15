<?php

namespace Microscrap\ScrapyardLinux\UART;

use GeneralPurposeIO\Contracts\UART\UARTException;
use GeneralPurposeIO\UART\UARTConnectionDriver;

class PosixUARTConnectionDriver extends UARTConnectionDriver
{
    protected function newConnection(string $device): PosixUARTConnectionFactory
    {
        if (! file_exists($device)) {
            throw UARTException::couldNotOpenUARTPort($device);
        }

        return new PosixUARTConnectionFactory($device, $this);
    }

    protected function getTransport(string $device): PosixUARTTransport
    {
        /** @var SerialPort $handle */
        $handle = $this->connections->get($device);

        return new PosixUARTTransport($device, $handle);
    }

    /** @param SerialPort $handle */
    protected function closeConnection(mixed $handle): void
    {
        posix_close($handle->fd);
    }
}
