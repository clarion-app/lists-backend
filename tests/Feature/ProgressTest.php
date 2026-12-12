<?php

namespace Tests\Feature;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Every answer that gives a list carries its progress, {done, total},
 * counted from the live items the answer gives; every item in an answer
 * carries whether it is done and, when it is, its completion time in ISO
 * 8601 UTC.
 *
 * Done state is set up by writing done_at on the rows directly, as a check
 * made on another node leaves them once replicated: the raw stored literal
 * is a UTC wall-clock time, Y-m-d H:i:s.
 *
 * Progress is counted from the items already read for the answer, so the
 * number of queries an answer makes does not grow with the number of lists
 * or items.
 */
class ProgressTest extends TestCase
{
    private const ITEMS = 'clarion_app_lists_items';
    private const LISTS = 'clarion_app_lists_item_lists';

    private const EIGHT = ['Milk', 'Eggs', 'Bread', 'Butter', 'Jam', 'Tea', 'Rice', 'Salt'];

    private ?string $previousTimezone = null;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-12 10:00:00.000000', 'UTC'));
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
     * A list made through the real route; returns [list id, item ids in order].
     *
     * @param list<string> $names
     * @return array{string, list<string>}
     */
    private function makeList(string $name, array $names): array
    {
        $response = $this->postJson($this->api('/lists'), ['name' => $name, 'items' => array_map(fn (string $n) => ['name' => $n], $names)]);
        $response->assertStatus(201);
        Carbon::setTestNow(Carbon::now()->addSecond());

        return [(string) $response->json('id'), array_column($response->json('items'), 'id')];
    }

    /** Mark items done as a replicated check leaves them: the raw literal written on the rows. */
    private function markDone(array $itemIds, string $raw = '2026-12-12 09:00:00'): void
    {
        DB::table(self::ITEMS)->whereIn('id', $itemIds)->update(['done_at' => $raw]);
    }

    /** @return array{done: int, total: int} */
    private static function progress(int $done, int $total): array
    {
        return ['done' => $done, 'total' => $total];
    }

    /**
     * The list answer's progress is the one expected and agrees with the
     * answer's own items: total = their number, done = those with done true.
     */
    private function assertListProgress(array $list, int $done, int $total, string $context): void
    {
        $this->assertArrayHasKey('progress', $list, "{$context}: the list carries its progress");
        $this->assertSame(self::progress($done, $total), $list['progress'], "{$context}: progress");

        $items = $list['items'] ?? [];
        foreach ($items as $i => $item) {
            $this->assertArrayHasKey('done', $item, "{$context}: item {$i} carries done");
            $this->assertIsBool($item['done'], "{$context}: item {$i}'s done is a boolean");
        }
        $this->assertSame(
            self::progress(count(array_filter($items, fn (array $item) => $item['done'] === true)), count($items)),
            $list['progress'],
            "{$context}: progress equals the answer's own items"
        );
    }

    /** @return array<string, array> list answers of GET lists, by id */
    private function getLists(): array
    {
        $response = $this->getJson($this->api('/lists'));
        $response->assertOk();

        return array_column($response->json(), null, 'id');
    }

    private function getList(string $listId): array
    {
        $response = $this->getJson($this->api("/lists/{$listId}"));
        $response->assertOk();

        return $response->json();
    }

    /** Assert $listId's progress in GET lists and GET lists/{id}. */
    private function assertReadsShow(string $listId, int $done, int $total, string $context): void
    {
        $lists = $this->getLists();
        $this->assertArrayHasKey($listId, $lists, "{$context}: GET lists has the list");
        $this->assertListProgress($lists[$listId], $done, $total, "{$context} (GET lists)");
        $this->assertListProgress($this->getList($listId), $done, $total, "{$context} (GET lists/{id})");
    }

    private function itemIn(array $list, string $itemId): array
    {
        foreach ($list['items'] as $item) {
            if ($item['id'] === $itemId) {
                return $item;
            }
        }
        $this->fail("item {$itemId} is not in the answer");
    }

    // ---------------------------------------------------------------
    // progress in every list answer
    // ---------------------------------------------------------------

    #[Test]
    public function reads_give_progress_for_an_empty_list_none_some_and_all_checked(): void
    {
        [$empty] = $this->makeList('Empty', []);
        [$none] = $this->makeList('None', self::EIGHT);
        [$some, $someIds] = $this->makeList('Some', self::EIGHT);
        [$all, $allIds] = $this->makeList('All', self::EIGHT);
        $this->markDone([$someIds[0], $someIds[3], $someIds[7]]);
        $this->markDone($allIds);

        $this->assertReadsShow($empty, 0, 0, 'empty list');
        $this->assertReadsShow($none, 0, 8, 'none checked');
        $this->assertReadsShow($some, 3, 8, 'some checked');
        $this->assertReadsShow($all, 8, 8, 'all checked');

        foreach ($this->getLists() as $id => $list) {
            $this->assertArrayHasKey('progress', $list, "GET lists: list {$id} carries its progress");
        }
    }

    #[Test]
    public function a_create_answers_its_progress(): void
    {
        $response = $this->postJson($this->api('/lists'), ['name' => 'Groceries', 'items' => [['name' => 'Milk'], ['name' => 'Eggs']]]);
        $response->assertStatus(201);
        $this->assertListProgress($response->json(), 0, 2, 'create with items');

        $response = $this->postJson($this->api('/lists'), ['name' => 'Empty']);
        $response->assertStatus(201);
        $this->assertListProgress($response->json(), 0, 0, 'create empty');
    }

    #[Test]
    public function whole_list_saves_answer_their_progress_and_keep_checked_items_checked(): void
    {
        [$listId, $ids] = $this->makeList('Groceries', self::EIGHT);
        $this->markDone([$ids[1], $ids[2], $ids[5]]);
        $entries = array_map(fn (string $id, string $name) => ['id' => $id, 'name' => $name], $ids, self::EIGHT);

        $put = $this->putJson($this->api("/lists/{$listId}"), ['name' => 'Groceries', 'items' => $entries]);
        $put->assertOk();
        $this->assertListProgress($put->json(), 3, 8, 'PUT whole-list save');

        $patch = $this->patchJson($this->api("/lists/{$listId}"), ['name' => 'Weekly shop']);
        $patch->assertOk();
        $this->assertListProgress($patch->json(), 3, 8, 'PATCH name only');

        $patch = $this->patchJson($this->api("/lists/{$listId}"), ['items' => array_reverse($entries)]);
        $patch->assertOk();
        $this->assertListProgress($patch->json(), 3, 8, 'PATCH whole-list re-order');
    }

    #[Test]
    public function a_clone_and_a_move_answer_their_progress(): void
    {
        [$listId, $ids] = $this->makeList('Groceries', self::EIGHT);
        $this->markDone([$ids[0], $ids[4], $ids[6]]);

        $move = $this->postJson($this->api("/lists/{$listId}/items/{$ids[0]}/move"), ['to' => 'last']);
        $move->assertOk();
        $this->assertListProgress($move->json(), 3, 8, 'move');

        $clone = $this->postJson($this->api("/lists/{$listId}/clone"));
        $clone->assertStatus(201);
        $this->assertListProgress($clone->json(), 0, 8, 'clone (copies are unchecked)');
    }

    #[Test]
    public function removed_items_are_never_counted_whether_checked_or_not(): void
    {
        [$listId, $ids] = $this->makeList('Groceries', self::EIGHT);
        $this->markDone([$ids[0], $ids[1], $ids[2]]);
        // One checked and one unchecked item removed, as a replicated removal leaves them.
        DB::table(self::ITEMS)->whereIn('id', [$ids[0], $ids[5]])->update(['deleted_at' => '2026-12-12 09:30:00']);

        $this->assertReadsShow($listId, 2, 6, 'two removed');
    }

    #[Test]
    public function an_add_grows_only_the_total_and_removing_a_checked_item_shrinks_both(): void
    {
        [$listId, $ids] = $this->makeList('Groceries', self::EIGHT);
        $this->markDone([$ids[0], $ids[1], $ids[2]]);

        $this->postJson($this->api("/lists/{$listId}/items"), ['name' => 'Flour'])->assertStatus(201);
        $this->assertReadsShow($listId, 3, 9, 'after an add');

        $this->deleteJson($this->api("/lists/{$listId}/items/{$ids[1]}"))->assertStatus(204);
        $this->assertReadsShow($listId, 2, 8, 'after removing a checked item');
    }

    // ---------------------------------------------------------------
    // progress after checks made through the routes
    // ---------------------------------------------------------------

    /** POST $action (check or uncheck) for $itemId; returns the list answer. */
    private function mark(string $action, string $listId, string $itemId): array
    {
        Carbon::setTestNow(Carbon::now()->addSecond());
        $response = $this->postJson($this->api("/lists/{$listId}/items/{$itemId}/{$action}"));
        $response->assertOk();

        return $response->json();
    }

    #[Test]
    public function checks_and_unchecks_through_the_routes_move_the_progress_in_every_answer(): void
    {
        [$listId, $ids] = $this->makeList('Groceries', self::EIGHT);
        foreach ([$ids[0], $ids[2], $ids[4]] as $itemId) {
            $this->mark('check', $listId, $itemId);
        }
        $this->assertReadsShow($listId, 3, 8, 'three checked through the route');

        $this->assertListProgress($this->mark('check', $listId, $ids[6]), 4, 8, 'check a fourth (answer)');
        $this->assertReadsShow($listId, 4, 8, 'check a fourth');

        $this->assertListProgress($this->mark('uncheck', $listId, $ids[6]), 3, 8, 'uncheck it (answer)');
        $this->assertReadsShow($listId, 3, 8, 'uncheck it');

        $this->deleteJson($this->api("/lists/{$listId}/items/{$ids[2]}"))->assertStatus(204);
        $this->assertReadsShow($listId, 2, 7, 'remove a checked item');

        $this->postJson($this->api("/lists/{$listId}/items"), ['name' => 'Flour'])->assertStatus(201);
        $this->assertReadsShow($listId, 2, 8, 'add an item');
    }

    // ---------------------------------------------------------------
    // done and done_at per item
    // ---------------------------------------------------------------

    #[Test]
    public function every_item_in_a_list_answer_carries_done_and_its_iso_completion_time(): void
    {
        [$listId, $ids] = $this->makeList('Groceries', ['Milk', 'Eggs', 'Bread']);
        $this->markDone([$ids[1]], '2026-12-12 10:00:00');

        foreach (['GET lists/{id}' => $this->getList($listId), 'GET lists' => $this->getLists()[$listId]] as $context => $list) {
            $this->assertSame(['done' => false, 'done_at' => null], array_intersect_key($this->itemIn($list, $ids[0]), ['done' => 0, 'done_at' => 0]), "{$context}: Milk");
            $this->assertSame(['done' => true, 'done_at' => '2026-12-12T10:00:00Z'], array_intersect_key($this->itemIn($list, $ids[1]), ['done' => 0, 'done_at' => 0]), "{$context}: Eggs");
            $this->assertSame(['done' => false, 'done_at' => null], array_intersect_key($this->itemIn($list, $ids[2]), ['done' => 0, 'done_at' => 0]), "{$context}: Bread");
            $this->assertArrayHasKey('done', $this->itemIn($list, $ids[0]), "{$context}: an unchecked item carries done");
            $this->assertArrayHasKey('done_at', $this->itemIn($list, $ids[0]), "{$context}: an unchecked item carries done_at");
        }
    }

    #[Test]
    public function the_completion_time_is_read_as_utc_whatever_the_application_time_zone(): void
    {
        $this->previousTimezone = date_default_timezone_get();
        config(['app.timezone' => 'America/New_York']);
        date_default_timezone_set('America/New_York');

        [$listId, $ids] = $this->makeList('Groceries', ['Milk', 'Eggs']);
        $this->markDone([$ids[0]], '2026-12-12 10:00:00');

        $this->assertSame('2026-12-12T10:00:00Z', $this->itemIn($this->getList($listId), $ids[0])['done_at'] ?? 'missing', 'no time zone conversion');
        $this->assertSame('2026-12-12T10:00:00Z', $this->itemIn($this->getLists()[$listId], $ids[0])['done_at'] ?? 'missing', 'no time zone conversion (GET lists)');
    }

    #[Test]
    public function a_stored_value_that_does_not_parse_answers_done_without_a_time(): void
    {
        [$listId, $ids] = $this->makeList('Groceries', ['Milk', 'Eggs']);
        $this->markDone([$ids[0]], 'garbage');

        $item = $this->itemIn($this->getList($listId), $ids[0]);
        $this->assertArrayHasKey('done', $item);
        $this->assertTrue($item['done'], 'a value is stored, so the item is done');
        $this->assertArrayHasKey('done_at', $item);
        $this->assertNull($item['done_at'], 'a value that does not parse gives no time');
        $this->assertListProgress($this->getList($listId), 1, 2, 'unparseable value counted as done');
    }

    #[Test]
    public function the_add_and_rename_answers_carry_done_and_done_at(): void
    {
        [$listId, $ids] = $this->makeList('Groceries', ['Milk', 'Eggs']);
        $this->markDone([$ids[1]], '2026-12-12 08:15:30');

        $added = $this->postJson($this->api("/lists/{$listId}/items"), ['name' => 'Bread']);
        $added->assertStatus(201);
        $this->assertArrayHasKey('done', $added->json(), 'add: done');
        $this->assertArrayHasKey('done_at', $added->json(), 'add: done_at');
        $this->assertFalse($added->json('done'), 'add: a new item is not done');
        $this->assertNull($added->json('done_at'), 'add: no completion time');

        $renamed = $this->patchJson($this->api("/lists/{$listId}/items/{$ids[1]}"), ['name' => 'Brown eggs']);
        $renamed->assertOk();
        $this->assertArrayHasKey('done', $renamed->json(), 'rename: done');
        $this->assertTrue($renamed->json('done'), 'rename: a checked item stays done');
        $this->assertSame('2026-12-12T08:15:30Z', $renamed->json('done_at'), 'rename: its completion time in ISO');
        $this->assertSame('2026-12-12 08:15:30', DB::table(self::ITEMS)->where('id', $ids[1])->value('done_at'), 'rename: the stored check mark is kept');
    }

    // ---------------------------------------------------------------
    // the keys answered
    // ---------------------------------------------------------------

    #[Test]
    public function answers_hold_only_columns_plus_done_items_and_progress(): void
    {
        [$listId, $ids] = $this->makeList('Groceries', ['Milk', 'Eggs']);
        $this->markDone([$ids[0]]);

        $itemKeys = array_merge(Schema::getColumnListing(self::ITEMS), ['done']);
        $listKeys = array_merge(Schema::getColumnListing(self::LISTS), ['items', 'progress']);
        sort($itemKeys);
        sort($listKeys);

        $keysOf = function (array $data): array {
            $keys = array_keys($data);
            sort($keys);

            return $keys;
        };
        $assertList = function (array $list, string $context) use ($itemKeys, $listKeys, $keysOf) {
            $this->assertSame($listKeys, $keysOf($list), "{$context}: the list's keys");
            foreach ($list['items'] as $item) {
                $this->assertSame($itemKeys, $keysOf($item), "{$context}: an item's keys");
            }
        };

        $assertList($this->getList($listId), 'GET lists/{id}');
        $assertList($this->getLists()[$listId], 'GET lists');

        $added = $this->postJson($this->api("/lists/{$listId}/items"), ['name' => 'Bread']);
        $added->assertStatus(201);
        $this->assertSame($itemKeys, $keysOf($added->json()), 'add: the item\'s keys');

        $renamed = $this->patchJson($this->api("/lists/{$listId}/items/{$ids[0]}"), ['name' => 'Whole milk']);
        $renamed->assertOk();
        $this->assertSame($itemKeys, $keysOf($renamed->json()), 'rename: the item\'s keys');
    }

    // ---------------------------------------------------------------
    // no query added
    // ---------------------------------------------------------------

    /**
     * Insert $lists lists of $items items each, some checked, straight into
     * the tables (the number of rows, not how they got there, is what these
     * cases measure). Returns the list ids.
     *
     * @return list<string>
     */
    private function seedLists(int $lists, int $items): array
    {
        $now = '2026-12-12 09:00:00';
        $listIds = [];
        $listRows = [];
        $itemRows = [];
        for ($l = 0; $l < $lists; $l++) {
            $listId = (string) Str::uuid();
            $listIds[] = $listId;
            $listRows[] = ['id' => $listId, 'name' => "List {$l}", 'created_at' => $now, 'updated_at' => $now];
            for ($i = 0; $i < $items; $i++) {
                $itemRows[] = [
                    'id'           => (string) Str::uuid(),
                    'item_list_id' => $listId,
                    'name'         => "Item {$i}",
                    'position'     => 1_000_000 + $i * 1000,
                    'done_at'      => $i % 3 === 0 ? $now : null,
                    'created_at'   => $now,
                    'updated_at'   => $now,
                ];
            }
        }
        foreach (array_chunk($listRows, 200) as $chunk) {
            DB::table(self::LISTS)->insert($chunk);
        }
        foreach (array_chunk($itemRows, 200) as $chunk) {
            DB::table(self::ITEMS)->insert($chunk);
        }

        return $listIds;
    }

    /** @return array{int, TestResponse} the number of queries $request made, and its answer */
    private function countQueries(callable $request): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $response = $request();
        } finally {
            $count = count(DB::getQueryLog());
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        return [$count, $response];
    }

    #[Test]
    public function get_lists_makes_the_same_number_of_queries_for_one_list_and_for_a_hundred_lists_of_fifty_items(): void
    {
        $this->seedLists(1, 3);
        [$one, $response] = $this->countQueries(fn () => $this->getJson($this->api('/lists')));
        $response->assertOk();
        $this->assertCount(1, $response->json(), 'premise: one list');

        $this->seedLists(99, 50);
        [$hundred, $response] = $this->countQueries(fn () => $this->getJson($this->api('/lists')));
        $response->assertOk();
        $this->assertCount(100, $response->json(), 'premise: a hundred lists');

        $this->assertSame($one, $hundred, 'GET lists makes the same number of queries whatever the number of lists and items');
        $this->assertSame(2, $hundred, 'GET lists reads the lists, then their items');
    }

    #[Test]
    public function get_list_makes_the_same_number_of_queries_for_three_items_and_for_fifty(): void
    {
        [$small] = $this->seedLists(1, 3);
        [$large] = $this->seedLists(1, 50);

        [$forSmall, $response] = $this->countQueries(fn () => $this->getJson($this->api("/lists/{$small}")));
        $response->assertOk();
        $this->assertCount(3, $response->json('items'), 'premise: three items');

        [$forLarge, $response] = $this->countQueries(fn () => $this->getJson($this->api("/lists/{$large}")));
        $response->assertOk();
        $this->assertCount(50, $response->json('items'), 'premise: fifty items');

        $this->assertSame($forSmall, $forLarge, 'GET lists/{id} makes the same number of queries whatever the number of items');
    }
}
