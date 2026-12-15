<?php

namespace Microscrap\ScrapyardLinux\Tests\Fixtures;

use GeneralPurposeIO\Digital\DigitalOutputTransport;

/** An output pin that writes its level into a bus's own log, so the order of the two shows. */
final class LoggedLine extends DigitalOutputTransport
{
    private bool $level = false;

    public function __construct(
        private readonly RecordedSPITransport $bus,
    ) {
        parent::__construct(25);
    }

    public function read(): bool
    {
        return $this->level;
    }

    public function write(bool $state): bool
    {
        $this->bus->log[] = $state ? 'dc high' : 'dc low';

        return $this->level = $state;
    }

    protected function release(): void {}
}
