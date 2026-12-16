# People

Who works in an organisation, and how they get in. The owner manages it under **Settings > People**.

## Roles

Every person has one role in an organisation (see [ADR 0025](adr/0025-roles-owner-team-member-guest.md)):

- **Owner**: everything a team member can do, plus the firms, the import and the people of the organisation.
- **Team member**: the staff. Sees the modules of the organisation and the list of its people. A team member may be linked to their own contact.
- **Guest**: someone the organisation shares work with, such as a client, a supplier or a subcontractor. What a guest sees comes from what is shared with them, never from a contact: they see only that, never the people screen or any module. With the address book (the Contacts module) installed, the owner may link the contact a guest represents; it is never required ([ADR 0049](adr/0049-optional-guest-contact.md)).

A person may belong to several organisations, with a different role in each.

## Profile

Every person, guests included, has a **Profile** behind the avatar menu. It gathers their own account in one place: the profile itself (photo, name, e-mail and language), security (the password, the sign-in e-mail, passkeys and two-factor sign-in), notifications, and connections (calendar feeds, inbox addresses, API tokens, or a guest's connected apps). The pages keep their addresses; each module adds its own to the profile's sidebar.

The name and the language are edited in a dialog. A photo is a JPEG, PNG or WebP of at most 5 MB, cropped to a square in the browser; the server draws it anew as a 512 px JPEG, which drops all metadata such as the location. A new photo replaces the old one and Remove photo deletes it. The photo is shown only to people signed in, at `/people/{id}/photo`, wherever the person appears with an avatar: the avatar menu, the people list, who is responsible for a task, its watchers and comments, board cards and sharing. Contacts who are not users keep their initials. The name and the language can also be changed with `PATCH /api/v1/me` or the MCP tool `foresi_update_profile` (see [the API](api.md)).

### Appearance

**Appearance** on the profile sets how the whole app looks for the person, on every device they sign in on, as ABRA Flexi's per-user appearance does. It is edited in a dialog of its own:

- **Text size**: Smaller, Standard or Larger, 13, 14 or 16 px body text. Every text of the app scales with it; a text field on a phone stays at 16 px, so iOS does not zoom in.
- **Density**: Compact, Normal or Spacious. It sets the height of table rows everywhere, 44, 56 or 64 px for a list and 36, 44 or 52 px for line tables such as invoice lines, bank movements and the time report; with a mouse it also sets the height of fields and buttons, 32, 40 or 44 px. On a touch screen fields and buttons keep their size, so they stay easy to tap.

The lists have no density of their own any more: the profile's density is the one every list shows. Both settings can also be changed with `PATCH /api/v1/me` (`text_size`, `density`) or `foresi_update_profile`.

### Password

**Profile > Password** changes the password in a dialog: the current password, then the new one once, with **Show passwords** to check what was typed. Pasting works, so a password manager can fill both. A password has at least 12 characters (15 on an instance where two-factor sign-in is not required, `APP_REQUIRE_2FA`) and no rules about symbols or numbers; one that appears in a known data breach is refused (`APP_PASSWORD_BREACH_CHECK`, see [operations](operations.md)). The same rule applies when a person accepts an invitation and when `app:user:create` creates a user. Five wrong current passwords in five minutes block further attempts for a while.

After the change:

- This browser stays signed in with a new session id.
- Every other session of the person ends on its next request. API tokens and connected apps are not affected; they are revoked under Connections.
- Browsers trusted to skip the two-factor code ask for it again.
- The person gets an e-mail saying when the password was changed and to contact the firm's administrator if it was not them. Without system mail the change still takes effect.

#### No password yet

A person who accepted their invitation with a sign-in provider has no password ([ADR 0060](adr/0060-sign-in-with-an-identity-provider.md#accounts-without-a-password)): they sign in at the provider or with a passkey, and no password signs their account in. **Profile > Password** says so and offers **Set a password**. It asks for the new password only, since there is no current one, once the person has confirmed it is them (see [Confirm it's you](#confirm-its-you)). The rule, the end of the other sessions and the e-mail are those of a change. **Forgot password?** on the sign-in page sets a first password too.

#### A breached password at sign-in

After a successful sign-in with a password, Foresi checks that password against the known data breaches, once every 30 days and at the first sign-in after a change. When it appears in a breach, the person is asked to choose a new one before reaching any page (NIST SP 800-63B: a change is forced on evidence of compromise). Two-factor sign-in still asks for its code first. The page asks only for the new password, since the person has just given the current one, and refuses the breached one. After the change the person goes on to the page they first asked for, and everything listed above applies, the e-mail included. Signing out stays possible; the next sign-in asks again. When the breach list cannot be reached or does not answer within a few seconds, the person is let in and the check is tried at the next sign-in.

#### Forgot password

**Forgot password?** on the sign-in page asks for the e-mail the person signs in with and sends a link that sets a new password. It follows the OWASP Forgot Password Cheat Sheet and Symfony's ResetPasswordBundle:

- **The same answer for every address.** The page always says that a link is on its way if an account signs in with the address. A link goes only to an active member of the organisation; for an unknown address, a pending invitation or a removed person nothing is sent. The mail is queued, so the answer takes as long either way.
- **The link works once, for 60 minutes.** It carries 32 random bytes, of which Foresi keeps only the SHA-256. A newer request replaces the link, and changing the password or the sign-in e-mail ends it. The link is built on the installation's address (`DEFAULT_URI`), never on the host the request came through. Opening it only shows the form, so a mail scanner that opens every link changes nothing.
- **Limits.** Three links an hour per address; over that the answer stays the same and no mail goes out. Ten requests in 15 minutes per network address; over that the page asks to wait. Opening links shares the limit of invitation links (30 a minute per network address).
- **After the new password.** It follows the same rule as any password. Every session of the person ends, including "Keep me signed in", browsers trusted to skip the code ask for it again, and the person gets the e-mail of a changed password. They are not signed in: they sign in with the new password and, if they have one, their second factor, which a reset never skips. A lost second factor is still reset by an owner or the operator (see [Managing people](#managing-people)).

The link is offered only where the installation sends system mail. An installation without its screens (the Ui module) has no sign-in page and no page to set a password on, so it offers no reset at all (`no_reset_page`); people there use API tokens. There is no REST or MCP call for it: both act for a person already signed in with a token.

### Sign-in e-mail

**Profile > Sign-in e-mail** changes the address the person signs in with. After **Confirm it's you**, a dialog takes the new address and Foresi sends a link to it. The link works for 24 hours and once. Until it is opened the person keeps signing in with the current address, and the page shows the change waiting, with **Cancel change** in the header. A new start replaces the waiting change and its link; five starts an hour are allowed.

- An address that another account uses is refused, both when the change starts and when the link is opened.
- Without system mail no change starts, as the link could not be sent.
- The link asks to confirm before it changes anything, so a mail scanner that opens it does no harm. It works in any browser, also one that is not signed in.

After the link is confirmed:

- The person signs in with the new address. The browser that confirmed stays signed in with a new session id, if it was theirs.
- Every other session of the person ends on its next request, even if the address is later changed back. API tokens and connected apps are not affected.
- The previous address gets a notice: when the address changed and to which one, and, if it was not them, the names of the firm's other owners to contact (or the installation's administrator when there are none).

The old address is not asked to confirm too, so a person who lost that mailbox can still change it.

The password, the e-mail and two-factor sign-in are changed only here, never through the API or MCP.

### Passkeys

A passkey signs the person in with their fingerprint, face or device PIN instead of the password and the code ([ADR 0059](adr/0059-sign-in-with-a-passkey.md)). It is kept by the device or the password manager, works only on this instance's address, and gives a fake sign-in page nothing it could use. The password stays as the other way in.

**Profile > Passkeys** lists the person's passkeys: the name, whether it is synced to their devices or kept on one, when it was added and last used. **Add passkey** asks for a name, such as the device it is on, and then the browser asks the person to create the passkey with their device's lock or a security key. Each passkey's menu renames or removes it. A person has at most 10. Adding or removing one asks the person to confirm it is them and sends them an e-mail; renaming does not. A removed passkey stays on the device until the person deletes it there, but it no longer signs in. A passkey marked **Check this passkey** signed in with a counter that did not grow, which can mean it was copied; removing it and adding a new one is the safe answer.

On the sign-in page the browser offers the person's passkeys in the e-mail field, and **Sign in with a passkey** asks for one in the browser's own dialog. A passkey sign-in asks for no two-factor code: the device and the person's fingerprint, face or PIN are already two factors. It counts as confirming it is them for the next 15 minutes, as a sign-in with the password does. Where two-factor sign-in is required (`APP_REQUIRE_2FA`), a person still sets up the authenticator app, since their password stays a way in.

Passkeys follow the instance's address, `DEFAULT_URI` (see [operations](operations.md)): its host is the site the passkeys belong to, and only that address is accepted, so it must be the address people open, with `https` (plain `http` works only on `localhost`). When the address changes, the passkeys made for the old one no longer work and people add new ones. Passkeys are added and removed only here, never through the API or MCP.

### Linked accounts

Where the firm's owner set up a sign-in provider, such as Google or Microsoft, a person can sign in with their account there ([ADR 0060](adr/0060-sign-in-with-an-identity-provider.md)). They link it first under **Profile > Linked accounts**: **Link an account** asks them to confirm it is them, lists the providers, and sends them to sign in at the one they pick; they come back with the account linked. Each provider links one account of a person, and an account links to one person. The account's e-mail address does not matter: an account signs in only the person who linked it, never someone whose e-mail matches. Linking and unlinking send the person an e-mail. Accounts are linked and unlinked only here, never through the API or MCP.

On the sign-in page each provider has its own button, **Continue with** and its name. A person with an authenticator app still enters its code after the provider, and where two-factor sign-in is required (`APP_REQUIRE_2FA`) they set up the app as after a password; unless the owner trusts the provider's multi-factor sign-in (below) and the person used it there. Like a sign-in with the password, it counts as confirming it is them for the next 15 minutes. The password and passkeys keep working beside a linked account.

#### Sign-in providers

An owner sets up the providers under **Settings > Sign-in providers**, at most 10: **Google**, **Microsoft** for the work accounts of one Entra ID directory, or **Other OpenID Connect provider**, such as Okta or Keycloak, named by its issuer address. The page shows the redirect URI to register at the provider; the owner enters the client ID and secret the provider gives them, and Foresi reads the provider's configuration to check it. The secret is kept sealed and never shown again. **Show on the sign-in page**, or **Turn off** in the provider's menu, turns a provider off without unlinking anyone. When people sign in only through it, with no password and no passkey, the confirmation names them and says that while it is off they set a first password with **Forgot password?**; the API and MCP return them as `affected_people` ([API](api.md#sign-in-providers)). Removing a provider unlinks every account linked through it, and is refused while it is someone's only way in: turn it off instead.

A person without a password keeps one way in. Unlinking their last account at a provider that is on, or removing their last passkey, is refused until they set a password.

**Trust the provider's multi-factor sign-in** is off by default. When it is on and the provider says the person signed in there with more than one factor (the `amr` of its ID token lists `mfa`, `otp`, `hwk` or `swk`), Foresi asks for no code of its own after the provider, and does not send the person to set up an authenticator app where two-factor sign-in is required. Without that, it asks as when the switch is off. Microsoft Entra ID says so after its own multi-factor sign-in; Google seldom does. Turn it on only for a provider whose sign-in policy the firm controls.

### Confirm it's you

Before the two-factor enrolment, a new API token, adding or removing a passkey, linking or unlinking an account at a sign-in provider and a change of the sign-in e-mail, Foresi asks the person to confirm it is them: with their password, or with a code from their authenticator app when two-factor sign-in is on. A code the sign-in has just used is refused until the next one. A confirmation, or a completed sign-in, holds for 15 minutes in that browser. A person with neither a password nor an authenticator app confirms by signing in again at a provider their account is linked to, which the prompt offers as a button per provider; with only a passkey, they sign out and in again with it. Setting a first password asks for it as well. The prompt says why it asks, and in a dialog it shows the page that asked once it is confirmed. Five failed attempts in five minutes block further attempts for a while, counted together with wrong current passwords of a password change.

## Invitations

The owner clicks **Invite** and enters the e-mail address, the name, the role (team member or guest) and the language of the e-mail. With the address book installed the form also offers the contact the person represents, for a guest or a team member alike; it may stay empty.

- The invitation is sent by the installation's system mail (`SYSTEM_MAILER_DSN`, `SYSTEM_MAIL_FROM`; see [operations](operations.md)). Without system mail the owner sees the link instead, to pass on themselves.
- A new person may also choose **Continue with** a sign-in provider the owner turned on. Back from the provider, the account is made at once, with the invited address and the name the provider gave, linked to their account at the provider, and they are signed in. It has no password: they sign in at the provider, and set a password under **Profile > Password** or with **Forgot password?** whenever they want one. An account at the provider that is linked to someone else is refused.
- The link works **once** and for **seven days**. Only a SHA-256 hash of its token is stored, so the link cannot be read back from the database.
- Inviting an address again replaces its pending invitation; the old link stops working. Someone who already belongs to the organisation (even deactivated) is not invited again: reactivate them instead.
- The **Invitations** tab lists the pending invitations with their expiry. **Send again** issues a new link for another seven days; **Revoke** stops the link at once.
- The link page is rate limited per client address.
- The owner can also invite, list, send again and revoke over the API (`/api/v1/invitations`) and MCP (`foresi_invite_person` and the others), with the `people:write` scope; see [Invitations](api.md#invitations).
- The page that accepts an invitation is a screen (the Ui module). An installation without it, run only through the API and MCP, refuses to invite or to send an invitation again (`no_accept_page`), since nobody could accept it or sign in afterwards. Its operator adds the person with `bin/console app:user:create` and gives them a token with `app:api-token:issue`.

Following the link:

- A person without an account chooses a name and a password, under the same rule as a password change (see [Password](#password)), and is signed in. When `APP_REQUIRE_2FA` is on, the two-factor enrolment follows, as on every sign-in.
- A person with an account signs in first and comes back to the link to accept. Signed in as another account, they are asked to sign out.
- An unknown, expired, revoked or used link shows a page that says so.

## Managing people

The owner sees, for each person, their role, the linked contact (a column shown only with the address book), whether two-factor sign-in is on and whether they are active, and can:

- **Edit**: change the role, the linked contact and the hourly rate. The contact is optional for every role; clearing the field unlinks it. Without the address book the form has no contact field, and saving it keeps the contact a person already has. The rate, an amount and its currency, is what the person's time is billed at when neither the project nor its client has one; only owners see it (see [projects](projects.md)).
- **Deactivate**: the person can no longer sign in to this organisation. The membership and everything they did stay, and **Reactivate** lets them in again. Nobody deactivates themselves.
- **Reset two-factor sign-in**: the person sets it up again on the next sign-in and trusted browsers are forgotten. This is offered only for someone who belongs to this organisation alone; for anyone else the operator runs `bin/console app:user:reset-2fa <email>`, so the owner of one organisation never weakens the sign-in to another.

## The last owner

An organisation always keeps at least one active owner: the last one can be neither changed to another role nor deactivated. Add a second owner first (invite a team member, then make them owner).

## Contacts for other modules

The people and firms an organisation works with are its contacts, kept in the address book (the Party module). Other modules reach them only through `Foresi\Party\Contract`, so they run against any address book that serves the contract.

### Reading a contact

`Foresi\Party\Contract\PartyDirectory` reads contacts for modules such as Sales (the customer of a deal or an offer) and Outreach (the recipients of a campaign):

```php
interface PartyDirectory
{
    public function find(string $id): ?PartySummary; // archived contacts too, flagged; null when unknown

    /** @throws UnknownParty */
    public function get(string $id): PartySummary;

    /** @return list<PartyPersonSummary> the persons linked to the company, in link order */
    public function personsOf(string $companyId): array;
}
```

- `PartySummary` has the `id`, the `kind` (`Foresi\Party\Contract\ContactKind`: person, sole trader or company), the `displayName`, the `registrationNumber` and the `vatId` (null when the contact has none), the `addressLines` of the billing address (else the first address; street, postal code and city, country code), the general `email`, the `phone` (else the mobile), the `roles` (`customer`, `supplier`, `partner`, `authority`) and `archived`.
- `PartyPersonSummary` has the person's `id`, `displayName`, `email` and `phone`, and the `position` the link to the company gives (null when it gives none).
- `personsOf()` of a person, or of an unknown id, is an empty list.
- It reads as the person signed in: only the owners and members of the organisation read contacts, and a guest is refused, as on the address book's screens, API and MCP tools.

### Adding a contact person

`Foresi\Contacts\Contract\ContactPersonWrites` adds a contact person to a company or sole trader for modules such as Sales (a person added to the client from the deal's dialog), the same two ways as the contact's own dialog:

```php
interface ContactPersonWrites
{
    /** @return list<PartyPersonSummary> persons of the address book, not archived, the company does not list yet */
    public function candidatesOf(string $companyId): array;

    /** @throws UnknownParty @throws ContactPersonRefused */
    public function link(string $companyId, string $personId, string $position): PartyPersonSummary;

    /** @throws UnknownParty @throws ContactPersonRefused */
    public function addNew(string $companyId, string $name, string $email, string $position): PartyPersonSummary;
}
```

- `link()` takes one of the candidates only; `addNew()` writes a person with no address of its own and links it. The person becomes the company's primary contact person when it has none yet.
- `ContactPersonRefused` names each field that is wrong (`name`, `email`, `position`, `person`) with its reason (`required`, `too_long`, `email_invalid`, `person_invalid`); nothing is written.
- `candidatesOf()` of a person, or of an unknown id, is an empty list. A write joins the unit of work it is called in, and acts as the person signed in, with the address book's own access rules.

### Finding and creating contacts for incoming mail

`Foresi\Contacts\Contract\ContactsByEmail` matches an e-mail address to the address book for a module that receives mail (Inbox): `byAddress()` returns the contacts that have the address among their e-mails (compared without regard to case), `byDomain()` the companies and sole traders, never persons, with an e-mail of exactly that domain (`sub.example.com` is not `example.com`), and `companiesOfPerson()` the companies a person is linked to, in the order linked, archived ones flagged. Archived contacts are left out of the first two. Unlike `PartyDirectory` it does not read as the person signed in, as mail arrives with nobody signed in; it returns summaries only, and the caller restricts what it shows to whom.

`Foresi\Contacts\Contract\ContactCreation::create(NewContact)` creates a contact for such a module (a person, sole trader or company with its billing address, and an optional registration number, VAT id, e-mail and phone) through the address book's own create, so the same rules, staff check, audit, events and duplicate refusal apply. The address book's refusal reaches the caller unchanged: a missing street is `required` on `street`, a registration number or VAT id the organisation has already is `duplicate` with `existing_ids` in its details.

### Adding a tab to a contact

A module that keeps something of a contact, such as its deals, adds a tab after the contact's own five (Overview, Contact persons, Addresses, Bank accounts, History). It implements `Foresi\Ui\Contract\Slot\SlotProvider` and answers the slot `Foresi\Contacts\Contract\ContactTabs::SLOT` (`party.contact_tabs`), whose context holds `contactId`, with a `SlotItem` whose data holds:

- `key`: the tab's key; the tab opens at `/contacts/<id>?tab=<key>`. A key the address book uses itself is ignored.
- `label`: the tab's name, already translated.
- `href`: the module's own page fragment for the contact.

Lower weights come first. The contact's own tabs take the weights 0 to 50, so a module's tab starts at 100. An unknown `?tab=`, such as the key of a module that is not installed, opens the overview.

The tab's body loads inside the contact detail from `href`, in a lazy Turbo frame with the id `ContactTabs::FRAME` (`contact-tab`). The response holds `<turbo-frame id="contact-tab">` with the body. Links in it open as whole pages unless they name the frame with `data-turbo-frame="contact-tab"`.
