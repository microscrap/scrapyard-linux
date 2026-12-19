<?php

use Microscrap\ScrapyardLinux\I2C\PosixI2CTransport;
use Microscrap\ScrapyardLinux\UART\PosixUARTConnectionDriver;
use Microscrap\ScrapyardLinux\UART\PosixUARTTransport;
use Voyager\Contracts\IOPools\Loop;
use Voyager\Contracts\IOPools\MailHandler;
use Voyager\IOPools\EventLoop;
use Voyager\IOPools\LoopWaiter;
use Voyager\IOPools\PromiseEngines\GuzzlePromiseEngine;
use Voyager\IOPools\ResourceRegistry;
use Voyager\IOPools\Waiter\StreamSelectWaiterBackend;

/** A loop on the select backend, polling at most every $pace_ms, handing its mail to $mail when given. */
function testLoop(?MailHandler $mail = null, int $pace_ms = 16): EventLoop
{
    $registry = new ResourceRegistry;

    return new EventLoop($registry, new LoopWaiter($registry, new StreamSelectWaiterBackend, $pace_ms * 1_000_000), new GuzzlePromiseEngine, $mail);
}

/**
 * Runs $loop until $done holds, or $deadline_s has passed, then calls $stop, which leaves the loop no work. A test
 * waits on what it expects rather than on a moment, so a slow machine only takes longer. run() is used because it
 * hands mail off, which the quiet turns of until() do not.
 */
function runUntil(EventLoop $loop, Closure $done, Closure $stop, float $deadline_s = 2.0): void
{
    $deadline = hrtime(true) + (int) round($deadline_s * 1e9);
    $checker = null;
    $checker = $loop->every(0.001, function () use (&$checker, $done, $stop, $deadline): void {
        if ($done() || hrtime(true) > $deadline) {
            $checker->cancel();
            $stop();
        }
    }, 'test.run-until');

    $loop->run();
}

/** Every tree pwmTree() made; removePwmTrees() deletes them after each PWM test. */
$GLOBALS['pwm_trees'] = [];

/** A sysfs PWM tree in a temp dir: pwmchip$chip with export, unexport and npwm, and $channels already exported. */
function pwmTree(int $chip = 0, array $channels = [0]): string
{
    $root = sys_get_temp_dir().'/scrapyard-pwm-'.bin2hex(random_bytes(4));
    mkdir("{$root}/pwmchip{$chip}", 0775, true);

    foreach (['export' => '', 'unexport' => '', 'npwm' => "4\n"] as $file => $contents) {
        file_put_contents("{$root}/pwmchip{$chip}/{$file}", $contents);
    }

    foreach ($channels as $channel) {
        pwmChannelAppears($root, $chip, $channel);
    }

    $GLOBALS['pwm_trees'][] = $root;

    return $root;
}

/** What the kernel makes on export: the channel directory with its attributes, in the kernel's own format. */
function pwmChannelAppears(string $root, int $chip, int $channel): void
{
    $path = "{$root}/pwmchip{$chip}/pwm{$channel}";
    mkdir($path, 0775);

    foreach (['period' => "0\n", 'duty_cycle' => "0\n", 'enable' => "0\n", 'polarity' => "normal\n"] as $attribute => $value) {
        file_put_contents("{$path}/{$attribute}", $value);
    }
}

function removePwmTrees(): void
{
    foreach ($GLOBALS['pwm_trees'] as $root) {
        exec('rm -rf '.escapeshellarg($root));
    }

    $GLOBALS['pwm_trees'] = [];
}

/** Every pty master ptyPair() opened; closePtys() closes them after each UART test. */
$GLOBALS['ptys'] = [];

/**
 * A pseudo-terminal standing in for a serial device: the slave path opens as a port, the master fd plays the device.
 * @return array{int, string} [master fd, slave path]
 */
function ptyPair(): array
{
    $master = posix_open('/dev/ptmx', O_RDWR | O_NOCTTY | O_CLOEXEC);
    expect($master)->toBeGreaterThanOrEqual(0);

    ioctl($master, 0x40045431, ['value' => 0], $unused);   // TIOCSPTLCK: unlock the slave
    ioctl($master, 0x80045430, ['value' => 0], $number);   // TIOCGPTN: which /dev/pts/N it is
    $GLOBALS['ptys'][] = $master;

    return [$master, "/dev/pts/{$number}"];
}

function closePtys(): void
{
    foreach ($GLOBALS['ptys'] as $master) {
        posix_close($master);
    }

    $GLOBALS['ptys'] = [];
}

/** The pty slave at $path open as a port on a native driver, 8N1 at $baud, bound to $loop when given. */
function ptyPort(string $path, ?Loop $loop = null, int $baud = 115_200): PosixUARTTransport
{
    $driver = new PosixUARTConnectionDriver;

    if (! is_null($loop)) {
        $driver->resolvesLoopWith(fn (): Loop => $loop);
    }

    $driver->connectTo($path)->baud($baud)->register();

    return $driver->device($path);
}

/** A transport on /dev/null: the kernel refuses I2C_SLAVE there, as it would an address nothing on the bus answers to. */
function nullI2CTransport(): PosixI2CTransport
{
    $fd = posix_open('/dev/null', O_RDWR);

    return new PosixI2CTransport(0x3C, $fd);
}
