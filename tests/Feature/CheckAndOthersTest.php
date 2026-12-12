<?php

namespace Tests\Feature;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\RecordingMultiChain;
use Tests\Support\TwoNodes;
use Tests\TestCase;

/**
 * Check marks survive every other change, through the real routes.
 *
 * With some items checked (each at its own time), a rename, a move (a
 * re-spacing one included), an add, a removal and a whole-list save keep
 * every kept item's stored completion time byte for byte, and its place
 * where the change does not move it. New items, the items of a list created
 * with items, and every copy a clone makes start unchecked; a clone leaves
 * the original's check marks alone, and the two lists are checked
 * independently from then on. Nothing a request sends (done, done_at) ever
 * sets a check mark except the check routes.
 *
 * Rows as earlier code left them (no position, created in one second, no
 * done_at given) read unchecked and can be checked, moved and renamed, and
 * two nodes replaying the chain agree on the outcome.
 */
class CheckAndOthersTest extends TestCase
{
    private const ITEMS = 'clarion_app_lists_items';
    private const LISTS = 'clarion_app_lists_item_lists';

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
     * @return array{0: string, 1: array<string, string>} the list id and name => item id
     */
    private function makeList(array $names, string $listName = 'Groceries'): array
    {
        $response = $this->postJson($this->api('/lists'), [
            'name'  => $listName,
            'items' => array_map(fn (string $n) => ['name' => $n], $names),
        ]);
        $response->assertStatus(201);

        return [(string) $response->json('id'), array_column($response->json('items'), 'id', 'name')];
    }

    /** Move the clock on by $seconds, so any write shows in updated_at and each check has its own time. */
    private static function later(int $seconds = 3): void
    {
        Carbon::setTestNow(Carbon::now()->addSeconds($seconds));
    }

    /** Check $itemId through the route at a time of its own; returns the stored literal. */
    private function check(string $listId, string $itemId): string
    {
        self::later();
        $this->postJson($this->api("/lists/{$listId}/items/{$itemId}/check"))->assertOk();
        $raw = DB::table(self::ITEMS)->where('id', $itemId)->value('done_at');
        $this->assertSame(Carbon::now()->utc()->format('Y-m-d H:i:s'), $raw, 'premise: the check stored this time');

        return $raw;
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

    /** @return array<string, ?string> id => stored done_at, for every item row */
    private function doneAts(): array
    {
        return array_map(fn (array $row) => $row['done_at'], $this->itemRows());
    }

    private static function iso(?string $raw): ?string
    {
        return $raw === null ? null : Carbon::createFromFormat('Y-m-d H:i:s', $raw, 'UTC')->format('Y-m-d\TH:i:s\Z');
    }

    /** What GET lists/{id} answers. */
    private function shown(string $listId): array
    {
        return $this->getJson($this->api("/lists/{$listId}"))->assertOk()->json();
    }

    /**
     * The answer $list shows exactly the items of $expected, in that order,
     * each with the name and done state given (done_at null = not done), and
     * the matching progress.
     *
     * @param list<array{0: string, 1: string, 2: ?string}> $expected [id, name, stored done_at literal or null], in order
     */
    private function assertShows(array $list, array $expected, string $context): void
    {
        $items = $list['items'] ?? [];
        $this->assertSame(array_column($expected, 0), array_column($items, 'id'), "{$context}: the items, in order");
        $this->assertSame(array_column($expected, 1), array_column($items, 'name'), "{$context}: the names");
        foreach ($expected as $i => [, $name, $raw]) {
            $this->assertSame($raw !== null, $items[$i]['done'] ?? 'missing', "{$context}: {$name}'s done state");
            $this->assertArrayHasKey('done_at', $items[$i], "{$context}: {$name} carries done_at");
            $this->assertSame(self::iso($raw), $items[$i]['done_at'], "{$context}: {$name}'s completion time");
        }
        $done = count(array_filter($expected, fn (array $e) => $e[2] !== null));
        $this->assertSame(['done' => $done, 'total' => count($expected)], $list['progress'] ?? null, "{$context}: progress");
    }

    /** Every row except $except's is byte-identical (all columns) to $before. */
    private function assertOthersUnchanged(array $before, array $except, string $context): void
    {
        $after = $this->itemRows();
        foreach ($before as $id => $row) {
            if (in_array($id, $except, true)) {
                continue;
            }
            $this->assertSame($row, $after[$id] ?? null, "{$context}: item {$row['name']}'s row is byte-identical");
        }
    }

    // ---------------------------------------------------------------
    // rename
    // ---------------------------------------------------------------

    #[Test]
    public function a_renamed_checked_item_stays_checked_with_the_same_time_in_the_same_place(): void
    {
        [$listId, $ids] = $this->makeList(['Milk', 'Eggs', 'Bread']);
        $milk = $this->check($listId, $ids['Milk']);
        $bread = $this->check($listId, $ids['Bread']);
        $before = $this->itemRows();

        self::later();
        $response = $this->patchJson($this->api("/lists/{$listId}/items/{$ids['Milk']}"), ['name' => 'Whole milk']);
        $response->assertOk();
        $this->assertTrue($response->json('done'), 'the rename answers the item done');
        $this->assertSame(self::iso($milk), $response->json('done_at'), 'the rename answers the same completion time');

        $row = $this->itemRows()[$ids['Milk']];
        $this->assertSame($milk, $row['done_at'], 'the stored completion time is byte-identical');
        $this->assertSame($before[$ids['Milk']]['position'], $row['position'], 'the item keeps its place');
        $this->assertSame('Whole milk', $row['name']);
        $this->assertOthersUnchanged($before, [$ids['Milk']], 'rename of a checked item');

        // An unchecked item renamed stays unchecked.
        self::later();
        $this->patchJson($this->api("/lists/{$listId}/items/{$ids['Eggs']}"), ['name' => 'Brown eggs'])->assertOk();

        $this->assertShows($this->shown($listId), [
            [$ids['Milk'], 'Whole milk', $milk],
            [$ids['Eggs'], 'Brown eggs', null],
            [$ids['Bread'], 'Bread', $bread],
        ], 'after both renames');
    }

    // ---------------------------------------------------------------
    // move
    // ---------------------------------------------------------------

    #[Test]
    public function a_moved_checked_or_unchecked_item_keeps_its_state_and_time(): void
    {
        [$listId, $ids] = $this->makeList(['Milk', 'Eggs', 'Bread', 'Butter']);
        $milk = $this->check($listId, $ids['Milk']);
        $bread = $this->check($listId, $ids['Bread']);
        $doneBefore = $this->doneAts();

        // The checked Bread to first.
        self::later();
        $before = $this->itemRows();
        $response = $this->postJson($this->api("/lists/{$listId}/items/{$ids['Bread']}/move"), ['to' => 'first']);
        $response->assertOk();
        $this->assertShows($response->json(), [
            [$ids['Bread'], 'Bread', $bread],
            [$ids['Milk'], 'Milk', $milk],
            [$ids['Eggs'], 'Eggs', null],
            [$ids['Butter'], 'Butter', null],
        ], 'Bread (checked) to first');
        $this->assertOthersUnchanged($before, [$ids['Bread']], 'Bread to first');

        // The unchecked Eggs to first.
        self::later();
        $before = $this->itemRows();
        $response = $this->postJson($this->api("/lists/{$listId}/items/{$ids['Eggs']}/move"), ['to' => 'first']);
        $response->assertOk();
        $this->assertShows($response->json(), [
            [$ids['Eggs'], 'Eggs', null],
            [$ids['Bread'], 'Bread', $bread],
            [$ids['Milk'], 'Milk', $milk],
            [$ids['Butter'], 'Butter', null],
        ], 'Eggs (unchecked) to first');
        $this->assertOthersUnchanged($before, [$ids['Eggs']], 'Eggs to first');

        $this->assertSame($doneBefore, $this->doneAts(), 'every stored completion time is byte-identical after both moves');
        $this->assertEquals($this->shown($listId), $response->json(), 'the answer equals a following GET');
    }

    #[Test]
    public function a_move_that_re_spaces_checked_neighbours_keeps_their_check_marks(): void
    {
        $listId = (string) $this->postJson($this->api('/lists'), ['name' => 'Crafted', 'items' => []])
            ->assertStatus(201)->json('id');

        // Rows as a list with no room left leaves them: the second and third
        // share one place, so nothing fits between them.
        $p = 1796115600000000;
        foreach ([$p, $p + 1000, $p + 1000, $p + 2000, $p + 3000] as $i => $position) {
            DB::table(self::ITEMS)->insert([
                'id'           => (string) Str::uuid(),
                'item_list_id' => $listId,
                'name'         => 'Row '.($i + 1),
                'position'     => $position,
                'created_at'   => '2026-12-01 09:00:00',
                'updated_at'   => '2026-12-01 09:00:00',
                'deleted_at'   => null,
            ]);
        }
        $order = array_column($this->shown($listId)['items'], 'id');
        $mover = $order[4];

        // Every item but the mover checked, each at its own time.
        $times = [];
        foreach (array_slice($order, 0, 4) as $id) {
            $times[$id] = $this->check($listId, $id);
        }
        $before = $this->itemRows();

        self::later();
        $response = $this->postJson($this->api("/lists/{$listId}/items/{$mover}/move"), ['after' => $order[1]]);
        $response->assertOk();

        $after = $this->itemRows();
        $replaced = array_values(array_filter(
            array_keys($before),
            fn (string $id) => $id !== $mover && $before[$id]['position'] !== $after[$id]['position']
        ));
        $this->assertNotEmpty($replaced, 'premise: the move re-placed checked neighbours');

        foreach ($times as $id => $raw) {
            $this->assertSame($raw, $after[$id]['done_at'], "{$before[$id]['name']}: the stored completion time is byte-identical");
        }
        $this->assertNull($after[$mover]['done_at'], 'the moved item is still unchecked');

        $expected = [$order[0], $order[1], $mover, $order[2], $order[3]];
        $this->assertShows($response->json(), array_map(
            fn (string $id) => [$id, $before[$id]['name'], $times[$id] ?? null],
            $expected
        ), 'after the re-spacing move');
    }

    // ---------------------------------------------------------------
    // changes of other items
    // ---------------------------------------------------------------

    #[Test]
    public function adding_renaming_moving_or_removing_another_item_leaves_every_other_item_as_it_was(): void
    {
        [$listId, $ids] = $this->makeList(['Milk', 'Eggs', 'Bread', 'Butter']);
        $milk = $this->check($listId, $ids['Milk']);
        $bread = $this->check($listId, $ids['Bread']);

        // An add: the new item is unchecked.
        self::later();
        $before = $this->itemRows();
        $added = $this->postJson($this->api("/lists/{$listId}/items"), ['name' => 'Jam']);
        $added->assertStatus(201);
        $jam = (string) $added->json('id');
        $this->assertFalse($added->json('done'), 'the added item is answered unchecked');
        $this->assertArrayHasKey('done_at', $added->json());
        $this->assertNull($added->json('done_at'), 'the added item has no completion time');
        $this->assertNull($this->itemRows()[$jam]['done_at'], 'the added row has no completion time');
        $this->assertOthersUnchanged($before, [$jam], 'add');

        // A rename of another item.
        self::later();
        $before = $this->itemRows();
        $this->patchJson($this->api("/lists/{$listId}/items/{$ids['Eggs']}"), ['name' => 'Brown eggs'])->assertOk();
        $this->assertOthersUnchanged($before, [$ids['Eggs']], 'rename of another item');

        // A move of another item.
        self::later();
        $before = $this->itemRows();
        $this->postJson($this->api("/lists/{$listId}/items/{$ids['Butter']}/move"), ['to' => 'first'])->assertOk();
        $this->assertOthersUnchanged($before, [$ids['Butter']], 'move of another item');

        // A removal of another item.
        self::later();
        $before = $this->itemRows();
        $this->deleteJson($this->api("/lists/{$listId}/items/{$ids['Eggs']}"))->assertStatus(204);
        $this->assertOthersUnchanged($before, [$ids['Eggs']], 'removal of another item');

        $this->assertShows($this->shown($listId), [
            [$ids['Butter'], 'Butter', null],
            [$ids['Milk'], 'Milk', $milk],
            [$ids['Bread'], 'Bread', $bread],
            [$jam, 'Jam', null],
        ], 'after the add, rename, move and removal');
    }

    // ---------------------------------------------------------------
    // whole-list save
    // ---------------------------------------------------------------

    #[Test]
    public function a_whole_list_save_keeps_kept_items_check_marks_adds_new_entries_unchecked_and_sets_nothing_from_what_it_sends(): void
    {
        [$listId, $ids] = $this->makeList(['Milk', 'Eggs', 'Bread', 'Butter', 'Jam']);
        $milk = $this->check($listId, $ids['Milk']);
        $bread = $this->check($listId, $ids['Bread']);
        $jam = $this->check($listId, $ids['Jam']);

        self::later();
        $response = $this->putJson($this->api("/lists/{$listId}"), ['items' => [
            // Kept by id, sent back as not done: stays checked.
            ['id' => $ids['Jam'], 'name' => 'Jam', 'done' => false, 'done_at' => null],
            // Kept by name.
            ['name' => 'Bread'],
            // Kept by id and renamed.
            ['id' => $ids['Milk'], 'name' => 'Whole milk'],
            // Kept by id, sent as done: stays unchecked.
            ['id' => $ids['Eggs'], 'name' => 'Eggs', 'done' => true, 'done_at' => '2000-01-01T00:00:00Z'],
            // New entries, one of them sent as done: both unchecked.
            ['name' => 'Cheese', 'done' => true, 'done_at' => '2000-01-01T00:00:00Z'],
            ['name' => 'Honey'],
            // Butter is not sent: removed.
        ]]);
        $response->assertOk();

        $items = array_column($response->json('items'), 'id', 'name');
        $expected = [
            [$ids['Jam'], 'Jam', $jam],
            [$ids['Bread'], 'Bread', $bread],
            [$ids['Milk'], 'Whole milk', $milk],
            [$ids['Eggs'], 'Eggs', null],
            [$items['Cheese'] ?? 'missing', 'Cheese', null],
            [$items['Honey'] ?? 'missing', 'Honey', null],
        ];
        $this->assertShows($response->json(), $expected, 'the save\'s answer');
        $this->assertShows($this->shown($listId), $expected, 'GET after the save');

        $rows = $this->itemRows();
        $this->assertSame($jam, $rows[$ids['Jam']]['done_at'], 'Jam: byte-identical');
        $this->assertSame($bread, $rows[$ids['Bread']]['done_at'], 'Bread: byte-identical');
        $this->assertSame($milk, $rows[$ids['Milk']]['done_at'], 'Milk: byte-identical');
        $this->assertNull($rows[$ids['Eggs']]['done_at'], 'Eggs: still no completion time');
        $this->assertNull($rows[$items['Cheese']]['done_at'], 'Cheese: no completion time');
        $this->assertNull($rows[$items['Honey']]['done_at'], 'Honey: no completion time');
        $this->assertNotNull($rows[$ids['Butter']]['deleted_at'], 'Butter is removed');
    }

    #[Test]
    public function an_answer_sent_back_as_is_in_a_new_order_keeps_every_check_mark(): void
    {
        [$listId, $ids] = $this->makeList(['Milk', 'Eggs', 'Bread']);
        $milk = $this->check($listId, $ids['Milk']);
        $bread = $this->check($listId, $ids['Bread']);
        $doneBefore = $this->doneAts();

        // The items exactly as answered (done, done_at and every column), reversed.
        $answered = array_reverse($this->shown($listId)['items']);

        self::later();
        $this->patchJson($this->api("/lists/{$listId}"), ['items' => $answered])->assertOk();

        $this->assertSame($doneBefore, $this->doneAts(), 'every stored completion time is byte-identical');
        $this->assertShows($this->shown($listId), [
            [$ids['Bread'], 'Bread', $bread],
            [$ids['Eggs'], 'Eggs', null],
            [$ids['Milk'], 'Milk', $milk],
        ], 'after the answer is saved back in a new order');
    }

    // ---------------------------------------------------------------
    // create with items, clone
    // ---------------------------------------------------------------

    #[Test]
    public function a_list_created_with_items_has_every_item_unchecked_whatever_the_entries_say(): void
    {
        $response = $this->postJson($this->api('/lists'), ['name' => 'Groceries', 'items' => [
            ['name' => 'Milk', 'done' => true, 'done_at' => '2000-01-01T00:00:00Z'],
            ['name' => 'Eggs', 'done_at' => '2000-01-01 00:00:00'],
            ['name' => 'Bread'],
        ]]);
        $response->assertStatus(201);
        $listId = (string) $response->json('id');
        $ids = array_column($response->json('items'), 'id');

        $expected = [[$ids[0], 'Milk', null], [$ids[1], 'Eggs', null], [$ids[2], 'Bread', null]];
        $this->assertShows($response->json(), $expected, 'the create\'s answer');
        $this->assertShows($this->shown($listId), $expected, 'GET after the create');
        foreach ($ids as $id) {
            $this->assertNull($this->itemRows()[$id]['done_at'], 'no created row has a completion time');
        }
    }

    #[Test]
    public function a_clone_has_every_item_unchecked_and_each_list_is_checked_on_its_own(): void
    {
        [$sourceId, $ids] = $this->makeList(['Milk', 'Eggs', 'Bread']);
        $this->check($sourceId, $ids['Milk']);
        $bread = $this->check($sourceId, $ids['Bread']);
        $sourceRows = fn () => array_filter($this->itemRows(), fn (array $r) => $r['item_list_id'] === $sourceId);
        $before = $sourceRows();

        self::later();
        $response = $this->postJson($this->api("/lists/{$sourceId}/clone"));
        $response->assertStatus(201);
        $cloneId = (string) $response->json('id');
        $copies = array_column($response->json('items'), 'id');

        $this->assertShows($response->json(), [
            [$copies[0] ?? 'missing', 'Milk', null],
            [$copies[1] ?? 'missing', 'Eggs', null],
            [$copies[2] ?? 'missing', 'Bread', null],
        ], 'the clone\'s answer');
        $cloneRows = fn () => array_filter($this->itemRows(), fn (array $r) => $r['item_list_id'] === $cloneId);
        foreach ($cloneRows() as $row) {
            $this->assertNull($row['done_at'], "the copy of {$row['name']} has no completion time");
        }
        $this->assertSame($before, $sourceRows(), 'the original\'s rows are byte-identical');

        // A check in the clone leaves the original alone.
        $this->check($cloneId, $copies[1]);
        $this->assertSame($before, $sourceRows(), 'a check in the clone: the original\'s rows are byte-identical');

        // An uncheck in the original leaves the clone alone.
        $clone = $cloneRows();
        self::later();
        $this->postJson($this->api("/lists/{$sourceId}/items/{$ids['Milk']}/uncheck"))->assertOk();
        $this->assertSame($clone, $cloneRows(), 'an uncheck in the original: the clone\'s rows are byte-identical');

        $this->assertShows($this->shown($sourceId), [
            [$ids['Milk'], 'Milk', null],
            [$ids['Eggs'], 'Eggs', null],
            [$ids['Bread'], 'Bread', $bread],
        ], 'the original');
        $this->assertShows($this->shown($cloneId), [
            [$copies[0], 'Milk', null],
            [$copies[1], 'Eggs', $clone[$copies[1]]['done_at']],
            [$copies[2], 'Bread', null],
        ], 'the clone');
    }

    // ---------------------------------------------------------------
    // a journey from rows as earlier code left them
    // ---------------------------------------------------------------

    #[Test]
    public function rows_left_by_earlier_code_read_unchecked_can_be_checked_moved_and_renamed_and_both_nodes_agree(): void
    {
        $nodes = new TwoNodes($this->chain);
        $clocks = ['a' => Carbon::parse('2026-12-12 10:00:00', 'UTC'), 'b' => Carbon::parse('2026-12-12 11:00:07', 'UTC')];
        $on = function (string $node, callable $fn) use ($nodes, &$clocks) {
            $clocks[$node] = $clocks[$node]->copy()->addSeconds(10);
            Carbon::setTestNow($clocks[$node]);

            return $nodes->onNode($node, $fn);
        };

        // Items created through the routes on A, replayed on both.
        [$listId, $routeIds] = $on('a', function () {
            $response = $this->postJson($this->api('/lists'), ['name' => 'Groceries', 'items' => [['name' => 'Tea'], ['name' => 'Coffee']]]);
            $response->assertStatus(201);

            return [(string) $response->json('id'), array_column($response->json('items'), 'id', 'name')];
        });
        $nodes->replayOnBoth();

        // Rows as earlier code left them on every node: no position, all
        // created in the same second, no done_at given.
        $legacy = [
            'Old milk'  => '10000000-0000-4000-8000-000000000000',
            'Old eggs'  => '20000000-0000-4000-8000-000000000000',
            'Old bread' => '30000000-0000-4000-8000-000000000000',
        ];
        foreach ([TwoNodes::A, TwoNodes::B] as $connection) {
            foreach ($legacy as $name => $id) {
                DB::connection($connection)->table(self::ITEMS)->insert([
                    'id'           => $id,
                    'item_list_id' => $listId,
                    'name'         => $name,
                    'created_at'   => '2026-12-01 09:00:00',
                    'updated_at'   => '2026-12-01 09:00:00',
                ]);
            }
        }

        $shownOn = fn (string $node) => $nodes->onNode($node, fn () => $this->getJson($this->api("/lists/{$listId}"))->assertOk()->json());

        foreach (['a', 'b'] as $node) {
            $this->assertShows($shownOn($node), [
                [$legacy['Old milk'], 'Old milk', null],
                [$legacy['Old eggs'], 'Old eggs', null],
                [$legacy['Old bread'], 'Old bread', null],
                [$routeIds['Tea'], 'Tea', null],
                [$routeIds['Coffee'], 'Coffee', null],
            ], "node {$node} before any change: earlier rows read unchecked, in their order");
        }

        // B checks Old eggs; A, not yet having seen it, checks Old milk,
        // moves it to last and renames Old eggs.
        $eggsTime = $on('b', function () use ($listId, $legacy) {
            $this->postJson($this->api("/lists/{$listId}/items/{$legacy['Old eggs']}/check"))->assertOk();

            return Carbon::now()->utc()->format('Y-m-d H:i:s');
        });
        $milkTime = $on('a', function () use ($listId, $legacy) {
            $response = $this->postJson($this->api("/lists/{$listId}/items/{$legacy['Old milk']}/check"));
            $response->assertOk();
            $this->assertTrue(self::itemIn($response->json(), $legacy['Old milk'])['done'] ?? null, 'an earlier row is checked through the route');

            return Carbon::now()->utc()->format('Y-m-d H:i:s');
        });
        $on('a', fn () => $this->postJson($this->api("/lists/{$listId}/items/{$legacy['Old milk']}/move"), ['to' => 'last'])->assertOk());
        $on('a', fn () => $this->patchJson($this->api("/lists/{$listId}/items/{$legacy['Old eggs']}"), ['name' => 'Brown eggs'])->assertOk());

        $nodes->replayOnBoth();

        $expected = [
            [$legacy['Old eggs'], 'Brown eggs', $eggsTime],
            [$legacy['Old bread'], 'Old bread', null],
            [$routeIds['Tea'], 'Tea', null],
            [$routeIds['Coffee'], 'Coffee', null],
            [$legacy['Old milk'], 'Old milk', $milkTime],
        ];
        $a = $shownOn('a');
        $b = $shownOn('b');
        $this->assertShows($a, $expected, 'node A after the replay');
        $this->assertShows($b, $expected, 'node B after the replay');
        $rowsOn = fn (string $connection) => DB::connection($connection)->table(self::ITEMS)
            ->where('item_list_id', $listId)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        $this->assertSame($rowsOn(TwoNodes::A), $rowsOn(TwoNodes::B), 'the item rows are byte-identical on both nodes');
    }

    private static function itemIn(array $list, string $itemId): array
    {
        foreach ($list['items'] ?? [] as $item) {
            if (($item['id'] ?? null) === $itemId) {
                return $item;
            }
        }

        return [];
    }
}
