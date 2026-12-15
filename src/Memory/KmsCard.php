<?php

namespace Microscrap\ScrapyardLinux\Memory;

use drmModeConnector;

/** One open card, and which of its CRTCs, the parts that drive a display, are in use here. */
final class KmsCard
{
    /** @var array<int, true> */
    private array $taken = [];

    public function __construct(
        public readonly int $fd,
    ) {}

    /** The connector of this name, such as `HDMI-A-1`, to be freed by the caller; null when the card has none. */
    public function connector(string $name): ?drmModeConnector
    {
        $resources = drmModeGetResources($this->fd);

        if (is_null($resources)) {
            return null;        // a card that renders and has no displays
        }

        try {
            foreach ($resources->connectors as $id) {
                $connector = drmModeGetConnector($this->fd, $id);

                if (is_null($connector)) {
                    continue;
                }

                if (drmModeGetConnectorTypeName($connector->connector_type)."-{$connector->connector_type_id}" === $name) {
                    return $connector;
                }

                drmModeFreeConnector($connector);
            }
        } finally {
            drmModeFreeResources($resources);
        }

        return null;
    }

    public function freeCrtc(drmModeConnector $connector): ?int
    {
        $possible = drmModeConnectorGetPossibleCrtcs($this->fd, $connector);
        $resources = drmModeGetResources($this->fd);

        try {
            return array_find($resources->crtcs, fn (int $id, int $position): bool => ($possible >> $position & 1) === 1 && ! isset($this->taken[$id]));
        } finally {
            drmModeFreeResources($resources);
        }
    }

    public function take(int $crtc): void
    {
        $this->taken[$crtc] = true;
    }

    public function giveBack(int $crtc): void
    {
        unset($this->taken[$crtc]);
    }

    public function idle(): bool
    {
        return $this->taken === [];
    }
}
