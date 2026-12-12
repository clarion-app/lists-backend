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
}
