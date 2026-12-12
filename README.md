# Clarion App Lists Backend

This package provides an API to create and manage lists (TODO lists, grocery lists, etc). Lists and their items are shared between a person's nodes through the MultiChain bridge.

Each item is a lasting thing: it keeps its id from the moment it is added until it is removed, and it has a place in its list. No change to one item recreates or moves any other item.

## Installation

1. Require the package in your Laravel application:

    ```bash
    composer require clarion-app/lists-backend
    ```

2. Run the migrations (on every node; see "Upgrading" below if lists already exist):

    ```bash
    php artisan migrate
    ```

## Endpoints

Every route is behind `auth:api` (`401` without a signed-in user). Paths are relative to `/api/clarion-app/lists`, so the list of lists is `GET /api/clarion-app/lists/lists`. Bodies are JSON.

| Method and path | What it does | Answers |
|---|---|---|
| `GET lists` | Every list with its items, in order | `200` |
| `POST lists` | Create a list, optionally with items: `{"name": "…", "items": [{"name": "…"}]}`; the items keep the sequence sent | `201` list |
| `GET lists/{id}` | One list with its items, in order | `200` list, `404` |
| `PUT` or `PATCH lists/{id}` | Save a list whole (see below) | `200` list, `400`, `404` |
| `DELETE lists/{id}` | Remove a list; each of its items is removed one by one, so every node sees each removal | `204`, `404` |
| `POST lists/{id}/clone` | A new list with the same names in the same order, as new items | `201` list, `404` |
| `POST lists/{list_id}/items` | Add one item at the end: `{"name": "…"}` | `201` item, `400`, `404` |
| `PATCH lists/{list_id}/items/{item_id}` | Rename one item: `{"name": "…"}`; it keeps its id and place | `200` item, `400`, `404` |
| `DELETE lists/{list_id}/items/{item_id}` | Remove one item | `204`, `404` |

Each item is answered with `id`, `item_list_id`, `name`, `position` (may be `null`), `created_at`, `updated_at` and `deleted_at`. A list's `items` array is always in the list's order; read the order from the array, not from `position`.

### Saving a list whole

`PUT lists/{id}` with `{"name"?: "…", "items"?: [{"id"?: "…", "name": "…"}]}`:

- An entry sent with the id of one of this list's items keeps that item, renamed if the name differs.
- An entry sent without an id (or with an id that names no live item of this list) is matched to the first not-yet-matched item with exactly the same name, in the list's current order; otherwise it becomes a new item. Entries with an id are matched first.
- Items left unmatched are removed.
- The sequence sent becomes the list's order. Only items whose name or place really changes are written, so sending the same save twice changes nothing the second time.
- Leave `items` out to change only the name; send `"items": []` to empty the list.
- Only `id` and `name` are read from an entry; `position` and other keys are ignored.
- One item named by id twice, or any invalid entry, refuses the whole save and changes nothing.

For a single change, prefer the single-item routes.

### Order

Items are ordered by position, then by id (byte order). Items created before positions existed have no stored position; they take their place from their creation time (read as UTC), so they appear in the order they were created, with items created in the same second ordered by id. Every node computes the same order from the data it already shares, and reading a list writes nothing. A single add always goes after the list's last item; items added on two nodes while they are apart take their places by the time each was added.

### Refusals

| Status | Body |
|---|---|
| `400` | `{"errors": {"<field>": ["<message>"]}}` |
| `404` | `{"message": "No list with this id."}` or `{"message": "No item with this id in this list."}` |

| Field | Messages |
|---|---|
| `name` (list) | `A list needs a name.` · `A name can be at most 255 characters.` · `A name must be plain text.` |
| `name` (item), `items.N.name` | `An item needs a name.` · `A name can be at most 255 characters.` · `A name must be plain text.` |
| `items` | `Items must be a list of entries, each with a name.` · `The same item is listed more than once.` · `Too many items for a form submission; send the list as JSON.` |
| `body` | `The request body must be a JSON object.` |

Names are counted in characters (code points), so 255 emoji are accepted and stored whole; nothing is ever cut. A missing or removed list answers its `404` before any `400`; an unknown item answers its `404` after the body has been checked. Form-encoded bodies are still accepted, but a form-encoded create or save that reaches PHP's `max_input_vars` is refused (PHP would otherwise drop the extra fields and the save would remove those items); send large lists as JSON.

## Upgrading to item positions

This version adds a nullable `position` column to `clarion_app_lists_items` (migration `2026_12_12_000000_add_position_to_lists_items_table`; no data is changed, the column is added in place).

1. **Migrate every node first**: `php artisan migrate` on each node. Only then upgrade this package (and `@clarion-app/lists-frontend`) on any node. An upgraded node publishes item rows with a `position` key, which a node without the column cannot apply.
2. **Avoid editing lists from the first upgrade until every node is upgraded.** A node still on the old version replaces all of a list's items on every edit there, and those removals never reach the other nodes, so each such edit creates new differences between nodes.
3. No `queue:restart` is needed (the package has no jobs).
4. Run `php artisan llm-client:reindex` on each node so the assistant finds "Add one item to the end of a list." and "Rename one item of a list.".
5. Item counts that differ between nodes for the same list after the upgrade predate this version (the old whole-list save's removals were never replicated). Report them rather than fixing them by hand.

## Development

```bash
composer install --no-interaction --no-progress
composer test
```

The suite runs on SQLite `:memory:` with the tables declared by hand in `tests/TestCase.php`; it never runs the migrations. It drives the real routes, records what the bridge publishes, and checks that two nodes replaying the same published rows through the real `datastream:new-block` show the same lists.
