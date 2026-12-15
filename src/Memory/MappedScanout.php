<?php

namespace Microscrap\ScrapyardLinux\Memory;

use Closure;
use GeneralPurposeIO\Contracts\Memory\MemoryException;
use GeneralPurposeIO\Contracts\Memory\MemoryRegion;
use GeneralPurposeIO\Contracts\Memory\Scanout;

/** A mapping a display shows. */
final class MappedScanout extends MappedMemory implements Scanout
{
    /**
     * @param  Closure(): void  $closing
     * @param  int  $start  where in the mapping the first visible pixel is
     * @param  (Closure(list<array{0: int, 1: int, 2: int, 3: int}>): void)|null  $sending  tells the display what changed; null for one that reads the memory by itself
     */
    public function __construct(
        string|int $device,
        MemoryRegion $mapping,
        Closure $closing,
        private readonly int $width,
        private readonly int $height,
        private readonly int $pitch,
        private readonly int $fourcc,
        private readonly int $start = 0,
        private readonly ?Closure $sending = null,
    ) {
        parent::__construct($device, $mapping, $closing);
    }

    /** The visible rows. */
    public function region(): MemoryRegion
    {
        return new MemoryRegion(parent::region()->address + $this->start, $this->pitch * $this->height);
    }

    public function width(): int
    {
        return $this->width;
    }

    public function height(): int
    {
        return $this->height;
    }

    public function pitch(): int
    {
        return $this->pitch;
    }

    public function fourcc(): int
    {
        return $this->fourcc;
    }

    public function present(array $rectangles = []): void
    {
        $this->region();

        foreach ($rectangles as [$x, $y, $width, $height]) {
            if ($x < 0 || $y < 0 || $width < 1 || $height < 1 || $x + $width > $this->width || $y + $height > $this->height) {
                throw MemoryException::rectangleOutsideDisplay($x, $y, $width, $height);
            }
        }

        if (! is_null($this->sending)) {
            ($this->sending)($rectangles);
        }
    }
}
