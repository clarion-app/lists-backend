<?php

namespace Tests\Feature\Bridge;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\RecordingMultiChain;
use Tests\Support\TwoNodes;
use Tests\TestCase;

/**
 * What a change publishes on the bridge: a single-item change exactly one
 * item row, nothing for the list row or any other item; a whole-list save
 * exactly the rows it changed, each once; a refused change or an identical
 * repeat nothing.
 *
 * Every published row must be appliable on a peer: its keys are a subset of
 * the table's columns (no relation key), and the keys a peer needs are
 * present (id always, position on every item write, deleted_at on a removal).
 */
class PayloadTest extends TestCase
{
    private const ITEMS = 'clarion_app_lists_items';
    private const LISTS = 'clarion_app_lists_item_lists';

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

    #[Test]
    public function an_add_publishes_exactly_the_new_item_row_with_its_position(): void
    {
        $response = $this->postJson($this->api("/lists/{$this->listId}/items"), ['name' => 'Bread']);
        $response->assertStatus(201);

        $data = $this->assertOneItemPayload(['id', 'position', 'name', 'item_list_id'], 'add');
        $this->assertSame($response->json('id'), $data['id']);
        $this->assertSame('Bread', $data['name']);
        $this->assertIsInt($data['position']);
    }

    #[Test]
    public function a_rename_publishes_exactly_the_renamed_item_row(): void
    {
        $response = $this->patchJson($this->api("/lists/{$this->listId}/items/{$this->ids['Eggs']}"), ['name' => 'Brown eggs']);
        $response->assertStatus(200);

        $data = $this->assertOneItemPayload(['id', 'position', 'name', 'deleted_at'], 'rename');
        $this->assertSame($this->ids['Eggs'], $data['id']);
        $this->assertSame('Brown eggs', $data['name']);
        $this->assertNull($data['deleted_at']);
    }

    #[Test]
    public function a_remove_publishes_exactly_the_removed_item_row_with_deleted_at(): void
    {
        $this->deleteJson($this->api("/lists/{$this->listId}/items/{$this->ids['Milk']}"))->assertStatus(204);

        $data = $this->assertOneItemPayload(['id', 'position', 'deleted_at'], 'remove');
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

        $this->assertAppliable(self::ITEMS, $published[$ids['Eggs']], ['id', 'position', 'name', 'deleted_at'], 'renamed');
        $this->assertSame('Brown eggs', $published[$ids['Eggs']]['name']);
        $this->assertNull($published[$ids['Eggs']]['deleted_at']);

        $this->assertAppliable(self::ITEMS, $published[$jam], ['id', 'position', 'name', 'item_list_id'], 'new');
        $this->assertIsInt($published[$jam]['position']);

        $this->assertAppliable(self::ITEMS, $published[$ids['Butter']], ['id', 'position', 'deleted_at'], 'removed');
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
        $this->assertArrayHasKey($ids['Bread'], $published);
        $bread = $published[$ids['Bread']];
        $this->assertAppliable(self::ITEMS, $bread, ['id', 'position', 'name', 'deleted_at'], 'renamed and moved');
        $this->assertSame('Rye bread', $bread['name'], 'the new name');
        $this->assertSame(
            DB::table(self::ITEMS)->where('id', $ids['Bread'])->value('position'),
            $bread['position'],
            'the new position, in the same payload'
        );
        foreach ($published as $id => $data) {
            $this->assertAppliable(self::ITEMS, $data, ['id', 'position'], "placed {$id}");
            $this->assertSame(DB::table(self::ITEMS)->where('id', $id)->value('position'), $data['position'], "{$id}: published as stored");
        }
        $this->assertSame([], $this->chain->payloadsForTable(self::LISTS));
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
}
