<?php

namespace Microscrap\ScrapyardLinux\Memory;

/** What a virtual console does with the screen it shares with a framebuffer (`KD_TEXT`, `KD_GRAPHICS`). */
enum ConsoleMode: int
{
    case TEXT = 0;
    case GRAPHICS = 1;
}
