<?php

namespace Tests\Feature;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\RecordingMultiChain;
use Tests\TestCase;

/**
 * Moving one item through POST lists/{list_id}/items/{item_id}/move.
 *
 * Every move is checked against the rows before and after it: only the moved
 * item's row is written (its position and updated_at), every other row is
 * byte-identical, exactly one position-only payload is published, and the
 * answer is the whole list in its saved order, as a following GET shows it.
 * A move that would leave the order as it is writes and publishes nothing.
 */
class MoveTest extends TestCase
{
    private const ITEMS = 'clarion_app_lists_items';
    private const LISTS = 'clarion_app_lists_item_lists';

    /** The keys a position-only payload carries, sorted. */
    private const POSITION_ONLY = ['id', 'position', 'updated_at'];

    /** Positions must stay exact as JavaScript numbers. */
    private const SAFE = 9007199254740992;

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
    // helpers
    // ---------------------------------------------------------------

    /**
     * A list created in one request with $names, in that order.
     *
     * @return array{0: string, 1: list<string>} the list id and the item ids in order
     */
    private function makeList(array $names, string $listName = 'Groceries'): array
    {
        $response = $this->postJson($this->api('/lists'), [
            'name'  => $listName,
            'items' => array_map(fn (string $n) => ['name' => $n], $names),
        ]);
        $response->assertStatus(201);

        return [(string) $response->json('id'), array_column($response->json('items'), 'id')];
    }

    /** @return array<string, string> name => id, for lists whose names differ */
    private static function byName(array $names, array $ids): array
    {
        return array_combine($names, $ids);
    }

    private function moveUrl(string $listId, string $itemId): string
    {
        return $this->api("/lists/{$listId}/items/{$itemId}/move");
    }

    /** Every item row, all columns, by id. */
    private function itemRows(): array
    {
        $rows = [];
        foreach (DB::table(self::ITEMS)->orderBy('id')->get() as $row) {
            $rows[$row->id] = (array) $row;
        }

        return $rows;
    }

    private function listRows(): array
    {
        return DB::table(self::LISTS)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }

    /** @return array<string, int> statement kind => count, for statements on the items table */
    private static function itemWrites(array $queries): array
    {
        $counts = ['insert' => 0, 'update' => 0, 'delete' => 0];
        foreach ($queries as $query) {
            $sql = strtolower(ltrim($query['query']));
            foreach (array_keys($counts) as $kind) {
                if (str_starts_with($sql, $kind) && str_contains($sql, self::ITEMS)) {
                    $counts[$kind]++;
                }
            }
        }

        return $counts;
    }

    private static function anyWrite(array $queries): ?string
    {
        foreach ($queries as $query) {
            $sql = strtolower(ltrim($query['query']));
            if (str_starts_with($sql, 'insert') || str_starts_with($sql, 'update') || str_starts_with($sql, 'delete')) {
                return $query['query'];
            }
        }

        return null;
    }

    /**
     * Send one move with the clock a second further on, so any write shows in
     * updated_at. Returns the response, the query log, and the rows before.
     *
     * @return array{0: \Illuminate\Testing\TestResponse, 1: array, 2: array}
     */
    private function sendMove(string $listId, string $itemId, mixed $body): array
    {
        Carbon::setTestNow(Carbon::now()->addSeconds(2));
        $before = $this->itemRows();
        $this->chain->reset();
        DB::flushQueryLog();
        DB::enableQueryLog();

        $response = $this->postJson($this->moveUrl($listId, $itemId), $body);

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        return [$response, $queries, $before];
    }

    /**
     * Move $itemId with $body and assert the move's whole effect: 200 with the
     * list in $expectedIds order, the same as a following GET; only the moved
     * row written (position and updated_at), every other row byte-identical;
     * one position-only payload.
     *
     * @param list<string> $expectedIds
     */
    private function assertMoves(string $listId, string $itemId, mixed $body, array $expectedIds, string $context): void
    {
        $listsBefore = $this->listRows();
        [$response, $queries, $before] = $this->sendMove($listId, $itemId, $body);

        $response->assertStatus(200);
        $this->assertSame($listId, $response->json('id'), "{$context}: the answer is the list");
        $this->assertSame($expectedIds, array_column($response->json('items'), 'id'), "{$context}: the answer's order");

        $shown = $this->getJson($this->api("/lists/{$listId}"));
        $shown->assertOk();
        $this->assertSame($shown->json(), $response->json(), "{$context}: the answer equals a following GET");

        $after = $this->itemRows();
        $this->assertSame(array_keys($before), array_keys($after), "{$context}: no row added or lost");
        foreach ($before as $id => $row) {
            if ($id === $itemId) {
                continue;
            }
            $this->assertSame($row, $after[$id], "{$context}: the row of {$row['name']} is byte-identical");
        }
        foreach (['id', 'item_list_id', 'name', 'created_at', 'deleted_at'] as $column) {
            $this->assertSame($before[$itemId][$column], $after[$itemId][$column], "{$context}: the moved item keeps its {$column}");
        }
        $this->assertNotSame($before[$itemId]['position'], $after[$itemId]['position'], "{$context}: the moved item's position is written");
        $this->assertNotSame($before[$itemId]['updated_at'], $after[$itemId]['updated_at'], "{$context}: the moved item's updated_at is written");
        $this->assertSame($listsBefore, $this->listRows(), "{$context}: the list row is untouched");

        $writes = self::itemWrites($queries);
        $this->assertSame(['insert' => 0, 'update' => 1, 'delete' => 0], $writes, "{$context}: exactly one item row is written");

        $this->assertCount(1, $this->chain->published, "{$context}: exactly one payload is published");
        $payload = $this->chain->published[0]['entry'];
        $this->assertSame(self::ITEMS, $payload['tableName'] ?? null, "{$context}: the payload is an item's");
        $keys = array_keys($payload['tableData']);
        sort($keys);
        $this->assertSame(self::POSITION_ONLY, $keys, "{$context}: the payload carries exactly id, position, updated_at");
        $this->assertSame($itemId, $payload['tableData']['id'], "{$context}: the payload is the moved item's");

        $this->assertPositionsSafe($context);
    }

    /** A move that changes nothing: 200 with the unchanged list, nothing written or published. */
    private function assertNoOp(string $listId, string $itemId, mixed $body, array $expectedIds, string $context): void
    {
        $listsBefore = $this->listRows();
        [$response, $queries, $before] = $this->sendMove($listId, $itemId, $body);

        $response->assertStatus(200);
        $this->assertSame($expectedIds, array_column($response->json('items'), 'id'), "{$context}: the answer is the unchanged order");
        $this->assertNull(self::anyWrite($queries), "{$context}: a write statement ran");
        $this->assertSame($before, $this->itemRows(), "{$context}: every item row is unchanged, updated_at included");
        $this->assertSame($listsBefore, $this->listRows(), "{$context}: the list row is unchanged");
        $this->assertSame([], $this->chain->published, "{$context}: nothing is published");
    }

    private function assertPositionsSafe(string $context): void
    {
        foreach (DB::table(self::ITEMS)->whereNotNull('position')->pluck('position') as $position) {
            $this->assertLessThan(self::SAFE, abs((int) $position), "{$context}: a position stays below 2^53");
        }
    }

    /** @param array<string, string> $ids name => id */
    private static function ids(array $ids, array $names): array
    {
        return array_map(fn (string $n) => $ids[$n], $names);
    }

    // ---------------------------------------------------------------
    // before, after, and what Move up / Move down send
    // ---------------------------------------------------------------

    #[Test]
    public function an_item_moved_before_another_takes_its_place_and_nothing_else_changes(): void
    {
        $names = ['Milk', 'Eggs', 'Bread', 'Butter'];
        [$listId, $ids] = $this->makeList($names);
        $id = self::byName($names, $ids);

        $this->assertMoves($listId, $id['Butter'], ['before' => $id['Eggs']], self::ids($id, ['Milk', 'Butter', 'Eggs', 'Bread']), 'Butter before Eggs');

        // The order is saved: every read in a row answers it.
        $expected = self::ids($id, ['Milk', 'Butter', 'Eggs', 'Bread']);
        for ($i = 1; $i <= 10; $i++) {
            $shown = $this->getJson($this->api("/lists/{$listId}"));
            $shown->assertOk();
            $this->assertSame($expected, array_column($shown->json('items'), 'id'), "read {$i} after the move");
        }
    }

    #[Test]
    public function an_item_moved_after_the_last_item_goes_last(): void
    {
        $names = ['Milk', 'Eggs', 'Bread'];
        [$listId, $ids] = $this->makeList($names);
        $id = self::byName($names, $ids);

        $this->assertMoves($listId, $id['Milk'], ['after' => $id['Bread']], self::ids($id, ['Eggs', 'Bread', 'Milk']), 'Milk after Bread');
    }

    #[Test]
    public function the_bodies_move_up_and_move_down_send_move_one_place(): void
    {
        $names = ['Milk', 'Eggs', 'Bread'];
        [$listId, $ids] = $this->makeList($names);
        $id = self::byName($names, $ids);

        // Move up on Bread: after the item two above it.
        $this->assertMoves($listId, $id['Bread'], ['after' => $id['Milk']], self::ids($id, ['Milk', 'Bread', 'Eggs']), 'Move up on Bread');
        // Move down on Milk: after the item below it.
        $this->assertMoves($listId, $id['Milk'], ['after' => $id['Bread']], self::ids($id, ['Bread', 'Milk', 'Eggs']), 'Move down on Milk');
    }

    // ---------------------------------------------------------------
    // first, last, and in turn
    // ---------------------------------------------------------------

    #[Test]
    public function an_item_moved_to_first_goes_to_the_top(): void
    {
        $names = ['Milk', 'Eggs', 'Bread', 'Butter'];
        [$listId, $ids] = $this->makeList($names);
        $id = self::byName($names, $ids);

        $this->assertMoves($listId, $id['Bread'], ['to' => 'first'], self::ids($id, ['Bread', 'Milk', 'Eggs', 'Butter']), 'Bread to first');
    }

    #[Test]
    public function an_item_moved_to_last_goes_to_the_bottom(): void
    {
        $names = ['Milk', 'Eggs', 'Bread', 'Butter'];
        [$listId, $ids] = $this->makeList($names);
        $id = self::byName($names, $ids);

        $this->assertMoves($listId, $id['Milk'], ['to' => 'last'], self::ids($id, ['Eggs', 'Bread', 'Butter', 'Milk']), 'Milk to last');
    }

    #[Test]
    public function two_moves_in_turn_each_land_where_asked(): void
    {
        $names = ['Milk', 'Eggs', 'Bread', 'Butter'];
        [$listId, $ids] = $this->makeList($names);
        $id = self::byName($names, $ids);

        $this->assertMoves($listId, $id['Butter'], ['after' => $id['Milk']], self::ids($id, ['Milk', 'Butter', 'Eggs', 'Bread']), 'Butter after Milk');
        $this->assertMoves($listId, $id['Milk'], ['before' => $id['Bread']], self::ids($id, ['Butter', 'Eggs', 'Milk', 'Bread']), 'Milk before Bread');
    }

    // ---------------------------------------------------------------
    // a move that leaves the order as it is
    // ---------------------------------------------------------------

    #[Test]
    public function a_move_to_where_the_item_already_is_writes_and_publishes_nothing(): void
    {
        $names = ['Milk', 'Eggs', 'Bread'];
        [$listId, $ids] = $this->makeList($names);
        $id = self::byName($names, $ids);
        $order = self::ids($id, $names);

        $this->assertNoOp($listId, $id['Milk'], ['to' => 'first'], $order, 'the first item to first');
        $this->assertNoOp($listId, $id['Bread'], ['to' => 'last'], $order, 'the last item to last');
        $this->assertNoOp($listId, $id['Milk'], ['before' => $id['Eggs']], $order, 'before the item already after it');
        $this->assertNoOp($listId, $id['Eggs'], ['before' => $id['Bread']], $order, 'before the item already after it (middle)');
        $this->assertNoOp($listId, $id['Eggs'], ['after' => $id['Milk']], $order, 'after the item already before it');
        $this->assertNoOp($listId, $id['Bread'], ['after' => $id['Eggs']], $order, 'after the item already before it (last)');
        $this->assertNoOp($listId, $id['Eggs'], ['before' => $id['Eggs']], $order, 'before itself');
        $this->assertNoOp($listId, $id['Eggs'], ['after' => $id['Eggs']], $order, 'after itself');
    }

    #[Test]
    public function a_move_in_a_one_item_list_writes_and_publishes_nothing(): void
    {
        [$listId, $ids] = $this->makeList(['Milk']);

        foreach ([['to' => 'first'], ['to' => 'last'], ['before' => $ids[0]], ['after' => $ids[0]]] as $body) {
            $this->assertNoOp($listId, $ids[0], $body, $ids, 'one-item list, '.json_encode($body));
        }
    }

    // ---------------------------------------------------------------
    // saved places, and ids rather than names
    // ---------------------------------------------------------------

    #[Test]
    public function a_neighbour_moved_earlier_is_used_at_its_saved_place(): void
    {
        $names = ['Milk', 'Eggs', 'Bread', 'Butter'];
        [$listId, $ids] = $this->makeList($names);
        $id = self::byName($names, $ids);

        $this->assertMoves($listId, $id['Butter'], ['to' => 'first'], self::ids($id, ['Butter', 'Milk', 'Eggs', 'Bread']), 'Butter to first');
        $this->assertMoves($listId, $id['Eggs'], ['after' => $id['Butter']], self::ids($id, ['Butter', 'Eggs', 'Milk', 'Bread']), 'Eggs after the moved Butter');
        $this->assertMoves($listId, $id['Bread'], ['before' => $id['Eggs']], self::ids($id, ['Butter', 'Bread', 'Eggs', 'Milk']), 'Bread before the moved Eggs');
    }

    #[Test]
    public function items_with_the_same_name_are_moved_independently_by_id(): void
    {
        [$listId, $ids] = $this->makeList(['Milk', 'Milk', 'Eggs']);
        [$first, $second, $eggs] = $ids;

        $this->assertMoves($listId, $second, ['to' => 'first'], [$second, $first, $eggs], 'the second Milk to first');
        $this->assertMoves($listId, $first, ['to' => 'last'], [$second, $eggs, $first], 'the other Milk to last');
        $this->assertMoves($listId, $first, ['before' => $second], [$first, $second, $eggs], 'one Milk before the other');
    }

    // ---------------------------------------------------------------
    // items from before positions existed
    // ---------------------------------------------------------------

    #[Test]
    public function a_move_among_items_without_a_position_writes_only_the_moved_item(): void
    {
        [$listId] = $this->makeList([]);

        // Rows as they were stored before positions existed: no position,
        // created a second apart, ids not in creation order.
        $rows = [
            ['id' => 'dddddddd-0000-4000-8000-000000000001', 'name' => 'Oats', 'created_at' => '2026-12-01 09:00:00'],
            ['id' => 'cccccccc-0000-4000-8000-000000000002', 'name' => 'Rice', 'created_at' => '2026-12-01 09:00:01'],
            ['id' => 'bbbbbbbb-0000-4000-8000-000000000003', 'name' => 'Pears', 'created_at' => '2026-12-01 09:00:02'],
            ['id' => 'aaaaaaaa-0000-4000-8000-000000000004', 'name' => 'Apples', 'created_at' => '2026-12-01 09:00:03'],
        ];
        foreach ($rows as $row) {
            DB::table(self::ITEMS)->insert($row + ['item_list_id' => $listId, 'position' => null, 'updated_at' => $row['created_at'], 'deleted_at' => null]);
        }
        [$oats, $rice, $pears, $apples] = array_column($rows, 'id');

        $this->assertMoves($listId, $apples, ['after' => $oats], [$oats, $apples, $rice, $pears], 'Apples between two items without a position');
        $this->assertMoves($listId, $pears, ['to' => 'first'], [$pears, $oats, $apples, $rice], 'Pears to first among items without a position');
        $this->assertMoves($listId, $oats, ['to' => 'last'], [$pears, $apples, $rice, $oats], 'Oats to last after an item without a position');

        $this->assertNull(DB::table(self::ITEMS)->where('id', $rice)->value('position'), 'Rice, never moved, still has no position');
    }

    #[Test]
    public function a_move_to_first_in_a_list_of_current_positions_stays_below_two_to_the_53(): void
    {
        $names = ['Milk', 'Eggs', 'Bread'];
        [$listId, $ids] = $this->makeList($names);
        $id = self::byName($names, $ids);

        $order = self::ids($id, $names);
        for ($i = 0; $i < 20; $i++) {
            $last = array_pop($order);
            array_unshift($order, $last);
            $this->assertMoves($listId, $last, ['to' => 'first'], $order, "the last item to first, round {$i}");
        }
    }

    #[Test]
    public function a_move_of_an_item_in_one_list_leaves_another_list_untouched(): void
    {
        [$listId, $ids] = $this->makeList(['Milk', 'Eggs', 'Bread']);
        $this->makeList(['Nails', 'Screws'], 'Hardware');

        // assertMoves checks every item row of every list.
        $this->assertMoves($listId, $ids[2], ['to' => 'first'], [$ids[2], $ids[0], $ids[1]], 'Bread to first');
    }

    #[Test]
    public function a_list_of_random_ids_keeps_its_order_after_a_move(): void
    {
        $names = [];
        for ($i = 0; $i < 12; $i++) {
            $names[] = 'Item '.Str::random(6);
        }
        [$listId, $ids] = $this->makeList($names);

        $expected = $ids;
        $moved = $expected[9];
        array_splice($expected, 9, 1);
        array_splice($expected, 3, 0, [$moved]);

        $this->assertMoves($listId, $moved, ['after' => $ids[2]], $expected, 'the tenth item after the third');
    }
}
