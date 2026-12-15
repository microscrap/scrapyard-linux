<?php

namespace Microscrap\ScrapyardLinux\UART\Enums;

/** The requests that set and clear modem lines (asm-generic/ioctls.h). */
enum ModemControl: int
{
    case TIOCMBIS = 0x5416;
    case TIOCMBIC = 0x5417;
}
