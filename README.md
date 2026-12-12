# Clarion App Lists Backend

This package provides an API to create and manage lists (TODO lists, grocery lists, etc). Lists and their items are shared between a person's nodes through the MultiChain bridge.

Each item is a lasting thing: it keeps its id from the moment it is added until it is removed, and it has a place in its list. No change to one item recreates any other item or changes the order of the others.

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
| `POST lists/{list_id}/items/{item_id}/move` | Move one item to another place in its list (see below) | `200` list, `400`, `404` |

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

Adding and renaming one item read `name` from the body only (JSON, or a form body): a `name` sent only in the query string (`?name=…`) is refused exactly as a missing name is (`400`, `An item needs a name.`), and a name in the body is used whatever the query string says.

### Moving an item

`POST lists/{list_id}/items/{item_id}/move` with exactly one of:

```jsonc
{ "to": "first" }
{ "to": "last" }
{ "before": "<id of another item of this list>" }
{ "after":  "<id of another item of this list>" }
```

- The place is read from the body only; other keys, and anything in the query string, are ignored.
- The neighbour named by `before` or `after` is taken where it is saved when the move runs, not where the caller last saw it.
- The answer is the whole list (`200`), its items in their new order.
- A move that would leave the order as it is (to where the item already is, before the item already after it, after the item already before it, relative to itself, in a one-item list) answers `200` and writes and publishes nothing.
- The moved item keeps its id, name and creation time. No other item changes its name or its order relative to the others.

Where the item goes:

- **First**: one step (1000 µs) before the first item. **Last**: after the last item, by the same rule as an add (so a move to last and an add made on two nodes while apart are ordered by the time each was made).
- **Before or after an item**: midway between the new neighbours. Only the moved item's row is written.
- **No room left between the new neighbours** (after about ten moves into the same gap of a list made in one request): the moved item and at most 64 nearby items are re-placed, spread out again, never every item and never both the list's first and last item. Only their places change; the order is exactly the one asked for.
- **Exception, once**: when the items around the gap leave less than a microsecond each for at most 64 of them (for example items created in the same second before item positions existed, which all share one place, or a clone of such a list), the first move into that group re-places the whole group once, and every item when the group is the whole list (they all share one place, or each is within a microsecond of the next). A 500-item list created in one second before positions existed is re-placed whole by its first move into the middle; moves to first or last never re-place anything. After that, moves are within the limit of 64 again.

The assistant is offered the move as "Move one item to another place in a list." with the three body fields (`to`, `before`, `after`). It is a `POST`, so the assistant does not ask for a confirmation.

### Order

Items are ordered by position, then by id (byte order). Items created before positions existed have no stored position; they take their place from their creation time (read as UTC), so they appear in the order they were created, with items created in the same second ordered by id. Every node computes the same order from the data it already shares, and reading a list writes nothing. A single add always goes after the list's last item; items added on two nodes while they are apart take their places by the time each was added. A person can put an item anywhere in its list with the move route below; adds still go last, renames keep the place, and a clone copies the arranged order.

### Refusals

| Status | Body |
|---|---|
| `400` | `{"errors": {"<field>": ["<message>"]}}` |
| `404` | `{"message": "No list with this id."}`, `{"message": "No item with this id in this list."}` or, for a move, `{"message": "The item to move next to is not in this list."}` |

| Field | Messages |
|---|---|
| `name` (list) | `A list needs a name.` · `A name can be at most 255 characters.` · `A name must be plain text.` |
| `name` (item), `items.N.name` | `An item needs a name.` · `A name can be at most 255 characters.` · `A name must be plain text.` |
| `items` | `Items must be a list of entries, each with a name.` · `The same item is listed more than once.` · `Too many items for a form submission; send the list as JSON.` |
| `body` | `The request body must be a JSON object.` |
| `place` (move) | `Say where the item goes: "to" with "first" or "last", or "before" or "after" with the id of another item of this list.` |

Names are counted in characters (code points), so 255 emoji are accepted and stored whole; nothing is ever cut. A missing or removed list answers its `404` before any `400`; an unknown item answers its `404` after the body has been checked. Form-encoded bodies are still accepted, but a form-encoded create or save that reaches PHP's `max_input_vars` is refused (PHP would otherwise drop the extra fields and the save would remove those items); send large lists as JSON.

A move answers in this order: the list's `404`, then `body` (a JSON body that is not an object; `[]` reads as an empty object), then `place` (none or more than one of `to`/`before`/`after`, `to` not `first`/`last`, `before`/`after` not a non-empty string), then the moved item's `404` (unknown, removed or of another list), then the neighbour's `404` (unknown, removed or of another list). A refusal changes and publishes nothing.

## What is published to other nodes

Every write goes through the model, and the bridge publishes the row as the model shows it at that moment. A peer applying a published row updates only the columns it carries. So each item write publishes only the columns it owns:

| Write | Columns published |
|---|---|
| add, list created with items, new entry of a whole-list save, clone | the whole row |
| removal, list removal | the whole row, with `deleted_at` |
| move, re-placing by a move, whole-list save that only changes an item's place | exactly `id`, `position`, `updated_at` |
| rename, whole-list save that only changes an item's name | every column except `position` |
| whole-list save that changes an item's name and place | the whole row |
| a write that changes nothing | nothing |

What that means when two nodes change the same list while apart (each column ends with the value of the last write, in the shared order of changes, that carries it):

- A move and a rename of the same item both take effect: the new name at the moved place.
- A move never brings back an item removed on the other node, in either order.
- The same item moved on both nodes ends where the move recorded later put it; two items moved into the same gap are ordered by id; an add on one node goes after a move on the other, and a move to last and an add are ordered by the time each was made.
- A whole-list save that only changed an item's place no longer brings back that item if it was removed on the other node (it did before this version). One that renamed the item still follows "the change recorded later wins" against a removal.
- A move that re-placed nearby items counts as a change to each of their places, so if the other node moved one of those items and the re-placing is recorded later, that item ends at the re-placed place. Both nodes still show the same order.

Known limits, all in the bridge's own commands or in nodes not yet upgraded:

- `datastream:sync` restores a missing row from its latest published value only; when that is a move (`id`, `position`, `updated_at`), the restore fails on MariaDB (`name` and `item_list_id` have no default). A row whose latest value is a rename is restored without its place.
- A peer that has no row with that id cannot apply a move or a rename of it (same reason); a node that replays the stream from the start always has the row first.
- `datastream:record` compares a row with its latest published value only, so after a move it no longer notices a `name` or `deleted_at` changed behind the model's back.

## Upgrading to item positions

This version adds a nullable `position` column to `clarion_app_lists_items` (migration `2026_12_12_000000_add_position_to_lists_items_table`; no data is changed, the column is added in place).

1. **Migrate every node first**: `php artisan migrate` on each node. Only then upgrade this package (and `@clarion-app/lists-frontend`) on any node. An upgraded node publishes item rows with a `position` key, which a node without the column cannot apply.
2. **Avoid editing lists from the first upgrade until every node is upgraded.** A node still on the old version replaces all of a list's items on every edit there, and those removals never reach the other nodes, so each such edit creates new differences between nodes.
3. No `queue:restart` is needed (the package has no jobs).
4. Run `php artisan llm-client:reindex` on each node so the assistant finds "Add one item to the end of a list." and "Rename one item of a list.".
5. Item counts that differ between nodes for the same list after the upgrade predate this version (the old whole-list save's removals were never replicated). Report them rather than fixing them by hand.

## Upgrading to moving items

1. **No migration.** This version uses the `position` column added by the previous version. If any node does not have it yet, run `php artisan migrate` on **every** node before upgrading this package on any node (see "Upgrading to item positions").
2. Upgrade this package and `@clarion-app/lists-frontend` on every node, in any order, **promptly**. A node still on the previous version shows moves made elsewhere but cannot make moves, and its renames and whole-list saves still publish the whole row, so a rename or save made there can put an item moved elsewhere back in its old place.
3. Run `php artisan llm-client:reindex` on each node so the assistant finds "Move one item to another place in a list.".
4. No `queue:restart` is needed (the package has no jobs).

## Development

```bash
composer install --no-interaction --no-progress
composer test
```

The suite runs on SQLite `:memory:` with the tables declared by hand in `tests/TestCase.php`; it never runs the migrations. It drives the real routes, records what the bridge publishes, and checks that two nodes replaying the same published rows through the real `datastream:new-block` show the same lists.
