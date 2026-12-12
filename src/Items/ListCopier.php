<?php

namespace ClarionApp\ListsBackend\Items;

use ClarionApp\ListsBackend\Models\Item;
use ClarionApp\ListsBackend\Models\ItemList;
use Illuminate\Support\Str;

/**
 * Cloning a list: a fresh list with the same name and a new copy of each
 * live item, in the same order.
 *
 * Each copy takes its source item's effective position, so items without a
 * stored position keep their place. Items whose effective positions are
 * equal are ordered by id, so the copies' new ids are made first, put in the
 * same byte order the list order uses, and handed out along the source
 * order: tied items then come out in the source's order too.
 */
final class ListCopier
{
    public function __construct(private readonly ListLock $lock)
    {
    }

    /**
     * Clone the live list $sourceId and answer the new list (bare, no
     * relation loaded).
     *
     * @throws ListNotFound when the source does not exist or was removed
     */
    public function clone(string $sourceId): ItemList
    {
        return $this->lock->write($sourceId, function (ItemList $source) {
            // Built bare from the name only, so nothing but list columns is
            // published.
            $copy = ItemList::create(['name' => $source->name]);

            $items = ItemOrder::sort(Item::query()->where('item_list_id', $source->getKey())->get());

            $ids = [];
            foreach ($items as $_) {
                $ids[] = (string) Str::uuid();
            }
            usort($ids, fn (string $a, string $b) => strcmp($a, $b));

            foreach ($items as $i => $item) {
                $clone = new Item([
                    'name'         => $item->name,
                    'item_list_id' => $copy->getKey(),
                    'position'     => ItemOrder::effective($item),
                ]);
                // Set before saving, so it is kept rather than replaced.
                $clone->id = $ids[$i];
                $clone->save();
            }

            return $copy;
        });
    }
}
