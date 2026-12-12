<?php

namespace Tests\Feature;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\RecordingMultiChain;
use Tests\TestCase;

/**
 * Checking one item off, and unchecking it, through
 * POST lists/{list_id}/items/{item_id}/check and .../uncheck.
 *
 * A check stores this node's current UTC time to the second in the item's
 * done_at; an uncheck clears it. Only that row is written (done_at and
 * updated_at), every other row is byte-identical, and exactly one payload of
 * id, done_at and updated_at is published. A check of a checked item or an
 * uncheck of an unchecked one writes and publishes nothing. The answer is the
 * whole list in order, with each item's done state and time and the list's
 * progress, as a following GET shows it.
 *
 * When the save cannot be published (the chain service unreachable), the
 * answer is the fixed 503, nothing is changed, and the real client's error is
 * reported once and never answered.
 */
class CheckTest extends TestCase
{
    private const ITEMS = 'clarion_app_lists_items';
    private const LISTS = 'clarion_app_lists_item_lists';

    /** The keys a done-only payload carries, sorted. */
    private const DONE_ONLY = ['done_at', 'id', 'updated_at'];

    private const NOT_SAVED = ['message' => 'The change could not be saved. Nothing was changed.'];

    private RecordingMultiChain $chain;

    private ?string $previousTimezone = null;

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
        if ($this->previousTimezone !== null) {
            date_default_timezone_set($this->previousTimezone);
        }
        parent::tearDown();
    }

    // ---------------------------------------------------------------
    // helpers
    // ---------------------------------------------------------------

    /**
     * A list created in one request with $names, in that order.
     *
     * @return array{0: string, 1: list<string>} the list id and the item ids in order
     */
    private function makeList(array $names, string $listName = 'Groceries'): array
    {
        $response = $this->postJson($this->api('/lists'), [
            'name'  => $listName,
            'items' => array_map(fn (string $n) => ['name' => $n], $names),
        ]);
        $response->assertStatus(201);

        return [(string) $response->json('id'), array_column($response->json('items'), 'id')];
    }

    private function checkUrl(string $listId, string $itemId): string
    {
        return $this->api("/lists/{$listId}/items/{$itemId}/check");
    }

    private function uncheckUrl(string $listId, string $itemId): string
    {
        return $this->api("/lists/{$listId}/items/{$itemId}/uncheck");
    }

    /** Every item row, all columns, by id. */
    private function itemRows(): array
    {
        $rows = [];
        foreach (DB::table(self::ITEMS)->orderBy('id')->get() as $row) {
            $rows[$row->id] = (array) $row;
        }

        return $rows;
    }

    private function listRows(): array
    {
        return DB::table(self::LISTS)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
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

    /**
     * Send one POST with the clock $seconds further on, so any write shows in
     * updated_at. Returns the response, the query log, and the rows before.
     *
     * @return array{0: TestResponse, 1: array, 2: array}
     */
    private function send(string $url, array $body = [], int $seconds = 2): array
    {
        Carbon::setTestNow(Carbon::now()->addSeconds($seconds));
        $before = $this->itemRows();
        $this->chain->reset();
        DB::flushQueryLog();
        DB::enableQueryLog();

        $response = $this->postJson($url, $body);

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        return [$response, $queries, $before];
    }

    /** The answer's item with $itemId. */
    private static function itemIn(array $list, string $itemId): array
    {
        foreach ($list['items'] ?? [] as $item) {
            if (($item['id'] ?? null) === $itemId) {
                return $item;
            }
        }

        throw new \RuntimeException("item {$itemId} is not in the answer");
    }

    /** This node's clock as an ISO 8601 UTC time to the second. */
    private static function nowIso(): string
    {
        return Carbon::now()->utc()->format('Y-m-d\TH:i:s\Z');
    }

    /** This node's clock as the stored UTC literal. */
    private static function nowRaw(): string
    {
        return Carbon::now()->utc()->format('Y-m-d H:i:s');
    }

    /**
     * The whole effect of a check or uncheck that changes the item: 200 with
     * the list in $order, the item's done state and time as expected, the
     * others' as $others, progress as given, the answer equal to a following
     * GET; only the item's done_at and updated_at written, every other row
     * byte-identical; one done-only payload carrying the raw literal.
     *
     * @param list<string> $order
     * @param array<string, ?string> $doneAt item id => expected ISO done_at (null = not done), for every item
     */
    private function assertChanges(
        string $url,
        string $listId,
        string $itemId,
        array $order,
        array $doneAt,
        ?string $expectedRaw,
        array $progress,
        string $context,
        array $body = [],
    ): TestResponse {
        $listsBefore = $this->listRows();
        [$response, $queries, $before] = $this->send($url, $body);

        $response->assertStatus(200);
        $this->assertSame($listId, $response->json('id'), "{$context}: the answer is the list");
        $this->assertSame($order, array_column($response->json('items') ?? [], 'id'), "{$context}: the answer's order is unchanged");
        foreach ($doneAt as $id => $iso) {
            $item = self::itemIn($response->json(), $id);
            $this->assertArrayHasKey('done', $item, "{$context}: {$item['name']} carries done");
            $this->assertSame($iso !== null, $item['done'], "{$context}: {$item['name']}'s done");
            $this->assertArrayHasKey('done_at', $item, "{$context}: {$item['name']} carries done_at");
            $this->assertSame($iso, $item['done_at'], "{$context}: {$item['name']}'s done_at");
        }
        $this->assertSame($progress, $response->json('progress'), "{$context}: progress");

        $shown = $this->getJson($this->api("/lists/{$listId}"));
        $shown->assertOk();
        $this->assertSame($shown->json(), $response->json(), "{$context}: the answer equals a following GET");

        $after = $this->itemRows();
        $this->assertSame(array_keys($before), array_keys($after), "{$context}: no row added or lost");
        foreach ($before as $id => $row) {
            if ($id === $itemId) {
                continue;
            }
            $this->assertSame($row, $after[$id], "{$context}: the row of {$row['name']} is byte-identical");
        }
        foreach (['id', 'item_list_id', 'name', 'position', 'created_at', 'deleted_at'] as $column) {
            $this->assertSame($before[$itemId][$column], $after[$itemId][$column], "{$context}: the item keeps its {$column}");
        }
        $this->assertSame($expectedRaw, $after[$itemId]['done_at'], "{$context}: the stored done_at");
        $this->assertNotSame($before[$itemId]['updated_at'], $after[$itemId]['updated_at'], "{$context}: the item's updated_at is written");
        $this->assertSame($listsBefore, $this->listRows(), "{$context}: the list row is untouched");

        $this->assertSame(['insert' => 0, 'update' => 1, 'delete' => 0], self::itemWrites($queries), "{$context}: exactly one item row is written");

        $this->assertCount(1, $this->chain->published, "{$context}: exactly one payload is published");
        $payload = $this->chain->published[0]['entry'];
        $this->assertSame(self::ITEMS, $payload['tableName'] ?? null, "{$context}: the payload is an item's");
        $keys = array_keys($payload['tableData']);
        sort($keys);
        $this->assertSame(self::DONE_ONLY, $keys, "{$context}: the payload carries exactly id, done_at, updated_at");
        $this->assertSame($itemId, $payload['tableData']['id'], "{$context}: the payload is the item's");
        $this->assertSame($expectedRaw, $payload['tableData']['done_at'], "{$context}: the payload carries the raw stored literal");

        return $response;
    }

    /** A check or uncheck that changes nothing: 200 with the list, nothing written or published. */
    private function assertNoOp(string $url, string $listId, array $order, array $doneAt, string $context): void
    {
        $listsBefore = $this->listRows();
        [$response, $queries, $before] = $this->send($url);

        $response->assertStatus(200);
        $this->assertSame($order, array_column($response->json('items') ?? [], 'id'), "{$context}: the answer is the list in order");
        foreach ($doneAt as $id => $iso) {
            $item = self::itemIn($response->json(), $id);
            $this->assertArrayHasKey('done_at', $item, "{$context}: {$item['name']} carries done_at");
            $this->assertSame($iso, $item['done_at'], "{$context}: done_at of {$item['name']}");
        }
        $this->assertSame($this->getJson($this->api("/lists/{$listId}"))->json(), $response->json(), "{$context}: the answer equals a following GET");
        $this->assertNull(self::anyWrite($queries), "{$context}: a write statement ran");
        $this->assertSame($before, $this->itemRows(), "{$context}: every item row is unchanged, updated_at included");
        $this->assertSame($listsBefore, $this->listRows(), "{$context}: the list row is unchanged");
        $this->assertSame([], $this->chain->published, "{$context}: nothing is published");
    }

    // ---------------------------------------------------------------
    // check and uncheck
    // ---------------------------------------------------------------

    #[Test]
    public function a_check_marks_the_item_done_with_this_nodes_time_and_changes_nothing_else(): void
    {
        [$listId, [$milk, $eggs, $bread]] = $this->makeList(['Milk', 'Eggs', 'Bread']);

        $response = $this->assertChanges(
            $this->checkUrl($listId, $eggs),
            $listId,
            $eggs,
            [$milk, $eggs, $bread],
            [$milk => null, $eggs => '2026-12-12T10:00:02Z', $bread => null],
            '2026-12-12 10:00:02',
            ['done' => 1, 'total' => 3],
            'check Eggs',
        );

        // The same state and time, read ten times in a row.
        for ($i = 1; $i <= 10; $i++) {
            $this->assertSame($response->json(), $this->getJson($this->api("/lists/{$listId}"))->json(), "read {$i} gives the same state and time");
        }
    }

    #[Test]
    public function the_completion_time_is_the_utc_clock_whatever_the_application_time_zone(): void
    {
        $this->previousTimezone = date_default_timezone_get();
        config(['app.timezone' => 'America/New_York']);
        date_default_timezone_set('America/New_York');

        [$listId, [$milk, $eggs, $bread]] = $this->makeList(['Milk', 'Eggs', 'Bread']);

        $this->assertChanges(
            $this->checkUrl($listId, $milk),
            $listId,
            $milk,
            [$milk, $eggs, $bread],
            [$milk => '2026-12-12T10:00:02Z', $eggs => null, $bread => null],
            '2026-12-12 10:00:02',
            ['done' => 1, 'total' => 3],
            'check Milk with the application in New York time',
        );
    }

    #[Test]
    public function an_uncheck_clears_the_done_state_and_its_time(): void
    {
        [$listId, [$milk, $eggs, $bread]] = $this->makeList(['Milk', 'Eggs', 'Bread']);
        $this->postJson($this->checkUrl($listId, $eggs))->assertOk();

        $this->assertChanges(
            $this->uncheckUrl($listId, $eggs),
            $listId,
            $eggs,
            [$milk, $eggs, $bread],
            [$milk => null, $eggs => null, $bread => null],
            null,
            ['done' => 0, 'total' => 3],
            'uncheck Eggs',
        );
    }

    #[Test]
    public function checking_again_later_records_the_new_time(): void
    {
        [$listId, [$milk, $eggs, $bread]] = $this->makeList(['Milk', 'Eggs', 'Bread']);
        $order = [$milk, $eggs, $bread];

        $this->assertChanges($this->checkUrl($listId, $eggs), $listId, $eggs, $order,
            [$milk => null, $eggs => '2026-12-12T10:00:02Z', $bread => null], '2026-12-12 10:00:02', ['done' => 1, 'total' => 3], 'first check');
        $this->assertChanges($this->uncheckUrl($listId, $eggs), $listId, $eggs, $order,
            [$milk => null, $eggs => null, $bread => null], null, ['done' => 0, 'total' => 3], 'uncheck');

        Carbon::setTestNow(Carbon::now()->addMinutes(30));
        $this->assertChanges($this->checkUrl($listId, $eggs), $listId, $eggs, $order,
            [$milk => null, $eggs => '2026-12-12T10:30:06Z', $bread => null], '2026-12-12 10:30:06', ['done' => 1, 'total' => 3], 'check again later');
    }

    #[Test]
    public function checking_a_checked_item_keeps_its_time_and_writes_nothing(): void
    {
        [$listId, [$milk, $eggs, $bread]] = $this->makeList(['Milk', 'Eggs', 'Bread']);
        $this->postJson($this->checkUrl($listId, $eggs))->assertOk();
        $this->assertSame(self::nowRaw(), DB::table(self::ITEMS)->where('id', $eggs)->value('done_at'), 'premise: Eggs is checked');
        $iso = self::nowIso();

        $this->assertNoOp($this->checkUrl($listId, $eggs), $listId, [$milk, $eggs, $bread], [$eggs => $iso, $milk => null], 'check of a checked item');
    }

    #[Test]
    public function unchecking_an_unchecked_item_writes_nothing(): void
    {
        [$listId, [$milk, $eggs, $bread]] = $this->makeList(['Milk', 'Eggs', 'Bread']);
        $this->postJson($this->checkUrl($listId, $milk))->assertOk();
        $milkIso = self::nowIso();

        $this->assertNoOp($this->uncheckUrl($listId, $eggs), $listId, [$milk, $eggs, $bread], [$eggs => null, $milk => $milkIso], 'uncheck of an unchecked item');
    }

    #[Test]
    public function two_items_with_the_same_name_are_checked_independently_by_id(): void
    {
        [$listId, [$milk1, $eggs, $milk2]] = $this->makeList(['Milk', 'Eggs', 'Milk']);
        $order = [$milk1, $eggs, $milk2];

        $this->assertChanges($this->checkUrl($listId, $milk2), $listId, $milk2, $order,
            [$milk1 => null, $eggs => null, $milk2 => '2026-12-12T10:00:02Z'], '2026-12-12 10:00:02', ['done' => 1, 'total' => 3], 'check the second Milk');
        $this->assertChanges($this->checkUrl($listId, $milk1), $listId, $milk1, $order,
            [$milk1 => '2026-12-12T10:00:04Z', $eggs => null, $milk2 => '2026-12-12T10:00:02Z'], '2026-12-12 10:00:04', ['done' => 2, 'total' => 3], 'check the first Milk');
        $this->assertChanges($this->uncheckUrl($listId, $milk2), $listId, $milk2, $order,
            [$milk1 => '2026-12-12T10:00:04Z', $eggs => null, $milk2 => null], null, ['done' => 1, 'total' => 3], 'uncheck the second Milk');
    }

    #[Test]
    public function a_body_query_string_or_extra_keys_are_ignored(): void
    {
        [$listId, [$milk, $eggs, $bread]] = $this->makeList(['Milk', 'Eggs', 'Bread']);
        $order = [$milk, $eggs, $bread];
        $sent = ['done_at' => '2000-01-01 00:00:00', 'done' => false, 'name' => 'Other', 'position' => 1];

        $this->assertChanges(
            $this->checkUrl($listId, $eggs).'?done_at='.urlencode('2000-01-01 00:00:00').'&done=0',
            $listId,
            $eggs,
            $order,
            [$milk => null, $eggs => '2026-12-12T10:00:02Z', $bread => null],
            '2026-12-12 10:00:02',
            ['done' => 1, 'total' => 3],
            'check with a body and a query string',
            $sent,
        );

        $this->assertChanges(
            $this->uncheckUrl($listId, $eggs).'?done_at='.urlencode('2000-01-01 00:00:00'),
            $listId,
            $eggs,
            $order,
            [$milk => null, $eggs => null, $bread => null],
            null,
            ['done' => 0, 'total' => 3],
            'uncheck with a body and a query string',
            ['done_at' => '2000-01-01 00:00:00', 'done' => true],
        );
    }

    #[Test]
    public function the_number_of_queries_of_a_check_does_not_depend_on_the_size_of_the_list(): void
    {
        $count = function (array $names): int {
            [$listId, $ids] = $this->makeList($names);
            [$response, $queries] = $this->send($this->checkUrl($listId, $ids[1]));
            $response->assertOk();
            $this->assertTrue(self::itemIn($response->json(), $ids[1])['done'] ?? false, 'premise: the check took effect');

            return count($queries);
        };

        $small = $count(['Milk', 'Eggs', 'Bread']);
        $large = $count(array_map(fn (int $i) => "Item {$i}", range(1, 50)));

        $this->assertSame($small, $large, 'a check of a 50-item list makes as many queries as one of a 3-item list');
    }

    // ---------------------------------------------------------------
    // a save that cannot be published
    // ---------------------------------------------------------------

    /**
     * The chain service is unreachable for the save: the real client's
     * failure escapes the bridge, everything is undone, the answer is the
     * fixed 503, and the real error is reported once and never answered.
     */
    private function assertNotSaved(string $url, string $context): void
    {
        // Everything reported, caught through the node's real exception
        // handler (and kept out of the log).
        $reported = [];
        $this->app->make(ExceptionHandler::class)->reportable(function (\Throwable $e) use (&$reported) {
            $reported[] = $e;

            return false;
        });
        Carbon::setTestNow(Carbon::now()->addSeconds(2));
        $listsBefore = $this->listRows();
        $before = $this->itemRows();
        $this->chain->reset();
        $this->chain->failPublishFrom(1);
        $port = (string) $this->chain->closedPort();
        $realText = "Could not connect to 127.0.0.1:{$port}";

        $response = $this->postJson($url);

        $this->assertSame(503, $response->getStatusCode(), "{$context}: status");
        $this->assertSame(self::NOT_SAVED, $response->json(), "{$context}: the fixed answer");
        $body = (string) $response->getContent();
        foreach (['127.0.0.1', $port, 'Could not connect', 'Error saving', 'ClarionApp'] as $leak) {
            $this->assertStringNotContainsString($leak, $body, "{$context}: the answer does not contain \"{$leak}\"");
        }

        $this->assertSame($before, $this->itemRows(), "{$context}: every item row is unchanged");
        $this->assertSame($listsBefore, $this->listRows(), "{$context}: the list row is unchanged");
        $this->assertSame([], $this->chain->published, "{$context}: nothing is recorded on the chain");

        $this->assertCount(1, $reported, "{$context}: the failure is reported exactly once");
        $failure = $reported[0];
        $texts = [$failure->getMessage(), $failure->getPrevious()?->getMessage() ?? ''];
        $this->assertTrue(
            str_contains($texts[0], $realText) || str_contains($texts[1], $realText),
            "{$context}: the reported failure carries the real client's \"{$realText}\" (got: ".implode(' / ', $texts).')'
        );

        $this->chain->reset();
    }

    #[Test]
    public function a_check_that_cannot_be_published_changes_nothing_and_answers_the_fixed_503(): void
    {
        [$listId, [, $eggs]] = $this->makeList(['Milk', 'Eggs', 'Bread']);

        $this->assertNotSaved($this->checkUrl($listId, $eggs), 'check');
        $this->assertNull(DB::table(self::ITEMS)->where('id', $eggs)->value('done_at'), 'Eggs is still not done');
    }

    #[Test]
    public function an_uncheck_that_cannot_be_published_changes_nothing_and_answers_the_fixed_503(): void
    {
        [$listId, [, $eggs]] = $this->makeList(['Milk', 'Eggs', 'Bread']);
        $this->postJson($this->checkUrl($listId, $eggs))->assertOk();
        $raw = self::nowRaw();

        $this->assertNotSaved($this->uncheckUrl($listId, $eggs), 'uncheck');
        $this->assertSame($raw, DB::table(self::ITEMS)->where('id', $eggs)->value('done_at'), 'Eggs keeps its completion time');
    }
}
