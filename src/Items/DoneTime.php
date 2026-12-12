<?php

namespace ClarionApp\ListsBackend\Items;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Date;

/**
 * An item's completion time: produced as this node's UTC wall-clock literal
 * (Y-m-d H:i:s), stored and published as that string, answered as ISO 8601
 * UTC. The stored literal is always UTC, so it denotes the same moment on
 * every node whatever each node's time zone is.
 */
final class DoneTime
{
    private const STORED = 'Y-m-d H:i:s';

    private const ANSWERED = 'Y-m-d\TH:i:s\Z';

    /** This node's current UTC time to the second, as stored in done_at. */
    public static function now(): string
    {
        return Date::now()->utc()->format(self::STORED);
    }

    /** The stored literal read as UTC, as Y-m-d\TH:i:s\Z; null when absent or not parseable. */
    public static function iso(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        try {
            // '!' resets the unparsed fields; trailing data, out-of-range
            // values or overflow make the value unreadable, never a guess.
            $time = CarbonImmutable::createFromFormat('!' . self::STORED, $raw, 'UTC');
        } catch (\Throwable) {
            return null;
        }

        if ($time === false || $time === null) {
            return null;
        }

        $errors = CarbonImmutable::getLastErrors();
        if (is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
            return null;
        }

        if ($time->format(self::STORED) !== $raw) {
            return null;
        }

        return $time->format(self::ANSWERED);
    }
}
