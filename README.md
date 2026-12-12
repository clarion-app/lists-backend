# Clarion App Lists Backend

This package provides an API to create and manage lists (TODO lists, grocery lists, etc). Lists and their items are shared between a person's nodes through the MultiChain bridge.

Each item is a lasting thing: it keeps its id from the moment it is added until it is removed, and it has a place in its list. No change to one item recreates any other item or changes the order of the others. An item can be checked off as done (with the time it was done) and unchecked again, and a whole list can be unchecked at once.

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
| `POST lists/{list_id}/items/{item_id}/check` | Check one item off as done (see below) | `200` list, `404`, `503` |
| `POST lists/{list_id}/items/{item_id}/uncheck` | Uncheck one item | `200` list, `404`, `503` |
| `POST lists/{list_id}/uncheck-all` | Uncheck every checked item of the list, all together or not at all | `200` list, `404`, `503` |

Each item is answered with `id`, `item_list_id`, `name`, `position` (may be `null`), `created_at`, `updated_at`, `deleted_at`, `done` (`true` when the item is checked off) and `done_at` (when it was checked off, ISO 8601 UTC such as `"2026-12-12T10:00:00Z"`, or `null` when it is not done). This holds in every answer that gives items, including the single item answered by an add or a rename. A list's `items` array is always in the list's order; read the order from the array, not from `position`.

Every answer that gives a list (`GET lists` for each list, `GET lists/{id}`, create, whole-list save, clone, move, check, uncheck, Uncheck all) also gives `progress`: `{"done": <checked items>, "total": <items>}`, for example `{"done": 3, "total": 8}`, and `{"done": 0, "total": 0}` for an empty list. Removed items are never counted. It is counted from the items the answer already holds, so it costs no query: `GET lists` is two queries however many lists there are.

A stored completion time that cannot be read (not `Y-m-d H:i:s`) is answered as `done: true` with `done_at: null`.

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

### Checking items off

- `POST lists/{list_id}/items/{item_id}/check` marks one item as done at this node's current time (UTC, to the second). `…/uncheck` marks it not done and clears the time. `POST lists/{list_id}/uncheck-all` unchecks every item of the list that is checked when the request runs.
- No body or query string is read: there is nothing to send, and a completion time sent by the caller is ignored (the node's own clock is used).
- Each answers `200` with the whole list (items in order, each with `done` and `done_at`, and the list's `progress`), also when nothing changed.
- Checking an item that is already done, or unchecking one that is not, changes nothing: the time is kept, nothing is written or published. Uncheck all on a list with nothing checked changes nothing.
- A check or uncheck changes only that item's done state and time: its name, its place and every other item stay as they are. Uncheck all changes only the done state of the items it unchecks; names, order and other lists stay as they are.
- Renaming, moving (including re-placing nearby items), adding, removing and saving a list whole never change any kept item's done state or time. New items (added singly, in a list created with items, as new entries of a whole-list save) are unchecked; `done`/`done_at` sent in a whole-list save's entries (an answer sent back as is) are ignored. A clone has every item unchecked; the original keeps its check marks.
- Items that existed before this version read as unchecked, with no time, and keep their id, name and place.

Refusals and failures (all three routes):

| Case | Answer |
|---|---|
| list absent or removed | `404 {"message": "No list with this id."}` |
| item absent, removed or of another list (check, uncheck) | `404 {"message": "No item with this id in this list."}` |
| the change could not be written or shared with the other nodes (for example the node's `multichaind` is not reachable, or a database error) | `503 {"message": "The change could not be saved. Nothing was changed."}` |

The list's `404` comes before the item's. A refusal writes and publishes nothing. The cause of a `503` (which names the chain service's host and port) is reported to the log once and never answered.

**Uncheck all is all together or not at all.** Under the list lock it first writes every checked row without publishing anything, so a database failure publishes nothing. It then publishes one payload per item (the same `id`, `done_at`, `updated_at` an uncheck publishes), in list order. If publishing item *k* fails, it publishes an undo payload (the item's original `done_at` and `updated_at`) for items *k*, *k−1*, …, 1, the *k*-th too because a publish that timed out may have been accepted, rolls the rows back and answers `503`. Every node replaying the chain then ends with the original rows. The exceptions, accepted for now:

- If the process dies (killed, out of memory, power, or a web server, proxy or worker giving up on the request), or the chain service becomes unreachable, during the publish phase (the undo phase included), some items may stay unchecked and the others checked. Every node then shows the same items unchecked. Closing this would need the bridge to publish many rows as one, which it cannot.
- An undo is itself a change in chain order: if another node unchecked or checked one of those items while apart and its change falls between that item's uncheck and its undo in the chain, the undo wins on both nodes.
- A single check or uncheck publishes no undo. If its publish times out (the chain service hung rather than stopped) but the service did accept it, the answer is `503` and the row is rolled back here, yet the change takes effect on every node, this one included, when the chain is replayed. Every other write of this package (add, rename, move) behaves the same.
- If the database commit itself fails after every payload was published (the connection lost at that moment), any of the three routes answers `503` and the rows are rolled back here, yet the change takes effect on every node, this one included, when the chain is replayed: for Uncheck all that is every item, never some.

**Cost and time.** Each published item costs the bridge one registry `SELECT`, one `liststreams` RPC and one `publish` RPC. Uncheck all of 500 checked items is therefore 500 `UPDATE`s, 500 registry `SELECT`s and 1000 RPCs, all under the list lock, with no per-item read of the items table. With a hung (not stopped) `multichaind` each RPC waits for the client's 30 s timeout: the failing item takes about 60 s and each undo about as long, so *k* undos take about *k* × 60 s inside the request, and a server or proxy time limit is likely to end it mid-undo (the first exception above). No time budget is set for the undo phase.

**Across nodes.** The done state and its time are settled apart from the name and the place: a check and a rename or move of the same item made on two nodes while apart all take effect. When the same item's done state is changed on two nodes while apart, the change recorded later in the chain wins on every node, with its time (none for an uncheck); the node clocks decide nothing and only label the change, so a check recorded later can show an earlier time than the one it replaced. Uncheck all counts as an uncheck of each item it unchecked, at the moment it was done: a check of one of them made elsewhere wins if it is recorded later. Items added on another node while apart are unchecked anyway. A check never brings back an item removed on any node.

The assistant is offered the three operations as "Check off one item of a list as done.", "Uncheck one item of a list." and "Uncheck every item of a list at once.". They are `POST`s, so the assistant does not ask for a confirmation.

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
| add, list created with items, new entry of a whole-list save, clone | the attributes created, with no `done_at` (a peer inserts `NULL`: unchecked) |
| removal, list removal | the whole row, with `deleted_at` and `done_at` |
| check, uncheck, each item of Uncheck all | exactly `id`, `done_at`, `updated_at` |
| Uncheck all undo after a failure | exactly `id`, `done_at`, `updated_at`, with the original values |
| move, re-placing by a move, whole-list save that only changes an item's place | exactly `id`, `position`, `updated_at` |
| rename, whole-list save that only changes an item's name | every column except `position` and `done_at` |
| whole-list save that changes an item's name and place | every column except `done_at` |
| a write that changes nothing | nothing |

`done_at` is published as the stored UTC literal (`Y-m-d H:i:s`) or `null`. The done state never changes together with anything else in one write.

What that means when two nodes change the same list while apart (each column ends with the value of the last write, in the shared order of changes, that carries it):

- A move and a rename of the same item both take effect: the new name at the moved place.
- A move never brings back an item removed on the other node, in either order.
- The same item moved on both nodes ends where the move recorded later put it; two items moved into the same gap are ordered by id; an add on one node goes after a move on the other, and a move to last and an add are ordered by the time each was made.
- A whole-list save that only changed an item's place no longer brings back that item if it was removed on the other node (it did before this version). One that renamed the item still follows "the change recorded later wins" against a removal.
- A move that re-placed nearby items counts as a change to each of their places, so if the other node moved one of those items and the re-placing is recorded later, that item ends at the re-placed place. Both nodes still show the same order.

Known limits, all in the bridge's own commands or in nodes not yet upgraded:

- `datastream:sync` restores a missing row from its latest published value only; when that is a move (`id`, `position`, `updated_at`), the restore fails on MariaDB (`name` and `item_list_id` have no default). A row whose latest value is a rename is restored without its place.
- A peer that has no row with that id cannot apply a move, a rename, a check or an uncheck of it (same reason); a node that replays the stream from the start always has the row first. `datastream:sync` likewise cannot restore a row whose latest published value is a check or an uncheck.
- `datastream:record` compares a row with its latest published value only, so after a move, a check or an uncheck it no longer notices a `name` or `deleted_at` changed behind the model's back.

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

## Upgrading to check marks

This version adds a nullable `done_at` column to `clarion_app_lists_items` (migration `2026_12_13_000000_add_done_at_to_lists_items_table`: `ADD COLUMN done_at DATETIME NULL` after `position`, no default, no data step, so it is instant on MariaDB and no row is rewritten). Every existing item reads as unchecked.

1. **Migrate every node first**: `php artisan migrate` on each node, in any order. Only then upgrade this package (and `@clarion-app/lists-frontend`) on any node. An upgraded node publishes `done_at` in check payloads and removals, which a node without the column cannot apply (it drops the rest of that block).
2. **Then upgrade every node promptly.** A node still on the previous version shows no check marks and cannot make them, and its renames and whole-list saves still publish `done_at` as that node holds it, so a rename or save made there can clear a check mark made elsewhere (or bring back one cleared elsewhere). Its moves publish only the place and are harmless.
3. Rebuild the frontend, and run `php artisan llm-client:reindex` on each node so the assistant finds the three new operations.
4. No `queue:restart` is needed (the package has no jobs).

## Development

```bash
composer install --no-interaction --no-progress
composer test
```

The suite runs on SQLite `:memory:` with the tables declared by hand in `tests/TestCase.php`; it never runs the migrations. It drives the real routes, records what the bridge publishes, and checks that two nodes replaying the same published rows through the real `datastream:new-block` show the same lists.
