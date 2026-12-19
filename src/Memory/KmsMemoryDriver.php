<?php

namespace Microscrap\ScrapyardLinux\Memory;

use drmModeClip;
use drmModeConnector;
use GeneralPurposeIO\Contracts\Memory\LendsMemory;
use GeneralPurposeIO\Contracts\Memory\MemoryException;
use GeneralPurposeIO\Contracts\Memory\MemoryRegion;
use GeneralPurposeIO\Memory\MemoryDriver;

/**
 * A display through the kernel's mode setting, by its connector's name, such as `DSI-2`: an XRGB8888 buffer in the
 * display's preferred mode. It needs the card to itself, so it is refused while a desktop session holds it. Displays
 * on one card share one descriptor, which carries the right to set modes.
 */
final class KmsMemoryDriver extends MemoryDriver
{
    use MapsMemory;

    /** @var array<string, KmsCard> "/dev/dri/cardN" => the card, while a display on it is connected */
    private array $cards = [];

    protected function open(string|int $device, ?int $size): LendsMemory
    {
        if (! is_null($size)) {
            throw MemoryException::takesNoSize($device);
        }

        [$card, $connector] = $this->find((string) $device);

        try {
            return $this->show((string) $device, $card, $connector);
        } finally {
            drmModeFreeConnector($connector);
            $this->closeIdle();
        }
    }

    /** @return array{0: KmsCard, 1: drmModeConnector} the card that has it, kept in $cards, and its connector */
    private function find(string $name): array
    {
        $seen = false;

        try {
            foreach (glob('/dev/dri/card*') as $path) {
                $card = $this->cards[$path] ??= new KmsCard($this->openNode($name, $path));
                $connector = $card->connector($name);

                if (! is_null($connector) && $connector->count_modes > 0) {
                    return [$card, $connector];
                }

                if (! is_null($connector)) {
                    $seen = true;
                    drmModeFreeConnector($connector);
                }
            }
        } catch (MemoryException $e) {
            // A card this user may not open ends the search: the cards it opened before that one are closed again
            $this->closeIdle();

            throw $e;
        }

        $this->closeIdle();

        throw MemoryException::couldNotOpen($name, $seen ? 'no display is plugged into it' : 'no card has a connector of that name');
    }

    private function show(string $name, KmsCard $card, drmModeConnector $connector): MappedScanout
    {
        $fd = $card->fd;

        if (drmIsMaster($fd) !== 1) {
            throw MemoryException::couldNotOpen($name, 'another program, such as a desktop session, holds the display');
        }

        $crtc = $card->freeCrtc($connector) ?? throw MemoryException::couldNotOpen($name, 'nothing is free to drive it');
        $preferred = array_filter($connector->modes, fn ($mode): bool => ($mode->type & DRM_MODE_TYPE_PREFERRED) !== 0);
        $mode = $preferred === [] ? $connector->modes[0] : $preferred[array_key_first($preferred)];
        [$width, $height] = [$mode->hdisplay, $mode->vdisplay];

        $this->check($name, drmModeCreateDumbBuffer($fd, $width, $height, 32, 0, $buffer, $pitch, $length));
        $framebuffer = null;
        $address = null;

        try {
            $this->check($name, drmModeAddFB2($fd, $width, $height, DRM_FORMAT_XRGB8888, [$buffer, 0, 0, 0], [$pitch, 0, 0, 0], [0, 0, 0, 0], $framebuffer, 0));
            $this->check($name, drmModeMapDumbBuffer($fd, $buffer, $offset));
            $address = $this->map($name, $fd, $length, $offset);
            $this->check($name, drmModeSetCrtc($fd, $crtc, $framebuffer, 0, 0, [$connector->connector_id], 1, $mode));
        } catch (MemoryException $refusal) {
            if (! is_null($address)) {
                munmap($address, $length);
            }

            if (! is_null($framebuffer)) {
                drmModeRmFB($fd, $framebuffer);
            }

            drmModeDestroyDumbBuffer($fd, $buffer);

            throw $refusal;
        }

        $card->take($crtc);

        return new MappedScanout(
            $name,
            new MemoryRegion($address, $length),
            function () use ($card, $crtc, $framebuffer, $buffer): void {
                drmModeRmFB($card->fd, $framebuffer);
                drmModeDestroyDumbBuffer($card->fd, $buffer);
                $card->giveBack($crtc);
                $this->closeIdle();
            },
            $width,
            $height,
            $pitch,
            DRM_FORMAT_XRGB8888,
            sending: fn (array $rectangles) => $this->send($name, $fd, $framebuffer, $rectangles),
        );
    }

    /**
     * A display behind a bus, such as an SPI panel, is sent what changed. One that reads the memory by itself has no
     * such call, and answers ENOSYS.
     *
     * @param  list<array{0: int, 1: int, 2: int, 3: int}>  $rectangles
     */
    private function send(string $name, int $fd, int $framebuffer, array $rectangles): void
    {
        $clips = array_map(static function (array $rectangle): drmModeClip {
            $clip = new drmModeClip;
            [$clip->x1, $clip->y1] = $rectangle;
            [$clip->x2, $clip->y2] = [$rectangle[0] + $rectangle[2], $rectangle[1] + $rectangle[3]];

            return $clip;
        }, $rectangles);

        if (drmModeDirtyFB($fd, $framebuffer, $clips === [] ? null : $clips, count($clips)) < 0 && drm_errno() !== KernelAnswer::NO_SUCH_CALL->value) {
            throw MemoryException::couldNotPresent($name, $this->reason(drm_errno()));
        }
    }

    private function check(string $name, int $answer): void
    {
        if ($answer < 0) {
            throw MemoryException::couldNotOpen($name, $this->reason(drm_errno()));
        }
    }

    /** Closing the last descriptor gives the card, and the text console on it, back. */
    private function closeIdle(): void
    {
        foreach ($this->cards as $path => $card) {
            if ($card->idle()) {
                posix_close($card->fd);
                unset($this->cards[$path]);
            }
        }
    }
}
