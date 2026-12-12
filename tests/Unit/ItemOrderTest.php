<?php

namespace Tests\Unit;

use ClarionApp\ListsBackend\Items\ItemOrder;
use ClarionApp\ListsBackend\Models\Item;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The order rules: an item's place is its position, or for an item without
 * one the second its created_at literal names (read as UTC); ties are settled
 * by id in byte order.
 */
class ItemOrderTest extends TestCase
{
    /** 2026-12-12 10:00:00 UTC in epoch microseconds. */
    private const TEN_OCLOCK = 1797069600 * 1000000;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** An item as a database read leaves it: raw attributes, synced as the original. */
    private function item(string $id, ?int $position, ?string $createdAt): Item
    {
        $item = new Item();
        $item->setRawAttributes([
            'id'           => $id,
            'item_list_id' => '00000000-0000-4000-8000-000000000000',
            'name'         => 'Item '.$id,
            'position'     => $position,
            'created_at'   => $createdAt,
            'updated_at'   => $createdAt,
            'deleted_at'   => null,
        ], true);

        return $item;
    }

    private static function id(string $hexDigit): string
    {
        $d = $hexDigit;

        return str_repeat($d, 8).'-'.str_repeat($d, 4).'-4'.str_repeat($d, 3).'-8'.str_repeat($d, 3).'-'.str_repeat($d, 12);
    }

    public function test_derived_position_reads_the_created_at_literal_as_utc_microseconds(): void
    {
        $item = $this->item(self::id('1'), null, '2026-12-12 10:00:00');

        $this->assertSame(self::TEN_OCLOCK, ItemOrder::derivedPosition($item));
        $this->assertSame(self::TEN_OCLOCK + 1000000, ItemOrder::derivedPosition($this->item(self::id('2'), null, '2026-12-12 10:00:01')));
        $this->assertLessThan(2 ** 53, ItemOrder::derivedPosition($item), 'positions at today\'s scale are exact in JavaScript');
    }

    public function test_derived_position_is_zero_for_a_missing_or_malformed_created_at(): void
    {
        $this->assertSame(0, ItemOrder::derivedPosition($this->item(self::id('1'), null, null)));
        $this->assertSame(0, ItemOrder::derivedPosition($this->item(self::id('2'), null, 'not a date')));
        $this->assertSame(0, ItemOrder::derivedPosition($this->item(self::id('3'), null, '2026-12-12')));
        $this->assertSame(0, ItemOrder::derivedPosition($this->item(self::id('4'), null, '')));
        // A well-formed literal next to them is not zero, so zero above means "no time".
        $this->assertSame(self::TEN_OCLOCK, ItemOrder::derivedPosition($this->item(self::id('5'), null, '2026-12-12 10:00:00')));
    }

    public function test_derived_position_does_not_depend_on_the_application_time_zone(): void
    {
        $previousDefault = date_default_timezone_get();
        $previousConfig = config('app.timezone');

        try {
            date_default_timezone_set('Pacific/Auckland');
            config(['app.timezone' => 'Pacific/Auckland']);

            $item = $this->item(self::id('1'), null, '2026-12-12 10:00:00');

            // The model's date cast now reads the literal as Auckland time...
            $this->assertNotSame(self::TEN_OCLOCK, $item->created_at->getTimestamp() * 1000000);
            // ...but the derived position still reads the raw literal as UTC.
            $this->assertSame(self::TEN_OCLOCK, ItemOrder::derivedPosition($item));
        } finally {
            date_default_timezone_set($previousDefault);
            config(['app.timezone' => $previousConfig]);
        }
    }

    public function test_effective_position_is_the_position_when_set_otherwise_the_derived_one(): void
    {
        $this->assertSame(42, ItemOrder::effective($this->item(self::id('1'), 42, '2026-12-12 10:00:00')));
        $this->assertSame(0, ItemOrder::effective($this->item(self::id('2'), 0, '2026-12-12 10:00:00')), 'a zero position is a position');
        $this->assertSame(self::TEN_OCLOCK, ItemOrder::effective($this->item(self::id('3'), null, '2026-12-12 10:00:00')));
        $this->assertSame(0, ItemOrder::effective($this->item(self::id('4'), null, null)));
    }

    public function test_compare_orders_by_effective_position_then_by_id_in_byte_order(): void
    {
        $early = $this->item(self::id('f'), 1000, null);
        $late = $this->item(self::id('0'), 2000, null);
        $this->assertLessThan(0, ItemOrder::compare($early, $late), 'the lower position comes first, whatever the ids');
        $this->assertGreaterThan(0, ItemOrder::compare($late, $early));

        // Equal effective positions (one stored, one derived) are settled by id.
        $stored = $this->item(self::id('2'), self::TEN_OCLOCK, null);
        $derived = $this->item(self::id('1'), null, '2026-12-12 10:00:00');
        $this->assertLessThan(0, ItemOrder::compare($derived, $stored));
        $this->assertGreaterThan(0, ItemOrder::compare($stored, $derived));

        // Byte order, not case-insensitive order: "B" (0x42) sorts before "a" (0x61).
        $upper = $this->item('B0000000-0000-4000-8000-000000000000', 5000, null);
        $lower = $this->item('a0000000-0000-4000-8000-000000000000', 5000, null);
        $this->assertLessThan(0, ItemOrder::compare($upper, $lower));
        $this->assertGreaterThan(0, ItemOrder::compare($lower, $upper));

        $this->assertSame(0, ItemOrder::compare($upper, $this->item('B0000000-0000-4000-8000-000000000000', 5000, null)));
    }

    public function test_sort_gives_the_same_sequence_for_every_input_order(): void
    {
        $items = [
            'G' => $this->item(self::id('9'), null, null),                                   // derived 0: first
            'F' => $this->item(self::id('e'), self::TEN_OCLOCK - 1, null),                   // just before ten o'clock
            'A' => $this->item(self::id('1'), null, '2026-12-12 10:00:00'),                  // ten o'clock, id 1…
            'B' => $this->item(self::id('2'), null, '2026-12-12 10:00:00'),                  // ten o'clock, id 2…
            'C' => $this->item(self::id('0'), self::TEN_OCLOCK + 500000, null),              // half a second later, id 0…
            'D' => $this->item(self::id('f'), self::TEN_OCLOCK + 500000, null),              // same, id f…
            'E' => $this->item(self::id('a'), null, '2026-12-12 10:00:01'),                  // one second later
        ];
        $expected = ['G', 'F', 'A', 'B', 'C', 'D', 'E'];
        $byId = [];
        foreach ($items as $label => $item) {
            $byId[$item->id] = $label;
        }

        $labels = fn (array $sorted) => array_map(fn (Item $i) => $byId[$i->id], $sorted);

        $count = 0;
        foreach (self::permutations(array_keys($items)) as $order) {
            $input = array_map(fn (string $label) => $items[$label], $order);
            $this->assertSame($expected, $labels(ItemOrder::sort($input)), 'input order '.implode('', $order));
            $count++;
        }
        $this->assertSame(5040, $count);

        // A collection sorts the same way and the result is a list.
        $sorted = ItemOrder::sort(collect(array_reverse($items, true)));
        $this->assertSame($expected, $labels($sorted));
        $this->assertTrue(array_is_list($sorted));
    }

    public function test_now_follows_the_pinned_clock_to_the_microsecond(): void
    {
        Carbon::setTestNow(Carbon::createFromFormat('Y-m-d H:i:s.u', '2026-12-12 10:00:00.123456', 'UTC'));
        $this->assertSame(self::TEN_OCLOCK + 123456, ItemOrder::nowMicros());

        Carbon::setTestNow(Carbon::createFromFormat('Y-m-d H:i:s.u', '2026-12-12 10:00:00.123457', 'UTC'));
        $this->assertSame(self::TEN_OCLOCK + 123457, ItemOrder::nowMicros());

        $this->assertLessThan(2 ** 53, ItemOrder::nowMicros());
    }

    public function test_next_is_now_for_an_empty_list_and_never_before_the_last_item(): void
    {
        $now = self::TEN_OCLOCK;

        $this->assertSame($now, ItemOrder::next(null, $now), 'an empty list starts at now');
        $this->assertSame($now + 5000 + ItemOrder::STEP, ItemOrder::next($now + 5000, $now), 'clock behind the last item: one step after it');
        $this->assertSame($now + ItemOrder::STEP, ItemOrder::next($now, $now), 'clock equal to the last item: one step after it');
        $this->assertSame($now, ItemOrder::next($now - ItemOrder::STEP, $now), 'last item exactly one step behind the clock: now');
        $this->assertSame($now, ItemOrder::next($now - 5000, $now), 'clock ahead of the last item: now');
        $this->assertSame(1000, ItemOrder::STEP);

        // 500 adds in the same microsecond stay exact in JavaScript and strictly increase.
        $position = null;
        for ($i = 0; $i < 500; $i++) {
            $next = ItemOrder::next($position, $now);
            if ($position !== null) {
                $this->assertGreaterThan($position, $next);
            }
            $position = $next;
        }
        $this->assertSame($now + 499 * ItemOrder::STEP, $position);
        $this->assertLessThan(2 ** 53, $position);
    }

    // ---------------------------------------------------------------
    // placeSequence: positions for a whole-list save's sequence
    // ---------------------------------------------------------------

    /** A clock far ahead of every position below, so "now" is never mistaken for a kept value. */
    private const LATER = self::TEN_OCLOCK + 3600 * 1000000;

    public function test_place_sequence_keeps_strictly_increasing_matched_positions_and_writes_nothing(): void
    {
        $sequence = [
            $this->item(self::id('1'), 5000, null),
            $this->item(self::id('2'), null, '2026-12-12 10:00:00'),   // derived ten o'clock
            $this->item(self::id('3'), self::TEN_OCLOCK + 5000, null),
        ];

        $this->assertSame([5000, null, self::TEN_OCLOCK + 5000], ItemOrder::placeSequence($sequence, self::LATER), 'every position kept, a NULL kept as NULL');
    }

    public function test_place_sequence_puts_new_entries_before_the_first_matched_item_one_step_apart(): void
    {
        $first = $this->item(self::id('1'), self::TEN_OCLOCK, null);
        $last = $this->item(self::id('2'), self::TEN_OCLOCK + 50000, null);

        $this->assertSame(
            [self::TEN_OCLOCK - 2000, self::TEN_OCLOCK - 1000, self::TEN_OCLOCK, self::TEN_OCLOCK + 50000],
            ItemOrder::placeSequence([null, null, $first, $last], self::LATER)
        );

        // Before an item without a position: counted from its derived value, which stays NULL.
        $legacy = $this->item(self::id('3'), null, '2026-12-12 10:00:00');
        $this->assertSame([self::TEN_OCLOCK - 1000, null], ItemOrder::placeSequence([null, $legacy], self::LATER));
    }

    public function test_place_sequence_spreads_new_entries_between_two_matched_items(): void
    {
        $a = $this->item(self::id('1'), self::TEN_OCLOCK, null);
        $b = $this->item(self::id('2'), self::TEN_OCLOCK + 10000, null);

        // k_a + floor((k_b - k_a)(j + 1) / (r + 1)) for r = 2.
        $this->assertSame(
            [self::TEN_OCLOCK, self::TEN_OCLOCK + 3333, self::TEN_OCLOCK + 6666, self::TEN_OCLOCK + 10000],
            ItemOrder::placeSequence([$a, null, null, $b], self::LATER)
        );

        // Exactly one more than the run still fits: k_b - k_a = r + 1.
        $c = $this->item(self::id('3'), self::TEN_OCLOCK + 3, null);
        $this->assertSame(
            [self::TEN_OCLOCK, self::TEN_OCLOCK + 1, self::TEN_OCLOCK + 2, self::TEN_OCLOCK + 3],
            ItemOrder::placeSequence([$a, null, null, $c], self::LATER)
        );
    }

    public function test_place_sequence_chains_new_entries_after_the_last_matched_item_as_adds_do(): void
    {
        $last = $this->item(self::id('1'), self::TEN_OCLOCK, null);

        // Clock behind the last item: one step after it, then one step after that.
        $behind = self::TEN_OCLOCK - 60 * 1000000;
        $this->assertSame(
            [self::TEN_OCLOCK, self::TEN_OCLOCK + 1000, self::TEN_OCLOCK + 2000],
            ItemOrder::placeSequence([$last, null, null], $behind)
        );

        // Clock ahead: now, then one step after now.
        $this->assertSame(
            [self::TEN_OCLOCK, self::LATER, self::LATER + 1000],
            ItemOrder::placeSequence([$last, null, null], self::LATER)
        );
    }

    public function test_place_sequence_numbers_entries_from_now_when_no_item_is_matched(): void
    {
        $this->assertSame(
            [self::LATER, self::LATER + 1000, self::LATER + 2000],
            ItemOrder::placeSequence([null, null, null], self::LATER)
        );
        $this->assertSame([], ItemOrder::placeSequence([], self::LATER));
    }

    public function test_place_sequence_renumbers_when_a_run_of_new_entries_does_not_fit(): void
    {
        $a = $this->item(self::id('1'), self::TEN_OCLOCK, null);
        $b = $this->item(self::id('2'), self::TEN_OCLOCK + 2, null);    // k_b - k_a = 2 = r: no room

        $this->assertSame(
            [self::LATER, self::LATER + 1000, self::LATER + 2000, self::LATER + 3000],
            ItemOrder::placeSequence([$a, null, null, $b], self::LATER),
            'every entry renumbered from now'
        );
    }

    public function test_place_sequence_renumbers_a_reorder_and_marks_every_matched_item_whose_position_differs(): void
    {
        $milk = $this->item(self::id('1'), null, '2026-12-12 10:00:00');    // NULL, derived ten o'clock
        $eggs = $this->item(self::id('2'), self::TEN_OCLOCK + 5000, null);
        $bread = $this->item(self::id('3'), self::LATER + 1000, null);      // already holds the value it gets

        $placed = ItemOrder::placeSequence([$eggs, $milk, $bread], self::LATER);

        $this->assertSame([self::LATER, self::LATER + 1000, self::LATER + 2000], $placed);
        // A slot is written when its answer differs from the stored position.
        $this->assertNotSame($eggs->position, $placed[0], 'eggs moved: written');
        $this->assertNotSame($milk->position, $placed[1], 'a NULL position that is renumbered is written');
        $this->assertSame(self::LATER + 2000, $placed[2]);

        // The same three in their order stay as they are.
        $this->assertSame(
            [null, self::TEN_OCLOCK + 5000, self::LATER + 1000],
            ItemOrder::placeSequence([$milk, $eggs, $bread], self::LATER)
        );

        // A renumbered item whose stored position equals its new one is not written.
        $atNow = $this->item(self::id('4'), self::LATER + 1000, null);
        $early = $this->item(self::id('5'), self::TEN_OCLOCK, null);
        $this->assertSame(
            [self::LATER, self::LATER + 1000],
            ItemOrder::placeSequence([$this->item(self::id('6'), self::LATER + 99000, null), $atNow], self::LATER)
        );
        $this->assertSame([self::TEN_OCLOCK, self::LATER + 1000], ItemOrder::placeSequence([$early, $atNow], self::LATER), 'in order: kept');
    }

    public function test_place_sequence_settles_equal_positions_by_id(): void
    {
        $low = $this->item(self::id('1'), self::TEN_OCLOCK, null);
        $high = $this->item(self::id('2'), self::TEN_OCLOCK, null);

        $this->assertSame([self::TEN_OCLOCK, self::TEN_OCLOCK], ItemOrder::placeSequence([$low, $high], self::LATER), 'equal positions in id order: kept');
        $this->assertSame([self::LATER, self::LATER + 1000], ItemOrder::placeSequence([$high, $low], self::LATER), 'equal positions against id order: renumbered');
        $this->assertSame(
            [self::LATER, self::LATER + 1000, self::LATER + 2000],
            ItemOrder::placeSequence([$low, null, $high], self::LATER),
            'no room between two equal positions: renumbered'
        );
    }

    // ---------------------------------------------------------------
    // between, placeFor and respace: where a moved item goes
    // ---------------------------------------------------------------

    /** A base far from zero, so no position below is mistaken for "no time". */
    private const BASE = self::TEN_OCLOCK;

    /** A distinct id for index $i whose byte order follows $i. */
    private static function nth(int $i): string
    {
        return sprintf('%08x-0000-4000-8000-000000000000', $i);
    }

    /**
     * Items with the given positions, in that order, ids following the order.
     *
     * @param list<int|null> $positions
     * @return list<Item>
     */
    private function itemsAt(array $positions, int $from = 1): array
    {
        $items = [];
        foreach (array_values($positions) as $i => $position) {
            $items[] = $this->item(self::nth($from + $i), $position, '2026-12-12 10:00:00');
        }

        return $items;
    }

    /** The item being moved; its own position never counts. */
    private function moved(): Item
    {
        return $this->item('ffffffff-0000-4000-8000-000000000000', self::BASE - 999999, '2026-12-12 10:00:00');
    }

    /** @param list<Item> $items @return list<string> */
    private static function ids(array $items): array
    {
        return array_map(fn (Item $i) => (string) $i->getKey(), $items);
    }

    /**
     * Apply $placed to copies of $others and $moved, sort them as every
     * response does, and assert the order is $others with $moved at index $k;
     * also that every key is one of those items and every position stays
     * exact in JavaScript.
     *
     * @param list<Item> $others
     * @param array<string, int> $placed
     */
    private function assertPlacedInOrder(array $others, int $k, Item $moved, array $placed, string $context): void
    {
        $this->assertArrayHasKey((string) $moved->getKey(), $placed, "{$context}: the moved item is placed");

        $known = array_merge(self::ids($others), [(string) $moved->getKey()]);
        foreach ($placed as $id => $position) {
            $this->assertContains((string) $id, $known, "{$context}: {$id} is an item of the list");
            $this->assertIsInt($position, "{$context}: {$id} gets an integer position");
            $this->assertLessThan(2 ** 53, abs($position), "{$context}: {$id} stays exact in JavaScript");
        }

        $rows = [];
        foreach (array_merge($others, [$moved]) as $item) {
            $copy = clone $item;
            $id = (string) $copy->getKey();
            if (array_key_exists($id, $placed)) {
                $copy->setAttribute('position', $placed[$id]);
            }
            $rows[] = $copy;
        }

        $expected = self::ids($others);
        array_splice($expected, $k, 0, [(string) $moved->getKey()]);
        $this->assertSame($expected, self::ids(ItemOrder::sort($rows)), "{$context}: the order is exactly the one asked for");
    }

    /** @param list<Item> $others @param array<string, int> $placed */
    private function assertNotBothEnds(array $others, array $placed, string $context): void
    {
        if (count($others) < 2) {
            return;
        }
        $first = (string) $others[0]->getKey();
        $last = (string) $others[count($others) - 1]->getKey();
        $this->assertFalse(
            array_key_exists($first, $placed) && array_key_exists($last, $placed),
            "{$context}: the list's first and last items are never both re-placed"
        );
    }

    /**
     * Apply $placed to $others and return the new list order with $moved in
     * it (used to chain moves).
     *
     * @param list<Item> $others
     * @param array<string, int> $placed
     * @return list<Item>
     */
    private static function applied(array $others, Item $moved, array $placed): array
    {
        foreach (array_merge($others, [$moved]) as $item) {
            $id = (string) $item->getKey();
            if (array_key_exists($id, $placed)) {
                $item->setAttribute('position', $placed[$id]);
                $item->syncOriginal();
            }
        }

        return ItemOrder::sort(array_merge($others, [$moved]));
    }

    public function test_between_is_the_midpoint_when_there_are_at_least_two_microseconds(): void
    {
        $this->assertSame(64, ItemOrder::RESPACE_LIMIT);
        $this->assertSame(32, ItemOrder::RESPACE_GAP);

        $this->assertSame(5, ItemOrder::between(0, 10));
        $this->assertSame(1, ItemOrder::between(0, 2), 'exactly two apart: the one value between');
        $this->assertSame(1, ItemOrder::between(0, 3), 'rounded down, still strictly between');
        $this->assertSame(self::BASE + 500, ItemOrder::between(self::BASE, self::BASE + ItemOrder::STEP));
        $this->assertSame(-5, ItemOrder::between(-10, 0), 'negative positions');
        $this->assertSame(-2, ItemOrder::between(-3, 0), 'rounded towards lo, strictly between');

        $this->assertNull(ItemOrder::between(0, 1), 'one apart: no room');
        $this->assertNull(ItemOrder::between(7, 7), 'equal: no room');
        $this->assertNull(ItemOrder::between(9, 3), 'reversed: no room');
    }

    public function test_place_for_first_is_one_step_before_the_first_other_item(): void
    {
        $others = $this->itemsAt([self::BASE, self::BASE + 1000, self::BASE + 2000]);
        $moved = $this->moved();

        $placed = ItemOrder::placeFor($others, 0, $moved, self::LATER);
        $this->assertSame([(string) $moved->getKey() => self::BASE - ItemOrder::STEP], $placed, 'only the moved item');
        $this->assertPlacedInOrder($others, 0, $moved, $placed, 'first');

        // A first item without a position: counted from its derived value, never written.
        $legacy = [$this->item(self::nth(1), null, '2026-12-12 10:00:00'), $this->item(self::nth(2), self::BASE + 5000, null)];
        $placed = ItemOrder::placeFor($legacy, 0, $moved, self::LATER);
        $this->assertSame([(string) $moved->getKey() => self::TEN_OCLOCK - ItemOrder::STEP], $placed);
        $this->assertPlacedInOrder($legacy, 0, $moved, $placed, 'first before a legacy item');
    }

    public function test_place_for_last_is_placed_as_an_add_would_be(): void
    {
        $others = $this->itemsAt([self::BASE, self::BASE + 1000, self::BASE + 2000]);
        $moved = $this->moved();
        $id = (string) $moved->getKey();

        $behind = self::BASE - 60 * 1000000;
        $this->assertSame([$id => self::BASE + 2000 + ItemOrder::STEP], ItemOrder::placeFor($others, 3, $moved, $behind), 'clock behind: one step after the last');
        $this->assertSame([$id => self::BASE + 2000 + ItemOrder::STEP], ItemOrder::placeFor($others, 3, $moved, self::BASE + 2000), 'clock equal: one step after the last');
        $this->assertSame([$id => self::LATER], ItemOrder::placeFor($others, 3, $moved, self::LATER), 'clock ahead: now');
        $this->assertPlacedInOrder($others, 3, $moved, ItemOrder::placeFor($others, 3, $moved, $behind), 'last');

        // A last item without a position: its derived value counts, and it is not written.
        $legacy = [$this->item(self::nth(1), self::BASE - 5000, null), $this->item(self::nth(2), null, '2026-12-12 10:00:00')];
        $this->assertSame([$id => self::TEN_OCLOCK + ItemOrder::STEP], ItemOrder::placeFor($legacy, 2, $moved, $behind));
    }

    public function test_place_for_the_middle_is_the_midpoint_and_writes_only_the_moved_item(): void
    {
        $others = $this->itemsAt([self::BASE, self::BASE + 1000, self::BASE + 2000, self::BASE + 3000]);
        $moved = $this->moved();
        $id = (string) $moved->getKey();

        $placed = ItemOrder::placeFor($others, 2, $moved, self::LATER);
        $this->assertSame([$id => self::BASE + 1500], $placed);
        $this->assertPlacedInOrder($others, 2, $moved, $placed, 'middle');

        $this->assertSame([$id => self::BASE + 500], ItemOrder::placeFor($others, 1, $moved, self::LATER));
        $this->assertSame([$id => self::BASE + 2500], ItemOrder::placeFor($others, 3, $moved, self::LATER));

        // Exactly two apart: the one value between.
        $tight = $this->itemsAt([self::BASE, self::BASE + 2]);
        $this->assertSame([$id => self::BASE + 1], ItemOrder::placeFor($tight, 1, $moved, self::LATER));

        // Neighbours without a position: compared by their derived values, never written.
        $legacy = [
            $this->item(self::nth(1), null, '2026-12-12 10:00:00'),
            $this->item(self::nth(2), null, '2026-12-12 10:00:01'),
        ];
        $placed = ItemOrder::placeFor($legacy, 1, $moved, self::LATER);
        $this->assertSame([$id => self::TEN_OCLOCK + 500000], $placed);
        $this->assertPlacedInOrder($legacy, 1, $moved, $placed, 'between legacy items');

        // A legacy item next to a stored one.
        $mixed = [$this->item(self::nth(1), null, '2026-12-12 10:00:00'), $this->item(self::nth(2), self::TEN_OCLOCK + 10, null)];
        $this->assertSame([$id => self::TEN_OCLOCK + 5], ItemOrder::placeFor($mixed, 1, $moved, self::LATER));
    }

    public function test_place_for_re_spaces_when_the_gap_has_no_room(): void
    {
        $others = $this->itemsAt([self::BASE, self::BASE + 1000, self::BASE + 1001, self::BASE + 2000, self::BASE + 3000]);
        $moved = $this->moved();

        $placed = ItemOrder::placeFor($others, 2, $moved, self::LATER);
        $this->assertSame(ItemOrder::respace($others, 2, $moved), $placed, 'no room: the re-spacing');
        $this->assertCount(2, $placed, 'the moved item and its left neighbour');
        $this->assertPlacedInOrder($others, 2, $moved, $placed, 'no room');
    }

    public function test_respace_rule_one_spreads_a_small_window_evenly(): void
    {
        // One microsecond between index 1 and index 2; one step either side.
        $others = $this->itemsAt([self::BASE, self::BASE + 1000, self::BASE + 1001, self::BASE + 2000, self::BASE + 3000]);
        $moved = $this->moved();

        $placed = ItemOrder::respace($others, 2, $moved);

        // The left neighbour taken in first: bounds BASE and BASE + 1001, two items.
        $this->assertSame([
            self::nth(2)                   => self::BASE + intdiv(1001 * 1, 3),
            (string) $moved->getKey()      => self::BASE + intdiv(1001 * 2, 3),
        ], $placed);
        $this->assertPlacedInOrder($others, 2, $moved, $placed, 'rule 1 (b)');
        $this->assertNotBothEnds($others, $placed, 'rule 1 (b)');
    }

    public function test_respace_handles_neighbours_that_share_a_position(): void
    {
        $others = $this->itemsAt([self::BASE, self::BASE + 1000, self::BASE + 1000, self::BASE + 2000]);
        $moved = $this->moved();

        $placed = ItemOrder::respace($others, 2, $moved);

        $this->assertSame([
            self::nth(2)              => self::BASE + intdiv(1000 * 1, 3),
            (string) $moved->getKey() => self::BASE + intdiv(1000 * 2, 3),
        ], $placed);
        $this->assertPlacedInOrder($others, 2, $moved, $placed, 'equal positions');

        // Through placeFor as well: equal neighbours leave no room.
        $this->assertSame($placed, ItemOrder::placeFor($others, 2, $moved, self::LATER));
    }

    public function test_respace_rule_one_stops_at_the_start_of_the_list_one_step_apart(): void
    {
        // Microseconds apart: no window qualifies before the start is reached.
        $others = $this->itemsAt([self::BASE, self::BASE + 1, self::BASE + 2, self::BASE + 3, self::BASE + 4]);
        $moved = $this->moved();

        $placed = ItemOrder::respace($others, 2, $moved);

        // Left (index 1), right (index 2), left (index 0): the start. Placed
        // one step apart, ending one step before index 3.
        $hi = self::BASE + 3;
        $this->assertSame([
            self::nth(1)              => $hi - 4 * ItemOrder::STEP,
            self::nth(2)              => $hi - 3 * ItemOrder::STEP,
            (string) $moved->getKey() => $hi - 2 * ItemOrder::STEP,
            self::nth(3)              => $hi - 1 * ItemOrder::STEP,
        ], $placed);
        $this->assertPlacedInOrder($others, 2, $moved, $placed, 'rule 1 (a), start');
        $this->assertNotBothEnds($others, $placed, 'rule 1 (a), start');
    }

    public function test_respace_rule_one_stops_at_the_end_of_the_list_one_step_apart(): void
    {
        $others = $this->itemsAt([self::BASE, self::BASE + 1, self::BASE + 2, self::BASE + 3, self::BASE + 4]);
        $moved = $this->moved();

        $placed = ItemOrder::respace($others, 3, $moved);

        // Left (index 2), right (index 3), left (index 1), right (index 4):
        // the end. Placed one step apart, starting one step after index 0.
        $lo = self::BASE;
        $this->assertSame([
            self::nth(2)              => $lo + 1 * ItemOrder::STEP,
            self::nth(3)              => $lo + 2 * ItemOrder::STEP,
            (string) $moved->getKey() => $lo + 3 * ItemOrder::STEP,
            self::nth(4)              => $lo + 4 * ItemOrder::STEP,
            self::nth(5)              => $lo + 5 * ItemOrder::STEP,
        ], $placed);
        $this->assertPlacedInOrder($others, 3, $moved, $placed, 'rule 1 (a), end');
        $this->assertNotBothEnds($others, $placed, 'rule 1 (a), end');
    }

    public function test_ten_midpoint_moves_into_one_gap_of_a_list_made_in_one_request_re_space_a_small_window(): void
    {
        // 30 items exactly one step apart, as a list created in one request.
        $positions = [];
        for ($i = 0; $i < 30; $i++) {
            $positions[] = self::BASE + $i * ItemOrder::STEP;
        }
        $list = $this->itemsAt($positions);
        $anchor = (string) $list[14]->getKey();

        $respaced = 0;
        for ($move = 0; $move < 50; $move++) {
            // A fresh item moved just after the 15th item each time.
            $moved = $this->item(self::nth(1000 + $move), null, '2026-12-12 09:00:00');
            $others = $list;
            $k = array_search($anchor, self::ids($others), true) + 1;

            $lo = ItemOrder::effective($others[$k - 1]);
            $hi = ItemOrder::effective($others[$k]);
            $placed = ItemOrder::placeFor($others, $k, $moved, self::LATER);

            $this->assertPlacedInOrder($others, $k, $moved, $placed, "move {$move}");
            $this->assertNotBothEnds($others, $placed, "move {$move}");
            $this->assertLessThanOrEqual(1 + 64, count($placed), "move {$move}: at most 64 neighbours");
            if ($hi - $lo >= 2) {
                $this->assertCount(1, $placed, "move {$move}: room in the gap, only the moved item");
            } else {
                $respaced++;
                $this->assertLessThan(5, count($placed), "move {$move}: a small window, not a run to an end");
            }

            $list = self::applied($others, $moved, $placed);
        }

        $this->assertGreaterThan(0, $respaced, 'premise: the gap ran out of room');
    }

    public function test_respace_rule_two_takes_a_tight_window_when_no_wide_one_is_near(): void
    {
        // 200 items two microseconds apart, except one microsecond between
        // index 99 and index 100: no window of 64 neighbours spans 32 µs per
        // item, but the first window spans more than one per item.
        $positions = [];
        for ($i = 0; $i < 200; $i++) {
            $positions[] = self::BASE + ($i < 100 ? 2 * $i : 2 * $i - 1);
        }
        $others = $this->itemsAt($positions);
        $moved = $this->moved();

        $placed = ItemOrder::respace($others, 100, $moved);

        // Window: index 99 and the moved item, bounds index 98 and index 100.
        $lo = self::BASE + 196;
        $hi = self::BASE + 199;
        $this->assertSame([
            self::nth(100)            => $lo + intdiv(($hi - $lo) * 1, 3),
            (string) $moved->getKey() => $lo + intdiv(($hi - $lo) * 2, 3),
        ], $placed);
        $this->assertPlacedInOrder($others, 100, $moved, $placed, 'rule 2');
        $this->assertNotBothEnds($others, $placed, 'rule 2');

        // Every gap around the window at least one microsecond.
        $around = [$lo, $placed[self::nth(100)], $placed[(string) $moved->getKey()], $hi];
        for ($i = 1; $i < count($around); $i++) {
            $this->assertGreaterThanOrEqual(1, $around[$i] - $around[$i - 1]);
        }
    }

    public function test_respace_rule_two_never_takes_more_than_sixty_four_neighbours(): void
    {
        // One microsecond between neighbours from index 85 to index 115, ten
        // outside: no window of 64 neighbours spans 32 µs per item, and the
        // first window spanning more than one per item takes 29 neighbours
        // (indexes 85 to 113, bounds index 84 and index 114).
        $positions = [];
        $p = self::BASE;
        for ($i = 0; $i < 200; $i++) {
            $positions[] = $p;
            $p += ($i >= 85 && $i < 115) ? 1 : 10;
        }
        $others = $this->itemsAt($positions);
        $moved = $this->moved();
        $k = 100;
        $this->assertSame(1, ItemOrder::effective($others[$k]) - ItemOrder::effective($others[$k - 1]), 'premise: no room');

        $placed = ItemOrder::respace($others, $k, $moved);

        $this->assertCount(30, $placed, 'the moved item and 29 neighbours');
        $this->assertLessThanOrEqual(1 + 64, count($placed), 'rules 1 and 2: the moved item and at most 64 neighbours');
        $this->assertPlacedInOrder($others, $k, $moved, $placed, 'rule 2, wider window');
        $this->assertNotBothEnds($others, $placed, 'rule 2, wider window');

        // The window is contiguous around the gap.
        $indexes = [];
        foreach (self::ids($others) as $i => $id) {
            if (array_key_exists($id, $placed)) {
                $indexes[] = $i;
            }
        }
        $this->assertSame(range(85, 113), $indexes, 'contiguous neighbours around the gap');

        // Spread evenly between the bounds, every gap at least 1 µs.
        $lo = ItemOrder::effective($others[84]);
        $hi = ItemOrder::effective($others[114]);
        $window = array_slice(self::ids($others), 85, 29);
        array_splice($window, $k - 85, 0, [(string) $moved->getKey()]);
        foreach ($window as $j => $id) {
            $this->assertSame($lo + intdiv(($hi - $lo) * ($j + 1), 31), $placed[$id], "slot {$j}");
        }
    }

    public function test_respace_rule_three_re_places_a_run_at_consecutive_microseconds_once(): void
    {
        // One item a second before, 200 at consecutive microseconds, one a
        // second after.
        $positions = [self::BASE - 1000000];
        for ($i = 0; $i < 200; $i++) {
            $positions[] = self::BASE + $i;
        }
        $positions[] = self::BASE + 199 + 1000000;
        $others = $this->itemsAt($positions);
        $moved = $this->moved();
        $k = 101; // between the run's 100th and 101st item

        $placed = ItemOrder::respace($others, $k, $moved);

        $run = array_slice(self::ids($others), 1, 200);
        $this->assertEqualsCanonicalizing(array_merge($run, [(string) $moved->getKey()]), array_keys($placed), 'exactly the run and the moved item');
        $this->assertPlacedInOrder($others, $k, $moved, $placed, 'rule 3, consecutive microseconds');
        $this->assertNotBothEnds($others, $placed, 'rule 3, consecutive microseconds');

        // Spread evenly between the items outside the run.
        $lo = self::BASE - 1000000;
        $hi = self::BASE + 199 + 1000000;
        $window = array_slice(self::ids($others), 1, 200);
        array_splice($window, $k - 1, 0, [(string) $moved->getKey()]);
        foreach ($window as $j => $id) {
            $this->assertSame($lo + intdiv(($hi - $lo) * ($j + 1), 202), $placed[$id], "slot {$j}");
        }
    }

    public function test_respace_rule_three_re_places_a_run_sharing_one_position(): void
    {
        $positions = [self::BASE - 1000000];
        for ($i = 0; $i < 150; $i++) {
            $positions[] = self::BASE;
        }
        $positions[] = self::BASE + 1000000;
        $others = ItemOrder::sort($this->itemsAt($positions));
        $moved = $this->moved();
        $k = 76;

        $placed = ItemOrder::respace($others, $k, $moved);

        $run = array_slice(self::ids($others), 1, 150);
        $this->assertEqualsCanonicalizing(array_merge($run, [(string) $moved->getKey()]), array_keys($placed), 'exactly the run and the moved item');
        $this->assertPlacedInOrder($others, $k, $moved, $placed, 'rule 3, one shared position');
        $this->assertNotBothEnds($others, $placed, 'rule 3, one shared position');
        $values = array_values($placed);
        $this->assertSame(count($values), count(array_unique($values)), 'no two items share a position afterwards');
    }

    public function test_respace_rule_three_re_places_a_whole_list_sharing_one_position_one_step_apart(): void
    {
        $others = ItemOrder::sort($this->itemsAt(array_fill(0, 100, self::BASE)));
        $moved = $this->moved();
        $k = 50;

        $placed = ItemOrder::respace($others, $k, $moved);

        $this->assertCount(101, $placed, 'the whole list and the moved item');
        $this->assertPlacedInOrder($others, $k, $moved, $placed, 'rule 3, whole list');

        $window = self::ids($others);
        array_splice($window, $k, 0, [(string) $moved->getKey()]);
        foreach ($window as $j => $id) {
            $this->assertSame(self::BASE + $j * ItemOrder::STEP, $placed[$id], "slot {$j}: one step apart from the shared position");
        }

        // The same through placeFor.
        $this->assertSame($placed, ItemOrder::placeFor($others, $k, $moved, self::LATER));
    }

    /** @return \Generator<list<string>> */
    private static function permutations(array $values): \Generator
    {
        if (count($values) <= 1) {
            yield $values;

            return;
        }
        foreach ($values as $i => $value) {
            $rest = $values;
            unset($rest[$i]);
            foreach (self::permutations(array_values($rest)) as $permutation) {
                yield array_merge([$value], $permutation);
            }
        }
    }
}
