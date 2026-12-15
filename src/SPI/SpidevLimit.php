<?php

namespace Microscrap\ScrapyardLinux\SPI;

enum SpidevLimit: int
{
    /** SPI_IOC_MESSAGE's size field is 14 bits: 16383 bytes of 32-byte structs. */
    case TRANSFERS = 511;

    /**
     * spidev counts each transfer against bufsiz as its length rounded up to ARCH_DMA_MINALIGN: 128 on arm64 (measured
     * on the Pi 5, kernel 6.12: 1 + 65409 bytes is refused at bufsiz 65536, 1 + 65408 taken), smaller elsewhere.
     */
    case ALIGNMENT = 128;

    /** bufsiz, unless the spidev module was told otherwise. */
    case BUFSIZ = 4096;
}
