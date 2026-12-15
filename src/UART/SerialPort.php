<?php

namespace Microscrap\ScrapyardLinux\UART;

/** One open tty. */
final readonly class SerialPort
{
    public function __construct(
        public int $fd,
        public string $path,
        public int $baud,
    ) {}
}
