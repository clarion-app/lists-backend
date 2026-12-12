<?php

namespace Tests\Feature;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\RecordingMultiChain;
use Tests\TestCase;

/**
 * Every refusal of POST lists/{list_id}/items/{item_id}/check and .../uncheck
 * answers its exact body, the list before the item, and changes and
 * publishes nothing.
 */
class CheckRefusalTest extends TestCase
{
    private const ITEMS = 'clarion_app_lists_items';
    private const LISTS = 'clarion_app_lists_item_lists';

    private const NO_LIST = ['message' => 'No list with this id.'];
    private const NO_ITEM = ['message' => 'No item with this id in this list.'];

    private const ACTIONS = ['check', 'uncheck'];

    private RecordingMultiChain $chain;

    private string $listId;
    /** @var array<string, string> name => id, of the list checked in */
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
        [$this->otherListId, $other] = $this->makeList('Hardware', ['Nails', 'Screws']);
        $this->otherItemId = $other['Nails'];

        // Some items done on both lists (as a replicated check leaves them),
        // so an uncheck that wrongly went through would show.
        DB::table(self::ITEMS)->whereIn('id', [$this->ids['Eggs'], $this->ids['Gone'], $other['Nails']])
            ->update(['done_at' => '2026-12-12 09:00:00']);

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

    private function send(string $action, string $listId, string $itemId): TestResponse
    {
        return $this->postJson($this->api("/lists/{$listId}/items/{$itemId}/{$action}"));
    }

    private function snapshot(): array
    {
        return [
            'lists' => DB::table(self::LISTS)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            'items' => DB::table(self::ITEMS)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
        ];
    }

    /** Send $action and assert it is refused with exactly $status and $body, changing and publishing nothing. */
    private function assertRefused(string $action, string $listId, string $itemId, int $status, array $body, string $context): void
    {
        $context = "{$action}: {$context}";
        Carbon::setTestNow(Carbon::now()->addSeconds(2));
        $before = $this->snapshot();
        $this->chain->reset();

        $response = $this->send($action, $listId, $itemId);

        $this->assertSame($status, $response->getStatusCode(), "{$context}: status");
        $this->assertSame($body, $response->json(), "{$context}: the refusal body");
        $this->assertStringNotContainsString('ClarionApp', (string) $response->getContent(), "{$context}: no class name in the answer");
        $this->assertStringNotContainsString('Model', (string) $response->getContent(), "{$context}: no class name in the answer");
        $this->assertSame($before, $this->snapshot(), "{$context}: every row of both lists is byte-identical");
        $this->assertSame([], $this->chain->published, "{$context}: nothing is published");
    }

    // ---------------------------------------------------------------
    // the list
    // ---------------------------------------------------------------

    #[Test]
    public function an_unknown_list_is_refused(): void
    {
        foreach (self::ACTIONS as $action) {
            $this->assertRefused($action, (string) Str::uuid(), $this->ids['Eggs'], 404, self::NO_LIST, 'unknown list, known item');
        }
    }

    #[Test]
    public function a_removed_list_is_refused(): void
    {
        foreach (self::ACTIONS as $action) {
            $this->assertRefused($action, $this->removedListId, $this->removedListItemId, 404, self::NO_LIST, 'removed list, its own item');
        }
    }

    #[Test]
    public function an_unknown_list_is_named_before_an_unknown_item(): void
    {
        foreach (self::ACTIONS as $action) {
            $this->assertRefused($action, (string) Str::uuid(), (string) Str::uuid(), 404, self::NO_LIST, 'unknown list and unknown item');
            $this->assertRefused($action, $this->removedListId, (string) Str::uuid(), 404, self::NO_LIST, 'removed list and unknown item');
        }
    }

    // ---------------------------------------------------------------
    // the item
    // ---------------------------------------------------------------

    #[Test]
    public function an_unknown_item_is_refused(): void
    {
        foreach (self::ACTIONS as $action) {
            $this->assertRefused($action, $this->listId, (string) Str::uuid(), 404, self::NO_ITEM, 'unknown item');
            $this->assertRefused($action, $this->listId, 'not-an-id', 404, self::NO_ITEM, 'an item id that is no id');
        }
    }

    #[Test]
    public function a_removed_item_is_refused(): void
    {
        foreach (self::ACTIONS as $action) {
            $this->assertRefused($action, $this->listId, $this->removedItemId, 404, self::NO_ITEM, 'removed item');
        }
    }

    #[Test]
    public function an_item_of_another_list_is_refused(): void
    {
        foreach (self::ACTIONS as $action) {
            $this->assertRefused($action, $this->listId, $this->otherItemId, 404, self::NO_ITEM, 'item of another list');
            $this->assertRefused($action, $this->otherListId, $this->ids['Milk'], 404, self::NO_ITEM, 'item of the first list, asked of the other');
        }
    }
}
