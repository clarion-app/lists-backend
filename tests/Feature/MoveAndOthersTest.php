<?php

namespace Tests\Feature;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Ramsey\Uuid\Uuid;
use Tests\Support\RecordingMultiChain;
use Tests\Support\TwoNodes;
use Tests\TestCase;

/**
 * The other changes of a list after its items were moved: an add goes last,
 * a rename keeps the place, a clone copies the arranged order and stays
 * independent, a whole-list save sets exactly the sequence it sends, a
 * removal keeps the others' order, and every list shows its saved order.
 *
 * Ids are handed out in descending byte order (the opposite of the order
 * things are created in), so an order that fell back to creation order or to
 * ids instead of the saved places shows every time.
 */
class MoveAndOthersTest extends TestCase
{
    private const ITEMS = 'clarion_app_lists_items';
    private const LISTS = 'clarion_app_lists_item_lists';
    private const POSITION_ONLY = ['id', 'position', 'updated_at'];

    private RecordingMultiChain $chain;

    protected function setUp(): void
    {
        parent::setUp();

        $n = 0;
        Str::createUuidsUsing(function () use (&$n) {
            $n++;

            return Uuid::fromString(sprintf('%08x-0000-4000-8000-000000000000', 0xfffffff0 - $n));
        });

        Carbon::setTestNow(Carbon::parse('2026-12-12 10:00:00.000000', 'UTC'));
        $this->chain = $this->enableRecordingBridge();
        $this->signIn();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Str::createUuidsNormally();
        parent::tearDown();
    }

    // ---------------------------------------------------------------
    // helpers
    // ---------------------------------------------------------------

    /** @return array{0: string, 1: array<string, string>} the list id and name => item id */
    private function makeList(array $names, string $listName = 'Groceries'): array
    {
        $response = $this->postJson($this->api('/lists'), [
            'name'  => $listName,
            'items' => array_map(fn (string $n) => ['name' => $n], $names),
        ]);
        $response->assertStatus(201);

        return [(string) $response->json('id'), array_column($response->json('items'), 'id', 'name')];
    }

    /** Move $itemId with $body, a couple of seconds on; the answer must be $expected (ids in order). */
    private function move(string $listId, string $itemId, array $body, array $expected, string $context): void
    {
        Carbon::setTestNow(Carbon::now()->addSeconds(2));
        $response = $this->postJson($this->api("/lists/{$listId}/items/{$itemId}/move"), $body);
        $response->assertStatus(200);
        $this->assertSame($expected, array_column($response->json('items'), 'id'), "{$context}: the move answers the order asked for");
    }

    /** @return list<array{id: string, name: string}> what GET lists/{id} shows */
    private function shown(string $listId): array
    {
        $response = $this->getJson($this->api("/lists/{$listId}"));
        $response->assertOk();

        return array_map(fn (array $i) => ['id' => $i['id'], 'name' => $i['name']], $response->json('items'));
    }

    /** @return list<string> the ids GET lists/{id} shows, in order */
    private function order(string $listId): array
    {
        return array_column($this->shown($listId), 'id');
    }

    /** @return array<string, array> every item row of the list (removed ones included), all columns, by id */
    private function itemRows(string $listId, ?string $connection = null): array
    {
        $rows = [];
        foreach (DB::connection($connection)->table(self::ITEMS)->where('item_list_id', $listId)->orderBy('id')->get() as $row) {
            $rows[$row->id] = (array) $row;
        }

        return $rows;
    }

    private function listRow(string $listId): array
    {
        return (array) DB::table(self::LISTS)->where('id', $listId)->first();
    }

    /** @param array<string, string> $ids name => id */
    private static function ids(array $ids, array $names): array
    {
        return array_map(fn (string $n) => $ids[$n], $names);
    }

    // ---------------------------------------------------------------
    // add
    // ---------------------------------------------------------------

    #[Test]
    public function an_item_added_after_moves_goes_last(): void
    {
        [$listId, $id] = $this->makeList(['Milk', 'Eggs', 'Bread']);

        $this->move($listId, $id['Bread'], ['to' => 'first'], self::ids($id, ['Bread', 'Milk', 'Eggs']), 'Bread to first');

        Carbon::setTestNow(Carbon::now()->addSeconds(2));
        $added = $this->postJson($this->api("/lists/{$listId}/items"), ['name' => 'Butter']);
        $added->assertStatus(201);
        $id['Butter'] = (string) $added->json('id');

        $this->assertSame(self::ids($id, ['Bread', 'Milk', 'Eggs', 'Butter']), $this->order($listId), 'the added item is last, the moved order kept');
    }

    #[Test]
    public function an_item_added_with_the_clock_behind_the_last_place_still_goes_last(): void
    {
        [$listId, $id] = $this->makeList(['Milk', 'Eggs', 'Bread']);

        // Milk moved to last an hour on: its place is that later time.
        Carbon::setTestNow(Carbon::parse('2026-12-12 11:00:00.000000', 'UTC'));
        $this->move($listId, $id['Milk'], ['to' => 'last'], self::ids($id, ['Eggs', 'Bread', 'Milk']), 'Milk to last');
        $milkPosition = (int) DB::table(self::ITEMS)->where('id', $id['Milk'])->value('position');

        // The clock now reads earlier than Milk's place.
        Carbon::setTestNow(Carbon::parse('2026-12-12 10:30:00.000000', 'UTC'));
        $this->assertLessThan($milkPosition, (int) Carbon::now()->getPreciseTimestamp(6), 'premise: the clock is behind the last place');

        $added = $this->postJson($this->api("/lists/{$listId}/items"), ['name' => 'Butter']);
        $added->assertStatus(201);
        $id['Butter'] = (string) $added->json('id');

        $this->assertSame(self::ids($id, ['Eggs', 'Bread', 'Milk', 'Butter']), $this->order($listId), 'the added item is last');
        $this->assertGreaterThan($milkPosition, (int) DB::table(self::ITEMS)->where('id', $id['Butter'])->value('position'), 'its place is after the moved item');
    }

    // ---------------------------------------------------------------
    // rename
    // ---------------------------------------------------------------

    #[Test]
    public function renaming_a_moved_item_keeps_its_place(): void
    {
        [$listId, $id] = $this->makeList(['Milk', 'Eggs', 'Bread']);

        $this->move($listId, $id['Bread'], ['after' => $id['Milk']], self::ids($id, ['Milk', 'Bread', 'Eggs']), 'Bread after Milk');
        $position = DB::table(self::ITEMS)->where('id', $id['Bread'])->value('position');

        Carbon::setTestNow(Carbon::now()->addSeconds(2));
        $this->patchJson($this->api("/lists/{$listId}/items/{$id['Bread']}"), ['name' => 'Rye bread'])->assertOk();

        $this->assertSame(
            [['id' => $id['Milk'], 'name' => 'Milk'], ['id' => $id['Bread'], 'name' => 'Rye bread'], ['id' => $id['Eggs'], 'name' => 'Eggs']],
            $this->shown($listId),
            'the renamed item stays where it was moved'
        );
        $this->assertSame($position, DB::table(self::ITEMS)->where('id', $id['Bread'])->value('position'), 'its position is unchanged');
    }

    // ---------------------------------------------------------------
    // clone
    // ---------------------------------------------------------------

    /** @return array{0: string, 1: array<string, string>} the clone's id and name => item id */
    private function cloneList(string $listId): array
    {
        Carbon::setTestNow(Carbon::now()->addSeconds(2));
        $response = $this->postJson($this->api("/lists/{$listId}/clone"));
        $response->assertStatus(201);

        return [(string) $response->json('id'), array_column($response->json('items'), 'id', 'name')];
    }

    #[Test]
    public function a_clone_of_a_rearranged_list_has_the_arranged_order_with_new_ids(): void
    {
        [$listId, $id] = $this->makeList(['Milk', 'Eggs', 'Bread']);
        $this->move($listId, $id['Bread'], ['to' => 'first'], self::ids($id, ['Bread', 'Milk', 'Eggs']), 'Bread to first');

        [$cloneId, $cloneIds] = $this->cloneList($listId);

        $shown = $this->shown($cloneId);
        $this->assertSame(['Bread', 'Milk', 'Eggs'], array_column($shown, 'name'), 'the clone has the arranged order');
        $this->assertSame(self::ids($cloneIds, ['Bread', 'Milk', 'Eggs']), array_column($shown, 'id'));
        $this->assertSame([], array_intersect(array_column($shown, 'id'), array_values($id)), 'every item of the clone has a new id');
        $this->assertSame(self::ids($id, ['Bread', 'Milk', 'Eggs']), $this->order($listId), 'the source keeps its order');
    }

    #[Test]
    public function moves_in_a_clone_and_in_its_source_leave_each_other_unchanged(): void
    {
        [$listId, $id] = $this->makeList(['Milk', 'Eggs', 'Bread']);
        $this->move($listId, $id['Bread'], ['to' => 'first'], self::ids($id, ['Bread', 'Milk', 'Eggs']), 'Bread to first');
        [$cloneId, $cloneIds] = $this->cloneList($listId);

        // A move in the clone.
        $sourceRows = $this->itemRows($listId);
        $sourceList = $this->listRow($listId);
        $this->move($cloneId, $cloneIds['Eggs'], ['to' => 'first'], self::ids($cloneIds, ['Eggs', 'Bread', 'Milk']), 'Eggs to first in the clone');
        $this->move($cloneId, $cloneIds['Bread'], ['after' => $cloneIds['Milk']], self::ids($cloneIds, ['Eggs', 'Milk', 'Bread']), 'Bread after Milk in the clone');

        $this->assertSame($sourceRows, $this->itemRows($listId), 'moving in the clone: every item row of the source is unchanged');
        $this->assertSame($sourceList, $this->listRow($listId), 'moving in the clone: the source list row is unchanged');
        $this->assertSame(self::ids($id, ['Bread', 'Milk', 'Eggs']), $this->order($listId), 'moving in the clone: the source shows its order');

        // A move in the source.
        $cloneRows = $this->itemRows($cloneId);
        $cloneList = $this->listRow($cloneId);
        $this->move($listId, $id['Milk'], ['to' => 'first'], self::ids($id, ['Milk', 'Bread', 'Eggs']), 'Milk to first in the source');
        $this->move($listId, $id['Bread'], ['to' => 'last'], self::ids($id, ['Milk', 'Eggs', 'Bread']), 'Bread to last in the source');

        $this->assertSame($cloneRows, $this->itemRows($cloneId), 'moving in the source: every item row of the clone is unchanged');
        $this->assertSame($cloneList, $this->listRow($cloneId), 'moving in the source: the clone list row is unchanged');
        $this->assertSame(self::ids($cloneIds, ['Eggs', 'Milk', 'Bread']), $this->order($cloneId), 'moving in the source: the clone shows its order');
    }

    #[Test]
    public function a_re_spacing_move_in_a_clone_or_its_source_writes_nothing_of_the_other(): void
    {
        // Items packed one microsecond apart, so a move between two of them
        // has no room and re-places nearby items; the clone copies the same
        // positions, so the two lists' items sit at identical places.
        $names = ['Milk', 'Eggs', 'Bread', 'Butter', 'Jam'];
        [$listId, $id] = $this->makeList($names);
        $base = (int) DB::table(self::ITEMS)->where('id', $id['Milk'])->value('position');
        foreach ($names as $i => $name) {
            DB::table(self::ITEMS)->where('id', $id[$name])->update(['position' => $base + $i]);
        }
        [$cloneId, $cloneIds] = $this->cloneList($listId);
        $this->assertSame(
            DB::table(self::ITEMS)->where('item_list_id', $listId)->orderBy('position')->pluck('position')->all(),
            DB::table(self::ITEMS)->where('item_list_id', $cloneId)->orderBy('position')->pluck('position')->all(),
            'premise: the clone has the same positions'
        );

        $sourceRows = $this->itemRows($listId);
        $cloneBefore = $this->itemRows($cloneId);
        $this->move($cloneId, $cloneIds['Jam'], ['after' => $cloneIds['Eggs']], self::ids($cloneIds, ['Milk', 'Eggs', 'Jam', 'Bread', 'Butter']), 'Jam after Eggs in the clone');
        $cloneAfter = $this->itemRows($cloneId);
        $this->assertGreaterThan(1, count(array_filter($cloneAfter, fn (array $row, string $rowId) => $row !== $cloneBefore[$rowId], ARRAY_FILTER_USE_BOTH)), 'premise: the move re-placed neighbours too');
        $this->move($cloneId, $cloneIds['Milk'], ['before' => $cloneIds['Butter']], self::ids($cloneIds, ['Eggs', 'Jam', 'Bread', 'Milk', 'Butter']), 'Milk before Butter in the clone');
        $this->assertSame($sourceRows, $this->itemRows($listId), 're-spacing in the clone: every item row of the source is unchanged');
        $this->assertSame(self::ids($id, $names), $this->order($listId), 're-spacing in the clone: the source keeps its order');

        $cloneRows = $this->itemRows($cloneId);
        $this->move($listId, $id['Jam'], ['after' => $id['Eggs']], self::ids($id, ['Milk', 'Eggs', 'Jam', 'Bread', 'Butter']), 'Jam after Eggs in the source');
        $this->move($listId, $id['Milk'], ['before' => $id['Butter']], self::ids($id, ['Eggs', 'Jam', 'Bread', 'Milk', 'Butter']), 'Milk before Butter in the source');
        $this->assertSame($cloneRows, $this->itemRows($cloneId), 're-spacing in the source: every item row of the clone is unchanged');
        $this->assertSame(self::ids($cloneIds, ['Eggs', 'Jam', 'Bread', 'Milk', 'Butter']), $this->order($cloneId), 're-spacing in the source: the clone keeps its order');
    }

    // ---------------------------------------------------------------
    // whole-list save
    // ---------------------------------------------------------------

    #[Test]
    public function a_whole_list_save_after_moves_sets_exactly_the_sequence_sent(): void
    {
        $names = ['Milk', 'Eggs', 'Bread', 'Butter'];
        [$listId, $id] = $this->makeList($names);
        $this->move($listId, $id['Butter'], ['to' => 'first'], self::ids($id, ['Butter', 'Milk', 'Eggs', 'Bread']), 'Butter to first');
        $this->move($listId, $id['Milk'], ['after' => $id['Bread']], self::ids($id, ['Butter', 'Eggs', 'Bread', 'Milk']), 'Milk after Bread');

        $save = function (array $order, string $context) use ($listId, $id) {
            Carbon::setTestNow(Carbon::now()->addSeconds(2));
            $response = $this->putJson($this->api("/lists/{$listId}"), [
                'items' => array_map(fn (string $n) => ['id' => $id[$n], 'name' => $n], $order),
            ]);
            $response->assertOk();
            $this->assertSame(self::ids($id, $order), array_column($response->json('items'), 'id'), "{$context}: the answer is the sequence sent");
            $this->assertSame(self::ids($id, $order), $this->order($listId), "{$context}: GET shows the sequence sent");
        };

        $save(['Eggs', 'Milk', 'Butter', 'Bread'], 'a new sequence after moves');
        $save($names, 'a save undoing the moves');

        // And moves after the save start from what it saved.
        $this->move($listId, $id['Bread'], ['to' => 'first'], self::ids($id, ['Bread', 'Milk', 'Eggs', 'Butter']), 'Bread to first after the save');
    }

    // ---------------------------------------------------------------
    // every list, and removal
    // ---------------------------------------------------------------

    #[Test]
    public function every_list_shows_its_items_in_their_saved_order_after_moves(): void
    {
        [$groceriesId, $g] = $this->makeList(['Milk', 'Eggs', 'Bread', 'Butter']);
        [$hardwareId, $h] = $this->makeList(['Nails', 'Screws', 'Glue'], 'Hardware');

        $this->move($groceriesId, $g['Butter'], ['after' => $g['Milk']], self::ids($g, ['Milk', 'Butter', 'Eggs', 'Bread']), 'Butter after Milk');
        $this->move($groceriesId, $g['Milk'], ['to' => 'last'], self::ids($g, ['Butter', 'Eggs', 'Bread', 'Milk']), 'Milk to last');
        $this->move($hardwareId, $h['Glue'], ['before' => $h['Nails']], self::ids($h, ['Glue', 'Nails', 'Screws']), 'Glue before Nails');

        $response = $this->getJson($this->api('/lists'));
        $response->assertOk();
        $byList = [];
        foreach ($response->json() as $list) {
            $byList[$list['id']] = array_column($list['items'], 'id');
        }

        $this->assertSame(self::ids($g, ['Butter', 'Eggs', 'Bread', 'Milk']), $byList[$groceriesId] ?? null, 'GET lists: Groceries in its saved order');
        $this->assertSame(self::ids($h, ['Glue', 'Nails', 'Screws']), $byList[$hardwareId] ?? null, 'GET lists: Hardware in its saved order');
    }

    #[Test]
    public function removing_an_item_after_moves_keeps_the_others_in_their_order(): void
    {
        [$listId, $id] = $this->makeList(['Milk', 'Eggs', 'Bread', 'Butter']);
        $this->move($listId, $id['Butter'], ['after' => $id['Milk']], self::ids($id, ['Milk', 'Butter', 'Eggs', 'Bread']), 'Butter after Milk');
        $this->move($listId, $id['Milk'], ['to' => 'last'], self::ids($id, ['Butter', 'Eggs', 'Bread', 'Milk']), 'Milk to last');

        $before = $this->itemRows($listId);
        Carbon::setTestNow(Carbon::now()->addSeconds(2));
        $this->deleteJson($this->api("/lists/{$listId}/items/{$id['Eggs']}"))->assertStatus(204);

        $this->assertSame(self::ids($id, ['Butter', 'Bread', 'Milk']), $this->order($listId), 'the others keep their order');
        $after = $this->itemRows($listId);
        foreach (['Butter', 'Bread', 'Milk'] as $name) {
            $this->assertSame($before[$id[$name]], $after[$id[$name]], "the row of {$name} is unchanged");
        }
        $this->assertNotNull($after[$id['Eggs']]['deleted_at'], 'Eggs is removed');
    }

    // ---------------------------------------------------------------
    // a journey from rows stored before positions existed
    // ---------------------------------------------------------------

    #[Test]
    public function items_from_before_positions_existed_move_among_current_items_and_both_nodes_agree(): void
    {
        $this->chain->reset();
        $nodes = new TwoNodes($this->chain);

        // A list with one current item, made on node A and replayed on both.
        Carbon::setTestNow(Carbon::parse('2026-12-12 08:59:00.000000', 'UTC'));
        [$listId, $flour] = $nodes->onNode('a', function () {
            $list = $this->postJson($this->api('/lists'), ['name' => 'Pantry', 'items' => []]);
            $list->assertStatus(201);
            $listId = (string) $list->json('id');
            $flour = $this->postJson($this->api("/lists/{$listId}/items"), ['name' => 'Flour']);
            $flour->assertStatus(201);

            return [$listId, (string) $flour->json('id')];
        });
        $nodes->replayOnBoth();

        // Three rows as stored before positions existed (no position, all
        // created in the same second, a little ahead of this node's clock, as
        // a peer whose clock ran ahead made them), present on both nodes.
        $legacy = [
            'Oats'  => 'dddddddd-0000-4000-8000-000000000001',
            'Rice'  => 'cccccccc-0000-4000-8000-000000000002',
            'Pears' => 'bbbbbbbb-0000-4000-8000-000000000003',
        ];
        foreach ([TwoNodes::A, TwoNodes::B] as $connection) {
            foreach ($legacy as $name => $legacyId) {
                DB::connection($connection)->table(self::ITEMS)->insert([
                    'id'           => $legacyId,
                    'item_list_id' => $listId,
                    'name'         => $name,
                    'position'     => null,
                    'created_at'   => '2026-12-12 09:00:00',
                    'updated_at'   => '2026-12-12 09:00:00',
                    'deleted_at'   => null,
                ]);
            }
        }

        // Two current items added on A with its clock still behind them.
        $add = function (string $name, string $at) use ($nodes, $listId) {
            Carbon::setTestNow(Carbon::parse($at, 'UTC'));

            return $nodes->onNode('a', fn () => (string) $this->postJson($this->api("/lists/{$listId}/items"), ['name' => $name])->assertStatus(201)->json('id'));
        };
        $id = ['Flour' => $flour] + $legacy;
        $id['Sugar'] = $add('Sugar', '2026-12-12 08:59:10.000000');
        $id['Salt'] = $add('Salt', '2026-12-12 08:59:20.000000');

        // The items without a position sort by id among themselves.
        $start = self::ids($id, ['Flour', 'Pears', 'Rice', 'Oats', 'Sugar', 'Salt']);
        $this->assertSame($start, $nodes->onNode('a', fn () => $this->order($listId)), 'an add goes after the items without a position');

        $moveOnA = function (string $name, array $body, array $expected, bool $room, string $context) use ($nodes, $listId, $id, $legacy) {
            Carbon::setTestNow(Carbon::now()->addSeconds(2));
            $before = $this->itemRows($listId, TwoNodes::A);
            $published = $this->chain->count();

            $response = $nodes->onNode('a', fn () => $this->postJson($this->api("/lists/{$listId}/items/{$id[$name]}/move"), $body));

            $response->assertStatus(200);
            $this->assertSame(self::ids($id, $expected), array_column($response->json('items'), 'id'), "{$context}: the order asked for");

            $after = $this->itemRows($listId, TwoNodes::A);
            $written = array_keys(array_filter($after, fn (array $row, string $rowId) => $row !== $before[$rowId], ARRAY_FILTER_USE_BOTH));
            $this->assertContains($id[$name], $written, "{$context}: the moved item is written");
            if ($room) {
                $this->assertSame([$id[$name]], $written, "{$context}: only the moved item is written");
            } else {
                // Re-placed: only the moved item and the packed items without a
                // position around the gap, never the current neighbours.
                $this->assertSame([], array_diff($written, [$id[$name], ...array_values($legacy)]), "{$context}: only the moved item and the packed run are written");
                $this->assertLessThan(count($after), count($written), "{$context}: not every item is written");
            }
            foreach ($written as $rowId) {
                foreach (['id', 'item_list_id', 'name', 'created_at', 'deleted_at'] as $column) {
                    $this->assertSame($before[$rowId][$column], $after[$rowId][$column], "{$context}: a written row keeps its {$column}");
                }
            }

            $payloads = array_slice($this->chain->published, $published);
            $this->assertCount(count($written), $payloads, "{$context}: one payload per written row");
            foreach ($payloads as $payload) {
                $keys = array_keys($payload['entry']['tableData']);
                sort($keys);
                $this->assertSame(self::POSITION_ONLY, $keys, "{$context}: each payload is position-only");
                $this->assertContains($payload['entry']['tableData']['id'], $written, "{$context}: each payload is a written row's");
            }
        };

        // An item without a position moved between two current items: room.
        $moveOnA('Rice', ['after' => $id['Sugar']], ['Flour', 'Pears', 'Oats', 'Sugar', 'Rice', 'Salt'], true, 'Rice between Sugar and Salt');
        // A current item moved between a current item and one without a
        // position, compared by its derived place: room.
        $moveOnA('Salt', ['before' => $id['Pears']], ['Flour', 'Salt', 'Pears', 'Oats', 'Sugar', 'Rice'], true, 'Salt between Flour and Pears');
        // A current item moved between two items without a position: they
        // share one place, so there is no room between them.
        $moveOnA('Sugar', ['after' => $id['Pears']], ['Flour', 'Salt', 'Pears', 'Sugar', 'Oats', 'Rice'], false, 'Sugar between Pears and Oats');

        $nodes->replayOnBoth();

        $expected = self::ids($id, ['Flour', 'Salt', 'Pears', 'Sugar', 'Oats', 'Rice']);
        $shownA = $nodes->onNode('a', fn () => $this->shown($listId));
        $shownB = $nodes->onNode('b', fn () => $this->shown($listId));
        $this->assertSame($expected, array_column($shownA, 'id'), 'node A shows the moved order');
        $this->assertSame($shownA, $shownB, 'node A and node B show the same ids, names and order');
        $this->assertSame($this->itemRows($listId, TwoNodes::A), $this->itemRows($listId, TwoNodes::B), 'the item rows are byte-identical on both nodes');
    }
}
