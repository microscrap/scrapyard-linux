<?php

namespace Microscrap\ScrapyardLinux\SPI;

/** Bytes with their bits in the other order, for a controller that cannot send LSB first. */
final class BitOrder
{
    /** @var array{string, string}|null every byte value, and the same bit-reversed */
    private static ?array $table = null;

    public static function reversed(string $bytes): string
    {
        self::$table ??= self::table();

        return strtr($bytes, self::$table[0], self::$table[1]);
    }

    /** @return array{string, string} */
    private static function table(): array
    {
        [$plain, $reversed] = ['', ''];

        for ($byte = 0; $byte < 256; $byte++) {
            $plain .= chr($byte);
            $reversed .= chr(bindec(strrev(sprintf('%08b', $byte))));
        }

        return [$plain, $reversed];
    }
}
