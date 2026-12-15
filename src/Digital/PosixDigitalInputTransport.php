<?php

namespace Microscrap\ScrapyardLinux\Digital;

use gpiod_edge_event_buffer;
use gpiod_line_config;
use gpiod_line_request;
use gpiod_line_settings;
use GeneralPurposeIO\Contracts\Digital\DebouncesEdges;
use GeneralPurposeIO\Contracts\Digital\DigitalEdgeEvent;
use GeneralPurposeIO\Contracts\Digital\DigitalIOException;
use GeneralPurposeIO\Contracts\Digital\LineBias;
use GeneralPurposeIO\Contracts\Digital\SignalEdge;
use GeneralPurposeIO\Digital\DigitalInputTransport;

class PosixDigitalInputTransport extends DigitalInputTransport implements DebouncesEdges
{
    /**
     * The line request's fd as a stream, opened the first time the loop asks. It is a duplicate of libgpiod's, so
     * each side closes its own, and close-on-exec, so pool workers never inherit the line.
     *
     * @var resource|null
     */
    private $stream = null;

    private readonly gpiod_edge_event_buffer $buffer;

    public function __construct(
        int $pin,
        public readonly string $chip_path,
        public readonly gpiod_line_request $handle,
        private readonly LineBias $bias = LineBias::AS_IS,
        private readonly bool $active_low = false,
    ) {
        parent::__construct($pin);

        $this->buffer = gpiod_edge_event_buffer_new(self::QUEUE_DEPTH);
    }

    /** How an input line is requested: both edges reported, always. */
    public static function settings(LineBias $bias, bool $active_low, int $debounce_us = 0): gpiod_line_settings
    {
        $settings = gpiod_line_settings_new();
        gpiod_line_settings_set_direction($settings, GPIOD_LINE_DIRECTION_INPUT);
        gpiod_line_settings_set_bias($settings, $bias->value);      // LineBias has libgpiod's own values
        gpiod_line_settings_set_active_low($settings, $active_low);
        gpiod_line_settings_set_edge_detection($settings, GPIOD_LINE_EDGE_BOTH);
        gpiod_line_settings_set_debounce_period_us($settings, $debounce_us);

        return $settings;
    }

    /** The kernel debounces the line, in the chip where it can and by a timer of its own where it cannot. */
    public function debounce(int $microseconds): static
    {
        $this->ensureOpen();

        if ($microseconds < 0) {
            throw new DigitalIOException("Line {$this->pin} on {$this->chip_path} cannot be debounced for {$microseconds} microseconds.");
        }

        $refused = GpiodChip::configured(
            $this->pin,
            self::settings($this->bias, $this->active_low, $microseconds),
            fn (gpiod_line_config $lines): int => gpiod_line_request_reconfigure_lines($this->handle, $lines),
        ) !== 0;

        return $refused
            ? throw new DigitalIOException("Line {$this->pin} on {$this->chip_path} refused a debounce of {$microseconds} microseconds.")
            : $this;
    }

    public function read(): bool
    {
        $this->ensureOpen();

        $value = gpiod_line_request_get_value($this->handle, $this->pin);

        return $value === GPIOD_LINE_VALUE_ERROR
            ? throw DigitalIOException::lineReadFailed($this->chip_path, $this->pin)
            : $value === GPIOD_LINE_VALUE_ACTIVE;
    }

    /** Empties the kernel queue, so the level-triggered fd is quiet again before the next select. */
    protected function drainEdges(): array
    {
        $edges = [];

        while (gpiod_line_request_wait_edge_events($this->handle, 0) === 1) {
            $count = gpiod_line_request_read_edge_events($this->handle, $this->buffer, self::QUEUE_DEPTH);

            if ($count < 0) {
                throw DigitalIOException::edgeReadFailed($this->chip_path, $this->pin);
            }

            for ($i = 0; $i < $count; $i++) {
                $event = gpiod_edge_event_buffer_get_event($this->buffer, $i);       // the buffer's own: never freed here

                $edges[] = new DigitalEdgeEvent(
                    $this->device,
                    $this->pin,
                    gpiod_edge_event_get_event_type($event) === GPIOD_EDGE_EVENT_RISING_EDGE ? SignalEdge::RISING : SignalEdge::FALLING,
                    gpiod_edge_event_get_timestamp_ns($event),
                    gpiod_edge_event_get_line_seqno($event),
                );
            }
        }

        return $edges;
    }

    protected function awaitEdges(int $timeout_ms): void
    {
        gpiod_line_request_wait_edge_events($this->handle, $timeout_ms < 0 ? -1 : $timeout_ms * 1_000_000);
    }

    protected function edgeStreams(): array
    {
        $this->stream ??= $this->openStream();

        return [$this->stream];
    }

    protected function samplingInterval(): ?float
    {
        return null;
    }

    protected function release(): void
    {
        if (! is_null($this->stream)) {
            fclose($this->stream);
        }

        gpiod_edge_event_buffer_free($this->buffer);
        gpiod_line_request_release($this->handle);
    }

    /** @return resource */
    private function openStream()
    {
        $fd = fcntl(gpiod_line_request_get_fd($this->handle), F_DUPFD_CLOEXEC, 0, $unused);

        return ($fd < 0 ? false : posix_fdopen($fd, 'r'))
            ?: throw DigitalIOException::edgeStreamFailed($this->chip_path, $this->pin);
    }
}
