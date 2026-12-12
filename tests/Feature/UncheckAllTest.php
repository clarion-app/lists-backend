<?php

namespace Tests\Feature;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Ramsey\Uuid\Uuid;
use Tests\Support\RecordingMultiChain;
use Tests\Support\TwoNodes;
use Tests\TestCase;

/**
 * Unchecking every item of a list at once, through
 * POST lists/{list_id}/uncheck-all.
 *
 * Every live item of the list that is done when the request runs is marked
 * not done: only those rows are written (done_at and updated_at), each
 * publishes the same id, done_at, updated_at payload a single uncheck
 * publishes, in list order, and nothing else changes. A list with nothing
 * checked writes and publishes nothing.
 *
 * All together or not at all: when publishing the k-th item fails, every
 * item up to and including the k-th gets an undo payload carrying its
 * original done_at and updated_at, in reverse order, the local rows are
 * rolled back, and the answer is the fixed 503. Every node replaying the
 * chain then ends with every item checked as before. A database failure
 * while writing publishes nothing at all.
 *
 * The one accepted exception (the bridge has no multi-row atomic publish):
 * when the chain service becomes unreachable during the publish phase and
 * stays so for every undo, the unchecks already accepted stay in the chain
 * with no undo, so those items end unchecked on every node. That outcome is
 * asserted as it is, so that a future fix shows as a deliberate change.
 */
class UncheckAllTest extends TestCase
{
    private const ITEMS = 'clarion_app_lists_items';
    private const LISTS = 'clarion_app_lists_item_lists';

    /** The keys a done-only payload carries, sorted. */
    private const DONE_ONLY = ['done_at', 'id', 'updated_at'];

    private const NOT_SAVED = ['message' => 'The change could not be saved. Nothing was changed.'];

    private RecordingMultiChain $chain;

    /** @var list<\Throwable> everything reported through the node's exception handler */
    private array $reported = [];

    protected function setUp(): void
    {
        parent::setUp();

        // Ids are handed out in descending byte order, the opposite of the
        // order things are created in, so an order taken from the ids instead
        // of the list's own order shows every time.
        $n = 0;
        Str::createUuidsUsing(function () use (&$n) {
            $n++;

            return Uuid::fromString(sprintf('%08x-0000-4000-8000-000000000000', 0xfffffff0 - $n));
        });

        Carbon::setTestNow(Carbon::parse('2026-12-12 10:00:00.000000', 'UTC'));
        $this->chain = $this->enableRecordingBridge();
        $this->signIn();

        // Everything reported is caught through the node's real exception
        // handler (and kept out of the log).
        $this->app->make(ExceptionHandler::class)->reportable(function (\Throwable $e) {
            $this->reported[] = $e;

            return false;
        });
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
     * A list created in one request with $names, in that order.
     *
     * @return array{0: string, 1: array<string, string>} the list id and name => item id
     */
    private function makeList(array $names, string $listName = 'Groceries'): array
    {
        $response = $this->postJson($this->api('/lists'), [
            'name'  => $listName,
            'items' => array_map(fn (string $n) => ['name' => $n], $names),
        ]);
        $response->assertStatus(201);

        return [(string) $response->json('id'), array_column($response->json('items'), 'id', 'name')];
    }

    /** Check one item through the route, a minute later than anything before. */
    private function check(string $listId, string $itemId): void
    {
        Carbon::setTestNow(Carbon::now()->addMinute());
        $this->postJson($this->api("/lists/{$listId}/items/{$itemId}/check"))->assertOk();
    }

    private function uncheckAllUrl(string $listId): string
    {
        return $this->api("/lists/{$listId}/uncheck-all");
    }

    /** Every item row of $connection (the default when null), all columns, by id. */
    private function itemRows(?string $connection = null): array
    {
        $rows = [];
        foreach (DB::connection($connection)->table(self::ITEMS)->orderBy('id')->get() as $row) {
            $rows[$row->id] = (array) $row;
        }

        return $rows;
    }

    private function listRows(?string $connection = null): array
    {
        return DB::connection($connection)->table(self::LISTS)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }

    /** @return array<string, int> statement kind => count, for statements on the items table */
    private static function itemWrites(array $queries): array
    {
        $counts = ['insert' => 0, 'update' => 0, 'delete' => 0];
        foreach ($queries as $query) {
            $sql = strtolower(ltrim($query['query']));
            foreach (array_keys($counts) as $kind) {
                if (str_starts_with($sql, $kind) && str_contains($sql, self::ITEMS)) {
                    $counts[$kind]++;
                }
            }
        }

        return $counts;
    }

    private static function anyWrite(array $queries): ?string
    {
        foreach ($queries as $query) {
            $sql = strtolower(ltrim($query['query']));
            if (str_starts_with($sql, 'insert') || str_starts_with($sql, 'update') || str_starts_with($sql, 'delete')) {
                return $query['query'];
            }
        }

        return null;
    }

    /**
     * Send Uncheck all with the clock two seconds further on, so any write
     * shows in updated_at. Returns the response and the query log.
     *
     * @return array{0: TestResponse, 1: array}
     */
    private function send(string $listId): array
    {
        Carbon::setTestNow(Carbon::now()->addSeconds(2));
        DB::flushQueryLog();
        DB::enableQueryLog();

        $response = $this->postJson($this->uncheckAllUrl($listId));

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        return [$response, $queries];
    }

    /**
     * The payloads published from index $from on, each asserted to be a
     * done-only payload of an item.
     *
     * @return list<array{id: string, done_at: ?string, updated_at: string}>
     */
    private function doneOnlyPayloadsFrom(int $from, string $context): array
    {
        $out = [];
        foreach (array_slice($this->chain->published, $from) as $i => $published) {
            $entry = $published['entry'];
            $this->assertSame(self::ITEMS, $entry['tableName'] ?? null, "{$context}: payload {$i} is an item's");
            $keys = array_keys($entry['tableData'] ?? []);
            sort($keys);
            $this->assertSame(self::DONE_ONLY, $keys, "{$context}: payload {$i} carries exactly id, done_at, updated_at");
            $out[] = $entry['tableData'];
        }

        return $out;
    }

    /** The answer is the fixed 503, naming no host, port, error text or class. */
    private function assertFixed503(TestResponse $response, string $context): void
    {
        $this->assertSame(503, $response->getStatusCode(), "{$context}: status");
        $this->assertSame(self::NOT_SAVED, $response->json(), "{$context}: the fixed answer");
        $body = (string) $response->getContent();
        $port = (string) $this->chain->closedPort();
        $leaks = ['127.0.0.1', 'Could not connect', 'Error saving', 'ClarionApp'];
        if ($port !== '') {
            $leaks[] = $port;
        }
        foreach ($leaks as $leak) {
            $this->assertStringNotContainsString($leak, $body, "{$context}: the answer does not contain \"{$leak}\"");
        }
    }

    /** Whether the throwable's message, or its previous's, contains $text. */
    private static function carries(\Throwable $e, string $text): bool
    {
        return str_contains($e->getMessage(), $text)
            || str_contains($e->getPrevious()?->getMessage() ?? '', $text);
    }

    /** The real client's text for the closed port the chain was pointed at. */
    private function realText(): string
    {
        return 'Could not connect to 127.0.0.1:'.$this->chain->closedPort();
    }

    // ---------------------------------------------------------------
    // Uncheck all that succeeds
    // ---------------------------------------------------------------

    #[Test]
    public function uncheck_all_clears_every_checked_item_in_list_order_and_changes_nothing_else(): void
    {
        [$listId, $ids] = $this->makeList(['Milk', 'Eggs', 'Bread', 'Butter', 'Jam']);
        [$otherId, $otherIds] = $this->makeList(['Nails', 'Screws'], 'Hardware');

        // Checked in an order that is neither the list's nor the ids'.
        $this->check($listId, $ids['Butter']);
        $this->check($listId, $ids['Milk']);
        $this->check($listId, $ids['Bread']);
        $this->check($otherId, $otherIds['Screws']);
        $otherShown = $this->getJson($this->api("/lists/{$otherId}"))->assertOk()->json();

        $listsBefore = $this->listRows();
        $before = $this->itemRows();
        $this->assertNotSame($before[$ids['Milk']]['done_at'], $before[$ids['Bread']]['done_at'], 'premise: the checks have different times');
        $this->chain->reset();

        [$response, $queries] = $this->send($listId);

        $response->assertStatus(200);
        $this->assertSame($listId, $response->json('id'), 'the answer is the list');
        $order = array_values($ids);
        $this->assertSame($order, array_column($response->json('items') ?? [], 'id'), 'the order and the ids are unchanged');
        $this->assertSame(array_keys($ids), array_column($response->json('items') ?? [], 'name'), 'the names are unchanged');
        foreach ($response->json('items') ?? [] as $item) {
            $this->assertFalse($item['done'] ?? null, "{$item['name']} is not done");
            $this->assertArrayHasKey('done_at', $item, "{$item['name']} carries done_at");
            $this->assertNull($item['done_at'], "{$item['name']} has no completion time");
        }
        $this->assertSame(['done' => 0, 'total' => 5], $response->json('progress'), 'progress');
        $this->assertSame(
            $this->getJson($this->api("/lists/{$listId}"))->assertOk()->json(),
            $response->json(),
            'the answer equals a following GET'
        );

        // Rows: exactly the three checked items, only done_at and updated_at.
        $checked = [$ids['Milk'], $ids['Bread'], $ids['Butter']];
        $after = $this->itemRows();
        $this->assertSame(array_keys($before), array_keys($after), 'no row added or lost');
        foreach ($before as $id => $row) {
            if (! in_array($id, $checked, true)) {
                $this->assertSame($row, $after[$id], "the row of {$row['name']} is byte-identical");
                continue;
            }
            foreach (['id', 'item_list_id', 'name', 'position', 'created_at', 'deleted_at'] as $column) {
                $this->assertSame($row[$column], $after[$id][$column], "{$row['name']} keeps its {$column}");
            }
            $this->assertNull($after[$id]['done_at'], "{$row['name']}'s done_at is cleared");
            $this->assertNotSame($row['updated_at'], $after[$id]['updated_at'], "{$row['name']}'s updated_at is written");
        }
        $this->assertSame($listsBefore, $this->listRows(), 'the list rows are untouched');
        $this->assertSame(['insert' => 0, 'update' => 3, 'delete' => 0], self::itemWrites($queries), 'exactly the three checked rows are written');

        // Payloads: one done-only payload per checked item, in list order.
        $payloads = $this->doneOnlyPayloadsFrom(0, 'uncheck all');
        $this->assertSame($checked, array_column($payloads, 'id'), 'one payload per checked item, in list order');
        foreach ($payloads as $payload) {
            $this->assertNull($payload['done_at'], 'the payload clears done_at');
            $this->assertSame($after[$payload['id']]['updated_at'], $payload['updated_at'], 'the payload carries the stored updated_at');
        }

        // The other list keeps its check mark.
        $this->assertSame($otherShown, $this->getJson($this->api("/lists/{$otherId}"))->assertOk()->json(), 'the other list is untouched');
        $this->assertNotNull($after[$otherIds['Screws']]['done_at'], 'Screws is still checked');
    }

    #[Test]
    public function a_list_with_nothing_checked_is_left_as_it_is(): void
    {
        [$listId, $ids] = $this->makeList(['Milk', 'Eggs', 'Bread']);
        // Checked and unchecked again: nothing is done when Uncheck all runs.
        $this->check($listId, $ids['Eggs']);
        Carbon::setTestNow(Carbon::now()->addMinute());
        $this->postJson($this->api("/lists/{$listId}/items/{$ids['Eggs']}/uncheck"))->assertOk();
        [$emptyId] = $this->makeList([], 'Empty');

        foreach ([[$listId, 3], [$emptyId, 0]] as [$id, $total]) {
            $before = $this->itemRows();
            $listsBefore = $this->listRows();
            $this->chain->reset();

            [$response, $queries] = $this->send($id);

            $response->assertStatus(200);
            $this->assertSame(['done' => 0, 'total' => $total], $response->json('progress'), "{$total} items: progress");
            $this->assertSame($this->getJson($this->api("/lists/{$id}"))->json(), $response->json(), "{$total} items: the answer equals a following GET");
            $this->assertNull(self::anyWrite($queries), "{$total} items: a write statement ran");
            $this->assertSame($before, $this->itemRows(), "{$total} items: every item row is unchanged, updated_at included");
            $this->assertSame($listsBefore, $this->listRows(), "{$total} items: the list rows are unchanged");
            $this->assertSame([], $this->chain->published, "{$total} items: nothing is published");
        }
    }

    // ---------------------------------------------------------------
    // Uncheck all whose publishing fails: all or nothing
    // ---------------------------------------------------------------

    /**
     * On node A of two nodes: Milk, Eggs, Bread, Butter, Jam with Milk,
     * Bread and Butter checked at different times, replayed on both nodes.
     *
     * @return array{0: TwoNodes, 1: string, 2: array<string, string>, 3: array} the nodes, the list id, name => id, and node A's item rows
     */
    private function checkedListOnTwoNodes(): array
    {
        $nodes = new TwoNodes($this->chain);
        [$listId, $ids] = $nodes->onNode('a', function () {
            [$listId, $ids] = $this->makeList(['Milk', 'Eggs', 'Bread', 'Butter', 'Jam']);
            $this->check($listId, $ids['Butter']);
            $this->check($listId, $ids['Milk']);
            $this->check($listId, $ids['Bread']);

            return [$listId, $ids];
        });
        $nodes->replayOnBoth();
        $before = $this->itemRows(TwoNodes::A);
        $this->assertSame($before, $this->itemRows(TwoNodes::B), 'premise: both nodes hold the same rows before');

        return [$nodes, $listId, $ids, $before];
    }

    /**
     * Uncheck all on node A, with the k-th chainUpdate() of the request (the
     * k-th checked item) failing through the real client: the answer is the
     * fixed 503, node A's rows are as before, the failure is reported once,
     * and the chain holds the k−1 unchecks then k undos, newest first.
     * Replaying the chain on both nodes leaves every item checked as before.
     */
    private function assertFailureAt(int $k): void
    {
        [$nodes, $listId, $ids, $before] = $this->checkedListOnTwoNodes();
        $listsBefore = $this->listRows(TwoNodes::A);
        $setUp = count($this->chain->published);
        $this->chain->failPublishFrom($k);
        $this->reported = [];
        $context = "failure at item {$k}";

        $response = $nodes->onNode('a', fn () => $this->send($listId)[0]);

        $this->assertFixed503($response, $context);
        $this->assertSame($before, $this->itemRows(TwoNodes::A), "{$context}: every row on node A is as before");
        $this->assertSame($listsBefore, $this->listRows(TwoNodes::A), "{$context}: the list rows are as before");

        $this->assertCount(1, $this->reported, "{$context}: the failure is reported exactly once");
        $this->assertTrue(
            self::carries($this->reported[0], $this->realText()),
            "{$context}: the reported failure carries the real client's \"{$this->realText()}\" (got: {$this->reported[0]->getMessage()})"
        );

        // The chain: unchecks of items 1..k−1, then undos of items k..1.
        $checked = [$ids['Milk'], $ids['Bread'], $ids['Butter']];
        $expected = [];
        for ($i = 0; $i < $k - 1; $i++) {
            $expected[] = ['id' => $checked[$i], 'done_at' => null, 'updated_at' => 'new'];
        }
        for ($i = $k - 1; $i >= 0; $i--) {
            $expected[] = ['id' => $checked[$i], 'done_at' => $before[$checked[$i]]['done_at'], 'updated_at' => $before[$checked[$i]]['updated_at']];
        }
        $payloads = $this->doneOnlyPayloadsFrom($setUp, $context);
        $this->assertSame(array_column($expected, 'id'), array_column($payloads, 'id'), "{$context}: the chain holds k−1 unchecks then k undos, in that order");
        foreach ($expected as $i => $want) {
            $this->assertSame($want['done_at'], $payloads[$i]['done_at'], "{$context}: payload {$i}'s done_at");
            if ($want['updated_at'] === 'new') {
                $this->assertNotSame($before[$want['id']]['updated_at'], $payloads[$i]['updated_at'], "{$context}: uncheck {$i} carries its own updated_at");
            } else {
                $this->assertSame($want['updated_at'], $payloads[$i]['updated_at'], "{$context}: undo {$i} carries the original updated_at");
            }
        }

        // Every node replaying the chain ends with the rows as before.
        $nodes->replayOnBoth();
        $this->assertSame($before, $this->itemRows(TwoNodes::A), "{$context}: node A after the replay holds the rows as before");
        $this->assertSame($before, $this->itemRows(TwoNodes::B), "{$context}: node B after the replay holds the rows as before");
        foreach (['a', 'b'] as $node) {
            $shown = $nodes->onNode($node, fn () => $this->getJson($this->api("/lists/{$listId}"))->assertOk()->json());
            $this->assertSame(['done' => 3, 'total' => 5], $shown['progress'] ?? null, "{$context}: node {$node} shows the three items still checked");
        }
    }

    #[Test]
    public function a_failure_publishing_the_second_item_undoes_the_first_and_changes_nothing_anywhere(): void
    {
        $this->assertFailureAt(2);
    }

    #[Test]
    public function a_failure_publishing_the_third_item_undoes_all_three_and_changes_nothing_anywhere(): void
    {
        $this->assertFailureAt(3);
    }

    #[Test]
    public function a_database_failure_while_writing_publishes_nothing_and_changes_nothing(): void
    {
        [$listId, $ids] = $this->makeList(['Milk', 'Eggs', 'Bread', 'Butter', 'Jam']);
        $this->check($listId, $ids['Butter']);
        $this->check($listId, $ids['Milk']);
        $this->check($listId, $ids['Bread']);

        // The second checked item (in list order) cannot be written.
        DB::unprepared(sprintf(
            "CREATE TRIGGER refuse_second_item BEFORE UPDATE ON %s WHEN NEW.id = '%s' BEGIN SELECT RAISE(ABORT, 'test'); END",
            self::ITEMS,
            $ids['Bread']
        ));

        $before = $this->itemRows();
        $listsBefore = $this->listRows();
        $this->chain->reset();
        $this->reported = [];

        [$response] = $this->send($listId);

        $this->assertFixed503($response, 'database failure');
        $this->assertSame([], $this->chain->published, 'nothing is published at all');
        $this->assertSame($before, $this->itemRows(), 'every item row is unchanged');
        $this->assertSame($listsBefore, $this->listRows(), 'the list rows are unchanged');
        $this->assertCount(1, $this->reported, 'the failure is reported exactly once');
    }

    /**
     * The accepted residual, documented as a test: Uncheck all is
     * all-or-nothing in every case except one. If the process dies, or the
     * chain service becomes unreachable, during the publish phase (the undo
     * phase included), some items may stay cleared, the same items on every
     * node. The bridge has no multi-row atomic publish, and changing it is
     * out of scope.
     *
     * Here the chain service is unreachable from the second chainUpdate() on:
     * the uncheck of the first item is in the chain, no undo reaches it, so
     * after replay the first item is unchecked and the others checked, on
     * both nodes alike.
     */
    #[Test]
    public function accepted_residual_the_chain_unreachable_during_the_publish_phase_leaves_the_items_already_published_cleared_on_every_node(): void
    {
        [$nodes, $listId, $ids, $before] = $this->checkedListOnTwoNodes();
        $setUp = count($this->chain->published);
        $this->chain->failPublishFrom(2, andLater: true);
        $this->reported = [];
        $context = 'chain unreachable from item 2 on';

        $response = $nodes->onNode('a', fn () => $this->send($listId)[0]);

        $this->assertFixed503($response, $context);
        $this->assertSame($before, $this->itemRows(TwoNodes::A), "{$context}: every row on node A is as before after the rollback");

        // The first failure and every failed undo (items 2 and 1) are each
        // reported: every undo was attempted.
        $this->assertCount(3, $this->reported, "{$context}: the failure and each failed undo are reported");
        foreach ($this->reported as $i => $e) {
            $this->assertTrue(self::carries($e, $this->realText()), "{$context}: report {$i} carries the real client's text");
        }

        $payloads = $this->doneOnlyPayloadsFrom($setUp, $context);
        $this->assertSame([$ids['Milk']], array_column($payloads, 'id'), "{$context}: the chain holds the uncheck of item 1 and no undo");
        $this->assertNull($payloads[0]['done_at'], "{$context}: that payload clears Milk");

        $nodes->replayOnBoth();
        $a = $this->itemRows(TwoNodes::A);
        $this->assertSame($a, $this->itemRows(TwoNodes::B), "{$context}: both nodes hold byte-identical rows");
        $this->assertNull($a[$ids['Milk']]['done_at'], "{$context}: Milk stays cleared on every node (the accepted partial outcome)");
        $this->assertSame($before[$ids['Bread']]['done_at'], $a[$ids['Bread']]['done_at'], "{$context}: Bread keeps its time");
        $this->assertSame($before[$ids['Butter']]['done_at'], $a[$ids['Butter']]['done_at'], "{$context}: Butter keeps its time");
    }

    // ---------------------------------------------------------------
    // refusals
    // ---------------------------------------------------------------

    #[Test]
    public function an_unknown_or_removed_list_is_refused_and_nothing_changes(): void
    {
        [$listId, $ids] = $this->makeList(['Milk', 'Eggs']);
        [$removedId, $removedIds] = $this->makeList(['Nails', 'Screws'], 'Hardware');
        $this->check($listId, $ids['Eggs']);
        $this->check($removedId, $removedIds['Screws']);
        $this->deleteJson($this->api("/lists/{$removedId}"))->assertSuccessful();

        $cases = [
            'unknown list' => (string) Str::uuid(),
            'removed list' => $removedId,
        ];
        foreach ($cases as $context => $id) {
            $before = $this->itemRows();
            $listsBefore = $this->listRows();
            $this->chain->reset();

            [$response, $queries] = $this->send($id);

            $this->assertSame(404, $response->getStatusCode(), "{$context}: status");
            $this->assertSame(['message' => 'No list with this id.'], $response->json(), "{$context}: the answer");
            foreach (['ClarionApp', 'Model'] as $leak) {
                $this->assertStringNotContainsString($leak, (string) $response->getContent(), "{$context}: the answer does not name \"{$leak}\"");
            }
            $this->assertNull(self::anyWrite($queries), "{$context}: a write statement ran");
            $this->assertSame($before, $this->itemRows(), "{$context}: every item row of both lists is unchanged");
            $this->assertSame($listsBefore, $this->listRows(), "{$context}: the list rows are unchanged");
            $this->assertSame([], $this->chain->published, "{$context}: nothing is published");
        }
    }
}
