# 53. private_key_jwt for OAuth clients with a metadata document

* Status: accepted
* Date: 2026-12-04
* Amends: [ADR 0036](0036-oauth-for-mcp.md) ("public clients only")

## Context and problem statement

ADR 0036 accepts only public OAuth clients: a client ID metadata document (CIMD) whose `token_endpoint_auth_method` is anything but `none` is refused before the person signs in. Claude connects that way. ChatGPT does not: its production CIMD (`https://chatgpt.com/oauth/BpZIpxL-aggt/client.json`, read on 2026-12-04) says

```json
{
  "token_endpoint_auth_method": "private_key_jwt",
  "token_endpoint_auth_methods_supported": ["none", "private_key_jwt"],
  "token_endpoint_auth_signing_alg": "RS256",
  "jwks_uri": "https://chatgpt.com/oauth/jwks.json"
}
```

and its JWK Set holds one RSA key with a `kid` and `"alg": "RS256"`. OpenAI's guide says ChatGPT signs its token requests server-side with a managed private key, and that the authorization server verifies the assertion against the JWKS of the CIMD. When the singular `token_endpoint_auth_method` is among the methods the server publishes, ChatGPT uses it.

So Foresi cannot be connected from ChatGPT over CIMD. It could treat ChatGPT as a public client, since `none` is in its plural list, but then the token endpoint would not know that a request comes from ChatGPT at all.

## Decision drivers

* ChatGPT connects to `/mcp` with OAuth, the same way Claude does.
* A client that says it signs its token requests is held to it: a stolen code or refresh token alone is not enough.
* No client secret is ever stored (ADR 0036).
* The security-critical code stays small and is tested on every failure path; the signature check itself comes from a maintained library.

## Considered options

* A. Accept `private_key_jwt` for CIMD clients and verify the assertion (chosen)
* B. Treat ChatGPT as a public client (`none` is in its list)
* C. Make ChatGPT use dynamic client registration

## Decision outcome

Chosen option A.

### Clients

* A CIMD may say `token_endpoint_auth_method` `none` (or nothing) or `private_key_jwt`. Any other method, and any `client_secret`, is still refused.
* A `private_key_jwt` client publishes its keys at a `jwks_uri` (an https URL with a path) or in `jwks`, exactly one of the two (RFC 7591, 2). It may name `token_endpoint_auth_signing_alg`; then only that algorithm is accepted.
* How the client authenticates is kept on the client (`oauth_client.token_endpoint_auth_method`) and read again with the document, once a day. A document that turns public drops its keys.
* Dynamic client registration stays public-only. OpenAI's guide uses DCR only when CIMD is not offered or the plugin builder chooses it, and ChatGPT's DCR clients are public; there is no data that ChatGPT needs `private_key_jwt` there.

### Token endpoint

A `private_key_jwt` client sends `client_assertion_type=urn:ietf:params:oauth:client-assertion-type:jwt-bearer` and `client_assertion`, on the code exchange and on every refresh; PKCE stays mandatory. The assertion is accepted only when:

* its header `alg` is one of `RS256`, `RS384`, `RS512`, `PS256`, `ES256`, `ES384`, `EdDSA` (asymmetric only; a client has no shared secret), and the client's `token_endpoint_auth_signing_alg` when it named one;
* its signature verifies with the key of the client's JWK Set that has its `kid` (or the only signing key when it names none). The key must be RSA, EC or OKP, for signing, and its own `alg`, when given, must be the header's;
* `iss` and `sub` are both the `client_id` (RFC 7523, 3);
* `aud` is the issuer or the token endpoint (OAuth 2.1 and `draft-ietf-oauth-rfc7523bis` recommend the issuer);
* `exp` is present (whole seconds, as is `iat`), not past, and at most an hour ahead; `iat`, when present, is within the last hour; `nbf`, when present, is reached. The clocks may differ by 60 seconds;
* its `jti` was never accepted for this client. Accepted jtis are kept in `oauth_client_assertion` until the assertion expires, with an insert that only one request can win.

Any failure is `invalid_client` with HTTP 401 and a description of what failed. A public client that sends an assertion is refused too: a client uses one method (RFC 7591, 2). A request with an assertion may leave out `client_id`; the `sub` of the assertion names the client, and is then checked like any other.

The JWK Set is read the way the metadata document is (ADR 0036): `https` on public addresses only, no redirects, 5 seconds, at most 20 kB (a few RSA keys of 4096 bits). It is kept on the client for a day. An assertion signed with a `kid` Foresi does not know makes it read the set again, but not more often than every 5 minutes, so a client can rotate its keys and a stranger cannot make Foresi fetch on every request.

`/.well-known/oauth-authorization-server` publishes `token_endpoint_auth_methods_supported: ["none", "private_key_jwt"]` and `token_endpoint_auth_signing_alg_values_supported`.

### Library

The signature check uses `firebase/php-jwt` (7.2, BSD-3-Clause), only in the Identity infrastructure:

| Library | JWK Set | Dependencies | Notes |
| --- | --- | --- | --- |
| `firebase/php-jwt` 7.2 (chosen) | yes (`JWK::parseKey`) | none | Maintained by Google, release 2026-11-17. RS, PS256, ES, EdDSA. |
| `web-token/jwt-library` 4.3 | yes | `spomky-labs/pki-framework`, `web-token/jwt-rsa15`, `web-token/jwt-unsecured` | The full JOSE framework; pulls in the `none` algorithm and RSA1_5 packages Foresi never wants. |
| `lcobucci/jwt` 5.6 | no | none | Already installed through `scheb/2fa-trusted-device`, but it reads PEM keys only: we would convert JWKs to PEM ourselves, which is the code this decision wants to avoid. |

The library takes the algorithm from the header only after Foresi has checked it against its list, and the key is a `Key` bound to that algorithm, so a token cannot switch to a weaker check (the algorithm confusion of CVE-2021-46743 does not apply).

### Consequences

* Good: ChatGPT connects over CIMD, and Foresi knows a token request comes from the holder of ChatGPT's key.
* Good: a client that rotates its key keeps working without a person doing anything.
* Bad: more security-critical code, and one dependency. The claims are checked by Foresi itself and every refusal has a test.
* Bad: the token endpoint may reach the internet for a JWK Set. It does so at most once a day per client, and once per 5 minutes for an unknown key.

## Pros and cons of the other options

### B. Treat ChatGPT as a public client

* Good: no new code; OpenAI's guide says a server may use any method in the intersection.
* Bad: the client says it authenticates with a key, and the server would ignore it. Rejected by the product owner.

### C. Dynamic client registration

* Good: works today.
* Bad: ChatGPT chooses CIMD when the server offers it; a plugin builder would have to switch, and every connection would register another client.

## Sources

* OpenAI, plugin authentication: https://developers.openai.com/plugins/build/auth
* Auth0 community, ChatGPT's CIMD and private_key_jwt: https://community.auth0.com/t/auth0-cimd-registration-appears-incompatible-with-the-current-chatgpt-client-id-metadata-document/203817
* MCP SEP-3149, CIMD authentication methods (referenced by OpenAI)
* RFC 7523 (JWT client authentication), RFC 7591 (2, client metadata), RFC 7517 (JWK), OAuth 2.1 draft (2.4.1)
* `draft-ietf-oauth-rfc7523bis`, audience of client assertions: https://datatracker.ietf.org/doc/draft-ietf-oauth-rfc7523bis/
* `firebase/php-jwt`: https://github.com/firebase/php-jwt; `web-token/jwt-framework`: https://github.com/web-token/jwt-framework; `lcobucci/jwt`: https://github.com/lcobucci/jwt
