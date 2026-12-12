<?php

namespace ClarionApp\ListsBackend\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use ClarionApp\ListsBackend\Http\ListResponses;
use ClarionApp\ListsBackend\Http\Rules\PlainName;
use ClarionApp\ListsBackend\Items\ItemChanges;
use ClarionApp\ListsBackend\Items\ItemNotFound;
use ClarionApp\ListsBackend\Items\ItemOrder;
use ClarionApp\ListsBackend\Items\ListNotFound;
use ClarionApp\ListsBackend\Models\ItemList;
use ClarionApp\ListsBackend\Models\Item;
use App\Http\Controllers\Controller;

class ListController extends Controller
{
    private const BODY_NOT_AN_OBJECT = 'The request body must be a JSON object.';

    public function __construct(private readonly ItemChanges $items)
    {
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
        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255',
            'items' => 'sometimes|array',
            'items.*.name' => 'required|string|max:255',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 400);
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

        $validator = Validator::make($request->all(), [
            'name' => 'sometimes|required|string|max:255',
            'items' => 'sometimes|array',
            'items.*.name' => 'required|string|max:255',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 400);
        }

        $list->update($request->only('name'));

        if ($request->has('items')) {
            $list->items()->delete();
            foreach ($request->items as $item) {
                $list->items()->create($item);
            }
        }

        return response()->json($list->load('items'));
    }

    /**
     * Remove the specified list from storage.
     * @urlParam id required The ID of the list.
     * @response null
     */
    public function destroy($id)
    {
        $list = ItemList::findOrFail($id);
        $list->items()->delete();
        $list->delete();

        return response()->json(null, 204);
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
            $item = $this->items->add((string) $list_id, $request->input('name'));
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
            $item = $this->items->rename((string) $list_id, (string) $item_id, $request->input('name'));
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
     * The refusal of a single-item body, or null when it carries an
     * acceptable item name: first a JSON body that is not a JSON object, then
     * the name itself.
     */
    private function refuseInvalidName(Request $request): ?JsonResponse
    {
        if (! self::bodyIsAJsonObject($request)) {
            return ListResponses::invalid(['body' => [self::BODY_NOT_AN_OBJECT]]);
        }

        $validator = Validator::make($request->all(), ['name' => [PlainName::forItem()]]);
        if ($validator->fails()) {
            return ListResponses::invalid($validator->errors()->toArray());
        }

        return null;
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
        $originalList = ItemList::with('items')->findOrFail($id);
        $clonedList = $originalList->replicate();
        $clonedList->save();

        foreach ($originalList->items as $item) {
            $clonedItem = $item->replicate();
            $clonedItem->item_list_id = $clonedList->id;
            $clonedItem->save();
        }

        return response()->json($clonedList->load('items'), 201);
    }
}
