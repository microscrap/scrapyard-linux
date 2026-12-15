<?php

namespace Microscrap\ScrapyardLinux\Memory;

use GeneralPurposeIO\Contracts\Memory\MemoryException;

/** Opening a device node and mapping it, with the kernel's reason in what is thrown. */
trait MapsMemory
{
    /** Opened close-on-exec, so no child process holds it. */
    private function openNode(string|int $device, string $path): int
    {
        $fd = posix_open($path, O_RDWR | O_CLOEXEC);

        return $fd < 0 ? throw MemoryException::couldNotOpen($device, "{$path}: ".$this->reason(posi_errno())) : $fd;
    }

    /** @return int the address $length bytes of $fd are mapped at, shared with everyone else who maps them */
    private function map(string|int $device, int $fd, int $length, int $offset = 0): int
    {
        $address = mmap(0, $length, PROT_READ | PROT_WRITE, MAP_SHARED, $fd, $offset);

        return is_int($address) && $address !== -1
            ? $address
            : throw MemoryException::couldNotOpen($device, 'it cannot be mapped, '.$this->reason(posi_errno()));
    }

    private function reason(int $errno): string
    {
        return function_exists('posix_strerror') ? posix_strerror($errno) : "errno {$errno}";
    }
}
