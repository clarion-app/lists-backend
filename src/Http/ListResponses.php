<?php

namespace ClarionApp\ListsBackend\Http;

use ClarionApp\ListsBackend\Items\DoneTime;
use ClarionApp\ListsBackend\Items\ItemOrder;
use ClarionApp\ListsBackend\Models\Item;
use ClarionApp\ListsBackend\Models\ItemList;
use Illuminate\Http\JsonResponse;

/**
 * Every answer of the package that carries a list or an item, and the fixed
 * refusals. Lists and items are read afresh and a list's items are always in
 * list order (ItemOrder::sort()).
 *
 * Every item answered carries done and done_at (ISO 8601 UTC) and every list
 * answered carries its progress, counted from the items already loaded. These
 * are added to plain arrays here, never to the model, so a published payload
 * only ever holds columns.
 */
final class ListResponses
{
    public const NO_LIST = 'No list with this id.';
    public const NO_ITEM = 'No item with this id in this list.';
    public const NO_NEIGHBOUR = 'The item to move next to is not in this list.';
    public const NOT_SAVED = 'The change could not be saved. Nothing was changed.';
    public const NO_PLACE = 'Say where the item goes: "to" with "first" or "last", or "before" or "after" with the id of another item of this list.';

    /** One list with its live items in order. */
    public static function list(ItemList $list, int $status = 200): JsonResponse
    {
        $fresh = ItemList::query()->whereKey($list->getKey())->first() ?? $list;

        return response()->json(self::listBody($fresh, Item::query()->where('item_list_id', $fresh->getKey())->get()), $status);
    }

    /** Every live list with its live items in order. */
    public static function lists(): JsonResponse
    {
        $lists = ItemList::query()->get();
        $itemsByList = Item::query()
            ->whereIn('item_list_id', $lists->modelKeys())
            ->get()
            ->groupBy('item_list_id');

        $body = [];
        foreach ($lists as $list) {
            $body[] = self::listBody($list, $itemsByList->get($list->getKey(), []));
        }

        return response()->json($body);
    }

    /** One item as it is stored now. */
    public static function item(Item $item, int $status = 200): JsonResponse
    {
        $fresh = Item::withTrashed()->whereKey($item->getKey())->first() ?? $item;

        return response()->json(self::itemBody($fresh), $status);
    }

    /** A removal's answer: no content. */
    public static function removed(): JsonResponse
    {
        return response()->json(null, 204);
    }

    /** @param array<string, list<string>> $errors field => messages */
    public static function invalid(array $errors): JsonResponse
    {
        return response()->json(['errors' => $errors], 400);
    }

    public static function listNotFound(): JsonResponse
    {
        return response()->json(['message' => self::NO_LIST], 404);
    }

    public static function itemNotFound(): JsonResponse
    {
        return response()->json(['message' => self::NO_ITEM], 404);
    }

    public static function neighbourNotFound(): JsonResponse
    {
        return response()->json(['message' => self::NO_NEIGHBOUR], 404);
    }

    /**
     * A change that could not be written or published and was undone. The
     * cause is reported to the log, never answered.
     */
    public static function notSaved(): JsonResponse
    {
        return response()->json(['message' => self::NOT_SAVED], 503);
    }

    /** A move whose body does not name exactly one place in a valid form. */
    public static function invalidPlace(): JsonResponse
    {
        return self::invalid(['place' => [self::NO_PLACE]]);
    }

    /** @param iterable<Item> $items */
    private static function listBody(ItemList $list, iterable $items): array
    {
        $body = $list->withoutRelations()->toArray();
        $body['items'] = array_map(fn (Item $item) => self::itemBody($item), ItemOrder::sort($items));

        $done = 0;
        foreach ($body['items'] as $item) {
            if ($item['done'] === true) {
                $done++;
            }
        }
        $body['progress'] = ['done' => $done, 'total' => count($body['items'])];

        return $body;
    }

    /** One item's columns, its done state, and its completion time as ISO 8601 UTC. */
    private static function itemBody(Item $item): array
    {
        // The raw stored literal: no cast and no accessor stands between it
        // and the answer. Answers are always built from fresh reads.
        $raw = $item->getRawOriginal('done_at');

        $body = $item->toArray();
        unset($body['done_at']);
        $body['done'] = $raw !== null;
        $body['done_at'] = $raw === null ? null : DoneTime::iso(is_scalar($raw) ? (string) $raw : null);

        return $body;
    }
}
