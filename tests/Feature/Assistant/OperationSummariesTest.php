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
}
