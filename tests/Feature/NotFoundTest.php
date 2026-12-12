<?php

namespace Tests\Feature;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\RecordingMultiChain;
use Tests\TestCase;

/**
 * Not-found answers of the item routes: a fixed 404 body that names no PHP
 * class, and nothing changes.
 *
 * Precedence on a route with a list in its path: the list's 404 first, then
 * a 400 for the body, then the item's 404.
 */
class NotFoundTest extends TestCase
{
    private const ITEMS = 'clarion_app_lists_items';
    private const LISTS = 'clarion_app_lists_item_lists';

    private const NO_LIST = ['message' => 'No list with this id.'];
    private const NO_ITEM = ['message' => 'No item with this id in this list.'];

    private RecordingMultiChain $chain;

    /** The list items are acted on, holding Milk and Eggs. */
    private string $listId;
    private string $milkId;

    /** Another list, holding Nails. */
    private string $otherListId;
    private string $nailsId;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-12 10:00:00.000000', 'UTC'));
        $this->chain = $this->enableRecordingBridge();
        $this->signIn();

        $response = $this->postJson($this->api('/lists'), ['name' => 'Groceries', 'items' => [['name' => 'Milk'], ['name' => 'Eggs']]]);
        $response->assertStatus(201);
        $this->listId = (string) $response->json('id');
        $this->milkId = (string) collect($response->json('items'))->firstWhere('name', 'Milk')['id'];

        $response = $this->postJson($this->api('/lists'), ['name' => 'Hardware', 'items' => [['name' => 'Nails']]]);
        $response->assertStatus(201);
        $this->otherListId = (string) $response->json('id');
        $this->nailsId = (string) $response->json('items.0.id');

        Carbon::setTestNow(Carbon::now()->addSeconds(5));
        $this->chain->reset();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function snapshot(): array
    {
        return [
            'lists' => DB::table(self::LISTS)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            'items' => DB::table(self::ITEMS)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
        ];
    }

    private function unknownId(): string
    {
        return (string) Str::uuid();
    }

    /** A list removed through the real route. */
    private function removedListId(): string
    {
        $response = $this->postJson($this->api('/lists'), ['name' => 'Old', 'items' => [['name' => 'Gone']]]);
        $response->assertStatus(201);
        $id = (string) $response->json('id');
        $this->deleteJson($this->api("/lists/{$id}"))->assertStatus(204);
        $this->chain->reset();

        return $id;
    }

    private function assertNotFound($response, array $body, array $before, string $context): void
    {
        $response->assertStatus(404);
        $this->assertSame($body, $response->json(), "{$context}: the 404 body");
        $this->assertStringNotContainsString('ClarionApp', $response->getContent(), "{$context}: the body names a PHP class");
        $this->assertStringNotContainsString('Model', $response->getContent(), "{$context}: the body names a PHP class");
        $this->assertSame($before, $this->snapshot(), "{$context}: nothing changes");
        $this->assertSame([], $this->chain->published, "{$context}: nothing is published");
    }

    // ---------------------------------------------------------------
    // the list is not there
    // ---------------------------------------------------------------

    #[Test]
    public function an_add_to_an_unknown_list_answers_the_list_404(): void
    {
        $before = $this->snapshot();

        $response = $this->postJson($this->api("/lists/{$this->unknownId()}/items"), ['name' => 'Bread']);

        $this->assertNotFound($response, self::NO_LIST, $before, 'add, unknown list');
    }

    #[Test]
    public function an_add_to_a_removed_list_answers_the_list_404(): void
    {
        $removed = $this->removedListId();
        $before = $this->snapshot();

        $response = $this->postJson($this->api("/lists/{$removed}/items"), ['name' => 'Bread']);

        $this->assertNotFound($response, self::NO_LIST, $before, 'add, removed list');
    }

    #[Test]
    public function rename_and_remove_on_a_removed_list_answer_the_list_404(): void
    {
        $removed = $this->removedListId();
        $removedItem = (string) DB::table(self::ITEMS)->where('item_list_id', $removed)->value('id');
        $before = $this->snapshot();

        $this->assertNotFound(
            $this->patchJson($this->api("/lists/{$removed}/items/{$removedItem}"), ['name' => 'Bread']),
            self::NO_LIST,
            $before,
            'rename, removed list'
        );
        $this->assertNotFound(
            $this->deleteJson($this->api("/lists/{$removed}/items/{$removedItem}")),
            self::NO_LIST,
            $before,
            'remove, removed list'
        );
    }

    // ---------------------------------------------------------------
    // the item is not there
    // ---------------------------------------------------------------

    #[Test]
    public function rename_and_remove_of_an_unknown_item_answer_the_item_404(): void
    {
        $before = $this->snapshot();
        $unknown = $this->unknownId();

        $this->assertNotFound(
            $this->patchJson($this->api("/lists/{$this->listId}/items/{$unknown}"), ['name' => 'Bread']),
            self::NO_ITEM,
            $before,
            'rename, unknown item'
        );
        $this->assertNotFound(
            $this->deleteJson($this->api("/lists/{$this->listId}/items/{$unknown}")),
            self::NO_ITEM,
            $before,
            'remove, unknown item'
        );
    }

    #[Test]
    public function rename_and_remove_of_a_removed_item_answer_the_item_404(): void
    {
        $this->deleteJson($this->api("/lists/{$this->listId}/items/{$this->milkId}"))->assertStatus(204);
        $this->chain->reset();
        $before = $this->snapshot();

        $this->assertNotFound(
            $this->patchJson($this->api("/lists/{$this->listId}/items/{$this->milkId}"), ['name' => 'Bread']),
            self::NO_ITEM,
            $before,
            'rename, removed item'
        );
        $this->assertNotFound(
            $this->deleteJson($this->api("/lists/{$this->listId}/items/{$this->milkId}")),
            self::NO_ITEM,
            $before,
            'remove, removed item'
        );
    }

    #[Test]
    public function rename_and_remove_of_another_lists_item_answer_the_item_404_and_leave_it_untouched(): void
    {
        $before = $this->snapshot();
        $nailsBefore = (array) DB::table(self::ITEMS)->where('id', $this->nailsId)->first();

        $this->assertNotFound(
            $this->patchJson($this->api("/lists/{$this->listId}/items/{$this->nailsId}"), ['name' => 'Screws']),
            self::NO_ITEM,
            $before,
            "rename, another list's item"
        );
        $this->assertNotFound(
            $this->deleteJson($this->api("/lists/{$this->listId}/items/{$this->nailsId}")),
            self::NO_ITEM,
            $before,
            "remove, another list's item"
        );
        $this->assertSame($nailsBefore, (array) DB::table(self::ITEMS)->where('id', $this->nailsId)->first());
    }

    // ---------------------------------------------------------------
    // precedence: list 404, then 400, then item 404
    // ---------------------------------------------------------------

    #[Test]
    public function an_unknown_list_and_an_unknown_item_answer_the_list_404(): void
    {
        $before = $this->snapshot();
        $list = $this->unknownId();
        $item = $this->unknownId();

        $this->assertNotFound(
            $this->patchJson($this->api("/lists/{$list}/items/{$item}"), ['name' => 'Bread']),
            self::NO_LIST,
            $before,
            'rename, unknown list and item'
        );
        $this->assertNotFound(
            $this->deleteJson($this->api("/lists/{$list}/items/{$item}")),
            self::NO_LIST,
            $before,
            'remove, unknown list and item'
        );
    }

    #[Test]
    public function an_unknown_list_with_a_blank_name_answers_the_list_404_not_400(): void
    {
        $before = $this->snapshot();
        $list = $this->unknownId();

        $this->assertNotFound(
            $this->postJson($this->api("/lists/{$list}/items"), ['name' => '   ']),
            self::NO_LIST,
            $before,
            'add, unknown list, blank name'
        );
        $this->assertNotFound(
            $this->patchJson($this->api("/lists/{$list}/items/{$this->milkId}"), ['name' => '']),
            self::NO_LIST,
            $before,
            'rename, unknown list, blank name'
        );
    }

    // ---------------------------------------------------------------
    // the list routes: show and whole-list save
    // ---------------------------------------------------------------

    #[Test]
    public function showing_an_unknown_or_removed_list_answers_the_list_404(): void
    {
        $removed = $this->removedListId();
        $before = $this->snapshot();

        $this->assertNotFound(
            $this->getJson($this->api("/lists/{$this->unknownId()}")),
            self::NO_LIST,
            $before,
            'show, unknown list'
        );
        $this->assertNotFound(
            $this->getJson($this->api("/lists/{$removed}")),
            self::NO_LIST,
            $before,
            'show, removed list'
        );
    }

    #[Test]
    public function saving_an_unknown_or_removed_list_answers_the_list_404_and_writes_nothing(): void
    {
        $removed = $this->removedListId();
        $before = $this->snapshot();
        $body = ['name' => 'Renamed', 'items' => [['name' => 'Bread'], ['name' => 'Milk']]];

        foreach (['PUT', 'PATCH'] as $method) {
            $this->assertNotFound(
                $this->json($method, $this->api("/lists/{$this->unknownId()}"), $body),
                self::NO_LIST,
                $before,
                "{$method}, unknown list"
            );
            $this->assertNotFound(
                $this->json($method, $this->api("/lists/{$removed}"), $body),
                self::NO_LIST,
                $before,
                "{$method}, removed list"
            );
        }
    }

    #[Test]
    public function a_known_list_with_an_unknown_item_and_a_blank_name_answers_400(): void
    {
        $before = $this->snapshot();

        $response = $this->patchJson($this->api("/lists/{$this->listId}/items/{$this->unknownId()}"), ['name' => '']);

        $response->assertStatus(400);
        $this->assertSame(['errors' => ['name' => ['An item needs a name.']]], $response->json());
        $this->assertSame($before, $this->snapshot());
        $this->assertSame([], $this->chain->published);
    }
}
