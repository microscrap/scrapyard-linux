<?php

namespace Microscrap\ScrapyardLinux\Memory;

use Closure;
use GeneralPurposeIO\Contracts\Memory\LendsMemory;
use GeneralPurposeIO\Contracts\Memory\MemoryException;
use GeneralPurposeIO\Contracts\Memory\MemoryRegion;

/** A mapping, lent until it is released. */
class MappedMemory implements LendsMemory
{
    private bool $released = false;

    /**
     * @param  MemoryRegion  $mapping  the whole mapping, as munmap() takes it back
     * @param  Closure(): void  $closing  gives back what the mapping was made from, once it is unmapped
     */
    public function __construct(
        protected readonly string|int $device,
        private readonly MemoryRegion $mapping,
        private readonly Closure $closing,
    ) {}

    public function region(): MemoryRegion
    {
        return $this->released ? throw MemoryException::released($this->device) : $this->mapping;
    }

    public function release(): void
    {
        if ($this->released) {
            return;
        }

        $this->released = true;
        munmap($this->mapping->address, $this->mapping->length);
        ($this->closing)();
    }
}
