<?php

namespace Tests\Feature\Bridge;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\RecordingMultiChain;
use Tests\TestCase;

/**
 * What a single-item change publishes on the bridge: exactly one item row
 * per change, nothing for the list row or any other item, and nothing for a
 * refused change.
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
}
