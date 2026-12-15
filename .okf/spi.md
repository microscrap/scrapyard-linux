---
type: Concept
title: SPI
description: One spidev fd per chip select, every call a run of steps (bufsiz messages, pin changes, pauses) under one chip select, a flock bus lock shared by every process, per-transfer clock and word size, software bit reversal when LSB-first is refused.
tags: [spi, spidev, bus-lock, chip-select, offload]
status: draft
generated: { by: claude-opus-5-5/claude-code, at: "2026-12-01T22:14:15Z" }
sources:
  - id: messages
    resource: src/SPI/SpidevMessages.php
    title: SpidevMessages
  - id: part
    resource: src/SPI/SpidevPart.php
    title: SpidevPart
  - id: driver
    resource: src/SPI/PosixSPIConnectionDriver.php
    title: PosixSPIConnectionDriver
  - id: factory
    resource: src/SPI/PosixSPIConnectionFactory.php
    title: PosixSPIConnectionFactory
  - id: transport
    resource: src/SPI/PosixSPITransport.php
    title: PosixSPITransport
  - id: lock
    resource: src/SPI/SpidevBusLock.php
    title: SpidevBusLock
---

# Connection

`connectTo(N)` requires some `/dev/spidevN.*`. The factory itself is the registered handle — the bus holds no fd. Settings: mode, speed, endianness (framework) plus `bitsPerByte()` (spidev only, default 8); `settings()` / `configure()` carry all four as `SPIBusSettings`.

`device(N, cs)` → factory `chipSelect(cs)->open()`: `posix_open` close-on-exec, then `SPI_IOC_WR_MODE32`, `_MAX_SPEED_HZ`, `_BITS_PER_WORD`, under the bus lock (an open rewrites the kernel device and can drop chip select). Each slave owns its fd; `close()` → `posix_close`. Handle = `Spidev` (fd, path, mode, speed, bits_per_word). Missing node → `SPIException::couldNotOpenSPIDevice`.

# LSB first

MSB → nothing to do. LSB → `SPI_IOC_WR_LSB_FIRST`. Refused (Pi 5 controller) with 8-bit words → transport bit-reverses every byte in PHP (`BitOrder`, a `strtr` table built once). Refused with any other word size → `SPIException::lsbFirstUnsupported`.

# Steps

One path for every call: `SpidevPart`s (bytes or address out, address or PHP in) → `SpidevMessages::of($parts, $bufsiz)` → `run()` → `message()`, the one `SPI_IOC_MESSAGE`.

- Limits (`SpidevLimit`): bufsiz from `/sys/module/spidev/parameters/bufsiz`, 4096 when unreadable; each transfer counted rounded up to 128, ARCH_DMA_MINALIGN on arm64 (measured on the Pi 5: 1 + 65409 bytes refused with EMSGSIZE, 1 + 65408 taken); 511 transfers a message. A part is cut on a 128-byte boundary where a message fills.
- Chip select: `cs_change` on a message's last transfer keeps it asserted; every message holds it but the last step's. When the last step is a pin change, a pause or a refusal, a zero-length message lets it go. Inside `select()` every message holds it.
- Seen on CE1 itself (2026-12-15, Pi 5): low from the first message across a pin change, a pause and 70,000 bytes; high at `release()` and at the end.
- Every transfer carries this slave's clock (`speed($hz)`) and the bus word size: spidev stores both per device node for every fd in every process.
- Memory goes to `tx_buf` / `rx_buf` as the address. A slave reversing bits in software refuses it before anything is sent.

`transact()`: a `release()` starts a new selection. With a `line()` it runs inside `select()`, because a line's write may hand the stack to another fiber. Refusal: the first segment of the refused message; a read cut over several messages that came in only in part is left out of `reads`.

# Bus lock

`SpidevBusLock::for($bus)`: `flock(LOCK_EX)` on `/run/lock/scrapyard-spi<bus>.lock` (temp dir when `/run/lock` is not writable). Opened close-on-exec; another user's file opens read-only and still locks.

- `around($slave, $io)`: every call and a whole `select()`. Re-entrant for the holding slave (depth count). Another slave of the same process meeting it held → `SPIException::busHeld` — can only happen on the holder's own stack or an in-process second driver, since the framework makes other fibers wait out a `select()`.
- `during($io)`: opens, no slave.
- Another process holding it → this call waits in `flock`.

# via()

`SPIBusGig` on a worker pool; a pool worker opens its own spidev fd, the bus lock keeps its selections from interleaving with the parent's.
