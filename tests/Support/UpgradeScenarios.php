<?php

namespace Tests\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * The fixed sequences of writes and requests the upgrade fixtures were
 * captured from (by tests/Fixtures/upgrade/GenerateUpgradeFixtures.php, on
 * Laravel 11) and that the pins replay on the line they run on. Used by
 * Tests\TestCase subclasses only.
 *
 * The clock is frozen at UpgradeFixtures::CAPTURE_INSTANT and moved on by
 * whole seconds between steps, so every time written is the same on every
 * run. Ids are random; they are recorded as they come and compared by the
 * pins after UpgradeFixtures::normaliseIds().
 */
trait UpgradeScenarios
{
    private const LISTS_TABLE = 'clarion_app_lists_item_lists';
    private const ITEMS_TABLE = 'clarion_app_lists_items';

    /** A UUID no list or item has. */
    private const UNKNOWN_ID = '0f0e0d0c-0b0a-4908-8706-050403020100';

    protected function freezeCaptureClock(): void
    {
        Carbon::setTestNow(Carbon::parse(UpgradeFixtures::CAPTURE_INSTANT.'.000000', 'UTC'));
    }

    protected function tickClock(): void
    {
        Carbon::setTestNow(Carbon::now()->addSecond());
    }

    // ------------------------------------------------------------------
    // Replicated payloads
    // ------------------------------------------------------------------

    /**
     * Writes through the real routes on this node with the bridge enabled
     * and a recording chain, each step's publications replayed on a second
     * node (TwoNodes::B) through the real datastream:new-block, and that
     * node's rows read after each step.
     *
     * @return list<array{step: string, publications: list<array{stream: string, key: string, entry: array|null, raw: string}>, receiver: array<string, list<array<string, mixed>>>}>
     */
    protected function runReplicationScenario(): array
    {
        $this->freezeCaptureClock();
        $chain = $this->enableRecordingBridge();
        new TwoNodes($chain);
        $this->signIn();

        $steps = [];
        $seen = [];
        $step = function (string $label, callable $act) use ($chain, &$steps, &$seen): TestResponse {
            $this->tickClock();
            $chain->reset();
            $response = $act();

            $publications = [];
            foreach ($chain->published as $published) {
                $publications[] = [
                    'stream' => $published['stream'],
                    'key'    => $published['key'],
                    'entry'  => $published['entry'],
                    'raw'    => $published['raw'],
                ];
                $seen[$published['key']] ??= count($seen);
            }
            ReplicatesRows::replay($chain->published, TwoNodes::B);

            $steps[] = [
                'step'         => $label,
                'publications' => $publications,
                'receiver'     => self::receiverRows(TwoNodes::B, array_keys($seen)),
            ];

            return $response;
        };

        $created = $step('create a list with three items', fn () => $this->postJson($this->api('/lists'), [
            'name'  => 'Groceries',
            'items' => [['name' => 'Milk'], ['name' => 'Eggs'], ['name' => 'Bread']],
        ])->assertStatus(201));
        $list = (string) $created->json('id');
        $item = [];
        foreach ($created->json('items') as $entry) {
            $item[$entry['name']] = (string) $entry['id'];
        }

        $added = $step('add an item', fn () => $this->postJson($this->api("/lists/{$list}/items"), ['name' => 'Butter'])->assertStatus(201));
        $item['Butter'] = (string) $added->json('id');

        $step('rename an item', fn () => $this->patchJson($this->api("/lists/{$list}/items/{$item['Eggs']}"), ['name' => 'Free-range eggs'])->assertOk());
        $step('move an item first', fn () => $this->postJson($this->api("/lists/{$list}/items/{$item['Butter']}/move"), ['to' => 'first'])->assertOk());
        $step('move an item before another', fn () => $this->postJson($this->api("/lists/{$list}/items/{$item['Bread']}/move"), ['before' => $item['Milk']])->assertOk());
        $step('move an item after another', fn () => $this->postJson($this->api("/lists/{$list}/items/{$item['Butter']}/move"), ['after' => $item['Bread']])->assertOk());
        $step('check an item', fn () => $this->postJson($this->api("/lists/{$list}/items/{$item['Milk']}/check"))->assertOk());
        $step('check another item', fn () => $this->postJson($this->api("/lists/{$list}/items/{$item['Bread']}/check"))->assertOk());
        $step('uncheck an item', fn () => $this->postJson($this->api("/lists/{$list}/items/{$item['Milk']}/uncheck"))->assertOk());
        $step('uncheck all', fn () => $this->postJson($this->api("/lists/{$list}/uncheck-all"))->assertOk());
        $step('rename the list', fn () => $this->putJson($this->api("/lists/{$list}"), ['name' => 'Weekly groceries'])->assertOk());
        $step('clone the list', fn () => $this->postJson($this->api("/lists/{$list}/clone"))->assertStatus(201));
        $step('remove an item', fn () => $this->deleteJson($this->api("/lists/{$list}/items/{$item['Milk']}"))->assertStatus(204));
        $step('remove the list', fn () => $this->deleteJson($this->api("/lists/{$list}"))->assertStatus(204));

        return $steps;
    }

    /**
     * Every row of both tables on $connection, removed ones included, lists
     * first, each table's rows in the order their ids were first published.
     *
     * @param list<string> $order ids in first-published order
     * @return array<string, list<array<string, mixed>>>
     */
    protected static function receiverRows(string $connection, array $order): array
    {
        $rank = array_flip($order);
        $rows = [];
        foreach ([self::LISTS_TABLE, self::ITEMS_TABLE] as $table) {
            $tableRows = array_map(fn ($row) => (array) $row, DB::connection($connection)->table($table)->get()->all());
            usort($tableRows, fn (array $a, array $b) => ($rank[$a['id']] ?? PHP_INT_MAX) <=> ($rank[$b['id']] ?? PHP_INT_MAX));
            $rows[$table] = $tableRows;
        }

        return $rows;
    }

    // ------------------------------------------------------------------
    // API answers
    // ------------------------------------------------------------------

    /**
     * Every route's answers for fixed inputs, signed in, bridge disabled.
     * With $byName each named route is reached through route(); the two
     * unnamed routes (clone, item removal) by path either way.
     *
     * @return list<array{request: string, status: int, content_type: string|null, body: mixed}>
     */
    protected function runResponsesScenario(bool $byName): array
    {
        $this->freezeCaptureClock();
        $this->signIn();

        $answers = [];
        $send = function (string $label, string $method, string $path, ?string $name, array $parameters, array $options = []) use ($byName, &$answers): TestResponse {
            $this->tickClock();
            $uri = $byName && $name !== null ? route($name, $parameters) : $this->api($path);

            if (array_key_exists('raw', $options)) {
                $response = $this->call($method, $uri, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], $options['raw']);
            } elseif (array_key_exists('form', $options)) {
                $response = $this->call($method, $uri, $options['form'], [], [], ['HTTP_ACCEPT' => 'application/json']);
            } else {
                $response = $this->json($method, $uri, $options['json'] ?? []);
            }

            $content = (string) $response->getContent();
            $decoded = json_decode($content, true);
            $answers[] = [
                'request'      => "{$method} {$label}",
                'status'       => $response->getStatusCode(),
                'content_type' => $response->headers->get('Content-Type'),
                'body'         => $content === '' ? '' : (json_last_error() === JSON_ERROR_NONE ? $decoded : $content),
            ];

            return $response;
        };

        $send('lists, none yet', 'GET', '/lists', 'lists.index', []);

        $groceries = $send('lists: create with items', 'POST', '/lists', 'lists.store', [], ['json' => [
            'name' => 'Groceries', 'items' => [['name' => 'Milk'], ['name' => 'Eggs']],
        ]]);
        $g = (string) $groceries->json('id');
        $item = [];
        foreach ($groceries->json('items') as $entry) {
            $item[$entry['name']] = (string) $entry['id'];
        }
        $hardware = $send('lists: create without items', 'POST', '/lists', 'lists.store', [], ['json' => ['name' => 'Hardware']]);
        $h = (string) $hardware->json('id');

        $send('lists, two', 'GET', '/lists', 'lists.index', []);
        $send('lists/{id}', 'GET', "/lists/{$g}", 'lists.show', ['list' => $g]);

        $saved = $send('lists/{id}: save whole', 'PUT', "/lists/{$g}", 'lists.update', ['list' => $g], ['json' => [
            'name' => 'Weekly groceries', 'items' => [['id' => $item['Eggs'], 'name' => 'Eggs'], ['name' => 'Milk'], ['name' => 'Bread']],
        ]]);
        foreach ($saved->json('items') as $entry) {
            $item[$entry['name']] = (string) $entry['id'];
        }
        $send('lists/{id}: name only', 'PATCH', "/lists/{$h}", 'lists.update', ['list' => $h], ['json' => ['name' => 'Tools']]);

        $butter = $send('lists/{id}/items: add', 'POST', "/lists/{$g}/items", 'lists.items.store', ['list_id' => $g], ['json' => ['name' => 'Butter']]);
        $item['Butter'] = (string) $butter->json('id');
        $send('lists/{id}/items/{id}: rename', 'PATCH', "/lists/{$g}/items/{$item['Butter']}", 'lists.items.update', ['list_id' => $g, 'item_id' => $item['Butter']], ['json' => ['name' => 'Salted butter']]);

        $move = fn (string $label, string $id, array $place) => $send($label, 'POST', "/lists/{$g}/items/{$id}/move", 'lists.items.move', ['list_id' => $g, 'item_id' => $id], ['json' => $place]);
        $move('move: first', $item['Butter'], ['to' => 'first']);
        $move('move: last', $item['Butter'], ['to' => 'last']);
        $move('move: before', $item['Bread'], ['before' => $item['Eggs']]);
        $move('move: after', $item['Eggs'], ['after' => $item['Milk']]);
        $move('move: where it is', $item['Eggs'], ['after' => $item['Milk']]);

        $mark = fn (string $label, string $what, string $id) => $send($label, 'POST', "/lists/{$g}/items/{$id}/{$what}", "lists.items.{$what}", ['list_id' => $g, 'item_id' => $id]);
        $mark('check', 'check', $item['Milk']);
        $mark('check again', 'check', $item['Milk']);
        $mark('check another', 'check', $item['Bread']);
        $mark('uncheck', 'uncheck', $item['Milk']);
        $mark('uncheck again', 'uncheck', $item['Milk']);
        $send('uncheck all', 'POST', "/lists/{$g}/uncheck-all", 'lists.uncheckAll', ['list_id' => $g]);
        $send('uncheck all, nothing checked', 'POST', "/lists/{$g}/uncheck-all", 'lists.uncheckAll', ['list_id' => $g]);

        $send('clone', 'POST', "/lists/{$g}/clone", null, []);
        $send('remove an item', 'DELETE', "/lists/{$g}/items/{$item['Bread']}", null, []);
        $send('remove a list', 'DELETE', "/lists/{$h}", 'lists.destroy', ['list' => $h]);
        $send('lists, after the removals', 'GET', '/lists', 'lists.index', []);

        // Refusals.
        $send('create: no name', 'POST', '/lists', 'lists.store', [], ['json' => ['items' => []]]);
        $send('create: blank name', 'POST', '/lists', 'lists.store', [], ['json' => ['name' => '   ']]);
        $send('create: name too long', 'POST', '/lists', 'lists.store', [], ['json' => ['name' => str_repeat('n', 256)]]);
        $send('create: name not plain text', 'POST', '/lists', 'lists.store', [], ['json' => ['name' => ['Groceries']]]);
        $send('create: item without a name', 'POST', '/lists', 'lists.store', [], ['json' => ['name' => 'Packing', 'items' => [['name' => 'Socks'], []]]]);
        $send('create: body not an object', 'POST', '/lists', 'lists.store', [], ['raw' => '"Groceries"']);
        $send('create: items an object', 'POST', '/lists', 'lists.store', [], ['raw' => '{"name":"Packing","items":{"a":{"name":"Socks"}}}']);
        $send('create: form at max_input_vars', 'POST', '/lists', 'lists.store', [], ['form' => self::formAtMaxInputVars()]);
        $send('save: item listed twice', 'PUT', "/lists/{$g}", 'lists.update', ['list' => $g], ['json' => [
            'items' => [['id' => $item['Milk'], 'name' => 'Milk'], ['id' => $item['Milk'], 'name' => 'Milk']],
        ]]);
        $send('add: no name', 'POST', "/lists/{$g}/items", 'lists.items.store', ['list_id' => $g], ['json' => []]);
        $send('add: name only in the query string', 'POST', "/lists/{$g}/items?name=Jam", 'lists.items.store', ['list_id' => $g, 'name' => 'Jam'], ['json' => []]);
        $send('rename: name too long', 'PATCH', "/lists/{$g}/items/{$item['Milk']}", 'lists.items.update', ['list_id' => $g, 'item_id' => $item['Milk']], ['json' => ['name' => str_repeat('n', 256)]]);
        $send('rename: body not an object', 'PATCH', "/lists/{$g}/items/{$item['Milk']}", 'lists.items.update', ['list_id' => $g, 'item_id' => $item['Milk']], ['raw' => '[1]']);
        $move('move: no place', $item['Milk'], []);
        $move('move: two places', $item['Milk'], ['to' => 'first', 'before' => $item['Eggs']]);
        $move('move: unknown place', $item['Milk'], ['to' => 'middle']);
        $send('move: body not an object', 'POST', "/lists/{$g}/items/{$item['Milk']}/move", 'lists.items.move', ['list_id' => $g, 'item_id' => $item['Milk']], ['raw' => '"first"']);

        // Not found.
        $u = self::UNKNOWN_ID;
        $send('show: no such list', 'GET', "/lists/{$u}", 'lists.show', ['list' => $u]);
        $send('save: no such list', 'PUT', "/lists/{$u}", 'lists.update', ['list' => $u], ['json' => ['name' => 'X']]);
        $send('remove: no such list', 'DELETE', "/lists/{$u}", 'lists.destroy', ['list' => $u]);
        $send('remove: a removed list', 'DELETE', "/lists/{$h}", 'lists.destroy', ['list' => $h]);
        $send('clone: no such list', 'POST', "/lists/{$u}/clone", null, []);
        $send('add: no such list', 'POST', "/lists/{$u}/items", 'lists.items.store', ['list_id' => $u], ['json' => ['name' => 'Jam']]);
        $send('rename: no such item', 'PATCH', "/lists/{$g}/items/{$u}", 'lists.items.update', ['list_id' => $g, 'item_id' => $u], ['json' => ['name' => 'Jam']]);
        $send('remove: no such item', 'DELETE', "/lists/{$g}/items/{$u}", null, []);
        $send('remove: a removed item', 'DELETE', "/lists/{$g}/items/{$item['Bread']}", null, []);
        $move('move: no such neighbour', $item['Milk'], ['before' => $u]);
        $move('move: no such item', $u, ['to' => 'first']);
        $mark('check: no such item', 'check', $u);
        $mark('uncheck: no such item', 'uncheck', $u);
        $send('check: no such list', 'POST', "/lists/{$u}/items/{$item['Milk']}/check", 'lists.items.check', ['list_id' => $u, 'item_id' => $item['Milk']]);
        $send('uncheck all: no such list', 'POST', "/lists/{$u}/uncheck-all", 'lists.uncheckAll', ['list_id' => $u]);

        return $answers;
    }

    /** A form body with exactly max_input_vars leaf values: a name and items. */
    private static function formAtMaxInputVars(): array
    {
        $limit = (int) ini_get('max_input_vars');
        $items = [];
        for ($i = 1; $i < $limit; $i++) {
            $items[] = ['name' => "Item {$i}"];
        }

        return ['name' => 'Packing', 'items' => $items];
    }

    // ------------------------------------------------------------------
    // Item order with equal effective positions
    // ------------------------------------------------------------------

    /**
     * The rows of a list whose items share effective positions: three with
     * the same stored position, three without a position and the same
     * created_at, one with a stored position equal to that created_at's
     * derived position, and one apart. $ids holds one id per row: the list's
     * first, then the eight items'.
     *
     * @param list<string> $ids
     * @return array{list: array<string, mixed>, items: list<array<string, mixed>>}
     */
    protected static function tieRows(array $ids): array
    {
        $created = '2026-12-23 12:00:00';
        $derived = (int) (new \DateTimeImmutable($created, new \DateTimeZone('UTC')))->getTimestamp() * 1000000;
        $tied = $derived + 1800 * 1000000;

        $list = ['id' => $ids[0], 'name' => 'Ties', 'created_at' => $created, 'updated_at' => $created, 'deleted_at' => null];
        $shape = [
            ['Stored A', $tied, '2026-12-23 12:10:00'],
            ['Stored B', $tied, '2026-12-23 12:11:00'],
            ['Stored C', $tied, '2026-12-23 12:12:00'],
            ['Derived A', null, $created],
            ['Derived B', null, $created],
            ['Derived C', null, $created],
            ['Stored at the derived position', $derived, '2026-12-23 12:13:00'],
            ['Apart', $derived + 900 * 1000000, '2026-12-23 12:14:00'],
        ];

        $items = [];
        foreach ($shape as $i => [$name, $position, $at]) {
            $items[] = [
                'id'           => $ids[$i + 1],
                'item_list_id' => $ids[0],
                'name'         => $name,
                'position'     => $position,
                'done_at'      => null,
                'created_at'   => $at,
                'updated_at'   => $at,
                'deleted_at'   => null,
            ];
        }

        return ['list' => $list, 'items' => $items];
    }

    /**
     * Insert the tie rows as they are (bypassing the models), then read the
     * list's order and a clone's order through the real routes.
     *
     * @param array{list: array<string, mixed>, items: list<array<string, mixed>>} $rows
     * @return array{order: list<string>, order_names: list<string>, clone_order_names: list<string>}
     */
    protected function runOrderTieScenario(array $rows): array
    {
        $this->freezeCaptureClock();
        $this->signIn();

        DB::table(self::LISTS_TABLE)->insert($rows['list']);
        DB::table(self::ITEMS_TABLE)->insert($rows['items']);
        $listId = $rows['list']['id'];

        $shown = $this->getJson($this->api("/lists/{$listId}"))->assertOk()->json('items');
        $clone = $this->postJson($this->api("/lists/{$listId}/clone"))->assertStatus(201)->json('items');

        return [
            'order'             => array_map(fn (array $i) => (string) $i['id'], $shown),
            'order_names'       => array_map(fn (array $i) => (string) $i['name'], $shown),
            'clone_order_names' => array_map(fn (array $i) => (string) $i['name'], $clone),
        ];
    }

    /** @return list<string> $n fresh ids, as the fixture drew them */
    protected static function drawIds(int $n): array
    {
        $ids = [];
        for ($i = 0; $i < $n; $i++) {
            $ids[] = (string) Str::uuid();
        }

        return $ids;
    }
}
