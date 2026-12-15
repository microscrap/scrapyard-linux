<?php

namespace Microscrap\ScrapyardLinux\UART\Enums;

/** The asm-generic/termbits.h flags ext-posi has no constant for: ECHO is a PHP keyword, CRTSCTS is not POSIX. */
enum TermiosFlag: int
{
    /** In c_lflag. */
    case ECHO_INPUT = 0x0008;

    /** In c_cflag: hardware flow control. The top bit, as a shift: 0x80000000 is a float on a 32-bit PHP. */
    case CRTSCTS = 1 << 31;
}
