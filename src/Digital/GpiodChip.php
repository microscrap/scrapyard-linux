<?php

namespace Microscrap\ScrapyardLinux\Digital;

use Closure;
use gpiod_chip;
use gpiod_line_config;
use gpiod_line_request;
use gpiod_line_settings;
use gpiod_request_config;
use GeneralPurposeIO\Contracts\Digital\DigitalIOException;

/** One open /dev/gpiochipN, and how its lines are requested. */
final readonly class GpiodChip
{
    private function __construct(
        public string $path,
        private gpiod_chip $chip,
        private gpiod_request_config $request_config,
    ) {}

    /** $edges: how many unread edges the kernel keeps for each one-line request; it keeps 16 unless asked. */
    public static function open(string $path, string $consumer, int $edges): self
    {
        $chip = gpiod_chip_open($path) ?? throw new DigitalIOException("{$path} could not be opened.");
        $config = gpiod_request_config_new();
        gpiod_request_config_set_consumer($config, $consumer);
        gpiod_request_config_set_event_buffer_size($config, $edges);

        return new self($path, $chip, $config);
    }

    /** Requests one line with $settings, which are freed here. */
    public function request(int $pin, gpiod_line_settings $settings): gpiod_line_request
    {
        return self::configured($pin, $settings, fn (gpiod_line_config $lines): ?gpiod_line_request => gpiod_chip_request_lines($this->chip, $this->request_config, $lines))
            ?? throw new DigitalIOException("Could not request line {$pin} on {$this->path}");
    }

    /**
     * Hands $use a configuration of one line with $settings, then frees both.
     *
     * @template T
     * @param  Closure(gpiod_line_config): T  $use
     * @return T
     */
    public static function configured(int $pin, gpiod_line_settings $settings, Closure $use): mixed
    {
        $lines = gpiod_line_config_new();

        try {
            gpiod_line_config_add_line_settings($lines, [$pin], 1, $settings);

            return $use($lines);
        } finally {
            gpiod_line_config_free($lines);
            gpiod_line_settings_free($settings);
        }
    }

    /** Lines already requested stay requested: each is released with its pin. */
    public function close(): void
    {
        gpiod_request_config_free($this->request_config);
        gpiod_chip_close($this->chip);
    }
}
