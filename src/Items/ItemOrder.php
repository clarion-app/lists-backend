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

    /** The most neighbours an ordinary re-spacing re-places. */
    public const RESPACE_LIMIT = 64;

    /** The gap, in microseconds, a re-spacing aims to leave between items. */
    public const RESPACE_GAP = 32;

    /** A position strictly between $lo and $hi, or null when there is no room. */
    public static function between(int $lo, int $hi): ?int
    {
        if ($hi - $lo < 2) {
            return null;
        }

        return $lo + intdiv($hi - $lo, 2);
    }

    /**
     * The positions to write, keyed by item id, to put $moved before index $k
     * of $others (the list's live items without it, in list order). In the
     * ordinary case only the moved item is placed: one step before the first
     * item, as an add would be after the last, or midway between its new
     * neighbours. Neighbours without a stored position are compared by their
     * derived value and never written, unless a re-spacing takes them in.
     *
     * @param list<Item> $others
     * @return array<string, int>
     */
    public static function placeFor(array $others, int $k, Item $moved, int $now): array
    {
        $others = array_values($others);
        $n = count($others);
        if ($n === 0) {
            return [];
        }

        $id = (string) $moved->getKey();
        $k = max(0, min($k, $n));

        if ($k === 0) {
            return [$id => self::effective($others[0]) - self::STEP];
        }
        if ($k === $n) {
            return [$id => self::next(self::effective($others[$n - 1]), $now)];
        }

        $between = self::between(self::effective($others[$k - 1]), self::effective($others[$k]));
        if ($between !== null) {
            return [$id => $between];
        }

        return self::respace($others, $k, $moved);
    }

    /**
     * The positions to write, keyed by item id, when there is no room for
     * $moved before index $k of $others: the moved item and a window of its
     * nearest neighbours, re-placed so the order is exactly the one asked for.
     *
     * 1. Widen the window one neighbour at a time, left then right, taking at
     *    most RESPACE_LIMIT; stop at the first window that reaches an end of
     *    the list (placed one step apart against the other bound) or whose
     *    bounds leave RESPACE_GAP per item (spread evenly).
     * 2. Otherwise the first such window whose bounds leave at least one
     *    microsecond per item (spread evenly).
     * 3. Otherwise the neighbours nearest the gap are packed within a
     *    microsecond of each other: the whole packed run around the gap is
     *    re-placed, widening past it as in 1 when its bounds are too close.
     *    A run that is the whole list is placed one step apart from its
     *    first position.
     *
     * @param list<Item> $others
     * @return array<string, int>
     */
    public static function respace(array $others, int $k, Item $moved): array
    {
        $others = array_values($others);
        $n = count($others);
        if ($n === 0) {
            return [];
        }
        $k = max(0, min($k, $n));

        $effective = array_map([self::class, 'effective'], $others);

        // Rule 1: a bounded window with room to spare, or one reaching an end.
        $windows = self::windows($k, $n, $k, $k, self::RESPACE_LIMIT);
        foreach ($windows as [$left, $right]) {
            if ($left === 0 || $right === $n) {
                return self::place($others, $effective, $k, $moved, $left, $right);
            }
            $items = $right - $left + 1;
            if ($effective[$right] - $effective[$left - 1] >= ($items + 1) * self::RESPACE_GAP) {
                return self::place($others, $effective, $k, $moved, $left, $right);
            }
        }

        // Rule 2: the same windows, at least one microsecond per item.
        foreach ($windows as [$left, $right]) {
            $items = $right - $left + 1;
            if ($left > 0 && $right < $n && $effective[$right] - $effective[$left - 1] >= $items + 1) {
                return self::place($others, $effective, $k, $moved, $left, $right);
            }
        }

        // Rule 3: the packed run around the gap, once.
        $first = max(0, $k - 1);
        $last = min($n - 1, $k);
        while ($first > 0 && $effective[$first] - $effective[$first - 1] <= 1) {
            $first--;
        }
        while ($last < $n - 1 && $effective[$last + 1] - $effective[$last] <= 1) {
            $last++;
        }

        foreach (self::windows($k, $n, $first, $last + 1, null) as [$left, $right]) {
            if ($left === 0 || $right === $n) {
                return self::place($others, $effective, $k, $moved, $left, $right);
            }
            $items = $right - $left + 1;
            if ($effective[$right] - $effective[$left - 1] >= ($items + 1) * self::RESPACE_GAP) {
                return self::place($others, $effective, $k, $moved, $left, $right);
            }
        }

        // Not reached: widening always ends at an end of the list.
        return self::place($others, $effective, $k, $moved, 0, $n);
    }

    /**
     * The windows a re-spacing tries, in order: neighbours $left to $right − 1
     * of the n others are taken in (the moved item goes before index $k),
     * starting from the window given and widening one neighbour at a time,
     * left then right, skipping a side that has reached its end, until both
     * ends are reached or $limit neighbours are taken in.
     *
     * @return list<array{0: int, 1: int}>
     */
    private static function windows(int $k, int $n, int $left, int $right, ?int $limit): array
    {
        $windows = [[$left, $right]];
        $leftTurn = true;
        while (($left > 0 || $right < $n) && ($limit === null || $right - $left < $limit)) {
            if (($leftTurn && $left > 0) || $right === $n) {
                $left--;
            } else {
                $right++;
            }
            $leftTurn = ! $leftTurn;
            $windows[] = [$left, $right];
        }

        return $windows;
    }

    /**
     * Positions for the moved item and neighbours $left to $right − 1, in
     * order: one step apart from the first position when the window is the
     * whole list, one step apart ending one step before the next item when it
     * reaches the start, one step apart starting one step after the previous
     * item when it reaches the end, otherwise spread evenly between the items
     * either side.
     *
     * @param list<Item> $others
     * @param list<int> $effective
     * @return array<string, int>
     */
    private static function place(array $others, array $effective, int $k, Item $moved, int $left, int $right): array
    {
        $ids = [];
        for ($i = $left; $i < $k; $i++) {
            $ids[] = (string) $others[$i]->getKey();
        }
        $ids[] = (string) $moved->getKey();
        for ($i = $k; $i < $right; $i++) {
            $ids[] = (string) $others[$i]->getKey();
        }

        $m = count($ids);
        $n = count($others);
        $placed = [];
        foreach ($ids as $j => $id) {
            if ($left === 0 && $right === $n) {
                $placed[$id] = $effective[0] + $j * self::STEP;
            } elseif ($left === 0) {
                $placed[$id] = $effective[$right] - ($m - $j) * self::STEP;
            } elseif ($right === $n) {
                $placed[$id] = $effective[$left - 1] + ($j + 1) * self::STEP;
            } else {
                $placed[$id] = self::spread($effective[$left - 1], $effective[$right], $j, $m);
            }
        }

        return $placed;
    }

    /**
     * Slot $j of $m spread evenly strictly between $lo and $hi:
     * lo + intdiv((hi − lo)·(j + 1), m + 1), computed without overflowing.
     */
    private static function spread(int $lo, int $hi, int $j, int $m): int
    {
        $span = $hi - $lo;
        $q = intdiv($span, $m + 1);
        $r = $span % ($m + 1);

        return $lo + $q * ($j + 1) + intdiv($r * ($j + 1), $m + 1);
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
