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

    /**
     * Mark every given item as not done, all together or not at all.
     *
     * Runs inside the caller's transaction. Every row is written first,
     * publishing nothing, so a database failure leaves nothing in the chain.
     * Then each item publishes the same done-only payload an uncheck does, in
     * the order given. If publishing item k fails, items k, k-1, ..., 1 each
     * publish an undo payload carrying their original done_at and updated_at
     * (the k-th too, since a publish that timed out may have been accepted),
     * so that every node replaying the chain ends with the original rows. The
     * first failure is reported once, each failed undo is reported, every
     * undo is attempted, and CheckMarksNotSaved is thrown so the caller's
     * transaction rolls back.
     *
     * @param list<Item> $items live items of one list, in list order, each done
     *
     * @throws CheckMarksNotSaved when a payload could not be published
     * @throws \LogicException when called outside a transaction
     */
    public function clearDone(array $items): void
    {
        $items = array_values($items);
        if ($items === []) {
            return;
        }

        if ($items[0]->getConnection()->transactionLevel() < 1) {
            throw new \LogicException('Clearing check marks must run inside a transaction.');
        }

        $updatedAt = $items[0]->getUpdatedAtColumn();

        // 1. Write every row; nothing is published yet.
        $originals = [];
        foreach ($items as $i => $item) {
            $originals[$i] = [
                'done_at' => $item->getRawOriginal('done_at'),
                $updatedAt => $item->getRawOriginal($updatedAt),
            ];
            $item->done_at = null;
            $item->saveQuietly();
        }

        // 2. Publish each item's done-only payload, in order.
        foreach ($items as $k => $item) {
            try {
                $this->publishDoneOnly($item);
            } catch (\Throwable $first) {
                report($first);

                // 3. Undo k, k-1, ..., 1; attempt every undo.
                for ($j = $k; $j >= 0; $j--) {
                    $undo = $items[$j];
                    $undo->setRawAttributes(array_merge($undo->getAttributes(), $originals[$j]));

                    try {
                        $this->publishDoneOnly($undo);
                    } catch (\Throwable $e) {
                        report($e);
                    }
                }

                throw new CheckMarksNotSaved($first);
            }
        }
    }

    /**
     * Publish the item's id, done_at and updated_at as they are on the
     * instance, without writing anything.
     */
    private function publishDoneOnly(Item $item): void
    {
        $visible = $item->getVisible();
        $hidden = $item->getHidden();

        try {
            $item->setVisible([$item->getKeyName(), 'done_at', $item->getUpdatedAtColumn()]);
            Item::chainUpdate($item);
        } finally {
            $item->setVisible($visible);
            $item->setHidden($hidden);
        }
    }
}
