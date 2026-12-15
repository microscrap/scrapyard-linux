<?php

namespace Microscrap\ScrapyardLinux\Digital;

use GeneralPurposeIO\Digital\DigitalInputTransport;
use GeneralPurposeIO\Digital\DigitalIOConnectionFactory;

class PosixDigitalIOConnectionFactory extends DigitalIOConnectionFactory
{
    public string $consumer = 'scrapyard-io-digital-io';

    public function __construct(
        int $device,
        PosixDigitalIOConnectionDriver $driver
    ) {
        parent::__construct($device, $driver);
    }

    /** The name tools such as gpioinfo show beside each line this connection holds. */
    public function consumer(string $name): static
    {
        $this->consumer = $name;

        return $this;
    }

    protected function device(): int
    {
        return $this->device;
    }

    protected function getHandle(): GpiodChip
    {
        return GpiodChip::open("/dev/gpiochip{$this->device}", $this->consumer, DigitalInputTransport::QUEUE_DEPTH);
    }
}
