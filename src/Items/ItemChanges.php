<?php

namespace ClarionApp\ListsBackend\Items;

use ClarionApp\ListsBackend\Models\Item;
use ClarionApp\ListsBackend\Models\ItemList;

/**
 * Single-item changes. Each one runs under the list lock and writes exactly
 * one item row through the model (so the change is published), never the
 * list row and never another item.
 */
final class ItemChanges
{
    public function __construct(
        private readonly ListLock $lock,
        private readonly ItemWriter $writer,
    ) {
    }

    /**
     * Add one item after the list's last live item.
     *
     * @throws ListNotFound
     */
    public function add(string $listId, string $name): Item
    {
        return $this->lock->write($listId, function (ItemList $list) use ($name) {
            $last = null;
            foreach ($this->liveItems($list) as $item) {
                $effective = ItemOrder::effective($item);
                $last = $last === null ? $effective : max($last, $effective);
            }

            // Built from explicit attributes only: nothing from the request
            // but the name reaches the row.
            return Item::create([
                'name'         => $name,
                'item_list_id' => $list->getKey(),
                'position'     => ItemOrder::next($last, ItemOrder::nowMicros()),
            ]);
        });
    }

    /**
     * Rename one live item of the list. Only the name is written, and nothing
     * at all when it is unchanged.
     *
     * @throws ListNotFound
     * @throws ItemNotFound
     */
    public function rename(string $listId, string $itemId, string $name): Item
    {
        return $this->lock->write($listId, function (ItemList $list) use ($itemId, $name) {
            $item = $this->liveItem($list, $itemId);
            $item->name = $name;
            $this->writer->save($item);

            return $item;
        });
    }

    /**
     * Remove one live item of the list (a soft delete through the model).
     *
     * @throws ListNotFound
     * @throws ItemNotFound
     */
    public function remove(string $listId, string $itemId): void
    {
        $this->lock->write($listId, function (ItemList $list) use ($itemId) {
            $this->liveItem($list, $itemId)->delete();
        });
    }

    /**
     * Remove a list: each live item soft-deleted through the model, in list
     * order (so each removal is published), then the list itself. Items
     * removed earlier are left as they are.
     *
     * @throws ListNotFound
     */
    public function removeList(string $listId): void
    {
        $this->lock->write($listId, function (ItemList $list) {
            foreach (ItemOrder::sort($this->liveItems($list)) as $item) {
                $item->delete();
            }
            $list->delete();
        });
    }

    /** @return iterable<Item> */
    private function liveItems(ItemList $list): iterable
    {
        return Item::query()->where('item_list_id', $list->getKey())->get();
    }

    /** @throws ItemNotFound */
    private function liveItem(ItemList $list, string $itemId): Item
    {
        $item = Item::query()
            ->where('item_list_id', $list->getKey())
            ->whereKey($itemId)
            ->first();
        if ($item === null) {
            throw new ItemNotFound();
        }

        return $item;
    }
}
