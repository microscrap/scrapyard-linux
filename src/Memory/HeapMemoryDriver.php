<?php

namespace Microscrap\ScrapyardLinux\Memory;

use Chardev;
use Closure;
use GeneralPurposeIO\Contracts\Memory\LendsMemory;
use GeneralPurposeIO\Contracts\Memory\MemoryException;
use GeneralPurposeIO\Contracts\Memory\MemoryRegion;
use GeneralPurposeIO\Memory\MemoryDriver;

/**
 * Memory from a DMA heap, such as `system`. Its region carries the descriptor another device imports the same memory
 * by. One connection per heap.
 */
final class HeapMemoryDriver extends MemoryDriver
{
    use MapsMemory;

    protected function open(string|int $device, ?int $size): LendsMemory
    {
        $allocation = new Chardev\dma_heap_allocation_data;
        $allocation->len = $size ?? throw MemoryException::needsSize($device);
        $allocation->fd_flags = O_RDWR | O_CLOEXEC;

        $heap = $this->openNode($device, "/dev/dma_heap/{$device}");
        $allocated = Chardev\DMA_HEAP_IOCTL_ALLOC($heap, $allocation);
        $errno = Chardev\errno();
        posix_close($heap);

        if ($allocated < 0) {
            throw MemoryException::couldNotOpen($device, $this->reason($errno));
        }

        $buffer = $allocation->fd;

        try {
            $address = $this->map($device, $buffer, $size);
        } catch (MemoryException $refusal) {
            posix_close($buffer);

            throw $refusal;
        }

        return new MappedMemory($device, new MemoryRegion($address, $size, $buffer), static fn () => posix_close($buffer));
    }

    /**
     * Runs $body with the memory coherent for the CPU. Needed around every read or write by address when another
     * device uses the same memory.
     *
     * @template TResult
     *
     * @param  Closure(MemoryRegion): TResult  $body
     * @return TResult
     */
    public function access(string|int $device, Closure $body): mixed
    {
        $region = $this->region($device);
        $this->sync($device, $region, Chardev\DMA_BUF_SYNC_START);

        try {
            return $body($region);
        } finally {
            $this->sync($device, $region, Chardev\DMA_BUF_SYNC_END);
        }
    }

    private function sync(string|int $device, MemoryRegion $region, int $edge): void
    {
        if (Chardev\DMA_BUF_IOCTL_SYNC($region->descriptor, $edge | Chardev\DMA_BUF_SYNC_RW) < 0) {
            throw MemoryException::couldNotOpen($device, 'the CPU cannot have it, '.$this->reason(Chardev\errno()));
        }
    }
}
