<?php

namespace Microscrap\ScrapyardLinux\Digital;

use GeneralPurposeIO\Contracts\Digital\DigitalIOException;
use GeneralPurposeIO\Contracts\Digital\LineBias;
use GeneralPurposeIO\Digital\DigitalIOConnectionDriver;

class PosixDigitalIOConnectionDriver extends DigitalIOConnectionDriver
{
    protected function newConnection(int|string $device): PosixDigitalIOConnectionFactory
    {
        $device = (int) $device;

        if (! file_exists("/dev/gpiochip{$device}")) {
            throw new DigitalIOException("Device {$device} does not exist");
        }

        return new PosixDigitalIOConnectionFactory($device, $this);
    }

    protected function getOutputTransport(string|int $device, int $pin): PosixDigitalOutputTransport
    {
        $key = "{$device}:{$pin}";

        if (isset($this->pins[$key])) {
            return $this->pins[$key] instanceof PosixDigitalOutputTransport
                ? $this->pins[$key]
                : throw new DigitalIOException("Pin {$pin} on device {$device} is not an output");
        }

        $chip = $this->chip($device);
        $settings = gpiod_line_settings_new();
        gpiod_line_settings_set_direction($settings, GPIOD_LINE_DIRECTION_OUTPUT);

        return $this->pins[$key] = new PosixDigitalOutputTransport($pin, $chip->path, $chip->request($pin, $settings));
    }

    protected function getInputTransport(string|int $device, int $pin, LineBias $bias = LineBias::AS_IS, bool $active_low = false): PosixDigitalInputTransport
    {
        $key = "{$device}:{$pin}";

        if (isset($this->pins[$key])) {
            return $this->pins[$key] instanceof PosixDigitalInputTransport
                ? $this->pins[$key]
                : throw new DigitalIOException("Pin {$pin} on device {$device} is not an input");
        }

        $chip = $this->chip($device);
        $handle = $chip->request($pin, PosixDigitalInputTransport::settings($bias, $active_low));

        return $this->pins[$key] = new PosixDigitalInputTransport($pin, $chip->path, $handle, $bias, $active_low);
    }

    /** @param  GpiodChip  $handle */
    protected function closeConnection(mixed $handle): void
    {
        $handle->close();
    }

    private function chip(string|int $device): GpiodChip
    {
        return $this->connections->get($device);
    }
}
