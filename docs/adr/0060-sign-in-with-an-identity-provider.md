# 60. Sign in with an identity provider

* Status: accepted
* Date: 2026-12-15, amended 2026-12-16 (accounts without a password)
* Amends: [People and access](../people.md) (sign-in, Profile > Security, Settings)

## Context and problem statement

Firms that already sign in to Google Workspace or Microsoft 365 want to sign in to Foresi with the same account, without one more password. Their administrator can then turn off a person's access in one place. Foresi signs people in with a password, a code from an authenticator app and passkeys (ADR 0059); it has no way to trust another system's sign-in.

OpenID Connect is how Google, Microsoft Entra ID, Okta, Keycloak and Auth0 tell a site who signed in. The site, the client, sends the person to the provider and gets back an ID token: a JWT, signed by the provider, that names the issuer, the person's subject identifier at that issuer, the client it was issued to and when it expires.

## Decision drivers

* An account at a provider never takes over a person by their e-mail address. An address can be reused, renamed, or claimed at a provider that does not check it (the "nOAuth" class of takeovers on Entra ID).
* The instance's owner decides which providers are offered. Nobody signs in through a provider they did not set up.
* The same checks of the ID token as the specification asks of a client, with the part a library leaves to its caller written in Foresi.
* One way in does not weaken another: a person with an authenticator app still enters its code.
* Nothing new in the API or MCP. OAuth authorization signs in through the same session firewall, so MCP clients get providers without change.

## Considered options

* A. OpenID Connect, with Google and Microsoft as presets of the generic client, accounts linked by each person (chosen)
* B. SAML 2.0
* C. A bundle that signs in with OAuth 2.0 providers (`knpuniversity/oauth2-client-bundle` with per-provider clients)

## Decision outcome

Chosen option A. SAML (B) is XML signatures, metadata exchange and a larger attack surface, for providers that all speak OpenID Connect as well. C brings one client per provider, most of them OAuth 2.0 without the ID token, and reads the person from a profile endpoint instead of a signed token.

### Providers

An owner sets up providers under **Settings > Sign-in providers**, at most 10:

* **Google**: the issuer `https://accounts.google.com`.
* **Microsoft**: Entra ID for one directory, named by its tenant ID or one of its domains. The shared `common`, `organizations` and `consumers` endpoints are refused, since their tokens name the person's own directory as issuer and any Microsoft account could answer.
* **Other OpenID Connect provider**: named by its issuer, an https address.

Each has a name for its button, a client ID and a client secret. The secret is sealed with `MAIL_SECRET_KEYS` and never shown again; without a key the provider cannot be added. Foresi reads the provider's configuration by OpenID Connect Discovery when it is added. The issuer that configuration names is kept, must be an https address on the host the configuration came from and cannot hold a template such as `{tenantid}`. An issuer is set up once. The issuer of a provider cannot be changed afterwards: links are made under it, and another issuer is another provider.

A provider can be turned off; it then leaves the sign-in page and signs no one in, while its links stay. Removing a provider removes every link made through it, and is refused while it is the only way in of someone without a password (see below).

The single redirect URI is `DEFAULT_URI` followed by `/login/provider/callback`, never built from the request's `Host` header, and the owner registers it at the provider.

### Links

A person links an account under **Profile > Linked accounts**: they confirm it is them (`RequiresReauthentication`), sign in at the provider, and come back with the account linked. A link keeps the issuer and the subject (`sub`), and for Microsoft the tenant (`tid`), plus the e-mail address the token named at the time, only to show it. A link is found by issuer and subject alone; the e-mail address never finds or makes one. One account links to one person, and a person links one account per provider. Linking and unlinking send the person a notice by e-mail, like a passkey.

### Invitations

An invited person without an account may choose **Continue with** a provider on the invitation's page instead of a password. The trip is the same, with the invitation's token kept in the attempt; the invitation must still be open, for an address without an account, both when the person leaves and when the provider answers. The provider's answer must name an account linked to no one. Back from the provider, the account, its membership and the link are made in one transaction, and the person is signed in as the provider would sign them in, with no password step (amended on 2026-12-16, see [Accounts without a password](#accounts-without-a-password)). The account has the name the provider gave, else the invitation's.

The new account has the invited address, never the provider's. No just-in-time accounts are made: a provider's account never makes a person that was not invited.

### The provider's multi-factor sign-in

Each provider has a switch, **Trust the provider's multi-factor sign-in**, off by default. Off, a person with an authenticator app enters its code after the provider, and `APP_REQUIRE_2FA` sends a person without one to set it up, as after a password. On, a sign-in whose ID token lists `mfa`, `otp`, `hwk` or `swk` among its authentication methods (`amr`, RFC 8176) is a session token that the two-factor bundle does not list (`ProviderMfaToken`), like a passkey's: no code is asked, and the enrolment `APP_REQUIRE_2FA` asks for is not either. Without those methods, Foresi asks for its own second factor as when the switch is off. Google seldom sends `amr`, so there the switch mostly changes nothing. Microsoft Entra ID sends `mfa` after its own multi-factor sign-in.

The switch trusts what the provider says about itself: one weak policy at the provider then decides the second factor here, so it is for providers the firm runs, and it is off until the owner turns it on.

### The flow

* The sign-in page shows a button for each provider that is on. It is a link (`GET /login/provider/{id}`), not a form: a form that redirects to another site is blocked by the content security policy's `form-action 'self'`.
* The authorization request asks for `response_type=code` and the scope `openid email profile`, with PKCE (`S256`), `state` and `nonce`, each 32 random bytes. The attempt is kept in the session for at most 10 minutes and is taken out when the answer arrives, whatever the result, so an answer is used once.
* At the callback, the `state` must be the attempt's (compared in constant time). An answer that names its issuer (RFC 9207 `iss`) must name the provider's; one that does not, while the provider says it always does, is refused.
* The code is exchanged at the token endpoint with the PKCE verifier and `client_secret_basic`. The ID token's signature is checked against the provider's published keys, then its issuer, audience, expiry and issue time. The nonce must be the attempt's and present: the library checks it only when the token carries one. When the token names several audiences, `azp` must be this client. An unsigned token (`alg: none`) is refused.
* The issuer of the token must be the provider's. The link is then found by issuer and subject, through that provider, and for Microsoft in the same tenant.

The sign-in is an authenticator of the session firewall `main` beside the password and passkeys, under its login throttle. Its token is the default one, which the two-factor bundle lists, so a person with an authenticator app enters its code after the provider, and `APP_REQUIRE_2FA` applies as after a password; unless the provider's multi-factor sign-in is trusted and was used (see above). Once complete, it counts as confirming it is them for the next 15 minutes, as a sign-in with the password does.

### Accounts without a password

Decided on 2026-12-16. An account made through an invitation at a provider has no password (`password_hash` is null). A password is a second secret the person never asked for, and "Forgot password" now gives everyone a way back in, so the account no longer needs one as a reserve. Such a person signs in at the provider or with a passkey; a password sign-in never matches an account without one.

* **A first password.** Under **Profile > Password** the person sets one without a current password, behind the "Confirm it's you" prompt. Someone with an authenticator app confirms with its code. Someone without a password and without an app confirms by signing in again at a provider their account is linked to, which opens the same 15-minute window as a sign-in; the prompt says so and offers a button per provider. With no provider that is on, they sign out and in again with a passkey. "Forgot password" sets a first password too, as a reset does for anyone.
* **The last way in stays.** For a person without a password, their ways in are their passkeys and their accounts at providers that are on. Unlinking the last such account, or removing the last passkey, is refused (`last_way_in`): they set a password first. Removing a provider that is someone's only way in is refused for the owner too (`only_way_in`).
* **Turning a provider off stays allowed.** It is how an owner stops a provider at once, so it cannot wait for every person to set a password. The confirmation names how many people sign in only through it, and who, and says they will need "Forgot password" to set a first password; `POST /api/v1/sign-in-providers/{providerId}/disable` and the tool `foresi_disable_sign_in_provider` return them as `affected_people`. Turning it on again lets them back in.
* **The migration.** It makes `password_hash` nullable. Reverting it gives every account without a password the value `!`, which is no hash any password matches, before the column is made required again.

### Network

Every request to a provider is sent without following redirects, within 5 seconds, and never to a private or local address, so a provider's address cannot reach inside the instance's network. An installation whose provider runs on its own network allows that with the parameter `app.sign_in_providers.allow_private_hosts`. The configuration and the keys are cached for an hour; a token signed with a key not yet cached reloads the keys once.

### Data

* `sign_in_provider`: `id`, `name`, `kind`, `discovery_url`, `issuer` (unique), `client_id`, `client_secret_sealed`, `enabled`, `trusts_provider_mfa` (false by default), `created_at`.
* `external_identity`: `id`, `user_id`, `provider_id`, `issuer`, `subject` (unique with the issuer), `tenant_id`, `email_at_link`, `linked_at`, `last_used_at`. Like `passkey`, it has no foreign key to `app_user`, since a person is never deleted.

The audit records both with the actor, except the sealed secret and the time a link was last used. The subject and the e-mail address are personal data (ADR 0058).

### Library

`facile-it/php-openid-client` 1.1 (MIT), checked before it was chosen:

* It installs on PHP 8.4 and Symfony 7.4 through the PSR-18 client of `symfony/http-client`, without conflicts, and `composer audit` reports nothing.
* A test against a provider played in memory showed it refuses a wrong issuer, audience or nonce, an expired token and `alg: none`, and reloads the keys for an unknown key id.
* It does not compare `state`, check RFC 9207 `iss`, require a nonce it was not given, or check `azp`. Foresi does those.
* Its default client authentication factory loads deprecated classes of `web-token`; Foresi gives it `client_secret_basic` only.
* It brings `web-token/jwt-library` 4, `facile-it/php-jose-verifier` and `nyholm/psr7`.

| Library | Notes |
| --- | --- |
| `facile-it/php-openid-client` 1.1 (chosen) | Discovery, PKCE, ID token checks with key rotation; Foresi keeps the flow and its own checks. |
| `jumbojett/openid-connect-php` | Keeps its state in `$_SESSION` and redirects by itself, which the firewall and the session of Symfony cannot hold. |
| A client of Foresi's own on `firebase/php-jwt` | Possible with the key sets of ADR 0053, but discovery, key rotation and the claim checks would be Foresi's to keep correct. |

### Consequences

* Good: people sign in with the account they already use for work, and losing it at the provider ends their way in through it.
* Good: no account is ever matched by e-mail; a provider's sign-in reaches only a person who linked that account.
* Good: OAuth and MCP sign-ins get providers without change.
* Bad: a dependency with its own dependencies, used only in Identity's infrastructure.
* Bad: the redirect URI follows `DEFAULT_URI`; an instance that changes its address registers the new one at each provider.
* Good: an account made through an invitation at a provider has no password nobody asked for; "Forgot password" or the profile sets one when the person wants it.
* Bad: while a provider is off, the people who sign in only through it need "Forgot password", and so a mailbox, to get back in.
* Bad: a trusted provider's word decides the second factor for its sign-ins.

## Pros and cons of the other options

### B. SAML 2.0

* Good: some enterprise providers offer it first.
* Bad: XML signature wrapping and metadata exchange; every provider Foresi targets speaks OpenID Connect.

### C. An OAuth 2.0 bundle

* Good: many ready clients.
* Bad: the person is read from a profile endpoint, not from a signed token, and each provider is its own client.

## Sources

* OpenID Connect Core 1.0: https://openid.net/specs/openid-connect-core-1_0.html
* OpenID Connect Discovery 1.0: https://openid.net/specs/openid-connect-discovery-1_0.html
* RFC 7636, PKCE: https://www.rfc-editor.org/rfc/rfc7636
* RFC 9207, issuer identification: https://www.rfc-editor.org/rfc/rfc9207
* RFC 9700, OAuth 2.0 security best current practice: https://www.rfc-editor.org/rfc/rfc9700
* OWASP ASVS 5.0, V10 OAuth and OIDC: https://github.com/OWASP/ASVS/tree/v5.0.0/5.0/en
* Microsoft identity platform, claims to use for authorization: https://learn.microsoft.com/entra/identity-platform/claims-validation
* `facile-it/php-openid-client`: https://github.com/facile-it/php-openid-client
