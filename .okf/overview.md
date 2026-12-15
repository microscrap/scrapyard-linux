---
type: Concept
title: Overview
description: What scrapyard-linux 0.11 ships, where it sits, how it registers, how devices are named, and which waits block or ride the loop.
tags: [overview, provider, stack, drivers]
status: draft
generated: { by: claude-opus-5-5/claude-code, at: "2026-09-25T23:00:00Z" }
sources:
  - id: composer
    resource: composer.json
    title: composer.json
  - id: provider
    resource: src/Providers/ScrapyardLinuxServiceProvider.php
    title: ScrapyardLinuxServiceProvider
---

# Stack position

```
ext-chardev (spidev, i2c-dev)  ext-gpiod (libgpiod)  ext-posi (fds, termios, ppoll, mmap)  ext-drm (libdrm)
  → microscrap/scrapyard-linux           this package: the `native` driver per protocol
    → scrapyard-io/framework (gpio/*)    managers, transports, transactions, loop and via()
```

Requires `gpio/{contracts,digital,i2c,memory,spi,uart,pwm,nuts-and-bolts}` ^0.11.5 — the splits, not the framework. No `microscrap/*` binding. Conflicts with `microscrap/gpio`: its helpers are named as libgpiod's calls and guarded by `function_exists()`, so beside ext-gpiod they vanish and its own code passes enums where the native calls take ints (TypeError). That also happens to an application on an older release of this package in a PHP that loads ext-gpiod.

# Provider

`ScrapyardLinuxServiceProvider::boot()` calls `extend('native', …)` on each manager: `PosixI2CConnectionDriver`, `PosixSPIConnectionDriver`, `PosixUARTConnectionDriver`, `PosixDigitalIOConnectionDriver`, `PosixPWMConnectionDriver`. On `MemoryManager` it registers `kms`, `fbdev`, `shared` and `heap` ([memory.md](/memory.md)). Discovered through `extra.venusian.providers`. Nothing in `register()`. The managers hand each driver its loop and work-target resolvers; the adapter never looks them up itself.

# Device naming

| Protocol | `connectTo()` | `device()` / pin | Kernel node |
|---|---|---|---|
| I2C | bus number (int or numeric string) | slave address | `/dev/i2c-N` |
| SPI | bus number | chip select | `/dev/spidevN.CS` |
| UART | device path | the same path | the tty given |
| DigitalIO | gpiochip number | line offset | `/dev/gpiochipN` |
| PWM | pwmchip number | channel | `/sys/class/pwm/pwmchipN/pwmC` |

`connectTo()` checks the node exists and throws the protocol's exception when not.

# Blocking vs loop

- **Loop-woken (fd in the select set):** Digital input edges (line-request fd), UART intake (tty fd). Both via `posix_fdopen`: the tty stream owns its fd, the edge stream owns a close-on-exec duplicate.
- **Always blocking, fast:** I2C and SPI transfers. i2c-dev and spidev have no poll support worth selecting on (always ready), so they stay synchronous; `via()` moves them to a worker pool instead.
- **UART writes on the loop:** paced by POLLOUT checks on loop turns (see [uart.md](/uart.md)).
- **PWM export wait:** a loop timer when a loop is bound, `usleep` otherwise (see [pwm.md](/pwm.md)).

# Close-on-exec everywhere

Every fd this package opens is O_CLOEXEC (i2c-dev, spidev, the tty, the SPI lock file with `fopen(…, 'ce')`, gpiod line requests by the kernel). A pool worker never inherits a bus; it opens its own.
