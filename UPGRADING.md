# Upgrading

Install a published release with `composer require assinafy/php-sdk:^3.0`. Remove obsolete
VCS/path repository overrides if they prevent Composer from resolving the Packagist package.
Use the documentation shipped with the installed tag; `main` may include unreleased changes.

## Upgrading to 3.7.1

No changes are required. The User-Agent is `Assinafy-PHP-SDK/v3.7.1`.

## Upgrading to 3.7.0

Existing calls need no changes. If you override resource methods, add the new optional parameters to
`create()` on accounts, signers, fields, tags and teams, and to `documents()->upload()`,
`accounts()->update()` and `signers()->list()`. If you save an
[idempotency key](docs/API_REFERENCE.md#additional-resource-methods) per creation, use a new one for each
object you mean to create.
The User-Agent is `Assinafy-PHP-SDK/v3.7.0`.

## Upgrading to 3.6.0

Existing calls need no changes. If you validate the complete email preference map, allow
`SignerEmailFailed`. If you override resource methods, add the new optional parameters to
`assignments()->create()`, `documents()->estimateCostFromTemplate()` and both
`signerDocuments()` searches, and accept `string|int|null` in `assignments()->resetExpiration()`.
See [signature images](docs/SIGNER_DELIVERY.md#signature-image) before requiring one.
The User-Agent is `Assinafy-PHP-SDK/v3.6.0`.

## Upgrading to 3.5.0

Existing integrations need no changes. On paid plans, pass the same `approvers` and
`allow_handoff` options when estimating and creating an assignment. Filtered approver arrays
keep their order and are sent as lists. Check [the participant’s role](docs/SIGNER_DELIVERY.md#approvals-and-handoffs)
before offering actions. Count signatures using `signer_signed_document`. Approval is a separate event.
The User-Agent is `Assinafy-PHP-SDK/v3.5.0`.

## Upgrading to 3.4.0

Existing calls need no changes. If you validate the complete email preference map, allow
`PlanLimitNear` and `PlanLimitReached`. The [retention methods](docs/API_REFERENCE.md#document-retention)
are optional and require a workspace owner. Installing the SDK leaves your retention policy unchanged.
The User-Agent is `Assinafy-PHP-SDK/v3.4.0`.

## Upgrading to 3.3.0

Use PHP 8.2–8.6 and Guzzle `^7.19.1 || ^8.8.1`. Run
`composer update assinafy/php-sdk guzzlehttp/guzzle --with-all-dependencies` if an older
transport is locked. The User-Agent is `Assinafy-PHP-SDK/v3.3.0`.

Existing calls omit the new options. If you override resource methods, include the new optional
parameters on account updates, signing and [tag operations](docs/API_REFERENCE.md#tags-tagresource).
For a document sent with `require_scroll_to_end`, update custom signing screens to
[check and confirm scrolling](docs/SIGNER_DELIVERY.md#scroll-confirmation).

## Upgrading to 3.2.0

No changes are required. Existing calls keep their signatures and return shapes; new optional
arguments default to the previous requests. `documents()->upload()` takes an optional team ID and
`documents()->delete()` an optional `unassignedOnly` flag. Inputs that 3.1.0 refused locally now
reach the API: Unix-second, zero and empty assignment expirations, a `collect` assignment without
signers, and the `event`/`-event` activity orderings. `copy_receiver_ids` is always sent as a JSON
list. Unreadable `Retry-After` values make `getRetryAfter()` return `null`.

The SDK User-Agent is `Assinafy-PHP-SDK/v3.2.0`.

## Upgrading to 3.0.1

Existing resource calls keep their signatures and return shapes. `signerDocuments()` adds `get()`,
`downloadOriginal()`, `downloadThumbnail()` and `downloadPage()` for signer-code-only document
access. Supplying a signer access code to field validation now suppresses workspace API-key and
OAuth headers as required by the signer route.

Signer create/update and `uploadAndRequestSignatures()` accept nonempty Brazilian local phone
formats for server normalization. Values beginning with `+` still require valid E.164 syntax.
The transport now enforces `Accept: application/json` and the appropriate request `Content-Type`.

Applications that inject the optional third `GuzzleHttpClient` constructor argument must pass a
concrete `GuzzleHttp\Client` with the configured API base URI and no default authentication.
Other `ClientInterface` implementations are rejected because their destination and credential
defaults cannot be validated.

The SDK User-Agent is `Assinafy-PHP-SDK/v3.0.1`.

## Upgrading to 3.0.0

Update the constraint to `^3.0`. The SDK no longer covers user sign-in or credential management:
`auth()` and its `AuthResource` (login, two-factor login, social login and its URL builders,
password change and reset, and API-key creation, reading and revocation) are removed, as are the
`users()` two-factor methods `mfaMethods()`, `startTotpEnrollment()`, `confirmTotpEnrollment()`,
`regenerateRecoveryCodes()` and `removeMfaMethod()`. Authenticate with an API key created in the
Assinafy app, or with a marketplace OAuth access token (`oauth()` and `forBearer()`); users manage
passwords, two-factor methods and keys in the app.

Every other public method keeps its signature, request, return value, exception type and message.
`documents()->cancel()`, `ApiException::getErrorCode()` and four webhook event constants are
additions. These calls return more or accept more than before:

- `tags()->list()` returns every tag, reading each page, instead of only the first page.
- Uploads accept `.doc`, `.docx` and `.odt` as well as `.pdf`; the refusal message for other
  types names all four.
- `signers()->update()` accepts `''` to clear `email`, `whatsapp_phone_number` or
  `government_id`; `webhooks()->updateEndpoint()` accepts `events: []`; tag names are measured
  after whitespace normalization.
- OAuth on a sandbox client defaults the issuer to `https://auth-sandbox.assinafy.com.br`;
  production clients and an explicit `issuer` option are unaffected.
- `DocumentResource::STATUS_READY` is deprecated; compare with `STATUS_CERTIFICATED`, and
  branch on `ApiException::getErrorCode()` rather than on error messages.

The SDK User-Agent is `Assinafy-PHP-SDK/v3.0.0`.

## Upgrading to 2.10.0

Existing public signatures and return shapes are preserved. PHP 8.2–8.6 are supported; PHP has no
LTS designation. Update dependencies with `composer update assinafy/php-sdk --with-all-dependencies`:
Guzzle now requires `^7.17.0 || ^8.6.0`, including the PHP 8.6 promise-state compatibility fix.

Scheduled sends, observers, signer capacities and notification history require the corresponding
routes on your selected API deployment. See [Scheduled sends](docs/SCHEDULED_SENDS.md) and
[Signer delivery](docs/SIGNER_DELIVERY.md) for complete payloads. OAuth needs `documents:write`
even to list scheduled sends; observers are unavailable to marketplace OAuth applications.

Signer updates can explicitly clear contact/government-ID fields with null. Omitted keys retain
their values. `sign_as` is now preserved by assignment normalization and the upload workflow;
its value must be one of `AssignmentResource::SIGNER_CAPACITIES` or null (plain signing).
Email/WhatsApp verification precedes terms acceptance. Set name/government ID on the workspace
signer before assignment creation; `confirmData()` accepts contact information and terms only.
The SDK User-Agent is `Assinafy-PHP-SDK/v2.10.0`.

## Upgrading to 2.9.2

Public method signatures and return shapes are unchanged. Envelope integration tests now fail
permission denials and incomplete or duplicate archive contents. Optional plan restrictions remain
skippable; completed-envelope fixtures need public verification codes on every document.
The SDK User-Agent is `Assinafy-PHP-SDK/v2.9.2`.

## Upgrading to 2.9.1

Existing return shapes and optional-argument defaults are preserved. `documents()->activities()`
returns one page as a direct array; pass page, page size and sort to navigate, or use
`activitiesPage()` for the response envelope with pagination metadata. There is no automatic pagination.
Signer document reads can expand envelope identity, `currentDocument()` can select another assigned
envelope member, and signer searches can filter by envelope. Document thumbnails and page images
accept `artifact: 'certificated'` for signed renders. See [API_REFERENCE.md](docs/API_REFERENCE.md).
The SDK User-Agent is `Assinafy-PHP-SDK/v2.9.1`.

## Upgrading to 2.9.0

Existing calls keep their defaults and return shapes. New `envelopes()` and `embeddedSigning()`
resources support grouped documents and embedded signer sessions. Workspace notification policy,
push preferences, usage and embed origins are documented in [WORKSPACE.md](docs/WORKSPACE.md).

Pass `embedded: true` in an assignment signer to enable iframe signing. Keep embed session and
certified-copy download tokens secret; these are bearer credentials. Public exchanges and downloads
never inherit workspace credentials. See [EMBEDDED_SIGNING.md](docs/EMBEDDED_SIGNING.md) and
[SIGNER_DELIVERY.md](docs/SIGNER_DELIVERY.md).

Webhook secret rotation still replaces the secret immediately by default. Use `keepPrevious: true`
for a 24-hour overlap, and `rotateEndpointSecretWithMetadata()` when you need the expiry timestamp.
The SDK User-Agent is `Assinafy-PHP-SDK/v2.9.0`.

## Upgrading to 2.8.1

Assignment creation, expiration reset, and `uploadAndRequestSignatures()` now accept the production
API's complete expiration forms: an ISO-8601 date-time without an offset is UTC, and a date alone
expires at 23:59 UTC. Existing values with `Z` or an explicit offset remain unchanged.

`DigitalCertificate` signers may use a valid CPF or CNPJ in `government_id`. A CPF uses an e-CPF or
an e-CNPJ naming that person as legal representative; a CNPJ uses an e-CNPJ for that company. Biometric verification remains
CPF-only. The SDK User-Agent is `Assinafy-PHP-SDK/v2.8.1`.

## Upgrading to 2.8.0

`AssinafyClient::contracts()` adds document contract tracking. Existing integrations need no code
change. OAuth connections need `documents:read` for contract reads and `documents:write` for
contract updates, renewals, and terminations. Contract writes may return 403 when the workspace's
plan does not include contract tracking. `users()->notificationPreferences()` now recognizes and
returns the four contract lifecycle email preferences, for a complete 13-key map.

New or changed webhook URLs must use HTTPS. Existing stored HTTP endpoints remain addressable by
`listEndpoints($url)` and `deleteEndpointByUrl($url)`, and `activate()` can re-enable an unchanged
legacy subscription. OAuth applications with `webhooks:write` may call
`rotateEndpointSecret()`; `endpointSecret()` remains unavailable to OAuth tokens.

Persist the complete array returned by `OAuthResource::startAuthorization()`. Callback validation
now rejects a stored transaction without its original `issuer`, and code exchange rejects one
without its original `resource`. `DigitalCertificate` signers require a valid CPF in
`government_id`; A1 and A3 continue to use the same verification method and payload. Template
certificate requests now reach the API and work when the template has no placed signer fields;
templates that derive `collect` return `400`. The SDK
User-Agent is `Assinafy-PHP-SDK/v2.8.0`.

## Upgrading to 2.7.1

`DigitalCertificate` signers now require `AssignmentResource::METHOD_VIRTUAL`. Ordinary
`create()` and `estimateCost()` calls reject `collect`, and template creation/estimation reject
certificate signers because the template endpoint derives `collect` from placed fields without
exposing the method to the SDK. Catch `ValidationException` and read the stable
`getErrors()['code']` value `digital_certificate_requires_virtual_assignment`. The SDK User-Agent
is `Assinafy-PHP-SDK/v2.7.1`.

## Upgrading to 2.7.0

Biometric verification uses `AssignmentResource::VERIFICATION_ID_DOCUMENT_FACE_MATCH_BASIC`.
Create or update the signer's valid CPF first, select Email or WhatsApp notification, and obtain
explicit signer consent before `signerSession()->startIdentityVerification($code, true)`.
Workspace review and evidence methods are on `assignments()`. The upload helper requires an
existing signer ID for this verification method. See the complete flow in README.md.

`listEndpoints()` accepts an optional exact URL; `deleteEndpointByUrl()` deletes that endpoint.
Signed endpoint creation returns the secret in `secret`: OAuth applications must store it then,
because later secret reads are unavailable to them. Applications with `webhooks:write` may rotate
the secret and must persist the replacement immediately.

Pass the issuer exactly as authorization-server metadata publishes it. Authorization transactions
preserve trailing slashes, and callback `iss` must match byte-for-byte. Scope tokens containing
control characters, double quotes, backslashes or non-ASCII characters now raise
`ValidationException`; new valid scope names remain accepted.

Webhook event updates accept sparse PHP arrays and send their values as a JSON array.
`pending_identity_review` now counts as fully signed and reports 100% signing progress; it still
requires account review before the certified artifact is available. The SDK User-Agent is
`Assinafy-PHP-SDK/v2.7.0`.

## Upgrading to 2.6.2

`signerDocuments()->list()` and `search()` require a string signer access code. Use the explicit
`listAsWorkspace()` and `searchAsWorkspace()` methods with workspace API-key or Bearer credentials;
passing `null` no longer switches authentication modes.

## Upgrading to 2.6.0

No application code changes are required. `signers()->create()` gains an optional fourth argument
for the signer's `government_id`, and `assignments()->resetExpiration()` now also accepts `null`
to remove the expiration; existing calls keep working unchanged. The SDK User-Agent is
`Assinafy-PHP-SDK/v2.6.0`.

## Upgrading to 2.5.0

No application code changes are required. Existing `register()`, `get()`, `deactivate()` and
`activate()` calls act on the account's oldest webhook endpoint. To receive signed deliveries,
enable `signing_enabled` on the endpoint, store the secret from `endpointSecret()`, and call
`webhookEvents()->verifySignature()` with the raw body before decoding it. Logins for users with
two-factor authentication return `mfa_token`; complete them with `auth()->verifyMfa()`. The SDK
User-Agent is `Assinafy-PHP-SDK/v2.5.0`.

## Upgrading to 2.4.4

No application code changes are required. The bundled Guzzle 7 stream transport now enforces
TLS 1.2 or newer without ext-curl. Template readiness polling honors a ready or failed response
from its final request. The SDK User-Agent is `Assinafy-PHP-SDK/v2.4.4`.

## Upgrading to 2.4.3

`decline()` and `declineMultiple()` now throw `ValidationException` locally for a decline reason
over 2000 characters, the documented API limit. `waitUntilReady()` returns a document that
becomes ready during the final poll instead of timing out, and readiness comparisons are
case-insensitive. A `Configuration` mixing the public placeholder with a real credential is
rejected. The SDK User-Agent is `Assinafy-PHP-SDK/v2.4.3`.

## Upgrading to 2.4.2

This release contains no code changes; it corrects OAuth documentation. Each refresh returns a
new refresh token valid for a fresh 30 days, and a connection only expires after 30 days without
a refresh. Refresh tokens rotate on every use: persist the replacement before discarding the old
token, and never resend the same refresh token after an ambiguous refresh failure — recover the
connection state first, or ask the user to reconnect. The SDK User-Agent is
`Assinafy-PHP-SDK/v2.4.2`.

## Upgrading to 2.4.1

The SDK's own HTTPS client requires TLS 1.2 or newer; runtimes or servers limited to TLS 1.0/1.1
are refused during the handshake. This matches the API, which already rejects those protocol
versions. Caller-supplied Guzzle clients are unchanged. The SDK User-Agent is
`Assinafy-PHP-SDK/v2.4.1`.

## Upgrading to 2.4.0

This release adds the `OAuthResource::SCOPE_WEBHOOKS_WRITE` scope constant for marketplace
authorization requests. No existing call changes shape. The SDK User-Agent is
`Assinafy-PHP-SDK/v2.4.0`.

## Upgrading to 2.3.0

`estimateCost()` now throws `ValidationException` locally for a signer-less estimate in either
method mode, where callers previously received an upstream `ApiException` 400 (`Pelo menos um
signatarios precisa ser informado.`). Catch `ValidationException`, or validate the signer list
before calling. Collect estimates still also require entries. The SDK User-Agent is
`Assinafy-PHP-SDK/v2.3.0`.

## Upgrading to 2.2.0

This release is additive; no existing call changes shape. Marketplace OAuth is now a first-class
resource, so replace hand-rolled transport calls with `AssinafyClient::oauth($clientId,
$clientSecret)`:

```php
$oauth = AssinafyClient::forAuth()->oauth($clientId, $clientSecret);
$start = $oauth->startAuthorization($redirectUri, [OAuthResource::SCOPE_DOCUMENTS_READ]);
$tokens = $oauth->exchangeCode($oauth->handleCallback($_GET, $start), $start);
```

`startAuthorization()` replaces manual PKCE and state generation, and `handleCallback()` replaces
the manual `state`/`iss` checks — it requires `iss` to be present and to match, where a hand-rolled
check may have tolerated its absence. `exchangeCode()`, `refresh()` and `revoke()` send the same
form-encoded bodies as before, so a working integration keeps working; `userinfo()` replaces the
explicit Bearer header. Token responses remain flat JSON.

Unlike every other accessor, `oauth()` is not cached: it returns a new resource per call so a
rotated client secret is never served from a stale instance. Application-owned concerns are
unchanged — the SDK still stores no tokens, holds no refresh lock, and renews nothing
automatically. The SDK User-Agent is `Assinafy-PHP-SDK/v2.2.0`.

## Upgrading to 2.1.4

The transport rejects an injected concrete Guzzle client with a default `auth` option. Supply
workspace authentication through `Configuration`; supply explicit per-request Bearer headers only
where the operation supports them. Default `Authorization` and `X-Api-Key` headers remain rejected.

Transport exception causes expose the exception class and numeric code without retaining the
original Guzzle exception/request, including when PHP records exception arguments. Code inspecting
`getPrevious()` must not expect a Guzzle request object. `LogRedactor` also masks keys named `code`
and `code_verifier` for OAuth credentials. The SDK User-Agent is `Assinafy-PHP-SDK/v2.1.4`.

`estimateResendCost()` returns `total`, `breakdown`, `credit_balance`, and
`has_sufficient_credits`. Update resend guards to use that credit flag; assignment creation
estimates continue to use `has_sufficient_resources`. Source archives omit local configuration,
environment files, and installed dependencies.

No resource method was removed. Marketplace OAuth integration uses the existing public HTTP
transport and `forBearer()`; see [docs/OAUTH.md](docs/OAUTH.md) for the full lifecycle.
GitHub CI does not run sandbox tests. Live tests remain explicit local commands.

## Runtime and transport requirements

Use PHP 8.2 or later with `json`, `mbstring`, Composer 2 and valid TLS trust roots. The supported
matrix covers PHP 8.2–8.6. Guzzle `^7.17.0 || ^8.6.0` is a runtime dependency.

Remote base URLs require HTTPS. Only `localhost`, `*.localhost`, `127.0.0.1`, and `::1` allow HTTP
for local development. Base URLs cannot contain credentials, queries or fragments. Timeouts must
be positive integers. Injected Guzzle base URIs must match the configured API base, including its
trailing slash; direct transport requests use relative paths beneath that base.

Custom `HttpClientInterface` implementations must support these signatures:

```php
use Assinafy\SDK\Http\Response;

interface HttpClientInterface
{
    public function get(string $uri, array $params = [], array $headers = []): Response;
    public function post(string $uri, ?array $data = null, array $headers = [], array $query = []): Response;
    public function put(string $uri, ?array $data = null, array $headers = [], array $query = []): Response;
    public function patch(string $uri, ?array $data = null, array $headers = [], array $query = []): Response;
    public function delete(string $uri, array $headers = [], array $query = [], array $data = []): Response;
    public function uploadFile(string $uri, string $filePath, array $data = [], array $headers = []): Response;
    public function postRaw(string $uri, string $body, string $contentType, array $query = [], array $headers = []): Response;
}
```

For POST/PUT/PATCH, `null` omits the body and an explicit array, including `[]`, sends JSON.
DELETE omits an empty body. Send `Assinafy-PHP-SDK/v{Configuration::SDK_VERSION}` on every request,
including public, signer, multipart and binary calls. The bundled transport disables redirects,
validates successful JSON/envelopes, and raises `ApiException` for unsuccessful envelope statuses
as well as unsuccessful HTTP statuses. Invalid response structure raises `NetworkException`.

Review method-signature compatibility if extending resource classes. Prefer composing resources
in application services rather than overriding their behavior.

## Configuration and authentication

`Configuration` takes `(apiKey, accountId, baseUrl, timeout, connectTimeout, accessToken)`.
Remove positional `webhookSecret` arguments from `Configuration` and `AssinafyClient::create()`;
`getWebhookSecret()` is unavailable. The legacy `webhook_secret` array key is accepted and ignored.
Supply an API key or a global Bearer token, never both.

Authenticate with an API key created in the Assinafy app, or with a marketplace OAuth access token
through `AssinafyClient::forBearer($token, $accountId)`. Use `AssinafyClient::forAuth()` for the
credential-free signer, public document, embed exchange and OAuth routes. Nullable per-call token
arguments fall back to the configured API key or global Bearer credential. Do not log tokens.

## Webhook handling

Use `$client->webhookEvents()` and `Support\WebhookEventParser`. Remove calls to
`webhookVerifier()` and `WebhookVerifier::verify()`. Enable signing on the endpoint and call
`webhookEvents()->verifySignature()` with the raw body and its `whsec_` secret before parsing.
`extractEvent()` decodes the envelope, `getEventType()` reads `event`, `getEventData()` reads
`object`, `getEventPayload()` reads `payload`, and `getAccountId()` reads `account_id`.

```php
$payload = file_get_contents('php://input');
$parser = $client->webhookEvents();
if (!is_string($payload) || !$parser->verifySignature($payload, getallheaders(), $endpointSecret)) {
    http_response_code(401);
    exit;
}
$event = $parser->extractEvent($payload);
if ($event === null) {
    http_response_code(400);
    exit;
}
$entity = $parser->getEventData($event);
// Deduplicate the event and re-fetch the referenced entity before consequential work.
http_response_code(200);
```

Use HTTPS, an unguessable endpoint path, request limits and idempotent processing. Registration
requires URL, email, events and `is_active`; the legacy methods update the account's oldest endpoint.
Accounts can have one endpoint, or up to three on paid plans. Use `listEndpoints()`, `createEndpoint()`,
`getEndpoint()`, `updateEndpoint()` and `deleteEndpoint()` to manage them independently.
Use `deactivate()` to stop the oldest endpoint's delivery and `activate()` to resume it.
A new workspace can return a subscription object with an empty URL; `get()` returns null only for empty/null response data.

## Document and signer behavior

- Read native `id` fields. Paginated list methods retain the envelope and add `pagination` from
  response headers. Use `pagination.page_count` and `pagination.total_count`; do not read `meta`.
  Unpaginated tags, fields and catalogs return direct arrays. Document `activities()` returns one
  page as a direct array; `activitiesPage()` retains pagination metadata.
- Upload readable PDFs up to 25 MB with valid header/EOF markers. Rename before signing starts.
  `waitUntilReady()` waits for preparation; `isFullySigned()` recognizes `ready`, `certificating`
  and `certificated`. Final artifact availability may lag signature completion.
- Assignments use `signers: [{id, verification_method, notification_methods, step}]`.
  Cost estimates do not require signer IDs. Ordinary assignments accept at most one notification
  method, matching Email/Whatsapp verification; omitted sides are inferred. Empty notification
  arrays are preserved. Template signer arrays retain their own deployed behavior.
- Provide explicit international phone prefixes, such as `+12025550123`. Local/ambiguous numbers
  raise `ValidationException`. Reusing an email match does not update the stored name or phone.
- Signer updates accept `government_id`. Responses may omit or mask the identifier. Updating a
  verified channel on an in-flight assignment may be rejected; changing an unverified channel can
  rotate its codes, requiring invitation resend.
- DigitalCertificate assignments require the account feature, a valid CPF or CNPJ and an isolated signing
  step. Use `pades` only for certificate-signed documents. The ordinary signer-session sign method
  does not implement certificate completion.
- Public send-token uses `{recipient, channel: 'email'}` for a signer already assigned to the
  document. Its result contains the public document projection, channel and recipient.
- Signer methods send `signer-access-code` as a query parameter. Update custom transport assertions
  accordingly. Signing URL paths do not expose that code; obtain it through the signer's channel.
- `confirmData()` forwards `has_accepted_terms`; for certificate signers confirm identity and terms
  before loading the current document. Virtual signing uses `[]`; collect uses field-value arrays.
- API-created templates initially have an Editor role. Configure signing roles in the web app
  before generating documents. Template management remains available outside OpenAPI.

## Validation

Run `composer check` for the development gate. Run the live integration suite explicitly with
sandbox environment credentials and the required opt-in switches. See [README.md](README.md) for
commands, cleanup behavior and the extra credentials needed for signer, user-account and OAuth flows.
