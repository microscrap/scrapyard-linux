# Directory update log

## 2026-12-19

* **Version**: 0.12.0 with the Venusian 0.12 ecosystem: `version` 0.12.0, `dev-main` → `0.12.x-dev`, `ext-chardev`, `ext-drm`, `ext-gpiod` and `ext-posi` `^0.12.0`, `gpio/*` and `venusian-voyager/*` `^0.12.0`, Pest v5. CI installs the extensions at ^0.12 and runs PHP 8.4, 8.5 and 8.6. No API change.

## 2026-12-15

* **Update**: [digital](/digital.md) — `PosixDigitalInputTransport::debounce()` reconfigures its line request with the kernel's debounce period, keeping bias, polarity and both edges. `GpiodPinTest` bounces a simulated contact five times and reads one edge. 63 passed on x86 with gpio-sim.

## 2026-12-15

* **Addition**: [memory](/memory.md) — `kms`, `fbdev`, `shared` and `heap` on the framework's memory manager; `ext-drm` and `gpio/memory` are required. README has the console-boot setup. Pinned by `tests/Memory/`. Pi 5, PHP 8.4 ZTS: 69 passed, 6 skipped; NTS: 69 ran, two with a notice from PHPUnit's mbstring polyfill, 6 skipped. `pi0`, 8.4.22, drawing on `SPI-1`: 62 passed, 13 skipped.
* **Revision**: 0.11.5 — rebuilt on `ext-chardev`, `ext-gpiod` and `ext-posi`; no `microscrap/*` binding is left, and `microscrap/gpio` conflicts. [overview](/overview.md), [digital](/digital.md), [i2c](/i2c.md), [spi](/spi.md), [uart](/uart.md), [testing](/testing.md), README and AGENTS follow. `PosixSPITransport` and `PosixI2CTransport` implement the framework's `Transacts`. Driver name, class names and every existing call are as they were; `handle()` answers `Spidev` and `SerialPort` in place of the bindings' objects. `probe()` asks as `i2cdetect` does.
* **Tested**: Pi 5, PHP 8.4 ZTS and NTS, with SPI loopback and the SSD1306: 64 passed, 5 skipped. x86 with gpio-sim, 8.4 ZTS under sudo: 59 passed, 10 skipped. By hand on the Pi: chip select seen on CE1, and an I2C transaction through a worker process and a worker thread.

## 2026-12-02

* **Correction**: README — the SPI `writeFrom()` line no longer names a caller or a gone extension; it says what the call does.

* **Update**: [i2c](/i2c.md), README — `PosixI2CTransport` implements `WritesFromMemory` and `WritesLeadFromMemory`: `writeLeadFrom()` checks lead plus spans against the 8192-byte limit, waits its turn, selects its address (`I2C_SLAVE`), then sends one `I2C_RDWR` write message through microscrap/i2c's `i2c_write_from()`; `writeFrom()` is it with no lead. `via()` handles reach them through the framework's `MemoryWrite` job. Pinned by `tests/I2C/MemoryWriteTest.php`; 63 passed on the Pi (8.4 ZTS), against the local framework and microscrap/i2c.

## 2026-12-01

* **Update**: [spi](/spi.md) — `PosixSPITransport` imports `WritesFromMemory` from `GeneralPurposeIO\Contracts\NutsAndBolts`, where `gpio/contracts` moved it from `Contracts\SPI`; `SpidevMemoryMessagesTest` follows. No behavior change. 60 passed on the Pi (8.4 ZTS, ext-posi 0.11.1), against the local framework.

## 2026-10-28

* **Version**: 0.11.0 with the Venusian 0.11 ecosystem: `version` 0.11.0, `dev-main` → `0.11.x-dev`, `ext-posi` `^0.11.0`, PHP `~8.4.27||^8.5.12`, docs URLs `0.11.x`, `scrapyard-io/framework` `^0.11.0`. `gpio/*`, the microscrap siblings and `venusian-voyager/*` at `^0.11.0`. README, AGENTS and the bundle relabelled; CI installs `posi` `^0.11` where it has a workflow. No API change. 60 passed on the Pi (8.4 ZTS).

## 2026-10-04
* **Update**: [spi](/spi.md) — `PosixSPITransport` implements `WritesFromMemory`: `writeFrom()` sends memory spans as transfers pointing at them. Both message planners count each transfer rounded up to 128 bytes, as spidev does, so a message of many short transfers is no longer refused with EMSGSIZE. Pinned by `tests/SPI/SpidevMemoryMessagesTest.php`, `SpidevMessagesTest.php`; suite 60/60 on the Pi.
* **Revision**: 0.10.0 — [overview](/overview.md) requires `gpio/*` and `ext-posi` ^0.10; `microscrap/posix` is gone (ext-posi 0.10 absorbed it), so the adapters use the extension's constants (`O_*`, `F_GETFL`/`F_SETFL`, `POLLIN`/`POLLOUT`). [i2c](/i2c.md), [spi](/spi.md): offloaded gigs run on a 0.10 worker pool. [testing](/testing.md): CI installs posi ^0.10 and resolves the 0.10 splits.

## 2026-09-25
* **Creation**: bundle for 0.9 — [overview](/overview.md), [digital](/digital.md), [i2c](/i2c.md), [spi](/spi.md), [uart](/uart.md), [pwm](/pwm.md), [testing](/testing.md).
