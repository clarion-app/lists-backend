<?php

namespace Tests\Feature\Bridge;

use ClarionApp\ListsBackend\Models\Item;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Ramsey\Uuid\Uuid;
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

        // Ids are handed out in descending byte order, the opposite of the
        // order things are created in, so an order that fell back to how rows
        // happen to be read instead of the ids shows every time.
        $n = 0;
        Str::createUuidsUsing(function () use (&$n) {
            $n++;

            return Uuid::fromString(sprintf('%08x-0000-4000-8000-000000000000', 0xfffffff0 - $n));
        });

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
        Str::createUuidsNormally();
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

    // ---------------------------------------------------------------
    // different items moved on each node
    // ---------------------------------------------------------------

    #[Test]
    public function moves_of_different_items_on_each_node_are_both_kept(): void
    {
        $this->apart(
            $this->move('a', 'Butter', ['to' => 'first'], ['Butter', 'Milk', 'Eggs', 'Bread']),
            $this->move('b', 'Milk', ['to' => 'last'], ['Eggs', 'Bread', 'Butter', 'Milk']),
        );

        $this->assertBothShow(['Butter', 'Eggs', 'Bread', 'Milk'], [], 'Butter to first on A, then Milk to last on B');
    }

    #[Test]
    public function moves_of_different_items_on_each_node_are_both_kept_in_the_other_chain_order(): void
    {
        $this->apart(
            $this->move('b', 'Milk', ['to' => 'last'], ['Eggs', 'Bread', 'Butter', 'Milk']),
            $this->move('a', 'Butter', ['to' => 'first'], ['Butter', 'Milk', 'Eggs', 'Bread']),
        );

        $this->assertBothShow(['Butter', 'Eggs', 'Bread', 'Milk'], [], 'Milk to last on B, then Butter to first on A');
    }

    // ---------------------------------------------------------------
    // the same item moved to different places on each node
    // ---------------------------------------------------------------

    #[Test]
    public function the_same_item_moved_on_both_nodes_ends_where_the_later_move_put_it(): void
    {
        $this->apart(
            $this->move('a', 'Eggs', ['to' => 'first'], ['Eggs', 'Milk', 'Bread', 'Butter']),
            $this->move('b', 'Eggs', ['to' => 'last'], ['Milk', 'Bread', 'Butter', 'Eggs']),
        );

        $this->assertBothShow(['Milk', 'Bread', 'Butter', 'Eggs'], [], 'Eggs to first on A, then to last on B');
    }

    #[Test]
    public function the_same_item_moved_on_both_nodes_ends_where_the_later_move_put_it_in_the_other_chain_order(): void
    {
        $this->apart(
            $this->move('b', 'Eggs', ['to' => 'last'], ['Milk', 'Bread', 'Butter', 'Eggs']),
            $this->move('a', 'Eggs', ['to' => 'first'], ['Eggs', 'Milk', 'Bread', 'Butter']),
        );

        $this->assertBothShow(['Eggs', 'Milk', 'Bread', 'Butter'], [], 'Eggs to last on B, then to first on A');
    }

    // ---------------------------------------------------------------
    // two different items moved into the same gap
    // ---------------------------------------------------------------

    #[Test]
    public function two_items_moved_into_the_same_gap_on_each_node_settle_by_id(): void
    {
        $this->apart(
            $this->move('a', 'Bread', ['after' => $this->ids['Milk']], ['Milk', 'Bread', 'Eggs', 'Butter']),
            $this->move('b', 'Butter', ['after' => $this->ids['Milk']], ['Milk', 'Butter', 'Eggs', 'Bread']),
        );

        $this->assertBothShow(['Milk', ...$this->byId(['Bread', 'Butter']), 'Eggs'], [], 'Bread after Milk on A, then Butter after Milk on B');
    }

    #[Test]
    public function two_items_moved_into_the_same_gap_on_each_node_settle_by_id_in_the_other_chain_order(): void
    {
        $this->apart(
            $this->move('b', 'Butter', ['after' => $this->ids['Milk']], ['Milk', 'Butter', 'Eggs', 'Bread']),
            $this->move('a', 'Bread', ['after' => $this->ids['Milk']], ['Milk', 'Bread', 'Eggs', 'Butter']),
        );

        $this->assertBothShow(['Milk', ...$this->byId(['Bread', 'Butter']), 'Eggs'], [], 'Butter after Milk on B, then Bread after Milk on A');
    }

    // ---------------------------------------------------------------
    // a move into the middle on one node, an add on the other
    // ---------------------------------------------------------------

    #[Test]
    public function a_move_into_the_middle_and_an_add_on_the_other_node_are_both_kept(): void
    {
        $this->apart(
            $this->move('a', 'Milk', ['after' => $this->ids['Eggs']], ['Eggs', 'Milk', 'Bread', 'Butter']),
            $this->add('b', 'Jam'),
        );

        $this->assertBothShow(['Eggs', 'Milk', 'Bread', 'Butter', 'Jam'], [], 'Milk after Eggs on A, then Jam added on B');
    }

    #[Test]
    public function an_add_and_a_move_into_the_middle_on_the_other_node_are_both_kept(): void
    {
        $this->apart(
            $this->add('b', 'Jam'),
            $this->move('a', 'Milk', ['after' => $this->ids['Eggs']], ['Eggs', 'Milk', 'Bread', 'Butter']),
        );

        $this->assertBothShow(['Eggs', 'Milk', 'Bread', 'Butter', 'Jam'], [], 'Jam added on B, then Milk after Eggs on A');
    }

    // ---------------------------------------------------------------
    // a move to last on one node, an add on the other: ordered by each
    // node's own clock, whatever the chain order
    // ---------------------------------------------------------------

    /** @return array<string, array{0: string, 1: string, 2: bool, 3: string}> */
    public static function moveToLastAndAdd(): array
    {
        return [
            'move earlier, A publishes first'                => ['11:00:00', '11:00:05', true, 'move first'],
            'move earlier, B publishes first'                => ['11:00:00', '11:00:05', false, 'move first'],
            'A\'s clock ahead, A publishes first'            => ['11:00:05', '11:00:00', true, 'add first'],
            'A\'s clock ahead, B publishes first'            => ['11:00:05', '11:00:00', false, 'add first'],
            'the same microsecond, A publishes first'        => ['11:00:00', '11:00:00', true, 'by id'],
            'the same microsecond, B publishes first'        => ['11:00:00', '11:00:00', false, 'by id'],
        ];
    }

    #[Test]
    #[DataProvider('moveToLastAndAdd')]
    public function a_move_to_last_and_an_add_on_the_other_node_are_ordered_by_their_times(string $moveAt, string $addAt, bool $aFirst, string $expected): void
    {
        $moveToLast = function () use ($moveAt) {
            Carbon::setTestNow(Carbon::parse("2026-12-12 {$moveAt}.000000", 'UTC'));
            ($this->move('a', 'Milk', ['to' => 'last'], ['Eggs', 'Bread', 'Butter', 'Milk']))();
        };
        $addJam = function () use ($addAt) {
            Carbon::setTestNow(Carbon::parse("2026-12-12 {$addAt}.000000", 'UTC'));
            ($this->add('b', 'Jam'))();
        };

        if ($aFirst) {
            $moveToLast();
            $addJam();
        } else {
            $addJam();
            $moveToLast();
        }
        $this->nodes->replayOnBoth();

        $tail = match ($expected) {
            'move first' => ['Milk', 'Jam'],
            'add first'  => ['Jam', 'Milk'],
            'by id'      => $this->byId(['Milk', 'Jam']),
        };
        $this->assertBothShow(['Eggs', 'Bread', 'Butter', ...$tail], [], "Milk to last at {$moveAt} on A, Jam added at {$addAt} on B");
    }

    // ---------------------------------------------------------------
    // a re-spacing on one node, a move of a re-placed neighbour on the other
    // ---------------------------------------------------------------

    #[Test]
    public function a_re_spacing_later_in_the_chain_puts_the_neighbour_at_its_re_spaced_place_on_both_nodes(): void
    {
        [$p, $answer] = $this->respacingAgainstAMove(respacingFirst: false);

        // A's re-spacing is later: every row is where A left it, so the
        // neighbour moved to first on B is at A's re-spaced place.
        $this->assertBothShow($answer, [], 'P to first on B, then a re-spacing on A');
        $this->assertNotSame($this->ids[$p], $this->shownOn('a')['id'][0], 'the neighbour is not first');
    }

    #[Test]
    public function a_move_later_in_the_chain_than_a_re_spacing_puts_the_neighbour_where_the_move_put_it_on_both_nodes(): void
    {
        [$p, $answer] = $this->respacingAgainstAMove(respacingFirst: true);

        $expected = [$p, ...array_values(array_filter($answer, fn (string $n) => $n !== $p))];
        $this->assertBothShow($expected, [], 'a re-spacing on A, then P to first on B');
    }

    // ---------------------------------------------------------------
    // a rename published by a node still on the earlier version
    // ---------------------------------------------------------------

    #[Test]
    public function an_earlier_versions_whole_row_rename_after_a_move_is_applied_on_both_nodes(): void
    {
        $this->apart(
            $this->move('a', 'Eggs', ['to' => 'first'], ['Eggs', 'Milk', 'Bread', 'Butter']),
            $this->wholeRowRename('b', 'Eggs', 'Brown eggs'),
        );

        // The earlier version's rename carries the place it saw, so it puts
        // the move back; both nodes still agree.
        $this->assertBothShow(['Milk', 'Eggs', 'Bread', 'Butter'], ['Eggs' => 'Brown eggs'], 'move, then a whole-row rename');
        $this->assertLiveOnBoth('Eggs', 'move, then a whole-row rename');
    }

    #[Test]
    public function a_move_after_an_earlier_versions_whole_row_rename_is_applied_on_both_nodes(): void
    {
        $this->apart(
            $this->wholeRowRename('b', 'Eggs', 'Brown eggs'),
            $this->move('a', 'Eggs', ['to' => 'first'], ['Eggs', 'Milk', 'Bread', 'Butter']),
        );

        $this->assertBothShow(['Eggs', 'Milk', 'Bread', 'Butter'], ['Eggs' => 'Brown eggs'], 'a whole-row rename, then move');
        $this->assertLiveOnBoth('Eggs', 'a whole-row rename, then move');
    }

    // ---------------------------------------------------------------
    // a check mark held on one node, a rename or whole-list save on the other
    // ---------------------------------------------------------------

    /**
     * Eggs checked on node B as a check made there leaves the row (set on
     * B's row directly: its own payload is not part of these cases). Returns
     * B's raw done_at.
     */
    private function checkedOnBOnly(): string
    {
        $doneAt = '2026-12-12 09:30:00';
        DB::connection(TwoNodes::B)->table(self::ITEMS)->where('id', $this->ids['Eggs'])->update(['done_at' => $doneAt]);
        $this->assertNull(
            DB::connection(TwoNodes::A)->table(self::ITEMS)->where('id', $this->ids['Eggs'])->value('done_at'),
            'premise: node A holds Eggs unchecked'
        );

        return $doneAt;
    }

    /** @return array<string, mixed> Eggs' row on $node, all columns */
    private function eggsOn(string $node): array
    {
        return (array) DB::connection(TwoNodes::connection($node))->table(self::ITEMS)->where('id', $this->ids['Eggs'])->first();
    }

    #[Test]
    public function a_rename_on_one_node_keeps_the_check_mark_held_on_the_other(): void
    {
        $doneAt = $this->checkedOnBOnly();
        Carbon::setTestNow(Carbon::now()->addSeconds(10));

        $this->rename('a', 'Eggs', 'Brown eggs')();
        $this->nodes->replayOnBoth();

        $onB = $this->eggsOn('b');
        $this->assertSame('Brown eggs', $onB['name'], 'the rename applied on node B');
        $this->assertSame($doneAt, $onB['done_at'], 'node B keeps its own check mark after node A\'s rename');
    }

    #[Test]
    public function a_whole_list_save_that_renames_and_re_places_on_one_node_keeps_the_check_mark_held_on_the_other(): void
    {
        $doneAt = $this->checkedOnBOnly();
        Carbon::setTestNow(Carbon::now()->addSeconds(10));

        $this->saveWhole('a', ['Milk', 'Bread', 'Eggs', 'Butter'], ['Eggs' => 'Brown eggs'])();
        $published = $this->nodes->chain->payloadsForTable(self::ITEMS);
        $eggs = array_values(array_filter($published, fn (array $p) => ($p['tableData']['id'] ?? null) === $this->ids['Eggs']));
        $this->assertNotSame([], $eggs, 'premise: the save published Eggs');
        $last = end($eggs)['tableData'];
        $this->assertArrayHasKey('name', $last, 'premise: Eggs was renamed');
        $this->assertArrayHasKey('position', $last, 'premise: Eggs was re-placed');

        $this->nodes->replayOnBoth();

        $onA = $this->eggsOn('a');
        $onB = $this->eggsOn('b');
        $this->assertSame('Brown eggs', $onB['name'], 'the rename applied on node B');
        $this->assertSame((int) $onA['position'], (int) $onB['position'], 'the new place applied on node B');
        $this->assertSame($doneAt, $onB['done_at'], 'node B keeps its own check mark after node A\'s whole-list save');
    }

    // ---------------------------------------------------------------
    // more helpers
    // ---------------------------------------------------------------

    /** An add of $name through the route on $node; its id is kept under its name. */
    private function add(string $node, string $name): callable
    {
        return function () use ($node, $name) {
            $this->ids[$name] = $this->nodes->onNode($node, function () use ($name) {
                $response = $this->postJson($this->api("/lists/{$this->listId}/items"), ['name' => $name]);
                $response->assertStatus(201);

                return (string) $response->json('id');
            });
        };
    }

    /**
     * A rename as the earlier version published it: the model saved as a
     * whole, so the payload carries every column, the place included.
     */
    private function wholeRowRename(string $node, string $name, string $newName): callable
    {
        return fn () => $this->nodes->onNode($node, function () use ($name, $newName) {
            $item = Item::query()->whereKey($this->ids[$name])->firstOrFail();
            $item->name = $newName;
            $item->save();

            $payloads = $this->nodes->chain->payloadsForTable($item->getTable());
            $this->assertArrayHasKey('position', end($payloads)['tableData'], 'the earlier version\'s rename payload carries the place');
        });
    }

    /** @param list<string> $names @return list<string> the names in the byte order of their ids */
    private function byId(array $names): array
    {
        usort($names, fn (string $x, string $y) => strcmp($this->ids[$x], $this->ids[$y]));

        return $names;
    }

    private function positionOn(string $node, string $name): ?int
    {
        $position = DB::connection(TwoNodes::connection($node))->table(self::ITEMS)->where('id', $this->ids[$name])->value('position');

        return $position === null ? null : (int) $position;
    }

    /**
     * On a list of ten items created on A in one request, the gap after P
     * (the third item) is made to run out of room by moves on A, replayed on
     * both. Then, while apart, B moves P to first and A moves X after P, which
     * re-spaces and so re-places P. Both are published in the order asked,
     * and replayed on both nodes.
     *
     * @return array{0: string, 1: list<string>} P's name, and the order A's move answered
     */
    private function respacingAgainstAMove(bool $respacingFirst): array
    {
        $names = array_map(fn (int $i) => "Item {$i}", range(0, 9));
        [$this->listId, $this->ids] = $this->nodes->onNode('a', function () use ($names) {
            $response = $this->postJson($this->api('/lists'), ['name' => 'Long', 'items' => array_map(fn (string $n) => ['name' => $n], $names)]);
            $response->assertStatus(201);

            return [(string) $response->json('id'), array_column($response->json('items'), 'id', 'name')];
        });

        $p = 'Item 2';
        $x = 'Item 6';

        // Two items moved after P in turn: each move halves the gap after P.
        $filling = ['Item 8', 'Item 9'];
        $next = null;
        for ($i = 0; $i < 12; $i++) {
            $mover = $filling[$i % 2];
            $this->nodes->onNode('a', fn () => $this->postJson($this->api("/lists/{$this->listId}/items/{$this->ids[$mover]}/move"), ['after' => $this->ids[$p]])->assertOk());
            $next = $mover;
            if ($this->positionOn('a', $mover) - $this->positionOn('a', $p) < 2) {
                break;
            }
        }
        $this->nodes->replayOnBoth();

        foreach (['a', 'b'] as $node) {
            $order = $this->shownOn($node)['id'];
            $this->assertSame($this->ids[$next], $order[array_search($this->ids[$p], $order, true) + 1], "set-up on node {$node}: {$next} is right after P");
            $this->assertLessThan(2, $this->positionOn($node, $next) - $this->positionOn($node, $p), "set-up on node {$node}: the gap after P has no room left");
        }

        $other = $next === $filling[0] ? $filling[1] : $filling[0];
        $requested = ['Item 0', 'Item 1', $p, $x, $next, $other, 'Item 3', 'Item 4', 'Item 5', 'Item 7'];

        $answer = null;
        $respacing = function () use ($p, $x, $requested, &$answer) {
            $this->nodes->onNode('a', function () use ($p, $x, $requested, &$answer) {
                $before = $this->positionOn('a', $p);
                $response = $this->postJson($this->api("/lists/{$this->listId}/items/{$this->ids[$x]}/move"), ['after' => $this->ids[$p]]);
                $response->assertOk();
                $answer = array_map(fn (string $id) => array_search($id, $this->ids, true), array_column($response->json('items'), 'id'));

                $this->assertSame($requested, $answer, 'A\'s move answers the order asked for, X right after P');
                $this->assertNotSame($before, $this->positionOn('a', $p), 'A\'s move re-spaces and so re-places P');
            });
        };
        $toFirst = fn () => $this->nodes->onNode('b', function () use ($p) {
            $response = $this->postJson($this->api("/lists/{$this->listId}/items/{$this->ids[$p]}/move"), ['to' => 'first']);
            $response->assertOk();
            $this->assertSame($this->ids[$p], $response->json('items')[0]['id'], 'B\'s move puts P first');
        });

        $respacingFirst ? $this->apart($respacing, $toFirst) : $this->apart($toFirst, $respacing);

        return [$p, $answer];
    }
}
