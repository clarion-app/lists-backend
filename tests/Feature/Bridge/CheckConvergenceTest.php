<?php

namespace Tests\Feature\Bridge;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Ramsey\Uuid\Uuid;
use Tests\Support\TwoNodes;
use Tests\TestCase;

/**
 * Check marks made on two nodes while apart are merged item by item.
 *
 * The model of convergence is the chain's: every node's publications go into
 * one shared, ordered sequence, and every node, the publisher included,
 * applies that whole sequence in order through the real
 * datastream:new-block. Assertions are made only after both nodes have
 * replayed it. Where the order matters, a case runs in both chain orders:
 * whichever node acts first publishes first.
 *
 * Each node has its own clock, an hour and a few seconds apart, so the time
 * a check records shows which node made it. The clocks decide nothing: the
 * payload later in the chain wins, whatever time it carries.
 *
 * Every case starts from Milk, Eggs, Bread, Butter created on node A in one
 * request and replayed on both nodes (the list's payload before its items').
 */
class CheckConvergenceTest extends TestCase
{
    private const ITEMS = 'clarion_app_lists_items';

    private TwoNodes $nodes;
    private string $listId;
    /** @var array<string, string> name => id */
    private array $ids;

    /** @var array<string, Carbon> node => its clock */
    private array $clocks;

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

        $this->clocks = [
            'a' => Carbon::parse('2026-12-12 10:00:00', 'UTC'),
            'b' => Carbon::parse('2026-12-12 11:00:07', 'UTC'),
        ];
        Carbon::setTestNow($this->clocks['a']);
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

    /**
     * Run $fn on $node with that node's clock ten seconds further on.
     * Returns the stored literal of the time the node's clock showed.
     */
    private function onNodeAtItsTime(string $node, callable $fn): string
    {
        $this->clocks[$node] = $this->clocks[$node]->copy()->addSeconds(10);
        Carbon::setTestNow($this->clocks[$node]);
        $this->nodes->onNode($node, $fn);

        return $this->clocks[$node]->format('Y-m-d H:i:s');
    }

    /**
     * A check of $name through the route on $node; its own answer shows the
     * item done with the node's time. Returns that time's stored literal.
     */
    private function check(string $node, string $name): string
    {
        return $this->onNodeAtItsTime($node, function () use ($node, $name) {
            $response = $this->postJson($this->api("/lists/{$this->listId}/items/{$this->ids[$name]}/check"));
            $response->assertStatus(200);
            $item = self::itemIn($response->json(), $this->ids[$name]);
            $this->assertTrue($item['done'] ?? null, "the check of {$name} on node {$node} answers it done");
            $this->assertSame(
                $this->clocks[$node]->format('Y-m-d\TH:i:s\Z'),
                $item['done_at'] ?? null,
                "the check of {$name} on node {$node} answers the node's time"
            );
        });
    }

    private function uncheck(string $node, string $name): void
    {
        $this->onNodeAtItsTime($node, function () use ($node, $name) {
            $response = $this->postJson($this->api("/lists/{$this->listId}/items/{$this->ids[$name]}/uncheck"));
            $response->assertStatus(200);
            $item = self::itemIn($response->json(), $this->ids[$name]);
            $this->assertFalse($item['done'] ?? null, "the uncheck of {$name} on node {$node} answers it not done");
            $this->assertArrayHasKey('done_at', $item, "the uncheck of {$name} on node {$node} answers done_at");
            $this->assertNull($item['done_at'], "the uncheck of {$name} on node {$node} answers no time");
        });
    }

    private function rename(string $node, string $name, string $newName): void
    {
        $this->onNodeAtItsTime($node, fn () => $this->patchJson(
            $this->api("/lists/{$this->listId}/items/{$this->ids[$name]}"),
            ['name' => $newName]
        )->assertOk());
    }

    private function moveLast(string $node, string $name): void
    {
        $this->onNodeAtItsTime($node, fn () => $this->postJson(
            $this->api("/lists/{$this->listId}/items/{$this->ids[$name]}/move"),
            ['to' => 'last']
        )->assertOk());
    }

    private function remove(string $node, string $name): void
    {
        $this->onNodeAtItsTime($node, fn () => $this->deleteJson(
            $this->api("/lists/{$this->listId}/items/{$this->ids[$name]}")
        )->assertStatus(204));
    }

    private static function itemIn(array $list, string $itemId): array
    {
        foreach ($list['items'] ?? [] as $item) {
            if (($item['id'] ?? null) === $itemId) {
                return $item;
            }
        }

        return [];
    }

    private static function iso(string $raw): string
    {
        return Carbon::createFromFormat('Y-m-d H:i:s', $raw, 'UTC')->format('Y-m-d\TH:i:s\Z');
    }

    /** What GET lists/{id} answers on $node. */
    private function shownOn(string $node): array
    {
        return $this->nodes->onNode($node, fn () => $this->getJson($this->api("/lists/{$this->listId}"))->assertOk()->json());
    }

    /** Every item row of the list on $node, all columns, by id. */
    private function rowsOn(string $node): array
    {
        return DB::connection(TwoNodes::connection($node))->table(self::ITEMS)
            ->where('item_list_id', $this->listId)->orderBy('id')->get()
            ->map(fn ($row) => (array) $row)->all();
    }

    /**
     * After the replay, both nodes show the items of $expected in that order,
     * with the names and done times given, and the matching progress; they
     * answer the same ids, names, order, done states, times and progress,
     * and hold byte-identical item rows.
     *
     * @param array<string, array{0: string, 1: ?string}> $expected original name => [shown name, stored done_at literal or null], in order
     */
    private function assertBothShow(array $expected, string $context): void
    {
        $this->nodes->replayOnBoth();

        $a = $this->shownOn('a');
        $b = $this->shownOn('b');

        $items = $a['items'] ?? [];
        $this->assertSame(
            array_map(fn (string $n) => $this->ids[$n], array_keys($expected)),
            array_column($items, 'id'),
            "{$context}: node A shows the expected items in order"
        );
        $this->assertSame(array_column(array_values($expected), 0), array_column($items, 'name'), "{$context}: node A shows the expected names");
        foreach ($expected as $name => [, $raw]) {
            $item = self::itemIn($a, $this->ids[$name]);
            $this->assertSame($raw !== null, $item['done'] ?? 'missing', "{$context}: {$name}'s done state");
            $this->assertArrayHasKey('done_at', $item, "{$context}: {$name} carries done_at");
            $this->assertSame($raw === null ? null : self::iso($raw), $item['done_at'], "{$context}: {$name}'s completion time");
        }
        $done = count(array_filter($expected, fn (array $e) => $e[1] !== null));
        $this->assertSame(['done' => $done, 'total' => count($expected)], $a['progress'] ?? null, "{$context}: progress");

        $this->assertSame(
            self::comparable($a),
            self::comparable($b),
            "{$context}: node A and node B answer the same ids, names, order, done states, times and progress"
        );
        $this->assertSame($this->rowsOn('a'), $this->rowsOn('b'), "{$context}: the item rows are byte-identical on both nodes");
    }

    /** The parts of a list answer both nodes must agree on. */
    private static function comparable(array $list): array
    {
        return [
            'items'    => array_map(fn (array $i) => [
                'id'      => $i['id'] ?? null,
                'name'    => $i['name'] ?? null,
                'done'    => $i['done'] ?? 'missing',
                'done_at' => array_key_exists('done_at', $i) ? $i['done_at'] : 'missing',
            ], $list['items'] ?? []),
            'progress' => $list['progress'] ?? null,
        ];
    }

    private function assertRemovedOnBoth(string $name, string $context): void
    {
        foreach (['a', 'b'] as $node) {
            $row = (array) DB::connection(TwoNodes::connection($node))->table(self::ITEMS)->where('id', $this->ids[$name])->first();
            $this->assertNotNull($row['deleted_at'] ?? null, "{$context}: {$name} is removed on node {$node}");
        }
    }

    // ---------------------------------------------------------------
    // (1) different items checked on each node
    // ---------------------------------------------------------------

    #[Test]
    public function different_items_checked_on_each_node_are_both_checked_with_their_own_times(): void
    {
        $milk = $this->check('a', 'Milk');
        $eggs = $this->check('b', 'Eggs');

        $this->assertBothShow([
            'Milk'   => ['Milk', $milk],
            'Eggs'   => ['Eggs', $eggs],
            'Bread'  => ['Bread', null],
            'Butter' => ['Butter', null],
        ], 'Milk on A, then Eggs on B');
    }

    #[Test]
    public function different_items_checked_on_each_node_converge_in_the_other_order_too(): void
    {
        $eggs = $this->check('b', 'Eggs');
        $milk = $this->check('a', 'Milk');

        $this->assertBothShow([
            'Milk'   => ['Milk', $milk],
            'Eggs'   => ['Eggs', $eggs],
            'Bread'  => ['Bread', null],
            'Butter' => ['Butter', null],
        ], 'Eggs on B, then Milk on A');
    }

    // ---------------------------------------------------------------
    // (2) unchecked on A; unchecked and checked again on B
    // ---------------------------------------------------------------

    /** Milk checked on A before the nodes part, replayed on both. */
    private function milkCheckedBeforeParting(): void
    {
        $this->check('a', 'Milk');
        $this->nodes->replayOnBoth();
        $this->assertNotNull(DB::connection(TwoNodes::B)->table(self::ITEMS)->where('id', $this->ids['Milk'])->value('done_at'), 'premise: B holds the check');
    }

    #[Test]
    public function a_check_on_b_later_in_the_chain_than_an_uncheck_on_a_leaves_the_item_checked_with_bs_time(): void
    {
        $this->milkCheckedBeforeParting();

        $this->uncheck('a', 'Milk');
        $this->uncheck('b', 'Milk');
        $bTime = $this->check('b', 'Milk');

        $this->assertBothShow([
            'Milk'   => ['Milk', $bTime],
            'Eggs'   => ['Eggs', null],
            'Bread'  => ['Bread', null],
            'Butter' => ['Butter', null],
        ], 'uncheck on A, then uncheck and check on B');
    }

    #[Test]
    public function an_uncheck_on_a_later_in_the_chain_than_a_check_on_b_leaves_the_item_unchecked(): void
    {
        $this->milkCheckedBeforeParting();

        $this->uncheck('b', 'Milk');
        $this->check('b', 'Milk');
        $this->uncheck('a', 'Milk');

        $this->assertBothShow([
            'Milk'   => ['Milk', null],
            'Eggs'   => ['Eggs', null],
            'Bread'  => ['Bread', null],
            'Butter' => ['Butter', null],
        ], 'uncheck and check on B, then uncheck on A');
    }

    // ---------------------------------------------------------------
    // (3) the same item checked on both nodes
    // ---------------------------------------------------------------

    #[Test]
    public function the_same_item_checked_on_both_nodes_keeps_the_time_of_the_later_payload(): void
    {
        $this->check('a', 'Eggs');
        $bTime = $this->check('b', 'Eggs');

        $this->assertBothShow([
            'Milk'   => ['Milk', null],
            'Eggs'   => ['Eggs', $bTime],
            'Bread'  => ['Bread', null],
            'Butter' => ['Butter', null],
        ], 'Eggs on A, then on B');
    }

    #[Test]
    public function the_later_payload_wins_even_when_it_carries_the_earlier_clock(): void
    {
        // B's clock is an hour ahead of A's; A's check reaches the chain last.
        $bTime = $this->check('b', 'Eggs');
        $aTime = $this->check('a', 'Eggs');
        $this->assertLessThan($bTime, $aTime, 'premise: the later payload carries the earlier time');

        $this->assertBothShow([
            'Milk'   => ['Milk', null],
            'Eggs'   => ['Eggs', $aTime],
            'Bread'  => ['Bread', null],
            'Butter' => ['Butter', null],
        ], 'Eggs on B, then on A');
    }

    // ---------------------------------------------------------------
    // (5) a check on A, a rename or a move of the same item on B
    // ---------------------------------------------------------------

    #[Test]
    public function a_check_and_a_rename_of_the_same_item_both_survive_in_either_order(): void
    {
        $milk = $this->check('a', 'Milk');
        $this->rename('b', 'Milk', 'Oat milk');

        $this->assertBothShow([
            'Milk'   => ['Oat milk', $milk],
            'Eggs'   => ['Eggs', null],
            'Bread'  => ['Bread', null],
            'Butter' => ['Butter', null],
        ], 'check on A, then rename on B');
    }

    #[Test]
    public function a_rename_and_a_check_of_the_same_item_both_survive_in_the_other_order(): void
    {
        $this->rename('b', 'Milk', 'Oat milk');
        $milk = $this->check('a', 'Milk');

        $this->assertBothShow([
            'Milk'   => ['Oat milk', $milk],
            'Eggs'   => ['Eggs', null],
            'Bread'  => ['Bread', null],
            'Butter' => ['Butter', null],
        ], 'rename on B, then check on A');
    }

    #[Test]
    public function a_check_and_a_move_of_the_same_item_both_survive(): void
    {
        $milk = $this->check('a', 'Milk');
        $this->moveLast('b', 'Milk');

        $this->assertBothShow([
            'Eggs'   => ['Eggs', null],
            'Bread'  => ['Bread', null],
            'Butter' => ['Butter', null],
            'Milk'   => ['Milk', $milk],
        ], 'check on A, then move on B');
    }

    #[Test]
    public function a_move_and_a_check_of_the_same_item_both_survive_in_the_other_order(): void
    {
        $this->moveLast('b', 'Milk');
        $milk = $this->check('a', 'Milk');

        $this->assertBothShow([
            'Eggs'   => ['Eggs', null],
            'Bread'  => ['Bread', null],
            'Butter' => ['Butter', null],
            'Milk'   => ['Milk', $milk],
        ], 'move on B, then check on A');
    }

    // ---------------------------------------------------------------
    // (6) a check on A, a removal on B
    // ---------------------------------------------------------------

    #[Test]
    public function a_check_then_a_removal_leaves_the_item_removed_on_both_nodes(): void
    {
        $this->check('a', 'Eggs');
        $this->remove('b', 'Eggs');

        $this->assertBothShow([
            'Milk'   => ['Milk', null],
            'Bread'  => ['Bread', null],
            'Butter' => ['Butter', null],
        ], 'check on A, then removal on B');
        $this->assertRemovedOnBoth('Eggs', 'check on A, then removal on B');
    }

    #[Test]
    public function a_check_never_revives_an_item_removed_earlier_in_the_chain(): void
    {
        $this->remove('b', 'Eggs');
        $this->check('a', 'Eggs');

        $this->assertBothShow([
            'Milk'   => ['Milk', null],
            'Bread'  => ['Bread', null],
            'Butter' => ['Butter', null],
        ], 'removal on B, then check on A');
        $this->assertRemovedOnBoth('Eggs', 'removal on B, then check on A');
    }
}
