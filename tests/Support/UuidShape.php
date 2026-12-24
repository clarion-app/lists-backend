<?php

namespace Tests\Support;

/**
 * What an id's own bits say about how it was made. Pure: no clock is read
 * here; "now" is always passed in.
 *
 * A random (version 4) id has version nibble 4 and the RFC 4122 variant
 * (10xx). An ordered (COMB) id made by Str::orderedUuid() has the same
 * nibble and variant, but its first 48 bits are the time it was made, in
 * units of 10 microseconds; a version 7 id has version nibble 7 and its
 * first 48 bits are the time in milliseconds. An id whose first 48 bits read
 * as neither, within a day of now, carries no time prefix.
 */
final class UuidShape
{
    private const PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';

    private const DAY_SECONDS = 86400;

    public static function isUuid(string $id): bool
    {
        return preg_match(self::PATTERN, strtolower($id)) === 1;
    }

    /** The version nibble (the 13th hex digit). */
    public static function versionNibble(string $id): int
    {
        return (int) hexdec(str_replace('-', '', $id)[12]);
    }

    /** Whether the variant bits (the 17th hex digit's top two bits) are 10. */
    public static function hasRfc4122Variant(string $id): bool
    {
        return in_array(strtolower(str_replace('-', '', $id)[16]), ['8', '9', 'a', 'b'], true);
    }

    /** The first 48 bits as an integer. */
    public static function combPrefix(string $id): int
    {
        return (int) hexdec(substr(str_replace('-', '', $id), 0, 12));
    }

    /**
     * Whether the first 48 bits are neither a COMB time (10 µs units) nor a
     * version 7 time (milliseconds) within one day of $now (epoch seconds).
     */
    public static function hasNoTimePrefix(string $id, int|float $now): bool
    {
        $prefix = self::combPrefix($id);

        $comb = abs($prefix - $now * 100000) <= self::DAY_SECONDS * 100000;
        $v7 = abs($prefix - $now * 1000) <= self::DAY_SECONDS * 1000;

        return ! $comb && ! $v7;
    }

    public static function isV7(string $id): bool
    {
        return self::isUuid($id) && self::versionNibble($id) === 7 && self::hasRfc4122Variant($id);
    }

    /** A random version 4 id: nibble 4, RFC 4122 variant, no time prefix near $now. */
    public static function isRandomV4(string $id, int|float $now): bool
    {
        return self::isUuid($id)
            && self::versionNibble($id) === 4
            && self::hasRfc4122Variant($id)
            && self::hasNoTimePrefix($id, $now);
    }
}
