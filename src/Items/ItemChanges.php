<?php

namespace ClarionApp\ListsBackend\Items;

use ClarionApp\ListsBackend\Models\Item;
use ClarionApp\ListsBackend\Models\ItemList;

/**
 * Single-item changes. Each one runs under the list lock and writes through
 * the model (so the change is published), never the list row: an add, a
 * rename or a removal writes exactly one item row; a move writes the moved
 * item, and only when no room is left between its new neighbours also the
 * few nearby items a re-spacing re-places (ItemOrder::respace).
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
     * Move one live item of the list to the place named, relative to the
     * items as they are saved when the move runs. Normally only the moved
     * item's position is written; when no room is left between its new
     * neighbours, a few nearby items are re-placed too (ItemOrder::respace).
     * A move that would leave the order as it is writes nothing.
     *
     * @throws ListNotFound
     * @throws ItemNotFound
     * @throws NeighbourNotFound
     */
    public function move(string $listId, string $itemId, MovePlace $place): void
    {
        $this->lock->write($listId, function (ItemList $list) use ($itemId, $place) {
            // Read only once the lock is held, so the place is decided from
            // the items as saved by any change that ran before this one.
            $items = ItemOrder::sort($this->liveItems($list));

            $ids = array_map(fn (Item $item) => (string) $item->getKey(), $items);
            $byId = array_combine($ids, $items);

            $moved = $byId[$itemId] ?? null;
            if ($moved === null) {
                throw new ItemNotFound();
            }
            $neighbourId = $place->neighbourId();
            if ($neighbourId !== null && ! isset($byId[$neighbourId])) {
                throw new NeighbourNotFound();
            }
            if ($neighbourId === $itemId) {
                return;
            }

            $at = array_search($itemId, $ids, true);
            $others = array_values(array_filter($items, fn (Item $item) => (string) $item->getKey() !== $itemId));
            if ($others === []) {
                return;
            }

            $k = $place->indexAmong(array_map(fn (Item $item) => (string) $item->getKey(), $others));
            if ($k === $at) {
                // Same neighbours as now: the order would not change.
                return;
            }

            foreach (ItemOrder::placeFor($others, $k, $moved, ItemOrder::nowMicros()) as $id => $position) {
                $item = $byId[$id];
                $item->position = $position;
                $this->writer->save($item);
            }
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
