<?php

namespace Tests\Feature;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\RecordingMultiChain;
use Tests\TestCase;

/**
 * Every refusal of POST lists/{list_id}/items/{item_id}/move answers its
 * exact body, in the order list, body, place, moved item, neighbour, and
 * changes and publishes nothing.
 */
class MoveRefusalTest extends TestCase
{
    private const ITEMS = 'clarion_app_lists_items';
    private const LISTS = 'clarion_app_lists_item_lists';

    private const NO_LIST = ['message' => 'No list with this id.'];
    private const NO_ITEM = ['message' => 'No item with this id in this list.'];
    private const NO_NEIGHBOUR = ['message' => 'The item to move next to is not in this list.'];
    private const BODY = ['errors' => ['body' => ['The request body must be a JSON object.']]];
    private const PLACE = ['errors' => ['place' => ['Say where the item goes: "to" with "first" or "last", or "before" or "after" with the id of another item of this list.']]];

    private RecordingMultiChain $chain;

    private string $listId;
    /** @var array<string, string> name => id, of the list moved in */
    private array $ids;
    private string $otherListId;
    private string $otherItemId;
    private string $removedItemId;
    private string $removedListId;
    private string $removedListItemId;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-12 10:00:00.000000', 'UTC'));
        $this->chain = $this->enableRecordingBridge();
        $this->signIn();

        [$this->listId, $this->ids] = $this->makeList('Groceries', ['Milk', 'Eggs', 'Bread', 'Gone']);
        [$this->otherListId, $other] = $this->makeList('Hardware', ['Nails']);
        $this->otherItemId = $other['Nails'];

        $this->removedItemId = $this->ids['Gone'];
        $this->deleteJson($this->api("/lists/{$this->listId}/items/{$this->removedItemId}"))->assertStatus(204);

        [$this->removedListId, $removed] = $this->makeList('Old', ['Rope']);
        $this->removedListItemId = $removed['Rope'];
        $this->deleteJson($this->api("/lists/{$this->removedListId}"))->assertStatus(204);

        Carbon::setTestNow(Carbon::now()->addSeconds(5));
        $this->chain->reset();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ---------------------------------------------------------------
    // helpers
    // ---------------------------------------------------------------

    /** @return array{0: string, 1: array<string, string>} */
    private function makeList(string $name, array $items): array
    {
        $response = $this->postJson($this->api('/lists'), ['name' => $name, 'items' => array_map(fn ($n) => ['name' => $n], $items)]);
        $response->assertStatus(201);

        return [(string) $response->json('id'), array_column($response->json('items'), 'id', 'name')];
    }

    private function url(string $listId, string $itemId): string
    {
        return $this->api("/lists/{$listId}/items/{$itemId}/move");
    }

    private function move(string $listId, string $itemId, mixed $body): TestResponse
    {
        return $this->postJson($this->url($listId, $itemId), $body);
    }

    /** A move with a raw JSON-typed body. */
    private function moveRaw(string $listId, string $itemId, string $content): TestResponse
    {
        return $this->call(
            'POST',
            $this->url($listId, $itemId),
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            $content
        );
    }

    private function snapshot(): array
    {
        return [
            'lists' => DB::table(self::LISTS)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            'items' => DB::table(self::ITEMS)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
        ];
    }

    /** Run $send and assert it is refused with exactly $status and $body, changing and publishing nothing. */
    private function assertRefused(callable $send, int $status, array $body, string $context): void
    {
        Carbon::setTestNow(Carbon::now()->addSeconds(2));
        $before = $this->snapshot();
        $this->chain->reset();

        /** @var TestResponse $response */
        $response = $send();

        $this->assertSame($status, $response->getStatusCode(), "{$context}: status");
        $this->assertSame($body, $response->json(), "{$context}: the refusal body");
        $this->assertStringNotContainsString('ClarionApp', (string) $response->getContent(), "{$context}: no class name in the answer");
        $this->assertStringNotContainsString('Model', (string) $response->getContent(), "{$context}: no class name in the answer");
        $this->assertSame($before, $this->snapshot(), "{$context}: every row of both lists is byte-identical");
        $this->assertSame([], $this->chain->published, "{$context}: nothing is published");
    }

    private function milk(): string
    {
        return $this->ids['Milk'];
    }

    // ---------------------------------------------------------------
    // the list
    // ---------------------------------------------------------------

    #[Test]
    public function an_unknown_or_removed_list_is_not_found(): void
    {
        $unknown = (string) Str::uuid();

        $this->assertRefused(fn () => $this->move($unknown, $this->milk(), ['to' => 'first']), 404, self::NO_LIST, 'unknown list');
        $this->assertRefused(fn () => $this->move($this->removedListId, $this->removedListItemId, ['to' => 'first']), 404, self::NO_LIST, 'removed list');
        $this->assertRefused(fn () => $this->move('not-a-uuid', 'also-not', ['to' => 'last']), 404, self::NO_LIST, 'an id of another shape');
    }

    // ---------------------------------------------------------------
    // the body
    // ---------------------------------------------------------------

    /** @return array<string, array{0: string}> */
    public static function notAnObject(): array
    {
        return [
            'a non-empty array' => ['[1]'],
            'a string'          => ['"x"'],
            'a number'          => ['1'],
            'malformed JSON'    => ['{"to":'],
            'invalid UTF-8'     => ["{\"to\":\"\xC3\x28\"}"],
        ];
    }

    #[DataProvider('notAnObject')]
    #[Test]
    public function a_json_body_that_is_not_an_object_is_refused_as_a_body(string $content): void
    {
        $this->assertRefused(fn () => $this->moveRaw($this->listId, $this->ids['Bread'], $content), 400, self::BODY, 'body '.json_encode(mb_convert_encoding($content, 'UTF-8', 'UTF-8')));
    }

    // ---------------------------------------------------------------
    // the place
    // ---------------------------------------------------------------

    /** @return array<string, array{0: string}> raw JSON bodies, {milk} filled in */
    public static function badPlaces(): array
    {
        return [
            'an empty object'              => ['{}'],
            'an empty array'               => ['[]'],
            'an empty body'                => [''],
            'unrelated keys only'          => ['{"name":"Bread"}'],
            'to and after'                 => ['{"to":"first","after":"{milk}"}'],
            'before and after'             => ['{"before":"{milk}","after":"{milk}"}'],
            'to, before and after'         => ['{"to":"last","before":"{milk}","after":"{milk}"}'],
            'to top'                       => ['{"to":"top"}'],
            'to First'                     => ['{"to":"First"}'],
            'to a number'                  => ['{"to":1}'],
            'to null'                      => ['{"to":null}'],
            'to an empty string'           => ['{"to":""}'],
            'before an empty string'       => ['{"before":""}'],
            'after null'                   => ['{"after":null}'],
            'before an array'              => ['{"before":["{milk}"]}'],
            'after an object'              => ['{"after":{"id":"{milk}"}}'],
            'after a number'               => ['{"after":123}'],
            'before true'                  => ['{"before":true}'],
        ];
    }

    #[DataProvider('badPlaces')]
    #[Test]
    public function a_body_that_does_not_say_exactly_one_place_is_refused_as_a_place(string $content): void
    {
        $content = str_replace('{milk}', $this->milk(), $content);

        $this->assertRefused(fn () => $this->moveRaw($this->listId, $this->ids['Bread'], $content), 400, self::PLACE, "place {$content}");
    }

    #[Test]
    public function keys_other_than_the_place_are_ignored(): void
    {
        $before = $this->snapshot();

        $response = $this->move($this->listId, $this->ids['Bread'], ['to' => 'first', 'name' => 'Rye', 'position' => 5, 'item_list_id' => $this->otherListId]);

        $response->assertStatus(200);
        $this->assertSame([$this->ids['Bread'], $this->ids['Milk'], $this->ids['Eggs']], array_column($response->json('items'), 'id'), 'the move took place');
        $bread = (array) DB::table(self::ITEMS)->where('id', $this->ids['Bread'])->first();
        $this->assertSame('Bread', $bread['name'], 'the name is not taken from the body');
        $this->assertSame($this->listId, $bread['item_list_id'], 'the list is not taken from the body');
        $this->assertNotSame(5, (int) $bread['position'], 'the position is not taken from the body');
        $this->assertSame($before['lists'], $this->snapshot()['lists'], 'no list row changed');

        $response = $this->move($this->listId, $this->ids['Milk'], ['after' => $this->ids['Eggs'], 'colour' => 'red']);
        $response->assertStatus(200);
        $this->assertSame([$this->ids['Bread'], $this->ids['Eggs'], $this->ids['Milk']], array_column($response->json('items'), 'id'), 'the second move took place');
    }

    #[Test]
    public function the_place_is_read_from_the_body_only(): void
    {
        $bread = $this->ids['Bread'];

        // A place named only in the address is not a place in the body.
        $this->assertRefused(
            fn () => $this->postJson($this->url($this->listId, $bread) . '?to=first', []),
            400,
            self::PLACE,
            'a place in the query string with an empty body'
        );
        $this->assertRefused(
            fn () => $this->postJson($this->url($this->listId, $bread) . '?after=' . $this->milk(), []),
            400,
            self::PLACE,
            'a neighbour in the query string with an empty body'
        );

        // A key in the address is ignored like any other key outside the body.
        $response = $this->postJson($this->url($this->listId, $bread) . '?after=' . $this->milk(), ['to' => 'first']);
        $response->assertStatus(200);
        $this->assertSame(
            [$bread, $this->milk(), $this->ids['Eggs']],
            array_column($response->json('items'), 'id'),
            'the body\'s place is used, whatever the query string says'
        );
    }

    // ---------------------------------------------------------------
    // the moved item and the neighbour
    // ---------------------------------------------------------------

    #[Test]
    public function a_moved_item_that_is_unknown_removed_or_of_another_list_is_not_found(): void
    {
        foreach ([
            'unknown'           => (string) Str::uuid(),
            'removed'           => $this->removedItemId,
            'of another list'   => $this->otherItemId,
            'of a removed list' => $this->removedListItemId,
        ] as $case => $itemId) {
            $this->assertRefused(fn () => $this->move($this->listId, $itemId, ['to' => 'first']), 404, self::NO_ITEM, "moved item {$case}, to first");
            $this->assertRefused(fn () => $this->move($this->listId, $itemId, ['after' => $this->milk()]), 404, self::NO_ITEM, "moved item {$case}, after Milk");
        }
    }

    #[Test]
    public function a_neighbour_that_is_unknown_removed_or_of_another_list_is_not_found(): void
    {
        foreach ([
            'unknown'           => (string) Str::uuid(),
            'removed'           => $this->removedItemId,
            'of another list'   => $this->otherItemId,
            'of a removed list' => $this->removedListItemId,
            'of another shape'  => 'not-an-id',
        ] as $case => $neighbour) {
            foreach (['before', 'after'] as $side) {
                $this->assertRefused(fn () => $this->move($this->listId, $this->ids['Bread'], [$side => $neighbour]), 404, self::NO_NEIGHBOUR, "neighbour {$case}, {$side}");
            }
        }
    }

    // ---------------------------------------------------------------
    // which refusal comes first
    // ---------------------------------------------------------------

    #[Test]
    public function refusals_come_in_the_order_list_body_place_item_neighbour(): void
    {
        $unknownList = (string) Str::uuid();
        $unknownItem = (string) Str::uuid();
        $unknownNeighbour = (string) Str::uuid();

        $this->assertRefused(fn () => $this->move($unknownList, $unknownItem, ['to' => 'top']), 404, self::NO_LIST, 'unknown list and a bad place');
        $this->assertRefused(fn () => $this->moveRaw($unknownList, $unknownItem, '[1]'), 404, self::NO_LIST, 'unknown list and a bad body');
        $this->assertRefused(fn () => $this->moveRaw($this->removedListId, $this->removedListItemId, '{"to":'), 404, self::NO_LIST, 'removed list and a bad body');
        $this->assertRefused(fn () => $this->moveRaw($this->listId, $this->ids['Bread'], '["to"]'), 400, self::BODY, 'a bad body that names no place');
        $this->assertRefused(fn () => $this->moveRaw($this->listId, $unknownItem, '"first"'), 400, self::BODY, 'a bad body and an unknown item');
        $this->assertRefused(fn () => $this->move($this->listId, $unknownItem, ['to' => 'top']), 400, self::PLACE, 'a bad place and an unknown item');
        $this->assertRefused(fn () => $this->move($this->listId, $this->removedItemId, ['before' => '']), 400, self::PLACE, 'a bad place and a removed item');
        $this->assertRefused(fn () => $this->move($this->listId, $unknownItem, ['after' => $unknownNeighbour]), 404, self::NO_ITEM, 'an unknown item and an unknown neighbour');
        $this->assertRefused(fn () => $this->move($this->listId, $this->otherItemId, ['before' => $this->otherItemId]), 404, self::NO_ITEM, 'an item of another list next to itself');
        $this->assertRefused(fn () => $this->move($this->listId, $this->removedItemId, ['before' => $this->removedItemId]), 404, self::NO_ITEM, 'a removed item next to itself');
    }
}
