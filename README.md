# microscrap/scrapyard-linux

[![Tests](https://github.com/microscrap/scrapyard-linux/actions/workflows/tests.yml/badge.svg)](https://github.com/microscrap/scrapyard-linux/actions/workflows/tests.yml)
[![Latest Version on Packagist](https://img.shields.io/packagist/v/microscrap/scrapyard-linux.svg)](https://packagist.org/packages/microscrap/scrapyard-linux)
[![License](https://img.shields.io/packagist/l/microscrap/scrapyard-linux.svg)](LICENSE)
[![Requires ext-chardev, ext-drm, ext-gpiod and ext-posi](https://img.shields.io/badge/requires-ext--chardev%20%7C%20ext--drm%20%7C%20ext--gpiod%20%7C%20ext--posi-777bb4?logo=php&logoColor=white)](https://github.com/php-io-extensions)

The Linux adapter for [`scrapyard-io/framework`](https://github.com/scrapyard-io/framework): the `native` driver for I2C, SPI, UART, digital pins and PWM, and memory drivers for displays and shared memory, on a Raspberry Pi or any Linux board that exposes the standard kernel interfaces.

```
ext-chardev, ext-drm, ext-gpiod, ext-posi       1:1 kernel requests, libdrm, libgpiod, POSIX and termios
  → microscrap/scrapyard-linux         the `native` driver per protocol, and the memory drivers   ← this package
    → scrapyard-io/framework           managers, transports, transactions, the event loop and via()
```

| Protocol | Kernel interface | Extension | `connectTo()` | `device()` |
|---|---|---|---|---|
| I2C | `/dev/i2c-N` (i2c-dev) | ext-chardev | bus number | slave address |
| SPI | `/dev/spidevN.CS` (spidev) | ext-chardev | bus number | chip select |
| UART | a tty such as `/dev/ttyAMA0` or `/dev/ttyUSB0` | ext-posi | device path | the same path |
| Digital | `/dev/gpiochipN` (libgpiod 2) | ext-gpiod | chip number | `input()` / `output()` line offset |
| PWM | `/sys/class/pwm/pwmchipN` (sysfs) | none | chip number | channel |

## Requirements

- PHP 8.4, 8.5 or 8.6, thread-safe or not, on Linux
- [`ext-posi`](https://github.com/php-io-extensions/posi), [`ext-chardev`](https://github.com/php-io-extensions/chardev), [`ext-gpiod`](https://github.com/php-io-extensions/gpiod) and [`ext-drm`](https://github.com/php-io-extensions/drm) 0.12, one of these ways:
  - `php computer scrapyard:ext`, from `scrapyard-io/framework`, which asks which of the ways below to take
  - Debian 13, Ubuntu 24.04 or 26.04: `apt install php8.4-posi php8.4-chardev php8.4-gpiod php8.4-drm`, or the `php8.4-zts-*` packages, from the [php-io-extensions apt repository](https://github.com/php-io-extensions/apt)
  - Any PHP, built on the machine: `pie install php-io-extensions/<name>`; ext-drm needs `libdrm-dev` first
- `scrapyard-io/framework` 0.12, or just the `gpio/*` components it is split into
- Access to the device nodes. On Raspberry Pi OS, add your user to `gpio`, `i2c`, `spi`, `dialout` and `video`, and enable the interfaces you use with `raspi-config` or `dtparam`/`dtoverlay` lines in `config.txt`.

## Installation

```bash
composer require microscrap/scrapyard-linux
```

The service provider is discovered automatically and registers `native` on every protocol manager, and `kms`, `fbdev`, `shared` and `heap` on the memory manager. Make it the default in `config/gpio.php`, or name it at each call:

```php
'protocols' => [
    'i2c' => ['default' => 'native'],
    'spi' => ['default' => 'native'],
    'uart' => ['default' => 'native'],
    'digital-in' => ['default' => 'native'],
    'pwm' => ['default' => 'native'],
],
```

`microscrap/gpio`, `i2c`, `spi` and `uart` are not used any more. `microscrap/gpio` cannot be installed beside this package: its helper functions have the names of libgpiod's own calls, which ext-gpiod defines. For the same reason an application on an older release of this package loses its digital pins once ext-gpiod is loaded in its PHP.

## Usage

```php
use GeneralPurposeIO\Contracts\Digital\LineBias;

$fan = app('gpio.i2c')->driver('native')->connectTo(1)->register()->device(1, 0x21);
$temp = $fan->writeRead([0xFC], 1);

$panel = app('gpio.spi')->driver('native')->connectTo(0)->speed(32_000_000)->register()->device(0, 0);
$panel->write($frame);

$gps = app('gpio.uart')->driver('native')->connectTo('/dev/ttyAMA0')->baud(9600)->register()->device('/dev/ttyAMA0');
$sentence = $gps->readUntil("\r\n", timeout_ms: 1000);

$pins = app('gpio.digital')->driver('native')->connectTo(0)->register();
$button = $pins->input(0, 27, LineBias::PULL_UP);
$edge = $button->listen(500, rising_events: false, falling_events: true);

$servo = app('gpio.pwm')->driver('native')->connectTo(0)->register()->device(0, 0);
$servo->setPeriod(20_000_000);
$servo->setDutyCycle(1_500_000);
$servo->setEnable(true);
```

### Transactions

Both buses carry out a framework `Transaction` themselves: what to send, what to read, which pin to move and where to pause, as one call.

```php
use GeneralPurposeIO\Contracts\NutsAndBolts\Transaction;
use GeneralPurposeIO\NutsAndBolts\TransactionRunner;

$dc = $pins->output(0, 25);

TransactionRunner::run($panel, (new Transaction)
    ->line($dc, false)->write("\x2C")
    ->line($dc, true)->writeFrom($address, $length));
```

- **SPI**: chip select stays down from the first message to the last, across pin changes and pauses, and goes up at a `release()` and at the end.
- **I2C**: each group is one `I2C_RDWR`, with a repeated START between its messages. One message is received into one buffer, so `read()` and `readInto()` need a `release()` between them.
- **Memory**: `writeFrom()`, `readInto()` and `exchangeInto()` hand the address to the kernel. PHP never holds the bytes.
- A refusal names the first segment of the message, or of the I2C group, that the kernel refused.

The framework's README covers the transports, the event loop and `via()`. What this adapter adds:

### Digital pins

- Each pin is its own line request. Inputs always request both edges; the framework filters rising or falling.
- The kernel keeps 64 unread edges per pin, the same depth as the framework's queue. Edge timestamps and sequence numbers are the kernel's.
- A watched input puts a duplicate of its line request's fd on the event loop, so edges wake the loop directly. `wakes()` gives the same wake to a driver that reads the pin itself.
- `debounce($microseconds)` has the kernel ignore a level until it has held that long. It reconfigures the line already held, which keeps its bias and polarity.
- `connectTo(N)->consumer('my-app')` sets the consumer name tools like `gpioinfo` show (default `scrapyard-io-digital-io`).

### I2C

- Every slave on a bus shares one fd. Every transfer is an `I2C_RDWR`, whose messages carry the address themselves.
- An address one of the kernel's own drivers holds is refused, except by `writeRead()` and `bulkWrite()`.
- `probe()` asks the way `i2cdetect` does: an empty write, or a one-byte read at the addresses EEPROMs use.
- `bulkWrite()` sends each chunk as its own message, 42 messages per transfer.
- `writeLeadFrom($lead, [[$address, $length], …])` sends a lead and then bytes straight out of memory as one write message (one START), and `writeFrom()` the same with no lead.

### SPI

- Each chip select opens its own `/dev/spidevN.CS` with the connection's mode, speed and word size (`bitsPerByte()`, default 8).
- A call longer than spidev's buffer (`/sys/module/spidev/parameters/bufsiz`, 4096 by default) goes out as several messages with chip select held throughout, so it is still one selection on the wire.
- Every process on the machine takes the bus in turn through `flock()` on `/run/lock/scrapyard-spi<bus>.lock`. A pool worker, another program and this process never interleave on one bus.
- `speed($hz)` on a slave sets its own clock, carried on every transfer.
- LSB-first on a controller that refuses it, such as the Pi 5's, is done by reversing bits in PHP for 8-bit words. Other word sizes throw.
- `writeFrom([[$address, $length], …])` sends the bytes at each address straight out of memory, in order, with no copy into PHP.

### UART

- Ports are configured raw with never-waiting reads (VMIN=0, VTIME=0).
- Blocking reads and writes wait in `ppoll()` with the caller's timeout. On the event loop, the tty fd wakes the loop.
- A USB serial device that is unplugged while open throws on the next read instead of spinning.
- `dtr()` and `rts()` drive the modem lines; a port without them throws.

### PWM

- PWM uses plain sysfs files and needs no extension.
- A channel is exported the first time `device()` asks for it. The driver waits up to 500 ms for udev to make its files writable; set a different limit with `connectTo(N)->readyTimeout($ms)`. With an event loop bound, that wait keeps the loop turning.
- Every setter returns the value read back from sysfs.
- `close()` disables the channel and unexports it.

### Memory

`app('gpio.memory')` lends memory by address: a display's own, or memory shared with another process or device. Four drivers, each with the same calls:

| Driver | `connectTo()` | What it lends |
|---|---|---|
| `kms` | a connector's name, such as `DSI-2` | a display's picture, `XRGB8888`, through the kernel's mode setting |
| `fbdev` | a framebuffer's number, `0` for `/dev/fb0` | the memory that is on screen, in the format the device has |
| `shared` | a name | POSIX shared memory, opened by the same name in both processes |
| `heap` | a DMA heap's name, such as `system` | memory with a file descriptor another device can import it by |

```php
$memory = app('gpio.memory')->driver('kms');
$screen = $memory->connectTo('SPI-1')->register()->scanout('SPI-1');

$screen->region()->address;                // write rows here, pitch() bytes apart
$screen->present([[0, 0, 64, 64]]);        // what changed; no argument means all of it

$memory->disconnect('SPI-1');              // the address is no longer valid

$shared = app('gpio.memory')->driver('shared')->connectTo('frames')->size(1_000_000)->register();
$region = $shared->region('frames');       // a target for readInto(), a source for writeFrom()
```

- `kms` sends `present()`'s rectangles to a display behind a bus, such as an SPI panel. A display that reads its memory by itself shows what is written without it.
- `fbdev` refuses a pixel layout DRM has no code for. `fourcc()` answers the code.
- `shared`: the process that made the memory takes its name away at `disconnect()`. Others keep what they have mapped.
- `heap`: wrap each read or write by address in `access($name, fn ($region) => …)` while another device uses the same memory.

### The `kms` driver: setting up the machine

It needs the display to itself. While a desktop session runs, the compositor owns the screen and `kms` is
refused. Use it on a machine that boots to a text console, such as a daemon inside a case. Under a
desktop, show the picture in a window.

#### Raspberry Pi 5, Raspberry Pi OS

1. Boot to the console. `B1` asks for a login; `B2` logs in by itself.

   ```sh
   sudo raspi-config nonint do_boot_behaviour B1
   sudo reboot
   ```

2. Check that `/boot/firmware/config.txt` has the KMS overlay:

   ```
   dtoverlay=vc4-kms-v3d
   ```

3. Check that your user may open the display. `video` must be in the list:

   ```sh
   id -nG
   ```

4. Find the connector's name:

   ```sh
   for c in /sys/class/drm/card*-*; do echo "$(basename $c) $(cat $c/status)"; done
   ```

   ```
   card0-DSI-2 connected
   card2-HDMI-A-1 connected
   ```

   The name is the part after the card: `DSI-2`, `HDMI-A-1`.

5. Open it:

   ```php
   $memory = app('gpio.memory')->driver('kms');
   $memory->connectTo('DSI-2')->register();

   $screen = $memory->scanout('DSI-2');
   ```

To return to the desktop, run step 1 with `B4`.

#### Jetson Orin, Jetson Linux

1. Boot to the console:

   ```sh
   sudo systemctl set-default multi-user.target
   sudo reboot
   ```

2. Check that NVIDIA's display driver is loaded with mode setting on. Jetson Linux loads it at
   boot:

   ```sh
   lsmod | grep nvidia_drm
   grep modeset /etc/modprobe.d/nvidia-display.conf
   ```

   ```
   options nvidia-drm modeset=1
   ```

   If the second command prints nothing, add that line to the file and reboot.

3. Follow steps 3 to 5 of the Raspberry Pi list. A Jetson's connector is named like `DP-1`.

To return to the desktop, run `sudo systemctl set-default graphical.target` and reboot.

#### Running as a service

A service needs no login session. Give its user the `video` group, and start it after the display
driver has loaded.

### Offloading

- `via()` jobs run on the app's worker pools: `'thread'` or `'process'`, or with none named, the thread pool when it is on and the process pool otherwise.
- A pool worker opens its own bus: every fd here is close-on-exec, so nothing is inherited.
- PWM workers are built on the same sysfs root as the parent's driver.

## Testing

```bash
composer install
vendor/bin/pest
```

The suite needs Linux and the four extensions, and no hardware:
- a pseudo-terminal and a FIFO stand in for serial devices;
- temporary directories stand in for sysfs;
- the spidev messages of each call are logged in place of the last ioctl.

The rest skips itself unless you ask for it:

| Tests | Run with |
|---|---|
| Digital pins, on simulated chips | `sudo modprobe gpio-sim`, then the suite under `sudo` |
| SPI through the controller's loopback | `SCRAPYARD_SPI=0.1`, a chip select with nothing wired to it |
| I2C | `SCRAPYARD_I2C=1`, a bus with an SSD1306 at 0x3C and nothing at 0x3D |
| A display through `kms` | `SCRAPYARD_KMS=SPI-1`, a connector the test may draw on, on a console boot |
| `kms` refused under a desktop | `SCRAPYARD_KMS_HELD=DSI-2`, a connector the desktop shows on |
| A framebuffer device | `SCRAPYARD_FB=0` |

## License

MIT. See [LICENSE](LICENSE).
