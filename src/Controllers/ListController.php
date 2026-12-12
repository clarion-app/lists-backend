<?php

namespace ClarionApp\ListsBackend\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use ClarionApp\ListsBackend\Http\ListResponses;
use ClarionApp\ListsBackend\Http\Rules\PlainName;
use ClarionApp\ListsBackend\Items\CheckMarks;
use ClarionApp\ListsBackend\Items\CheckMarksNotSaved;
use ClarionApp\ListsBackend\Items\ItemChanges;
use ClarionApp\ListsBackend\Items\ItemListedTwice;
use ClarionApp\ListsBackend\Items\ItemNotFound;
use ClarionApp\ListsBackend\Items\ItemOrder;
use ClarionApp\ListsBackend\Items\ListCopier;
use ClarionApp\ListsBackend\Items\ListNotFound;
use ClarionApp\ListsBackend\Items\MovePlace;
use ClarionApp\ListsBackend\Items\NeighbourNotFound;
use ClarionApp\ListsBackend\Items\WholeListSave;
use ClarionApp\ListsBackend\Models\ItemList;
use ClarionApp\ListsBackend\Models\Item;
use App\Http\Controllers\Controller;

class ListController extends Controller
{
    private const BODY_NOT_AN_OBJECT = 'The request body must be a JSON object.';
    private const ITEMS_SHAPE = 'Items must be a list of entries, each with a name.';
    private const LISTED_TWICE = 'The same item is listed more than once.';
    private const TOO_MANY_FOR_A_FORM = 'Too many items for a form submission; send the list as JSON.';

    public function __construct(
        private readonly ItemChanges $items,
        private readonly WholeListSave $wholeListSave,
        private readonly ListCopier $listCopier,
        private readonly CheckMarks $checkMarks,
    ) {
    }

    /**
     * Display a listing of the lists.
     * @response array<ItemList>
     */
    public function index()
    {
        return ListResponses::lists();
    }

    /**
     * Store a newly created list in storage.
     * @bodyParam name string required The name of the list.
     * @bodyParam items array An array of items. Example: [{"name": "Item 1"}, {"name": "Item 2"}]
     * @response ItemList
     */
    public function store(Request $request)
    {
        $refusal = $this->refuseInvalidList($request, true);
        if ($refusal !== null) {
            return $refusal;
        }

        $list = DB::transaction(function () use ($request) {
            $list = ItemList::create(['name' => $request->input('name')]);

            // Items in the sequence sent, one step apart. Each is built from
            // explicit attributes only, so a position or any other key in an
            // entry is ignored.
            $now = ItemOrder::nowMicros();
            foreach (array_values((array) $request->input('items', [])) as $i => $entry) {
                Item::create([
                    'name'         => $entry['name'],
                    'item_list_id' => $list->getKey(),
                    'position'     => $now + $i * ItemOrder::STEP,
                ]);
            }

            return $list;
        });

        return ListResponses::list($list, 201);
    }

    /**
     * Display the specified list.
     * @urlParam id required The ID of the list.
     * @response ItemList
     */
    public function show($id)
    {
        $list = ItemList::query()->whereKey($id)->first();
        if ($list === null) {
            return ListResponses::listNotFound();
        }

        return ListResponses::list($list);
    }

    /**
     * Update the specified list in storage.
     *
     * Saves the list's name and, when `items` is sent, all of its items at once. An item sent with its id is kept and renamed if its name differs. An item sent without an id is matched to an existing item of the same name, otherwise it is added. Items left out are removed. The order sent becomes the list's order. Leave `items` out to change only the name; send an empty `items` to empty the list. To add, rename or remove a single item, use the single-item operations instead.
     *
     * @urlParam id required The ID of the list.
     * @bodyParam name string The name of the list.
     * @bodyParam items array An array of items. Example: [{"name": "Item 1"}, {"name": "Item 2"}]
     * @response ItemList
     */
    public function update(Request $request, $id)
    {
        $list = ItemList::query()->whereKey($id)->first();
        if ($list === null) {
            return ListResponses::listNotFound();
        }

        $refusal = $this->refuseInvalidList($request, false);
        if ($refusal !== null) {
            return $refusal;
        }

        $entries = null;
        if ($request->exists('items')) {
            $entries = [];
            foreach (array_values((array) $request->input('items')) as $entry) {
                $entries[] = ['id' => $entry['id'] ?? null, 'name' => $entry['name']];
            }
        }
        $name = $request->exists('name') ? $request->input('name') : null;

        try {
            $this->wholeListSave->save((string) $list->getKey(), $name, $entries);
        } catch (ListNotFound) {
            return ListResponses::listNotFound();
        } catch (ItemListedTwice) {
            return ListResponses::invalid(['items' => [self::LISTED_TWICE]]);
        }

        return ListResponses::list($list);
    }

    /**
     * Remove the specified list from storage.
     * @urlParam id required The ID of the list.
     * @response null
     */
    public function destroy($id)
    {
        try {
            $this->items->removeList((string) $id);
        } catch (ListNotFound) {
            return ListResponses::listNotFound();
        }

        return ListResponses::removed();
    }

    /**
     * Add one item to the end of a list.
     *
     * Adds a single item with the given name after the list's last item. No other item changes.
     *
     * @urlParam list_id required The ID of the list.
     * @bodyParam name string required The name of the item.
     * @response Item
     */
    public function storeItem(Request $request, $list_id)
    {
        if (ItemList::query()->whereKey($list_id)->doesntExist()) {
            return ListResponses::listNotFound();
        }
        $refusal = $this->refuseInvalidName($request);
        if ($refusal !== null) {
            return $refusal;
        }

        try {
            $item = $this->items->add((string) $list_id, $request->post('name'));
        } catch (ListNotFound) {
            return ListResponses::listNotFound();
        }

        return ListResponses::item($item, 201);
    }

    /**
     * Rename one item of a list.
     *
     * Changes the name of a single item. The item keeps its place and every other item is unchanged.
     *
     * @urlParam list_id required The ID of the list.
     * @urlParam item_id required The ID of the item.
     * @bodyParam name string required The new name of the item.
     * @response Item
     */
    public function updateItem(Request $request, $list_id, $item_id)
    {
        if (ItemList::query()->whereKey($list_id)->doesntExist()) {
            return ListResponses::listNotFound();
        }
        $refusal = $this->refuseInvalidName($request);
        if ($refusal !== null) {
            return $refusal;
        }

        try {
            $item = $this->items->rename((string) $list_id, (string) $item_id, $request->post('name'));
        } catch (ListNotFound) {
            return ListResponses::listNotFound();
        } catch (ItemNotFound) {
            return ListResponses::itemNotFound();
        }

        return ListResponses::item($item);
    }

    /**
     * Remove the specified item from the list.
     * @urlParam list_id required The ID of the list.
     * @urlParam item_id required The ID of the item.
     * @response null
     */
    public function destroyItem($list_id, $item_id)
    {
        try {
            $this->items->remove((string) $list_id, (string) $item_id);
        } catch (ListNotFound) {
            return ListResponses::listNotFound();
        } catch (ItemNotFound) {
            return ListResponses::itemNotFound();
        }

        return response()->json(null, 204);
    }

    /**
     * Move one item to another place in a list.
     *
     * Puts a single item first or last, or immediately before or after another item of the same list. Send exactly one of: "to" with "first" or "last"; "before" with the id of another item; "after" with the id of another item. Only that item's place changes; every other item keeps its name and order. Answers with the list's items in their new order.
     *
     * @urlParam list_id required The ID of the list.
     * @urlParam item_id required The ID of the item.
     * @response ItemList
     */
    public function moveItem(Request $request, $list_id, $item_id)
    {
        $list = ItemList::query()->whereKey($list_id)->first();
        if ($list === null) {
            return ListResponses::listNotFound();
        }
        if (! self::bodyIsAJsonObject($request)) {
            return ListResponses::invalid(['body' => [self::BODY_NOT_AN_OBJECT]]);
        }

        // The shapes of the three fields, written here so the generated
        // description declares them. Their own messages are never returned:
        // any failure is the one place refusal. Only the body is read: a
        // place in the query string is not a place.
        $shape = Validator::make($request->post(), [
            /** Put the item first or last in the list. Send only this field, or only "before", or only "after". */
            'to'     => ['sometimes', 'string', 'in:first,last'],
            /** The id of another item of this list; the item goes immediately before it. */
            'before' => ['sometimes', 'string'],
            /** The id of another item of this list; the item goes immediately after it. */
            'after'  => ['sometimes', 'string'],
        ]);
        $place = MovePlace::fromInput($request->post());
        if ($shape->fails() || $place === null) {
            return ListResponses::invalidPlace();
        }

        try {
            $this->items->move((string) $list_id, (string) $item_id, $place);
        } catch (ListNotFound) {
            return ListResponses::listNotFound();
        } catch (ItemNotFound) {
            return ListResponses::itemNotFound();
        } catch (NeighbourNotFound) {
            return ListResponses::neighbourNotFound();
        }

        return ListResponses::list($list);
    }

    /**
     * Check off one item of a list as done.
     *
     * Marks a single item as done and records the time it was completed. The item keeps its name and place, and no other item changes. Checking an item that is already done changes nothing and keeps its completion time. Answers with the list's items in order, each with whether it is done and when, and the list's progress.
     *
     * @urlParam list_id required The ID of the list.
     * @urlParam item_id required The ID of the item.
     * @response ItemList
     */
    public function checkItem($list_id, $item_id)
    {
        return $this->changeCheckMark((string) $list_id, (string) $item_id, true);
    }

    /**
     * Uncheck one item of a list.
     *
     * Marks a single item as not done and clears its completion time. The item keeps its name and place, and no other item changes. Unchecking an item that is not done changes nothing. Answers with the list's items in order and the list's progress.
     *
     * @urlParam list_id required The ID of the list.
     * @urlParam item_id required The ID of the item.
     * @response ItemList
     */
    public function uncheckItem($list_id, $item_id)
    {
        return $this->changeCheckMark((string) $list_id, (string) $item_id, false);
    }

    /**
     * Uncheck every item of a list at once.
     *
     * Marks every done item of the list as not done, all together or not at all, so the list can be used again. Names, order and other lists do not change. A list with nothing checked is left as it is. Answers with the list's items in order and the list's progress.
     *
     * @urlParam list_id required The ID of the list.
     * @response ItemList
     */
    public function uncheckAll($list_id)
    {
        $list = ItemList::query()->whereKey((string) $list_id)->first();
        if ($list === null) {
            return ListResponses::listNotFound();
        }

        try {
            $this->checkMarks->uncheckAll((string) $list_id);
        } catch (ListNotFound) {
            return ListResponses::listNotFound();
        } catch (CheckMarksNotSaved) {
            return ListResponses::notSaved();
        }

        return ListResponses::list($list);
    }

    /**
     * Check or uncheck one item, then answer the whole list. No body or
     * query parameter is read: the completion time is this node's own.
     */
    private function changeCheckMark(string $listId, string $itemId, bool $done): JsonResponse
    {
        $list = ItemList::query()->whereKey($listId)->first();
        if ($list === null) {
            return ListResponses::listNotFound();
        }

        try {
            if ($done) {
                $this->checkMarks->check($listId, $itemId);
            } else {
                $this->checkMarks->uncheck($listId, $itemId);
            }
        } catch (ListNotFound) {
            return ListResponses::listNotFound();
        } catch (ItemNotFound) {
            return ListResponses::itemNotFound();
        } catch (CheckMarksNotSaved) {
            return ListResponses::notSaved();
        }

        return ListResponses::list($list);
    }

    /**
     * The refusal of a single-item body, or null when it carries an
     * acceptable item name: first a JSON body that is not a JSON object, then
     * the name itself, read from the body only.
     */
    private function refuseInvalidName(Request $request): ?JsonResponse
    {
        if (! self::bodyIsAJsonObject($request)) {
            return ListResponses::invalid(['body' => [self::BODY_NOT_AN_OBJECT]]);
        }

        // Only the body is read: a name in the query string is not a name.
        $validator = Validator::make($request->post(), ['name' => [PlainName::forItem()]]);
        if ($validator->fails()) {
            return ListResponses::invalid($validator->errors()->toArray());
        }

        return null;
    }

    /**
     * The refusal of a list's body (creating it, or saving it whole), or null
     * when it is acceptable: first a JSON body that is not a JSON object, then
     * a form-encoded body PHP may have cut short, then the fields. Whether an
     * item is listed twice depends on the stored items, so the save itself
     * decides that, before it writes anything.
     */
    private function refuseInvalidList(Request $request, bool $creating): ?JsonResponse
    {
        if (! self::bodyIsAJsonObject($request)) {
            return ListResponses::invalid(['body' => [self::BODY_NOT_AN_OBJECT]]);
        }

        // PHP drops form fields beyond max_input_vars without a word, and a
        // cut whole-list save would remove the items that were cut off.
        if (! $request->isJson()) {
            $leaves = 0;
            $fields = $request->request->all();
            array_walk_recursive($fields, function () use (&$leaves) {
                $leaves++;
            });
            if ($leaves >= (int) ini_get('max_input_vars')) {
                return ListResponses::invalid(['items' => [self::TOO_MANY_FOR_A_FORM]]);
            }
        }

        $rules = ['name' => $creating ? [PlainName::forList()] : ['sometimes', PlainName::forList()]];

        $itemsShapeRefused = false;
        if ($request->exists('items')) {
            $itemsShapeRefused = ! self::itemsAreAListOfEntries($request);
            if (! $itemsShapeRefused) {
                $rules['items.*.name'] = [PlainName::forItem()];
            }
        }

        $errors = [];
        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            $errors = $validator->errors()->toArray();
        }
        if ($itemsShapeRefused) {
            $errors['items'] = [self::ITEMS_SHAPE];
        }

        return $errors === [] ? null : ListResponses::invalid($errors);
    }

    /**
     * Whether `items` is a list of entries: an array whose every element is
     * a map of fields. A JSON body is judged from its text, because once
     * decoded into PHP arrays `{}` and `[]` look alike: `items` sent as a
     * JSON object (which would otherwise read as an empty list and empty the
     * list) and an entry sent as a JSON array are refused. An entry `[]`
     * counts as an empty map, as PHP clients send it.
     */
    private static function itemsAreAListOfEntries(Request $request): bool
    {
        if ($request->isJson()) {
            $body = json_decode((string) $request->getContent(), false);
            if ($body instanceof \stdClass && property_exists($body, 'items')) {
                if (! is_array($body->items)) {
                    return false;
                }
                foreach ($body->items as $entry) {
                    if (! ($entry instanceof \stdClass) && $entry !== []) {
                        return false;
                    }
                }

                return true;
            }
        }

        $items = $request->input('items');
        if (! is_array($items) || ! array_is_list($items)) {
            return false;
        }
        foreach ($items as $entry) {
            if (! is_array($entry) || ($entry !== [] && array_is_list($entry))) {
                return false;
            }
        }

        return true;
    }

    /**
     * False when the request says its body is JSON, the body is not empty,
     * and it does not decode to a JSON object (malformed text, invalid UTF-8,
     * or a top-level scalar or non-empty array). Such a body would
     * otherwise read as "nothing sent".
     */
    private static function bodyIsAJsonObject(Request $request): bool
    {
        if (! $request->isJson()) {
            return true;
        }
        $content = (string) $request->getContent();
        if (trim($content) === '') {
            return true;
        }

        $decoded = json_decode($content, false);

        // PHP clients encode an empty map as [], so an empty array reads as
        // an empty object (no fields sent).
        return $decoded instanceof \stdClass || $decoded === [];
    }

    /**
     * Clone the specified list.
     * @urlParam id required The ID of the list.
     * @response ItemList
     */
    public function clone($id)
    {
        try {
            $copy = $this->listCopier->clone((string) $id);
        } catch (ListNotFound) {
            return ListResponses::listNotFound();
        }

        return ListResponses::list($copy, 201);
    }
}
