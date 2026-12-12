<?php

namespace ClarionApp\ListsBackend\Items;

use ClarionApp\ListsBackend\Models\Item;
use ClarionApp\ListsBackend\Models\ItemList;

/**
 * A whole-list save: the list's name and, when items are sent, all of its
 * items at once, matched to the live items by id, then by name.
 *
 * Every write goes through the model one row at a time (so each is
 * published), and a row is written only when something in it changes, so an
 * identical repeat writes and publishes nothing.
 */
final class WholeListSave
{
    public function __construct(
        private readonly ListLock $lock,
        private readonly ItemWriter $writer,
    ) {
    }

    /**
     * Save the list's name (null = unchanged) and, when $entries is not null,
     * its items in the sequence sent.
     *
     * @param list<array{id?: mixed, name: string}>|null $entries
     *
     * @throws ListNotFound
     * @throws ItemListedTwice when two entries name the same live item; nothing is written
     */
    public function save(string $listId, ?string $name, ?array $entries): void
    {
        $this->lock->write($listId, function (ItemList $list) use ($name, $entries) {
            $plan = $entries === null ? null : $this->plan($list, array_values($entries));

            if ($name !== null) {
                $list->name = $name;
                if ($list->isDirty()) {
                    $list->save();
                }
            }

            if ($plan !== null) {
                $this->apply($list, $plan);
            }
        });
    }

    /**
     * Decide, before anything is written, which live item each entry keeps
     * (or null for a new item) and which live items are left over.
     *
     * @param list<array{id?: mixed, name: string}> $entries
     * @return array{matched: list<Item|null>, names: list<string>, unmatched: list<Item>}
     *
     * @throws ItemListedTwice
     */
    private function plan(ItemList $list, array $entries): array
    {
        $live = ItemOrder::sort(Item::query()->where('item_list_id', $list->getKey())->get());

        $byId = [];
        foreach ($live as $item) {
            $byId[(string) $item->getKey()] = $item;
        }

        $matched = array_fill(0, count($entries), null);
        $taken = [];

        // Entries naming a live item of this list by id come first, so a
        // match by name can never take an item an id claimed.
        foreach ($entries as $i => $entry) {
            $id = $entry['id'] ?? null;
            if (! is_string($id) || ! isset($byId[$id])) {
                continue;
            }
            if (isset($taken[$id])) {
                throw new ItemListedTwice();
            }
            $taken[$id] = true;
            $matched[$i] = $byId[$id];
        }

        // The other entries, in the sequence sent: the first live item not
        // yet matched with exactly the same name, in the list's current order.
        foreach ($entries as $i => $entry) {
            if ($matched[$i] !== null) {
                continue;
            }
            foreach ($live as $item) {
                $id = (string) $item->getKey();
                if (! isset($taken[$id]) && $item->name === $entry['name']) {
                    $taken[$id] = true;
                    $matched[$i] = $item;
                    break;
                }
            }
        }

        $unmatched = [];
        foreach ($live as $item) {
            if (! isset($taken[(string) $item->getKey()])) {
                $unmatched[] = $item;
            }
        }

        return [
            'matched'   => $matched,
            'names'     => array_map(fn (array $entry) => $entry['name'], $entries),
            'unmatched' => $unmatched,
        ];
    }

    /** @param array{matched: list<Item|null>, names: list<string>, unmatched: list<Item>} $plan */
    private function apply(ItemList $list, array $plan): void
    {
        foreach ($plan['unmatched'] as $item) {
            $item->delete();
        }

        $positions = ItemOrder::placeSequence($plan['matched'], ItemOrder::nowMicros());

        foreach ($plan['matched'] as $i => $item) {
            if ($item === null) {
                // Built from explicit attributes only, so nothing else an
                // entry carries (a position, say) reaches the row.
                Item::create([
                    'name'         => $plan['names'][$i],
                    'item_list_id' => $list->getKey(),
                    'position'     => $positions[$i],
                ]);
                continue;
            }

            // Name and place together, so a changed item is saved once and
            // publishes only what changed.
            $item->name = $plan['names'][$i];
            $item->position = $positions[$i];
            $this->writer->save($item);
        }
    }
}
