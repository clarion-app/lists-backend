<?php

namespace Tests\Feature;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\RecordingMultiChain;
use Tests\TestCase;

/**
 * Many moves into the same gap, through the route.
 *
 * Every move is checked against the rows before and after it: the answer is
 * exactly the order asked for; a move whose new neighbours had room between
 * them writes only the moved item; when there was no room it writes the
 * moved item and at most 64 nearby items, never every item and never both
 * the list's first and last other item; every write is published as a
 * position-only payload.
 *
 * The one stated exception: a list whose items all share one place (rows
 * from before positions existed, created in the same second) is re-placed
 * whole by the first move into its middle, once.
 */
class RespaceTest extends TestCase
{
    private const ITEMS = 'clarion_app_lists_items';

    /** The keys a position-only payload carries, sorted. */
    private const POSITION_ONLY = ['id', 'position', 'updated_at'];

    /** The most rows an ordinary move writes: the moved item and 64 neighbours. */
    private const MOST_WRITTEN = 65;

    private const SAFE = 9007199254740992;

    private const MOVES = 50;

    private RecordingMultiChain $chain;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-12 10:00:00.000000', 'UTC'));
        $this->chain = $this->enableRecordingBridge();
        $this->signIn();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ---------------------------------------------------------------
    // lists
    // ---------------------------------------------------------------

    /** A list of $size items created in one request (neighbours one step apart). @return array{0: string, 1: list<string>} */
    private function listInOneRequest(int $size): array
    {
        $items = [];
        for ($i = 1; $i <= $size; $i++) {
            $items[] = ['name' => "Item {$i}"];
        }
        $response = $this->postJson($this->api('/lists'), ['name' => "List of {$size}", 'items' => $items]);
        $response->assertStatus(201);

        return [(string) $response->json('id'), array_column($response->json('items'), 'id')];
    }

    /**
     * A list whose rows are inserted directly: $positions[i] for the i-th row
     * (null for a row from before positions existed), every row created at
     * $createdAt, random ids. Returns the list id and the ids in list order as
     * GET answers them.
     *
     * @param list<int|null> $positions
     * @return array{0: string, 1: list<string>}
     */
    private function listOfRows(array $positions, string $createdAt = '2026-12-01 09:00:00'): array
    {
        $response = $this->postJson($this->api('/lists'), ['name' => 'Crafted', 'items' => []]);
        $response->assertStatus(201);
        $listId = (string) $response->json('id');

        $rows = [];
        foreach ($positions as $i => $position) {
            $rows[] = [
                'id'           => (string) Str::uuid(),
                'item_list_id' => $listId,
                'name'         => 'Row '.($i + 1),
                'position'     => $position,
                'created_at'   => $createdAt,
                'updated_at'   => $createdAt,
                'deleted_at'   => null,
            ];
        }
        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table(self::ITEMS)->insert($chunk);
        }

        $shown = $this->getJson($this->api("/lists/{$listId}"));
        $shown->assertOk();

        return [$listId, array_column($shown->json('items'), 'id')];
    }

    // ---------------------------------------------------------------
    // checking one move
    // ---------------------------------------------------------------

    /** @return array<string, array> the list's item rows, all columns, by id */
    private function rows(string $listId): array
    {
        $rows = [];
        foreach (DB::table(self::ITEMS)->where('item_list_id', $listId)->orderBy('id')->get() as $row) {
            $rows[$row->id] = (array) $row;
        }

        return $rows;
    }

    /** A row's place: its stored position, or the second its created_at names, in microseconds. */
    private static function effective(array $row): int
    {
        if ($row['position'] !== null) {
            return (int) $row['position'];
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', (string) $row['created_at'], new \DateTimeZone('UTC'));

        return $date === false ? 0 : $date->getTimestamp() * 1000000;
    }

    /**
     * Move $moverId with $place and check it. $order is the list's order
     * before the move and becomes the order after it.
     *
     * @param list<string> $order
     * @param array{to?: string, before?: string, after?: string} $place
     * @return int the number of rows written
     */
    private function moveAndCheck(string $listId, array &$order, string $moverId, array $place, string $context, bool $wholeListAllowed = false): int
    {
        $others = array_values(array_filter($order, fn (string $id) => $id !== $moverId));
        $n = count($others);
        $k = match (true) {
            isset($place['to'])     => $place['to'] === 'first' ? 0 : $n,
            isset($place['before']) => (int) array_search($place['before'], $others, true),
            isset($place['after'])  => (int) array_search($place['after'], $others, true) + 1,
        };
        $expected = $others;
        array_splice($expected, $k, 0, [$moverId]);
        $this->assertNotSame($order, $expected, "{$context}: premise: the move changes the order");

        $before = $this->rows($listId);
        $hadRoom = $k === 0 || $k === $n
            || self::effective($before[$others[$k]]) - self::effective($before[$others[$k - 1]]) >= 2;

        Carbon::setTestNow(Carbon::now()->addSecond());
        $this->chain->reset();

        $response = $this->postJson($this->api("/lists/{$listId}/items/{$moverId}/move"), $place);

        $response->assertStatus(200);
        $this->assertSame($expected, array_column($response->json('items'), 'id'), "{$context}: the order is exactly the one asked for");

        $after = $this->rows($listId);
        $this->assertSame(array_keys($before), array_keys($after), "{$context}: no row added or lost");
        $written = [];
        foreach ($before as $id => $row) {
            if ($row === $after[$id]) {
                continue;
            }
            $written[] = $id;
            foreach (['id', 'item_list_id', 'name', 'created_at', 'deleted_at'] as $column) {
                $this->assertSame($row[$column], $after[$id][$column], "{$context}: a written row keeps its {$column}");
            }
        }

        $this->assertContains($moverId, $written, "{$context}: the moved item is written");
        if ($hadRoom) {
            $this->assertSame([$moverId], $written, "{$context}: the gap had room, so only the moved item is written");
        }
        if (! $wholeListAllowed) {
            $this->assertLessThanOrEqual(self::MOST_WRITTEN, count($written), "{$context}: at most the moved item and 64 neighbours are written");
            $this->assertLessThan(count($order), count($written), "{$context}: never every item");
            if ($n >= 2) {
                $this->assertFalse(
                    in_array($others[0], $written, true) && in_array($others[$n - 1], $written, true),
                    "{$context}: the first and last other items are never both written"
                );
            }
        }

        $payloadIds = [];
        foreach ($this->chain->published as $published) {
            $payload = $published['entry'];
            $this->assertSame(self::ITEMS, $payload['tableName'] ?? null, "{$context}: only item rows are published");
            $keys = array_keys($payload['tableData']);
            sort($keys);
            $this->assertSame(self::POSITION_ONLY, $keys, "{$context}: every payload is position-only");
            $payloadIds[] = $payload['tableData']['id'];
        }
        $sortedWritten = $written;
        sort($sortedWritten);
        sort($payloadIds);
        $this->assertSame($sortedWritten, $payloadIds, "{$context}: exactly the written rows are published, each once");

        foreach ($after as $row) {
            if ($row['position'] !== null) {
                $this->assertLessThan(self::SAFE, abs((int) $row['position']), "{$context}: positions stay below 2^53");
            }
        }

        $order = $expected;

        return count($written);
    }

    // ---------------------------------------------------------------
    // series of moves into one gap
    // ---------------------------------------------------------------

    /** Two items moved in turn, each {"after": A}: every move lands right after A. */
    private function alternateAfter(string $listId, array $order, string $label, int $moves = self::MOVES): array
    {
        $n = count($order);
        $a = max(0, intdiv($n, 2) - 1);
        $anchor = $order[$a];
        $x = $order[$a + 1];
        $y = $a + 1 === $n - 1 ? $order[0] : $order[$n - 1];

        $counts = [];
        for ($i = 0; $i < $moves; $i++) {
            $rightAfter = $order[array_search($anchor, $order, true) + 1] ?? null;
            $mover = $rightAfter === $x ? $y : $x;
            $counts[] = $this->moveAndCheck($listId, $order, $mover, ['after' => $anchor], "{$label}, move {$i} after A");
        }

        return [$order, $counts];
    }

    /** Two items moved in turn, each {"before": B}: every move lands right before B. */
    private function alternateBefore(string $listId, array $order, string $label): array
    {
        $n = count($order);
        $b = intdiv($n, 2);
        $anchor = $order[$b];
        $x = $order[$b - 1];
        $y = $b - 1 === 0 ? $order[$n - 1] : $order[0];

        $counts = [];
        for ($i = 0; $i < self::MOVES; $i++) {
            $position = array_search($anchor, $order, true);
            $rightBefore = $position > 0 ? $order[$position - 1] : null;
            $mover = $rightBefore === $x ? $y : $x;
            $counts[] = $this->moveAndCheck($listId, $order, $mover, ['before' => $anchor], "{$label}, move {$i} before B");
        }

        return [$order, $counts];
    }

    /** Items not moved before, each moved {"after": A}; once all were moved, the last item is. */
    private function freshAfter(string $listId, array $order, string $label): array
    {
        $n = count($order);
        $anchor = $order[max(0, intdiv($n, 2) - 1)];
        $unmoved = array_values(array_filter($order, fn (string $id) => $id !== $anchor));

        $counts = [];
        for ($i = 0; $i < self::MOVES; $i++) {
            $rightAfter = $order[array_search($anchor, $order, true) + 1] ?? null;
            $mover = null;
            foreach ($unmoved as $j => $candidate) {
                if ($candidate !== $rightAfter) {
                    $mover = $candidate;
                    unset($unmoved[$j]);
                    break;
                }
            }
            if ($mover === null) {
                foreach (array_reverse($order) as $candidate) {
                    if ($candidate !== $anchor && $candidate !== $rightAfter) {
                        $mover = $candidate;
                        break;
                    }
                }
            }
            $counts[] = $this->moveAndCheck($listId, $order, $mover, ['after' => $anchor], "{$label}, move {$i} of a fresh item after A");
        }

        return [$order, $counts];
    }

    /** @return array<string, array{0: string}> */
    public static function series(): array
    {
        return [
            'two items in turn after A'  => ['alternateAfter'],
            'two items in turn before B' => ['alternateBefore'],
            'fresh items after A'        => ['freshAfter'],
        ];
    }

    #[DataProvider('series')]
    #[Test]
    public function fifty_moves_into_one_gap_of_lists_made_in_one_request_stay_bounded(string $series): void
    {
        foreach ([3, 10, 30] as $size) {
            [$listId, $order] = $this->listInOneRequest($size);
            [, $counts] = $this->{$series}($listId, $order, "{$size} items, {$series}");

            $this->assertCount(self::MOVES, $counts);
            if ($size >= 10) {
                $this->assertGreaterThan(1, max($counts), "{$size} items, {$series}: premise: the gap ran out of room at least once");
            }
        }
    }

    #[DataProvider('series')]
    #[Test]
    public function fifty_moves_into_one_gap_of_a_list_one_microsecond_apart_stay_bounded(string $series): void
    {
        $base = 1796115600000000; // 2026-12-01 09:00:00 UTC
        [$listId, $order] = $this->listOfRows(array_map(fn (int $i) => $base + $i, range(0, 29)));

        [, $counts] = $this->{$series}($listId, $order, "30 items 1 µs apart, {$series}");

        $this->assertGreaterThan(1, $counts[0], 'premise: the first move found no room');
    }

    #[Test]
    public function moves_between_neighbours_sharing_one_position_stay_bounded(): void
    {
        $p = 1796115600000000;
        [$listId, $order] = $this->listOfRows([$p, $p + 1000, $p + 1000, $p + 1000, $p + 1000, $p + 2000, $p + 3000, $p + 4000]);

        // Between the second and third items, which share one position.
        $written = $this->moveAndCheck($listId, $order, $order[7], ['after' => $order[1]], 'the last item between two items sharing a position');
        $this->assertGreaterThan(1, $written, 'premise: there was no room between them');

        $written = $this->moveAndCheck($listId, $order, $order[0], ['before' => $order[4]], 'the first item before an item sharing its neighbour\'s position');

        [, $counts] = $this->alternateAfter($listId, $order, 'equal positions', 20);
        $this->assertCount(20, $counts);
    }

    // ---------------------------------------------------------------
    // a list from before positions existed, all created in one second
    // ---------------------------------------------------------------

    #[Test]
    public function a_500_item_list_from_before_positions_is_re_placed_whole_once_then_moves_stay_bounded(): void
    {
        [$listId, $order] = $this->listOfRows(array_fill(0, 500, null));

        $sorted = $order;
        usort($sorted, fn (string $a, string $b) => strcmp($a, $b));
        $this->assertSame($sorted, $order, 'premise: the items share one place, so they are in id order');

        // The first move into the middle: every row once (the stated exception).
        $written = $this->moveAndCheck($listId, $order, $order[9], ['after' => $order[249]], 'the tenth item after the 250th', true);
        $this->assertSame(500, $written, 'the first move into the middle re-places every item once');
        $effective = array_map(fn (array $row) => self::effective($row), $this->rows($listId));
        $this->assertCount(500, array_unique($effective), 'no two items share a place afterwards');
        $this->assertSame(0, DB::table(self::ITEMS)->where('item_list_id', $listId)->whereNull('position')->count(), 'every item has a position');

        // 50 further moves into one gap.
        [$order, $counts] = $this->alternateAfter($listId, $order, '500 re-placed items');
        $this->assertCount(self::MOVES, $counts);

        // 20 moves into other gaps.
        for ($i = 0; $i < 20; $i++) {
            $mover = $order[($i * 37 + 3) % 500];
            $t = ($i * 101 + 50) % 500;
            while ($order[$t] === $mover || ($order[$t + 1] ?? null) === $mover) {
                $t = ($t + 2) % 499;
            }
            $this->moveAndCheck($listId, $order, $mover, ['after' => $order[$t]], "500 re-placed items, move {$i} into another gap");
        }
    }

    #[Test]
    public function a_500_item_list_one_microsecond_apart_is_one_packed_group_re_placed_whole_once_then_moves_stay_bounded(): void
    {
        // No two items share a place, but no window of 64 neighbours leaves a
        // microsecond per item: the whole list is one packed group.
        $base = 1796115600000000;
        [$listId, $order] = $this->listOfRows(array_map(fn (int $i) => $base + $i, range(0, 499)));

        // The first item leaves the others one microsecond apart throughout,
        // so the packed group around the gap is every other item.
        $written = $this->moveAndCheck($listId, $order, $order[0], ['after' => $order[249]], 'the first item after the 250th', true);
        $this->assertSame(499, $written, 'the first move into the middle re-places the whole packed group, here the whole list, once (the first item\'s place is kept as the start, so it is not written)');

        [$order] = $this->alternateAfter($listId, $order, '500 re-placed items', 20);
        for ($i = 0; $i < 10; $i++) {
            $mover = $order[($i * 37 + 3) % 500];
            $t = ($i * 101 + 50) % 500;
            while ($order[$t] === $mover || ($order[$t + 1] ?? null) === $mover) {
                $t = ($t + 2) % 499;
            }
            $this->moveAndCheck($listId, $order, $mover, ['after' => $order[$t]], "500 re-placed items, move {$i} into another gap");
        }
    }

    #[Test]
    public function a_move_to_first_in_a_500_item_list_from_before_positions_writes_one_row(): void
    {
        [$listId, $order] = $this->listOfRows(array_fill(0, 500, null));

        $written = $this->moveAndCheck($listId, $order, $order[300], ['to' => 'first'], 'the 301st item to first');
        $this->assertSame(1, $written);

        $written = $this->moveAndCheck($listId, $order, $order[200], ['to' => 'last'], 'the 201st item to last');
        $this->assertSame(1, $written);
    }
}
