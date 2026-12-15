---
type: Concept
title: Memory
description: The four memory drivers - kms, fbdev, shared and heap - what each lends, what it owns and gives back, and why a display can be refused.
tags: [memory, drm, kms, fbdev, dma-heap, shared-memory]
status: draft
generated: { by: claude-opus-5-5/claude-code, at: "2026-12-15T07:30:00Z" }
sources:
  - id: kms
    resource: src/Memory/KmsMemoryDriver.php
    title: KmsMemoryDriver
  - id: fbdev
    resource: src/Memory/FbdevMemoryDriver.php
    title: FbdevMemoryDriver
  - id: shared
    resource: src/Memory/SharedMemoryDriver.php
    title: SharedMemoryDriver
  - id: heap
    resource: src/Memory/HeapMemoryDriver.php
    title: HeapMemoryDriver
---

# Drivers

| Driver | Device | Lends | `size()` |
|---|---|---|---|
| `kms` | connector name, `DSI-2` | a dumb buffer on the connector's CRTC, `XRGB8888`, preferred mode | refused |
| `fbdev` | framebuffer number | `/dev/fbN` mapped, from the visible offset | refused |
| `shared` | a name | `shm_open` memory | maker must give it; a joiner may leave it out |
| `heap` | heap name, `system` | a dma-heap allocation; the region carries its descriptor | required |

`MappedMemory` holds a mapping and what it was made from; `MappedScanout` adds a display's shape and `present()`. `release()` unmaps first, then gives the source back. The whole mapping is what `munmap()` takes; a framebuffer's region starts at its visible offset.

# kms

- One `KmsCard` per open card. Displays on one card share its descriptor, because the right to set modes belongs to the descriptor. The last one released closes it, and the text console takes the display back.
- `drmIsMaster() !== 1` → refused, "another program": a compositor holds the card for the whole desktop session.
- `present()` is `drmModeDirtyFB` with the rectangles. `ENOSYS` means the display reads memory by itself: not an error.
- A connector is found by name over every card: card numbers change between boots.

# fbdev

The device reports bits and channel offsets; `fourcc()` is worked out from them, and a layout DRM has no code for is refused. Under a desktop the mapping works and the compositor draws over it.

# shared

The maker uses `O_EXCL`, so two processes never both size it. A joiner with another size is refused. The maker unlinks the name at release, and anyone still mapped keeps the memory.

# heap

`access()` brackets CPU use with `DMA_BUF_IOCTL_SYNC`. Needed only while another device uses the same memory.

# Measured

`pi0`, Seengreat hat (ST7789, 240×240) as `SPI-1` at 32 MHz, PHP 8.4.22: open 42 ms, whole frame 34.7 ms, 64×64 2.6 ms.
