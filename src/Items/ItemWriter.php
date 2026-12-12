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
 * - a change of the done state alone publishes id, done_at and updated_at,
 *   so a check or uncheck can never bring back a name or a place changed
 *   elsewhere, nor an item removed elsewhere;
 * - a change of place alone publishes id, position and updated_at, so it can
 *   never bring back a name changed elsewhere or an item removed elsewhere;
 * - a change of name alone publishes every column but position and done_at,
 *   so it can never put back a place or a done state changed elsewhere;
 * - a change of name and place publishes every column but done_at.
 *
 * The done state never changes together with anything else.
 *
 * Creates and removals do not come through here: they publish the whole row.
 */
final class ItemWriter
{
    /** The columns an update of an existing item may change. */
    private const OWNED = ['name', 'position', 'done_at'];

    /**
     * Save the item's changes, publishing only the columns changed. Nothing
     * is written when nothing changed.
     *
     * @return bool whether a row was written
     *
     * @throws \LogicException when a column other than the name, the place or
     *                         the done state changed, or the done state changed
     *                         together with another column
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
                'An item update may change only its name, its place and its done state; it also changed: ' . implode(', ', $other) . '.'
            );
        }

        $placeChanged = in_array('position', $dirty, true);
        $nameChanged = in_array('name', $dirty, true);
        $doneChanged = in_array('done_at', $dirty, true);

        if ($doneChanged && count($dirty) > 1) {
            throw new \LogicException(
                'An item\'s done state is changed on its own; this update also changed: '
                . implode(', ', array_values(array_diff($dirty, ['done_at']))) . '.'
            );
        }

        $visible = $item->getVisible();
        $hidden = $item->getHidden();

        try {
            if ($doneChanged) {
                $item->setVisible([$item->getKeyName(), 'done_at', $item->getUpdatedAtColumn()]);
            } elseif ($placeChanged && ! $nameChanged) {
                $item->setVisible([$item->getKeyName(), 'position', $item->getUpdatedAtColumn()]);
            } elseif ($nameChanged && ! $placeChanged) {
                $item->makeHidden(['position', 'done_at']);
            } else {
                $item->makeHidden(['done_at']);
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
