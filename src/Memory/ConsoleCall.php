<?php

namespace Microscrap\ScrapyardLinux\Memory;

/** The console requests a framebuffer's owner makes (`linux/kd.h`). */
enum ConsoleCall: int
{
    case SET_MODE = 0x4B3A;
}
