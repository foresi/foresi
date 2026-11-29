# Meetings

The Meetings module (`src/Meetings`, id `meetings`, scope `meetings`) keeps the firm's meetings and their minutes: recurring meetings grouped in series, such as a weekly production meeting or a board meeting, and one-off meetings. A meeting has a day, an optional time, its attendees, the records it is about, and its minutes in Markdown.

The module is optional. It requires Work, Party, Identity, Audit, Instance, Shared and Ui; Calendar and Sales are optional and not used yet. It is for the owners and members of the organisation only; a guest sees none of it, on the screens, the API or MCP.

Everything is available through the [REST API](api.md#meetings) and the [MCP server](mcp.md#tools).

## Series

A series groups the meetings that recur, with their people and agenda.

- A **name**, up to 120 characters, unique in the firm whatever its case.
- **Who sees it**: `members`, its members and the attendees of each meeting, or `organisation`, everyone in the firm. A new series is for its members, the person creating it among them.
- Its **members**, people of the firm, and among them the **default attendees**, who start as attendees of each new meeting of the series.
- An **agenda template** in Markdown, up to 20,000 characters, copied into the minutes of each new meeting. A later change of the template does not touch the meetings that exist.
- A **default project**, the project offered first for a task from the minutes.
- **Archived**: an archived series keeps its meetings and takes no new ones.

The owners and the members of a series change it and archive it.

## Meetings

- A **series**, or none for a one-off meeting.
- A **title**, up to 200 characters. Left empty, a meeting of a series is named after the series and the day, such as "Production weekly – 2026-11-30"; a one-off meeting needs one.
- The **day** it is held on and an optional **time**, HH:MM in the instance's time zone.
- Its **attendees**, people of the firm. A new meeting of a series starts with the default attendees of the series. Someone who leaves the firm stays listed on the meetings they attended.
- **Linked records**: the projects and contacts it is about. A link never widens who sees the meeting, and a link to a record that goes away shows nothing.
- Its **minutes** in Markdown, up to 200,000 characters. A new meeting of a series starts with the agenda template of the series, unless minutes are given.
- **Custom fields**, added by modules through `MeetingExtension` (see [Writing a module](modules.md#add-fields-to-a-record)).

### Minutes that two people write

The minutes carry a version. Saving them sends the version they were read at; if someone else saved them since, the save is refused (`stale_minutes`, with the current version), and nothing is overwritten. The page says so: reload to see their version. Saving the same text again changes nothing and keeps the version.

### Who sees a meeting

In this order:

1. The owners see every series and every meeting.
2. Everyone in the firm sees an `organisation` series and its meetings.
3. The members of a `members` series see it and its meetings; an attendee of one of its meetings sees that meeting, not the series or its other meetings.
4. A one-off meeting is seen by its attendees and by the person who created it.

Whoever does not see a meeting or a series gets "not found", on the screens, the API and MCP, and the lists leave it out.

### The trash

The person who created a meeting and the owners move it to the trash and restore it. A meeting in the trash leaves the lists and is removed for good after 30 days, with its attendees, links and custom fields, by a job that runs every day at 03:00; the audit log keeps what it was.

## Screens

**Projects → Meetings** (`/meetings`) lists the meetings on saved views, as the other lists: All, Upcoming, Past and My meetings (those you attend), the person's own views, the search in the title and the minutes, the quick filters by series, by My meetings and by when, and the Settings sheet of the columns. The navigation shows how many meetings are today.

- **New meeting** in the page header opens a dialog with the series, the title, the day, the time, the attendees and the linked project and contact. Picking a series ticks its default attendees.
- The meeting page shows the attendees and the linked records under the header, and the minutes read as Markdown. **Edit the minutes** opens them in the Markdown editor in place, with a preview. **Edit** changes the rest; **⋯ → Move to trash** is in the header menu, and the page shows the history of the meeting.
- **Create task** in the toolbar of the minutes' editor (or Ctrl/Cmd+Shift+K), for a selection on one line that is not a task's token yet, opens a dialog: the title is the selection, the project is the series' default, then a project the meeting links, then the one you last added a task to; the responsible person is one who sees the project, the attendees first; the due day; and, in a series for its members, **Private**, on when the project is seen by the whole firm. **Create** makes the task in Work and its link to the meeting at once, and the selection becomes the token `[selection](task:id)`; save the minutes as any change. A second click makes no second task.
- In the minutes each token shows its text and a pill: the status coloured by its type, who is responsible, the due day marked when overdue, linked to the task. A task in the trash reads **In the trash**; a task you do not see, or one removed for good, shows the text alone. The token is plain text anywhere else Markdown shows (task descriptions, comments, mail).
- **Action items** lists every task made from the meeting, also those whose token was taken out of the minutes: taking the token out keeps the task and its link. To drop one, complete or trash the task.
- **Open from earlier meetings of this series** lists the open tasks (not done, not in the trash) of the meetings of the series held before this one, grouped by meeting, newest first: every open task of the previous meeting, and of older meetings only those overdue or due within 7 days of this meeting's day. Nothing is copied: a task done anywhere leaves the list. **All open tasks of this series (N)** opens the page of every open task of the series' meetings (`/meetings/series/{id}/open-tasks`), the ones that aged out of the section too. A one-off meeting has no such section.
- The page of a task made from a meeting shows **From meeting** with the meeting linked, to a person who sees the meeting.
- **Series** (`/meetings/series`) lists the active and the archived series, with who sees each, its members, how many meetings it has and the day of the last one. **New series** in the page header opens a dialog; **Edit** and **Archive** are in the menu of a row.
- **Trash** (`/meetings/trash`) lists the meetings in the trash, each with **Restore**.
- **Meetings on other pages**: a project has a **Meetings** tab after its Activities, a contact has one after its Activities, and with Sales a deal has a **Meetings** section after its Activities. Each lists the meetings about the record that the person sees, the upcoming ones first, the soonest on top, then the past ones, the latest on top. **New meeting** there opens the dialog with the record linked, unless the record takes no new meetings, such as an archived project. A guest gets none of these tabs.

## Events

Changes record these events, version 1, with the id of the series or the meeting and the id of its series:

| Event | When |
| --- | --- |
| `meetings.series.created`, `updated`, `archived` | A series is created, changed or archived. |
| `meetings.meeting.created`, `updated` | A meeting is created, or its title, day, time, attendees, links or custom fields change (`customFields` lists the keys of the custom fields that changed). |
| `meetings.meeting.minutes_changed` | Its minutes are saved with a change, with the new version. |
| `meetings.meeting.trashed`, `restored` | It is moved to the trash or restored. |
| `meetings.action_item.created` | A task is made from its minutes, with the id of the task. The task records `work.task.created` too. |

## For other modules

- `Foresi\Meetings\Contract\MeetingTarget` (tag `foresi.meetings.target`): the records of a kind a meeting can be about, the same shape as `ActivityTarget`. Meetings answers for `project` and `contact` itself; another module answers for its own records in its `Integration/Meetings`, as Sales does for `deal`. An instance without Sales has no `deal` kind: a link to a deal is refused.
- `Foresi\Meetings\Contract\Field\MeetingExtension` (record `meeting`): custom fields of a meeting.
