---
type: Concept
title: Digital IO
description: gpiochip connections on ext-gpiod, one line request per pin, who frees which libgpiod object, edges drained from the request, loop wake on a duplicate of its fd.
tags: [digital, gpiod, edges, loop]
status: draft
generated: { by: claude-opus-5-5/claude-code, at: "2026-09-25T23:00:00Z" }
sources:
  - id: chip
    resource: src/Digital/GpiodChip.php
    title: GpiodChip
  - id: driver
    resource: src/Digital/PosixDigitalIOConnectionDriver.php
    title: PosixDigitalIOConnectionDriver
  - id: factory
    resource: src/Digital/PosixDigitalIOConnectionFactory.php
    title: PosixDigitalIOConnectionFactory
  - id: input
    resource: src/Digital/PosixDigitalInputTransport.php
    title: PosixDigitalInputTransport
  - id: output
    resource: src/Digital/PosixDigitalOutputTransport.php
    title: PosixDigitalOutputTransport
---

# Connection

`connectTo(N)` → `PosixDigitalIOConnectionFactory`. Handle = `GpiodChip`: `gpiod_chip_open("/dev/gpiochipN")` plus a request config with consumer name (default `scrapyard-io-digital-io`, set with `consumer()`) and kernel event buffer = `DigitalInputTransport::QUEUE_DEPTH` (64). Kernel default is 16 per one-line request; matching the transport queue means neither side drops first. `disconnect()` → `GpiodChip::close()`: frees the config, closes the chip; pins are closed first by the base driver.

`GpiodChip::request(pin, settings)` makes the line config, requests, and frees both config and settings whatever happens. libgpiod objects are never freed by PHP dropping them.

# Pins

One line request per pin, cached per `device:pin`. Asking for the same pin in the other direction throws (`not an output` / `not an input`).

- **Output:** direction OUTPUT. `write()` sets then reads back — returns the level the line reports.
- **Input:** direction INPUT, bias from `LineBias` (its values are libgpiod's), `active_low`, edge detection BOTH always. Rising/falling filtering happens in the framework's queue, not the kernel.

Read failures throw `DigitalIOException::lineReadFailed(chip path, pin)`.

# Edges

- `drainEdges()`: loop `gpiod_line_request_wait_edge_events(…, 0)` + `read_edge_events` into a 64-slot buffer until the kernel queue is empty. The fd is level-triggered; leaving events behind would re-wake select forever.
- Event → `DigitalEdgeEvent(device, pin, RISING|FALLING, timestamp_ns, line_seqno)`. Timestamps and seqnos are the kernel's.
- `awaitEdges($ms)`: `wait_edge_events` with ns timeout (-1 → forever). Blocking path only.
- `edgeStreams()`: `F_DUPFD_CLOEXEC` of the request fd, wrapped once with `posix_fdopen`. `samplingInterval()` null — the fd wakes the loop, no timer. A duplicate, because `gpiod_line_request_release()` closes libgpiod's own.
- `release()`: `fclose` the duplicate when there is one, free the event buffer, `gpiod_line_request_release`.
- Events got from the buffer belong to it and are never freed.

Mail name and queue semantics live in the framework (`gpio.edge.<device>.<pin>`).
