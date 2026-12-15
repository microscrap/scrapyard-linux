<?php

namespace Microscrap\ScrapyardLinux\Memory;

/** Error numbers with a meaning of their own here. Linux's values, the same on every board this runs on. */
enum KernelAnswer: int
{
    /** ENOSYS: the driver behind the descriptor does not have this call. */
    case NO_SUCH_CALL = 38;
}
