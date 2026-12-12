<?php

namespace Tests\Feature\Assistant;

use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\GeneratesApiDescription;
use Tests\TestCase;

/**
 * What the assistant is told about the package, read from the really
 * generated API description and through the real offering rule
 * (ApiManager::getOperations('@clarion-app/lists')).
 *
 * The generator drops a summary's final period, so summaries are compared
 * without it. The ids of the unnamed clone and remove-item routes were read
 * from the description generated before the single-item routes were added
 * (list.clone, list.destroyItem) and must stay as they are.
 */
class OperationSummariesTest extends TestCase
{
    use GeneratesApiDescription;

    /** Every operation id the package had before this change. */
    private const EXISTING_IDS = [
        'lists.index',
        'lists.store',
        'lists.show',
        'lists.update',
        'lists.destroy',
        'list.clone',
        'list.destroyItem',
    ];

    /** operationId => [method, path, summary, description] of the single-item operations. */
    private const NEW_OPERATIONS = [
        'lists.items.store' => [
            'POST',
            '/clarion-app/lists/lists/{list_id}/items',
            'Add one item to the end of a list.',
            'Adds a single item with the given name after the list\'s last item. No other item changes.',
        ],
        'lists.items.update' => [
            'PATCH',
            '/clarion-app/lists/lists/{list_id}/items/{item_id}',
            'Rename one item of a list.',
            'Changes the name of a single item. The item keeps its place and every other item is unchanged.',
        ],
    ];

    /** The move operation: id, method, path, summary and description. */
    private const MOVE_ID = 'lists.items.move';
    private const MOVE_PATH = '/clarion-app/lists/lists/{list_id}/items/{item_id}/move';
    private const MOVE_SUMMARY = 'Move one item to another place in a list.';
    private const MOVE_DESCRIPTION = 'Puts a single item first or last, or immediately before or after another item of the same list. Send exactly one of: "to" with "first" or "last"; "before" with the id of another item; "after" with the id of another item. Only that item\'s place changes; every other item keeps its name and order. Answers with the list\'s items in their new order.';

    /** operationId => [method, path] of every operation the package had before the move. */
    private const EXISTING_ROUTES = [
        'lists.index'        => ['GET', '/clarion-app/lists/lists'],
        'lists.store'        => ['POST', '/clarion-app/lists/lists'],
        'lists.show'         => ['GET', '/clarion-app/lists/lists/{id}'],
        'lists.update'       => ['PUT', '/clarion-app/lists/lists/{id}'],
        'lists.destroy'      => ['DELETE', '/clarion-app/lists/lists/{id}'],
        'list.clone'         => ['POST', '/clarion-app/lists/lists/{id}/clone'],
        'list.destroyItem'   => ['DELETE', '/clarion-app/lists/lists/{list_id}/items/{item_id}'],
        'lists.items.store'  => ['POST', '/clarion-app/lists/lists/{list_id}/items'],
        'lists.items.update' => ['PATCH', '/clarion-app/lists/lists/{list_id}/items/{item_id}'],
    ];

    /** @return array<string, array> operationId => operation, from the description */
    private function byId(): array
    {
        $byId = [];
        foreach ($this->listsOperations() as $operation) {
            if ($operation['operationId'] !== null) {
                $byId[$operation['operationId']] = $operation;
            }
        }

        return $byId;
    }

    private static function withoutFinalPeriod(string $summary): string
    {
        return rtrim($summary, '.');
    }

    #[Test]
    public function the_single_item_operations_are_described_with_their_summaries_and_descriptions(): void
    {
        $byId = $this->byId();

        foreach (self::NEW_OPERATIONS as $id => [$method, $path, $summary, $description]) {
            $this->assertArrayHasKey($id, $byId, "{$id} is not in the description");
            $operation = $byId[$id];
            $this->assertSame($method, $operation['method'], "{$id}: method");
            $this->assertSame($path, $operation['path'], "{$id}: path");
            $this->assertSame(self::withoutFinalPeriod($summary), self::withoutFinalPeriod((string) $operation['summary']), "{$id}: summary");
            $this->assertSame($description, trim((string) $operation['description']), "{$id}: description");
        }
    }

    #[Test]
    public function the_single_item_operations_are_offered_to_the_assistant(): void
    {
        $offered = [];
        foreach ($this->offeredForPackage() as $operation) {
            $offered[$operation['operationId']] = $operation['summary'];
        }

        foreach (self::NEW_OPERATIONS as $id => [, , $summary]) {
            $this->assertArrayHasKey($id, $offered, "{$id} is not offered to the assistant");
            $this->assertSame(self::withoutFinalPeriod($summary), self::withoutFinalPeriod((string) $offered[$id]), "{$id}: offered summary");
        }
    }

    #[Test]
    public function every_lists_operation_has_a_summary_the_assistant_is_offered(): void
    {
        $operations = $this->listsOperations();
        $this->assertNotEmpty($operations, 'premise: the description holds the package');

        foreach ($operations as $operation) {
            $label = "{$operation['method']} {$operation['path']} ({$operation['operationId']})";
            $summary = trim((string) $operation['summary']);
            $this->assertNotSame('', $summary, "{$label} has no summary");
            $this->assertStringNotContainsString('resource', $summary, "{$label}: a summary with \"resource\" is not offered");
        }

        $offeredIds = array_column($this->offeredForPackage(), 'operationId');
        foreach ($operations as $operation) {
            $this->assertContains($operation['operationId'], $offeredIds, "{$operation['operationId']} is not offered");
        }
    }

    #[Test]
    public function every_existing_operation_id_is_still_present(): void
    {
        $ids = array_keys($this->byId());

        foreach (self::EXISTING_IDS as $id) {
            $this->assertContains($id, $ids, "the existing operation {$id} is gone or renamed");
        }
    }

    #[Test]
    public function the_whole_list_save_keeps_its_summary_and_describes_the_matching_rule(): void
    {
        $byId = $this->byId();
        $this->assertArrayHasKey('lists.update', $byId);
        $operation = $byId['lists.update'];

        $this->assertSame('PUT', $operation['method']);
        $this->assertSame('/clarion-app/lists/lists/{id}', $operation['path']);
        $this->assertSame('Update the specified list in storage', self::withoutFinalPeriod((string) $operation['summary']));
        $this->assertSame(
            'Saves the list\'s name and, when `items` is sent, all of its items at once. An item sent with its id is kept and renamed if its name differs. An item sent without an id is matched to an existing item of the same name, otherwise it is added. Items left out are removed. The order sent becomes the list\'s order. Leave `items` out to change only the name; send an empty `items` to empty the list. To add, rename or remove a single item, use the single-item operations instead.',
            trim((string) $operation['description'])
        );
    }

    // ---------------------------------------------------------------
    // moving one item
    // ---------------------------------------------------------------

    #[Test]
    public function the_move_operation_is_described_with_its_summary_and_description(): void
    {
        $byId = $this->byId();
        $this->assertArrayHasKey(self::MOVE_ID, $byId, 'the move operation is not in the description');
        $operation = $byId[self::MOVE_ID];

        $this->assertSame('POST', $operation['method'], 'method');
        $this->assertSame(self::MOVE_PATH, $operation['path'], 'path');
        $this->assertSame(self::withoutFinalPeriod(self::MOVE_SUMMARY), self::withoutFinalPeriod((string) $operation['summary']), 'summary');
        $this->assertSame(self::MOVE_DESCRIPTION, trim((string) $operation['description']), 'description');
        $this->assertStringNotContainsString('resource', (string) $operation['summary'], 'the summary must not say "resource"');
        $this->assertStringNotContainsString('resource', (string) $operation['description'], 'the description must not say "resource"');
    }

    #[Test]
    public function the_move_operation_is_offered_to_the_assistant(): void
    {
        $offered = [];
        foreach ($this->offeredForPackage() as $operation) {
            $offered[$operation['operationId']] = $operation['summary'];
        }

        $this->assertArrayHasKey(self::MOVE_ID, $offered, 'the move operation is not offered to the assistant');
        $this->assertSame(self::withoutFinalPeriod(self::MOVE_SUMMARY), self::withoutFinalPeriod((string) $offered[self::MOVE_ID]), 'offered summary');
    }

    #[Test]
    public function the_move_operation_declares_its_three_body_fields_and_requires_none(): void
    {
        $description = $this->description();
        $operation = $description['paths'][self::MOVE_PATH]['post'] ?? null;
        $this->assertIsArray($operation, 'the move operation is in the description');

        $schema = $operation['requestBody']['content']['application/json']['schema'] ?? null;
        $this->assertIsArray($schema, 'the move operation declares a JSON request body');
        $schema = self::resolve($schema, $description);

        $properties = $schema['properties'] ?? null;
        $this->assertIsArray($properties, 'the request body declares its properties');

        foreach (['to', 'before', 'after'] as $field) {
            $this->assertArrayHasKey($field, $properties, "the body declares \"{$field}\"");
            $property = self::resolve($properties[$field], $description);
            $this->assertSame('string', $property['type'] ?? null, "\"{$field}\" is a string");
            $this->assertIsString($property['description'] ?? null, "\"{$field}\" has a description");
            $this->assertNotSame('', trim($property['description']), "\"{$field}\" has a non-empty description");
        }

        $this->assertSame(['first', 'last'], self::resolve($properties['to'], $description)['enum'] ?? null, '"to" is one of first or last');
        $this->assertArrayNotHasKey('enum', self::resolve($properties['before'], $description), '"before" takes any item id');
        $this->assertArrayNotHasKey('enum', self::resolve($properties['after'], $description), '"after" takes any item id');

        $required = $schema['required'] ?? [];
        foreach (['to', 'before', 'after'] as $field) {
            $this->assertNotContains($field, $required, "\"{$field}\" is not required (exactly one of the three is sent)");
        }
    }

    #[Test]
    public function every_operation_from_before_the_move_keeps_its_id_method_and_path(): void
    {
        $byId = $this->byId();

        foreach (self::EXISTING_ROUTES as $id => [$method, $path]) {
            $this->assertArrayHasKey($id, $byId, "the operation {$id} is gone or renamed");
            $this->assertSame($method, $byId[$id]['method'], "{$id}: method");
            $this->assertSame($path, $byId[$id]['path'], "{$id}: path");
        }
    }

    // ---------------------------------------------------------------
    // checking items off
    // ---------------------------------------------------------------

    /** operationId => [path, summary, description] of the three check-mark operations, all POST. */
    private const CHECK_OPERATIONS = [
        'lists.items.check' => [
            '/clarion-app/lists/lists/{list_id}/items/{item_id}/check',
            'Check off one item of a list as done.',
            'Marks a single item as done and records the time it was completed. The item keeps its name and place, and no other item changes. Checking an item that is already done changes nothing and keeps its completion time. Answers with the list\'s items in order, each with whether it is done and when, and the list\'s progress.',
        ],
        'lists.items.uncheck' => [
            '/clarion-app/lists/lists/{list_id}/items/{item_id}/uncheck',
            'Uncheck one item of a list.',
            'Marks a single item as not done and clears its completion time. The item keeps its name and place, and no other item changes. Unchecking an item that is not done changes nothing. Answers with the list\'s items in order and the list\'s progress.',
        ],
        'lists.uncheckAll' => [
            '/clarion-app/lists/lists/{list_id}/uncheck-all',
            'Uncheck every item of a list at once.',
            'Marks every done item of the list as not done, all together or not at all, so the list can be used again. Names, order and other lists do not change. A list with nothing checked is left as it is. Answers with the list\'s items in order and the list\'s progress.',
        ],
    ];

    /** operationId => [method, path] of every operation the package had before checking items off. */
    private const ROUTES_BEFORE_CHECKS = self::EXISTING_ROUTES + [
        self::MOVE_ID => ['POST', self::MOVE_PATH],
    ];

    #[Test]
    public function the_check_mark_operations_are_described_with_their_summaries_and_descriptions(): void
    {
        $byId = $this->byId();

        foreach (self::CHECK_OPERATIONS as $id => [$path, $summary, $description]) {
            $this->assertArrayHasKey($id, $byId, "{$id} is not in the description");
            $operation = $byId[$id];
            $this->assertSame('POST', $operation['method'], "{$id}: method");
            $this->assertSame($path, $operation['path'], "{$id}: path");
            $this->assertSame(self::withoutFinalPeriod($summary), self::withoutFinalPeriod((string) $operation['summary']), "{$id}: summary");
            $this->assertSame($description, trim((string) $operation['description']), "{$id}: description");
            $this->assertStringNotContainsString('resource', (string) $operation['summary'], "{$id}: the summary must not say \"resource\"");
            $this->assertStringNotContainsString('resource', (string) $operation['description'], "{$id}: the description must not say \"resource\"");
        }
    }

    #[Test]
    public function the_check_mark_operations_are_offered_to_the_assistant(): void
    {
        $offered = [];
        foreach ($this->offeredForPackage() as $operation) {
            $offered[$operation['operationId']] = $operation;
        }

        foreach (self::CHECK_OPERATIONS as $id => [$path, $summary]) {
            $this->assertArrayHasKey($id, $offered, "{$id} is not offered to the assistant");
            $this->assertSame(self::withoutFinalPeriod($summary), self::withoutFinalPeriod((string) $offered[$id]['summary']), "{$id}: offered summary");
        }
    }

    #[Test]
    public function the_check_mark_operations_declare_no_request_body_field(): void
    {
        $description = $this->description();

        foreach (self::CHECK_OPERATIONS as $id => [$path]) {
            $operation = $description['paths'][$path]['post'] ?? null;
            $this->assertIsArray($operation, "{$id} is in the description");
            $this->assertSame($id, $operation['operationId'] ?? null, "{$id}: the operation at its path");

            $schema = $operation['requestBody']['content']['application/json']['schema'] ?? null;
            if ($schema === null) {
                $this->assertArrayNotHasKey('requestBody', $operation, "{$id}: a request body without a JSON schema");
                continue;
            }
            $schema = self::resolve($schema, $description);
            $this->assertSame([], $schema['properties'] ?? [], "{$id}: the request body declares no field");
            $this->assertSame([], $schema['required'] ?? [], "{$id}: the request body requires no field");
        }
    }

    #[Test]
    public function every_operation_from_before_checking_items_off_keeps_its_id_method_and_path(): void
    {
        $byId = $this->byId();

        foreach (self::ROUTES_BEFORE_CHECKS as $id => [$method, $path]) {
            $this->assertArrayHasKey($id, $byId, "the operation {$id} is gone or renamed");
            $this->assertSame($method, $byId[$id]['method'], "{$id}: method");
            $this->assertSame($path, $byId[$id]['path'], "{$id}: path");
        }
        $this->assertSame(
            self::withoutFinalPeriod(self::MOVE_SUMMARY),
            self::withoutFinalPeriod((string) $byId[self::MOVE_ID]['summary']),
            'the move keeps its summary'
        );
    }

    /** A schema with a local "$ref" followed into the description's components. */
    private static function resolve(array $schema, array $description): array
    {
        while (isset($schema['$ref']) && is_string($schema['$ref']) && str_starts_with($schema['$ref'], '#/')) {
            $target = $description;
            foreach (explode('/', substr($schema['$ref'], 2)) as $segment) {
                $target = $target[$segment] ?? null;
            }
            if (! is_array($target)) {
                break;
            }
            $schema = $target;
        }

        return $schema;
    }
}
