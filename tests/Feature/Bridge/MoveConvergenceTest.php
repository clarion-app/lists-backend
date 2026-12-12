<?php

namespace Tests\Feature\Bridge;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\TwoNodes;
use Tests\TestCase;

/**
 * Changes of place made on two nodes while apart are merged item by item.
 *
 * The model of convergence is the chain's: every node's publications go into
 * one shared, ordered sequence, and every node, the publisher included,
 * applies that whole sequence in order through the real
 * datastream:new-block. Assertions are made only after both nodes have
 * replayed it. Each case runs in both chain orders: whichever node acts first
 * publishes first.
 *
 * Every case starts from Milk, Eggs, Bread, Butter created on node A in one
 * request and replayed on both nodes (the list's payload before its items').
 */
class MoveConvergenceTest extends TestCase
{
    private const ITEMS = 'clarion_app_lists_items';

    private TwoNodes $nodes;
    private string $listId;
    /** @var array<string, string> name => id */
    private array $ids;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-12 10:00:00.000000', 'UTC'));
        $this->nodes = new TwoNodes($this->enableRecordingBridge());
        $this->signIn();

        [$this->listId, $this->ids] = $this->nodes->onNode('a', function () {
            $response = $this->postJson($this->api('/lists'), ['name' => 'Groceries', 'items' => [
                ['name' => 'Milk'], ['name' => 'Eggs'], ['name' => 'Bread'], ['name' => 'Butter'],
            ]]);
            $response->assertStatus(201);

            return [(string) $response->json('id'), array_column($response->json('items'), 'id', 'name')];
        });
        $this->nodes->replayOnBoth();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ---------------------------------------------------------------
    // helpers
    // ---------------------------------------------------------------

    /** Run the two changes while apart, $first reaching the chain first, then replay on both nodes. */
    private function apart(callable $first, callable $second): void
    {
        Carbon::setTestNow(Carbon::now()->addSeconds(10));
        $first();
        Carbon::setTestNow(Carbon::now()->addSeconds(10));
        $second();

        $this->nodes->replayOnBoth();
    }

    /** A whole-list save on $node sending every item with its id, in $order, with $names overriding names. */
    private function saveWhole(string $node, array $order, array $names = []): callable
    {
        return fn () => $this->nodes->onNode($node, fn () => $this->putJson($this->api("/lists/{$this->listId}"), [
            'name'  => 'Groceries',
            'items' => array_map(fn (string $name) => ['id' => $this->ids[$name], 'name' => $names[$name] ?? $name], $order),
        ])->assertOk());
    }

    private function remove(string $node, string $name): callable
    {
        return fn () => $this->nodes->onNode($node, fn () => $this->deleteJson($this->api("/lists/{$this->listId}/items/{$this->ids[$name]}"))->assertStatus(204));
    }

    private function rename(string $node, string $name, string $newName): callable
    {
        return fn () => $this->nodes->onNode($node, fn () => $this->patchJson($this->api("/lists/{$this->listId}/items/{$this->ids[$name]}"), ['name' => $newName])->assertOk());
    }

    /**
     * A move of $name through the route on $node; its own answer must show
     * the item at the place asked for ($expected, original names in order).
     */
    private function move(string $node, string $name, array $place, array $expected): callable
    {
        return fn () => $this->nodes->onNode($node, function () use ($node, $name, $place, $expected) {
            $response = $this->postJson($this->api("/lists/{$this->listId}/items/{$this->ids[$name]}/move"), $place);
            $response->assertStatus(200);
            $this->assertSame(
                array_map(fn (string $n) => $this->ids[$n], $expected),
                array_column($response->json('items'), 'id'),
                "the move of {$name} on node {$node} answers the list in its new order"
            );
        });
    }

    /** @return array{id: list<string>, name: list<string>} what GET lists/{id} shows on $node */
    private function shownOn(string $node): array
    {
        $items = $this->nodes->onNode($node, fn () => $this->getJson($this->api("/lists/{$this->listId}"))->assertOk()->json('items'));

        return ['id' => array_column($items, 'id'), 'name' => array_column($items, 'name')];
    }

    /** Every item row of the list on $node, all columns, by id. */
    private function rowsOn(string $node): array
    {
        return DB::connection(TwoNodes::connection($node))->table(self::ITEMS)
            ->where('item_list_id', $this->listId)->orderBy('id')->get()
            ->map(fn ($row) => (array) $row)->all();
    }

    /**
     * Both nodes show $names in that order with the expected ids, and hold
     * byte-identical item rows.
     *
     * @param list<string> $order the original names, in the expected order
     * @param array<string, string> $names original name => shown name
     */
    private function assertBothShow(array $order, array $names, string $context): void
    {
        $a = $this->shownOn('a');
        $b = $this->shownOn('b');

        $this->assertSame(array_map(fn (string $n) => $this->ids[$n], $order), $a['id'], "{$context}: node A shows the expected items in order");
        $this->assertSame(array_map(fn (string $n) => $names[$n] ?? $n, $order), $a['name'], "{$context}: node A shows the expected names");
        $this->assertSame($a, $b, "{$context}: node A and node B show the same ids, names and order");
        $this->assertSame($this->rowsOn('a'), $this->rowsOn('b'), "{$context}: the item rows are byte-identical on both nodes");
    }

    private function assertRemovedOnBoth(string $name, string $context): void
    {
        foreach (['a', 'b'] as $node) {
            $row = (array) DB::connection(TwoNodes::connection($node))->table(self::ITEMS)->where('id', $this->ids[$name])->first();
            $this->assertNotNull($row['deleted_at'] ?? null, "{$context}: {$name} is removed on node {$node}");
        }
    }

    private function assertLiveOnBoth(string $name, string $context): void
    {
        foreach (['a', 'b'] as $node) {
            $row = (array) DB::connection(TwoNodes::connection($node))->table(self::ITEMS)->where('id', $this->ids[$name])->first();
            $this->assertArrayHasKey('deleted_at', $row, "{$context}: {$name} is stored on node {$node}");
            $this->assertNull($row['deleted_at'], "{$context}: {$name} is live on node {$node}");
        }
    }

    // ---------------------------------------------------------------
    // (a) a whole-list save that only re-places Eggs, a removal of Eggs
    // ---------------------------------------------------------------

    #[Test]
    public function a_re_placing_save_then_a_removal_leaves_the_item_removed_on_both_nodes(): void
    {
        $this->apart(
            $this->saveWhole('a', ['Milk', 'Bread', 'Eggs', 'Butter']),
            $this->remove('b', 'Eggs'),
        );

        $this->assertBothShow(['Milk', 'Bread', 'Butter'], [], 're-placing save, then removal');
        $this->assertRemovedOnBoth('Eggs', 're-placing save, then removal');
    }

    #[Test]
    public function a_removal_then_a_re_placing_save_leaves_the_item_removed_on_both_nodes(): void
    {
        $this->apart(
            $this->remove('b', 'Eggs'),
            $this->saveWhole('a', ['Milk', 'Bread', 'Eggs', 'Butter']),
        );

        $this->assertBothShow(['Milk', 'Bread', 'Butter'], [], 'removal, then re-placing save');
        $this->assertRemovedOnBoth('Eggs', 'removal, then re-placing save');
    }

    // ---------------------------------------------------------------
    // (b) a whole-list save that renames Eggs, a removal of Eggs
    // ---------------------------------------------------------------

    #[Test]
    public function a_renaming_save_then_a_removal_leaves_the_item_removed_on_both_nodes(): void
    {
        $this->apart(
            $this->saveWhole('a', ['Milk', 'Eggs', 'Bread', 'Butter'], ['Eggs' => 'Brown eggs']),
            $this->remove('b', 'Eggs'),
        );

        $this->assertBothShow(['Milk', 'Bread', 'Butter'], [], 'renaming save, then removal');
        $this->assertRemovedOnBoth('Eggs', 'renaming save, then removal: the later payload wins');
    }

    #[Test]
    public function a_removal_then_a_renaming_save_leaves_the_item_renamed_and_live_on_both_nodes(): void
    {
        $this->apart(
            $this->remove('b', 'Eggs'),
            $this->saveWhole('a', ['Milk', 'Eggs', 'Bread', 'Butter'], ['Eggs' => 'Brown eggs']),
        );

        $this->assertBothShow(['Milk', 'Eggs', 'Bread', 'Butter'], ['Eggs' => 'Brown eggs'], 'removal, then renaming save');
        $this->assertLiveOnBoth('Eggs', 'removal, then renaming save: the later payload wins');
    }

    // ---------------------------------------------------------------
    // (c) a whole-list save that only re-places Eggs, a rename of Eggs
    // ---------------------------------------------------------------

    #[Test]
    public function a_re_placing_save_then_a_rename_keeps_both_on_both_nodes(): void
    {
        $this->apart(
            $this->saveWhole('a', ['Milk', 'Bread', 'Eggs', 'Butter']),
            $this->rename('b', 'Eggs', 'Brown eggs'),
        );

        $this->assertBothShow(['Milk', 'Bread', 'Eggs', 'Butter'], ['Eggs' => 'Brown eggs'], 're-placing save, then rename');
        $this->assertLiveOnBoth('Eggs', 're-placing save, then rename');
    }

    #[Test]
    public function a_rename_then_a_re_placing_save_keeps_both_on_both_nodes(): void
    {
        $this->apart(
            $this->rename('b', 'Eggs', 'Brown eggs'),
            $this->saveWhole('a', ['Milk', 'Bread', 'Eggs', 'Butter']),
        );

        $this->assertBothShow(['Milk', 'Bread', 'Eggs', 'Butter'], ['Eggs' => 'Brown eggs'], 'rename, then re-placing save');
        $this->assertLiveOnBoth('Eggs', 'rename, then re-placing save');
    }

    // ---------------------------------------------------------------
    // a move of Eggs, a removal of Eggs
    // ---------------------------------------------------------------

    #[Test]
    public function a_move_then_a_removal_leaves_the_item_removed_on_both_nodes(): void
    {
        $this->apart(
            $this->move('a', 'Eggs', ['to' => 'first'], ['Eggs', 'Milk', 'Bread', 'Butter']),
            $this->remove('b', 'Eggs'),
        );

        $this->assertBothShow(['Milk', 'Bread', 'Butter'], [], 'move, then removal');
        $this->assertRemovedOnBoth('Eggs', 'move, then removal');
    }

    #[Test]
    public function a_removal_then_a_move_leaves_the_item_removed_on_both_nodes(): void
    {
        $this->apart(
            $this->remove('b', 'Eggs'),
            $this->move('a', 'Eggs', ['to' => 'first'], ['Eggs', 'Milk', 'Bread', 'Butter']),
        );

        $this->assertBothShow(['Milk', 'Bread', 'Butter'], [], 'removal, then move');
        $this->assertRemovedOnBoth('Eggs', 'removal, then move: a move never brings an item back');
    }

    // ---------------------------------------------------------------
    // a move of Eggs, a rename of Eggs
    // ---------------------------------------------------------------

    #[Test]
    public function a_move_then_a_rename_keeps_both_on_both_nodes(): void
    {
        $this->apart(
            $this->move('a', 'Eggs', ['to' => 'first'], ['Eggs', 'Milk', 'Bread', 'Butter']),
            $this->rename('b', 'Eggs', 'Brown eggs'),
        );

        $this->assertBothShow(['Eggs', 'Milk', 'Bread', 'Butter'], ['Eggs' => 'Brown eggs'], 'move, then rename');
        $this->assertLiveOnBoth('Eggs', 'move, then rename');
    }

    #[Test]
    public function a_rename_then_a_move_keeps_both_on_both_nodes(): void
    {
        $this->apart(
            $this->rename('b', 'Eggs', 'Brown eggs'),
            $this->move('a', 'Eggs', ['to' => 'first'], ['Eggs', 'Milk', 'Bread', 'Butter']),
        );

        $this->assertBothShow(['Eggs', 'Milk', 'Bread', 'Butter'], ['Eggs' => 'Brown eggs'], 'rename, then move');
        $this->assertLiveOnBoth('Eggs', 'rename, then move');
    }
}
