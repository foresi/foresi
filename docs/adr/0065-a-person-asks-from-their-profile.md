# 65. A person asks about their data from their profile

* Status: accepted
* Date: 2026-12-19
* Follows: [ADR 58](0058-personal-data-and-requests.md) (personal data and the requests of the people it is about)

## Context and problem statement

The people who sign in to Foresi, staff and guests alike, are people the firm keeps data about. They should be able to ask for a copy of their data and for its erasure without writing to the firm, and to get the copy where they already are.

The export holds every record about the person, and also what colleagues wrote that mentions them, such as comments and the minutes of meetings. GDPR Art. 15(4) says a copy must not adversely affect the rights of others, so the firm reads the export before the person gets it. Erasure is the firm's decision too: it keeps the records the law makes it keep (ADR 63), and an erasure cannot be undone.

## Decision drivers

* The person asks where they work, and the deadline runs from that day.
* The owners hear of it, so the request is answered on time.
* No export reaches the person before an owner has read it.
* No erasure happens without an owner.

## Considered options

* **The person asks, an owner shares the reviewed export** (chosen): the person files a request for a copy or for erasure from their profile; the owners handle it as any other; a ready export reaches the person only once an owner shares it.
* **The export reaches the person as soon as it is ready**: quicker, but the owner cannot read it first.
* **The person makes their own export at once**, as Google Takeout and GitHub's account export do, recorded as a request for access: no wait, but no review either, and colleagues' text about the person goes out unread.

## Decision outcome

* **Your data** in the account menu, for anyone signed in, staff or guest: the person asks for a copy of their data or for its erasure, each in a dialog that says what happens next. The request is received that day and is due one month later. A person has at most one open request of each kind. A guest asks as the contact they represent too (ADR 49).
* The request is marked as filed by the person; no owner has handled it until one closes it. Each active owner gets a system mail in their language with its kind, its due day and a link, and no name. Without a system mailer the request still shows in Settings → Privacy.
* An owner generates the export as for any request, reads it, and **shares it with the person**: the person downloads it from Your data until it expires. A newer export is not shared until it is shared again. An export is shared only with a person who has a user; anyone else gets it from the owner another way. Sharing is on the screens and the REST API, never MCP: releasing data is the owner's decision.
* The person sees each request about them, the ones an owner recorded included, with its state and due day.

### Consequences

* Good: a person asks without writing to anyone, and the owners know of it the same day.
* Good: the owner reads every export before it leaves the firm.
* Bad: the person waits for an owner for both the copy and the erasure. Sharing as soon as an export is ready, or an instant export, may come later should the firm's adviser find the review unneeded.
