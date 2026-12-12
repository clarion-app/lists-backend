<?php

namespace Tests\Feature;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\RecordingMultiChain;
use Tests\TestCase;

/**
 * Refusals of a single-item add or rename: each answers 400 with the fixed
 * plain message for the field, leaves every row byte-identical and publishes
 * nothing.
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
}
