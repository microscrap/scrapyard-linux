<?php

namespace Microscrap\ScrapyardLinux\Memory;

use Chardev;
use GeneralPurposeIO\Contracts\Memory\LendsMemory;
use GeneralPurposeIO\Contracts\Memory\MemoryException;
use GeneralPurposeIO\Contracts\Memory\MemoryRegion;
use GeneralPurposeIO\Memory\MemoryDriver;

/** `/dev/fbN`, by number. The memory is on screen: what is written there shows without present(). */
final class FbdevMemoryDriver extends MemoryDriver
{
    use MapsMemory;

    protected function open(string|int $device, ?int $size): LendsMemory
    {
        if (! is_null($size)) {
            throw MemoryException::takesNoSize($device);
        }

        $fd = $this->openNode($device, "/dev/fb{$device}");

        try {
            $visible = new Chardev\fb_var_screeninfo;
            $fixed = new Chardev\fb_fix_screeninfo;

            if (Chardev\FBIOGET_VSCREENINFO($fd, $visible) < 0 || Chardev\FBIOGET_FSCREENINFO($fd, $fixed) < 0) {
                throw MemoryException::couldNotOpen($device, $this->reason(Chardev\errno()));
            }

            $fourcc = $this->fourcc($device, $visible);
            $mapping = new MemoryRegion($this->map($device, $fd, $fixed->smem_len), $fixed->smem_len);
        } finally {
            posix_close($fd);
        }

        return new MappedScanout(
            $device,
            $mapping,
            static fn () => null,
            $visible->xres,
            $visible->yres,
            $fixed->line_length,
            $fourcc,
            $visible->yoffset * $fixed->line_length + $visible->xoffset * intdiv($visible->bits_per_pixel, 8),
        );
    }

    /** The kernel gives bits and where each color sits in them; DRM has a code for these layouts. */
    private function fourcc(string|int $device, Chardev\fb_var_screeninfo $visible): int
    {
        $layout = sprintf('%d: %d@%d %d@%d %d@%d', $visible->bits_per_pixel, $visible->red->length, $visible->red->offset,
            $visible->green->length, $visible->green->offset, $visible->blue->length, $visible->blue->offset);

        return match ($layout) {
            '32: 8@16 8@8 8@0' => DRM_FORMAT_XRGB8888,
            '32: 8@0 8@8 8@16' => DRM_FORMAT_XBGR8888,
            '24: 8@16 8@8 8@0' => DRM_FORMAT_RGB888,
            '16: 5@11 6@5 5@0' => DRM_FORMAT_RGB565,
            '16: 5@0 6@5 5@11' => DRM_FORMAT_BGR565,
            default => throw MemoryException::couldNotOpen($device, "its pixels are laid out as {$layout}, which has no DRM format here"),
        };
    }
}
