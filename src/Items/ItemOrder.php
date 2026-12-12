<?php

namespace ClarionApp\ListsBackend\Items;

use ClarionApp\ListsBackend\Models\Item;
use Illuminate\Support\Facades\Date;

/**
 * The order of a list's items: by effective position, then by id in byte
 * order.
 *
 * An item's effective position is its stored position, or for an item
 * without one (created before positions existed, or by older code on a peer)
 * the second its created_at literal names, read as UTC, in microseconds.
 * Every node holds the same literals and ids, so every node computes the same
 * order without writing anything.
 */
final class ItemOrder
{
    /** Gap between consecutive positions, in microseconds. */
    public const STEP = 1000;

    /**
     * The raw created_at literal ("Y-m-d H:i:s") read as UTC, in epoch
     * microseconds; 0 when it is missing or not in that form.
     */
    public static function derivedPosition(Item $item): int
    {
        $raw = $item->getRawOriginal('created_at');
        if (! is_string($raw)) {
            return 0;
        }

        // The round trip refuses anything that is not exactly that form
        // (a date alone, trailing text, an overflowing field).
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $raw, new \DateTimeZone('UTC'));
        if ($date === false || $date->format('Y-m-d H:i:s') !== $raw) {
            return 0;
        }

        return $date->getTimestamp() * 1000000;
    }

    /** The stored position when there is one, otherwise the derived one. */
    public static function effective(Item $item): int
    {
        $position = $item->getAttribute('position');

        return $position === null ? self::derivedPosition($item) : (int) $position;
    }

    /** By effective position ascending, then by id in byte order. */
    public static function compare(Item $a, Item $b): int
    {
        return (self::effective($a) <=> self::effective($b))
            ?: (strcmp((string) $a->getKey(), (string) $b->getKey()) <=> 0);
    }

    /**
     * The items in list order. This is the only ordering any response or
     * decision uses.
     *
     * @param iterable<Item> $items
     * @return list<Item>
     */
    public static function sort(iterable $items): array
    {
        $list = [];
        foreach ($items as $item) {
            $list[] = $item;
        }

        usort($list, [self::class, 'compare']);

        return $list;
    }

    /** The current time in epoch microseconds (follows a pinned test clock). */
    public static function nowMicros(): int
    {
        return (int) Date::now()->getPreciseTimestamp(6);
    }

    /**
     * The position for an item added after $after (the greatest effective
     * position among the list's live items, null for an empty list): now, but
     * never less than one step after the last item.
     */
    public static function next(?int $after, int $now): int
    {
        return $after === null ? $now : max($now, $after + self::STEP);
    }

    /**
     * Positions for a whole-list save's sequence of entries: each slot is the
     * matched live item, or null for an entry that becomes a new item. The
     * answer holds one position per slot; for a matched item, a value equal
     * to its stored position (null included) means it is not written.
     *
     * @param list<Item|null> $sequence
     * @return list<int|null>
     */
    public static function placeSequence(array $sequence, int $now): array
    {
        $sequence = array_values($sequence);

        $kept = self::keepMatched($sequence, $now);
        if ($kept !== null) {
            return $kept;
        }

        // The matched items were reordered, or a run of new entries has no
        // room between its neighbours: number the whole sequence from now.
        $placed = [];
        foreach ($sequence as $i => $_) {
            $placed[] = $now + $i * self::STEP;
        }

        return $placed;
    }

    /**
     * The positions that keep every matched item where it is, or null when
     * that is impossible: the matched items, in the order sent, must strictly
     * increase by (effective position, id), and every run of new entries
     * between two of them must fit in the gap.
     *
     * @param list<Item|null> $sequence
     * @return list<int|null>|null
     */
    private static function keepMatched(array $sequence, int $now): ?array
    {
        $placed = [];
        $run = [];          // indexes of new entries since the last matched item
        $previous = null;   // the last matched item

        foreach ($sequence as $i => $item) {
            if ($item === null) {
                $run[] = $i;
                continue;
            }

            if ($previous !== null && self::compare($previous, $item) >= 0) {
                return null;
            }

            $k = self::effective($item);
            if ($previous === null) {
                // Before the first matched item: one step apart, ending one
                // step before it.
                $r = count($run);
                foreach ($run as $j => $index) {
                    $placed[$index] = $k - ($r - $j) * self::STEP;
                }
            } elseif ($run !== []) {
                // Between two matched items: spread evenly across the gap.
                $ka = self::effective($previous);
                $r = count($run);
                if ($k - $ka <= $r) {
                    return null;
                }
                foreach ($run as $j => $index) {
                    $placed[$index] = $ka + intdiv(($k - $ka) * ($j + 1), $r + 1);
                }
            }

            $placed[$i] = $item->getAttribute('position') === null ? null : (int) $item->getAttribute('position');
            $run = [];
            $previous = $item;
        }

        if ($previous === null) {
            // Nothing matched: number from now.
            foreach ($run as $j => $index) {
                $placed[$index] = $now + $j * self::STEP;
            }
        } else {
            // After the last matched item: as single adds would be placed.
            $after = self::effective($previous);
            foreach ($run as $index) {
                $after = self::next($after, $now);
                $placed[$index] = $after;
            }
        }

        ksort($placed);

        return array_values($placed);
    }
}
