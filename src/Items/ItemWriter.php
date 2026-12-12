<?php

namespace ClarionApp\ListsBackend\Items;

use ClarionApp\ListsBackend\Models\Item;

/**
 * The one way an existing item row is updated.
 *
 * A save publishes the instance's arrayable attributes, and a peer applying
 * the payload updates exactly the columns it carries. So each save publishes
 * only the columns it owns:
 *
 * - a change of place alone publishes id, position and updated_at, so it can
 *   never bring back a name changed elsewhere or an item removed elsewhere;
 * - a change of name alone publishes every column but position, so it can
 *   never put back a place changed elsewhere;
 * - a change of both publishes the whole row.
 *
 * Creates and removals do not come through here: they publish the whole row.
 */
final class ItemWriter
{
    /** The columns an update of an existing item may change. */
    private const OWNED = ['name', 'position'];

    /**
     * Save the item's changes, publishing only the columns changed. Nothing
     * is written when nothing changed.
     *
     * @return bool whether a row was written
     *
     * @throws \LogicException when a column other than the name or the place changed
     */
    public function save(Item $item): bool
    {
        $dirty = array_keys($item->getDirty());
        if ($dirty === []) {
            return false;
        }

        $other = array_values(array_diff($dirty, self::OWNED));
        if ($other !== []) {
            throw new \LogicException(
                'An item update may change only its name and its place; it also changed: ' . implode(', ', $other) . '.'
            );
        }

        $placeChanged = in_array('position', $dirty, true);
        $nameChanged = in_array('name', $dirty, true);

        $visible = $item->getVisible();
        $hidden = $item->getHidden();

        try {
            if ($placeChanged && ! $nameChanged) {
                $item->setVisible([$item->getKeyName(), 'position', $item->getUpdatedAtColumn()]);
            } elseif ($nameChanged && ! $placeChanged) {
                $item->makeHidden('position');
            }

            return $item->save();
        } finally {
            // Never leave the instance narrowed: a later save or answer built
            // from it must see every column again.
            $item->setVisible($visible);
            $item->setHidden($hidden);
        }
    }
}
