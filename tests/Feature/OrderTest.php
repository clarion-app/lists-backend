<?php

namespace Tests\Feature;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Items appear in one stable order on every read: by position, equal
 * positions by id in byte order. The order comes from the rows' data only,
 * never from the order the rows happen to sit in the table.
 *
 * Every read goes through the real routes, both GET lists/{id} and GET lists.
 */
class OrderTest extends TestCase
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

    // ---------------------------------------------------------------
    // helpers
    // ---------------------------------------------------------------

    private function makeList(string $name = 'Groceries'): string
    {
        $response = $this->postJson($this->api('/lists'), ['name' => $name]);
        $response->assertStatus(201);

        return (string) $response->json('id');
    }

    private function add(string $listId, string $name): string
    {
        $response = $this->postJson($this->api("/lists/{$listId}/items"), ['name' => $name]);
        $response->assertStatus(201);

        return (string) $response->json('id');
    }

    /** One item row written straight into the table, as the table may already hold it. */
    private function insertRow(string $listId, string $id, string $name, ?int $position, string $createdAt = '2026-12-01 09:00:00'): void
    {
        DB::table(self::ITEMS)->insert([
            'id'           => $id,
            'item_list_id' => $listId,
            'name'         => $name,
            'position'     => $position,
            'created_at'   => $createdAt,
            'updated_at'   => $createdAt,
            'deleted_at'   => null,
        ]);
    }

    /** @return list<string> the ids GET lists/{id} answers, in the answer's order */
    private function shownIds(string $listId): array
    {
        $response = $this->getJson($this->api("/lists/{$listId}"));
        $response->assertOk();

        return array_column($response->json('items'), 'id');
    }

    /** @return list<string> the ids GET lists answers for this list, in the answer's order */
    private function shownIdsInIndex(string $listId): array
    {
        $response = $this->getJson($this->api('/lists'));
        $response->assertOk();
        $list = collect($response->json())->firstWhere('id', $listId);
        $this->assertNotNull($list, 'GET lists shows the list');

        return array_column($list['items'], 'id');
    }

    /**
     * Read the list ten times through GET lists/{id} and once through GET
     * lists; every read shows exactly $expected.
     *
     * @param list<string> $expected ids
     */
    private function assertShownTenTimes(string $listId, array $expected, string $context): void
    {
        for ($read = 1; $read <= 10; $read++) {
            $this->assertSame($expected, $this->shownIds($listId), "{$context}: GET lists/{id}, read {$read}");
        }
        $this->assertSame($expected, $this->shownIdsInIndex($listId), "{$context}: GET lists");
    }

    // ---------------------------------------------------------------
    // added one at a time
    // ---------------------------------------------------------------

    #[Test]
    public function items_added_one_by_one_are_shown_in_the_order_they_were_added(): void
    {
        $listId = $this->makeList();
        $ids = [];
        foreach (['Milk', 'Eggs', 'Bread'] as $name) {
            Carbon::setTestNow(Carbon::now()->addMilliseconds(250));
            $ids[] = $this->add($listId, $name);
        }

        $this->assertShownTenTimes($listId, $ids, 'clock moving forward');
    }

    #[Test]
    public function items_added_at_the_same_microsecond_are_shown_in_the_order_they_were_added(): void
    {
        $listId = $this->makeList();
        $ids = [];
        foreach (['Milk', 'Eggs', 'Bread'] as $name) {
            // The clock does not move between the adds.
            $ids[] = $this->add($listId, $name);
        }

        $this->assertShownTenTimes($listId, $ids, 'clock standing still');
    }

    #[Test]
    public function items_added_while_the_clock_moves_backwards_are_shown_in_the_order_they_were_added(): void
    {
        $listId = $this->makeList();
        $ids = [];
        foreach (['Milk', 'Eggs', 'Bread'] as $name) {
            Carbon::setTestNow(Carbon::now()->subMinutes(5));
            $ids[] = $this->add($listId, $name);
        }

        $this->assertShownTenTimes($listId, $ids, 'clock moving backwards');
    }

    // ---------------------------------------------------------------
    // a new list keeps the sequence sent
    // ---------------------------------------------------------------

    #[Test]
    public function a_new_list_keeps_the_sequence_its_items_were_sent_in(): void
    {
        $names = ['C', 'A', 'B', 'Z', 'M', 'D', 'Y'];

        $response = $this->postJson($this->api('/lists'), [
            'name'  => 'Sent order',
            'items' => array_map(fn (string $name) => ['name' => $name], $names),
        ]);

        $response->assertStatus(201);
        $listId = (string) $response->json('id');
        $this->assertSame($names, array_column($response->json('items'), 'name'), 'the create answer is in the sequence sent');

        // Each item is placed by the server, one after the other, so the
        // sequence does not depend on how the ids happen to compare.
        $positions = array_column($response->json('items'), 'position');
        foreach ($positions as $i => $position) {
            $this->assertIsInt($position, "item {$names[$i]} is answered with a position");
            if ($i > 0) {
                $this->assertGreaterThan($positions[$i - 1], $position, "{$names[$i]} is placed after {$names[$i - 1]}");
            }
        }

        $this->assertShownTenTimes($listId, array_column($response->json('items'), 'id'), 'new list');
        $shownNames = array_column($this->getJson($this->api("/lists/{$listId}"))->json('items'), 'name');
        $this->assertSame($names, $shownNames);
    }

    // ---------------------------------------------------------------
    // the order is a function of the rows' data only
    // ---------------------------------------------------------------

    #[Test]
    public function items_with_equal_positions_are_shown_in_id_byte_order(): void
    {
        $listId = $this->makeList();
        $ids = [
            'f0000000-0000-4000-8000-000000000000',
            '10000000-0000-4000-8000-000000000000',
            'a0000000-0000-4000-8000-000000000000',
            '0a000000-0000-4000-8000-000000000000',
        ];
        foreach ($ids as $i => $id) {
            $this->insertRow($listId, $id, "Item {$i}", 1797069600000000);
        }

        $sorted = $ids;
        sort($sorted, SORT_STRING);
        $this->assertSame([
            '0a000000-0000-4000-8000-000000000000',
            '10000000-0000-4000-8000-000000000000',
            'a0000000-0000-4000-8000-000000000000',
            'f0000000-0000-4000-8000-000000000000',
        ], $sorted);

        $this->assertShownTenTimes($listId, $sorted, 'equal positions');
    }

    #[Test]
    public function the_order_does_not_depend_on_the_order_rows_sit_in_the_table(): void
    {
        // The same five items, written into five lists in five different row orders.
        $items = [
            ['name' => 'First',  'position' => 1797069600001000],
            ['name' => 'Second', 'position' => 1797069600002000],
            ['name' => 'Third',  'position' => 1797069600002000],
            ['name' => 'Fourth', 'position' => 1797069600003000],
            ['name' => 'Fifth',  'position' => 1797069600009000],
        ];
        // Second and Third share a position: their ids settle it.
        $idOf = [
            'First'  => 'e1000000-0000-4000-8000-000000000000',
            'Second' => '20000000-0000-4000-8000-000000000000',
            'Third'  => 'd3000000-0000-4000-8000-000000000000',
            'Fourth' => '04000000-0000-4000-8000-000000000000',
            'Fifth'  => 'b5000000-0000-4000-8000-000000000000',
        ];
        $rowOrders = [
            [0, 1, 2, 3, 4],
            [4, 3, 2, 1, 0],
            [2, 0, 4, 1, 3],
            [3, 4, 0, 2, 1],
            [1, 2, 3, 4, 0],
        ];

        foreach ($rowOrders as $n => $rowOrder) {
            $listId = $this->makeList("Rows {$n}");
            $expected = [];
            foreach ($items as $item) {
                // Each list's rows get their own ids, with the same byte order.
                $expected[] = $this->idFor($idOf[$item['name']], $n);
            }
            foreach ($rowOrder as $index) {
                $item = $items[$index];
                $this->insertRow($listId, $this->idFor($idOf[$item['name']], $n), $item['name'], $item['position']);
            }

            $this->assertShownTenTimes($listId, $expected, 'row order '.implode('', $rowOrder));
        }
    }

    /** $base with its last character set to $n: a distinct id per list, same byte order between items. */
    private function idFor(string $base, int $n): string
    {
        return substr($base, 0, -1).dechex($n);
    }

    #[Test]
    public function an_item_added_after_rows_already_in_the_table_is_last(): void
    {
        $listId = $this->makeList();
        $this->insertRow($listId, (string) Str::uuid(), 'Later', 1797069500002000);
        $this->insertRow($listId, (string) Str::uuid(), 'Earlier', 1797069500001000);

        $added = $this->add($listId, 'Added');

        $shown = $this->shownIds($listId);
        $this->assertSame($added, end($shown), 'the added item is last');
        $names = array_column($this->getJson($this->api("/lists/{$listId}"))->json('items'), 'name');
        $this->assertSame(['Earlier', 'Later', 'Added'], $names);
    }
}
