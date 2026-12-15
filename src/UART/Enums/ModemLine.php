<?php

namespace Microscrap\ScrapyardLinux\UART\Enums;

/** The TIOCM_* bit of each modem line a port drives (asm-generic/termios.h). */
enum ModemLine: int
{
    case DTR = 0x002;
    case RTS = 0x004;
}
