<?php

namespace ClarionApp\ListsBackend\Items;

use ClarionApp\ListsBackend\Models\ItemList;
use Illuminate\Support\Facades\DB;

/**
 * Serialises every writer of one list's items on this node: one transaction
 * that first locks the live list row, so a second writer of the same list
 * waits and then reads what the first one wrote.
 */
final class ListLock
{
    /**
     * Run $fn inside one transaction holding the lock on the live list row.
     * $fn receives the bare list (no relation loaded, so it is safe to save).
     *
     * @template T
     * @param callable(ItemList): T $fn
     * @return T
     *
     * @throws ListNotFound when the list does not exist or was removed
     */
    public function write(string $listId, callable $fn): mixed
    {
        return DB::transaction(function () use ($listId, $fn) {
            $list = ItemList::query()->whereKey($listId)->lockForUpdate()->first();
            if ($list === null) {
                throw new ListNotFound();
            }

            return $fn($list);
        });
    }
}
