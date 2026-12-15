<?php

namespace Microscrap\ScrapyardLinux\Memory;

use GeneralPurposeIO\Contracts\Memory\LendsMemory;
use GeneralPurposeIO\Contracts\Memory\MemoryException;
use GeneralPurposeIO\Contracts\Memory\MemoryRegion;
use GeneralPurposeIO\Memory\MemoryDriver;

/**
 * POSIX shared memory, by name. The first process to connect makes it, with a size, and takes the name away when it
 * disconnects; another joins it with the same size or none. A process that still has it mapped keeps it.
 */
final class SharedMemoryDriver extends MemoryDriver
{
    use MapsMemory;

    protected function open(string|int $device, ?int $size): LendsMemory
    {
        $name = '/'.ltrim((string) $device, '/');
        $made = ! is_null($size);
        $fd = $made ? shm_open($name, O_RDWR | O_CREAT | O_EXCL | O_CLOEXEC, 0600) : -1;

        if ($fd < 0) {
            $made = false;
            $fd = shm_open($name, O_RDWR | O_CLOEXEC, 0600);
        }

        if ($fd < 0) {
            throw is_null($size) ? MemoryException::needsSize($device) : MemoryException::couldNotOpen($device, $this->reason(posi_errno()));
        }

        try {
            $length = $made ? $this->sized($device, $fd, $size) : $this->joined($device, $fd, $size);
            $mapping = new MemoryRegion($this->map($device, $fd, $length), $length);
        } catch (MemoryException $refusal) {
            if ($made) {
                shm_unlink($name);
            }

            throw $refusal;
        } finally {
            posix_close($fd);
        }

        return new MappedMemory($device, $mapping, static fn () => $made ? shm_unlink($name) : null);
    }

    private function sized(string|int $device, int $fd, int $size): int
    {
        return posix_ftruncate($fd, $size) === 0 ? $size : throw MemoryException::couldNotOpen($device, $this->reason(posi_errno()));
    }

    /** Memory someone else made keeps its size: changing it would pull it out from under them. */
    private function joined(string|int $device, int $fd, ?int $size): int
    {
        $length = posix_lseek($fd, 0, SEEK_END);

        return $length > 0 && $length === ($size ?? $length)
            ? $length
            : throw MemoryException::couldNotOpen($device, "it exists with {$length} bytes");
    }
}
