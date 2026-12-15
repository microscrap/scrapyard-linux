# AGENTS.md — microscrap/scrapyard-linux

**Always read `.okf/index.md` first** before changing this package. Open only the concepts needed for the task; prefer `status: stable` when present. When you learn a durable package fact, update `.okf/` and append `.okf/log.md`.

## Role

The Linux adapter for `scrapyard-io/framework` 0.11: the `native` driver on the I2C, SPI, UART, DigitalIO and PWM managers, and `kms`, `fbdev`, `shared` and `heap` on the memory manager, on `ext-chardev`, `ext-drm`, `ext-gpiod` and `ext-posi` directly; no `microscrap/*` binding. Depends on the `gpio/*` splits, never on the whole framework.

## Rules

* Each protocol calls its extension directly. `posi_mem_*` is for tests only.
* Bytes PHP only moves are named by address and never enter PHP.
* Every `gpiod_*_new()`, `_open()` and request is freed by the class that made it.
* Every fd opens close-on-exec. A pool worker opens its own bus; it never inherits one.
* Waits take the caller's timeout. Blocking waits sleep in the kernel (`ppoll`, gpiod wait); loop waits go through the framework's hooks, an fd in the select set or a loop timer.
* Test suites stay hardware-free: ptys, FIFOs, temp sysfs trees, recorded messages. A test that needs a bench skips itself until an environment variable names one.
* Prefer `is_null($var)` over `$var === null`.

## Quick OKF map

| Need | Concept |
|------|---------|
| Identity, provider, device naming | `.okf/overview.md` |
| gpiod pins and edges | `.okf/digital.md` |
| i2c-dev | `.okf/i2c.md` |
| spidev, bus lock | `.okf/spi.md` |
| termios ports | `.okf/uart.md` |
| sysfs PWM | `.okf/pwm.md` |
| Displays, shared and heap memory | `.okf/memory.md` |
| Test stand-ins, CI | `.okf/testing.md` |
