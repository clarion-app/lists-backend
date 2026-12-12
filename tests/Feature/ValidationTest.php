<?php

namespace Tests\Feature;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\RecordingMultiChain;
use Tests\TestCase;

/**
 * Refusals of a single-item add or rename, of a list's creation and of a
 * whole-list save: each answers 400 with the fixed plain message for the
 * field, leaves every row byte-identical and publishes nothing.
 *
 * Names are counted in characters (code points), so 255 four-byte characters
 * are accepted and stored whole, and 256 are refused. Invalid UTF-8 can only
 * arrive form-encoded (a JSON body with invalid UTF-8 does not decode, and is
 * refused as a body that is not a JSON object).
 */
class ValidationTest extends TestCase
{
    private const ITEMS = 'clarion_app_lists_items';
    private const LISTS = 'clarion_app_lists_item_lists';

    private const NEEDS_A_NAME = 'An item needs a name.';
    private const TOO_LONG = 'A name can be at most 255 characters.';
    private const NOT_PLAIN_TEXT = 'A name must be plain text.';
    private const NOT_AN_OBJECT = 'The request body must be a JSON object.';
    private const LIST_NEEDS_A_NAME = 'A list needs a name.';
    private const ITEMS_SHAPE = 'Items must be a list of entries, each with a name.';
    private const LISTED_TWICE = 'The same item is listed more than once.';
    private const TOO_MANY_FOR_A_FORM = 'Too many items for a form submission; send the list as JSON.';

    /** A four-byte UTF-8 character (U+1F600). */
    private const FOUR_BYTES = "\u{1F600}";

    private RecordingMultiChain $chain;
    private string $listId;
    private string $itemId;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-12 10:00:00.000000', 'UTC'));
        $this->chain = $this->enableRecordingBridge();
        $this->signIn();

        $response = $this->postJson($this->api('/lists'), ['name' => 'Groceries', 'items' => [['name' => 'Milk']]]);
        $response->assertStatus(201);
        $this->listId = (string) $response->json('id');
        $this->itemId = (string) $response->json('items.0.id');

        // Any write from here on would change updated_at.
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

    private function addUrl(): string
    {
        return $this->api("/lists/{$this->listId}/items");
    }

    private function renameUrl(): string
    {
        return $this->api("/lists/{$this->listId}/items/{$this->itemId}");
    }

    /** @return array<string, array{0: string}> */
    public static function routes(): array
    {
        return [
            'add'    => ['add'],
            'rename' => ['rename'],
        ];
    }

    private function send(string $route, array $body)
    {
        return $route === 'add'
            ? $this->postJson($this->addUrl(), $body)
            : $this->patchJson($this->renameUrl(), $body);
    }

    /** Send $route with a raw body and content type. */
    private function sendRaw(string $route, string $content, string $contentType = 'application/json')
    {
        return $this->call(
            $route === 'add' ? 'POST' : 'PATCH',
            $route === 'add' ? $this->addUrl() : $this->renameUrl(),
            [],
            [],
            [],
            ['CONTENT_TYPE' => $contentType, 'HTTP_ACCEPT' => 'application/json'],
            $content
        );
    }

    private function assertRefused($response, string $field, string $message, array $before, string $context): void
    {
        $response->assertStatus(400);
        $this->assertSame(['errors' => [$field => [$message]]], $response->json(), "{$context}: the refusal body");
        $this->assertSame($before, $this->snapshot(), "{$context}: every row is byte-identical");
        $this->assertSame([], $this->chain->published, "{$context}: nothing is published");
    }

    // ---------------------------------------------------------------
    // a name is needed
    // ---------------------------------------------------------------

    #[DataProvider('routes')]
    #[Test]
    public function a_missing_empty_or_blank_name_is_refused(string $route): void
    {
        $before = $this->snapshot();

        foreach (['missing' => [], 'empty' => ['name' => ''], 'blank' => ['name' => '   ']] as $case => $body) {
            $this->assertRefused($this->send($route, $body), 'name', self::NEEDS_A_NAME, $before, "{$route}, {$case}");
        }
    }

    #[DataProvider('routes')]
    #[Test]
    public function a_name_sent_only_in_the_query_string_is_refused_as_a_missing_name(string $route): void
    {
        $before = $this->snapshot();
        $url = ($route === 'add' ? $this->addUrl() : $this->renameUrl()) . '?name=Bread';
        $method = $route === 'add' ? 'POST' : 'PATCH';

        $this->assertRefused($this->json($method, $url, []), 'name', self::NEEDS_A_NAME, $before, "{$route}, JSON body, name in the query string");
        $this->assertRefused(
            $this->call($method, $url, [], [], [], ['HTTP_ACCEPT' => 'application/json']),
            'name',
            self::NEEDS_A_NAME,
            $before,
            "{$route}, empty form body, name in the query string"
        );
    }

    #[DataProvider('routes')]
    #[Test]
    public function the_name_in_the_body_is_used_whatever_the_query_string_says(string $route): void
    {
        $url = ($route === 'add' ? $this->addUrl() : $this->renameUrl()) . '?name=Bread';

        $response = $this->json($route === 'add' ? 'POST' : 'PATCH', $url, ['name' => 'Eggs']);

        $response->assertStatus($route === 'add' ? 201 : 200);
        $this->assertSame('Eggs', $response->json('name'));
        $this->assertSame('Eggs', DB::table(self::ITEMS)->where('id', $response->json('id'))->value('name'));
        $this->assertSame(0, DB::table(self::ITEMS)->where('name', 'Bread')->count(), 'the query string\'s name is stored nowhere');
    }

    #[DataProvider('routes')]
    #[Test]
    public function a_form_encoded_name_in_the_body_is_accepted(string $route): void
    {
        $response = $this->call(
            $route === 'add' ? 'POST' : 'PATCH',
            $route === 'add' ? $this->addUrl() : $this->renameUrl(),
            ['name' => 'Eggs'],
            [],
            [],
            ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/x-www-form-urlencoded']
        );

        $response->assertStatus($route === 'add' ? 201 : 200);
        $this->assertSame('Eggs', DB::table(self::ITEMS)->where('id', $response->json('id'))->value('name'));
    }

    // ---------------------------------------------------------------
    // length in characters
    // ---------------------------------------------------------------

    #[DataProvider('routes')]
    #[Test]
    public function a_name_of_256_four_byte_characters_is_refused(string $route): void
    {
        $before = $this->snapshot();

        $response = $this->send($route, ['name' => str_repeat(self::FOUR_BYTES, 256)]);

        $this->assertRefused($response, 'name', self::TOO_LONG, $before, "{$route}, 256 characters");
    }

    #[Test]
    public function an_add_of_255_four_byte_characters_is_accepted_and_stored_whole(): void
    {
        $name = str_repeat(self::FOUR_BYTES, 255);

        $response = $this->postJson($this->addUrl(), ['name' => $name]);

        $response->assertStatus(201);
        $stored = DB::table(self::ITEMS)->where('id', $response->json('id'))->value('name');
        $this->assertSame($name, $stored, 'the whole name is stored, not cut');
        $this->assertSame(255, mb_strlen($stored));
    }

    #[Test]
    public function a_rename_to_255_four_byte_characters_is_accepted_and_stored_whole(): void
    {
        $name = str_repeat(self::FOUR_BYTES, 255);

        $response = $this->patchJson($this->renameUrl(), ['name' => $name]);

        $response->assertStatus(200);
        $this->assertSame($name, DB::table(self::ITEMS)->where('id', $this->itemId)->value('name'));
    }

    // ---------------------------------------------------------------
    // plain text
    // ---------------------------------------------------------------

    #[DataProvider('routes')]
    #[Test]
    public function a_name_that_is_not_a_string_is_refused(string $route): void
    {
        $before = $this->snapshot();

        foreach (['array' => ['name' => ['Milk']], 'number' => ['name' => 42]] as $case => $body) {
            $this->assertRefused($this->send($route, $body), 'name', self::NOT_PLAIN_TEXT, $before, "{$route}, {$case}");
        }
    }

    #[DataProvider('routes')]
    #[Test]
    public function a_form_encoded_name_with_invalid_utf8_is_refused(string $route): void
    {
        $before = $this->snapshot();

        $response = $this->call(
            $route === 'add' ? 'POST' : 'PATCH',
            $route === 'add' ? $this->addUrl() : $this->renameUrl(),
            ['name' => "\xC3\x28"],
            [],
            [],
            ['HTTP_ACCEPT' => 'application/json']
        );

        $this->assertRefused($response, 'name', self::NOT_PLAIN_TEXT, $before, "{$route}, invalid UTF-8 form-encoded");
    }

    // ---------------------------------------------------------------
    // a body that is not a JSON object
    // ---------------------------------------------------------------

    #[DataProvider('routes')]
    #[Test]
    public function a_malformed_json_body_is_refused_as_a_body(string $route): void
    {
        $before = $this->snapshot();

        $response = $this->sendRaw($route, '{"name":');

        $this->assertRefused($response, 'body', self::NOT_AN_OBJECT, $before, "{$route}, malformed JSON");
    }

    #[DataProvider('routes')]
    #[Test]
    public function a_json_body_with_invalid_utf8_is_refused_as_a_body(string $route): void
    {
        $before = $this->snapshot();

        $response = $this->sendRaw($route, "{\"name\":\"\xC3\x28\"}");

        $this->assertRefused($response, 'body', self::NOT_AN_OBJECT, $before, "{$route}, JSON with invalid UTF-8");
    }

    // ---------------------------------------------------------------
    // creating a list and saving a list whole
    // ---------------------------------------------------------------

    /** @return array<string, array{0: string}> */
    public static function listRoutes(): array
    {
        return [
            'create' => ['create'],
            'save'   => ['save'],
        ];
    }

    private function sendList(string $route, array $body)
    {
        return $route === 'create'
            ? $this->postJson($this->api('/lists'), $body)
            : $this->putJson($this->api("/lists/{$this->listId}"), $body);
    }

    /** Send $route form-encoded (not JSON). */
    private function sendListForm(string $route, array $parameters)
    {
        return $this->call(
            $route === 'create' ? 'POST' : 'PUT',
            $route === 'create' ? $this->api('/lists') : $this->api("/lists/{$this->listId}"),
            $parameters,
            [],
            [],
            ['HTTP_ACCEPT' => 'application/json']
        );
    }

    /** Send $route with a raw body and content type. */
    private function sendListRaw(string $route, string $content, string $contentType = 'application/json')
    {
        return $this->call(
            $route === 'create' ? 'POST' : 'PUT',
            $route === 'create' ? $this->api('/lists') : $this->api("/lists/{$this->listId}"),
            [],
            [],
            [],
            ['CONTENT_TYPE' => $contentType, 'HTTP_ACCEPT' => 'application/json'],
            $content
        );
    }

    #[Test]
    public function a_new_list_needs_a_name(): void
    {
        $before = $this->snapshot();

        foreach (['missing' => [], 'empty' => ['name' => ''], 'blank' => ['name' => '   '], 'null' => ['name' => null]] as $case => $body) {
            $this->assertRefused($this->sendList('create', $body + ['items' => [['name' => 'Milk']]]), 'name', self::LIST_NEEDS_A_NAME, $before, "create, {$case}");
        }
    }

    #[Test]
    public function a_whole_list_save_may_leave_the_name_out_but_not_send_a_blank_one(): void
    {
        $before = $this->snapshot();

        foreach (['empty' => '', 'blank' => '   '] as $case => $name) {
            $this->assertRefused($this->sendList('save', ['name' => $name]), 'name', self::LIST_NEEDS_A_NAME, $before, "save, {$case}");
        }

        $this->putJson($this->api("/lists/{$this->listId}"), ['items' => [['id' => $this->itemId, 'name' => 'Milk']]])->assertStatus(200);
        $this->assertSame('Groceries', DB::table(self::LISTS)->where('id', $this->listId)->value('name'), 'no name sent: the name is kept');
    }

    #[DataProvider('listRoutes')]
    #[Test]
    public function a_list_name_is_at_most_255_characters_of_plain_text(string $route): void
    {
        $before = $this->snapshot();

        $this->assertRefused($this->sendList($route, ['name' => str_repeat(self::FOUR_BYTES, 256)]), 'name', self::TOO_LONG, $before, "{$route}, 256 characters");
        $this->assertRefused($this->sendList($route, ['name' => ['Groceries']]), 'name', self::NOT_PLAIN_TEXT, $before, "{$route}, an array");
        $this->assertRefused($this->sendList($route, ['name' => 42]), 'name', self::NOT_PLAIN_TEXT, $before, "{$route}, a number");

        $name = str_repeat(self::FOUR_BYTES, 255);
        $response = $this->sendList($route, ['name' => $name]);
        $response->assertStatus($route === 'create' ? 201 : 200);
        $this->assertSame($name, DB::table(self::LISTS)->where('id', $response->json('id'))->value('name'), '255 characters are stored whole');
    }

    #[DataProvider('listRoutes')]
    #[Test]
    public function an_entry_name_is_checked_and_the_refusal_names_the_entry(string $route): void
    {
        $before = $this->snapshot();
        $cases = [
            'missing'  => [['id' => 'x'], self::NEEDS_A_NAME],
            'empty'    => [['name' => ''], self::NEEDS_A_NAME],
            'blank'    => [['name' => '   '], self::NEEDS_A_NAME],
            'too long' => [['name' => str_repeat(self::FOUR_BYTES, 256)], self::TOO_LONG],
            'an array' => [['name' => ['Eggs']], self::NOT_PLAIN_TEXT],
            'a number' => [['name' => 7], self::NOT_PLAIN_TEXT],
        ];

        foreach ($cases as $case => [$entry, $message]) {
            $response = $this->sendList($route, ['name' => 'Groceries', 'items' => [['name' => 'Milk'], $entry]]);
            $this->assertRefused($response, 'items.1.name', $message, $before, "{$route}, entry {$case}");
        }
    }

    #[DataProvider('listRoutes')]
    #[Test]
    public function items_that_are_not_a_list_of_entries_are_refused(string $route): void
    {
        $before = $this->snapshot();
        $cases = [
            'a string'              => 'Milk',
            'a number'              => 3,
            'an entry that is text' => [['name' => 'Milk'], 'Eggs'],
            'an entry that is a number' => [5],
        ];

        foreach ($cases as $case => $items) {
            $response = $this->sendList($route, ['name' => 'Groceries', 'items' => $items]);
            $this->assertRefused($response, 'items', self::ITEMS_SHAPE, $before, "{$route}, items {$case}");
        }
    }

    /**
     * `items` sent as a JSON object, and an entry sent as a JSON array, are
     * not "a list of entries, each with a name". They are sent as raw JSON
     * text, because a PHP array cannot tell `{}` from `[]` once decoded; an
     * `{"items": {}}` read as an empty list would empty the list.
     */
    #[DataProvider('listRoutes')]
    #[Test]
    public function items_sent_as_a_json_object_or_an_entry_sent_as_a_json_array_are_refused(string $route): void
    {
        $before = $this->snapshot();
        $cases = [
            'items an empty object'        => '{"name":"Groceries","items":{}}',
            'items an object of entries'   => '{"name":"Groceries","items":{"0":{"name":"Milk"}}}',
            'an entry that is an array'    => '{"name":"Groceries","items":[{"name":"Milk"},["Eggs"]]}',
            'an entry that is a name list' => '{"name":"Groceries","items":[["name","Eggs"]]}',
        ];

        foreach ($cases as $case => $content) {
            $this->assertRefused($this->sendListRaw($route, $content), 'items', self::ITEMS_SHAPE, $before, "{$route}, {$case}");
        }
    }

    #[DataProvider('listRoutes')]
    #[Test]
    public function a_form_encoded_entry_that_is_a_list_of_values_is_refused(string $route): void
    {
        $before = $this->snapshot();

        $response = $this->sendListForm($route, ['name' => 'Groceries', 'items' => [['Eggs']]]);

        $this->assertRefused($response, 'items', self::ITEMS_SHAPE, $before, "{$route}, form entry items[0][0]");
    }

    #[DataProvider('listRoutes')]
    #[Test]
    public function an_empty_items_array_and_an_entry_sent_as_an_empty_array_keep_their_meaning(string $route): void
    {
        // `[]` is what a PHP client sends for an empty map, so an entry `[]`
        // is an entry with no name (refused on its name), and `items: []` is
        // still an empty list.
        $before = $this->snapshot();
        $this->assertRefused($this->sendListRaw($route, '{"name":"Groceries","items":[[]]}'), 'items.0.name', self::NEEDS_A_NAME, $before, "{$route}, entry []");

        $response = $this->sendListRaw($route, '{"name":"Groceries","items":[]}');
        $response->assertStatus($route === 'create' ? 201 : 200);
        $this->assertSame([], $response->json('items'), "{$route}, items []: no items");
    }

    #[Test]
    public function one_item_identified_twice_is_refused_as_a_whole(): void
    {
        $before = $this->snapshot();

        $response = $this->putJson($this->api("/lists/{$this->listId}"), ['name' => 'Renamed', 'items' => [
            ['id' => $this->itemId, 'name' => 'Milk'],
            ['name' => 'Eggs'],
            ['id' => $this->itemId, 'name' => 'Whole milk'],
        ]]);

        $this->assertRefused($response, 'items', self::LISTED_TWICE, $before, 'identified twice');
    }

    #[Test]
    public function field_refusals_come_before_the_item_identified_twice(): void
    {
        $before = $this->snapshot();

        $response = $this->putJson($this->api("/lists/{$this->listId}"), ['items' => [
            ['id' => $this->itemId, 'name' => 'Milk'],
            ['id' => $this->itemId, 'name' => '   '],
        ]]);

        $this->assertRefused($response, 'items.1.name', self::NEEDS_A_NAME, $before, 'blank name and identified twice');
    }

    /**
     * Form-encoded parameters holding exactly $leaves leaf values: the list
     * name and ($leaves - 1) entries of one name each.
     */
    private static function formWithLeaves(int $leaves): array
    {
        $items = [];
        for ($i = 1; $i < $leaves; $i++) {
            $items[] = ['name' => "Item {$i}"];
        }

        return ['name' => 'Groceries', 'items' => $items];
    }

    private static function leafCount(array $values): int
    {
        $count = 0;
        array_walk_recursive($values, function () use (&$count) {
            $count++;
        });

        return $count;
    }

    /**
     * The guard against PHP's max_input_vars cut. The test client does not go
     * through a server API, so PHP never cuts the input here: this exercises
     * the guard's count, not a real cut (that is a check on a real node).
     */
    #[DataProvider('listRoutes')]
    #[Test]
    public function a_form_encoded_body_that_reaches_max_input_vars_is_refused(string $route): void
    {
        $limit = (int) ini_get('max_input_vars');
        $this->assertGreaterThan(2, $limit, 'premise: max_input_vars is set');
        $before = $this->snapshot();

        $atLimit = self::formWithLeaves($limit);
        $this->assertSame($limit, self::leafCount($atLimit), 'premise: exactly max_input_vars leaf values');

        $this->assertRefused($this->sendListForm($route, $atLimit), 'items', self::TOO_MANY_FOR_A_FORM, $before, "{$route}, form at max_input_vars");
    }

    #[DataProvider('listRoutes')]
    #[Test]
    public function a_form_encoded_body_one_below_max_input_vars_is_accepted(string $route): void
    {
        $limit = (int) ini_get('max_input_vars');
        $below = self::formWithLeaves($limit - 1);
        $this->assertSame($limit - 1, self::leafCount($below), 'premise: one leaf value fewer');

        $response = $this->sendListForm($route, $below);

        $response->assertStatus($route === 'create' ? 201 : 200);
        $this->assertCount($limit - 2, $response->json('items'));
    }

    #[DataProvider('listRoutes')]
    #[Test]
    public function a_json_body_of_max_input_vars_values_is_accepted(string $route): void
    {
        $limit = (int) ini_get('max_input_vars');

        $response = $this->sendList($route, self::formWithLeaves($limit));

        $response->assertStatus($route === 'create' ? 201 : 200);
        $this->assertCount($limit - 1, $response->json('items'));
    }

    #[DataProvider('listRoutes')]
    #[Test]
    public function a_malformed_json_body_is_refused_as_a_body_when_creating_or_saving(string $route): void
    {
        $before = $this->snapshot();

        $this->assertRefused($this->sendListRaw($route, '{"name":"Groceries","items":['), 'body', self::NOT_AN_OBJECT, $before, "{$route}, malformed JSON");
        $this->assertRefused($this->sendListRaw($route, "{\"name\":\"\xC3\x28\"}"), 'body', self::NOT_AN_OBJECT, $before, "{$route}, JSON with invalid UTF-8");
        $this->assertRefused($this->sendListRaw($route, '"Groceries"'), 'body', self::NOT_AN_OBJECT, $before, "{$route}, a JSON string");
    }

    #[DataProvider('listRoutes')]
    #[Test]
    public function a_form_encoded_entry_name_with_invalid_utf8_is_refused(string $route): void
    {
        $before = $this->snapshot();

        $response = $this->sendListForm($route, ['name' => 'Groceries', 'items' => [['name' => "\xC3\x28"]]]);

        $this->assertRefused($response, 'items.0.name', self::NOT_PLAIN_TEXT, $before, "{$route}, invalid UTF-8 in an entry");
    }
}
