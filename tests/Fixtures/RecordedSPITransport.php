<?php

namespace Microscrap\ScrapyardLinux\Tests\Fixtures;

use Microscrap\ScrapyardLinux\SPI\PosixSPITransport;
use Microscrap\ScrapyardLinux\SPI\Spidev;
use Microscrap\ScrapyardLinux\SPI\SpidevPart;

/**
 * The real transport with its last step, the ioctl, replaced by a log: one line per spidev message, and "cs+" when it
 * leaves chip select asserted. What comes in is 0xA5 bytes.
 */
final class RecordedSPITransport extends PosixSPITransport
{
    /** @var list<string> */
    public array $log = [];

    /** The message to refuse, by its place in the log. */
    public ?int $refuses = null;

    public static function on(int $bus, int $bufsiz = 4096, bool $reverse_bits = false): self
    {
        return new self(0, new Spidev(-1, "/dev/spidev{$bus}.0", 0, 1_000_000, 8), $bus, $bufsiz, $reverse_bits);
    }

    protected function message(array $message, bool $hold): array|false
    {
        $this->log[] = implode(' ', array_map($this->described(...), $message)).($hold ? ' cs+' : '');

        if (count($this->log) - 1 === $this->refuses) {
            return false;
        }

        return array_map(
            fn (SpidevPart $part): string => str_repeat("\xA5", $part->length),
            array_filter($message, fn (SpidevPart $part): bool => $part->returned),
        );
    }

    private function described(SpidevPart $part): string
    {
        return match (true) {
            $part->length === 0 => 'let go',
            $part->bytes !== '' => 'out:'.(strlen($part->bytes) > 8 ? strlen($part->bytes).'B' : bin2hex($part->bytes)).($part->returned ? '/in' : ''),
            $part->from !== 0 => sprintf('from:%x+%d', $part->from, $part->length).($part->into === 0 ? '' : sprintf('/into:%x', $part->into)),
            $part->into !== 0 => sprintf('into:%x+%d', $part->into, $part->length),
            default => "in:{$part->length}",
        };
    }
}
