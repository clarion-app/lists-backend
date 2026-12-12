<?php

namespace ClarionApp\ListsBackend\Items;

use ClarionApp\ListsBackend\Models\Item;
use ClarionApp\ListsBackend\Models\ItemList;

/**
 * Checking items off and unchecking them. Each change runs under the list
 * lock, reads the item only once the lock is held, and writes through
 * ItemWriter, so it publishes the done state alone. A change that would
 * leave the item as it is writes and publishes nothing, and a check of an
 * item already done keeps its completion time.
 *
 * Any failure while writing or publishing is reported once and rethrown as
 * CheckMarksNotSaved; the transaction is rolled back.
 */
final class CheckMarks
{
    public function __construct(
        private readonly ListLock $lock,
        private readonly ItemWriter $writer,
    ) {
    }

    /**
     * Mark one live item of the list as done, at this node's current time.
     *
     * @throws ListNotFound
     * @throws ItemNotFound
     * @throws CheckMarksNotSaved
     */
    public function check(string $listId, string $itemId): void
    {
        $this->mark($listId, $itemId, true);
    }

    /**
     * Mark one live item of the list as not done.
     *
     * @throws ListNotFound
     * @throws ItemNotFound
     * @throws CheckMarksNotSaved
     */
    public function uncheck(string $listId, string $itemId): void
    {
        $this->mark($listId, $itemId, false);
    }

    /**
     * Mark every done item of the list as not done.
     *
     * @throws ListNotFound
     * @throws CheckMarksNotSaved
     */
    public function uncheckAll(string $listId): void
    {
        $this->guarded(function () use ($listId) {
            $this->lock->write($listId, function (ItemList $list) {
                $items = ItemOrder::sort(
                    Item::query()
                        ->where('item_list_id', $list->getKey())
                        ->whereNotNull('done_at')
                        ->get()
                );
                if ($items === []) {
                    return;
                }

                $this->writer->clearDone(array_values($items));
            });
        });
    }

    private function mark(string $listId, string $itemId, bool $done): void
    {
        $this->guarded(function () use ($listId, $itemId, $done) {
            $this->lock->write($listId, function (ItemList $list) use ($itemId, $done) {
                $item = Item::query()
                    ->where('item_list_id', $list->getKey())
                    ->whereKey($itemId)
                    ->first();
                if ($item === null) {
                    throw new ItemNotFound();
                }

                $isDone = $item->getRawOriginal('done_at') !== null;
                if ($isDone === $done) {
                    return;
                }

                $item->done_at = $done ? DoneTime::now() : null;
                $this->writer->save($item);
            });
        });
    }

    /**
     * Run $fn, turning any failure other than a refusal into
     * CheckMarksNotSaved. A CheckMarksNotSaved already thrown has had its
     * cause reported, so it passes through unchanged.
     *
     * @throws ListNotFound
     * @throws ItemNotFound
     * @throws CheckMarksNotSaved
     */
    private function guarded(callable $fn): void
    {
        try {
            $fn();
        } catch (ListNotFound | ItemNotFound | CheckMarksNotSaved $e) {
            throw $e;
        } catch (\Throwable $e) {
            report($e);

            throw new CheckMarksNotSaved($e);
        }
    }
}
