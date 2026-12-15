# 59. Sign in with a passkey

* Status: accepted
* Date: 2026-12-14
* Amends: [People and access](../people.md) (sign-in, Profile > Security)

## Context and problem statement

A person signs in with a password and, on most instances, a code from an authenticator app (TOTP). Both can be phished: a fake sign-in page asks for the password and the code and replays them within the code's 30 seconds. NIST SP 800-63B rev 4 (2.2.2) asks that sign-in at AAL2 offer at least one phishing-resistant option, and Foresi had none.

A passkey is a WebAuthn credential bound to the instance's host: the browser signs a challenge only for that host, so a fake page gets nothing it can replay. With user verification (a fingerprint, face or device PIN) the device is something the person has and the verification is something they are or know, which is two factors in one step.

## Decision drivers

* One phishing-resistant way to sign in, offered beside the password and never replacing it (no forgot-password flow exists, so the password stays the way back in).
* Every sign-in path enforces the same controls (ASVS 5.0 V6.3.4): a passkey sign-in is as strong as password + code, or stronger.
* The protocol stays visible in Foresi's code, as with OAuth (ADR 0036, 0053); the cryptography comes from a maintained library.
* Nothing new in the API or MCP: OAuth authorization signs in through the same session firewall, so MCP clients get passkeys without change.

## Considered options

* A. A passkey is a complete sign-in, with user verification required (chosen)
* B. A passkey only as a second factor after the password, next to TOTP
* C. Both

## Decision outcome

Chosen option A, as GitHub and GitLab do. B keeps the password in every sign-in, which is the part that is phished; C adds screens for little gain, since a person who has a passkey uses A.

### Ceremonies

* The relying party ID is the host of `DEFAULT_URI`, the instance's own address, and the only accepted origin is `DEFAULT_URI`'s scheme, host and port. Neither is taken from the request's `Host` header. Each customer has their own host, so a passkey never works on another instance. `http` is accepted only for `localhost`, for development and the browser tests; browsers allow passkeys on no other plain-http address either.
* Registration asks for a discoverable credential (`residentKey: required`), `userVerification: required` and attestation `none` (public-facing use needs no attestation, NIST SP 800-63B Appendix B). The algorithms offered are ES256 (Apple, Google, security keys) and RS256 (Windows Hello). The person's existing passkeys are listed in `excludeCredentials`, so one authenticator is not registered twice.
* Sign-in leaves `allowCredentials` empty: the browser offers the person's passkeys for this host, and the person picks one without typing an address. The page also asks with `mediation: "conditional"`, so a browser that supports it offers passkeys in the e-mail field's autofill (W3C WebAuthn Level 3, `autocomplete="username webauthn"`).
* Each challenge is 32 random bytes kept in the session for one ceremony, at most 5 minutes; it is removed when the response arrives, whatever the result, so an answer is used once.
* The user verification flag must be set on every registration and every sign-in. Without it the response is refused.
* The user handle is 32 random bytes kept on the person (`app_user.webauthn_user_handle`), created with the first passkey. It is neither the e-mail nor the user's id, so an authenticator holds nothing that names the person (WebAuthn 14.6.1).
* A signature counter that does not grow, where the authenticator keeps one, is logged and shown on the passkey, not refused (OWASP Passkey Security Cheat Sheet: a risk signal). Synced passkeys report 0, which is not a regression.

### Sign-in

A passkey authenticator in the session firewall `main` takes the response at `POST /login/passkey`. It finds the passkey by its credential id, checks that the user handle in the response is that person's, verifies the signature against the stored public key and the challenge of this session, and signs the person in. The login throttle of the firewall (5 a minute) applies to it as to the password.

The token it creates is a class of its own, which the two-factor bundle does not list among the tokens that need a code: a passkey with user verification is already two factors. The sign-in counts as a fresh confirmation for pages that ask the person to confirm it is them, as a password and code sign-in does. The check of breached passwords at sign-in runs only after a sign-in with a password, since no password was given.

With `APP_REQUIRE_2FA`, a person still needs an authenticator app: the password, which stays, would otherwise be a single factor. A person signs in with a passkey after enrolling the app, never instead of it.

### Managing passkeys

Profile > Passkeys lists a person's passkeys with their names, when each was added and last used, and whether it is synced. A person has at most 10. Adding and removing one asks the person to confirm it is them (`RequiresReauthentication`) and sends a notice by e-mail; renaming does not. The audit records each passkey's creation, change and removal with the actor, like any entity.

### Data

`passkey`: `id`, `user_id`, `credential_id` (base64url, unique), `public_key` (COSE, base64url), `sign_count`, `transports`, `aaguid`, `backup_eligible`, `backup_state`, `name`, `created_at`, `last_used_at`, `sign_count_regressed_at`. Like `api_token`, it has no foreign key to `app_user`, since a person is never deleted.

### Library

`web-auth/webauthn-lib` 5.3 (MIT), the library only, without its Symfony bundle:

| Library | Notes |
| --- | --- |
| `web-auth/webauthn-lib` 5.3 (chosen) | Maintained, about 44 million installs, Symfony 6.4 to 8, the same author as `web-token`. Foresi builds the options and calls the validators itself. |
| `web-auth/webauthn-symfony-bundle` 5.3 | Brings its own routes, firewall factory and storage beside the two-factor bundle and the `main` firewall, and hides the ceremony. |
| `lbuchs/webauthn` 2.2 | Fewer releases (last July 2024), no Level 3 features. |

### Consequences

* Good: a phishing-resistant sign-in in one step, without typing anything, on every browser that supports passkeys.
* Good: OAuth and MCP sign-ins get it without change.
* Bad: a dependency with its own dependencies (CBOR, COSE, a PKI framework). It is used only in Identity's infrastructure.
* Bad: passkeys follow `DEFAULT_URI`. An instance that changes its address loses its passkeys, and an instance reached under another name cannot use them. Related origins wait for sign-in across instances.

## Pros and cons of the other options

### B. A passkey as a second factor

* Good: less work with the two-factor bundle.
* Bad: the password is still typed and phished on every sign-in.

### C. Both

* Good: a person without a platform authenticator could use a security key after the password.
* Bad: more screens; a security key works as a complete sign-in under A too.

## Sources

* W3C Web Authentication Level 3: https://www.w3.org/TR/webauthn-3/
* NIST SP 800-63B rev 4: https://pages.nist.gov/800-63-4/sp800-63b.html
* OWASP Passkey Security Cheat Sheet: https://cheatsheetseries.owasp.org/cheatsheets/Passkey_Security_Cheat_Sheet.html
* OWASP ASVS 5.0: https://github.com/OWASP/ASVS/tree/v5.0.0/5.0/en
* Passkey autofill: https://web.dev/articles/passkey-form-autofill
* GitHub passkeys: https://github.blog/news-insights/product-news/passkeys-are-generally-available/
* GitLab passkeys: https://docs.gitlab.com/auth/passkeys
* `web-auth/webauthn-lib`: https://github.com/web-auth/webauthn-lib
