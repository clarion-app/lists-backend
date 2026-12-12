<?php

namespace Tests\Feature\Bridge;

use ClarionApp\ListsBackend\Models\ItemList;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\TwoNodes;
use Tests\TestCase;

/**
 * Two nodes that changed the same list while apart show the same items in
 * the same order once both have applied the chain.
 *
 * The model of convergence is the chain's: every node's publications go into
 * one shared, ordered sequence, and every node, the publisher included,
 * applies that whole sequence in order through the real
 * datastream:new-block. Assertions are made only after both nodes have
 * replayed it (TwoNodes::replayOnBoth()).
 *
 * Ordering assumption: the sequence always holds a list's row before its
 * items' rows (the items table's foreign key, mirrored in the test tables,
 * refuses an item whose list is not there yet). Each case creates and
 * replays the list before any item of it is written on the other node.
 */
class ConvergenceTest extends TestCase
{
    private const ITEMS = 'clarion_app_lists_items';

    private TwoNodes $nodes;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-12 10:00:00.000000', 'UTC'));
        $this->nodes = new TwoNodes($this->enableRecordingBridge());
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

    /** Create a list on node A through the real route and let the chain carry it to both nodes. */
    private function listOnA(array $items = []): string
    {
        $listId = $this->nodes->onNode('a', function () use ($items) {
            $response = $this->postJson($this->api('/lists'), ['name' => 'Groceries', 'items' => $items]);
            $response->assertStatus(201);

            return (string) $response->json('id');
        });
        $this->nodes->replayOnBoth();

        return $listId;
    }

    /** Add one item on $node at the time the clock shows; returns its id. */
    private function addOn(string $node, string $listId, string $name): string
    {
        return $this->nodes->onNode($node, function () use ($listId, $name) {
            $response = $this->postJson($this->api("/lists/{$listId}/items"), ['name' => $name]);
            $response->assertStatus(201);

            return (string) $response->json('id');
        });
    }

    /** @return array{id: list<string>, name: list<string>, deleted_at: list<mixed>} what GET lists/{id} shows on $node */
    private function shownOn(string $node, string $listId): array
    {
        $items = $this->nodes->onNode($node, fn () => $this->getJson($this->api("/lists/{$listId}"))->assertOk()->json('items'));

        return [
            'id'         => array_column($items, 'id'),
            'name'       => array_column($items, 'name'),
            'deleted_at' => array_column($items, 'deleted_at'),
        ];
    }

    /** Both nodes show the same thing for the list; returns it. */
    private function assertSameOnBoth(string $listId, string $context): array
    {
        $a = $this->shownOn('a', $listId);
        $b = $this->shownOn('b', $listId);
        $this->assertSame($a, $b, "{$context}: node A and node B show the same items in the same order");

        return $a;
    }

    /** The item row as $node stores it. */
    private function rowOn(string $node, string $id): array
    {
        return (array) DB::connection(TwoNodes::connection($node))->table(self::ITEMS)->where('id', $id)->first();
    }

    // ---------------------------------------------------------------
    // adds while apart
    // ---------------------------------------------------------------

    #[Test]
    public function adds_on_two_nodes_while_apart_are_ordered_by_the_time_each_was_added(): void
    {
        $listId = $this->listOnA();

        // B's add reaches the chain first, but A's was made earlier.
        Carbon::setTestNow(Carbon::parse('2026-12-12 10:05:00.000000', 'UTC'));
        $b1 = $this->addOn('b', $listId, 'B1');
        Carbon::setTestNow(Carbon::parse('2026-12-12 10:04:00.000000', 'UTC'));
        $a1 = $this->addOn('a', $listId, 'A1');

        $this->nodes->replayOnBoth();

        $shown = $this->assertSameOnBoth($listId, 'adds while apart');
        $this->assertSame([$a1, $b1], $shown['id'], 'A1 (earlier) before B1');
        $this->assertSame(['A1', 'B1'], $shown['name']);
    }

    #[Test]
    public function adds_on_two_nodes_at_the_same_microsecond_are_ordered_by_id(): void
    {
        $listId = $this->listOnA();

        Carbon::setTestNow(Carbon::parse('2026-12-12 10:05:00.123456', 'UTC'));
        $a1 = $this->addOn('a', $listId, 'A1');
        $b1 = $this->addOn('b', $listId, 'B1');
        $this->assertSame($this->rowOn('a', $a1)['position'], $this->rowOn('b', $b1)['position'], 'both adds have the same position');

        $this->nodes->replayOnBoth();

        $expected = [$a1, $b1];
        sort($expected, SORT_STRING);
        $shown = $this->assertSameOnBoth($listId, 'same microsecond');
        $this->assertSame($expected, $shown['id'], 'equal positions in id byte order');
    }

    // ---------------------------------------------------------------
    // items without a position
    // ---------------------------------------------------------------

    #[Test]
    public function items_without_a_position_are_in_the_same_order_on_both_nodes(): void
    {
        $listId = $this->listOnA();

        // Old code on node A: the items of one save are created in the same
        // second, without a position; the ids are not in creation order.
        $ids = [
            'Milk'  => 'c0000000-0000-4000-8000-000000000000',
            'Eggs'  => '30000000-0000-4000-8000-000000000000',
            'Bread' => '80000000-0000-4000-8000-000000000000',
        ];
        $this->nodes->onNode('a', function () use ($listId, $ids) {
            Carbon::setTestNow(Carbon::parse('2026-12-12 09:00:00.400000', 'UTC'));
            $list = ItemList::query()->findOrFail($listId);
            foreach ($ids as $name => $id) {
                \ClarionApp\ListsBackend\Models\Item::unguarded(fn () => $list->items()->create(['id' => $id, 'name' => $name]));
            }
        });

        $this->nodes->replayOnBoth();

        foreach ($ids as $id) {
            $this->assertNull($this->rowOn('a', $id)['position']);
            $this->assertNull($this->rowOn('b', $id)['position']);
        }
        $shown = $this->assertSameOnBoth($listId, 'same-second items without a position');
        $this->assertSame([$ids['Eggs'], $ids['Bread'], $ids['Milk']], $shown['id'], 'same second, by id');
    }

    #[Test]
    public function an_item_published_by_old_code_applies_on_both_nodes_and_takes_its_creation_order(): void
    {
        $listId = $this->listOnA();

        Carbon::setTestNow(Carbon::parse('2026-12-12 10:00:05.000000', 'UTC'));
        $placed = $this->addOn('a', $listId, 'Placed');

        // Node B runs old code and its clock is behind: it creates an item
        // the old way ($list->items()->create($entry)), which publishes the
        // row with no position key and no deleted_at key.
        $old = $this->nodes->onNode('b', function () use ($listId) {
            Carbon::setTestNow(Carbon::parse('2026-12-12 10:00:01.000000', 'UTC'));
            $list = ItemList::query()->findOrFail($listId);

            return (string) $list->items()->create(['name' => 'Old'])->getKey();
        });

        $payload = collect($this->nodes->chain->payloads())->last();
        $this->assertSame(self::ITEMS, $payload['tableName']);
        $this->assertSame($old, $payload['tableData']['id']);
        $this->assertArrayNotHasKey('position', $payload['tableData'], 'shaped as old code publishes it');
        $this->assertArrayNotHasKey('deleted_at', $payload['tableData'], 'shaped as old code publishes it');

        $this->nodes->replayOnBoth();

        $this->assertNull($this->rowOn('a', $old)['position'], 'stored without a position on A');
        $this->assertNull($this->rowOn('b', $old)['position'], 'stored without a position on B');
        $shown = $this->assertSameOnBoth($listId, 'old-code payload');
        $this->assertSame([$old, $placed], $shown['id'], 'the old item (10:00:01) before the placed one (10:00:05)');
    }

    // ---------------------------------------------------------------
    // a rename on one node, a removal of the same item on the other
    // ---------------------------------------------------------------

    #[Test]
    public function a_rename_then_a_remove_of_the_same_item_leaves_it_removed_on_both_nodes(): void
    {
        $listId = $this->listOnA([['name' => 'Milk'], ['name' => 'Eggs'], ['name' => 'Bread']]);
        [$milk, $eggs, $bread] = $this->shownOn('a', $listId)['id'];

        Carbon::setTestNow(Carbon::now()->addSeconds(10));
        $this->nodes->onNode('a', fn () => $this->patchJson($this->api("/lists/{$listId}/items/{$eggs}"), ['name' => 'Brown eggs'])->assertOk());
        Carbon::setTestNow(Carbon::now()->addSeconds(10));
        $this->nodes->onNode('b', fn () => $this->deleteJson($this->api("/lists/{$listId}/items/{$eggs}"))->assertStatus(204));

        $this->nodes->replayOnBoth();

        $shown = $this->assertSameOnBoth($listId, 'rename then remove');
        $this->assertSame([$milk, $bread], $shown['id']);
        $this->assertSame($this->rowOn('a', $eggs), $this->rowOn('b', $eggs), 'the item row is the same on both nodes');
        $this->assertNotNull($this->rowOn('a', $eggs)['deleted_at'], 'the later payload (the removal) wins');
    }

    #[Test]
    public function a_remove_then_a_rename_of_the_same_item_leaves_it_renamed_on_both_nodes(): void
    {
        $listId = $this->listOnA([['name' => 'Milk'], ['name' => 'Eggs'], ['name' => 'Bread']]);
        [$milk, $eggs, $bread] = $this->shownOn('a', $listId)['id'];

        Carbon::setTestNow(Carbon::now()->addSeconds(10));
        $this->nodes->onNode('b', fn () => $this->deleteJson($this->api("/lists/{$listId}/items/{$eggs}"))->assertStatus(204));
        Carbon::setTestNow(Carbon::now()->addSeconds(10));
        $this->nodes->onNode('a', fn () => $this->patchJson($this->api("/lists/{$listId}/items/{$eggs}"), ['name' => 'Brown eggs'])->assertOk());

        $this->nodes->replayOnBoth();

        $shown = $this->assertSameOnBoth($listId, 'remove then rename');
        $this->assertSame([$milk, $eggs, $bread], $shown['id'], 'the renamed item keeps its one place');
        $this->assertSame(['Milk', 'Brown eggs', 'Bread'], $shown['name']);
        $this->assertSame([null, null, null], $shown['deleted_at']);
        $this->assertSame($this->rowOn('a', $eggs), $this->rowOn('b', $eggs), 'the item row is the same on both nodes');
    }
}
