---
okf_version: "0.2"
---

# microscrap/scrapyard-linux — knowledge bundle

Linux adapter for `scrapyard-io/framework` 0.11. Registers the `native` driver on the I2C, SPI, UART, DigitalIO and PWM managers, and four drivers on the memory manager. Kernel interfaces: `libgpiod` v2 character devices, `i2c-dev`, `spidev`, termios ttys, sysfs PWM — DRM mode setting, fbdev, dma-heap, POSIX shared memory — on `ext-gpiod`, `ext-chardev`, `ext-drm` and `ext-posi` directly, PWM through plain files.

Read this index first, then only the concepts the task needs. Every concept is `status: draft` until a human verifies it.

# Concepts

* [overview.md](/overview.md) - what ships, stack position, provider, device naming, what blocks and what rides the loop
* [digital.md](/digital.md) - gpiochip connections, line requests, edge fd on the loop, close-on-exec
* [i2c.md](/i2c.md) - one shared i2c-dev fd per bus, I2C_RDWR for everything, transactions, the kernel-driver check
* [spi.md](/spi.md) - fd per chip select, every call as steps under one chip select, transactions, cross-process bus lock, LSB-first fallback
* [uart.md](/uart.md) - VMIN=0 termios, ppoll waits, POLLOUT pacing, fdopen intake, hang-up detection, modem lines
* [pwm.md](/pwm.md) - sysfs pwmchip/channel files, export and udev wait, worker arguments
* [memory.md](/memory.md) - kms, fbdev, shared and heap: what each lends, who owns what, release order, who may hold a display
* [testing.md](/testing.md) - pty and FIFO devices, fake sysfs trees, logged spidev messages, simulated pins, the real-bus tests, CI

# Log

* [log.md](/log.md)
