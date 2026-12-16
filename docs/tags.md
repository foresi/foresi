# Tags

The Tags module (`src/Tags`, id `tags`, scope `tags`) keeps the firm's tags: short coloured names that any record of another module may carry, such as "VIP", "Urgent" or "Leased", to group and find records across the system. A tag belongs to the firm, not to one kind of record: the same "VIP" may be on a contact, a task and a vehicle.

The module is optional. It requires Audit, Identity, Instance, Shared and Ui. The owners and members of the organisation manage the tags; a guest sees none of this, on the screens, the API or MCP.

The tags themselves are managed here and over the [REST API](api.md#tags) and the [MCP server](mcp.md#tools). Which records carry a tag is decided by the module of each record, through the contract below.

## A tag

- A **name**, up to 60 characters, unique in the firm whatever its case. The spaces at its ends are dropped and a run of spaces inside counts as one, so "Urgent  client" cannot sit beside "Urgent client".
- A **colour**: `blue`, `green`, `purple`, `amber`, `teal`, `pink`, `red` or `gray`. The colours tell tags apart and mean nothing else. A new tag left without one takes the first colour no tag has, in that order, and `gray` once every colour is taken.
- The **records** that carry it, counted by kind, such as "Tasks 3 · Vehicles 1". Every record counts, whoever may see it.

### Merge

Two tags that mean the same, such as "Client" and "Customer", are merged: the tag that stays goes on every record of the merged tag, once, and the merged tag is deleted for good. A merge cannot be undone. Each record whose tags change is in its own history, and its module is told.

### The trash

A tag moved to the trash leaves every record it is on and frees its name; its records keep the link, so a restore puts it back on them. A tag cannot be restored while another tag has its name: rename that one first, or merge it into this one after the restore. A tag in the trash is removed for good after 30 days, with its links, by a job that runs every day at 03:00; the audit log keeps what it was.

## Screens

**Settings → Tags** (`/settings/tags`) lists the tags as the other lists do: the views All and Trash, the search in the name, the filters, the columns and their widths. Each row shows the name, how the tag looks, and how many records of each kind carry it; the Trash view shows who trashed a tag and when.

- **New tag** in the page header opens a dialog with the name and the colour; "The next free colour" is the default.
- A row opens its **Edit** dialog, the name and the colour. Its menu has **Merge into…**, a dialog to pick the tag that stays, which says how many records change and that it cannot be undone, and **Move to trash**, at once, with **Undo** in the message.
- In the Trash view each row has **Restore**.

## For modules: TagTarget and Tags

A module whose records carry tags implements `Foresi\Tags\Contract\TagTarget` (tag `foresi.tags.target`, module API 3.18), usually in an [integration](modules.md#integrate-with-an-optional-module) `Integration/Tags/`, so that it works without Tags too. One target may serve several kinds of record.

| Method | What it answers |
| --- | --- |
| `kinds()` | The kinds of record it serves, each snake case and prefixed with the module, such as `acme_fleet_vehicle`. |
| `kindLabel($kind)` | What the kind is called in the counts of a tag, such as "Vehicles". |
| `canSee($kind, $id)` | Whether the signed-in person sees the record. |
| `canTag($kind, $id)` | Whether they may change its tags; a record that does not exist is false. |
| `label($kind, $id)`, `url($kind, $id)` | The record's name and the address of its page, or null. |
| `auditRoot($kind, $id)` | The record a change of its tags is audited under, as a `TagAuditRoot` of its entity class and id, so the history of the record shows it; null audits the link alone. |
| `tagsChanged($kind, $id)` | Called once a change of the record's tags is saved, inside the same unit of work: by a set that changed something and by a merge. |

The module reads and writes the tags of its records through the service `Foresi\Tags\Contract\Tags`:

- `of($kind, $ids)` the tags of many records at once, out of the trash, as `TagView` (id, name, colour) by record id.
- `set($kind, $id, $tagIds)` makes the record carry exactly these tags: it adds and removes only what changed, each change audited under the record. A tag in the trash stays on the record whatever is set. It is refused with `Refused`: `not_found` when the module does not let the record be tagged, `tag_not_found` (field `tagIds`, `details.tag_id`) for a tag that does not exist or is in the trash.
- `relation($kind, $alias)` the `Relation` that lets the module's list filter its records by the names of their tags, the record's alias in the list's query as `$alias`.
- `all()` the tags out of the trash, by name, as a picker offers them (module API 3.20).
- `changed($current, TagChange)` the tag ids a record gets from the tag ids it has and a write of its API, without saving anything (module API 3.20): `TagChange` holds `ids` or `names`, which replace the tags, or `add` and `remove`, each names or ids, which change only those. A name is found whatever its case; a name of no tag creates the tag when the signed-in person is of the organisation, or for the application's own work with nobody signed in, such as an import (module API 3.23), and is `tag_not_found` (`details.name`) for a guest. Replacing and adding or removing at once is `tags_conflict` (field `tags`); an id of no tag, or of one in the trash, `tag_not_found`; a name that cannot be one `name_required` or `name_too_long`. A name or id to remove that the record does not carry changes nothing. Pass the result to `set()`.
- `forget($kind, $id)` takes every tag off a record deleted for good, each removal audited; the module is not told (module API 3.20).

- `matching($values)` the ids of the live tags the values name, each an id or a name whatever its case, as a list filters by tags; it creates nothing, and a value that names no tag matches nothing (module API 3.22).
- `historyChange($entityClass, $changes)` reads one entry of the audit log: for the link of a tag it answers the tag's `name` and whether it was `removed`, also of a tag deleted since; for anything else null. A module passes it to `RecordHistory` as its `$linked` closure, so the history of a record says "Tags added: VIP" (module API 3.22).

### The tags of a record on its page

The Tags module serves the tags of any record, so a module needs no screen of its own for them (module API 3.22):

- `@Tags/record_tags.html.twig` shows the tags of a record as badges, with a picker to tick them and, for the staff, to create one. It takes `record_tags`: `kind`, `id`, `tags`, `options` (what `all()` gives), `canTag`, `canCreate` and `return`, the address to come back to.
- The picker posts to the route `Tags::RECORD_ROUTE` (`/tags/{kind}/{id}`) with the CSRF token `Tags::TOKEN`. It answers 404 unless the record's target says `canTag`; a refused change is told in a message and changes nothing. The same address opened in the browser is a page with the same choice.
- `Tags::PICK_ROUTE` (`/tags/pick`) is what the filter of a list looks the tags up in by a part of their name, for the staff.

acme/fleet, the example module of another vendor in `tests/Fixtures/modules/acme-fleet`, tags its vehicles this way (`Integration/Tags/VehicleTags`). Work tags its tasks (kind `task`, `Integration/Tags/TaskTagTarget`): the picker on a task, the Tags column and filter of the task lists, `tags` and the writes above in the task API and MCP, the tags each task of a recurring task gets, and a task purged from the trash forgotten.

Contacts (kind `contact`), deals (`deal`), projects (`project`) and products (`product`) carry tags the same way, each through its own `Integration/Tags/`: the tags on the page of the record, a Tags column and filter in its lists, `tags` and the writes above in its API and MCP with the `tag` filter of its search, and each change in its history and told by its `…Updated` event, whose `changed` holds `tags`.

The tags of contacts are a column of the [import and export of contacts](import.md#tags), names separated by commas, a new name made a tag. A [document template](documents.md#types-and-templates) reads the tags of its client as `client.tags` and of its deal as `deal.tags`, rows with the `name` of each. Tasks, projects and products have no import, export or template variables of their own, so their tags have none either.

### Upgrading from Work labels

Work's labels became tags with the same ids in 0.14.0. A later release drops the tables `label` and `task_label`, which nothing has read since. Its migration refuses to run while the label tables hold rows and the Tags module is not installed, so those labels are not lost: install `foresi/tags` and migrate, which moves them first. Going down makes the tables again from the tags: every tag a label, a colour that labels never had gray, and each tag on a task that label on it.
