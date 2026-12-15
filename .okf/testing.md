---
type: Concept
title: Testing
description: How the suite stands in for hardware — pty and FIFO devices, fake sysfs trees, recorded spidev messages, lock holders in child processes — plus the Pi SPI bench that skips itself and the CI job.
tags: [testing, pest, pty, ci]
status: draft
generated: { by: claude-opus-5-5/claude-code, at: "2026-09-25T23:00:00Z" }
sources:
  - id: pest
    resource: tests/Pest.php
    title: tests/Pest.php
  - id: ci
    resource: .github/workflows/tests.yml
    title: tests.yml
---

# Rule

The suite never needs a chip. Devices are simulated by kernel objects any Linux box has, or by recorded calls. Chips are for scratch smoke runs outside the suite.

# Stand-ins

| Area | Stand-in | Where |
|---|---|---|
| UART | pty pair: `/dev/ptmx` opened O_RDWR\|O_NOCTTY\|O_CLOEXEC, TIOCSPTLCK (0x40045431) unlock, TIOCGPTN (0x80045430) → `/dev/pts/N`; master fd plays the device | `ptyPair()` in `tests/Pest.php`; `UART/PtyPortTest`, `UART/PtyLoopTest` |
| UART hang-up | a FIFO whose writer closes | `PtyPortTest` |
| PWM | temp dir `scrapyard-pwm-*` with `pwmchipN/{export,unexport,npwm}` and channel attributes in kernel format | `pwmTree()`, `pwmChannelAppears()`; `PWM/SysfsChannelTest`, `PWM/SysfsOffloadTest` |
| SPI messages | `RecordedSPITransport` overrides `message()`, the last ioctl, with a log; `LoggedLine` writes pin changes into the same log | `SPI/SpidevCallsTest` |
| Digital | `GpioSim`: a simulated chip through configfs; needs root and the gpio-sim module, skips without | `Digital/GpiodPinTest` |
| I2C refusals | `/dev/null` as the bus | `nullI2CTransport()`; `I2C/MemoryWriteTest`, `I2C/TransactionRefusalsTest` |
| SPI lock | a child process holding the flock | `SPI/SpidevBusLockTest` |
| Provider | container + managers, drivers resolved by name | `I2C/ProviderTest` |

A pty forces 8N1, so the data-bits/parity test checks `applyLine()`'s mapping directly. pty and ioctl numbers are Linux-only: the suite needs Linux and the four extensions.

# Real buses

- `SPI/LoopbackTest`: `SCRAPYARD_SPI=0.1`. The controller feeds its output back in (`SPI_LOOP`), so 150,000 random bytes go out of memory and back into memory. Bytes still leave on MOSI: nothing may be wired to that chip select.
- `I2C/RealBusTest`: `SCRAPYARD_I2C=1`, an SSD1306 at 0x3C and nothing at 0x3D.
- `Memory/DisplayTest`: `SCRAPYARD_KMS=SPI-1` draws on that connector; `SCRAPYARD_KMS_HELD=DSI-2` expects the refusal a desktop session causes; `SCRAPYARD_FB=1` reads a framebuffer. `Memory/SharedAndHeapTest` needs nothing.
- Two PWM tests skip under root, which no file mode holds back.

# Running

```bash
composer install
vendor/bin/pest
```

# CI

`.github/workflows/tests.yml`: ubuntu, PHP 8.4, `sudo pie install` of posi, chardev, gpiod and drm ^0.11 (drm links the system libdrm, so `libdrm-dev` is installed first; sudo because the system extension dir is root's), `composer update --prefer-stable`, `vendor/bin/pest`. Resolves `gpio/*` 0.11.5 from Packagist. Green only once the extensions and the framework's 0.11.5 are published.
