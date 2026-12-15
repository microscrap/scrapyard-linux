<?php

namespace Microscrap\ScrapyardLinux\Tests\Fixtures;

use RuntimeException;

/** One simulated GPIO chip, made through configfs. Needs the gpio-sim module and root. */
final class GpioSim
{
    /** N in /dev/gpiochipN. */
    public readonly int $number;

    private readonly string $config;

    private readonly string $lines;

    public function __construct(int $lines)
    {
        $this->config = '/sys/kernel/config/gpio-sim/scrapyard-'.getmypid().'-'.bin2hex(random_bytes(3));
        mkdir($this->config);
        mkdir("{$this->config}/bank0");
        $this->write("{$this->config}/bank0/num_lines", (string) $lines);
        $this->write("{$this->config}/live", '1');

        $chip = trim((string) file_get_contents("{$this->config}/bank0/chip_name"));
        $device = trim((string) file_get_contents("{$this->config}/dev_name"));
        $this->number = (int) substr($chip, strlen('gpiochip'));
        $this->lines = "/sys/devices/platform/{$device}/{$chip}";
    }

    public static function available(): bool
    {
        return is_writable('/sys/kernel/config/gpio-sim');
    }

    /** The level on the simulated pin. */
    public function level(int $line): bool
    {
        return trim((string) file_get_contents("{$this->lines}/sim_gpio{$line}/value")) === '1';
    }

    public function pull(int $line, bool $up): void
    {
        $this->write("{$this->lines}/sim_gpio{$line}/pull", $up ? 'pull-up' : 'pull-down');
    }

    public function remove(): void
    {
        $this->write("{$this->config}/live", '0');
        rmdir("{$this->config}/bank0");
        rmdir($this->config);
    }

    private function write(string $file, string $value): void
    {
        if (file_put_contents($file, $value) === false) {
            throw new RuntimeException("Could not write {$value} to {$file}");
        }
    }
}
