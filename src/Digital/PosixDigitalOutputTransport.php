<?php

namespace Microscrap\ScrapyardLinux\Digital;

use gpiod_line_request;
use GeneralPurposeIO\Contracts\Digital\DigitalIOException;
use GeneralPurposeIO\Digital\DigitalOutputTransport;

class PosixDigitalOutputTransport extends DigitalOutputTransport
{
    public function __construct(
        int $pin,
        public readonly string $chip_path,
        public readonly gpiod_line_request $handle,
    ) {
        parent::__construct($pin);
    }

    public function read(): bool
    {
        $this->ensureOpen();

        $value = gpiod_line_request_get_value($this->handle, $this->pin);

        return $value === GPIOD_LINE_VALUE_ERROR
            ? throw DigitalIOException::lineReadFailed($this->chip_path, $this->pin)
            : $value === GPIOD_LINE_VALUE_ACTIVE;
    }

    /** Hands back the level the line reports once it is set. */
    public function write(bool $state): bool
    {
        $this->ensureOpen();

        gpiod_line_request_set_value($this->handle, $this->pin, $state ? GPIOD_LINE_VALUE_ACTIVE : GPIOD_LINE_VALUE_INACTIVE);

        return $this->read();
    }

    protected function release(): void
    {
        gpiod_line_request_release($this->handle);
    }
}
