<?php

namespace Microscrap\ScrapyardLinux\SPI;

/** One open /dev/spidev<bus>.<cs>, and what it was opened with. */
final readonly class Spidev
{
    public function __construct(
        public int $fd,
        public string $path,
        public int $mode,
        public int $speed,
        public int $bits_per_word,
    ) {}
}
