<?php

use GeneralPurposeIO\Contracts\Memory\MemoryException;
use GeneralPurposeIO\Contracts\Memory\MemoryRegion;
use Microscrap\ScrapyardLinux\Memory\HeapMemoryDriver;
use Microscrap\ScrapyardLinux\Memory\SharedMemoryDriver;

it('joins shared memory by name, and takes the name away with the one that made it', function (): void {
    $name = 'scrapyard-'.bin2hex(random_bytes(4));
    $made = (new SharedMemoryDriver)->connectTo($name)->size(8192)->register();
    $joined = (new SharedMemoryDriver)->connectTo($name)->register();

    posi_mem_write($made->region($name)->address, 'a frame', 4096);

    expect($joined->region($name)->length)->toBe(8192)
        ->and(posi_mem_read($joined->region($name)->address, 7, 4096))->toBe('a frame')
        ->and(fn () => (new SharedMemoryDriver)->connectTo($name)->size(4096)->register())->toThrow(MemoryException::class, 'it exists with 8192 bytes');

    $joined->disconnect($name);
    expect(file_exists("/dev/shm/{$name}"))->toBeTrue();

    $made->disconnect($name);
    expect(file_exists("/dev/shm/{$name}"))->toBeFalse()
        ->and(fn () => (new SharedMemoryDriver)->connectTo($name)->register())->toThrow(MemoryException::class, 'needs a size');
});

it('lends heap memory with the descriptor another device imports it by', function (): void {
    if (! is_writable('/dev/dma_heap/system')) {
        $this->markTestSkipped('needs a writable /dev/dma_heap/system');
    }

    $heap = (new HeapMemoryDriver)->connectTo('system')->size(240 * 240 * 4)->register();
    $read = $heap->access('system', function (MemoryRegion $region): string {
        posi_mem_write($region->address, 'a frame');

        return posi_mem_read($region->address, 7);
    });

    expect($read)->toBe('a frame')
        ->and($heap->region('system')->length)->toBe(240 * 240 * 4)
        ->and(readlink('/proc/self/fd/'.$heap->region('system')->descriptor))->toContain('dmabuf');

    $descriptor = $heap->region('system')->descriptor;
    $heap->disconnect('system');
    expect(file_exists("/proc/self/fd/{$descriptor}"))->toBeFalse();
});
