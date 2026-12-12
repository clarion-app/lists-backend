<?php

namespace Tests\Feature;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A whole-list save and single-item changes of the same list, one after the
 * other in either order, give the outcome of running them one at a time: the
 * second reads what the first wrote.
 *
 * Only these serial outcomes are asserted. SQLite turns the row lock that
 * serialises writers on a real node into a plain select, so a check on the
 * locking statement would prove nothing here; the lock itself is checked on
 * MariaDB by a person.
 */
class OverlapTest extends TestCase
{
    private const ITEMS = 'clarion_app_lists_items';

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-12 10:00:00.000000', 'UTC'));
        $this->signIn();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array{string, list<string>} list id, item ids in the sequence sent */
    private function makeList(array $names): array
    {
        $response = $this->postJson($this->api('/lists'), ['name' => 'Groceries', 'items' => array_map(fn ($n) => ['name' => $n], $names)]);
        $response->assertStatus(201);

        return [(string) $response->json('id'), array_column($response->json('items'), 'id')];
    }

    /** @return list<array{id: string, name: string}> */
    private function shown(string $listId): array
    {
        $response = $this->getJson($this->api("/lists/{$listId}"));
        $response->assertOk();

        return array_map(fn (array $i) => ['id' => $i['id'], 'name' => $i['name']], $response->json('items'));
    }

    private function add(string $listId, string $name): string
    {
        $response = $this->postJson($this->api("/lists/{$listId}/items"), ['name' => $name]);
        $response->assertStatus(201);

        return (string) $response->json('id');
    }

    #[Test]
    public function an_add_after_a_reordering_save_goes_last(): void
    {
        [$listId, [$milk, $eggs, $bread]] = $this->makeList(['Milk', 'Eggs', 'Bread']);

        Carbon::setTestNow(Carbon::now()->addSeconds(1));
        $this->putJson($this->api("/lists/{$listId}"), ['items' => [
            ['id' => $bread, 'name' => 'Bread'],
            ['id' => $milk, 'name' => 'Milk'],
            ['id' => $eggs, 'name' => 'Eggs'],
        ]])->assertStatus(200);

        // Same instant as the save: the add still lands after everything the save placed.
        $butter = $this->add($listId, 'Butter');

        $this->assertSame(
            [$bread, $milk, $eggs, $butter],
            array_column($this->shown($listId), 'id')
        );
    }

    #[Test]
    public function a_save_after_an_add_that_it_does_not_name_removes_the_added_item(): void
    {
        [$listId, [$milk, $eggs]] = $this->makeList(['Milk', 'Eggs']);

        Carbon::setTestNow(Carbon::now()->addSeconds(1));
        $butter = $this->add($listId, 'Butter');

        // The save was written before the add was seen: it names only Milk and Eggs.
        $this->putJson($this->api("/lists/{$listId}"), ['items' => [
            ['id' => $milk, 'name' => 'Milk'],
            ['id' => $eggs, 'name' => 'Eggs'],
        ]])->assertStatus(200);

        $this->assertSame([['id' => $milk, 'name' => 'Milk'], ['id' => $eggs, 'name' => 'Eggs']], $this->shown($listId));
        $this->assertNotNull(DB::table(self::ITEMS)->where('id', $butter)->value('deleted_at'), 'the added item is removed');
    }

    #[Test]
    public function a_rename_and_a_save_renaming_the_same_item_leave_the_later_name_in_one_place(): void
    {
        [$listId, [$milk, $eggs, $bread]] = $this->makeList(['Milk', 'Eggs', 'Bread']);
        $save = fn (string $name) => $this->putJson($this->api("/lists/{$listId}"), ['items' => [
            ['id' => $milk, 'name' => 'Milk'],
            ['id' => $eggs, 'name' => $name],
            ['id' => $bread, 'name' => 'Bread'],
        ]])->assertStatus(200);
        $rename = fn (string $name) => $this->patchJson($this->api("/lists/{$listId}/items/{$eggs}"), ['name' => $name])->assertStatus(200);

        // Rename first, then the save.
        $rename('Brown eggs');
        $save('Free-range eggs');
        $this->assertSame(
            [['id' => $milk, 'name' => 'Milk'], ['id' => $eggs, 'name' => 'Free-range eggs'], ['id' => $bread, 'name' => 'Bread']],
            $this->shown($listId),
            'rename then save: the save\'s name'
        );

        // The save first, then the rename.
        $save('Organic eggs');
        $rename('Duck eggs');
        $this->assertSame(
            [['id' => $milk, 'name' => 'Milk'], ['id' => $eggs, 'name' => 'Duck eggs'], ['id' => $bread, 'name' => 'Bread']],
            $this->shown($listId),
            'save then rename: the rename\'s name'
        );

        $this->assertSame(1, DB::table(self::ITEMS)->where('id', $eggs)->count(), 'one row for the item');
        $this->assertSame(3, DB::table(self::ITEMS)->where('item_list_id', $listId)->count(), 'no row added');
    }

    #[Test]
    public function a_save_naming_an_item_that_was_just_removed_treats_it_as_unidentified(): void
    {
        [$listId, [$milk, $eggs]] = $this->makeList(['Milk', 'Eggs']);
        $this->deleteJson($this->api("/lists/{$listId}/items/{$eggs}"))->assertStatus(204);
        $removedRow = (array) DB::table(self::ITEMS)->where('id', $eggs)->first();

        Carbon::setTestNow(Carbon::now()->addSeconds(1));
        $this->putJson($this->api("/lists/{$listId}"), ['items' => [
            ['id' => $milk, 'name' => 'Milk'],
            ['id' => $eggs, 'name' => 'Eggs'],
        ]])->assertStatus(200);

        $shown = $this->shown($listId);
        $this->assertSame(['Milk', 'Eggs'], array_column($shown, 'name'));
        $this->assertSame($milk, $shown[0]['id']);
        $this->assertNotSame($eggs, $shown[1]['id'], 'Eggs is a new item, not the removed one brought back');
        $this->assertSame($removedRow, (array) DB::table(self::ITEMS)->where('id', $eggs)->first(), 'the removed item stays as it was');
    }

    // ---------------------------------------------------------------
    // a move and another change, one after the other
    // ---------------------------------------------------------------

    /** Move $itemId with $body a second on; it must answer 200 with $expected (ids in order), as a following GET does. */
    private function move(string $listId, string $itemId, array $body, array $expected, string $context): void
    {
        Carbon::setTestNow(Carbon::now()->addSeconds(1));
        $response = $this->postJson($this->api("/lists/{$listId}/items/{$itemId}/move"), $body);
        $response->assertStatus(200);
        $this->assertSame($expected, array_column($response->json('items'), 'id'), "{$context}: the move's answer");
        $this->assertSame($expected, array_column($this->shown($listId), 'id'), "{$context}: GET after the move");
    }

    /** A whole-list save sending every item of $order (ids) with its name. */
    private function saveWhole(string $listId, array $order, array $names): void
    {
        Carbon::setTestNow(Carbon::now()->addSeconds(1));
        $this->putJson($this->api("/lists/{$listId}"), ['items' => array_map(
            fn (string $id) => ['id' => $id, 'name' => $names[$id]],
            $order
        )])->assertStatus(200);
    }

    private function snapshot(): array
    {
        return [
            'lists' => DB::table('clarion_app_lists_item_lists')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            'items' => DB::table(self::ITEMS)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
        ];
    }

    #[Test]
    public function a_move_then_a_whole_list_save_leaves_the_saves_sequence(): void
    {
        [$listId, [$milk, $eggs, $bread, $butter]] = $this->makeList(['Milk', 'Eggs', 'Bread', 'Butter']);
        $names = [$milk => 'Milk', $eggs => 'Eggs', $bread => 'Bread', $butter => 'Butter'];

        $this->move($listId, $butter, ['to' => 'first'], [$butter, $milk, $eggs, $bread], 'Butter to first');

        // The save was written before the move was seen: the original order.
        $this->saveWhole($listId, [$milk, $eggs, $bread, $butter], $names);

        $this->assertSame([$milk, $eggs, $bread, $butter], array_column($this->shown($listId), 'id'), 'the save\'s sequence wins');
    }

    #[Test]
    public function a_whole_list_save_then_a_move_moves_within_the_saved_order(): void
    {
        [$listId, [$milk, $eggs, $bread, $butter]] = $this->makeList(['Milk', 'Eggs', 'Bread', 'Butter']);
        $names = [$milk => 'Milk', $eggs => 'Eggs', $bread => 'Bread', $butter => 'Butter'];

        $this->move($listId, $butter, ['after' => $milk], [$milk, $butter, $eggs, $bread], 'Butter after Milk');
        $this->saveWhole($listId, [$bread, $eggs, $milk, $butter], $names);

        // Placed against the saved order, not the one before the save.
        $this->move($listId, $milk, ['before' => $eggs], [$bread, $milk, $eggs, $butter], 'Milk before Eggs after the save');
        $this->move($listId, $butter, ['after' => $bread], [$bread, $butter, $milk, $eggs], 'Butter after Bread after the save');
    }

    #[Test]
    public function a_move_then_a_removal_of_the_moved_item_removes_it_and_keeps_the_others_order(): void
    {
        [$listId, [$milk, $eggs, $bread, $butter]] = $this->makeList(['Milk', 'Eggs', 'Bread', 'Butter']);

        $this->move($listId, $eggs, ['to' => 'last'], [$milk, $bread, $butter, $eggs], 'Eggs to last');
        $this->move($listId, $milk, ['after' => $bread], [$bread, $milk, $butter, $eggs], 'Milk after Bread');

        Carbon::setTestNow(Carbon::now()->addSeconds(1));
        $this->deleteJson($this->api("/lists/{$listId}/items/{$milk}"))->assertStatus(204);

        $this->assertSame([$bread, $butter, $eggs], array_column($this->shown($listId), 'id'), 'the moved item is gone, the others in their order');
        $this->assertNotNull(DB::table(self::ITEMS)->where('id', $milk)->value('deleted_at'), 'the moved item is removed');
    }

    #[Test]
    public function a_removal_then_a_move_of_the_removed_item_answers_the_item_404_and_writes_nothing(): void
    {
        $chain = $this->enableRecordingBridge();
        [$listId, [$milk, $eggs, $bread]] = $this->makeList(['Milk', 'Eggs', 'Bread']);
        $this->deleteJson($this->api("/lists/{$listId}/items/{$eggs}"))->assertStatus(204);

        foreach ([['to' => 'first'], ['to' => 'last'], ['after' => $bread], ['before' => $milk]] as $body) {
            $context = 'move of the removed item '.json_encode($body);
            Carbon::setTestNow(Carbon::now()->addSeconds(1));
            $before = $this->snapshot();
            $chain->reset();

            $response = $this->postJson($this->api("/lists/{$listId}/items/{$eggs}/move"), $body);

            $response->assertStatus(404);
            $this->assertSame(['message' => 'No item with this id in this list.'], $response->json(), "{$context}: the item refusal");
            $this->assertSame($before, $this->snapshot(), "{$context}: every row unchanged");
            $this->assertSame([], $chain->published, "{$context}: nothing published");
        }

        $this->assertSame([$milk, $bread], array_column($this->shown($listId), 'id'));
    }

    #[Test]
    public function a_removal_of_the_neighbour_then_a_move_naming_it_answers_the_neighbour_404_and_writes_nothing(): void
    {
        $chain = $this->enableRecordingBridge();
        [$listId, [$milk, $eggs, $bread]] = $this->makeList(['Milk', 'Eggs', 'Bread']);
        $this->deleteJson($this->api("/lists/{$listId}/items/{$eggs}"))->assertStatus(204);

        foreach ([['after' => $eggs], ['before' => $eggs]] as $body) {
            $context = 'a move next to the removed item '.json_encode($body);
            Carbon::setTestNow(Carbon::now()->addSeconds(1));
            $before = $this->snapshot();
            $chain->reset();

            $response = $this->postJson($this->api("/lists/{$listId}/items/{$bread}/move"), $body);

            $response->assertStatus(404);
            $this->assertSame(['message' => 'The item to move next to is not in this list.'], $response->json(), "{$context}: the neighbour refusal");
            $this->assertSame($before, $this->snapshot(), "{$context}: every row unchanged");
            $this->assertSame([], $chain->published, "{$context}: nothing published");
        }

        $this->assertSame([$milk, $bread], array_column($this->shown($listId), 'id'));
    }

    #[Test]
    public function a_move_to_last_then_an_add_puts_the_added_item_after_it(): void
    {
        [$listId, [$milk, $eggs, $bread]] = $this->makeList(['Milk', 'Eggs', 'Bread']);

        // The clock reads earlier than the items' places (a clock set back).
        Carbon::setTestNow(Carbon::parse('2026-12-12 09:00:00.000000', 'UTC'));
        $response = $this->postJson($this->api("/lists/{$listId}/items/{$milk}/move"), ['to' => 'last']);
        $response->assertStatus(200);
        $this->assertSame([$eggs, $bread, $milk], array_column($response->json('items'), 'id'), 'Milk to last');

        // At the same instant, an add.
        $jam = $this->add($listId, 'Jam');

        $this->assertSame([$eggs, $bread, $milk, $jam], array_column($this->shown($listId), 'id'), 'the add goes after the moved item');
    }

    #[Test]
    public function a_second_move_is_placed_against_the_first_moves_saved_result(): void
    {
        [$listId, [$milk, $eggs, $bread, $butter]] = $this->makeList(['Milk', 'Eggs', 'Bread', 'Butter']);

        $this->move($listId, $butter, ['to' => 'first'], [$butter, $milk, $eggs, $bread], 'Butter to first');
        // Named relative to where the first move put Butter.
        $this->move($listId, $bread, ['after' => $butter], [$butter, $bread, $milk, $eggs], 'Bread after Butter');
        $this->move($listId, $milk, ['before' => $butter], [$milk, $butter, $bread, $eggs], 'Milk before Butter');
    }

    // ---------------------------------------------------------------
    // a check mark change and another change, one after the other
    // ---------------------------------------------------------------

    /** Check $itemId through the route a second on; returns the stored literal. */
    private function checkItem(string $listId, string $itemId): string
    {
        Carbon::setTestNow(Carbon::now()->addSeconds(1));
        $this->postJson($this->api("/lists/{$listId}/items/{$itemId}/check"))->assertOk();

        return Carbon::now()->utc()->format('Y-m-d H:i:s');
    }

    private function uncheckAll(string $listId): void
    {
        Carbon::setTestNow(Carbon::now()->addSeconds(1));
        $this->postJson($this->api("/lists/{$listId}/uncheck-all"))->assertOk();
    }

    private function rename(string $listId, string $itemId, string $name): void
    {
        Carbon::setTestNow(Carbon::now()->addSeconds(1));
        $this->patchJson($this->api("/lists/{$listId}/items/{$itemId}"), ['name' => $name])->assertOk();
    }

    /**
     * What GET answers for each item: id, name, done state and completion time.
     *
     * @return list<array{id: string, name: string, done: mixed, done_at: mixed}>
     */
    private function shownWithDone(string $listId): array
    {
        $response = $this->getJson($this->api("/lists/{$listId}"));
        $response->assertOk();

        return array_map(fn (array $i) => [
            'id'      => $i['id'],
            'name'    => $i['name'],
            'done'    => $i['done'] ?? 'missing',
            'done_at' => array_key_exists('done_at', $i) ? $i['done_at'] : 'missing',
        ], $response->json('items'));
    }

    /** @return array{id: string, name: string, done: bool, done_at: ?string} */
    private static function entry(string $id, string $name, ?string $raw): array
    {
        return [
            'id'      => $id,
            'name'    => $name,
            'done'    => $raw !== null,
            'done_at' => $raw === null ? null : Carbon::createFromFormat('Y-m-d H:i:s', $raw, 'UTC')->format('Y-m-d\TH:i:s\Z'),
        ];
    }

    #[Test]
    public function a_check_and_a_rename_of_the_same_item_in_either_order_leave_it_checked_and_renamed(): void
    {
        // Check, then rename.
        [$listId, [$milk, $eggs, $bread]] = $this->makeList(['Milk', 'Eggs', 'Bread']);
        $time = $this->checkItem($listId, $eggs);
        $this->rename($listId, $eggs, 'Brown eggs');
        $this->assertSame([
            self::entry($milk, 'Milk', null),
            self::entry($eggs, 'Brown eggs', $time),
            self::entry($bread, 'Bread', null),
        ], $this->shownWithDone($listId), 'check then rename');

        // Rename, then check.
        [$listId, [$milk, $eggs, $bread]] = $this->makeList(['Milk', 'Eggs', 'Bread']);
        $this->rename($listId, $eggs, 'Brown eggs');
        $time = $this->checkItem($listId, $eggs);
        $this->assertSame([
            self::entry($milk, 'Milk', null),
            self::entry($eggs, 'Brown eggs', $time),
            self::entry($bread, 'Bread', null),
        ], $this->shownWithDone($listId), 'rename then check');
    }

    #[Test]
    public function a_check_and_a_move_of_the_same_item_in_either_order_leave_it_checked_in_its_new_place(): void
    {
        // Check, then move.
        [$listId, [$milk, $eggs, $bread]] = $this->makeList(['Milk', 'Eggs', 'Bread']);
        $time = $this->checkItem($listId, $bread);
        $this->move($listId, $bread, ['to' => 'first'], [$bread, $milk, $eggs], 'check then move');
        $this->assertSame([
            self::entry($bread, 'Bread', $time),
            self::entry($milk, 'Milk', null),
            self::entry($eggs, 'Eggs', null),
        ], $this->shownWithDone($listId), 'check then move');

        // Move, then check.
        [$listId, [$milk, $eggs, $bread]] = $this->makeList(['Milk', 'Eggs', 'Bread']);
        $this->move($listId, $bread, ['to' => 'first'], [$bread, $milk, $eggs], 'move then check');
        $time = $this->checkItem($listId, $bread);
        $this->assertSame([
            self::entry($bread, 'Bread', $time),
            self::entry($milk, 'Milk', null),
            self::entry($eggs, 'Eggs', null),
        ], $this->shownWithDone($listId), 'move then check');
    }

    #[Test]
    public function a_check_and_a_whole_list_save_keeping_the_item_in_either_order_leave_it_checked_in_the_saved_order(): void
    {
        // Check, then a save that keeps the item, renames it and re-orders.
        [$listId, [$milk, $eggs, $bread]] = $this->makeList(['Milk', 'Eggs', 'Bread']);
        $time = $this->checkItem($listId, $eggs);
        $this->saveWhole($listId, [$eggs, $bread, $milk], [$milk => 'Milk', $eggs => 'Brown eggs', $bread => 'Bread']);
        $this->assertSame([
            self::entry($eggs, 'Brown eggs', $time),
            self::entry($bread, 'Bread', null),
            self::entry($milk, 'Milk', null),
        ], $this->shownWithDone($listId), 'check then save');

        // The save, then the check.
        [$listId, [$milk, $eggs, $bread]] = $this->makeList(['Milk', 'Eggs', 'Bread']);
        $this->saveWhole($listId, [$eggs, $bread, $milk], [$milk => 'Milk', $eggs => 'Brown eggs', $bread => 'Bread']);
        $time = $this->checkItem($listId, $eggs);
        $this->assertSame([
            self::entry($eggs, 'Brown eggs', $time),
            self::entry($bread, 'Bread', null),
            self::entry($milk, 'Milk', null),
        ], $this->shownWithDone($listId), 'save then check');
    }

    #[Test]
    public function a_check_then_a_removal_removes_the_item_and_a_removal_then_a_check_answers_the_item_404_and_writes_nothing(): void
    {
        $chain = $this->enableRecordingBridge();

        // Check, then remove.
        [$listId, [$milk, $eggs, $bread]] = $this->makeList(['Milk', 'Eggs', 'Bread']);
        $this->checkItem($listId, $eggs);
        Carbon::setTestNow(Carbon::now()->addSeconds(1));
        $this->deleteJson($this->api("/lists/{$listId}/items/{$eggs}"))->assertStatus(204);
        $this->assertSame([self::entry($milk, 'Milk', null), self::entry($bread, 'Bread', null)], $this->shownWithDone($listId), 'check then remove');
        $this->assertNotNull(DB::table(self::ITEMS)->where('id', $eggs)->value('deleted_at'), 'check then remove: the item is removed');

        // Remove, then check: refused, nothing written or published.
        [$listId, [$milk, $eggs, $bread]] = $this->makeList(['Milk', 'Eggs', 'Bread']);
        $this->deleteJson($this->api("/lists/{$listId}/items/{$eggs}"))->assertStatus(204);
        Carbon::setTestNow(Carbon::now()->addSeconds(1));
        $before = $this->snapshot();
        $chain->reset();

        $response = $this->postJson($this->api("/lists/{$listId}/items/{$eggs}/check"));

        $response->assertStatus(404);
        $this->assertSame(['message' => 'No item with this id in this list.'], $response->json(), 'remove then check: the item refusal');
        $this->assertSame($before, $this->snapshot(), 'remove then check: every row unchanged');
        $this->assertSame([], $chain->published, 'remove then check: nothing published');
        $this->assertSame([self::entry($milk, 'Milk', null), self::entry($bread, 'Bread', null)], $this->shownWithDone($listId), 'remove then check');
    }

    #[Test]
    public function a_check_and_uncheck_all_leave_the_item_checked_only_when_the_check_comes_second(): void
    {
        // Check, then Uncheck all: unchecked.
        [$listId, [$milk, $eggs, $bread]] = $this->makeList(['Milk', 'Eggs', 'Bread']);
        $this->checkItem($listId, $milk);
        $this->checkItem($listId, $eggs);
        $this->uncheckAll($listId);
        $this->assertSame([
            self::entry($milk, 'Milk', null),
            self::entry($eggs, 'Eggs', null),
            self::entry($bread, 'Bread', null),
        ], $this->shownWithDone($listId), 'check then Uncheck all');

        // Uncheck all, then check: checked.
        [$listId, [$milk, $eggs, $bread]] = $this->makeList(['Milk', 'Eggs', 'Bread']);
        $this->checkItem($listId, $milk);
        $this->uncheckAll($listId);
        $time = $this->checkItem($listId, $eggs);
        $this->assertSame([
            self::entry($milk, 'Milk', null),
            self::entry($eggs, 'Eggs', $time),
            self::entry($bread, 'Bread', null),
        ], $this->shownWithDone($listId), 'Uncheck all then check');
    }

    #[Test]
    public function an_add_after_uncheck_all_is_unchecked_and_the_rest_stay_unchecked(): void
    {
        [$listId, [$milk, $eggs]] = $this->makeList(['Milk', 'Eggs']);
        $this->checkItem($listId, $milk);
        $this->checkItem($listId, $eggs);
        $this->uncheckAll($listId);

        Carbon::setTestNow(Carbon::now()->addSeconds(1));
        $butter = $this->add($listId, 'Butter');

        $this->assertSame([
            self::entry($milk, 'Milk', null),
            self::entry($eggs, 'Eggs', null),
            self::entry($butter, 'Butter', null),
        ], $this->shownWithDone($listId), 'Uncheck all then add');
        $this->assertSame(
            [null, null, null],
            DB::table(self::ITEMS)->where('item_list_id', $listId)->orderBy('id')->pluck('done_at')->all(),
            'no row has a completion time'
        );
    }
}
