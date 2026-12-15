<?php

namespace Microscrap\ScrapyardLinux\SPI;

/** How a run of parts becomes spidev messages. */
final class SpidevMessages
{
    /**
     * $parts as messages of at most $bufsiz bytes, each transfer counted rounded up to ALIGNMENT, and of at most
     * TRANSFERS transfers. A part is cut on an ALIGNMENT boundary where a message fills. An empty part sends nothing.
     *
     * @param  list<SpidevPart>  $parts
     * @return list<non-empty-list<SpidevPart>>
     */
    public static function of(array $parts, int $bufsiz): array
    {
        $alignment = SpidevLimit::ALIGNMENT->value;
        $messages = [];
        $room = 0;

        foreach ($parts as $part) {
            for ($at = 0; $at < $part->length; $at += $take) {
                if ($room < $alignment || count($messages[array_key_last($messages)]) === SpidevLimit::TRANSFERS->value) {
                    $messages[] = [];
                    $room = $bufsiz;
                }

                $left = $part->length - $at;
                $take = self::aligned($left) <= $room ? $left : intdiv($room, $alignment) * $alignment;
                $messages[array_key_last($messages)][] = $take === $part->length ? $part : $part->slice($at, $take);
                $room -= self::aligned($take);
            }
        }

        return $messages;
    }

    /** $length as spidev counts it against bufsiz. */
    private static function aligned(int $length): int
    {
        $alignment = SpidevLimit::ALIGNMENT->value;

        return intdiv($length + $alignment - 1, $alignment) * $alignment;
    }
}
