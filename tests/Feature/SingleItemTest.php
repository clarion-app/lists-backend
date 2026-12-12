<?php

namespace Tests\Feature;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\RecordingMultiChain;
use Tests\TestCase;

/**
 * Changing one item leaves every other item alone: add, rename and remove
 * each touch exactly one item row, never the list row, and every other item
 * keeps its id, name, position and deleted_at.
 *
 * Everything goes through the real routes, with the bridge on and a
 * recording chain, so "nothing written" is checked three ways: the rows, the
 * query log and what was published.
 */
class SingleItemTest extends TestCase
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

    // ---------------------------------------------------------------
    // helpers
    // ---------------------------------------------------------------

    /** Create an empty list through the real route and return its id. */
    private function makeList(string $name = 'Groceries'): string
    {
        $response = $this->postJson($this->api('/lists'), ['name' => $name]);
        $response->assertStatus(201);

        return (string) $response->json('id');
    }

    /** Add one item through the real route, the clock moved on by $advanceMs first; return the answer's id. */
    private function add(string $listId, string $name, int $advanceMs = 10): string
    {
        Carbon::setTestNow(Carbon::now()->addMilliseconds($advanceMs));
        $response = $this->postJson($this->api("/lists/{$listId}/items"), ['name' => $name]);
        $response->assertStatus(201);

        return (string) $response->json('id');
    }

    /** @return array<string, array> every item row of the list, keyed by id, removed ones included */
    private function itemRows(string $listId): array
    {
        $rows = [];
        foreach (DB::table(self::ITEMS)->where('item_list_id', $listId)->get() as $row) {
            $rows[$row->id] = (array) $row;
        }

        return $rows;
    }

    private function listRow(string $listId): array
    {
        return (array) DB::table(self::LISTS)->where('id', $listId)->first();
    }

    /** @return list<string> the names GET lists/{id} answers, in the answer's order */
    private function shownNames(string $listId): array
    {
        $response = $this->getJson($this->api("/lists/{$listId}"));
        $response->assertOk();

        return array_column($response->json('items'), 'name');
    }

    /** @return list<string> the ids GET lists/{id} answers, in the answer's order */
    private function shownIds(string $listId): array
    {
        $response = $this->getJson($this->api("/lists/{$listId}"));
        $response->assertOk();

        return array_column($response->json('items'), 'id');
    }

    /** A list holding A, B, C, added one at a time; returns [listId, [A, B, C ids]]. */
    private function listABC(): array
    {
        $listId = $this->makeList();
        $ids = [];
        foreach (['A', 'B', 'C'] as $name) {
            $ids[$name] = $this->add($listId, $name);
        }

        return [$listId, $ids];
    }

    private function assertNoWriteStatement(array $queries, string $context): void
    {
        foreach ($queries as $query) {
            $sql = strtolower(ltrim($query['query']));
            $this->assertFalse(
                str_starts_with($sql, 'insert') || str_starts_with($sql, 'update') || str_starts_with($sql, 'delete'),
                "{$context}: a write statement ran: {$query['query']}"
            );
        }
    }

    // ---------------------------------------------------------------
    // add
    // ---------------------------------------------------------------

    #[Test]
    public function an_add_goes_last_and_leaves_every_other_item_row_unchanged(): void
    {
        [$listId, $ids] = $this->listABC();
        $before = $this->itemRows($listId);
        $listBefore = $this->listRow($listId);

        Carbon::setTestNow(Carbon::now()->addSeconds(2));
        $response = $this->postJson($this->api("/lists/{$listId}/items"), ['name' => 'D']);

        $response->assertStatus(201);
        $response->assertJsonPath('name', 'D');
        $response->assertJsonPath('item_list_id', $listId);
        $this->assertIsInt($response->json('position'), 'the added item is answered with its position');
        $dId = (string) $response->json('id');
        $this->assertNotContains($dId, $ids);

        $after = $this->itemRows($listId);
        foreach ($ids as $name => $id) {
            $this->assertSame($before[$id], $after[$id], "item {$name} is unchanged, row for row");
        }
        $this->assertCount(4, $after);
        $this->assertSame($listBefore, $this->listRow($listId), 'the list row is not written by an add');

        $this->assertSame(['A', 'B', 'C', 'D'], $this->shownNames($listId));
        $this->assertSame([$ids['A'], $ids['B'], $ids['C'], $dId], $this->shownIds($listId));
        $this->assertGreaterThan($after[$ids['C']]['position'], $after[$dId]['position'], 'D is placed after C');
    }

    #[Test]
    public function every_add_is_placed_after_the_one_before(): void
    {
        [$listId, $ids] = $this->listABC();
        $rows = $this->itemRows($listId);

        $this->assertNotNull($rows[$ids['A']]['position']);
        $this->assertLessThan($rows[$ids['B']]['position'], $rows[$ids['A']]['position']);
        $this->assertLessThan($rows[$ids['C']]['position'], $rows[$ids['B']]['position']);
    }

    #[Test]
    public function an_add_to_an_empty_list_is_its_first_item(): void
    {
        $listId = $this->makeList();

        $response = $this->postJson($this->api("/lists/{$listId}/items"), ['name' => 'Milk']);

        $response->assertStatus(201);
        $this->assertSame(['Milk'], $this->shownNames($listId));
        $this->assertSame([(string) $response->json('id')], array_keys($this->itemRows($listId)));
    }

    #[Test]
    public function a_position_sent_with_an_add_is_ignored(): void
    {
        [$listId, $ids] = $this->listABC();
        $first = $this->itemRows($listId)[$ids['A']]['position'];

        $response = $this->postJson($this->api("/lists/{$listId}/items"), ['name' => 'D', 'position' => -5]);

        $response->assertStatus(201);
        $dId = (string) $response->json('id');
        $stored = $this->itemRows($listId)[$dId]['position'];
        $this->assertNotSame(-5, $stored);
        $this->assertGreaterThan($first, $stored, 'the sent position did not put D first');
        $this->assertSame(['A', 'B', 'C', 'D'], $this->shownNames($listId));
    }

    #[Test]
    public function an_add_with_the_clock_behind_the_last_position_is_still_last(): void
    {
        [$listId, $ids] = $this->listABC();
        $lastPosition = $this->itemRows($listId)[$ids['C']]['position'];

        // The clock went back an hour.
        Carbon::setTestNow(Carbon::now()->subHour());
        $response = $this->postJson($this->api("/lists/{$listId}/items"), ['name' => 'D']);

        $response->assertStatus(201);
        $dPosition = $this->itemRows($listId)[(string) $response->json('id')]['position'];
        $this->assertGreaterThan($lastPosition, $dPosition, 'D is placed after C although the clock is behind');
        $this->assertSame(['A', 'B', 'C', 'D'], $this->shownNames($listId));
    }

    // ---------------------------------------------------------------
    // rename
    // ---------------------------------------------------------------

    #[Test]
    public function a_rename_keeps_the_items_id_and_place_and_leaves_the_others_unchanged(): void
    {
        [$listId, $ids] = $this->listABC();
        $before = $this->itemRows($listId);
        $listBefore = $this->listRow($listId);

        Carbon::setTestNow(Carbon::now()->addSeconds(2));
        $response = $this->patchJson($this->api("/lists/{$listId}/items/{$ids['B']}"), ['name' => 'Bread']);

        $response->assertStatus(200);
        $response->assertJsonPath('id', $ids['B']);
        $response->assertJsonPath('name', 'Bread');
        $response->assertJsonPath('position', $before[$ids['B']]['position']);

        $after = $this->itemRows($listId);
        $this->assertSame($before[$ids['A']], $after[$ids['A']], 'A unchanged');
        $this->assertSame($before[$ids['C']], $after[$ids['C']], 'C unchanged');
        $this->assertSame('Bread', $after[$ids['B']]['name']);
        $this->assertSame($before[$ids['B']]['position'], $after[$ids['B']]['position'], 'B keeps its position');
        $this->assertNull($after[$ids['B']]['deleted_at']);
        $this->assertCount(3, $after);
        $this->assertSame($listBefore, $this->listRow($listId), 'the list row is not written by a rename');

        $this->assertSame(['A', 'Bread', 'C'], $this->shownNames($listId));
        $this->assertSame([$ids['A'], $ids['B'], $ids['C']], $this->shownIds($listId));
    }

    #[Test]
    public function a_rename_to_the_same_name_writes_nothing_and_publishes_nothing(): void
    {
        [$listId, $ids] = $this->listABC();
        $before = $this->itemRows($listId);
        $listBefore = $this->listRow($listId);

        // A write would now change the second-resolution updated_at.
        Carbon::setTestNow(Carbon::now()->addSeconds(2));
        $this->chain->reset();
        DB::flushQueryLog();
        DB::enableQueryLog();

        $response = $this->patchJson($this->api("/lists/{$listId}/items/{$ids['B']}"), ['name' => 'B']);

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $response->assertStatus(200);
        $response->assertJsonPath('id', $ids['B']);
        $response->assertJsonPath('name', 'B');
        $this->assertNoWriteStatement($queries, 'unchanged rename');
        $this->assertSame([], $this->chain->published, 'an unchanged rename publishes nothing');
        $this->assertSame($before, $this->itemRows($listId), 'every item row unchanged, updated_at included');
        $this->assertSame($listBefore, $this->listRow($listId));
    }

    // ---------------------------------------------------------------
    // remove
    // ---------------------------------------------------------------

    #[Test]
    public function a_remove_leaves_the_other_items_unchanged_and_in_order(): void
    {
        [$listId, $ids] = $this->listABC();
        $before = $this->itemRows($listId);
        $listBefore = $this->listRow($listId);

        Carbon::setTestNow(Carbon::now()->addSeconds(2));
        $response = $this->deleteJson($this->api("/lists/{$listId}/items/{$ids['B']}"));

        $response->assertStatus(204);
        $after = $this->itemRows($listId);
        $this->assertSame($before[$ids['A']], $after[$ids['A']], 'A unchanged');
        $this->assertSame($before[$ids['C']], $after[$ids['C']], 'C unchanged');
        $this->assertNotNull($after[$ids['B']]['deleted_at'], 'B is removed (soft-deleted)');
        $this->assertSame($before[$ids['B']]['position'], $after[$ids['B']]['position'], 'a removal keeps the position');
        $this->assertSame($listBefore, $this->listRow($listId), 'the list row is not written by a remove');

        $this->assertSame(['A', 'C'], $this->shownNames($listId));
        $this->assertSame([$ids['A'], $ids['C']], $this->shownIds($listId));
    }

    #[Test]
    public function removing_the_last_item_leaves_the_list_with_its_name_and_no_items(): void
    {
        $listId = $this->makeList('Hardware');
        $only = $this->add($listId, 'Nails');

        $this->deleteJson($this->api("/lists/{$listId}/items/{$only}"))->assertStatus(204);

        $response = $this->getJson($this->api("/lists/{$listId}"));
        $response->assertOk();
        $response->assertJsonPath('name', 'Hardware');
        $this->assertSame([], $response->json('items'));
        $this->assertNull($this->listRow($listId)['deleted_at']);
    }
}
