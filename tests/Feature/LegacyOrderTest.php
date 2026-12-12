<?php

namespace Tests\Feature;

use ClarionApp\ListsBackend\Models\Item;
use ClarionApp\ListsBackend\Models\ItemList;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\RecordingMultiChain;
use Tests\Support\ReplicatesRows;
use Tests\Support\TwoNodes;
use Tests\TestCase;

/**
 * Items that have no position (created before positions existed, or by older
 * code on a peer) follow the order they were created in: the second their
 * created_at names, read as UTC; items of the same second by id in byte
 * order; an item without created_at first. Reading writes nothing.
 *
 * The journey at the end starts from the state the old whole-list save
 * really leaves on a peer, built by replaying what old code published
 * through the real datastream:new-block.
 */
class LegacyOrderTest extends TestCase
{
    private const ITEMS = 'clarion_app_lists_items';
    private const LISTS = 'clarion_app_lists_item_lists';

    private ?string $previousTimezone = null;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-12 10:00:00.000000', 'UTC'));
        $this->signIn();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        if ($this->previousTimezone !== null) {
            date_default_timezone_set($this->previousTimezone);
        }
        parent::tearDown();
    }

    // ---------------------------------------------------------------
    // helpers
    // ---------------------------------------------------------------

    private function makeList(string $name = 'Groceries'): string
    {
        $response = $this->postJson($this->api('/lists'), ['name' => $name]);
        $response->assertStatus(201);

        return (string) $response->json('id');
    }

    /** One item row as the table already holds it from before the upgrade. */
    private function insertRow(string $listId, string $id, string $name, ?string $createdAt, ?int $position = null): void
    {
        DB::table(self::ITEMS)->insert([
            'id'           => $id,
            'item_list_id' => $listId,
            'name'         => $name,
            'position'     => $position,
            'created_at'   => $createdAt,
            'updated_at'   => $createdAt,
            'deleted_at'   => null,
        ]);
    }

    /** @return list<string> the names GET lists/{id} answers, in the answer's order */
    private function shownNames(string $listId): array
    {
        $response = $this->getJson($this->api("/lists/{$listId}"));
        $response->assertOk();

        return array_column($response->json('items'), 'name');
    }

    /** @return list<string> the names GET lists answers for this list */
    private function shownNamesInIndex(string $listId): array
    {
        $response = $this->getJson($this->api('/lists'));
        $response->assertOk();
        $list = collect($response->json())->firstWhere('id', $listId);
        $this->assertNotNull($list);

        return array_column($list['items'], 'name');
    }

    private function snapshot(): array
    {
        return [
            'lists' => DB::table(self::LISTS)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            'items' => DB::table(self::ITEMS)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
        ];
    }

    private function assertNoWriteStatement(array $queries, string $context): void
    {
        foreach ($queries as $query) {
            $sql = strtolower(ltrim($query['query']));
            $this->assertFalse(
                str_starts_with($sql, 'insert') || str_starts_with($sql, 'update') || str_starts_with($sql, 'delete'),
                "{$context}: a write statement ran: {$query['query']}"
            );
        }
    }

    /**
     * A list of pre-upgrade rows written into the table out of creation
     * order. Creation order is: Undated (no created_at), then Oats, then
     * Apples and Pears in the same second (Apples' id is lower), then Rice.
     */
    private function legacyList(): string
    {
        $listId = $this->makeList('Pantry');
        $this->insertRow($listId, 'c0000000-0000-4000-8000-000000000004', 'Rice', '2026-11-03 08:00:00');
        $this->insertRow($listId, 'f0000000-0000-4000-8000-000000000003', 'Pears', '2026-11-02 12:30:15');
        $this->insertRow($listId, '90000000-0000-4000-8000-000000000001', 'Oats', '2026-11-01 07:00:00');
        $this->insertRow($listId, '30000000-0000-4000-8000-000000000002', 'Apples', '2026-11-02 12:30:15');
        $this->insertRow($listId, 'e0000000-0000-4000-8000-000000000000', 'Undated', null);

        return $listId;
    }

    // ---------------------------------------------------------------
    // order of items without a position
    // ---------------------------------------------------------------

    #[Test]
    public function items_without_a_position_follow_creation_order_with_same_second_ties_by_id(): void
    {
        $listId = $this->legacyList();

        $expected = ['Undated', 'Oats', 'Apples', 'Pears', 'Rice'];
        $this->assertSame($expected, $this->shownNames($listId));
        $this->assertSame($expected, $this->shownNamesInIndex($listId));
    }

    #[Test]
    public function items_with_and_without_a_position_interleave_by_effective_position(): void
    {
        $listId = $this->makeList('Mixed');
        // 2026-11-02 12:00:00 UTC = 1793620800 s.
        $this->insertRow($listId, '10000000-0000-4000-8000-000000000000', 'Placed late', '2026-11-01 00:00:00', 1793620800000000 + 7200000000);
        $this->insertRow($listId, '20000000-0000-4000-8000-000000000000', 'Old, 13:00', '2026-11-02 13:00:00');
        $this->insertRow($listId, '30000000-0000-4000-8000-000000000000', 'Placed at noon', '2026-11-05 00:00:00', 1793620800000000);
        $this->insertRow($listId, '40000000-0000-4000-8000-000000000000', 'Old, 11:00', '2026-11-02 11:00:00');
        // Same effective value as "Placed at noon", lower id would win; this id is higher.
        $this->insertRow($listId, '50000000-0000-4000-8000-000000000000', 'Old, noon', '2026-11-02 12:00:00');

        $this->assertSame(
            ['Old, 11:00', 'Placed at noon', 'Old, noon', 'Old, 13:00', 'Placed late'],
            $this->shownNames($listId)
        );
    }

    #[Test]
    public function an_item_added_after_items_without_a_position_is_last(): void
    {
        $listId = $this->legacyList();

        $response = $this->postJson($this->api("/lists/{$listId}/items"), ['name' => 'Added']);
        $response->assertStatus(201);

        $this->assertSame(['Undated', 'Oats', 'Apples', 'Pears', 'Rice', 'Added'], $this->shownNames($listId));
    }

    #[Test]
    public function reading_items_without_a_position_ten_times_writes_nothing(): void
    {
        $listId = $this->legacyList();
        $chain = $this->enableRecordingBridge();
        $before = $this->snapshot();

        Carbon::setTestNow(Carbon::now()->addSeconds(5));
        DB::flushQueryLog();
        DB::enableQueryLog();
        for ($read = 0; $read < 10; $read++) {
            $this->getJson($this->api("/lists/{$listId}"))->assertOk();
            $this->getJson($this->api('/lists'))->assertOk();
        }
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertNoWriteStatement($queries, 'ten reads');
        $this->assertSame($before, $this->snapshot(), 'every row unchanged: position still NULL, updated_at unchanged');
        $this->assertSame([], $chain->published, 'reading publishes nothing');
        $this->assertSame(
            [null, null, null, null, null],
            DB::table(self::ITEMS)->where('item_list_id', $listId)->pluck('position')->all()
        );
    }

    #[Test]
    public function a_non_utc_application_time_zone_does_not_change_the_order(): void
    {
        // Pacific/Auckland skips 02:00–03:00 on 2026-09-27: read in that zone,
        // 02:30 would land after 03:10. Read as UTC it stays before.
        $this->previousTimezone = date_default_timezone_get();
        config(['app.timezone' => 'Pacific/Auckland']);
        date_default_timezone_set('Pacific/Auckland');

        $listId = $this->makeList('Night');
        $this->insertRow($listId, '10000000-0000-4000-8000-000000000000', '03:10', '2026-09-27 03:10:00');
        $this->insertRow($listId, '20000000-0000-4000-8000-000000000000', '02:30', '2026-09-27 02:30:00');
        $this->insertRow($listId, '30000000-0000-4000-8000-000000000000', '01:00', '2026-09-27 01:00:00');

        $this->assertSame(['01:00', '02:30', '03:10'], $this->shownNames($listId));
    }

    // ---------------------------------------------------------------
    // journey: the state the old whole-list save left on a peer
    // ---------------------------------------------------------------

    /**
     * Node A runs the old code: it creates a list with Milk, Eggs, Bread, then
     * saves the list whole the old way (every item deleted with one
     * query-builder delete, which publishes nothing, then the same names
     * created again). Node B replays what A published, so it holds both
     * generations live, all without a position.
     *
     * Old code made every item of one save in the same second, so within a
     * generation the ids settle the order; the ids are chosen so that this
     * differs from the order the rows were created in.
     *
     * @return array{TwoNodes, string, array<string, string>, array<string, string>} nodes, list id, first and second generation ids by name
     */
    private function peerWithBothGenerations(): array
    {
        $nodes = new TwoNodes($this->enableRecordingBridge());

        $first = [
            'Milk'  => 'c1000000-0000-4000-8000-000000000001',
            'Eggs'  => 'b1000000-0000-4000-8000-000000000001',
            'Bread' => 'a1000000-0000-4000-8000-000000000001',
        ];
        $second = [
            'Milk'  => '72000000-0000-4000-8000-000000000002',
            'Eggs'  => '52000000-0000-4000-8000-000000000002',
            'Bread' => '62000000-0000-4000-8000-000000000002',
        ];

        $listId = $nodes->onNode('a', function () use ($first, $second) {
            // Old store(): ItemList::create, then $list->items()->create($entry) per entry.
            Carbon::setTestNow(Carbon::parse('2026-11-20 18:00:00.100000', 'UTC'));
            $list = ItemList::create(['name' => 'Groceries']);
            foreach ($first as $name => $id) {
                Item::unguarded(fn () => $list->items()->create(['id' => $id, 'name' => $name]));
            }

            // Old update(): $list->items()->delete(), then create every entry again.
            Carbon::setTestNow(Carbon::parse('2026-11-21 08:15:42.900000', 'UTC'));
            $list->items()->delete();
            foreach ($second as $name => $id) {
                Item::unguarded(fn () => $list->items()->create(['id' => $id, 'name' => $name]));
            }

            return (string) $list->getKey();
        });

        // What old code published: the list, then six creates, no removal and no position.
        $published = $nodes->chain->payloads();
        $this->assertCount(7, $published, 'the old save published only the creates');
        foreach (array_slice($published, 1) as $payload) {
            $this->assertSame(self::ITEMS, $payload['tableName']);
            $this->assertArrayNotHasKey('position', $payload['tableData'], 'old code published no position');
            $this->assertArrayNotHasKey('deleted_at', $payload['tableData'], 'old code published no removal');
        }

        $nodes->replayOnBoth();
        $nodes->chain->reset();
        Carbon::setTestNow(Carbon::parse('2026-12-12 10:00:00.000000', 'UTC'));

        return [$nodes, $listId, $first, $second];
    }

    /** @return array<string, array> item rows on $connection keyed by id */
    private function rowsOn(string $connection, string $listId): array
    {
        $rows = [];
        foreach (DB::connection($connection)->table(self::ITEMS)->where('item_list_id', $listId)->get() as $row) {
            $rows[$row->id] = (array) $row;
        }

        return $rows;
    }

    #[Test]
    public function a_peer_shows_both_generations_left_by_the_old_save_in_creation_order(): void
    {
        [$nodes, $listId, $first, $second] = $this->peerWithBothGenerations();

        $peerRows = $this->rowsOn(TwoNodes::B, $listId);
        $this->assertCount(6, $peerRows);
        foreach ($peerRows as $row) {
            $this->assertNull($row['deleted_at'], 'the peer holds every row live');
            $this->assertNull($row['position'], 'the peer holds every row without a position');
        }

        $before = $this->rowsOn(TwoNodes::B, $listId);
        DB::connection(TwoNodes::B)->flushQueryLog();
        DB::connection(TwoNodes::B)->enableQueryLog();
        $ids = $nodes->onNode('b', fn () => array_column($this->getJson($this->api("/lists/{$listId}"))->assertOk()->json('items'), 'id'));
        $queries = DB::connection(TwoNodes::B)->getQueryLog();
        DB::connection(TwoNodes::B)->disableQueryLog();

        // First generation first, then the second; within each, by id.
        $this->assertSame([
            $first['Bread'], $first['Eggs'], $first['Milk'],
            $second['Eggs'], $second['Bread'], $second['Milk'],
        ], $ids);
        $this->assertNoWriteStatement($queries, 'reading the peer');
        $this->assertSame($before, $this->rowsOn(TwoNodes::B, $listId), 'the read wrote nothing');
        $this->assertSame([], $nodes->chain->published, 'the read published nothing');
    }

    #[Test]
    public function on_that_peer_an_add_goes_last_and_a_rename_or_remove_touches_only_its_row(): void
    {
        [$nodes, $listId, $first, $second] = $this->peerWithBothGenerations();

        // Add.
        $added = $nodes->onNode('b', function () use ($listId) {
            $response = $this->postJson($this->api("/lists/{$listId}/items"), ['name' => 'Butter']);
            $response->assertStatus(201);

            return (string) $response->json('id');
        });
        $ids = $nodes->onNode('b', fn () => array_column($this->getJson($this->api("/lists/{$listId}"))->json('items'), 'id'));
        $this->assertSame([
            $first['Bread'], $first['Eggs'], $first['Milk'],
            $second['Eggs'], $second['Bread'], $second['Milk'],
            $added,
        ], $ids, 'the add goes last');

        // Rename one surplus row.
        Carbon::setTestNow(Carbon::now()->addSeconds(3));
        $before = $this->rowsOn(TwoNodes::B, $listId);
        $nodes->onNode('b', fn () => $this->patchJson($this->api("/lists/{$listId}/items/{$second['Eggs']}"), ['name' => 'Brown eggs'])->assertOk());
        $after = $this->rowsOn(TwoNodes::B, $listId);
        $this->assertSame('Brown eggs', $after[$second['Eggs']]['name']);
        $this->assertNull($after[$second['Eggs']]['position'], 'a rename does not place the item');
        unset($before[$second['Eggs']], $after[$second['Eggs']]);
        $this->assertSame($before, $after, 'the rename touched only its row');

        // Remove another surplus row.
        Carbon::setTestNow(Carbon::now()->addSeconds(3));
        $before = $this->rowsOn(TwoNodes::B, $listId);
        $nodes->onNode('b', fn () => $this->deleteJson($this->api("/lists/{$listId}/items/{$first['Milk']}"))->assertStatus(204));
        $after = $this->rowsOn(TwoNodes::B, $listId);
        $this->assertNotNull($after[$first['Milk']]['deleted_at']);
        unset($before[$first['Milk']], $after[$first['Milk']]);
        $this->assertSame($before, $after, 'the remove touched only its row');

        // Exactly one row published per change.
        $published = $nodes->chain->payloads();
        $this->assertCount(3, $published);
        $this->assertSame(
            [$added, $second['Eggs'], $first['Milk']],
            array_map(fn (array $p) => $p['tableData']['id'], $published)
        );

        $names = $nodes->onNode('b', fn () => array_column($this->getJson($this->api("/lists/{$listId}"))->json('items'), 'name'));
        $this->assertSame(['Bread', 'Eggs', 'Brown eggs', 'Bread', 'Milk', 'Butter'], $names);
    }

    // ---------------------------------------------------------------
    // journey continued: a whole-list save over the old surplus rows
    // ---------------------------------------------------------------

    /**
     * Two peers, node A and node B, that both hold both generations the old
     * whole-list save left behind: the old code ran on a third node (the
     * default connection), and both peers replayed what it published through
     * the real datastream:new-block. That third node itself holds the first
     * generation removed, a divergence that predates this change and is not
     * compared here.
     *
     * @return array{TwoNodes, string, array<string, string>, array<string, string>} nodes, list id, first and second generation ids by name
     */
    private function twoPeersWithBothGenerations(): array
    {
        $chain = $this->enableRecordingBridge();
        $nodes = new TwoNodes($chain);

        $first = [
            'Milk'  => 'c1000000-0000-4000-8000-000000000001',
            'Eggs'  => 'b1000000-0000-4000-8000-000000000001',
            'Bread' => 'a1000000-0000-4000-8000-000000000001',
        ];
        $second = [
            'Milk'  => '72000000-0000-4000-8000-000000000002',
            'Eggs'  => '52000000-0000-4000-8000-000000000002',
            'Bread' => '62000000-0000-4000-8000-000000000002',
        ];

        // Old store() and old update() on the origin node.
        Carbon::setTestNow(Carbon::parse('2026-11-20 18:00:00.100000', 'UTC'));
        $list = ItemList::create(['name' => 'Groceries']);
        foreach ($first as $name => $id) {
            Item::unguarded(fn () => $list->items()->create(['id' => $id, 'name' => $name]));
        }
        Carbon::setTestNow(Carbon::parse('2026-11-21 08:15:42.900000', 'UTC'));
        $list->items()->delete();
        foreach ($second as $name => $id) {
            Item::unguarded(fn () => $list->items()->create(['id' => $id, 'name' => $name]));
        }
        $this->assertCount(7, $chain->published, 'premise: the old save published only the creates');

        ReplicatesRows::replay($chain->published, TwoNodes::A);
        ReplicatesRows::replay($chain->published, TwoNodes::B);
        $chain->reset();
        Carbon::setTestNow(Carbon::parse('2026-12-12 10:00:00.000000', 'UTC'));

        foreach ([TwoNodes::A, TwoNodes::B] as $connection) {
            $rows = $this->rowsOn($connection, (string) $list->getKey());
            $this->assertCount(6, $rows);
            foreach ($rows as $row) {
                $this->assertNull($row['deleted_at'], "premise: {$connection} holds every row live");
                $this->assertNull($row['position'], "premise: {$connection} holds every row without a position");
            }
        }

        return [$nodes, (string) $list->getKey(), $first, $second];
    }

    #[Test]
    public function on_that_peer_a_whole_list_save_by_name_keeps_the_first_generation_and_removes_the_surplus(): void
    {
        [$nodes, $listId, $first, $second] = $this->twoPeersWithBothGenerations();
        $firstRowsBefore = array_intersect_key($this->rowsOn(TwoNodes::B, $listId), array_flip($first));

        // The names once each, without ids, in the order the peer shows the first generation.
        $response = $nodes->onNode('b', fn () => $this->putJson($this->api("/lists/{$listId}"), ['items' => [
            ['name' => 'Bread'], ['name' => 'Eggs'], ['name' => 'Milk'],
        ]]));
        $response->assertStatus(200);

        $this->assertSame(
            [$first['Bread'], $first['Eggs'], $first['Milk']],
            array_column($response->json('items'), 'id'),
            'the first generation, the first of each name in the current order, is kept'
        );
        $this->assertSame(
            $firstRowsBefore,
            array_intersect_key($this->rowsOn(TwoNodes::B, $listId), array_flip($first)),
            'the kept rows are not written: already in the order sent'
        );

        // The surplus removed one by one through the model: one published removal each.
        $published = $nodes->chain->payloads();
        $this->assertCount(3, $published, 'exactly the three removals are published');
        $removedIds = [];
        foreach ($published as $payload) {
            $this->assertSame(self::ITEMS, $payload['tableName']);
            $this->assertNotNull($payload['tableData']['deleted_at'] ?? null, 'each removal carries deleted_at');
            $this->assertArrayHasKey('position', $payload['tableData']);
            $removedIds[] = $payload['tableData']['id'];
        }
        $this->assertEqualsCanonicalizing(array_values($second), $removedIds);

        $nodes->replayOnBoth();

        $read = fn (string $node) => $nodes->onNode($node, fn () => array_map(
            fn (array $i) => [$i['id'], $i['name']],
            $this->getJson($this->api("/lists/{$listId}"))->assertOk()->json('items')
        ));
        $expected = [[$first['Bread'], 'Bread'], [$first['Eggs'], 'Eggs'], [$first['Milk'], 'Milk']];
        $this->assertSame($expected, $read('b'), 'node B');
        $this->assertSame($expected, $read('a'), 'node A shows the same after replaying the shared sequence');
    }
}
