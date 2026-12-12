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
