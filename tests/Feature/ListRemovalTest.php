<?php

namespace Tests\Feature;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\RecordingMultiChain;
use Tests\TestCase;

/**
 * Removing a list (DELETE lists/{id}) removes each of its live items through
 * the model, so every removal is published and reaches the other nodes, and
 * then the list itself. Items removed earlier are left as they are.
 */
class ListRemovalTest extends TestCase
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

    private function itemRow(string $id): array
    {
        return (array) DB::table(self::ITEMS)->where('id', $id)->first();
    }

    private function snapshot(): array
    {
        return [
            'lists' => DB::table(self::LISTS)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            'items' => DB::table(self::ITEMS)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
        ];
    }

    #[Test]
    public function removing_a_list_removes_and_publishes_each_live_item_then_the_list(): void
    {
        [$listId, $ids] = $this->makeList('Groceries', ['Milk', 'Eggs', 'Bread']);
        [$otherId, $otherIds] = $this->makeList('Hardware', ['Nails']);

        // Eggs was removed earlier, on its own.
        Carbon::setTestNow(Carbon::now()->addSeconds(5));
        $this->deleteJson($this->api("/lists/{$listId}/items/{$ids['Eggs']}"))->assertStatus(204);
        $eggsBefore = $this->itemRow($ids['Eggs']);
        $nailsBefore = $this->itemRow($otherIds['Nails']);
        $otherListBefore = (array) DB::table(self::LISTS)->where('id', $otherId)->first();

        Carbon::setTestNow(Carbon::now()->addSeconds(5));
        $this->chain->reset();
        $response = $this->deleteJson($this->api("/lists/{$listId}"));

        $response->assertStatus(204);

        foreach (['Milk', 'Bread'] as $name) {
            $this->assertSame('2026-12-12 10:00:10', $this->itemRow($ids[$name])['deleted_at'], "{$name} is removed (soft delete)");
        }
        $this->assertSame($eggsBefore, $this->itemRow($ids['Eggs']), 'the item removed earlier is left as it was');
        $this->assertNotNull(DB::table(self::LISTS)->where('id', $listId)->value('deleted_at'), 'the list is removed');
        $this->assertSame($nailsBefore, $this->itemRow($otherIds['Nails']), "another list's item is untouched");
        $this->assertSame($otherListBefore, (array) DB::table(self::LISTS)->where('id', $otherId)->first(), 'another list is untouched');

        $published = $this->chain->payloads();
        $tables = array_map(fn (array $p) => $p['tableName'] ?? null, $published);
        $this->assertSame([self::ITEMS, self::ITEMS, self::LISTS], $tables, 'each live item, then the list');

        $itemIds = [];
        foreach (array_slice($published, 0, 2) as $payload) {
            $data = $payload['tableData'];
            $itemIds[] = $data['id'];
            $this->assertArrayHasKey('deleted_at', $data, "item {$data['id']}: the removal carries deleted_at");
            $this->assertNotNull($data['deleted_at'], "item {$data['id']}: the removal carries deleted_at");
            $this->assertArrayHasKey('position', $data, "item {$data['id']}: the payload carries its position");
        }
        $this->assertEqualsCanonicalizing([$ids['Milk'], $ids['Bread']], $itemIds, 'each live item once, and not the one removed earlier');

        $list = $published[2]['tableData'];
        $this->assertSame($listId, $list['id']);
        $this->assertNotNull($list['deleted_at'] ?? null, 'the list removal carries deleted_at');
    }

    #[Test]
    public function after_removal_the_list_is_not_shown(): void
    {
        [$listId] = $this->makeList('Groceries', ['Milk', 'Eggs']);
        [$otherId] = $this->makeList('Hardware', ['Nails']);

        $this->deleteJson($this->api("/lists/{$listId}"))->assertStatus(204);

        $index = $this->getJson($this->api('/lists'));
        $index->assertOk();
        $this->assertSame([$otherId], array_column($index->json(), 'id'), 'GET lists shows only the other list');
        $this->assertSame(['Nails'], array_column($index->json('0.items'), 'name'));

        $show = $this->getJson($this->api("/lists/{$listId}"));
        $show->assertStatus(404);
        $this->assertSame(['message' => 'No list with this id.'], $show->json());
    }

    #[Test]
    public function removing_an_unknown_or_removed_list_answers_the_list_404_and_changes_nothing(): void
    {
        [$removedId] = $this->makeList('Old', ['Gone']);
        DB::table(self::LISTS)->where('id', $removedId)->update(['deleted_at' => '2026-12-12 09:00:00']);
        $this->makeList('Groceries', ['Milk']);
        $this->chain->reset();

        foreach (['unknown' => (string) Str::uuid(), 'removed' => $removedId] as $context => $id) {
            $before = $this->snapshot();

            $response = $this->deleteJson($this->api("/lists/{$id}"));

            $response->assertStatus(404);
            $this->assertSame(['message' => 'No list with this id.'], $response->json(), "{$context}: the 404 body");
            $this->assertStringNotContainsString('ClarionApp', $response->getContent(), "{$context}: the body names a PHP class");
            $this->assertStringNotContainsString('Model', $response->getContent(), "{$context}: the body names a PHP class");
            $this->assertSame($before, $this->snapshot(), "{$context}: nothing changes");
            $this->assertSame([], $this->chain->published, "{$context}: nothing is published");
        }
    }
}
