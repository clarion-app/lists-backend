<?php

namespace Tests\Feature;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\RecordingMultiChain;
use Tests\TestCase;

/**
 * A list of 500 items, created and saved whole as JSON: every id is kept by
 * a reordering save, at most one write per item, and an identical repeat
 * writes nothing.
 */
class LargeListTest extends TestCase
{
    private const ITEMS = 'clarion_app_lists_items';
    private const LISTS = 'clarion_app_lists_item_lists';
    private const SIZE = 500;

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

    private function snapshot(): array
    {
        return [
            'lists' => DB::table(self::LISTS)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            'items' => DB::table(self::ITEMS)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
        ];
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

    #[Test]
    public function a_500_item_list_saved_whole_in_a_new_order_keeps_every_id(): void
    {
        $names = [];
        for ($i = 1; $i <= self::SIZE; $i++) {
            $names[] = sprintf('Item %03d', $i);
        }
        $created = $this->postJson($this->api('/lists'), ['name' => 'Big', 'items' => array_map(fn ($n) => ['name' => $n], $names)]);
        $created->assertStatus(201);
        $listId = (string) $created->json('id');
        $ids = array_column($created->json('items'), 'id');
        $this->assertCount(self::SIZE, $ids);

        // A new order: the second half first, then the first half reversed.
        $order = array_merge(range(250, 499), array_reverse(range(0, 249)));
        $entries = array_map(fn (int $i) => ['id' => $ids[$i], 'name' => $names[$i]], $order);
        $expectedIds = array_map(fn (int $i) => $ids[$i], $order);

        Carbon::setTestNow(Carbon::now()->addSeconds(2));
        $this->chain->reset();
        DB::flushQueryLog();
        DB::enableQueryLog();

        $saved = $this->putJson($this->api("/lists/{$listId}"), ['items' => $entries]);

        $writes = self::itemWrites(DB::getQueryLog());
        DB::disableQueryLog();

        $saved->assertStatus(200);
        $this->assertSame($expectedIds, array_column($saved->json('items'), 'id'), 'every id kept, in the order sent');
        $this->assertSame(0, $writes['insert'], 'no item is created');
        $this->assertSame(0, $writes['delete'], 'no item row is deleted');
        $this->assertLessThanOrEqual(self::SIZE, $writes['update'], 'at most one write per item');
        $this->assertSame(self::SIZE, DB::table(self::ITEMS)->where('item_list_id', $listId)->count(), 'no row added');
        $this->assertSame(0, DB::table(self::ITEMS)->where('item_list_id', $listId)->whereNotNull('deleted_at')->count(), 'nothing removed');

        $shown = $this->getJson($this->api("/lists/{$listId}"));
        $shown->assertOk();
        $this->assertSame($expectedIds, array_column($shown->json('items'), 'id'), 'GET returns all 500 in the order sent');

        // An identical repeat writes nothing.
        $before = $this->snapshot();
        Carbon::setTestNow(Carbon::now()->addSeconds(2));
        $this->chain->reset();
        DB::flushQueryLog();
        DB::enableQueryLog();

        $repeat = $this->putJson($this->api("/lists/{$listId}"), ['items' => $entries]);

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $repeat->assertStatus(200);
        $this->assertNull(self::anyWrite($queries), 'identical repeat: a write statement ran');
        $this->assertSame([], $this->chain->published, 'identical repeat: nothing published');
        $this->assertSame($before, $this->snapshot(), 'identical repeat: every row unchanged, updated_at included');
        $this->assertSame($expectedIds, array_column($repeat->json('items'), 'id'));
    }

    // ---------------------------------------------------------------
    // one move in a 500-item list
    // ---------------------------------------------------------------

    /** @return array{0: string, 1: list<string>} a list of $size items made in one request: its id and the item ids in order */
    private function makeList(int $size, string $name): array
    {
        $items = [];
        for ($i = 1; $i <= $size; $i++) {
            $items[] = ['name' => sprintf('Item %03d', $i)];
        }
        $created = $this->postJson($this->api('/lists'), ['name' => $name, 'items' => $items]);
        $created->assertStatus(201);
        $ids = array_column($created->json('items'), 'id');
        $this->assertCount($size, $ids);

        return [(string) $created->json('id'), $ids];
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

    /**
     * Move $order[$from] so that it lands at index $to, with the body the
     * place calls for, and check its whole effect. Returns the new order and
     * the number of queries the request ran.
     *
     * @param list<string> $order the list's ids in order now
     * @return array{0: list<string>, 1: int}
     */
    private function moveAndCheck(string $listId, array $order, int $from, string $where, string $context): array
    {
        $itemId = $order[$from];
        $others = array_values(array_diff($order, [$itemId]));
        $last = count($others);

        [$body, $at] = match ($where) {
            'first'  => [['to' => 'first'], 0],
            'last'   => [['to' => 'last'], $last],
            'middle' => [['after' => $others[intdiv($last, 2) - 1]], intdiv($last, 2)],
        };
        $expected = $others;
        array_splice($expected, $at, 0, [$itemId]);

        Carbon::setTestNow(Carbon::now()->addSeconds(2));
        $before = $this->itemRows();
        $this->chain->reset();
        DB::flushQueryLog();
        DB::enableQueryLog();

        $response = $this->postJson($this->api("/lists/{$listId}/items/{$itemId}/move"), $body);

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $response->assertStatus(200);
        $this->assertSame($expected, array_column($response->json('items'), 'id'), "{$context}: the answer is the list in its new order");

        $after = $this->itemRows();
        $changed = array_keys(array_filter($after, fn (array $row, string $id) => $row !== ($before[$id] ?? null), ARRAY_FILTER_USE_BOTH));
        $this->assertSame([$itemId], $changed, "{$context}: exactly the moved item's row changed");
        $this->assertSame(array_keys($before), array_keys($after), "{$context}: no row added or lost");

        $this->assertCount(1, $this->chain->published, "{$context}: exactly one payload");
        $keys = array_keys($this->chain->published[0]['entry']['tableData']);
        sort($keys);
        $this->assertSame(['id', 'position', 'updated_at'], $keys, "{$context}: the payload carries exactly id, position, updated_at");
        $this->assertSame($itemId, $this->chain->published[0]['entry']['tableData']['id'], "{$context}: the payload is the moved item's");

        return [$expected, count($queries)];
    }

    public static function moves(): array
    {
        return [
            'the last item to first'   => ['last', 'first'],
            'the first item to last'   => ['first', 'last'],
            'the first item to middle' => ['first', 'middle'],
        ];
    }

    #[Test]
    #[DataProvider('moves')]
    public function a_move_in_a_500_item_list_writes_one_row_with_as_many_queries_as_in_a_3_item_list(string $which, string $where): void
    {
        [$smallId, $small] = $this->makeList(3, 'Small');
        [$bigId, $big] = $this->makeList(self::SIZE, 'Big');

        $from = fn (array $order) => $which === 'last' ? count($order) - 1 : 0;

        [, $smallQueries] = $this->moveAndCheck($smallId, $small, $from($small), $where, "3 items, {$which} to {$where}");
        [, $bigQueries] = $this->moveAndCheck($bigId, $big, $from($big), $where, "500 items, {$which} to {$where}");

        $this->assertSame($smallQueries, $bigQueries, 'the move runs as many queries in a 500-item list as in a 3-item list');
    }
}
