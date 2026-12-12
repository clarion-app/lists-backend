<?php

namespace Tests\Feature;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\RecordingMultiChain;
use Tests\TestCase;

/**
 * A whole-list save (PUT or PATCH lists/{id}) keeps the items it can match
 * instead of replacing them: an entry sent with the id of a live item of this
 * list keeps that item; an entry without one is matched to the first
 * not-yet-matched live item of the same name in the list's current order;
 * anything else becomes a new item; live items left unmatched are removed.
 * The sequence sent becomes the list's order.
 *
 * Every case goes through the real route with the bridge on and a recording
 * chain, and checks the outcome by id and order.
 */
class WholeListSaveTest extends TestCase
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

    /**
     * Create a list with $names through POST lists; returns [listId, ids in
     * the sequence sent]. The clock then moves on, so any later write shows
     * in updated_at.
     *
     * @param list<string> $names
     * @return array{string, list<string>}
     */
    private function makeList(array $names, string $listName = 'Groceries'): array
    {
        $response = $this->postJson($this->api('/lists'), [
            'name'  => $listName,
            'items' => array_map(fn (string $n) => ['name' => $n], $names),
        ]);
        $response->assertStatus(201);
        $ids = array_column($response->json('items'), 'id');
        $this->assertSame($names, array_column($response->json('items'), 'name'), 'premise: created in the sequence sent');

        Carbon::setTestNow(Carbon::now()->addSeconds(2));
        $this->chain->reset();

        return [(string) $response->json('id'), $ids];
    }

    private function save(string $listId, array $body, string $method = 'PUT')
    {
        return $this->json($method, $this->api("/lists/{$listId}"), $body);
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

    private function snapshot(): array
    {
        return [
            'lists' => DB::table(self::LISTS)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            'items' => DB::table(self::ITEMS)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
        ];
    }

    /** @return list<array{id: string, name: string}> what GET lists/{id} answers, in order */
    private function shown(string $listId): array
    {
        $response = $this->getJson($this->api("/lists/{$listId}"));
        $response->assertOk();

        return array_map(fn (array $i) => ['id' => $i['id'], 'name' => $i['name']], $response->json('items'));
    }

    /** @return list<array{id: string, name: string}> */
    private static function idsAndNames(array $items): array
    {
        return array_map(fn (array $i) => ['id' => $i['id'], 'name' => $i['name']], $items);
    }

    private function assertRemoved(string $id, string $context): void
    {
        $row = DB::table(self::ITEMS)->where('id', $id)->first();
        $this->assertNotNull($row, "{$context}: the row is kept (soft delete)");
        $this->assertNotNull($row->deleted_at, "{$context}: the item is removed");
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
    // the scenarios
    // ---------------------------------------------------------------

    #[Test]
    public function identified_entries_keep_their_items_in_the_order_sent_and_the_rest_is_removed(): void
    {
        [$listId, [$a, $b, $c]] = $this->makeList(['Milk', 'Eggs', 'Bread']);

        $response = $this->save($listId, ['items' => [
            ['id' => $b, 'name' => 'Free-range eggs'],
            ['id' => $a, 'name' => 'Milk'],
        ]]);

        $response->assertStatus(200);
        $expected = [['id' => $b, 'name' => 'Free-range eggs'], ['id' => $a, 'name' => 'Milk']];
        $this->assertSame($expected, self::idsAndNames($response->json('items')), 'the answer holds the items in the sequence sent');
        $this->assertSame($expected, $this->shown($listId));
        $this->assertRemoved($c, 'Bread');
        $this->assertCount(3, $this->itemRows($listId), 'no row was added');
    }

    #[Test]
    public function the_same_save_through_patch_does_the_same(): void
    {
        [$listId, [$a, $b, $c]] = $this->makeList(['Milk', 'Eggs', 'Bread']);

        $response = $this->save($listId, ['items' => [
            ['id' => $b, 'name' => 'Free-range eggs'],
            ['id' => $a, 'name' => 'Milk'],
        ]], 'PATCH');

        $response->assertStatus(200);
        $this->assertSame([['id' => $b, 'name' => 'Free-range eggs'], ['id' => $a, 'name' => 'Milk']], $this->shown($listId));
        $this->assertRemoved($c, 'Bread');
    }

    #[Test]
    public function unidentified_entries_are_matched_by_name_and_take_the_order_sent(): void
    {
        [$listId, [$a, $b]] = $this->makeList(['Milk', 'Eggs']);

        $this->save($listId, ['items' => [['name' => 'Eggs'], ['name' => 'Milk']]])->assertStatus(200);

        $this->assertSame([['id' => $b, 'name' => 'Eggs'], ['id' => $a, 'name' => 'Milk']], $this->shown($listId));
        $this->assertCount(2, $this->itemRows($listId));
    }

    #[Test]
    public function a_new_name_becomes_a_new_item_after_the_matched_one(): void
    {
        [$listId, [$a]] = $this->makeList(['Milk']);

        $this->save($listId, ['items' => [['name' => 'Milk'], ['name' => 'Butter']]])->assertStatus(200);

        $shown = $this->shown($listId);
        $this->assertSame(['Milk', 'Butter'], array_column($shown, 'name'));
        $this->assertSame($a, $shown[0]['id'], 'Milk keeps its id');
        $this->assertNotSame($a, $shown[1]['id'], 'Butter is a new item');
        $this->assertCount(2, $this->itemRows($listId));
    }

    #[Test]
    public function of_two_items_with_the_same_name_the_first_is_kept_and_the_second_removed(): void
    {
        [$listId, [$first, $second]] = $this->makeList(['Milk', 'Milk']);

        $this->save($listId, ['items' => [['name' => 'Milk']]])->assertStatus(200);

        $this->assertSame([['id' => $first, 'name' => 'Milk']], $this->shown($listId));
        $this->assertRemoved($second, 'the second Milk');
    }

    #[Test]
    public function a_name_sent_twice_keeps_the_item_for_the_first_and_adds_one_for_the_second(): void
    {
        [$listId, [$a]] = $this->makeList(['Milk']);

        $this->save($listId, ['items' => [['name' => 'Milk'], ['name' => 'Milk']]])->assertStatus(200);

        $shown = $this->shown($listId);
        $this->assertSame(['Milk', 'Milk'], array_column($shown, 'name'));
        $this->assertSame($a, $shown[0]['id']);
        $this->assertNotSame($a, $shown[1]['id']);
    }

    #[Test]
    public function an_identified_item_is_not_also_matched_by_name(): void
    {
        [$listId, [$a, $b]] = $this->makeList(['Milk', 'Eggs']);

        $this->save($listId, ['items' => [['id' => $a, 'name' => 'Milk'], ['name' => 'Milk']]])->assertStatus(200);

        $shown = $this->shown($listId);
        $this->assertSame(['Milk', 'Milk'], array_column($shown, 'name'));
        $this->assertSame($a, $shown[0]['id'], 'the identified entry keeps A');
        $this->assertNotSame($a, $shown[1]['id'], 'the unidentified Milk is a new item');
        $this->assertRemoved($b, 'Eggs');
    }

    #[Test]
    public function an_empty_items_list_removes_every_item_and_keeps_the_list_and_its_name(): void
    {
        [$listId, $ids] = $this->makeList(['Milk', 'Eggs'], 'Weekend');

        $response = $this->save($listId, ['items' => []]);

        $response->assertStatus(200);
        $response->assertJsonPath('name', 'Weekend');
        $this->assertSame([], $response->json('items'));
        $this->assertSame([], $this->shown($listId));
        foreach ($ids as $id) {
            $this->assertRemoved($id, 'every item');
        }
        $published = array_map(fn (array $p) => $p['tableData'], $this->chain->payloadsForTable(self::ITEMS));
        $this->assertEqualsCanonicalizing($ids, array_column($published, 'id'), 'each removal is published, one by one');
        foreach ($published as $data) {
            $this->assertNotNull($data['deleted_at'] ?? null, 'a published removal carries deleted_at');
        }
        $this->assertNull($this->listRow($listId)['deleted_at'], 'the list is kept');
    }

    #[Test]
    public function a_save_with_only_a_name_renames_the_list_and_writes_no_item_row(): void
    {
        [$listId, $ids] = $this->makeList(['Milk', 'Eggs']);
        $before = $this->itemRows($listId);

        $response = $this->save($listId, ['name' => 'Weekly shop']);

        $response->assertStatus(200);
        $response->assertJsonPath('name', 'Weekly shop');
        $this->assertSame('Weekly shop', $this->listRow($listId)['name']);
        $this->assertSame($before, $this->itemRows($listId), 'every item row unchanged');
        $this->assertSame([], $this->chain->payloadsForTable(self::ITEMS), 'no item row published');
        $this->assertSame($ids, array_column($this->shown($listId), 'id'));
    }

    #[Test]
    public function an_identical_repeated_save_writes_nothing_and_publishes_nothing(): void
    {
        [$listId, [$a, $b, $c]] = $this->makeList(['Milk', 'Eggs', 'Bread']);
        $body = ['name' => 'Groceries', 'items' => [
            ['id' => $c, 'name' => 'Bread'],
            ['name' => 'Jam'],
            ['id' => $a, 'name' => 'Whole milk'],
            ['name' => 'Eggs'],
            ['name' => 'Eggs'],
        ]];
        $first = $this->save($listId, $body);
        $first->assertStatus(200);
        $this->assertSame(['Bread', 'Jam', 'Whole milk', 'Eggs', 'Eggs'], array_column($first->json('items'), 'name'), 'premise: the first save');
        $this->assertSame($b, $first->json('items.3.id'), 'premise: Eggs matched by name');

        $before = $this->snapshot();
        $shownBefore = $this->shown($listId);
        // A write would now change the second-resolution updated_at.
        Carbon::setTestNow(Carbon::now()->addSeconds(2));
        $this->chain->reset();
        DB::flushQueryLog();
        DB::enableQueryLog();

        $repeat = $this->save($listId, $body);

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $repeat->assertStatus(200);
        $this->assertNoWriteStatement($queries, 'identical repeat');
        $this->assertSame([], $this->chain->published, 'an identical repeat publishes nothing');
        $this->assertSame($before, $this->snapshot(), 'every row unchanged, updated_at included, list row included');
        $this->assertSame($shownBefore, $this->shown($listId));
        $this->assertSame($shownBefore, self::idsAndNames($repeat->json('items')));
    }

    #[Test]
    public function an_invalid_entry_refuses_the_whole_save_and_changes_nothing(): void
    {
        [$listId] = $this->makeList(['Milk', 'Eggs']);
        $before = $this->snapshot();

        foreach (['blank' => '   ', 'too long' => str_repeat('x', 256)] as $case => $name) {
            $response = $this->save($listId, ['name' => 'Renamed', 'items' => [['name' => 'Milk'], ['name' => $name]]]);

            $response->assertStatus(400);
            $this->assertArrayHasKey('items.1.name', $response->json('errors') ?? [], "{$case}: the refusal names the entry");
            $this->assertSame($before, $this->snapshot(), "{$case}: nothing changes");
            $this->assertSame([], $this->chain->published, "{$case}: nothing is published");
        }
    }

    #[Test]
    public function a_list_created_with_items_keeps_the_sequence_sent(): void
    {
        $response = $this->postJson($this->api('/lists'), ['name' => 'Errands', 'items' => [
            ['name' => 'Post office'], ['name' => 'Bank'], ['name' => 'Bakery'],
        ]]);

        $response->assertStatus(201);
        $listId = (string) $response->json('id');
        $this->assertSame(['Post office', 'Bank', 'Bakery'], array_column($response->json('items'), 'name'));
        $this->assertSame(['Post office', 'Bank', 'Bakery'], array_column($this->shown($listId), 'name'));
    }

    // ---------------------------------------------------------------
    // identification
    // ---------------------------------------------------------------

    #[Test]
    public function an_id_that_is_not_a_string_or_names_no_live_item_of_this_list_is_unidentified(): void
    {
        [$listId, [$milk, $eggs, $gone]] = $this->makeList(['Milk', 'Eggs', 'Gone']);
        $this->deleteJson($this->api("/lists/{$listId}/items/{$gone}"))->assertStatus(204);
        [$otherListId, [$otherItem]] = $this->makeList(['Elsewhere'], 'Other');
        $otherBefore = $this->itemRows($otherListId);
        $goneBefore = $this->itemRows($listId)[$gone];

        $response = $this->save($listId, ['items' => [
            ['id' => 5, 'name' => 'Milk'],                       // a number: matched by name
            ['id' => null, 'name' => 'Eggs'],                    // null: matched by name
            ['id' => '1733990000000', 'name' => 'Tea'],          // a temporary id: new
            ['id' => $gone, 'name' => 'Coffee'],                 // a removed item's id: new
            ['id' => $otherItem, 'name' => 'Sugar'],             // another list's item: new
        ]]);

        $response->assertStatus(200);
        $shown = $this->shown($listId);
        $this->assertSame(['Milk', 'Eggs', 'Tea', 'Coffee', 'Sugar'], array_column($shown, 'name'));
        $this->assertSame($milk, $shown[0]['id'], 'a numeric id: Milk matched by name');
        $this->assertSame($eggs, $shown[1]['id'], 'a null id: Eggs matched by name');
        foreach ([2, 3, 4] as $i) {
            $this->assertNotContains($shown[$i]['id'], [$milk, $eggs, $gone, $otherItem, '1733990000000'], "{$shown[$i]['name']} is a new item");
        }
        $this->assertSame($goneBefore, $this->itemRows($listId)[$gone], 'the removed item stays as it was');
        $this->assertSame($otherBefore, $this->itemRows($otherListId), 'the other list\'s item is untouched');
        $this->assertSame([['id' => $otherItem, 'name' => 'Elsewhere']], $this->shown($otherListId));
    }

    #[Test]
    public function extra_keys_in_an_entry_are_ignored(): void
    {
        [$listId, [$a]] = $this->makeList(['Milk']);
        $before = $this->itemRows($listId)[$a];

        $response = $this->save($listId, ['items' => [
            ['id' => $a, 'name' => 'Milk', 'item_list_id' => 'not-a-list', 'created_at' => '2000-01-01 00:00:00', 'deleted_at' => '2000-01-01 00:00:00', 'colour' => 'blue'],
        ]]);

        $response->assertStatus(200);
        $this->assertSame([['id' => $a, 'name' => 'Milk']], $this->shown($listId));
        $this->assertSame($before, $this->itemRows($listId)[$a], 'nothing of the extra keys reached the row');
    }

    #[Test]
    public function names_match_byte_for_byte(): void
    {
        [$listId, [$a, $b]] = $this->makeList(['Milk', 'Eggs']);

        $this->save($listId, ['items' => [['name' => 'milk'], ['name' => 'Eggs']]])->assertStatus(200);

        $shown = $this->shown($listId);
        $this->assertSame(['milk', 'Eggs'], array_column($shown, 'name'));
        $this->assertNotSame($a, $shown[0]['id'], '"milk" is not "Milk": a new item');
        $this->assertSame($b, $shown[1]['id'], 'the exact name is matched');
        $this->assertRemoved($a, 'Milk');
    }

    #[Test]
    public function a_position_sent_in_an_entry_is_ignored(): void
    {
        [$listId, [$a, $b]] = $this->makeList(['Milk', 'Eggs']);
        $positions = array_column($this->itemRows($listId), 'position', 'id');

        $response = $this->save($listId, ['items' => [
            ['id' => $a, 'name' => 'Milk', 'position' => 999999999999999],
            ['id' => $b, 'name' => 'Eggs', 'position' => -5],
            ['name' => 'Jam', 'position' => -10],
        ]]);

        $response->assertStatus(200);
        $rows = $this->itemRows($listId);
        $this->assertSame($positions[$a], $rows[$a]['position'], 'Milk keeps its position');
        $this->assertSame($positions[$b], $rows[$b]['position'], 'Eggs keeps its position');
        $this->assertSame(['Milk', 'Eggs', 'Jam'], array_column($this->shown($listId), 'name'), 'the sequence sent stands');
        foreach ($rows as $row) {
            $this->assertNotContains($row['position'], [999999999999999, -5, -10]);
        }
    }

    #[Test]
    public function a_position_sent_in_an_entry_of_a_new_list_is_ignored(): void
    {
        $response = $this->postJson($this->api('/lists'), ['name' => 'Errands', 'items' => [
            ['name' => 'First', 'position' => 900],
            ['name' => 'Second', 'position' => 100],
        ]]);

        $response->assertStatus(201);
        $listId = (string) $response->json('id');
        $this->assertSame(['First', 'Second'], array_column($this->shown($listId), 'name'));
        foreach ($this->itemRows($listId) as $row) {
            $this->assertNotContains($row['position'], [900, 100]);
        }
    }

    // ---------------------------------------------------------------
    // not found and precedence
    // ---------------------------------------------------------------

    #[Test]
    public function an_unknown_or_removed_list_answers_404_before_any_validation_and_nothing_is_written(): void
    {
        [$removedId] = $this->makeList(['Milk'], 'Removed');
        DB::table(self::LISTS)->where('id', $removedId)->update(['deleted_at' => '2026-12-12 09:00:00']);
        $before = $this->snapshot();

        $cases = [
            'unknown, valid body'   => ['00000000-0000-4000-8000-000000000000', ['name' => 'X', 'items' => [['name' => 'Milk']]]],
            'removed, valid body'   => [$removedId, ['name' => 'X', 'items' => [['name' => 'Milk']]]],
            'unknown, invalid body' => ['00000000-0000-4000-8000-000000000000', ['name' => '', 'items' => [['name' => '   ']]]],
            'removed, invalid body' => [$removedId, ['items' => 'not a list']],
        ];
        foreach ($cases as $case => [$id, $body]) {
            $response = $this->save($id, $body);

            $response->assertStatus(404);
            $this->assertSame(['message' => 'No list with this id.'], $response->json(), $case);
            $this->assertSame($before, $this->snapshot(), "{$case}: nothing written");
            $this->assertSame([], $this->chain->published, "{$case}: nothing published");
        }
    }

    #[Test]
    public function a_known_list_with_an_invalid_body_answers_400(): void
    {
        [$listId] = $this->makeList(['Milk']);
        $before = $this->snapshot();

        $response = $this->save($listId, ['name' => '', 'items' => [['name' => 'Milk']]]);

        $response->assertStatus(400);
        $this->assertSame(['errors' => ['name' => ['A list needs a name.']]], $response->json());
        $this->assertSame($before, $this->snapshot());
        $this->assertSame([], $this->chain->published);
    }
}
