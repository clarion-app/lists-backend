<?php

namespace Tests\Feature\Bridge;

use ClarionApp\ListsBackend\Items\ItemWriter;
use ClarionApp\ListsBackend\Models\Item;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\RecordingMultiChain;
use Tests\Support\ReplicatesRows;
use Tests\Support\TwoNodes;
use Tests\TestCase;

/**
 * What a change publishes on the bridge: a single-item change exactly one
 * item row, nothing for the list row or any other item; a whole-list save
 * exactly the rows it changed, each once; a clone a bare new list row and its
 * new items; a list removal each live item's removal, then the list; a
 * refused change or an identical repeat nothing.
 *
 * Every published row must be appliable on a peer: its keys are a subset of
 * the table's columns (no relation key), and the keys a peer needs are
 * present (id always, position on every create, deleted_at on a removal).
 *
 * An update of an existing item publishes only the columns it owns: a change
 * of place exactly id, position and updated_at; a change of name every column
 * but position and done_at; both together every column but done_at. A peer
 * applies only the keys a payload carries, so a move, a rename and a check
 * mark made apart all survive. A create carries no done_at key (a peer
 * inserts NULL); a removal carries the whole row, done_at included.
 */
class PayloadTest extends TestCase
{
    private const ITEMS = 'clarion_app_lists_items';
    private const LISTS = 'clarion_app_lists_item_lists';

    /** Every column of the items table. */
    private const ALL_COLUMNS = ['id', 'item_list_id', 'name', 'position', 'done_at', 'created_at', 'updated_at', 'deleted_at'];
    /** What a change of name alone publishes: every column but position and done_at. */
    private const NAME_ONLY = ['id', 'item_list_id', 'name', 'created_at', 'updated_at', 'deleted_at'];
    /** What a change of name and place together publishes: every column but done_at. */
    private const NAME_AND_POSITION = ['id', 'item_list_id', 'name', 'position', 'created_at', 'updated_at', 'deleted_at'];
    /** What a change of place alone publishes. */
    private const POSITION_ONLY = ['id', 'position', 'updated_at'];
    /** What a check or an uncheck publishes. */
    private const DONE_ONLY = ['id', 'done_at', 'updated_at'];

    private RecordingMultiChain $chain;
    private string $listId;
    /** @var array<string, string> name => id */
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-12 10:00:00.000000', 'UTC'));
        $this->chain = $this->enableRecordingBridge();
        $this->signIn();

        $response = $this->postJson($this->api('/lists'), ['name' => 'Groceries', 'items' => [['name' => 'Milk'], ['name' => 'Eggs']]]);
        $response->assertStatus(201);
        $this->listId = (string) $response->json('id');
        foreach ($response->json('items') as $item) {
            $this->ids[$item['name']] = $item['id'];
        }

        Carbon::setTestNow(Carbon::now()->addSeconds(5));
        $this->chain->reset();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * Assert the chain holds exactly one payload, an item row, appliable on a
     * peer, carrying the required keys. Returns its tableData.
     *
     * @param list<string> $required
     */
    private function assertOneItemPayload(array $required, string $context): array
    {
        $payloads = $this->chain->payloads();
        $this->assertCount(1, $payloads, "{$context}: exactly one row is published");
        $this->assertSame([], $this->chain->payloadsForTable(self::LISTS), "{$context}: the list row is not published");

        $payload = $payloads[0];
        $this->assertSame(self::ITEMS, $payload['tableName'] ?? null, "{$context}: the published row is an item row");
        $data = $payload['tableData'] ?? [];
        $this->assertAppliable(self::ITEMS, $data, $required, $context);

        return $data;
    }

    /** @param list<string> $required */
    private function assertAppliable(string $table, array $data, array $required, string $context): void
    {
        $columns = Schema::getColumnListing($table);
        $extra = array_values(array_diff(array_keys($data), $columns));
        $this->assertSame([], $extra, "{$context}: keys that are not columns of {$table}");
        foreach ($required as $key) {
            $this->assertArrayHasKey($key, $data, "{$context}: the payload lacks {$key}");
        }
    }

    /** @param list<string> $keys */
    private function assertExactKeys(array $keys, array $data, string $context): void
    {
        $actual = array_keys($data);
        sort($actual);
        sort($keys);
        $this->assertSame($keys, $actual, "{$context}: the payload's keys");
    }

    #[Test]
    public function an_add_publishes_exactly_the_new_item_row_with_its_position(): void
    {
        $response = $this->postJson($this->api("/lists/{$this->listId}/items"), ['name' => 'Bread']);
        $response->assertStatus(201);

        $data = $this->assertOneItemPayload(['id', 'position', 'name', 'item_list_id'], 'add');
        $this->assertExactKeys(['id', 'item_list_id', 'name', 'position', 'created_at', 'updated_at'], $data, 'add: the whole new row');
        $this->assertArrayNotHasKey('done_at', $data, 'add: a create carries no done_at');
        $this->assertSame($response->json('id'), $data['id']);
        $this->assertSame('Bread', $data['name']);
        $this->assertIsInt($data['position']);
    }

    #[Test]
    public function a_create_with_items_publishes_each_new_item_without_done_at(): void
    {
        $response = $this->postJson($this->api('/lists'), ['name' => 'Packing', 'items' => [['name' => 'Socks'], ['name' => 'Tent']]]);
        $response->assertStatus(201);

        $items = $this->chain->payloadsForTable(self::ITEMS);
        $this->assertCount(2, $items, 'premise: both new items are published');
        foreach ($items as $payload) {
            $data = $payload['tableData'] ?? [];
            $this->assertAppliable(self::ITEMS, $data, ['id', 'position', 'name', 'item_list_id'], "created item {$data['name']}");
            $this->assertArrayNotHasKey('done_at', $data, "created item {$data['name']}: a create carries no done_at");
        }
    }

    #[Test]
    public function a_rename_publishes_exactly_the_renamed_item_row_without_its_position(): void
    {
        $response = $this->patchJson($this->api("/lists/{$this->listId}/items/{$this->ids['Eggs']}"), ['name' => 'Brown eggs']);
        $response->assertStatus(200);

        $data = $this->assertOneItemPayload(['id', 'name', 'deleted_at'], 'rename');
        $this->assertArrayNotHasKey('position', $data, 'a rename never carries the place');
        $this->assertArrayNotHasKey('done_at', $data, 'a rename never carries the check mark');
        $this->assertExactKeys(self::NAME_ONLY, $data, 'rename');
        $this->assertSame($this->ids['Eggs'], $data['id']);
        $this->assertSame('Brown eggs', $data['name']);
        $this->assertNull($data['deleted_at']);
    }

    #[Test]
    public function a_remove_publishes_exactly_the_removed_item_row_with_deleted_at(): void
    {
        $this->deleteJson($this->api("/lists/{$this->listId}/items/{$this->ids['Milk']}"))->assertStatus(204);

        $data = $this->assertOneItemPayload(['id', 'position', 'deleted_at'], 'remove');
        $this->assertExactKeys(self::ALL_COLUMNS, $data, 'remove: the whole row');
        $this->assertArrayHasKey('done_at', $data, 'remove: the whole row carries done_at');
        $this->assertSame($this->ids['Milk'], $data['id']);
        $this->assertNotNull($data['deleted_at']);
    }

    #[Test]
    public function a_refused_add_or_rename_publishes_nothing(): void
    {
        $this->postJson($this->api("/lists/{$this->listId}/items"), ['name' => ''])->assertStatus(400);
        $this->patchJson($this->api("/lists/{$this->listId}/items/{$this->ids['Eggs']}"), ['name' => '   '])->assertStatus(400);
        $this->postJson($this->api("/lists/{$this->listId}/items"), ['name' => str_repeat('x', 256)])->assertStatus(400);

        $this->assertSame([], $this->chain->published);
    }

    // ---------------------------------------------------------------
    // whole-list save
    // ---------------------------------------------------------------

    /**
     * A list of Milk, Eggs, Bread, Butter made through the real route;
     * returns [list id, name => id]. The chain is then emptied and the clock
     * moved on.
     *
     * @return array{string, array<string, string>}
     */
    private function fourItemList(): array
    {
        $response = $this->postJson($this->api('/lists'), ['name' => 'Shop', 'items' => [
            ['name' => 'Milk'], ['name' => 'Eggs'], ['name' => 'Bread'], ['name' => 'Butter'],
        ]]);
        $response->assertStatus(201);
        $ids = [];
        foreach ($response->json('items') as $item) {
            $ids[$item['name']] = $item['id'];
        }

        Carbon::setTestNow(Carbon::now()->addSeconds(5));
        $this->chain->reset();

        return [(string) $response->json('id'), $ids];
    }

    /** @return array<string, array> item tableData published, keyed by id; fails on a row published twice */
    private function publishedItemsById(string $context): array
    {
        $byId = [];
        foreach ($this->chain->payloadsForTable(self::ITEMS) as $payload) {
            $data = $payload['tableData'] ?? [];
            $id = (string) ($data['id'] ?? '');
            $this->assertArrayNotHasKey($id, $byId, "{$context}: item {$id} is published more than once");
            $byId[$id] = $data;
        }

        return $byId;
    }

    #[Test]
    public function a_whole_list_save_publishes_exactly_the_rows_it_changes(): void
    {
        [$listId, $ids] = $this->fourItemList();

        // Milk and Bread unchanged and in order, Eggs renamed, Jam new between them, Butter left out.
        $response = $this->putJson($this->api("/lists/{$listId}"), ['name' => 'Shop', 'items' => [
            ['id' => $ids['Milk'], 'name' => 'Milk'],
            ['id' => $ids['Eggs'], 'name' => 'Brown eggs'],
            ['name' => 'Jam'],
            ['id' => $ids['Bread'], 'name' => 'Bread'],
        ]]);
        $response->assertStatus(200);
        $jam = (string) collect($response->json('items'))->firstWhere('name', 'Jam')['id'];

        $this->assertSame([], $this->chain->payloadsForTable(self::LISTS), 'the list row is not published when its name is unchanged');
        $published = $this->publishedItemsById('save');
        $this->assertEqualsCanonicalizing([$ids['Eggs'], $jam, $ids['Butter']], array_keys($published), 'exactly the renamed, the new and the removed item');
        $this->assertCount(3, $this->chain->published, 'nothing else is published');

        $this->assertAppliable(self::ITEMS, $published[$ids['Eggs']], ['id', 'name', 'deleted_at'], 'renamed');
        $this->assertArrayNotHasKey('position', $published[$ids['Eggs']], 'renamed only: the place is not carried');
        $this->assertArrayNotHasKey('done_at', $published[$ids['Eggs']], 'renamed only: the check mark is not carried');
        $this->assertExactKeys(self::NAME_ONLY, $published[$ids['Eggs']], 'renamed only');
        $this->assertSame('Brown eggs', $published[$ids['Eggs']]['name']);
        $this->assertNull($published[$ids['Eggs']]['deleted_at']);

        $this->assertAppliable(self::ITEMS, $published[$jam], ['id', 'position', 'name', 'item_list_id'], 'new');
        $this->assertArrayNotHasKey('done_at', $published[$jam], 'new: a create carries no done_at');
        $this->assertIsInt($published[$jam]['position']);

        $this->assertAppliable(self::ITEMS, $published[$ids['Butter']], ['id', 'position', 'deleted_at'], 'removed');
        $this->assertExactKeys(self::ALL_COLUMNS, $published[$ids['Butter']], 'removed: the whole row, done_at included');
        $this->assertNotNull($published[$ids['Butter']]['deleted_at']);
    }

    #[Test]
    public function a_renamed_and_moved_item_is_published_once_with_its_name_and_position_together(): void
    {
        [$listId, $ids] = $this->fourItemList();

        $this->putJson($this->api("/lists/{$listId}"), ['items' => [
            ['id' => $ids['Bread'], 'name' => 'Rye bread'],
            ['id' => $ids['Milk'], 'name' => 'Milk'],
            ['id' => $ids['Eggs'], 'name' => 'Eggs'],
            ['id' => $ids['Butter'], 'name' => 'Butter'],
        ]])->assertStatus(200);

        $published = $this->publishedItemsById('reorder');
        $this->assertEqualsCanonicalizing(array_values($ids), array_keys($published), 'premise: the reorder renumbers every item');
        $bread = $published[$ids['Bread']];
        $this->assertAppliable(self::ITEMS, $bread, ['id', 'position', 'name', 'deleted_at'], 'renamed and moved');
        $this->assertExactKeys(self::NAME_AND_POSITION, $bread, 'renamed and moved: every column but done_at');
        $this->assertArrayNotHasKey('done_at', $bread, 'renamed and moved: the check mark is not carried');
        $this->assertSame('Rye bread', $bread['name'], 'the new name');
        $this->assertSame(
            DB::table(self::ITEMS)->where('id', $ids['Bread'])->value('position'),
            $bread['position'],
            'the new position, in the same payload'
        );
        foreach ($published as $id => $data) {
            $this->assertAppliable(self::ITEMS, $data, ['id', 'position'], "placed {$id}");
            $this->assertSame(DB::table(self::ITEMS)->where('id', $id)->value('position'), $data['position'], "{$id}: published as stored");
            if ($id !== $ids['Bread']) {
                $this->assertExactKeys(self::POSITION_ONLY, $data, "only re-placed {$id}");
            }
        }
        $this->assertSame([], $this->chain->payloadsForTable(self::LISTS));
    }

    #[Test]
    public function a_whole_list_save_that_only_re_places_publishes_no_name_list_or_removal(): void
    {
        [$listId, $ids] = $this->fourItemList();

        $this->putJson($this->api("/lists/{$listId}"), ['name' => 'Shop', 'items' => [
            ['id' => $ids['Milk'], 'name' => 'Milk'],
            ['id' => $ids['Bread'], 'name' => 'Bread'],
            ['id' => $ids['Eggs'], 'name' => 'Eggs'],
            ['id' => $ids['Butter'], 'name' => 'Butter'],
        ]])->assertStatus(200);

        $published = $this->publishedItemsById('re-place only');
        $this->assertArrayHasKey($ids['Eggs'], $published, 'premise: the re-placed item is published');
        $this->assertSame([], $this->chain->payloadsForTable(self::LISTS));
        foreach ($published as $id => $data) {
            $this->assertArrayNotHasKey('name', $data, "{$id}: no name");
            $this->assertArrayNotHasKey('item_list_id', $data, "{$id}: no list");
            $this->assertArrayNotHasKey('deleted_at', $data, "{$id}: no removal state");
            $this->assertExactKeys(self::POSITION_ONLY, $data, "re-placed {$id}");
            $this->assertSame(DB::table(self::ITEMS)->where('id', $id)->value('position'), $data['position'], "{$id}: published as stored");
        }
    }

    /**
     * The same instance saved twice through the writer: first only its place
     * changes, then only its name. The second save publishes the name-only
     * shape, so nothing the first save narrowed is left on the instance.
     */
    #[Test]
    public function an_instance_saved_twice_through_the_writer_publishes_each_change_in_its_own_shape(): void
    {
        $writer = app(ItemWriter::class);
        $item = Item::query()->findOrFail($this->ids['Eggs']);

        $item->position = (int) $item->position + 7;
        $this->assertTrue($writer->save($item), 'the place change is written');
        $first = $this->assertOneItemPayload(['id', 'position'], 'first save');
        $this->assertExactKeys(self::POSITION_ONLY, $first, 'first save: place only');
        $this->assertSame((int) DB::table(self::ITEMS)->where('id', $this->ids['Eggs'])->value('position'), $first['position']);

        Carbon::setTestNow(Carbon::now()->addSeconds(5));
        $this->chain->reset();

        $item->name = 'Brown eggs';
        $this->assertTrue($writer->save($item), 'the name change is written');
        $second = $this->assertOneItemPayload(['id', 'name'], 'second save');
        $this->assertExactKeys(self::NAME_ONLY, $second, 'second save: name only, on the same instance');
        $this->assertArrayNotHasKey('done_at', $second, 'second save: the check mark is not carried');
        $this->assertSame('Brown eggs', $second['name']);
        $this->assertNull($second['deleted_at']);
    }

    /**
     * A rename's payload, applied on a peer through the real
     * datastream:new-block, leaves the peer's position as the peer holds it.
     */
    #[Test]
    public function a_rename_payload_leaves_a_peer_rows_position_untouched(): void
    {
        $this->chain->reset();
        $nodes = new TwoNodes($this->chain);

        [$listId, $ids] = $nodes->onNode('a', function () {
            $response = $this->postJson($this->api('/lists'), ['name' => 'Shared', 'items' => [
                ['name' => 'Milk'], ['name' => 'Eggs'], ['name' => 'Bread'],
            ]]);
            $response->assertStatus(201);

            return [(string) $response->json('id'), array_column($response->json('items'), 'id', 'name')];
        });
        $nodes->replayOnBoth();

        $peer = DB::connection(TwoNodes::B)->table(self::ITEMS);
        $peerPosition = (int) $peer->where('id', $ids['Eggs'])->value('position') + 7;
        DB::connection(TwoNodes::B)->table(self::ITEMS)->where('id', $ids['Eggs'])->update(['position' => $peerPosition]);

        Carbon::setTestNow(Carbon::now()->addSeconds(5));
        $this->chain->reset();
        $nodes->onNode('a', fn () => $this->patchJson($this->api("/lists/{$listId}/items/{$ids['Eggs']}"), ['name' => 'Brown eggs'])->assertOk());
        $this->assertCount(1, $this->chain->published, 'premise: one payload');

        ReplicatesRows::replay($this->chain->published, TwoNodes::B);

        $row = (array) DB::connection(TwoNodes::B)->table(self::ITEMS)->where('id', $ids['Eggs'])->first();
        $this->assertSame('Brown eggs', $row['name'], 'the rename applied on the peer');
        $this->assertSame($peerPosition, (int) $row['position'], 'the peer keeps its own position');
    }

    /**
     * A place-only payload, applied on a peer through the real
     * datastream:new-block, leaves the peer's name and removal state as the
     * peer holds them.
     */
    #[Test]
    public function a_position_only_payload_leaves_a_peer_rows_name_untouched(): void
    {
        $this->chain->reset();
        $nodes = new TwoNodes($this->chain);

        [$listId, $ids] = $nodes->onNode('a', function () {
            $response = $this->postJson($this->api('/lists'), ['name' => 'Shared', 'items' => [
                ['name' => 'Milk'], ['name' => 'Eggs'], ['name' => 'Bread'], ['name' => 'Butter'],
            ]]);
            $response->assertStatus(201);

            return [(string) $response->json('id'), array_column($response->json('items'), 'id', 'name')];
        });
        $nodes->replayOnBoth();

        DB::connection(TwoNodes::B)->table(self::ITEMS)->where('id', $ids['Eggs'])->update(['name' => 'Duck eggs']);

        Carbon::setTestNow(Carbon::now()->addSeconds(5));
        $this->chain->reset();
        $nodes->onNode('a', fn () => $this->putJson($this->api("/lists/{$listId}"), ['name' => 'Shared', 'items' => [
            ['id' => $ids['Milk'], 'name' => 'Milk'],
            ['id' => $ids['Bread'], 'name' => 'Bread'],
            ['id' => $ids['Eggs'], 'name' => 'Eggs'],
            ['id' => $ids['Butter'], 'name' => 'Butter'],
        ]])->assertOk());
        $this->assertNotSame([], $this->chain->published, 'premise: the save published');

        ReplicatesRows::replay($this->chain->published, TwoNodes::B);

        $onB = (array) DB::connection(TwoNodes::B)->table(self::ITEMS)->where('id', $ids['Eggs'])->first();
        $onA = (array) DB::connection(TwoNodes::A)->table(self::ITEMS)->where('id', $ids['Eggs'])->first();
        $this->assertSame('Duck eggs', $onB['name'], 'the peer keeps its own name');
        $this->assertSame((int) $onA['position'], (int) $onB['position'], 'the new place applied on the peer');
        $this->assertNull($onB['deleted_at']);
    }

    #[Test]
    public function a_check_and_an_uncheck_each_publish_exactly_id_done_at_and_updated_at(): void
    {
        $response = $this->postJson($this->api("/lists/{$this->listId}/items/{$this->ids['Eggs']}/check"));
        $response->assertOk();

        $data = $this->assertOneItemPayload(self::DONE_ONLY, 'check');
        $this->assertExactKeys(self::DONE_ONLY, $data, 'check');
        $this->assertSame($this->ids['Eggs'], $data['id'], 'check: the checked item\'s row');
        $this->assertSame('2026-12-12 10:00:05', $data['done_at'], 'check: the raw stored literal');
        $this->assertSame(
            DB::table(self::ITEMS)->where('id', $this->ids['Eggs'])->value('updated_at'),
            $data['updated_at'],
            'check: the stored updated_at'
        );

        Carbon::setTestNow(Carbon::now()->addSeconds(5));
        $this->chain->reset();
        $this->postJson($this->api("/lists/{$this->listId}/items/{$this->ids['Eggs']}/uncheck"))->assertOk();

        $data = $this->assertOneItemPayload(self::DONE_ONLY, 'uncheck');
        $this->assertExactKeys(self::DONE_ONLY, $data, 'uncheck');
        $this->assertSame($this->ids['Eggs'], $data['id'], 'uncheck: the unchecked item\'s row');
        $this->assertArrayHasKey('done_at', $data);
        $this->assertNull($data['done_at'], 'uncheck: done_at cleared');
    }

    /**
     * A done-only payload, applied on a peer through the real
     * datastream:new-block, leaves the peer's name, position and removal
     * state as the peer holds them.
     */
    #[Test]
    public function a_done_only_payload_leaves_a_peer_rows_name_position_and_removal_untouched(): void
    {
        $this->chain->reset();
        $nodes = new TwoNodes($this->chain);

        [$listId, $ids] = $nodes->onNode('a', function () {
            $response = $this->postJson($this->api('/lists'), ['name' => 'Shared', 'items' => [
                ['name' => 'Milk'], ['name' => 'Eggs'], ['name' => 'Bread'],
            ]]);
            $response->assertStatus(201);

            return [(string) $response->json('id'), array_column($response->json('items'), 'id', 'name')];
        });
        $nodes->replayOnBoth();

        $peerPosition = (int) DB::connection(TwoNodes::B)->table(self::ITEMS)->where('id', $ids['Eggs'])->value('position') + 7;
        DB::connection(TwoNodes::B)->table(self::ITEMS)->where('id', $ids['Eggs'])
            ->update(['name' => 'Duck eggs', 'position' => $peerPosition]);

        Carbon::setTestNow(Carbon::now()->addSeconds(5));
        $this->chain->reset();
        $nodes->onNode('a', fn () => $this->postJson($this->api("/lists/{$listId}/items/{$ids['Eggs']}/check"))->assertOk());
        $this->assertCount(1, $this->chain->published, 'premise: one payload');

        ReplicatesRows::replay($this->chain->published, TwoNodes::B);

        $onA = (array) DB::connection(TwoNodes::A)->table(self::ITEMS)->where('id', $ids['Eggs'])->first();
        $onB = (array) DB::connection(TwoNodes::B)->table(self::ITEMS)->where('id', $ids['Eggs'])->first();
        $this->assertSame('2026-12-12 10:00:10', $onB['done_at'], 'the check applied on the peer');
        $this->assertSame($onA['updated_at'], $onB['updated_at'], 'the check\'s updated_at applied on the peer');
        $this->assertSame('Duck eggs', $onB['name'], 'the peer keeps its own name');
        $this->assertSame($peerPosition, (int) $onB['position'], 'the peer keeps its own position');
        $this->assertNull($onB['deleted_at'], 'the peer\'s item stays live');

        // An uncheck's payload likewise touches only the done state.
        Carbon::setTestNow(Carbon::now()->addSeconds(5));
        $this->chain->reset();
        $nodes->onNode('a', fn () => $this->postJson($this->api("/lists/{$listId}/items/{$ids['Eggs']}/uncheck"))->assertOk());
        $this->assertCount(1, $this->chain->published, 'premise: one payload for the uncheck');

        ReplicatesRows::replay($this->chain->published, TwoNodes::B);

        $onB = (array) DB::connection(TwoNodes::B)->table(self::ITEMS)->where('id', $ids['Eggs'])->first();
        $this->assertNull($onB['done_at'], 'the uncheck applied on the peer');
        $this->assertSame('Duck eggs', $onB['name'], 'the peer still keeps its own name');
        $this->assertSame($peerPosition, (int) $onB['position'], 'the peer still keeps its own position');
        $this->assertNull($onB['deleted_at']);
    }

    #[Test]
    public function uncheck_all_publishes_exactly_id_done_at_and_updated_at_for_each_checked_item(): void
    {
        foreach (['Milk', 'Eggs'] as $name) {
            $this->postJson($this->api("/lists/{$this->listId}/items/{$this->ids[$name]}/check"))->assertOk();
        }
        Carbon::setTestNow(Carbon::now()->addSeconds(5));
        $this->chain->reset();

        $this->postJson($this->api("/lists/{$this->listId}/uncheck-all"))->assertOk();

        $payloads = $this->chain->payloads();
        $this->assertCount(2, $payloads, 'uncheck all: one payload per checked item');
        $this->assertSame([], $this->chain->payloadsForTable(self::LISTS), 'uncheck all: the list row is not published');
        foreach (['Milk', 'Eggs'] as $i => $name) {
            $this->assertSame(self::ITEMS, $payloads[$i]['tableName'] ?? null, "uncheck all, {$name}: an item row");
            $data = $payloads[$i]['tableData'] ?? [];
            $this->assertAppliable(self::ITEMS, $data, self::DONE_ONLY, "uncheck all, {$name}");
            $this->assertExactKeys(self::DONE_ONLY, $data, "uncheck all, {$name}");
            $this->assertSame($this->ids[$name], $data['id'], "uncheck all, {$name}: the item's row, in list order");
            $this->assertNull($data['done_at'], "uncheck all, {$name}: done_at cleared");
            $this->assertSame(
                DB::table(self::ITEMS)->where('id', $this->ids[$name])->value('updated_at'),
                $data['updated_at'],
                "uncheck all, {$name}: the stored updated_at"
            );
        }
    }

    /**
     * When Uncheck all cannot publish its second item, the first item's
     * uncheck is followed by an undo of each item up to the failed one,
     * newest first, each with exactly the keys of a done-only payload and
     * the item's original values.
     */
    #[Test]
    public function an_uncheck_all_undo_carries_exactly_id_done_at_and_updated_at_with_the_original_values(): void
    {
        $this->postJson($this->api("/lists/{$this->listId}/items/{$this->ids['Milk']}/check"))->assertOk();
        Carbon::setTestNow(Carbon::now()->addSeconds(5));
        $this->postJson($this->api("/lists/{$this->listId}/items/{$this->ids['Eggs']}/check"))->assertOk();
        $original = [];
        foreach (['Milk', 'Eggs'] as $name) {
            $original[$name] = (array) DB::table(self::ITEMS)->where('id', $this->ids[$name])->first();
            $this->assertNotNull($original[$name]['done_at'], "premise: {$name} is checked");
        }
        Carbon::setTestNow(Carbon::now()->addSeconds(5));
        $this->chain->reset();
        $this->app->make(\Illuminate\Contracts\Debug\ExceptionHandler::class)->reportable(fn (\Throwable $e) => false);
        $this->chain->failPublishFrom(2);

        $this->postJson($this->api("/lists/{$this->listId}/uncheck-all"))->assertStatus(503);

        $payloads = $this->chain->payloads();
        $this->assertSame(
            [$this->ids['Milk'], $this->ids['Eggs'], $this->ids['Milk']],
            array_map(fn (array $p) => $p['tableData']['id'] ?? null, $payloads),
            'the uncheck of Milk, then the undos of Eggs and Milk'
        );
        foreach ([1 => 'Eggs', 2 => 'Milk'] as $i => $name) {
            $data = $payloads[$i]['tableData'];
            $this->assertAppliable(self::ITEMS, $data, self::DONE_ONLY, "undo of {$name}");
            $this->assertExactKeys(self::DONE_ONLY, $data, "undo of {$name}");
            $this->assertSame($original[$name]['done_at'], $data['done_at'], "undo of {$name}: the original done_at");
            $this->assertSame($original[$name]['updated_at'], $data['updated_at'], "undo of {$name}: the original updated_at");
        }
    }

    #[Test]
    public function an_identical_repeated_save_publishes_nothing(): void
    {
        [$listId, $ids] = $this->fourItemList();
        $body = ['name' => 'Shop', 'items' => [
            ['id' => $ids['Butter'], 'name' => 'Butter'],
            ['name' => 'Milk'],
            ['name' => 'Tea'],
        ]];
        $this->putJson($this->api("/lists/{$listId}"), $body)->assertStatus(200);
        $this->assertNotSame([], $this->chain->published, 'premise: the first save published its changes');

        Carbon::setTestNow(Carbon::now()->addSeconds(5));
        $this->chain->reset();
        $this->putJson($this->api("/lists/{$listId}"), $body)->assertStatus(200);

        $this->assertSame([], $this->chain->published);
    }

    #[Test]
    public function the_list_row_is_published_only_when_its_name_changes(): void
    {
        [$listId, $ids] = $this->fourItemList();
        $items = array_map(fn (string $name) => ['id' => $ids[$name], 'name' => $name], ['Milk', 'Eggs', 'Bread', 'Butter']);

        $this->putJson($this->api("/lists/{$listId}"), ['name' => 'Shop', 'items' => $items])->assertStatus(200);
        $this->assertSame([], $this->chain->published, 'same name, same items: nothing');

        $this->putJson($this->api("/lists/{$listId}"), ['name' => 'Weekly shop', 'items' => $items])->assertStatus(200);
        $lists = $this->chain->payloadsForTable(self::LISTS);
        $this->assertCount(1, $lists, 'the renamed list row, once');
        $this->assertAppliable(self::LISTS, $lists[0]['tableData'], ['id', 'name'], 'list');
        $this->assertSame('Weekly shop', $lists[0]['tableData']['name']);
        $this->assertSame([], $this->chain->payloadsForTable(self::ITEMS), 'no item row');
    }

    /**
     * A whole-list save on node A, the shared sequence replayed on both nodes
     * through the real datastream:new-block: both nodes answer the same list.
     */
    #[Test]
    public function a_whole_list_save_replayed_on_both_nodes_gives_the_same_list(): void
    {
        $this->chain->reset();
        $nodes = new TwoNodes($this->chain);

        [$listId, $ids] = $nodes->onNode('a', function () {
            $response = $this->postJson($this->api('/lists'), ['name' => 'Shared', 'items' => [
                ['name' => 'Milk'], ['name' => 'Eggs'], ['name' => 'Bread'],
            ]]);
            $response->assertStatus(201);

            return [(string) $response->json('id'), array_column($response->json('items'), 'id', 'name')];
        });
        Carbon::setTestNow(Carbon::now()->addSeconds(5));

        $nodes->onNode('a', fn () => $this->putJson($this->api("/lists/{$listId}"), ['name' => 'Shared', 'items' => [
            ['id' => $ids['Bread'], 'name' => 'Bread'],
            ['name' => 'Jam'],
            ['id' => $ids['Milk'], 'name' => 'Whole milk'],
        ]])->assertStatus(200));

        foreach ($this->chain->published as $entry) {
            $table = $entry['entry']['tableName'] ?? '';
            $this->assertAppliable($table, $entry['entry']['tableData'] ?? [], ['id'], "payload for {$table}");
        }

        $nodes->replayOnBoth();

        $read = fn (string $node) => $nodes->onNode($node, function () use ($listId) {
            $response = $this->getJson($this->api("/lists/{$listId}"));
            $response->assertOk();

            return array_map(fn (array $i) => [$i['id'], $i['name'], $i['position'], $i['deleted_at']], $response->json('items'));
        });
        $onA = $read('a');
        $onB = $read('b');

        $this->assertSame(['Bread', 'Jam', 'Whole milk'], array_column($onA, 1), 'premise: node A shows the save');
        $this->assertSame($onA, $onB, 'node A and node B show the same items, names, positions and order');
        $this->assertSame([$ids['Bread'], $ids['Milk']], [$onB[0][0], $onB[2][0]], 'the kept ids on node B');
        $this->assertNotNull(DB::connection(TwoNodes::B)->table(self::ITEMS)->where('id', $ids['Eggs'])->value('deleted_at'), 'the removal reached node B');
    }

    // ---------------------------------------------------------------
    // clone and list removal
    // ---------------------------------------------------------------

    #[Test]
    public function a_clone_publishes_a_bare_list_row_then_each_new_item_with_its_position(): void
    {
        $response = $this->postJson($this->api("/lists/{$this->listId}/clone"));
        $response->assertStatus(201);
        $cloneId = (string) $response->json('id');

        $payloads = $this->chain->payloads();
        $this->assertSame(
            [self::LISTS, self::ITEMS, self::ITEMS],
            array_map(fn (array $p) => $p['tableName'] ?? null, $payloads),
            'the new list row, then its two items; nothing of the source'
        );

        $list = $payloads[0]['tableData'] ?? [];
        $this->assertArrayNotHasKey('items', $list, 'the list row carries no items relation');
        $this->assertAppliable(self::LISTS, $list, ['id', 'name'], 'cloned list');
        $this->assertSame($cloneId, $list['id']);

        $sourcePositions = DB::table(self::ITEMS)->where('item_list_id', $this->listId)->pluck('position', 'name')->all();
        foreach (array_slice($payloads, 1) as $payload) {
            $data = $payload['tableData'] ?? [];
            $this->assertAppliable(self::ITEMS, $data, ['id', 'position', 'name', 'item_list_id'], "cloned item {$data['name']}");
            $this->assertArrayNotHasKey('done_at', $data, "cloned item {$data['name']}: a create carries no done_at");
            $this->assertSame($cloneId, $data['item_list_id']);
            $this->assertNotContains($data['id'], $this->ids, 'a new item id');
            $this->assertIsInt($data['position']);
            $this->assertSame($sourcePositions[$data['name']], $data['position'], "{$data['name']}: the source item's position");
        }
    }

    #[Test]
    public function a_list_removal_publishes_each_item_removal_with_deleted_at_then_the_list(): void
    {
        $this->deleteJson($this->api("/lists/{$this->listId}"))->assertStatus(204);

        $payloads = $this->chain->payloads();
        $this->assertSame(
            [self::ITEMS, self::ITEMS, self::LISTS],
            array_map(fn (array $p) => $p['tableName'] ?? null, $payloads),
            'each item, then the list'
        );
        foreach (array_slice($payloads, 0, 2) as $payload) {
            $data = $payload['tableData'] ?? [];
            $this->assertAppliable(self::ITEMS, $data, ['id', 'position', 'deleted_at'], 'removed item');
            $this->assertExactKeys(self::ALL_COLUMNS, $data, 'removed item: the whole row, done_at included');
            $this->assertNotNull($data['deleted_at']);
        }
        $this->assertEqualsCanonicalizing(array_values($this->ids), array_column(array_column(array_slice($payloads, 0, 2), 'tableData'), 'id'));
        $this->assertAppliable(self::LISTS, $payloads[2]['tableData'] ?? [], ['id', 'deleted_at'], 'removed list');
        $this->assertNotNull($payloads[2]['tableData']['deleted_at']);
    }

    /**
     * A list made on node A and exchanged; cloned on node B; the source then
     * removed on node A. The shared sequence replayed on both nodes through
     * the real datastream:new-block applies and both nodes answer the same
     * lists.
     */
    #[Test]
    public function clone_and_list_removal_replayed_on_both_nodes_give_the_same_lists(): void
    {
        $this->chain->reset();
        $nodes = new TwoNodes($this->chain);

        $sourceId = $nodes->onNode('a', function () {
            $response = $this->postJson($this->api('/lists'), ['name' => 'Packing', 'items' => [
                ['name' => 'Socks'], ['name' => 'Tent'], ['name' => 'Torch'],
            ]]);
            $response->assertStatus(201);

            return (string) $response->json('id');
        });
        $nodes->replayOnBoth();
        Carbon::setTestNow(Carbon::now()->addSeconds(5));

        $cloneId = $nodes->onNode('b', function () use ($sourceId) {
            $response = $this->postJson($this->api("/lists/{$sourceId}/clone"));
            $response->assertStatus(201);

            return (string) $response->json('id');
        });
        Carbon::setTestNow(Carbon::now()->addSeconds(5));
        $nodes->onNode('a', fn () => $this->deleteJson($this->api("/lists/{$sourceId}"))->assertStatus(204));

        foreach ($this->chain->published as $entry) {
            $table = $entry['entry']['tableName'] ?? '';
            $this->assertAppliable($table, $entry['entry']['tableData'] ?? [], ['id'], "payload for {$table}");
        }

        $nodes->replayOnBoth();

        $read = fn (string $node) => $nodes->onNode($node, function () {
            $response = $this->getJson($this->api('/lists'));
            $response->assertOk();

            return array_map(fn (array $l) => [
                $l['id'],
                $l['name'],
                array_map(fn (array $i) => [$i['id'], $i['name'], $i['position']], $l['items']),
            ], $response->json());
        });
        $onA = $read('a');
        $onB = $read('b');

        $this->assertSame([$cloneId], array_column($onA, 0), 'premise: only the clone is left');
        $this->assertSame(['Socks', 'Tent', 'Torch'], array_column($onA[0][2], 1), 'premise: the clone holds the items in order');
        $this->assertSame($onA, $onB, 'node A and node B show the same lists, items, positions and order');
        foreach ([TwoNodes::A, TwoNodes::B] as $connection) {
            $this->assertSame(
                0,
                DB::connection($connection)->table(self::ITEMS)->where('item_list_id', $sourceId)->whereNull('deleted_at')->count(),
                "{$connection}: every source item's removal arrived"
            );
        }
    }
}
