<?php

namespace Tests\Feature;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Ramsey\Uuid\Uuid;
use Tests\TestCase;

/**
 * Cloning a list (POST lists/{id}/clone) makes a new list of its own: the
 * same name, the same item names in the same order, new ids, and each item
 * placed at its source item's effective position (its stored position, or
 * the one derived from created_at when it has none). The two lists share no
 * row, so a change to one never touches the other.
 */
class CloneTest extends TestCase
{
    private const ITEMS = 'clarion_app_lists_items';
    private const LISTS = 'clarion_app_lists_item_lists';

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-12 10:00:00.000000', 'UTC'));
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

    /** @return array{string, array<string, string>} [list id, name => item id] */
    private function makeList(string $name, array $itemNames): array
    {
        $response = $this->postJson($this->api('/lists'), [
            'name'  => $name,
            'items' => array_map(fn (string $n) => ['name' => $n], $itemNames),
        ]);
        $response->assertStatus(201);

        return [(string) $response->json('id'), array_column($response->json('items'), 'id', 'name')];
    }

    /** @return array GET lists/{id} */
    private function shown(string $listId): array
    {
        $response = $this->getJson($this->api("/lists/{$listId}"));
        $response->assertOk();

        return $response->json();
    }

    /** @return array<string, array> every item row of the list, keyed by id, removed ones included */
    private function itemRows(string $listId): array
    {
        $rows = [];
        foreach (DB::table(self::ITEMS)->where('item_list_id', $listId)->orderBy('id')->get() as $row) {
            $rows[$row->id] = (array) $row;
        }

        return $rows;
    }

    private function listRow(string $listId): array
    {
        return (array) DB::table(self::LISTS)->where('id', $listId)->first();
    }

    private function snapshot(): array
    {
        return [
            'lists' => DB::table(self::LISTS)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            'items' => DB::table(self::ITEMS)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
        ];
    }

    /** One item row as the table already holds it from before positions existed. */
    private function insertLegacyRow(string $listId, string $id, string $name, ?string $createdAt, ?int $position = null): void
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

    private static function micros(string $utc): int
    {
        return Carbon::parse($utc, 'UTC')->getTimestamp() * 1000000;
    }

    /**
     * Make every id generated from now on smaller, in byte order, than the
     * one before it, so new ids come out in the reverse of the order they are
     * made in. A clone whose order hangs on how its fresh ids happen to
     * compare then shows it every time instead of now and then.
     */
    private function newIdsDescending(): void
    {
        $n = 0;
        Str::createUuidsUsing(function () use (&$n) {
            $n++;

            return Uuid::fromString(sprintf('%08x-0000-4000-8000-000000000000', 0xfffffff0 - $n));
        });
    }

    // ---------------------------------------------------------------
    // the clone
    // ---------------------------------------------------------------

    #[Test]
    public function a_clone_has_the_same_names_in_the_same_order_with_new_ids_and_the_sources_positions(): void
    {
        [$sourceId, $ids] = $this->makeList('Packing', ['Socks', 'Tent', 'Torch', 'Map', 'Stove']);

        // Put the list in an order that differs from the order its rows were written in.
        Carbon::setTestNow(Carbon::now()->addSeconds(5));
        $this->putJson($this->api("/lists/{$sourceId}"), ['items' => array_map(
            fn (string $n) => ['id' => $ids[$n], 'name' => $n],
            ['Stove', 'Socks', 'Map', 'Tent', 'Torch']
        )])->assertOk();
        $source = $this->shown($sourceId);
        $this->assertSame(['Stove', 'Socks', 'Map', 'Tent', 'Torch'], array_column($source['items'], 'name'), 'premise: the source order');
        $sourceRows = $this->itemRows($sourceId);
        $sourceList = $this->listRow($sourceId);

        Carbon::setTestNow(Carbon::now()->addSeconds(5));
        $response = $this->postJson($this->api("/lists/{$sourceId}/clone"));

        $response->assertStatus(201);
        $cloneId = (string) $response->json('id');
        $this->assertNotSame('', $cloneId);
        $this->assertNotSame($sourceId, $cloneId, 'a new list');
        $this->assertSame('Packing', $response->json('name'), 'the same name');

        $items = $response->json('items');
        $this->assertSame(array_column($source['items'], 'name'), array_column($items, 'name'), 'the same names in the same order');
        $this->assertSame([], array_values(array_intersect(array_column($items, 'id'), array_column($source['items'], 'id'))), 'every item id is new');
        $this->assertCount(5, array_unique(array_column($items, 'id')));
        $this->assertSame(array_column($source['items'], 'position'), array_column($items, 'position'), "each item at its source item's position");
        foreach ($items as $item) {
            $this->assertSame($cloneId, $item['item_list_id'], 'every item belongs to the clone');
        }

        $this->assertSame($response->json(), $this->shown($cloneId), 'the answer is the clone as GET shows it');
        $this->assertSame($sourceRows, $this->itemRows($sourceId), 'the source items are not written');
        $this->assertSame($sourceList, $this->listRow($sourceId), 'the source list is not written');
    }

    #[Test]
    public function items_without_a_position_are_cloned_in_the_sources_order_at_their_effective_positions(): void
    {
        [$sourceId] = $this->makeList('Pantry', []);

        // Rows from before positions existed, written in no particular order:
        // five created in the same second (shown by id), one without
        // created_at (first), one placed by a stored position.
        $this->insertLegacyRow($sourceId, '50000000-0000-4000-8000-000000000000', 'Rice', '2026-12-01 09:30:00');
        $this->insertLegacyRow($sourceId, '90000000-0000-4000-8000-000000000000', 'Beans', '2026-12-01 09:30:00');
        $this->insertLegacyRow($sourceId, 'd0000000-0000-4000-8000-000000000000', 'Late', null, self::micros('2026-12-01 11:00:00'));
        $this->insertLegacyRow($sourceId, '10000000-0000-4000-8000-000000000000', 'Flour', '2026-12-01 09:30:00');
        $this->insertLegacyRow($sourceId, 'e0000000-0000-4000-8000-000000000000', 'Undated', null);
        $this->insertLegacyRow($sourceId, '70000000-0000-4000-8000-000000000000', 'Lentils', '2026-12-01 09:30:00');
        $this->insertLegacyRow($sourceId, 'a0000000-0000-4000-8000-000000000000', 'Oats', '2026-12-01 09:00:00');
        $this->insertLegacyRow($sourceId, '30000000-0000-4000-8000-000000000000', 'Sugar', '2026-12-01 09:30:00');

        $expectedNames = ['Undated', 'Oats', 'Flour', 'Sugar', 'Rice', 'Lentils', 'Beans', 'Late'];
        $half = self::micros('2026-12-01 09:30:00');
        $expectedPositions = [0, self::micros('2026-12-01 09:00:00'), $half, $half, $half, $half, $half, self::micros('2026-12-01 11:00:00')];
        $this->assertSame($expectedNames, array_column($this->shown($sourceId)['items'], 'name'), 'premise: the source order');

        $this->newIdsDescending();
        $response = $this->postJson($this->api("/lists/{$sourceId}/clone"));

        $response->assertStatus(201);
        $cloneId = (string) $response->json('id');
        $this->assertSame($expectedNames, array_column($response->json('items'), 'name'), 'the answer: the source order');
        $this->assertSame($expectedPositions, array_column($response->json('items'), 'position'), 'the answer: the effective positions');

        $createdAt = array_unique(array_column($this->itemRows($cloneId), 'created_at'));
        $this->assertSame(['2026-12-12 10:00:00'], array_values($createdAt), 'premise: every clone item was created in the same second');

        for ($read = 1; $read <= 3; $read++) {
            $shown = $this->shown($cloneId)['items'];
            $this->assertSame($expectedNames, array_column($shown, 'name'), "GET read {$read}: the source order");
            $this->assertSame($expectedPositions, array_column($shown, 'position'), "GET read {$read}: the effective positions are stored");
        }
    }

    #[Test]
    public function an_empty_list_clones_to_an_empty_list(): void
    {
        [$sourceId] = $this->makeList('Empty', []);

        $response = $this->postJson($this->api("/lists/{$sourceId}/clone"));

        $response->assertStatus(201);
        $cloneId = (string) $response->json('id');
        $this->assertNotSame($sourceId, $cloneId);
        $this->assertSame('Empty', $response->json('name'));
        $this->assertSame([], $response->json('items'));
        $this->assertSame([], $this->shown($cloneId)['items']);
        $this->assertSame(2, DB::table(self::LISTS)->count(), 'the source and its clone');
        $this->assertSame(0, DB::table(self::ITEMS)->count(), 'no item is made');
    }

    // ---------------------------------------------------------------
    // the two lists are independent
    // ---------------------------------------------------------------

    #[Test]
    public function changing_the_clone_leaves_the_original_unchanged_and_vice_versa(): void
    {
        [$sourceId, $sourceIds] = $this->makeList('Packing', ['Socks', 'Tent', 'Torch']);
        Carbon::setTestNow(Carbon::now()->addSeconds(5));
        $response = $this->postJson($this->api("/lists/{$sourceId}/clone"));
        $response->assertStatus(201);
        $cloneId = (string) $response->json('id');
        $cloneIds = array_column($response->json('items'), 'id', 'name');

        // Changes in the clone.
        $sourceRows = $this->itemRows($sourceId);
        $sourceList = $this->listRow($sourceId);
        Carbon::setTestNow(Carbon::now()->addSeconds(5));
        $this->patchJson($this->api("/lists/{$cloneId}/items/{$cloneIds['Tent']}"), ['name' => 'Big tent'])->assertOk();
        $this->deleteJson($this->api("/lists/{$cloneId}/items/{$cloneIds['Torch']}"))->assertStatus(204);
        $this->postJson($this->api("/lists/{$cloneId}/items"), ['name' => 'Rope'])->assertStatus(201);

        $this->assertSame(['Socks', 'Big tent', 'Rope'], array_column($this->shown($cloneId)['items'], 'name'), 'premise: the clone changed');
        $this->assertSame($sourceRows, $this->itemRows($sourceId), 'changing the clone: the original items are unchanged');
        $this->assertSame($sourceList, $this->listRow($sourceId), 'changing the clone: the original list is unchanged');
        $this->assertSame(['Socks', 'Tent', 'Torch'], array_column($this->shown($sourceId)['items'], 'name'), 'changing the clone: the original shows the same');

        // Changes in the original.
        $cloneRows = $this->itemRows($cloneId);
        $cloneList = $this->listRow($cloneId);
        Carbon::setTestNow(Carbon::now()->addSeconds(5));
        $this->patchJson($this->api("/lists/{$sourceId}/items/{$sourceIds['Socks']}"), ['name' => 'Wool socks'])->assertOk();
        $this->deleteJson($this->api("/lists/{$sourceId}/items/{$sourceIds['Tent']}"))->assertStatus(204);
        $this->putJson($this->api("/lists/{$sourceId}"), ['name' => 'Packing (old)', 'items' => [
            ['id' => $sourceIds['Torch'], 'name' => 'Torch'],
            ['id' => $sourceIds['Socks'], 'name' => 'Wool socks'],
        ]])->assertOk();

        $this->assertSame(['Torch', 'Wool socks'], array_column($this->shown($sourceId)['items'], 'name'), 'premise: the original changed');
        $this->assertSame($cloneRows, $this->itemRows($cloneId), 'changing the original: the clone items are unchanged');
        $this->assertSame($cloneList, $this->listRow($cloneId), 'changing the original: the clone list is unchanged');
        $this->assertSame(['Socks', 'Big tent', 'Rope'], array_column($this->shown($cloneId)['items'], 'name'), 'changing the original: the clone shows the same');
    }

    // ---------------------------------------------------------------
    // no list to clone
    // ---------------------------------------------------------------

    #[Test]
    public function cloning_an_unknown_or_removed_list_answers_the_list_404_and_creates_nothing(): void
    {
        [$removedId] = $this->makeList('Old', ['Gone']);
        DB::table(self::LISTS)->where('id', $removedId)->update(['deleted_at' => '2026-12-12 09:00:00']);

        foreach (['unknown' => (string) Str::uuid(), 'removed' => $removedId] as $context => $id) {
            $before = $this->snapshot();

            $response = $this->postJson($this->api("/lists/{$id}/clone"));

            $response->assertStatus(404);
            $this->assertSame(['message' => 'No list with this id.'], $response->json(), "{$context}: the 404 body");
            $this->assertStringNotContainsString('ClarionApp', $response->getContent(), "{$context}: the body names a PHP class");
            $this->assertStringNotContainsString('Model', $response->getContent(), "{$context}: the body names a PHP class");
            $this->assertSame($before, $this->snapshot(), "{$context}: nothing is created");
        }
    }
}
