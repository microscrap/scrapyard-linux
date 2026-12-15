<?php

namespace Microscrap\ScrapyardLinux\SPI;

use GeneralPurposeIO\Contracts\NutsAndBolts\SegmentKind;
use GeneralPurposeIO\Contracts\NutsAndBolts\TransactionSegment;

/** One spidev transfer: what goes out, as bytes or an address, and where what comes in goes. */
final readonly class SpidevPart
{
    public function __construct(
        /** Which segment of the call it belongs to: a long segment is several parts. */
        public int $segment,
        public int $length,
        public string $bytes = '',
        public int $from = 0,
        public int $into = 0,
        /** What comes in is handed back to PHP. */
        public bool $returned = false,
    ) {}

    public static function of(int $position, TransactionSegment $segment): self
    {
        $returned = $segment->kind === SegmentKind::READ || $segment->kind === SegmentKind::EXCHANGE;

        return new self($position, $segment->length, $segment->bytes, $segment->from, $segment->into, $returned);
    }

    /** $length bytes of this part, from its byte $at on. */
    public function slice(int $at, int $length): self
    {
        return new self(
            $this->segment,
            $length,
            $this->bytes === '' ? '' : substr($this->bytes, $at, $length),
            $this->from === 0 ? 0 : $this->from + $at,
            $this->into === 0 ? 0 : $this->into + $at,
            $this->returned,
        );
    }
}
