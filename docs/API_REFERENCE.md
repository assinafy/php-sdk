# Assinafy PHP SDK API reference

This reference maps every public resource method in this SDK to the Assinafy API contract:

- <https://api.assinafy.com.br/v1/docs>
- <https://api.assinafy.com.br/v1/docs/openapi.json>

This reference describes SDK version 3.7.1. Install published releases with
`composer require assinafy/php-sdk` and use the documentation shipped with the selected tag.
See [INSTALLATION.md](INSTALLATION.md) for setup.

The resource tables and focused references cover the production API operations, including
[marketplace OAuth](#marketplace-oauth-oauthresource), [envelopes](ENVELOPES.md),
[embedded signing](EMBEDDED_SIGNING.md), [workspace settings](WORKSPACE.md), and
[signer delivery](SIGNER_DELIVERY.md) and [scheduled sends](SCHEDULED_SENDS.md). Working template-management routes outside
OpenAPI remain available.

Production: `https://api.assinafy.com.br/v1`; sandbox: `https://sandbox.assinafy.com.br/v1`.
Statistics and notification preferences work in sandbox. Marketplace OAuth is deployed to
production and sandbox (issuer `https://auth-sandbox.assinafy.com.br` there), and plan-gated
features can differ between environments. Webhook endpoints and their signing secrets are deployed
to production and sandbox. Origin-level discovery
uses a separate public client without the `/v1` prefix.

## Conventions

### Authentication

| Name used below | Published request authentication |
|---|---|
| Workspace | Either `X-Api-Key: {api-key}` or `Authorization: Bearer {access-token}`. The API key is recommended for server integrations. |
| Signer | The `signer-access-code` query parameter: the code in the signer's signing link (invitation), or the one an embed-session exchange returns. Assignment `signing_urls` do not expose it. |
| Public | No authentication. |

The introductory documentation also says a user access token may be sent as `?access-token=...`, although that form is not represented by an OpenAPI security scheme or by operation parameters. The SDK uses the two formal workspace schemes: ordinary clients configure `X-Api-Key`, while `Configuration::forBearer()` / `AssinafyClient::forBearer()` configure `Authorization: Bearer ...` globally for every workspace resource. Bootstrap-capable methods also accept a nullable per-call Bearer token; `null` falls back to the client's configured authentication.

### Content types

- JSON requests use `Content-Type: application/json`.
- OAuth token and revocation examples use `application/x-www-form-urlencoded` through `postRaw()`.
- Document and logo uploads use `multipart/form-data` with a part named `file`.
- Signature uploads use a raw `image/png` or `image/jpeg` body.
- Download operations return raw PDF, ZIP (`bundle`), or image bytes, not a JSON envelope.

### Request and schema notation

For every mapped method, the **Request** cell is the complete wire input after combining the
operation path, the authentication named in **Auth**, and any linked complex-body section. A
request field followed by `*` is required by the published schema. `No parameters`, `No body`,
and `Path parameters only` mean there is no additional query or body payload. Any SDK/runtime
addition absent from OpenAPI is called out explicitly rather than silently folded into the
published shape.

The **SDK success return** cell names either an inline shape or a component in the
[schema dictionary](#schema-dictionary). An **unwrapped** `SchemaName` means the wire response is
`{status, message, data: SchemaName}` and the SDK returns only `data`; an **envelope** return keeps
those top-level fields. Raw binary responses and operations whose success envelope has no `data`
are stated explicitly. Together, the method row and its linked schema are the complete published
request/success-response contract.

### JSON envelope and SDK return values

Ordinary JSON responses use:

```json
{
  "status": 200,
  "message": "",
  "data": {}
}
```

The SDK intentionally unwraps `data` for most single-resource methods. Tables below say **unwrapped** when the method returns only `data`, and **envelope** when it returns `status`, `message`, and `data`. Methods returning an endpoint whose success envelope has no `data` retain the available `{status, message}` object.

Every non-2xx response from the default HTTP client throws `Assinafy\SDK\Exceptions\ApiException`. Network failures throw `NetworkException`; local argument checks may throw `ValidationException`, `InvalidArgumentException`, or `RuntimeException` before a request is made.

### Pagination

Published paginated operations accept `page` (minimum 1). Most lists default to 20 records and
cap `per-page` at 50; operation-specific limits take precedence. The SDK continues accepting
1–100 for compatibility; the server clamps larger requests. Pagination metadata uses these headers:

- `X-Pagination-Current-Page`
- `X-Pagination-Total-Count`
- `X-Pagination-Page-Count`
- `X-Pagination-Per-Page`

There is no documented `meta` object in the response body. Every paginated SDK list method lifts all four headers into a normalized `pagination` key alongside the original envelope.

### Status and error notation

Every operation in the current OpenAPI document declares `200` success. The compact status lists
below put the success code first. For example, `200; 400, 401, 404, 500` means success is `200`
and the documented errors are `400`, `401`, `404`, and `500`.

The introduction additionally lists `403`, `415`, and `429` as possible global errors, and OAuth userinfo declares 403 for insufficient scope.

### Rate limits

Requests are limited per minute (per user when authenticated, per IP otherwise; payments, coupons,
MFA and OAuth have tighter limits). Responses carry `X-Rate-Limit-Limit`, `X-Rate-Limit-Remaining`
and `X-Rate-Limit-Reset` (seconds until the window resets). Past the limit the API answers `429`
with `Retry-After` (seconds). The SDK never retries automatically; on `ApiException`,
`isRateLimited()` detects the `429`, `getRetryAfter()` returns the wait in seconds and
`getRateLimit()` returns `['limit' => int, 'remaining' => int, 'reset' => int]` (or `null`).

## Operational notes

| Area | Behavior |
|---|---|
| Document tags | `replaceTags()` and `appendTags()` send tag **names**, not IDs, at most 1,000 per request. Missing names are created automatically. All four document-tag methods map to OpenAPI operations. |
| Authenticated-user payload | `GET /users/self` may return `data: {user: AuthUser, accounts: AuthAccount[]}` instead of `data: AuthUser`. `UserResource::get()` accepts both shapes and returns `AuthUser`. Use `AccountResource::list()` for account discovery. |
| Statistics availability | Account and user statistics return `DocumentStatsRow[]` in sandbox and production. |
| Public send-token body | The operation requires `{ "recipient": "...", "channel": "email" }` — both mandatory, with `channel` restricted to the enum `["email"]`. The recipient must identify a signer assigned to the document. |
| Assignment account context | `GET /assignments` takes the camelCase `accountId` query parameter, required unless the request uses an OAuth token. The SDK supplies it from `Configuration`. |
| Signer access-code acquisition | `sendToken()` resends the existing signing link and access code to the assigned signer; it does not mint a new code. Assignment `signing_urls` contain no access-code field and must not be parsed as one. |
| Notification preferences | GET and PUT `/users/self/notification-preferences` return the complete boolean map in both environments. |
| Ordinary assignment notifications | At most one notification method is allowed. For Email/WhatsApp verification, a non-empty notification must match; supplying only one side infers the other, omitting both defaults to Email, and an explicit empty list remains empty. `DigitalCertificate` and `IdDocumentFaceMatchBasic` accept either channel. |
| Template assignment notifications | Template endpoints accept notification arrays without the ordinary-assignment max-one/coupling checks. The SDK preserves the supplied array. |
| Identity-document verification | `IdDocumentFaceMatchBasic` requires the account feature and a valid CPF in `government_id`, and accepts Email or WhatsApp notification. Signer session methods open the hosted capture after explicit consent. Workspace assignment methods read evidence and decide a review. `pending_identity_review` means every signer has signed while certification awaits review. |
| Webhook URL operations | New and changed webhook URLs require HTTPS. `listEndpoints($url)` and `deleteEndpointByUrl($url)` still accept an exact stored HTTP URL so legacy endpoints can be found or removed. |
| Webhook signing secret | A signed endpoint create response includes `secret`. OAuth applications must persist it then because they cannot read it later; with `webhooks:write` they may rotate it and must store the replacement immediately. API-key/user-session clients can use `endpointSecret()`. |
| Digital-certificate assignment | `DigitalCertificate` requires `method: virtual`, the account feature, a valid signer CPF or CNPJ in `government_id`, and an isolated signing step. The SDK rejects ordinary `collect` calls with stable validation code `digital_certificate_requires_virtual_assignment`. Template requests are forwarded; the API returns `400` when placed signer fields make the generated assignment `collect`. |
| Digital-certificate signer gate | Call `confirmData()` with `has_accepted_terms: true` before `GET /sign`. The body accepts `email`, `whatsapp_phone_number` and `has_accepted_terms`; name and government ID must be set on the workspace signer before assignment creation. |
| Template management | `TemplateResource::create()`, `get()`, `update()`, `delete()`, and `downloadPage()` use service routes absent from OpenAPI. They are marked **undocumented** below and may change independently of the specification. |
| Signer document download | The route takes the signer access code and serves only `original` (`403` otherwise). The signed copy reaches signers through `signerSession()->sendCertifiedCopy()` or `signerDocuments()->downloadFromToken()`. |


Template signer bindings may provide `role_id` plus `email` and `name` when no existing signer
ID is available. An explicit `id` takes precedence. The API resolves or creates the signer;
`embedded` is forwarded. For example:

```php
$document = $client->documents()->createFromTemplate(
    'template-id',
    [['role_id' => 'role-id', 'email' => 'signer@example.com', 'name' => 'Example Signer']],
    ['name' => 'Agreement', 'max_total_credits' => 0],
    'unique-template-request-id',
);
// Returns the Document payload documented below with status `uploaded` and `assignment: null`;
// the assignment is created in the background (follow it with get() or webhooks).
```

## Additional resource methods

The focused references below provide each method's path, authentication, state requirements,
parameters, full PHP request and response examples, and binary media types:

| Resource | Methods | Reference |
| --- | --- | --- |
| `DocumentRetentionResource` | `getPeriod`, `setPeriod`, `get`, `keep`, `hidden`, `restore` | [Document retention](#document-retention) |
| `EnvelopeResource` | `list`, `get`, `create`, `estimateCost`, `update`, `delete`, `activities`, `download`, `cancel`, `resend`, `addDocument`, `removeDocument`, `schedule`, `estimateResendCost` | [Envelopes](ENVELOPES.md), [scheduling](SCHEDULED_SENDS.md), [reminder estimates](SIGNER_DELIVERY.md#envelope-reminder-pricing) |
| `EmbeddedSigningResource` | `createSession`, `exchangeSession` | [Embedded signing](EMBEDDED_SIGNING.md) |
| `AccountResource` | `usage`, `identity`, `updateIdentity`, `notificationPolicy`, `updateNotificationPolicy`, `embedOrigins`, `addEmbedOrigin`, `updateEmbedOrigin`, `deleteEmbedOrigin` | [Workspace settings](WORKSPACE.md), [workspace identity](WORKSPACE.md#workspace-identity) |
| `TeamResource` | `list`, `create`, `update`, `delete`, `addMembers`, `removeMember`, `moveContents` | [Teams](WORKSPACE.md#teams) |
| `DocumentResource`, `EnvelopeResource` | `moveToTeam` | [Filing under a team](WORKSPACE.md#filing-documents-and-envelopes-under-a-team) |
| `UserResource` | `pushPreferences`, `updatePushPreferences` | [Push preferences](WORKSPACE.md#personal-push-preferences) |
| `WebhookResource` | `rotateEndpointSecretWithMetadata`, `testEndpoint` | [Webhook rotation and delivery](WORKSPACE.md) |
| `SignerSessionResource`, `SignerDocumentResource` | Automatic reminder opt-out (`stopReminders`), signing-page language (`setLanguage`), branding (`theme`, `logo`), certified-copy delivery (`sendCertifiedCopy`) and token downloads (`downloadFromToken`, `resendDownload`) | [Signer delivery](SIGNER_DELIVERY.md) |

Assignment signer objects accept `embedded: bool` in `create()`, `estimateCost()` and
`uploadAndRequestSignatures()`. Embedded sessions require the Embed feature and registered origins.
An embedded signer uses Email or Whatsapp verification; the API answers 400 for `embedded: true`
with `DigitalCertificate` or `IdDocumentFaceMatchBasic`.
Assignment and template options forward `max_total_credits` to impose a spending cap; estimates
remain authoritative and do not reserve resources. Template creation's optional idempotency key is
scoped to the template and has no expiry; reusing it returns the original document, regardless of
body changes. A still-running request returns `409 IdempotencyKeyInUse`; a deleted document returns
`404`. The SDK never retries automatically.

`assignments()->create()` takes the same kind of key as its last argument, scoped to the document.
Save it before the call and repeat it only if the response was lost:

```php
$key = bin2hex(random_bytes(16)); // Store it with your own record of this request.
$assignment = $client->assignments()->create(
    'document-id', ['signer-id'], options: ['message' => 'Please sign'], idempotencyKey: $key
);
// Header: Idempotency-Key: <key>. A repeat returns the same Assignment and charges nothing.
```

`409 IdempotencyKeyInUse` means the first request is still running. Without a key, a repeat returns
`400` because the document already has an assignment. OAuth tokens also need `documents:read`;
otherwise the key is ignored.

These methods also take `idempotencyKey` as their last argument:

| Method | OAuth scope needed besides the write scope |
| --- | --- |
| `accounts()->create()` | Not available to OAuth applications |
| `documents()->upload()`, `signers()->create()`, `fields()->create()`, `tags()->create()` | `documents:read` |
| `teams()->create()` | `teams:read` |

```php
$signer = $client->signers()->create('Jane Doe', 'signer@example.com', idempotencyKey: $key);
// POST /accounts/{accountId}/signers with header Idempotency-Key: <key>.
// A repeat returns the same signer as it is now, whatever the body, and creates nothing.
```

A repeat returns `404` if the result was deleted and `409 IdempotencyKeyInUse` while the first request
is still running. These keys belong to the user (and OAuth application), the workspace and the route.
A refused request leaves its key free, and an empty key counts as none.

### Scheduled sends and signer delivery

These routes are part of the production contract at <https://api.assinafy.com.br/v1/docs>.

| Resource | Methods | Complete request/response and preconditions |
|---|---|---|
| `ScheduledSendResource` | `list`, `cancel`, `sendNow` | [Scheduled sends](SCHEDULED_SENDS.md) |
| `AssignmentResource` | `schedule` | [Assignment schedules](SCHEDULED_SENDS.md#schedule-an-assignment) |
| `AssignmentResource` | `signerCapacities`, `notificationHistory` | [Signer delivery](SIGNER_DELIVERY.md#signer-capacity-on-the-certificate) |
| `DocumentResource` | `watchers`, `setWatchers` | [Observers](SIGNER_DELIVERY.md#document-observers) |

## Core, transport, and support API catalog

The endpoint tables below cover every public method declared by the concrete resource classes.
This section catalogs the remaining SDK-declared public surface. Every resource also inherits
`AbstractResource::__construct(HttpClientInterface $httpClient, Configuration $config,
?LoggerInterface $logger = null)` for dependency injection; applications normally obtain
resources through `AssinafyClient` instead.

### `AssinafyClient`

| Public method | Purpose / return |
|---|---|
| `__construct(Configuration $config, ?HttpClientInterface $httpClient = null, ?LoggerInterface $logger = null)` | Builds a client; omitted transport/logger become `GuzzleHttpClient` and `NullLogger`. |
| `create(string $apiKey, string $accountId, string $baseUrl = Configuration::DEFAULT_BASE_URL): self` | API-key convenience factory. |
| `fromArray(array $config): self` | Accepts the same keys documented for `Configuration::fromArray()`. |
| `forAuth(string $baseUrl = Configuration::DEFAULT_BASE_URL): self` | Public/bootstrap client that sends no workspace credential. |
| `forBearer(string $accessToken, string $accountId, string $baseUrl = Configuration::DEFAULT_BASE_URL): self` | Globally Bearer-authenticated workspace client. |
| `accounts(): AccountResource` | Lazy, cached account resource. |
| `retention(): DocumentRetentionResource` | Lazy, cached [document retention resource](#document-retention). |
| `contracts(): ContractResource` | Lazy, cached document-contract resource. |
| `scheduledSends(): ScheduledSendResource` | Lazy, cached [scheduled-send resource](SCHEDULED_SENDS.md). |
| `envelopes(): EnvelopeResource` | Lazy, cached [envelope resource](ENVELOPES.md). |
| `embeddedSigning(): EmbeddedSigningResource` | Lazy, cached [embedded signing resource](EMBEDDED_SIGNING.md). |
| `documents(): DocumentResource` | Lazy, cached document resource. |
| `signers(): SignerResource` | Lazy, cached signer resource. |
| `assignments(): AssignmentResource` | Lazy, cached assignment resource. |
| `templates(): TemplateResource` | Lazy, cached template resource. |
| `tags(): TagResource` | Lazy, cached workspace-tag resource. |
| `teams(): TeamResource` | Lazy, cached [team resource](WORKSPACE.md#teams). |
| `fields(): FieldResource` | Lazy, cached field resource. |
| `webhooks(): WebhookResource` | Lazy, cached webhook-management resource. |
| `oauth(string $clientId, ?string $clientSecret = null): OAuthResource` | Marketplace OAuth resource for one registered application. Pass `null` as the secret for a public client. Deliberately **not** cached, so a rotated secret can never be served from a stale instance. Throws `ValidationException` on an empty client ID or a present-but-blank secret. |
| `signerSession(): SignerSessionResource` | Lazy, cached signer-session resource. |
| `signerDocuments(): SignerDocumentResource` | Lazy, cached signer-document resource. |
| `users(): UserResource` | Lazy, cached authenticated-user resource. |
| `webhookEvents(): WebhookEventParser` | Lazy, cached inbound webhook parser. |
| `uploadAndRequestSignatures(string $filePath, array $signers, ?string $message = null, ?string $expiresAt = null, bool $waitForReady = true): array` | Composite upload → optional readiness wait → signer resolution/creation → virtual assignment. Returns `{document, assignment, signer_ids}`; completed remote steps are not rolled back if a later step fails. An exact email match is reused without updating its stored name/phone; update and verify it first when WhatsApp is required. DigitalCertificate and IdDocumentFaceMatchBasic entries must supply an existing signer ID after `government_id` is set and are not resolved by email. |
| `getConfig(): Configuration` | Returns the immutable-by-interface client configuration. |
| `getHttpClient(): HttpClientInterface` | Returns the injected/default transport. |
| `getLogger(): LoggerInterface` | Returns the current application logger. |
| `setLogger(LoggerInterface $logger): self` | Replaces the logger and propagates it to resources already created and the default transport proxy. |

### `Configuration`

Public constants are `SDK_VERSION`, `DEFAULT_BASE_URL`, and `SANDBOX_BASE_URL`.

| Public method | Purpose / return |
|---|---|
| `__construct(string $apiKey, string $accountId, string $baseUrl = self::DEFAULT_BASE_URL, int $timeout = 30, int $connectTimeout = 10, ?string $accessToken = null)` | Validates credentials, account/base URL, and positive timeouts. Supply an API key or an access token, not both. Remote URLs require HTTPS; HTTP is loopback-only (`localhost`/`*.localhost`, `127.0.0.1`, `::1`). Credentials, query strings, and fragments are forbidden in the base URL. |
| `fromArray(array $config): self` | Keys: `api_key`/`apiKey`, `account_id`/`accountId`, `access_token`/`accessToken`, `base_url`/`baseUrl`, `timeout`, `connect_timeout`/`connectTimeout`; legacy `webhook_secret` is ignored. API key, account ID, and base URL values must be strings; access token must be a string or `null`. Only timeout values accept either positive integers or positive integer strings, which are normalized to `int`. |
| `forPublic(string $baseUrl = self::DEFAULT_BASE_URL): self` | Creates a no-credential public configuration. |
| `forBearer(string $accessToken, string $accountId, string $baseUrl = self::DEFAULT_BASE_URL, int $timeout = 30, int $connectTimeout = 10): self` | Creates a global Bearer configuration. |
| `isPublic(): bool` | Whether this is the public sentinel configuration. |
| `isBearerAuthenticated(): bool` | Whether a global access token is configured. |
| `getBaseUrl(): string` | Validated base URL normalized without a trailing slash. |
| `getApiKey(): string` | Configured API key; empty for Bearer clients. |
| `getAccessToken(): ?string` | Configured global Bearer token, if any. |
| `getAccountId(): string` | Configured workspace ID. |
| `getTimeout(): int` | Total request timeout in seconds. |
| `getConnectTimeout(): int` | Connection timeout in seconds. |
| `getHeaders(): array` | Default `Accept` plus `User-Agent: Assinafy-PHP-SDK/v{SDK_VERSION}`, and exactly one configured workspace credential; public clients receive neither credential header. |
| `__debugInfo(): array` | Returns redacted diagnostic metadata only: base URL, authentication mode, a redacted account identifier, and timeout values. It never exposes credential values. |

### Transport

`HttpClientInterface` is the SDK's injectable transport contract; it is not PSR-18. The shipped
`GuzzleHttpClient` implements every method below with the same signature. For `post()`, `put()`,
and `patch()`, `null` omits the request body while an explicit array, including `[]`, sends JSON.
The transport enforces `User-Agent: Assinafy-PHP-SDK/v{SDK_VERSION}` on every request, including
public, signer-authenticated, multipart, and raw-body calls; per-request headers cannot replace it.
Every `$uri` is version-relative to the configured base URL, for example `accounts/{accountId}`.
Absolute URLs, protocol-relative URLs, and leading-slash paths are rejected; the configured base
URL owns the `/v1` prefix shown in the operation tables, and requests cannot escape that base.

| Public method | Behavior / return |
|---|---|
| `get(string $uri, array $params = [], array $headers = []): Response` | GET with query parameters and per-request headers. |
| `post(string $uri, ?array $data = null, array $headers = [], array $query = []): Response` | POST with optional JSON body and query. |
| `put(string $uri, ?array $data = null, array $headers = [], array $query = []): Response` | PUT with optional JSON body and query. |
| `patch(string $uri, ?array $data = null, array $headers = [], array $query = []): Response` | PATCH with optional JSON body and query. |
| `delete(string $uri, array $headers = [], array $query = [], array $data = []): Response` | DELETE with optional query and JSON body. An empty `$data` omits the body. |
| `uploadFile(string $uri, string $filePath, array $data = [], array $headers = []): Response` | Multipart POST with binary `file` plus optional form parts. |
| `postRaw(string $uri, string $body, string $contentType, array $query = [], array $headers = []): Response` | POST raw bytes with the supplied media type. |
| `GuzzleHttpClient::__debugInfo(): array` | Returns redacted diagnostic metadata only: client/logger class names and default-header names, never header or credential values. |

`GuzzleHttpClient::__construct(Configuration $config, ?LoggerInterface $logger = null,
?GuzzleHttp\ClientInterface $client = null)` builds the production Guzzle client or accepts an
injected one. It disables redirects, applies the configured headers (and, on the client it
builds, the configured timeouts; an injected client keeps its own), redacts diagnostics,
wraps network failures in `NetworkException`, and converts non-2xx HTTP responses or non-2xx
application-envelope statuses to `ApiException`.
An injected concrete Guzzle client must not carry default `Authorization` or `X-Api-Key` headers
or a default HTTP `auth` option:
the SDK owns per-request authentication routing and rejects defaults that could leak a workspace
credential into a public or signer-scoped call. Its `base_uri` must also match the validated
`Configuration` base URL.
An application-supplied `HttpClientInterface` owns its wire behavior and must send
`User-Agent: Assinafy-PHP-SDK/v{SDK_VERSION}` on every Assinafy request.

### Response and redaction helpers

| Class / public method | Behavior / return |
|---|---|
| `Response::__construct(int $statusCode, array $headers, string $body)` | Captures transport output and parses JSON objects/arrays once. |
| `Response::getStatusCode(): int` | HTTP status. |
| `Response::getHeaders(): array` | Response headers in their captured shape. |
| `Response::getBody(): string` | Raw body bytes/text. |
| `Response::getData(): ?array` | Parsed JSON array/object, or `null` for empty, invalid, scalar, or binary content. |
| `Response::isSuccess(): bool` | Status in 200–299. |
| `Response::isClientError(): bool` | Status in 400–499. |
| `Response::isServerError(): bool` | Status 500 or greater. |
| `LogRedactor::redact(array $data): array` | Recursively masks recognized credential keys and credential-bearing text. Key matching covers snake_case, kebab-case, and camelCase. |
| `LogRedactor::redactRequestOptions(array $options): array` | Redacts Guzzle options, raw bodies, streams, and multipart contents. |
| `LogRedactor::summarizeRequestOptions(array $options): array` | Returns payload-free query/header/body metadata for diagnostics. |
| `LogRedactor::redactBody(string $body): string` | Redacts a JSON body or replaces non-JSON with a byte-count placeholder. |
| `LogRedactor::redactText(string $text): string` | Masks credentials in URLs, headers, and exception-style text, including signer access codes in `/sign/{code}` and `/verify/{code}` links. |

`LogRedactor::PLACEHOLDER` is the public replacement string `[redacted]`.

### Webhook, logger, and exception support

| Class / public method | Behavior / return |
|---|---|
| `WebhookEventParser::verifySignature(string $payload, array $headers, string $secret, int $toleranceSeconds = 300, ?int $now = null): bool` | Standard Webhooks check: HMAC-SHA256 of `{webhook-id}.{webhook-timestamp}.{raw body}` keyed by the base64 key after `whsec_`, compared in constant time against every `v1,` entry of `webhook-signature`; also rejects a timestamp outside the tolerance and missing headers. Header names are case-insensitive and `$_SERVER` keys are accepted. Throws `ValidationException` for a secret without the `whsec_` base64 form. Local; no request. |
| `WebhookEventParser::extractEvent(string $payload): ?array` | Decodes a JSON object/array-shaped webhook body or returns `null`. |
| `WebhookEventParser::getEventType(?array $event): ?string` | Returns `event`. |
| `WebhookEventParser::getEventData(?array $event): array` | Returns the polymorphic `object` entity. |
| `WebhookEventParser::getEventPayload(?array $event): array` | Returns event-specific `payload`. |
| `WebhookEventParser::getAccountId(?array $event): ?string` | Returns `account_id`. |
| `Iso8601::reasonInvalid(string $value): ?string` | Returns why an expiration value is unusable, or `null` when it is valid. Accepts a real calendar date, a date-time interpreted as UTC when it has no offset, or a date-time with `Z` or `±HH:MM`. A date alone expires at 23:59 UTC. Shared by `assignments()->create()`, `resetExpiration()` and `uploadAndRequestSignatures()` so all three reject the same values with the same wording. |
| `MutableLogger::__construct(LoggerInterface $logger)` | Creates the internal logger proxy shared by existing resources and transport. |
| `MutableLogger::setLogger(LoggerInterface $logger): void` | Replaces the proxy target. |
| `MutableLogger::getLogger(): LoggerInterface` | Returns the proxy target. |
| `MutableLogger::log($level, $message, array $context = []): void` | Delegates PSR-3 logging; inherited `emergency()` through `debug()` convenience methods call it. |
| `AssinafyException::__construct(string $message = '', int $code = 0, ?Throwable $previous = null, array $context = [])` | Base SDK exception with diagnostic context. |
| `AssinafyException::getContext(): array` | Returns context. |
| `AssinafyException::setContext(array $context): self` | Replaces context and returns the exception. |
| `ApiException::__construct(string $message, int $statusCode, ?array $responseData = null, ?Throwable $previous = null, array $responseHeaders = [])` | Represents a non-success HTTP or application-envelope response. `getResponseData()` and inherited `getContext()['response_data']` expose the parsed error payload, which may contain sensitive values. |
| `ApiException::getStatusCode(): int` | HTTP status. |
| `ApiException::getResponseData(): ?array` | Parsed error payload. |
| `ApiException::getErrorCode(): ?string` | The refusal `code` (`PlanRestricted`, `InsufficientScope`, `DocumentClosed`, `TagInUse`, `InvalidEmail` for an undeliverable signer address, `ContractChanged`, `NoContractTerms`, …) when the API sent one; branch on it rather than on the message. Field-level `400`s list `errors[]` entries `{field, code, message}` in `getResponseData()`. `429 FreePlanEmailLimit` clears after `getRetryAfter()` seconds; `429 FreePlanEmailLimitExceeded` never does, because one request invites more signers than the free plan e-mails in a day: send to fewer at a time. `403 InactiveWorkspaceMember` means the credential's user left the workspace; list the accounts again. |
| `ApiException::getResponseHeaders(): array` | Normalized response headers. |
| `ApiException::getResponseHeaderLine(string $name): string` | Case-insensitive comma-joined header lookup. |
| `ApiException::isRateLimited(): bool` | True for `429 Too Many Requests`. |
| `ApiException::getRetryAfter(): ?int` | Seconds from `Retry-After` (an HTTP-date is converted to remaining seconds); `null` when absent. |
| `ApiException::getRateLimit(): ?array` | `['limit' => int, 'remaining' => int, 'reset' => int]` from the `X-Rate-Limit-*` headers; `null` unless all three are present. |
| `ApiException::fromResponse(int $statusCode, array $responseData, ?Throwable $previous = null, array $responseHeaders = []): self` | Factory using `message`, then `error`, then a safe fallback. |
| `ValidationException::__construct(string $message = 'Validation failed', array $errors = [], int $code = 422)` | Local structured validation failure. `getErrors()` and inherited `getContext()['errors']` expose the validation details, which may contain sensitive input. |
| `ValidationException::getErrors(): array` | Structured input errors. |
| `ValidationException::fromArray(array $errors): self` | Factory with the default message/code. |

`NetworkException` adds no methods; it inherits `AssinafyException`. Standard methods inherited
from PHP's `Exception` and PSR-3's `AbstractLogger` retain their upstream contracts and are not
redeclared by this SDK.

## Accounts (`AccountResource`)

Workspace-authenticated operations accept either API-key or Bearer authentication in the published contract. A globally Bearer-authenticated client needs no per-call token; a public bootstrap client must pass one to `list()` or `create()`.

| SDK method | Official operation | Auth | Request | SDK success return | Statuses |
|---|---|---|---|---|---|
| `list(?string $accessToken = null)` | [`GET /v1/accounts`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Faccounts) | Workspace | No parameters; optional Bearer token lets a bootstrap client discover accounts. `null` uses configured authentication. | Envelope with `data: Account[]`; this endpoint is not declared paginated. | `200; 401, 500` |
| `get($expand = null)` | [`GET /v1/accounts/{accountId}`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Faccounts%2F%7BaccountId%7D) | Workspace | Configured `accountId`; optional `expand=signing_features`. See [workspace settings](WORKSPACE.md). | Unwrapped `Account`. | `200; 401, 404, 500` |
| `create(string $name, ?string $notificationSenderType = null, ?string $accessToken = null, array $colors = [], ?string $idempotencyKey = null)` | [`POST /v1/accounts`](https://api.assinafy.com.br/v1/docs/markdown?method=post&path=%2Fv1%2Faccounts) | Workspace | Required JSON `name`; optional `notification_sender_type: "User" \| "Account"`; optional Bearer token. `null` uses configured authentication. `$colors` takes [`primary_color` and `secondary_color`](WORKSPACE.md#brand-colors). Optional [`Idempotency-Key`](#additional-resource-methods) header. | Unwrapped `Account`. | `200; 400, 401, 403 FreeWorkspaceLimit, 404 or 409 on a repeated key, 500` |
| `update($name, $notificationSenderType, $requireMfa = null, $colors = [])` | [`PUT /v1/accounts/{accountId}`](https://api.assinafy.com.br/v1/docs/markdown?method=put&path=%2Fv1%2Faccounts%2F%7BaccountId%7D) | API key or user session | Send at least one of `name`, `notification_sender_type`, [`require_mfa`](WORKSPACE.md#workspace-login-policy) (owner only) or a [brand color](WORKSPACE.md#brand-colors) in `$colors`. | Unwrapped `Account`. | `200; 400, 401, 403, 409 OwnerMfaRequired, 500` |
| `delete($force)` | [`DELETE /v1/accounts/{accountId}`](https://api.assinafy.com.br/v1/docs/markdown?method=delete&path=%2Fv1%2Faccounts%2F%7BaccountId%7D) | Workspace | Optional JSON body `{force: boolean}`. This is a body field, not a query parameter. | Envelope with `data: []`. A 400 restriction response may include `restrictions[]` with `code`, `message`, and `account_ids[]`. | `200; 400, 401, 403, 404, 500` |
| `theme()` | [`GET /v1/accounts/{accountId}/theme`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Faccounts%2F%7BaccountId%7D%2Ftheme) | Workspace | Configured account path only. | Unwrapped `AccountTheme`. | `200; 401, 500` |
| `downloadLogo()` | [`GET /v1/accounts/{accountId}/logo`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Faccounts%2F%7BaccountId%7D%2Flogo) | Workspace | No body. | Raw image bytes (`image/*`). | `200; 401, 404, 500` |
| `uploadLogo($filePath)` | [`POST /v1/accounts/{accountId}/logo`](https://api.assinafy.com.br/v1/docs/markdown?method=post&path=%2Fv1%2Faccounts%2F%7BaccountId%7D%2Flogo) | Workspace | Required multipart `file` binary part. | Unwrapped `{mime_type, version, updated_at}`. | `200; 400, 401, 500` |
| `deleteLogo()` | [`DELETE /v1/accounts/{accountId}/logo`](https://api.assinafy.com.br/v1/docs/markdown?method=delete&path=%2Fv1%2Faccounts%2F%7BaccountId%7D%2Flogo) | Workspace | No body. | Success envelope fields. | `200; 401, 500` |
| `stats($granularity, $month)` | [`GET /v1/accounts/{accountId}/stats`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Faccounts%2F%7BaccountId%7D%2Fstats) | Workspace | Optional `granularity: monthly\|daily`; the API requires `month: YYYY-MM` when `granularity=daily`. | Unwrapped `DocumentStatsRow[]`. | `200; 400, 401, 500`. |

`stats()` returns the last 12 months in monthly mode or every zero-filled day of the selected
month in daily mode when the route is available.

## Assignments (`AssignmentResource`)

The assignment request field is `signers`.

### Verification and notification methods

Each signer on an assignment carries a **verification method** (how they prove their identity
before signing) and one **notification method** (how they are told a signature is being requested),
set through `signers[].verification_method` and `signers[].notification_methods`. The two are
coupled: send one, both or neither, and the missing side is inferred. Sending neither defaults
both to `Email`.

| Verification | Constant | What the signer does | Requirements |
|---|---|---|---|
| `Email` | `AssignmentResource::VERIFICATION_EMAIL` | Enters a code received by email before signing. | An email address on the signer. |
| `Whatsapp` | `AssignmentResource::VERIFICATION_WHATSAPP` | Enters a code received over WhatsApp before signing. | A `whatsapp_phone_number` on the signer; paid subscriptions only. Requires the WhatsApp notification channel — the two always travel together. |
| `IdDocumentFaceMatchBasic` | `AssignmentResource::VERIFICATION_ID_DOCUMENT_FACE_MATCH_BASIC` | Hosted government-ID capture, face matching and liveness. | Account feature, valid CPF in `government_id`, explicit biometric-processing consent before capture; a per-signer fee from `estimateCost()`. |
| `DigitalCertificate` | `AssignmentResource::VERIFICATION_DIGITAL_CERTIFICATE` | Signs with their own ICP-Brasil certificate — **A1** (a software file on the device) or **A3** (a smart card or token) — through the Web PKI browser extension, producing a qualified PAdES signature. | `method: virtual`, the account's Digital Certificate feature (Standard and Pro plans), a valid CPF or CNPJ in the signer's `government_id`, and the signer alone in its signing step. A CPF uses an e-CPF or an e-CNPJ naming that person as legal representative; a CNPJ uses an e-CNPJ for that company. |

| Notification | Constant | Delivers | Requirements |
|---|---|---|---|
| `Email` | `AssignmentResource::NOTIFICATION_EMAIL` | An email invitation with a link to sign. | An email address on the signer. |
| `Whatsapp` | `AssignmentResource::NOTIFICATION_WHATSAPP` | A WhatsApp message with a link to sign. | A `whatsapp_phone_number` on the signer; paid subscriptions only. |

Only matching combinations are accepted; an invalid pairing returns `400`. The SDK enforces the
same matrix locally, before the request is sent.

| Verification method | Allowed notification methods |
|---|---|
| `Email` | `Email` |
| `Whatsapp` | `Whatsapp` |
| `DigitalCertificate` | `Email` or `Whatsapp` |
| `IdDocumentFaceMatchBasic` | `Email` or `Whatsapp` |

Exactly one notification method is allowed per signer. An explicit
`notification_methods: []` is preserved rather than replaced.

Email and WhatsApp verification are not priced on their own — the **notification** they are
paired with is what is billed, which is why WhatsApp verification costs what WhatsApp
notification costs. The exceptions are `DigitalCertificate` and `IdDocumentFaceMatchBasic`, which
add their own per-signer charge on top of the notification.

| Per signer | Credits |
|---|---|
| Email verification and notification | 0 |
| WhatsApp verification and notification | Plan-dependent; use the estimate breakdown |
| DigitalCertificate signature | Current `unit_cost` from the `SignatureDigitalCertificate` estimate breakdown, charged per signature on top of notification |
| IdDocumentFaceMatchBasic verification | Plan-dependent; the `VerificationIdDocumentFaceMatchBasic` estimate breakdown line, on top of notification |

Notification cost is charged per signer, on top of the document cost: two signers notified by
email cost 0 credits; paid-channel prices depend on the workspace plan. Use `estimateCost()` for the exact
total before creating an assignment.

By default every signer is notified as soon as the assignment is created. When `signers[].step`
defines a signing order, each signer's notification is held until their step activates: step 1 is
notified at creation, and a later step only after every signer in the previous step has finished.

A1 and A3 differ only in where the signer's private key lives; both reach the API through the same
`DigitalCertificate` verification method, and the SDK sends the same payload for either. The
signature is completed in the browser through the Web PKI extension, so the ordinary
`signerSession()->sign()` path cannot complete it. The SDK does not implement the Web PKI
browser protocol. The resulting qualified signature is downloadable as the `pades` artifact.
Certificate completion operates on the signer's virtual item; the ordinary signing endpoint
refuses a certificate signer, so a placed-field `collect` assignment cannot be completed.

### Assignment creation body

Each signer may include `sign_as` (nullable, default `Sign`); see the complete
[capacity values and read method](SIGNER_DELIVERY.md#signer-capacity-on-the-certificate).

```text
method                  "virtual" (default) | "collect"
signers[]               required for virtual; a collect assignment may pass [] and the owners
                        of its placed fields sign (a listed signer must own a field)
  id*                   signer ID
  verification_method   "Email" | "Whatsapp" | "DigitalCertificate" | "IdDocumentFaceMatchBasic"
  notification_methods  empty array or one of "Email" | "Whatsapp"
  sign_as               capacity code, defaults to Sign
  step                  positive sequential-signing step
  embedded              boolean, default false; Email or Whatsapp verification; Embed feature
approvers[]             distinct workspace contacts, paid plans only, at least one signer required
  id*                   reviewer ID, separate from all signer IDs
  verification_method   "Email" (default) or "Whatsapp"
allow_handoff           boolean, default false, paid plans only
entries[]               required in practice for collect
  page_id
  fields[]
    signer_id
    sign_as             required for each field of a signer listed in two capacities
    field_id
    field_name          string or null, up to 255 characters, no HTML; the field's label on this document,
                        instead of its definition's name
    field_required      boolean or null; whether the signer must fill it on this document, instead of
                        the definition's is_required (neither key applies to signature, initial and
                        signatureDate fields)
    display_settings*   DisplaySettings object, which requires:
      left*             number >= 0; pixels from the page's left edge
      top*              number >= 0; pixels from the page's top edge
      width*            number > 0; rectangle width in pixels
      height*           number > 0; rectangle height in pixels
      fontSize*         number > 0; size in the page-image coordinate system
      fontFamily        optional string presentation metadata
      backgroundColor   optional CSS-compatible color string
require_scroll_to_end   boolean or null, set on creation only
require_signature_image boolean or null, set on creation only; signing without a stored signature image
                        answers 400 SignatureMissing (see SIGNER_DELIVERY.md#signature-image)
hide_signers            boolean or null, set on creation only, paid plans only; signers do not see each other
                        (see SIGNER_DELIVERY.md#hidden-signers)
hide_signer_count       boolean or null, only with hide_signers: true; signers are not told how many they are
message                 invitation text
expires_at              ISO-8601 date or date-time (missing offset means UTC; date alone means 23:59 UTC),
                        Unix seconds, or null / 0 / "" for no expiration; at least one hour ahead
copy_receiver_ids[]     workspace signer IDs that receive the signed copy; empty or unknown IDs answer 400
                        (`copy_receivers[]` is still forwarded unchanged)
reminder                "daily" | "weekly": automatic e-mail reminders to Email-notified signers,
                        weekdays 9h-18h São Paulo time, up to 5 per signer, charged as a manual
                        e-mail reminder; set on creation only; 403 PlanRestricted on the free plan.
                        They stop when the signer signs, opts out, or has their identity check
                        declined or abandoned, and when the document closes or expires
max_total_credits       number >= 0; 409 CreditCeilingExceeded when the request costs more
```

`DisplaySettings` uses the document page's 150-DPI image coordinate system, measured from the
upper-left corner. The rectangle must remain inside the selected page's `width` and `height`; the
API does not clamp out-of-bounds values. Every placed field needs `display_settings` with all five
starred properties.

See [approvals and handoffs](SIGNER_DELIVERY.md#approvals-and-handoffs) for the review step,
invitation pricing, and sender replacement. Approval adds no signature and differs from a signer
using the `Approve` capacity.

See [signing in two capacities](SIGNER_DELIVERY.md#signer-capacity-on-the-certificate) for repeated signer IDs.

When `step` is supplied, every signer must have one and steps must be contiguous from 1. An
ordinary request accepts at most one notification method. For Email/WhatsApp verification, a
non-empty notification must match; if only one side is supplied, the API infers the other, and
omitting both defaults to Email. DigitalCertificate and IdDocumentFaceMatchBasic accept either notification channel. Explicit
`notification_methods: []` is preserved instead of replaced.

`DigitalCertificate` requires the account feature and an existing signer whose valid CPF or CNPJ has
been set through `signers()->create()` or `signers()->update(..., ['government_id' => ...])`. That signer must be alone in its
signing step and the assignment method must be `virtual`. Cost estimates report the current price per
certificate signer under `SignatureDigitalCertificate`, on top of any notification cost. The SDK
rejects `collect` during both creation and estimation with `ValidationException`; callers can
branch on `getErrors()['code'] === AssignmentResource::ERROR_DIGITAL_CERTIFICATE_REQUIRES_VIRTUAL`
(`digital_certificate_requires_virtual_assignment`). See the signer-session limitation below.

| SDK method | Official operation | Auth | Request | SDK success return | Statuses |
|---|---|---|---|---|---|
| `create($documentId, $signers, $method, $options, $idempotencyKey = null)` | [`POST /v1/documents/{documentId}/assignments`](https://api.assinafy.com.br/v1/docs/markdown?method=post&path=%2Fv1%2Fdocuments%2F%7BdocumentId%7D%2Fassignments) | Workspace | Required JSON in [Assignment creation body](#assignment-creation-body). Optional `Idempotency-Key` header. String signer IDs are normalized to `{id}`. SDK validates the ordinary max-one/coupling rules and requires a DigitalCertificate signer to use `virtual` and be alone in its step; the API answers 400 for `embedded: true` with DigitalCertificate or IdDocumentFaceMatchBasic. | Unwrapped `Assignment`. | `200; 400, 401, 403 FreePlanSignerLimit/PlanRestricted/InsufficientScope, 404, 409 CreditCeilingExceeded/IdempotencyKeyInUse, 500` |
| `list($page, $perPage, $filters)` | [`GET /v1/assignments`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Fassignments) | Workspace | Query `accountId` (required unless the request uses an OAuth token; supplied from `Configuration`), `page`, `per-page`, and `sort` through `$filters`: `created_at` (default, oldest first), `expires_at` or `id`, with a `-` prefix for descending. | Envelope with `data: Assignment[]` and normalized `pagination`. | `200; 400, 401, 403, 404, 500` |
| `estimateCost($documentId, $signers, $method, $options)` | [`POST /v1/documents/{documentId}/assignments/estimate-cost`](https://api.assinafy.com.br/v1/docs/markdown?method=post&path=%2Fv1%2Fdocuments%2F%7BdocumentId%7D%2Fassignments%2Festimate-cost) | Workspace | JSON `method`, `signers`, `entries`, `approvers` and `allow_handoff` follow the [creation body](#assignment-creation-body). Signer IDs and `entries` are optional for ordinary estimates, and steps need not be contiguous. Supply IDs for approvals, and both for a contact signing in two capacities with `collect`. Include the reviewers to price their invitations. The SDK requires at least one signer in both modes and rejects DigitalCertificate unless the method is `virtual`. The API answers 400 when a DigitalCertificate signer shares its step or an embedded signer uses DigitalCertificate or IdDocumentFaceMatchBasic. | Unwrapped `CostEstimate`. | `200; 400, 401, 403 FreePlanSignerLimit/PlanRestricted/InsufficientScope, 404, 500` |
| `previewReplacement($documentId, $signerId)` | [`GET /v1/documents/{documentId}/signers/{signerId}/replacement`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Fdocuments%2F%7BdocumentId%7D%2Fsigners%2F%7BsignerId%7D%2Freplacement) | Workspace, original sender | Pending Email or Whatsapp signer on a paid plan. No query or body. | [Ordered documents, channels and credits](SIGNER_DELIVERY.md#sender-replacement). | `200, 401, 403, 404, 409, 500` |
| `replaceSigner($documentId, $signerId, $replacementSignerId, $documentIds, $reason, $maxTotalCredits = null)` | [`POST /v1/documents/{documentId}/signers/{signerId}/replacement`](https://api.assinafy.com.br/v1/docs/markdown?method=post&path=%2Fv1%2Fdocuments%2F%7BdocumentId%7D%2Fsigners%2F%7BsignerId%7D%2Freplacement) | Workspace, original sender | JSON `{document_ids, signer_id, reason, max_total_credits?}` from the [confirmed preview](SIGNER_DELIVERY.md#sender-replacement). | `[]` | `200, 400, 401, 403, 404, 409, 500` |
| `resend($documentId, $assignmentId, $signerId)` | [`PUT /v1/documents/{documentId}/assignments/{assignmentId}/signers/{signerId}/resend`](https://api.assinafy.com.br/v1/docs/markdown?method=put&path=%2Fv1%2Fdocuments%2F%7BdocumentId%7D%2Fassignments%2F%7BassignmentId%7D%2Fsigners%2F%7BsignerId%7D%2Fresend) | Workspace | Path parameters only. | Unwrapped `{is_sent, document_id, signer_id}`. | `200; 400 not pending, past its deadline, already signed, earlier step, or reminded within 2 minutes or 10 times in 24 hours, 401, 403, 404, 500` |
| `estimateResendCost($documentId, $assignmentId, $signerId)` | [`POST /v1/documents/{documentId}/assignments/{assignmentId}/signers/{signerId}/estimate-resend-cost`](https://api.assinafy.com.br/v1/docs/markdown?method=post&path=%2Fv1%2Fdocuments%2F%7BdocumentId%7D%2Fassignments%2F%7BassignmentId%7D%2Fsigners%2F%7BsignerId%7D%2Festimate-resend-cost) | Workspace | Path parameters only. | Unwrapped `ResendCostEstimate`. | `200; 401, 500` |
| `resetExpiration($documentId, $assignmentId, $expiresAt)` | [`PUT /v1/documents/{documentId}/assignments/{assignmentId}/reset-expiration`](https://api.assinafy.com.br/v1/docs/markdown?method=put&path=%2Fv1%2Fdocuments%2F%7BdocumentId%7D%2Fassignments%2F%7BassignmentId%7D%2Freset-expiration) | Workspace | Required JSON body with the `expires_at` key: an ISO-8601 date or date-time or Unix seconds, at least one hour in the future, or `null`/`0` to remove the expiration. A missing offset means UTC; a date alone means 23:59 UTC. Pending signers invited by e-mail whose turn has come are told, unless the expiration is the one it already has. Not allowed once the document is closed. | Unwrapped `Assignment`; `expires_at` is `null` after clearing. | `200; 400, 401, 404, 500` |
| `whatsappNotifications($documentId, $assignmentId)` | [`GET /v1/documents/{documentId}/assignments/{assignmentId}/whatsapp-notifications`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Fdocuments%2F%7BdocumentId%7D%2Fassignments%2F%7BassignmentId%7D%2Fwhatsapp-notifications) | Workspace | Path parameters only. | Unwrapped `WhatsappNotification[]`. Production strips button URLs. Read-only members also receive masked verification codes. | `200; 401, 500` |

### Identity-document review

| SDK method | Official operation | Auth | Request | SDK success return | Statuses |
|---|---|---|---|---|---|
| `identityVerification($documentId, $assignmentId, $signerId)` | [`GET /v1/documents/{documentId}/assignments/{assignmentId}/signers/{signerId}/identity-verification`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Fdocuments%2F%7BdocumentId%7D%2Fassignments%2F%7BassignmentId%7D%2Fsigners%2F%7BsignerId%7D%2Fidentity-verification) | Workspace | Three path IDs; no body. Verification must exist. | Unwrapped `SignerIdentityReview`. | 200; 401, 403, 404, 500 |
| `identityVerificationImage($documentId, $assignmentId, $signerId, $name)` | [`GET /v1/documents/{documentId}/assignments/{assignmentId}/signers/{signerId}/identity-verification/images/{name}`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Fdocuments%2F%7BdocumentId%7D%2Fassignments%2F%7BassignmentId%7D%2Fsigners%2F%7BsignerId%7D%2Fidentity-verification%2Fimages%2F%7Bname%7D) | Workspace | Path IDs and image name from the open review: `document_front`, `document_back`, `document_pdf`, `face`. | Raw JPEG/PNG/PDF bytes; provider evidence is unavailable after a decision. Not available to third-party OAuth applications, whatever their scopes. | 200; 401, 403, 404, 500 |
| `reviewIdentityVerification($documentId, $assignmentId, $signerId, $decision, $note = null)` | [`POST /v1/documents/{documentId}/assignments/{assignmentId}/signers/{signerId}/identity-verification/review`](https://api.assinafy.com.br/v1/docs/markdown?method=post&path=%2Fv1%2Fdocuments%2F%7BdocumentId%7D%2Fassignments%2F%7BassignmentId%7D%2Fsigners%2F%7BsignerId%7D%2Fidentity-verification%2Freview) | Workspace | JSON `{decision: "Approved"\|"Rejected", note?: string?}`; note max 2000 characters. Requires InReview and pending_signature/pending_identity_review. | Unwrapped `SignerIdentityReview`; rejection cancels the document and notifies all signers/copy receivers. Not available to third-party OAuth applications, whatever their scopes. | 200; 400, 401, 403, 404, 500 |

## API keys and user sign-in

The SDK authenticates with a workspace API key created in the Assinafy app, or with an OAuth 2.0
access token from a marketplace application (see below). It has no login, password, MFA enrollment or
API-key management methods; users manage those in the Assinafy app.

## Marketplace OAuth (`OAuthResource`)

Obtain the resource with `AssinafyClient::forAuth()->oauth($clientId, $clientSecret)`. Use OAuth
only when your application acts on **someone else's** workspace; automating your own needs an API
key. Full request/response walkthroughs, scope rules, refresh-token handling and the go-live
checklist are in [OAUTH.md](OAUTH.md).

Every operation here uses a **flat** body in both directions. RFC 6749 §5.1/§5.2, RFC 8414,
RFC 9728 and OIDC Core §5.3.2 all forbid the `{status, message, data}` envelope, so these methods
return the decoded body as-is instead of unwrapping `data`. Token and revocation failures are flat
`{error, error_description}` objects, which makes `ApiException::getMessage()` the machine-readable
RFC code applications branch on; `getResponseData()['error_description']` holds the human-readable
text. Userinfo is the exception — it authenticates like any other API route, so its `401`/`403`
arrive in the ordinary envelope.

OAuth is deployed to production and sandbox. The sandbox issuer is
`https://auth-sandbox.assinafy.com.br` (`OAuthResource::SANDBOX_ISSUER`); `startAuthorization()`
and `authorizationServerMetadata()` default to it on a client whose base URL is
`Configuration::SANDBOX_BASE_URL`, and to `DEFAULT_ISSUER` otherwise. For any other deployment,
discover metadata from the selected API origin and pass its issuer. Token exchange, refresh and revocation still need a registered app.

| SDK method | Official operation | Auth | Request | SDK success return | Statuses |
|---|---|---|---|---|---|
| `startAuthorization(string $redirectUri, array $scopes, array $options = [])` | Browser navigation to `GET {issuer}/oauth/authorize` | None | Builds rather than requests the URL; no HTTP call. Mints a fresh 43-character `code_verifier` and `state` per call, adds `nonce` only when `openid` is requested, and sends `response_type=code`, `code_challenge_method=S256` and `resource`. `$options` overrides `state`, `code_verifier`, `nonce`, `issuer` (default: the environment's issuer), `authorization_endpoint`, `resource` (default: the API origin). | `{authorization_url, state, code_verifier, code_challenge, redirect_uri, issuer, resource, nonce?}` — the transaction to persist in the user's session. | Local only. Throws `ValidationException` on a non-HTTPS or fragment-bearing redirect URI, an empty scope list, a scope outside the RFC 6749 `scope-token` grammar (for example one containing a space, `"`, `\`, a control or a non-ASCII character), or a verifier outside the 43–128 unreserved-character grammar. |
| `handleCallback(array $query, array $transaction)` | Your redirect URI | None | Verification only; no HTTP call. Compares `state` with `hash_equals` and requires `iss` to equal the transaction's issuer, both before the code is used. | The single-use authorization code string, valid for 60 seconds. | Local only. `ValidationException` on a missing/mismatched `state`, an absent or foreign `iss`, or no code. `ApiException` 400 carrying `access_denied`, `invalid_scope`, `invalid_request`, `unsupported_response_type` or `invalid_target`. |
| `exchangeCode(string $code, array $transaction)` | [`POST /v1/oauth/token`](https://api.assinafy.com.br/v1/docs/markdown?method=post&path=%2Fv1%2Foauth%2Ftoken) | Client credentials | Form-encoded `grant_type=authorization_code`, `code`, `redirect_uri`, `code_verifier`, `resource`, `client_id`, and `client_secret` for confidential clients. `redirect_uri`, `code_verifier` and `resource` are read from the stored transaction so they match the authorization request byte for byte. | Flat `{access_token, token_type, expires_in, scope, refresh_token?, id_token?}`. `refresh_token` requires approved `offline_access`; `id_token` requires `openid`. `scope` reports what was actually granted and never lists `offline_access`. | `200; 400 invalid_grant/invalid_target/unsupported_grant_type, 401 invalid_client, 429, 500` |
| `refresh(string $refreshToken)` | [`POST /v1/oauth/token`](https://api.assinafy.com.br/v1/docs/markdown?method=post&path=%2Fv1%2Foauth%2Ftoken) | Client credentials | Form-encoded `grant_type=refresh_token`, `refresh_token`, `client_id`, optional `client_secret`. | Same flat shape, with a **new** `refresh_token` that retires the one just used. | `200; 400 invalid_grant, 401 invalid_client, 429, 500` |
| `revoke(string $token, ?string $tokenTypeHint = null)` | [`POST /v1/oauth/revoke`](https://api.assinafy.com.br/v1/docs/markdown?method=post&path=%2Fv1%2Foauth%2Frevoke) | Client credentials | Form-encoded `token`, `client_id`, optional `client_secret` and `token_type_hint: access_token\|refresh_token`. | The decoded body: `[]` for an empty body, or the API's `{status, message, data: []}` envelope. Every token outcome — revoked, already revoked, unknown, malformed — answers 200, so success is not evidence the token existed. | `200; 401 invalid_client, 500` |
| `userinfo(string $accessToken)` | [`GET /v1/oauth/userinfo`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Foauth%2Fuserinfo) | OAuth Bearer | No body or query. The SDK sends the token in `Authorization: Bearer` per the OIDC contract; the published OpenAPI also lists `apiKeyAuth` for this operation. | Flat `{sub, name?, email?, email_verified?}`. `name` requires `profile`, `email` requires `email`. | `200; 401, 403, 500` (ordinary envelope) |
| `protectedResourceMetadata()` | [`GET /.well-known/oauth-protected-resource`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2F.well-known%2Foauth-protected-resource) | None | No parameters. Fetched with a separate credential-free client at the configured API origin, since the document sits above the `/v1` prefix. | Flat `{resource, authorization_servers, scopes_supported, bearer_methods_supported}`. `scopes_supported` omits `offline_access` by design. | `200; 500`. Deployed in production and sandbox; `authorization_servers` names the environment's issuer. |
| `authorizationServerMetadata(?string $issuer = null)` | RFC 8414 `GET {issuer}/.well-known/oauth-authorization-server` | None | No parameters; the issuer defaults to `OAuthResource::SANDBOX_ISSUER` on a sandbox client and `DEFAULT_ISSUER` otherwise. Served only by the authorization server, never by this API, so it uses a separate credential-free client for that origin. | Flat `{issuer, authorization_endpoint, token_endpoint, revocation_endpoint, userinfo_endpoint, jwks_uri, scopes_supported, response_types_supported, grant_types_supported, code_challenge_methods_supported, token_endpoint_auth_methods_supported, authorization_response_iss_parameter_supported, client_id_metadata_document_supported}`. | `200`. Outside this API's OpenAPI document. |

| Static helper | Purpose / return |
|---|---|
| `createCodeVerifier(): string` | 43 characters from the RFC 7636 unreserved set. `startAuthorization()` calls it; use it directly only when your framework owns the session material. |
| `codeChallenge(string $codeVerifier): string` | The S256 challenge: base64url of the raw SHA-256 of the verifier. |
| `createState(): string` | The random per-attempt `state` that protects the callback against CSRF. |
| `__debugInfo(): array` | Returns `{client_id, client_type}` only, where `client_type` is `confidential` or `public`. The client secret never appears in a diagnostic dump. |

Constants: `DEFAULT_ISSUER`, `SANDBOX_ISSUER`, `AUTHORIZATION_SERVER_METADATA_PATH`,
`PROTECTED_RESOURCE_METADATA_PATH`, `CODE_CHALLENGE_METHOD`, `GRANT_AUTHORIZATION_CODE`,
`GRANT_REFRESH_TOKEN`, `TOKEN_TYPE_HINT_ACCESS`, `TOKEN_TYPE_HINT_REFRESH`, the twelve
`SCOPE_*` values and the `SCOPES` list. `SCOPES` is supplied for autocompletion;
`startAuthorization()` does not reject an unlisted scope, because the authorization server may
publish new ones — it only rejects a scope outside the RFC 6749 `scope-token` grammar (empty, or
containing a space, `"`, `\`, a control or a non-ASCII character), since `scope` is a
space-delimited list on the wire.

A token belongs to the one workspace the user selected. After the exchange, call
`accounts()->list($accessToken)` — it returns exactly that workspace — and store `data[0].id`
with the connection, then use `AssinafyClient::forBearer($accessToken, $authorizedAccountId)`
for resource calls. Any other workspace answers `403`.

A successful call does not validate an OIDC ID token: verify its RS256 signature against `jwks_uri`,
plus issuer, audience, expiration and nonce, with a maintained OIDC implementation. The SDK ships
no JWT implementation, no token storage, no refresh lock and no automatic renewal. Refresh tokens
rotate on every use and a replayed one ends the whole connection, so persist the replacement under
a per-connection lock before using the response. A `403` carrying
`WWW-Authenticate: Bearer error="insufficient_scope"` names the missing permission in its `scope`
parameter; read it with `ApiException::getResponseHeaderLine('WWW-Authenticate')` and reconnect
rather than retry.

## Authenticated user (`UserResource`)

| SDK method | Official operation | Auth | Request | SDK success return | Statuses |
|---|---|---|---|---|---|
| `get(?string $accessToken = null)` | [`GET /v1/users/self`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Fusers%2Fself) | Workspace | No parameters; optional Bearer override, otherwise configured API-key or global-Bearer authentication. | Unwrapped `AuthUser`. The response may carry it directly in `data` or at `data.user` beside `data.accounts`; the SDK normalizes both. Not available to OAuth access tokens. | `200; 401, 403 OAuth token, 500` |
| `stats(string $granularity = "monthly", ?string $month = null, ?string $accessToken = null)` | [`GET /v1/users/self/stats`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Fusers%2Fself%2Fstats) | Workspace | Optional `granularity: monthly\|daily`; SDK requires valid `month: YYYY-MM` for daily; optional Bearer override. | Unwrapped `DocumentStatsRow[]`, summed across the user's accounts. Not available to OAuth access tokens; use `accounts()->stats()`. | `200; 400, 401, 403 OAuth token, 500`. |
| `notificationPreferences(?string $accessToken = null)` | [`GET /v1/users/self/notification-preferences`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Fusers%2Fself%2Fnotification-preferences) | Workspace | No parameters; optional Bearer override. | Full unwrapped 16-key `NotificationPreferences` boolean map. Not available to third-party OAuth applications. | `200; 401, 403 OAuth application, 500`. |
| `updateNotificationPreferences(array $preferences, ?string $accessToken = null)` | [`PUT /v1/users/self/notification-preferences`](https://api.assinafy.com.br/v1/docs/markdown?method=put&path=%2Fv1%2Fusers%2Fself%2Fnotification-preferences) | Workspace | Non-empty partial JSON map containing any documented key with a boolean value; omitted keys remain unchanged. | Full unwrapped 16-key map. Not available to third-party OAuth applications. | `200; 400, 401, 403 OAuth application, 500`. |


All 16 preferences default to `true`. They control owner-facing document, contract and plan email. Welcome,
password-reset, invitation, account-deletion, and other account/security emails are not
configurable. The read and update operations return this unwrapped shape:

```json
{
  "DocumentCompleted": true,
  "SignerDeclined": true,
  "DocumentCancelled": true,
  "DocumentAboutToExpire": true,
  "DocumentExpired": true,
  "DocumentExpirationReset": true,
  "DocumentProcessingFailed": true,
  "TemplateProcessingFailed": true,
  "SignerWhatsappFailed": true,
  "SignerEmailFailed": true,
  "ContractRenewalNotice": true,
  "ContractExpiring": true,
  "ContractExpired": true,
  "ContractRenewed": true,
  "PlanLimitNear": true,
  "PlanLimitReached": true
}
```

Free workspace owners receive `PlanLimitNear` as they approach the monthly document limit and
`PlanLimitReached` on the final document. Each notice goes out once per month per workspace.
These personal preferences apply across workspaces and are separate from push and signer notifications.

A partial update request may be as small as
`{"DocumentAboutToExpire": false}`; the success response is still the full map above with that
value changed.

## Documents (`DocumentResource`)

Document uploads accept PDF, DOC, DOCX or ODT files up to 25 MB and 2,000 pages; the API converts
Word and OpenDocument files to PDF. Before upload, the SDK requires an existing readable regular
`.pdf`, `.doc`, `.docx` or `.odt` file that is not empty ("File is empty") and no larger than
25 MB. For a `.pdf` it also verifies a `%PDF-x.y` header in the first 1 KiB and a `%%EOF` marker in
the final 1 KiB, so a renamed or obviously truncated PDF fails locally. The API still performs
authoritative parsing and enforces the page limit.

The published contract also lets a signer access code read a document, its `original` download,
thumbnail and page renders (answering `400` before the signer's step and `410` once the code
closes). The `DocumentResource` methods below use the workspace credential.

| SDK method | Official operation | Auth | Request | SDK success return | Statuses |
|---|---|---|---|---|---|
| `upload($filePath, $teamId = null, $idempotencyKey = null)` | [`POST /v1/accounts/{accountId}/documents`](https://api.assinafy.com.br/v1/docs/markdown?method=post&path=%2Fv1%2Faccounts%2F%7BaccountId%7D%2Fdocuments) | Workspace | Required multipart `file`: PDF, DOC, DOCX or ODT; optional `team_id` part files it under a team (Teams plan feature). Optional [`Idempotency-Key`](#additional-resource-methods) header. | Unwrapped `Document`. | `200; 400, 401, 403 PlanRestricted, 404 or 409 on a repeated key, 415 file content, 500` |
| `get($documentId, $expand = null)` | [`GET /v1/documents/{documentId}`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Fdocuments%2F%7BdocumentId%7D) | Workspace | Path ID and optional `expand=envelope_id,envelope`. | Unwrapped `Document`. | `200; 401, 403, 404, 500` |
| `list($page, $perPage, $filters)` | [`GET /v1/accounts/{accountId}/documents`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Faccounts%2F%7BaccountId%7D%2Fdocuments) | Workspace | Query: `status`, `envelope_id` (only that envelope's members), `method: virtual\|collect`, `search` (partial match on the document name, signer `full_name` or signer `email`), `tags` (comma-separated tag IDs; documents must carry ALL listed tags), `sort` (`name` or `updated_at`, `-` prefix for descending; default `-updated_at`), `page`, `per-page`. | Envelope with `data: Document[]` and normalized `pagination`. | `200; 400 envelope_id not text, 401, 403, 404, 500` |
| `search($term, $page, $perPage, $filters)` | [`GET /v1/accounts/{accountId}/documents/search`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Faccounts%2F%7BaccountId%7D%2Fdocuments%2Fsearch) | Workspace | Query: `search` (matches the document name, signer `full_name` or signer `email`), `status`, `method`, `tags`, `envelope_id`, `sort` (as in `list`), `page`, `per-page`, `expand=awaiting_certification`. | Envelope with normalized `pagination`; entries are the compact document shape without `assignment` and `pages`. | `200; 400 envelope_id not text, 401, 403, 404, 500` |
| `rename($documentId, $name)` | [`PATCH /v1/documents/{documentId}`](https://api.assinafy.com.br/v1/docs/markdown?method=patch&path=%2Fv1%2Fdocuments%2F%7BdocumentId%7D) | Workspace | Required JSON `{name}`. Only valid before signing starts. | Unwrapped `Document`. | `200; 400, 401, 404, 500` |
| `delete($documentId, $unassignedOnly = false)` | [`DELETE /v1/documents/{documentId}`](https://api.assinafy.com.br/v1/docs/markdown?method=delete&path=%2Fv1%2Fdocuments%2F%7BdocumentId%7D) | Workspace | Path ID; query `unassigned_only=true` only when `$unassignedOnly` is set, which keeps a document that has an assignment (409 `DocumentAssigned`). Otherwise a `pending_signature` or `pending_identity_review` document is cancelled first, as `cancel()` does, and its signers and owner are told. | Envelope with `data: []`. | `200; 400 certificated or still processing, 401, 403, 404, 409 EnvelopeOpen, 500` |
| `cancel($documentId)` | [`PUT /v1/documents/{documentId}/cancel`](https://api.assinafy.com.br/v1/docs/markdown?method=put&path=%2Fv1%2Fdocuments%2F%7BdocumentId%7D%2Fcancel) | Workspace (`documents:write`) | Path ID only. Allowed from `pending_signature` or `pending_identity_review`; the document moves to `rejected_by_user` and is kept with its files and history. A document of an open envelope is cancelled through the envelope. | Unwrapped `Document`. | `200; 400, 401, 403, 404, 409 EnvelopeOpen/DocumentClosed, 500` |
| `download($documentId, $artifact)` | [`GET /v1/documents/{documentId}/download/{artifactName}`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Fdocuments%2F%7BdocumentId%7D%2Fdownload%2F%7BartifactName%7D) | Workspace | `artifactName`: `original`, `certificated`, `certificate-page`, `pades`, or `bundle`. `pades` preserves ICP-Brasil cryptographic signatures; `certificated` flattens them. `pades` exists only for a document with digital-certificate signers; `bundle` is a ZIP and includes it when present. | Raw binary bytes (published content entry is `application/pdf`). | `200; 401, 403, 404, 500` |
| `downloadThumbnail($documentId, $artifact = null)` | [`GET /v1/documents/{documentId}/thumbnail`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Fdocuments%2F%7BdocumentId%7D%2Fthumbnail) | Workspace | Path ID; optional query `artifact=certificated` for a signed render. | Raw image bytes. | `200; 304, 401, 403, 404, 500, 503` |
| `downloadPage($documentId, $pageId, $artifact = null)` | [`GET /v1/documents/{documentId}/pages/{pageId}/download`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Fdocuments%2F%7BdocumentId%7D%2Fpages%2F%7BpageId%7D%2Fdownload) | Workspace | Document/page path IDs; optional query `artifact=certificated`. | Raw image bytes. | `200; 304, 401, 403, 404, 500, 503` |
| `activities($documentId, $page = 1, $perPage = 20, $sort = '-id')` | [`GET /v1/documents/{documentId}/activities`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Fdocuments%2F%7BdocumentId%7D%2Factivities) | Workspace | Query `page`, `per-page`, `sort` (`-id` newest first, `id`, or `event`/`-event` by event name). | One page of unwrapped `DocumentActivity[]`. | `200; 401, 403, 404, 500` |
| `activitiesPage($documentId, $page = 1, $perPage = 20, $sort = '-id')` | [`GET /v1/documents/{documentId}/activities`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Fdocuments%2F%7BdocumentId%7D%2Factivities) | Workspace | Query `page`, `per-page`, `sort` (`-id` newest first, `id`, or `event`/`-event` by event name). | Envelope containing `data: DocumentActivity[]` and header-derived `pagination`. | `200; 401, 403, 404, 500` |
| `statuses()` | [`GET /v1/documents/statuses`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Fdocuments%2Fstatuses) | Workspace | No parameters. | Unwrapped `DocumentStatus[]`. | `200; 401, 500` |
| `verify($signatureHash)` | [`GET /v1/documents/{documentSignatureHash}/verify`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Fdocuments%2F%7BdocumentSignatureHash%7D%2Fverify) | Public | Signature hash path value, or the `verification_code` printed on the certificate page. | Unwrapped `DocumentVerification`. | `200; 500` |
| `publicInfo($documentId)` | [`GET /v1/public/documents/{documentId}`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Fpublic%2Fdocuments%2F%7BdocumentId%7D) | Public | Document path ID. | Unwrapped `{resource, id, name, page_count, created_by}` public projection. | `200; 404, 500` |
| `sendToken($documentId, $recipient, $channel)` | [`PUT /v1/public/documents/{documentId}/send-token`](https://api.assinafy.com.br/v1/docs/markdown?method=put&path=%2Fv1%2Fpublic%2Fdocuments%2F%7BdocumentId%7D%2Fsend-token) | Public | Service JSON `{recipient, channel: "email"}`. `recipient` must belong to a signer already assigned to this document. | Unwrapped `{document: {resource, id, name, page_count, created_by}, channel, recipient}`. | `200; 400, 404, 429 within two minutes of the last send, 500` |
| `listTags($documentId, $expand = null)` | [`GET /v1/accounts/{accountId}/documents/{documentId}/tags`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Faccounts%2F%7BaccountId%7D%2Fdocuments%2F%7BdocumentId%7D%2Ftags) | Workspace | Account/document path IDs. | Unwrapped `Tag[]`. | `200; 401, 500` |
| `replaceTags($documentId, $tagNames, $expand = null)` | [`PUT /v1/accounts/{accountId}/documents/{documentId}/tags`](https://api.assinafy.com.br/v1/docs/markdown?method=put&path=%2Fv1%2Faccounts%2F%7BaccountId%7D%2Fdocuments%2F%7BdocumentId%7D%2Ftags) | Workspace | Required JSON `{tags: string[]}`. Values are names, at most 1,000 per request; missing names are auto-created. Empty replaces the set with none. | Unwrapped `Tag[]`. | `200; 401, 500` |
| `appendTags($documentId, $tagNames, $expand = null)` | [`POST /v1/accounts/{accountId}/documents/{documentId}/tags`](https://api.assinafy.com.br/v1/docs/markdown?method=post&path=%2Fv1%2Faccounts%2F%7BaccountId%7D%2Fdocuments%2F%7BdocumentId%7D%2Ftags) | Workspace | Required JSON `{tags: string[]}` using names, at most 1,000 per request; missing names are auto-created. SDK rejects an empty list. | Unwrapped `Tag[]`. | `200; 401, 500` |
| `detachTag($documentId, $tagId)` | [`DELETE /v1/accounts/{accountId}/documents/{documentId}/tags/{tagId}`](https://api.assinafy.com.br/v1/docs/markdown?method=delete&path=%2Fv1%2Faccounts%2F%7BaccountId%7D%2Fdocuments%2F%7BdocumentId%7D%2Ftags%2F%7BtagId%7D) | Workspace | Account, document, and tag path IDs. | Unwrapped `{detached: boolean}`. | `200; 401, 500` |
| `createFromTemplate($templateId, $signers, $options, $idempotencyKey = null)` | [`POST /v1/accounts/{accountId}/templates/{templateId}/documents`](https://api.assinafy.com.br/v1/docs/markdown?method=post&path=%2Fv1%2Faccounts%2F%7BaccountId%7D%2Ftemplates%2F%7BtemplateId%7D%2Fdocuments) | Workspace | See [Create from template body](#create-from-template-body). Optional `Idempotency-Key` header replays the original creation result. `DigitalCertificate` requires a template without placed signer fields; otherwise the API returns `400`. | Unwrapped `Document` with `status: uploaded` and `assignment: null`. The assignment is created in the background: follow it with `get()` or the `assignment_created` / `document_processing_failed` webhooks. | `200; 400, 401, 403 FreePlanSignerLimit/PlanRestricted/InsufficientScope, 404, 409 CreditCeilingExceeded/IdempotencyKeyInUse, 500` |
| `estimateCostFromTemplate($templateId, $signers, $options = [])` | [`POST /v1/accounts/{accountId}/templates/{templateId}/documents/estimate-cost`](https://api.assinafy.com.br/v1/docs/markdown?method=post&path=%2Fv1%2Faccounts%2F%7BaccountId%7D%2Ftemplates%2F%7BtemplateId%7D%2Fdocuments%2Festimate-cost) | Workspace | Required `{signers: [{role_id, verification_method?, notification_methods?}]}`; signer ID is not required. The signers (by `id`, or by `email` and `name`) and options of `createFromTemplate()` are accepted as they are. `DigitalCertificate` returns `400` when placed signer fields make the assignment `collect`. | Unwrapped `CostEstimate`. | `200; 400, 401, 403 FreePlanSignerLimit/PlanRestricted/InsufficientScope, 404, 500` |

### Create from template body

```text
signers*[]
  role_id*               template role ID
  id                     existing signer ID; send `id` or `email` (`id` wins when both are sent)
  email                  reuses or creates a signer when `id` is omitted
  name                   full name when creating the signer from `email`
  whatsapp_phone_number  phone when creating the signer from `email`
  verification_method    "Email" | "Whatsapp" | "DigitalCertificate" | "IdDocumentFaceMatchBasic"
  notification_methods[] runtime-preserved list
  sign_as                capacity code for the role
  step                   positive sequential-signing step
  embedded               boolean, default false; Email or Whatsapp verification; Embed feature
editor_fields[]
  field_id*
  value*
name                     generated document name
message                  signer invitation message
expires_at               ISO-8601 date-time
tags[]                   up to 1,000 tag names; missing names are created
team_id                  inherits the template team when assigned, otherwise optional
require_signature_image  boolean or null; see SIGNER_DELIVERY.md#signature-image
max_total_credits        number >= 0; 409 CreditCeilingExceeded when the request costs more
```

The template's `default_document_tags` are always merged into the generated document's tags.
Template-create prose says a lone verification or notification method infers the other, defaults
both to Email, and permits only one notification method. A template with placed signer fields
derives a `collect` assignment and the API rejects a `DigitalCertificate` signer with `400`; a
template without those fields can use certificate signing. The service accepts template
notification arrays without the
ordinary-assignment max-one/coupling rules, so the SDK preserves the supplied array.

Certified documents cannot be deleted. The deletion route returns 400 for `certificated`; consult
`statuses()` for other state restrictions. Completing a signing test in a shared workspace therefore
leaves a certified record. Use an isolated disposable workspace when permanent cleanup is required.

With `documents()->search('agreement', filters: ['expand' => 'awaiting_certification'])`,
a row can have `status => 'pending_signature'` and `awaiting_certification => true` together.
Everyone has signed and certification has yet to start. The flag is specific to expanded search
results. Wait for `certificated` before downloading the certified PDF.

### Document helper methods

These public methods perform local/composite behavior rather than map one-to-one to an additional API operation.

| SDK method | Behavior |
|---|---|
| `waitUntilReady($documentId, $maxWaitSeconds, $pollIntervalSeconds)` | Polls [`GET /v1/documents/{documentId}`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Fdocuments%2F%7BdocumentId%7D) until status is `metadata_ready`, `pending_signature`, `pending_identity_review`, `certificating`, or `certificated`; throws immediately on `failed`, `expired`, `rejected_by_signer`, or `rejected_by_user`, and otherwise times out. |
| `isFullySigned($documentId)` | Calls [`GET /v1/documents/{documentId}`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Fdocuments%2F%7BdocumentId%7D) and returns true after every signer has signed, including `pending_identity_review` and throughout `certificating` and `certificated`. |
| `getSigningProgress($documentId)` | Calls [`GET /v1/documents/{documentId}`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Fdocuments%2F%7BdocumentId%7D). Statuses `pending_identity_review`, `certificating`, and `certificated` override item metadata to 100%; earlier statuses derive signed/total/pending/percentage from assignment items. |
| `assertUploadable($filePath)` | Public static validator shared by document/template uploads; requires an existing readable regular non-empty `.pdf`, `.doc`, `.docx` or `.odt` file no larger than 25 MB, and for a `.pdf` a `%PDF-x.y` header in the first 1 KiB and `%%EOF` in the final 1 KiB; returns `void`. |
| `assertArtifact($artifact)` | Public static validator shared by workspace/signer downloads; accepts `original`, `certificated`, `certificate-page`, `pades`, or `bundle` and returns `void`. |

### Document authentication and permissions

Workspace document operations use the same paths, payloads, pagination and SDK return shapes
with either `AssinafyClient::create($apiKey, $accountId, $baseUrl)` or
`AssinafyClient::forBearer($accessToken, $authorizedAccountId, $baseUrl)`.
OAuth changes the credential header and limits access to the approved workspace and scopes:

| Operations | OAuth scope |
| --- | --- |
| Document get/list/search, statuses, activity, artifacts, thumbnails, rendered pages and document-tag reads | `documents:read` |
| Upload, rename, cancel, delete, request signatures, resend, change expiration and document-tag mutations | `documents:write` |
| Template reads and rendered pages | `templates:read` |
| Template creation, update and deletion | `templates:write` |

Request the document and template permissions needed by a template workflow. Public verification,
public info and send-token use no workspace credential. Signer actions still require their own signer access code.
The permission approved by consent must cover the call; inspect `WWW-Authenticate` on an
`insufficient_scope` response and reconnect with the required permission.

The [test instructions](../README.en.md#returns-errors-and-tests) cover the document flow with
each authentication mode. Token issuance requires a registered application and consent.

### Activity pages and signed renders

The workspace must have access to the document; OAuth requires `documents:read`.
`activities()` preserves its direct-array return and now accepts page, page size and order.
Use `activitiesPage()` to retain pagination headers. Neither method fetches additional pages automatically.

```php
$page = $client->documents()->activitiesPage('document-id', 2, 20, 'id');
// GET /documents/document-id/activities; no body
// Query: ['page' => 2, 'per-page' => 20, 'sort' => 'id']
// SDK return:
[
    'status' => 200, 'message' => '',
    'data' => [[
        'id' => 21, 'event' => 'document_uploaded', 'message' => 'Uploaded',
        'payload' => [], 'origin' => null, 'created_at' => '2026-11-01T12:00:00Z',
    ]],
    'pagination' => ['current_page' => 2, 'page_count' => 2, 'per_page' => 20, 'total_count' => 21],
];
$events = $client->documents()->activities('document-id', 2, 20, 'id');
// Same request; returns only the data array above. A page past the end is [].
$thumbnail = $client->documents()->downloadThumbnail('document-id', 'certificated');
$pageImage = $client->documents()->downloadPage('document-id', 'page-id', 'certificated');
// GET /documents/document-id/thumbnail or /documents/document-id/pages/page-id/download
// Query for each: ['artifact' => 'certificated']; no body. Return: raw image/jpeg bytes.
```

Activity pagination is omitted when the API supplies no pagination headers. `page` starts at 1,
`perPage` is 1–100, and `sort` is `-id` (newest first), `id` (oldest first), or `event`/`-event`
to order by event name. The e-mail delivery events (`signature_request_delivered`,
`signature_request_opened`) go only to subscribed webhooks and never appear in activities.
Signed renders require a certificated document and workspace credentials; otherwise the API
returns 404. Rendering can return 503 with `Retry-After`; the SDK does not retry automatically.
Omitting `artifact` retains the original render; the API ignores other values. Certificate-only
pages have no page IDs, and the digital-certificate seal is visible in the PAdES file.

## Document retention

Use `$retention = $client->retention();` as a workspace owner with an API key or user-session
Bearer token. Marketplace OAuth applications cannot manage retention. Each method returns an array.
Paths below start at `/v1`. Only `hidden()` has query parameters and only `setPeriod()` sends a body.
All six operations return HTTP 200 on success. They can return 401 for missing credentials, 403
for insufficient permissions, 404 for missing resources and 500 for server errors. An invalid
period returns 400 if sent directly to the API.

| Method | Request | SDK response |
| --- | --- | --- |
| `getPeriod()` | `GET /accounts/{accountId}/document-retention` | `['period' => null]` by default |
| `setPeriod(?string $period)` | `PUT /accounts/{accountId}/document-retention` with `['period' => 'P12M']` | `['period' => 'P12M']` |
| `get(string $documentId)` | `GET /documents/{documentId}/retention` | `['deletes_on' => '2027-01-08', 'kept' => false]` |
| `keep(string $documentId)` | `PUT /documents/{documentId}/retention/keep` | `['deletes_on' => null, 'kept' => true]` |
| `hidden(int $page = 1, int $perPage = 20)` | `GET /accounts/{accountId}/document-retention/hidden` with `['page' => 1, 'per-page' => 20]` | Paginated response below |
| `restore(string $documentId)` | `PUT /accounts/{accountId}/document-retention/hidden/{documentId}/restore` | `['deletes_on' => null, 'kept' => true]` after restoration |

The first four methods require an active, paid Pro or Enterprise plan or Enterprise contract
(`403 PlanRestricted` otherwise). Owners on any plan can list and restore documents. The hidden
list shows the most recently hidden first. Page numbers start at 1 and page sizes range from 1 to 100.

```php
$page = $client->retention()->hidden();
$example = [
    'status' => 200, 'message' => '',
    'data' => [[
        'id' => 'document-id', 'name' => 'Agreement.pdf',
        'hidden_on' => '2027-01-08', 'erases_on' => '2027-02-07',
    ]],
    'pagination' => ['current_page' => 1, 'page_count' => 1, 'per_page' => 20, 'total_count' => 1],
];
```

A document without a stored name has `name => null`. Hidden documents disappear from ordinary lists.
Restore before erasure starts. Restoration returns the document to its team and permanently exempts
it from retention. Restoring a visible document leaves its state unchanged. Trying to restore a document
deleted by a member returns 404. Once erasure starts, restoration returns 410.

**Changing the period affects documents that have already finished.** The SDK accepts `P3M`,
`P6M`, `P12M`, `P24M`, `P60M` or explicit `null`. Other values raise `ValidationException` locally.
The period starts on the day a document finishes by signing, rejection, cancellation or expiration.
The earliest hiding date is the day after the last day of the period, adjusted to month end when
needed. Drafts, pending signatures, identity reviews, ongoing or failed certification, open envelopes,
tracked contracts and their related documents are excluded.

Owners receive a notice at least seven days before hiding, covering up to 100 documents per day.
`deletes_on` is the announced hiding date, or `null` without a notice. Calling `keep()` cancels that
document's notice and protects it permanently. When a fully signed document is hidden, signers
invited by email receive a download link valid until erasure.

**Erasure removes files and signer data 30 days after hiding.** Changing the period or disabling it
with `setPeriod(null)` withdraws outstanding notices but leaves hidden documents due for erasure.
Loss of plan eligibility pauses retention, including erasure. Overdue erasures can run immediately
when eligibility returns. Public verification by hash still reports authenticity, dates and counts,
including `erased_at`. A valid verification result does not guarantee the file remains available.

## Contracts (`ContractResource`)

Contract tracking is the API's Contract Lifecycle Management (CLM) capability. It attaches
lifecycle terms to an existing document and links amendment, renewal, or termination documents
to the root contract. Reads remain available after a workspace plan no
longer includes contract tracking. Writes require the feature and return 403 when it is unavailable.

| SDK method | Official operation | Auth | Request | SDK success return | Statuses |
|---|---|---|---|---|---|
| `list($page = 1, $perPage = 25, $filters = [])` | [`GET /v1/accounts/{accountId}/contracts`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Faccounts%2F%7BaccountId%7D%2Fcontracts) | Workspace (`documents:read`) | Query `page`, `per-page`; optional comma-separated `status` (`draft`, `active`, `expired`, `terminated`), `counterparty`, document-name `search`, `end_date_from`, `end_date_to`, `ending_within_days` (0–3650), `external_system`, `external_id`, `sort` (`end_date`, `updated_at`, optional `-` prefix), and `expand=document`. | Envelope with `data: DocumentContract[]` and normalized `pagination`. | `200; 400, 401, 500` |
| `get($documentId)` | [`GET /v1/accounts/{accountId}/documents/{documentId}/contract`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Faccounts%2F%7BaccountId%7D%2Fdocuments%2F%7BdocumentId%7D%2Fcontract) | Workspace (`documents:read`) | Document path ID; no query or body. | Unwrapped `DocumentContract` for a root or `DocumentContractAmendment` for a related document. | `200; 401, 404 no terms, 500` |
| `update($documentId, $data)` | [`PUT /v1/accounts/{accountId}/documents/{documentId}/contract`](https://api.assinafy.com.br/v1/docs/markdown?method=put&path=%2Fv1%2Faccounts%2F%7BaccountId%7D%2Fdocuments%2F%7BdocumentId%7D%2Fcontract) | Workspace (`documents:write`) | Non-empty `DocumentContractInput`; fields and null behavior are below. `updated_at` is an optional optimistic-concurrency precondition; omit it on new terms and on a first amendment link (`409 ContractChanged` otherwise). | Unwrapped `DocumentContract` (without `amendments`) or `DocumentContractAmendment`. | `200; 400, 401, 403 feature, 404, 409 changed, 500` |
| `related($documentId, $expand = null)` | [`GET /v1/accounts/{accountId}/documents/{documentId}/contract/related`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Faccounts%2F%7BaccountId%7D%2Fdocuments%2F%7BdocumentId%7D%2Fcontract%2Frelated) | Workspace (`documents:read`) | Root or related document path ID; optional `expand=document`, no body. | Unwrapped root `DocumentContract` with every related document in `amendments`. | `200; 401, 404 no family, 500` |
| `renew($documentId, $data = [])` | [`POST /v1/accounts/{accountId}/documents/{documentId}/contract/renew`](https://api.assinafy.com.br/v1/docs/markdown?method=post&path=%2Fv1%2Faccounts%2F%7BaccountId%7D%2Fdocuments%2F%7BdocumentId%7D%2Fcontract%2Frenew) | Workspace (`documents:write`) | JSON `{end_date?: date?, value?: number?, term?: integer >= 1, updated_at?: date-time}`; the API requires the current `term` or a later `end_date` (`400 TermOrEndDateRequired`). A repeated renewal is refused with `400`. | Unwrapped renewed `DocumentContract`, without `amendments`. | `200; 400 invalid/repeated, 401, 403 feature, 404, 409 changed, 500` |
| `terminate($documentId, $data = [])` | [`POST /v1/accounts/{accountId}/documents/{documentId}/contract/terminate`](https://api.assinafy.com.br/v1/docs/markdown?method=post&path=%2Fv1%2Faccounts%2F%7BaccountId%7D%2Fdocuments%2F%7BdocumentId%7D%2Fcontract%2Fterminate) | Workspace (`documents:write`) | Optional JSON `{reason?: string? <= 500, updated_at?: date-time}`. HTML is stripped from the reason. | Unwrapped terminated `DocumentContract`, without `amendments`. | `200; 400 AlreadyTerminated or invalid, 401, 403 feature, 404, 409 changed, 500` |

`DocumentContractInput` accepts `status`, `counterparty_name`,
`counterparty_taxpayer_id`, `value`, `currency`, `start_date`, `end_date`, `auto_renew`,
`renewal_term_months`, `notice_period_days`, `owner_id`, `metadata`, `external_references`,
`parent_document_id`, `relation_type`, and `updated_at`. All are optional, but at least one key is
required. Nullable fields clear their value. `external_references` replaces the complete list;
`[]` or `null` clears it. `currency` is `BRL` when a `value` is set without one. On creation
`status` may be any value (`expired` needs a past `end_date`, `terminated` an `end_date`);
afterwards only `draft` or `active`.

On a first amendment link, `parent_document_id` identifies any document in the family and
`relation_type` is required as `amendment`, `renewal`, or `termination`; the API resolves the root.
The remaining fields are the delta applied after the related document is certificated. On a pending
link, a null term drops that term from the delta, and `parent_document_id: null` unlinks it. Applied
links are read-only. Send the object's last `updated_at` to prevent a concurrent write from being
overwritten; on a pending link that is the link's own `updated_at`. New terms and a first link have
nothing to have read, so an `updated_at` there answers `409 ContractChanged`.

## Fields (`FieldResource`)

Field definitions are workspace resources. The two validation endpoints accept either the
workspace credential or a signer access code. With `$signerAccessCode` the code travels in the
query, the workspace credential is not sent, and the API applies signer rules (`400` before the
signer's step, `410` once the code closes).

| SDK method | Official operation | Auth | Request | SDK success return | Statuses |
|---|---|---|---|---|---|
| `list($includeInactive, $includeStandard)` | [`GET /v1/accounts/{accountId}/fields`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Faccounts%2F%7BaccountId%7D%2Ffields) | Workspace | Optional boolean query `include_inactive`, `include_standard`. | Unwrapped `Field[]`; not documented as paginated. | `200; 401, 500` |
| `create($type, $name, $options, $idempotencyKey = null)` | [`POST /v1/accounts/{accountId}/fields`](https://api.assinafy.com.br/v1/docs/markdown?method=post&path=%2Fv1%2Faccounts%2F%7BaccountId%7D%2Ffields) | Workspace | Required JSON `name`, `type`; optional `regex` (nullable; it must compile, and only `text`, `personName` and `companyName` values are checked against it, up to 10,000 characters), `is_required`, `is_active`, `choices` and `display`. Optional [`Idempotency-Key`](#additional-resource-methods) header. | Unwrapped `Field`. | `200; 400, 401, 403, 404 or 409 on a repeated key, 500` |
| `get($fieldId)` | [`GET /v1/accounts/{accountId}/fields/{fieldId}`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Faccounts%2F%7BaccountId%7D%2Ffields%2F%7BfieldId%7D) | Workspace | Field path ID. | Unwrapped `Field`. | `200; 401, 404, 500` |
| `update($fieldId, $data)` | [`PUT /v1/accounts/{accountId}/fields/{fieldId}`](https://api.assinafy.com.br/v1/docs/markdown?method=put&path=%2Fv1%2Faccounts%2F%7BaccountId%7D%2Ffields%2F%7BfieldId%7D) | Workspace | Required JSON object; send changes to `name`, `type`, nullable `regex`, `is_active`, `is_required`, `choices` or `display`. | Unwrapped `Field`. | `200; 401, 404, 500` |
| `delete($fieldId)` | [`DELETE /v1/accounts/{accountId}/fields/{fieldId}`](https://api.assinafy.com.br/v1/docs/markdown?method=delete&path=%2Fv1%2Faccounts%2F%7BaccountId%7D%2Ffields%2F%7BfieldId%7D) | Workspace | Field path ID. | Unwrapped empty list. | `200; 401, 404, 500` |
| `validate($fieldId, $value, $signerAccessCode)` | [`POST /v1/accounts/{accountId}/fields/{fieldId}/validate`](https://api.assinafy.com.br/v1/docs/markdown?method=post&path=%2Fv1%2Faccounts%2F%7BaccountId%7D%2Ffields%2F%7BfieldId%7D%2Fvalidate) | Workspace or Signer | Required JSON `{value}`; optional `signer-access-code` query. When present, the SDK sends no workspace credential. | Unwrapped `FieldValidation`. | `200; 400, 401, 403, 404, 410, 500` |
| `validateMultiple($values, $signerAccessCode)` | [`POST /v1/accounts/{accountId}/fields/validate-multiple`](https://api.assinafy.com.br/v1/docs/markdown?method=post&path=%2Fv1%2Faccounts%2F%7BaccountId%7D%2Ffields%2Fvalidate-multiple) | Workspace or Signer | The body is directly a JSON array of required `{field_id, value}` objects; it is not wrapped in another property. An optional `signer-access-code` suppresses workspace credentials. | Unwrapped `FieldValidationResult[]`. | `200; 400, 401, 403, 404, 410, 500` |
| `types()` | [`GET /v1/field-types`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Ffield-types) | Workspace | No parameters. | Unwrapped `FieldType[]`. | `200; 401, 500` |

### Choice and checkbox fields

```php
$field = $client->fields()->create('choice', 'Billing', [
    'choices' => ['Monthly', 'Annual'], 'display' => 'radio', 'is_required' => true,
]);
// POST body includes type=choice, name=Billing and the three options above.
$field = $client->fields()->update($field['id'], ['display' => 'menu']);
// Both calls return the field. After the update the result is
[
    'resource' => 'field_definition', 'id' => 'field-id', 'type' => 'choice',
    'name' => 'Billing', 'choices' => ['Monthly', 'Annual'], 'display' => 'menu',
    'regex' => null, 'is_active' => true, 'is_required' => true, 'is_pre_defined' => false,
    'is_standard' => false, 'is_visible' => true, 'is_read_only' => false,
];
```

Supply 2–20 distinct Windows-1252 labels of up to 100 characters each. Avoid surrounding spaces,
control characters, angle brackets and HTML entities. Use `menu` (default) or `radio`. Assignments
keep their original choices and use the current display mode. Submit one exact label for `choice`,
a JSON boolean for `checkbox` (true when required), and a number or string for `number`.
A standard field cannot change. Other predefined fields allow only `is_active` and `is_required`.
Placed fields cannot switch into or out of `choice` or `checkbox`.

## Signers (`SignerResource`)

These are account-owner operations, not signer-session operations.

| SDK method | Official operation | Auth | Request | SDK success return | Statuses |
|---|---|---|---|---|---|
| `list($page, $perPage, $search, $sort = null)` | [`GET /v1/accounts/{accountId}/signers`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Faccounts%2F%7BaccountId%7D%2Fsigners) | Workspace | Query `search`, `page`, `per-page` and `sort`: `full_name` (default) or `updated_at`, with a `-` prefix for descending. | Envelope with `data: Signer[]` and normalized `pagination`. | `200; 401, 500` |
| `create($fullName, $email, $whatsappPhoneNumber, $governmentId, $idempotencyKey = null)` | [`POST /v1/accounts/{accountId}/signers`](https://api.assinafy.com.br/v1/docs/markdown?method=post&path=%2Fv1%2Faccounts%2F%7BaccountId%7D%2Fsigners) | Workspace | Required `full_name`; optional `email`; optional `whatsapp_phone_number`: values with `+` are normalized locally to E.164, while values without it are interpreted by the API as a Brazilian area code and number first; optional `government_id` — CPF (11 digits) or CNPJ (14 characters, may be alphanumeric), normalized on save. Optional [`Idempotency-Key`](#additional-resource-methods) header. | Unwrapped `Signer`. | `200; 400, 401, 403, 404 or 409 on a repeated key, 500` |
| `get($signerId)` | [`GET /v1/accounts/{accountId}/signers/{signerId}`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Faccounts%2F%7BaccountId%7D%2Fsigners%2F%7BsignerId%7D) | Workspace | Signer path ID. | Unwrapped `Signer`. | `200; 401, 404, 500` |
| `update($signerId, $data)` | [`PUT /v1/accounts/{accountId}/signers/{signerId}`](https://api.assinafy.com.br/v1/docs/markdown?method=put&path=%2Fv1%2Faccounts%2F%7BaccountId%7D%2Fsigners%2F%7BsignerId%7D) | Workspace | Required JSON object containing any of `full_name`, `email`, `whatsapp_phone_number`, `government_id`. Formatted CPF/CNPJ input is accepted; the API normalizes punctuation and preserves alphanumeric CNPJ letters. `null` or `''` clears `email`, `whatsapp_phone_number` or `government_id` (the SDK sends `''` as `null`). [`cancel_previous_links`](SIGNER_DELIVERY.md#correcting-a-signers-contact) (boolean or null) also replaces links already sent through the changed channel without a code. | Unwrapped `Signer`. The response may omit or mask `government_id`; do not rely on an echo. | `200; 400, 401, 403, 404, 500` |
| `delete($signerId)` | [`DELETE /v1/accounts/{accountId}/signers/{signerId}`](https://api.assinafy.com.br/v1/docs/markdown?method=delete&path=%2Fv1%2Faccounts%2F%7BaccountId%7D%2Fsigners%2F%7BsignerId%7D) | Workspace | Signer path ID. | Envelope with `data: []`. | `200; 401, 404, 500` |
| `findByEmail($email)` | Composite over [`GET /v1/accounts/{accountId}/signers`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Faccounts%2F%7BaccountId%7D%2Fsigners) | Workspace | Sends exact email as `search` with `per-page=100`, follows every response page, then matches case-insensitively client-side. | First exact `Signer`, or null. | Same as signer list. |
| `normalizePhoneNumber(string $phone)` | Local static helper | None | Requires an explicit leading `+` and country code; permits spaces, parentheses, periods, and hyphens; resulting number must contain 8–15 digits and start nonzero. | Canonical E.164-style `+{digits}` string. | Throws `ValidationException` locally on ambiguous/invalid input. |

Changing `email` or `whatsapp_phone_number` is rejected with `400` when that channel was already
verified on an in-flight document; certificated documents do not block it. Changing an unverified
channel on an in-flight request rotates its access and verification codes, invalidating earlier
links/OTPs. Call the assignment resend endpoint after such an update. `full_name` remains freely
editable.

Contact updates accept `null` or `''` to clear `email`, `whatsapp_phone_number` or `government_id`;
a whitespace-only `government_id` is rejected, and omitted keys remain unchanged. The channel-change rules above also apply to clearing contact information.
Phone updates use the same E.164/local-Brazilian handling as signer creation.

## Signer session (`SignerSessionResource`)

See [scroll confirmation](SIGNER_DELIVERY.md#scroll-confirmation) for `require_scroll_to_end`
and `400 ScrollToEndRequired`. Email requests can also be signed in a confirmed Assinafy session.
Use `signer_signed_document` for completion. An email verification event may be absent.

These methods act as the end signer and never send the workspace credential. The SDK sends
`signer-access-code` in the query string, as defined by the OpenAPI security scheme. The code is the
one in the signer's signing link (`sendToken()` re-sends that link) or the one an embed-session
exchange returns. Assignment `signing_urls` do not contain the code.

| SDK method | Official operation | Auth | Request | SDK success return | Statuses |
|---|---|---|---|---|---|
| `workflow($accessCode)` | [`GET /v1/signers/workflow`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Fsigners%2Fworkflow) | Verified participant | Signer code query only. | [Role and optional handoff](SIGNER_DELIVERY.md#approvals-and-handoffs). | `200, 400, 401, 403, 410, 500` |
| `approve($accessCode, $scrolledToEnd = false)` | [`POST /v1/signers/approve`](https://api.assinafy.com.br/v1/docs/markdown?method=post&path=%2Fv1%2Fsigners%2Fapprove) | Verified approver | Signer code query. No body by default. Optional JSON `{"scrolled_to_end": true}` after reaching the end. | `[]` | `200, 400, 401, 403, 409, 410, 500` |
| `handoff($accessCode, $documentIds, $fullName, $reason, $email = null, $whatsappPhoneNumber = null)` | [`POST /v1/signers/handoff`](https://api.assinafy.com.br/v1/docs/markdown?method=post&path=%2Fv1%2Fsigners%2Fhandoff) | Verified signer | Signer code query and JSON `{document_ids, full_name, reason, email?, whatsapp_phone_number?}`. Follow the [required channels](SIGNER_DELIVERY.md#approvals-and-handoffs). | `[]` | `200, 400, 401, 403, 409, 410, 500` |
| `self($accessCode)` | [`GET /v1/signers/self`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Fsigners%2Fself) | Signer | Access code query. | Unwrapped `SignerSelf`. | `200; 400, 401, 403 OAuth token instead of the code, 410, 500` |
| `acceptTerms($accessCode)` | [`PUT /v1/signers/accept-terms`](https://api.assinafy.com.br/v1/docs/markdown?method=put&path=%2Fv1%2Fsigners%2Faccept-terms) | Signer | `signer-access-code` query; no request body. Verify Email/WhatsApp first. | Unwrapped `{full_name, email, has_accepted_terms}`. | `200; 400, 401, 410, 500` |
| `stopReminders($accessCode)` | [`PUT /v1/signers/stop-reminders`](https://api.assinafy.com.br/v1/docs/markdown?method=put&path=%2Fv1%2Fsigners%2Fstop-reminders) | Signer | `signer-access-code` query; no request body or prior verification. Stops automatic reminders for the request, or its whole envelope. | Unwrapped empty list. | `200; 400 pending sequential step, 401, 410, 500` |
| `setLanguage($accessCode, $language)` | [`PUT /v1/signers/language`](https://api.assinafy.com.br/v1/docs/markdown?method=put&path=%2Fv1%2Fsigners%2Flanguage) | Signer | `signer-access-code` query; required JSON `{language}`: `pt-BR` or `en` (regional variants such as `en-US` are saved as `en`). Allowed before verification. The choice stays on the signer for later requests in the workspace. | Unwrapped `{language}`. | `200; 400, 401, 410, 500` |
| `verifyCode($accessCode, $verificationCode)` | [`POST /v1/verify`](https://api.assinafy.com.br/v1/docs/markdown?method=post&path=%2Fv1%2Fverify) | Signer | Access code query plus required JSON `{ "verification-code": string }`. | Unwrapped empty list. | `200; 400, 401, 410, 429 too many wrong codes (15 minutes), 500` |
| `confirmData($documentId, $accessCode, $data)` | [`PUT /v1/documents/{documentId}/signers/confirm-data`](https://api.assinafy.com.br/v1/docs/markdown?method=put&path=%2Fv1%2Fdocuments%2F%7BdocumentId%7D%2Fsigners%2Fconfirm-data) | Signer | Required JSON object. Optional `email`, `whatsapp_phone_number`, `has_accepted_terms`; DigitalCertificate requires `has_accepted_terms: true` before opening the document. Name and government ID are ignored here. Access code query. | Unwrapped empty list. | `200; 400, 401, 404, 410, 500` |
| `uploadSignature($accessCode, $type, $imageBytes, $mimeType, $reuse)` | [`POST /v1/signature`](https://api.assinafy.com.br/v1/docs/markdown?method=post&path=%2Fv1%2Fsignature) | Signer | Access code query; `type` (`signature` or `initial`) and optional `reuse: boolean`; required raw `image/png` or `image/jpeg` body. | Unwrapped empty list. | `200; 400 SignatureImageInvalid/SignatureImageBlank, 401, 410, 500` |
| `downloadSignature($accessCode, $type)` | [`GET /v1/signature/{signatureType}`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Fsignature%2F%7BsignatureType%7D) | Signer | Signature type path plus access code query. | Raw image bytes. | `200; 400, 401, 404, 410, 500` |
| `currentDocument($accessCode, $hasAcceptedTerms = null, $documentId = null, $expand = null)` | [`GET /v1/sign`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Fsign) | Signer | Access code query; optional `has_accepted_terms: boolean`, `document_id` (another assigned envelope member), and comma-separated `expand=envelope,require_scroll_to_end`. For DigitalCertificate this query is too late to satisfy the gate; call `confirmData(..., ['has_accepted_terms' => true, ...])` first. | Unwrapped `SigningDocument`. | `200; 400, 401, 404, 409 DocumentNotReady/DocumentClosed, 500` |
| `sign($documentId, $assignmentId, $accessCode, $fields, $scrolledToEnd = false)` | [`POST /v1/documents/{documentId}/assignments/{assignmentId}`](https://api.assinafy.com.br/v1/docs/markdown?method=post&path=%2Fv1%2Fdocuments%2F%7BdocumentId%7D%2Fassignments%2F%7BassignmentId%7D) | Signer | Signer code and optional `scrolled_to_end=true` query. Send `[]` for virtual or a list of `{itemId, fieldId, pageId, value?}` for collect. | Unwrapped `Assignment` as the signer reads it in their document list: no `signing_urls`, only their own `items`, and the other parties' contact details and ID number null. | `200; 400, 401, 404, 409 DocumentNotReady/DocumentClosed, 410, 500` |
| `decline($documentId, $assignmentId, $accessCode, $reason)` | [`PUT /v1/documents/{documentId}/assignments/{assignmentId}/reject`](https://api.assinafy.com.br/v1/docs/markdown?method=put&path=%2Fv1%2Fdocuments%2F%7BdocumentId%7D%2Fassignments%2F%7BassignmentId%7D%2Freject) | Signer | Access code query; required JSON `{decline_reason}`. | Unwrapped empty list. | `200; 400, 401, 404, 410, 500` |
| `identityVerification($accessCode)` | [`GET /v1/signers/identity-verification`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Fsigners%2Fidentity-verification) | Signer | Signer access-code query; no body. | Unwrapped `IdentityVerificationState`. | 200; 400, 401, 410, 500 |
| `startIdentityVerification($accessCode, $consent)` | [`POST /v1/signers/identity-verification`](https://api.assinafy.com.br/v1/docs/markdown?method=post&path=%2Fv1%2Fsigners%2Fidentity-verification) | Signer | Signer access-code query plus `{consent: true}` after explicit consent. Local rejection for false. | Unwrapped `IdentityVerificationSession`; URL is a bearer link and must retain its fragment. | 200; 400 existing live session, 401, 410, 500 |

Only a missing or Expired session can be started. Pending, InReview, Approved, Declined and
Abandoned sessions cannot be restarted. Declined/Abandoned require a new document and assignment;
resends preserve live provider sessions. Billing is once at assignment creation, with no restart fee.
While InReview, the signer may view and sign; account review holds certification.

For virtual assignments, call `confirmData()` and then `sign()` with an empty field list. Collect
assignments need both saved signature and initial images, even without an initial field, then pass
their field entries to `sign()`. Omitted optional/read-only fields are filled by the server; signature,
initial and signatureDate values come from stored images/date. Required items still need a nonempty
submitted value before rendering. Verify Email/WhatsApp before accepting terms. This ordinary sign operation cannot
complete an ICP-Brasil DigitalCertificate signature. The sign-operation prose names `POST /v1/signers/certificate/start` and
`POST /v1/signers/certificate/complete`; OpenAPI contains no operations describing their payloads.
The SDK does not implement that Web PKI browser protocol.

`sign()` and `signMultiple()` answer `400` and sign nothing while the signer has a step left. Read
`ApiException::getErrorCode()` to send them to it:

| Code | Next step |
|---|---|
| `EmailVerificationRequired`, `WhatsappVerificationRequired` | `verifyCode()` with the code the signer received. |
| `IdentityVerificationRequired` | Complete the identity check and wait for its approval. |
| `TermsNotAccepted` | `acceptTerms()`. |
| `SignerDataUnconfirmed` | `confirmData()`. |
| `SignatureMissing`, `InitialsMissing` | `uploadSignature()` with type `signature` or `initial`. |
| `ScrollToEndRequired` | Pass `scrolledToEnd: true` once the signer reaches the end. |
| `DigitalCertificateRequired` | Open the Assinafy signing page; this signer uses their certificate there. |

## Signer documents (`SignerDocumentResource`)

| SDK method | Official operation | Auth | Request | SDK success return | Statuses |
|---|---|---|---|---|---|
| `current($signerId, $accessCode, $expand = null)` | [`GET /v1/signers/{signerId}/document`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Fsigners%2F%7BsignerId%7D%2Fdocument) | Signer | Signer path ID plus access code query; optional `expand=envelope`. | Unwrapped `SigningDocument`. | `200; 400, 401, 404, 500` |
| `get($documentId, $accessCode)` | [`GET /v1/documents/{documentId}`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Fdocuments%2F%7BdocumentId%7D) | Signer | Document path ID plus access code query; no body or workspace credential. | Unwrapped signer-visible `Document`. | `200; 400, 401, 404, 410, 500` |
| `downloadOriginal($documentId, $accessCode)` | [`GET /v1/documents/{documentId}/download/original`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Fdocuments%2F%7BdocumentId%7D%2Fdownload%2Foriginal) | Signer | Document path ID plus access code query; no body or workspace credential. | Raw PDF bytes. | `200; 400, 401, 404, 410, 500` |
| `downloadThumbnail($documentId, $accessCode)` | [`GET /v1/documents/{documentId}/thumbnail`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Fdocuments%2F%7BdocumentId%7D%2Fthumbnail) | Signer | Document path ID plus access code query; original render only. | Raw image bytes. | `200; 304, 400, 401, 404, 410, 503` |
| `downloadPage($documentId, $pageId, $accessCode)` | [`GET /v1/documents/{documentId}/pages/{pageId}/download`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Fdocuments%2F%7BdocumentId%7D%2Fpages%2F%7BpageId%7D%2Fdownload) | Signer | Document/page path IDs plus access code query; original render only. | Raw image bytes. | `200; 304, 400, 401, 404, 410, 503` |
| `list($signerId, $accessCode, $filters)` | [`GET /v1/signers/{signerId}/documents`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Fsigners%2F%7BsignerId%7D%2Fdocuments) | Signer | Signer path ID plus access code query; optional `envelope_id` (only that envelope's documents), `status`, `method`, `search`, `sort`, `page`, `per-page` filters. | Envelope with `data: Document[]` and normalized `pagination`. | `200; 400, 401, 403 another signer's code, 410, 500` |
| `listAsWorkspace($signerId, $filters)` | [`GET /v1/signers/{signerId}/documents`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Fsigners%2F%7BsignerId%7D%2Fdocuments) | Workspace API key or user session (OAuth tokens get 403) | Same query as `list` plus `tags`, without an access code. The signer must belong to the workspace; rejected on a `Configuration::forPublic()` client. | Same as `list`. | `200; 400, 401, 403, 404, 500` |
| `search($signerId, $accessCode, $term, $envelopeId = null, $filters = [])` | [`GET /v1/signers/{signerId}/documents/search`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Fsigners%2F%7BsignerId%7D%2Fdocuments%2Fsearch) | Signer | Signer path ID, access code query, `search` and optional `envelope_id` query. `$filters` accepts `status`, `method`, `sort`, `page` and `per-page` (20 by default, at most 50). | Unwrapped list of the compact document shape (no `assignment` or `pages`). | `200; 400, 401, 403 another signer's code, 410, 500` |
| `searchAsWorkspace($signerId, $term, $envelopeId = null, $filters = [])` | [`GET /v1/signers/{signerId}/documents/search`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Fsigners%2F%7BsignerId%7D%2Fdocuments%2Fsearch) | Workspace API key or user session (OAuth tokens get 403) | Signer path ID, `search` and optional `envelope_id` query, without an access code. `$filters` as in `search`, plus `tags`. The signer must belong to the workspace; rejected on a `Configuration::forPublic()` client. | Same as `search`. | `200; 400, 401, 403, 404, 500` |
| `signMultiple($accessCode, $documentIds, $scrolledToEnd = false)` | [`PUT /v1/signers/documents/sign-multiple`](https://api.assinafy.com.br/v1/docs/markdown?method=put&path=%2Fv1%2Fsigners%2Fdocuments%2Fsign-multiple) | Signer | Signer code and optional `scrolled_to_end=true` query for every document. Send `{document_ids: string[]}` with a nonempty list. | Unwrapped empty list. | `200; 400, 401, 404, 410, 500` |
| `declineMultiple($accessCode, $documentIds, $reason)` | [`PUT /v1/signers/documents/decline-multiple`](https://api.assinafy.com.br/v1/docs/markdown?method=put&path=%2Fv1%2Fsigners%2Fdocuments%2Fdecline-multiple) | Signer | Access code query; required JSON `{document_ids: string[], decline_reason: string}`. | Unwrapped empty list. | `200; 400, 401, 404, 410, 500` |
| `download($signerId, $documentId, $accessCode, $artifact = 'original')` | [`GET /v1/signers/{signerId}/documents/{documentId}/download/{artifactName}`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Fsigners%2F%7BsignerId%7D%2Fdocuments%2F%7BdocumentId%7D%2Fdownload%2F%7BartifactName%7D) | Signer | Signer and document path IDs plus access code query. The API serves only `original` (`403` for any other artifact). The signed copy reaches signers through `signerSession()->sendCertifiedCopy()` or `downloadFromToken()`. | Raw binary bytes. | `200; 302 no access code, 400, 401, 403 non-original artifact, 404, 410, 500` |

### Envelope document selection

`current($signerId, $accessCode, 'envelope')` uses only the signer code and can discover the
envelope before certificate or identity confirmation. `currentDocument()` requires the verified
session and applicable confirmation gates. Both add `envelope: ['id' => 'envelope-id',
'name' => 'Agreement']`, or `null` outside an envelope, to their documented document response.
Closed codes retain this expansion in their reduced metadata response.

```php
$current = $public->signerDocuments()->current('signer-id', $accessCode, 'envelope');
// GET query: ['signer-access-code' => $accessCode, 'expand' => 'envelope']
$selected = $public->signerSession()->currentDocument(
    $accessCode, documentId: 'second-document-id', expand: 'envelope'
);
// GET query: ['signer-access-code' => $accessCode,
//             'document_id' => 'second-document-id', 'expand' => 'envelope']
$matches = $public->signerDocuments()->search('signer-id', $accessCode, 'agreement', 'envelope-id');
// GET query: ['search' => 'agreement', 'envelope_id' => 'envelope-id',
//             'signer-access-code' => $accessCode]
$workspaceMatches = $client->signerDocuments()->searchAsWorkspace('signer-id', 'agreement', 'envelope-id');
// GET query: ['search' => 'agreement', 'envelope_id' => 'envelope-id']
// Both searches return the compact document array documented above, or [] if no matches.
$secondPage = $client->signerDocuments()->searchAsWorkspace(
    'signer-id', 'agreement', filters: ['status' => 'certificated', 'page' => 2, 'per-page' => 50]
);
// GET query: ['page' => 2, 'per-page' => 50, 'status' => 'certificated', 'search' => 'agreement']
// Searches return 20 documents by default, 50 at most. Ask for the next page while a full page comes back.
```

Selection only applies to another document in the code's envelope assigned to this signer;
email/WhatsApp verification is carried to it once. Other codes ignore `document_id`.
Envelope filtering never broadens the signer's permitted document set. Workspace search requires
an API key or OAuth `documents:read` token for the signer's workspace. All calls above send no body.

## Tags (`TagResource`)

Tag list, create and update, plus document tag list, replace and append, accept an optional
comma-separated `expand` query. The request body stays unchanged. Listing applies the expansion
on every page. Reading usage and deleting tags require visibility across all teams (`403` otherwise).

```php
$expand = 'in_use,documents_count,templates_count,default_for_templates_count';
$tags = $client->tags()->list('Legal', $expand);
// GET /accounts/{accountId}/tags with search=Legal, page=1, per-page=50 and expand
[
    ['id' => 'tag-id', 'name' => 'Legal', 'color' => null, 'in_use' => true,
     'documents_count' => 2, 'templates_count' => 1, 'default_for_templates_count' => 0,
     'created_at' => '2026-11-04T12:05:00Z', 'updated_at' => '2026-11-04T12:05:00Z'],
];
```

| SDK method | Official operation | Auth | Request | SDK success return | Statuses |
|---|---|---|---|---|---|
| `list($search, $expand = null)` | [`GET /v1/accounts/{accountId}/tags`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Faccounts%2F%7BaccountId%7D%2Ftags) | Workspace | Optional `search` query. The SDK requests every page (`page`, `per-page=50`) and returns the complete list. | Unwrapped `Tag[]`, flat. | `200; 401, 500` |
| `create($name, $color, $expand = null, $idempotencyKey = null)` | [`POST /v1/accounts/{accountId}/tags`](https://api.assinafy.com.br/v1/docs/markdown?method=post&path=%2Fv1%2Faccounts%2F%7BaccountId%7D%2Ftags) | Workspace | Required `name` (maximum 64 chars after trimming and collapsing whitespace, as the API normalizes it); optional nullable six-character hex `color`, with or without `#`. Optional [`Idempotency-Key`](#additional-resource-methods) header. | Unwrapped `Tag`. Name collision returns 409 without a code. | `200; 400, 401, 403, 404 on a repeated key, 409 duplicate name or IdempotencyKeyInUse, 500` |
| `update($tagId, $data, $expand = null)` | [`PUT /v1/accounts/{accountId}/tags/{tagId}`](https://api.assinafy.com.br/v1/docs/markdown?method=put&path=%2Fv1%2Faccounts%2F%7BaccountId%7D%2Ftags%2F%7BtagId%7D) | Workspace | Required JSON object with optional `name`, nullable `color`. SDK rejects an empty update. | Unwrapped `Tag`. | `200; 400, 401, 404, 500` |
| `delete($tagId, $force)` | [`DELETE /v1/accounts/{accountId}/tags/{tagId}`](https://api.assinafy.com.br/v1/docs/markdown?method=delete&path=%2Fv1%2Faccounts%2F%7BaccountId%7D%2Ftags%2F%7BtagId%7D) | Workspace | Optional `force: boolean` query to detach before deletion. | Unwrapped `{deleted: boolean}`. | `200; 401, 404, 500` |

## Templates (`TemplateResource`)

OpenAPI covers `list()` and `moveToTeam()` for template management. The remaining service routes are
undocumented and may change independently of the specification.

| SDK method | Operation | Auth | Request | SDK success return | Statuses/contract |
|---|---|---|---|---|---|
| `list($page, $perPage, $filters)` | [`GET /v1/accounts/{accountId}/templates`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Faccounts%2F%7BaccountId%7D%2Ftemplates) | Workspace | Query `search`, `status` (comma-separated), `tags`, `sort`, `page`, `per-page`. | Envelope with `data: Template[]` and normalized `pagination`. | `200; 401, 500` |
| `moveToTeam($templateId, $teamId)` | `PUT /v1/accounts/{accountId}/templates/{templateId}/team` | Workspace, OAuth `templates:write` | [Team filing](WORKSPACE.md#filing-documents-and-envelopes-under-a-team), `{"team_id":"team-id"}` or `{"team_id":null}`. | Unwrapped `Template`. | `200; 400, 401, 403, 404, 500` |
| `create($filePath)` | `POST /v1/accounts/{accountId}/templates` | Workspace | Undocumented multipart `file` (PDF, DOC, DOCX or ODT); SDK applies the same preflight as document upload. | Unwrapped `Template`. | **Absent from OpenAPI; subject to change.** |
| `get($templateId)` | `GET /v1/accounts/{accountId}/templates/{templateId}` | Workspace | Template path ID. | Unwrapped `Template`, including roles, pages, and `default_document_tags`. | **Absent from OpenAPI; subject to change.** |
| `update($templateId, $data)` | `PUT /v1/accounts/{accountId}/templates/{templateId}` | Workspace | Undocumented editable subset `{name, document_name, message}`. | Unwrapped `Template`. | **Absent from OpenAPI; subject to change.** |
| `delete($templateId)` | `DELETE /v1/accounts/{accountId}/templates/{templateId}` | Workspace | Template path ID. | Unwrapped success data. | **Absent from OpenAPI; subject to change.** |
| `downloadPage($templateId, $pageId)` | `GET /v1/accounts/{accountId}/templates/{templateId}/pages/{pageId}/download` | Workspace | Template/page path IDs. | Raw rendered image bytes. | **Absent from OpenAPI; subject to change.** |
| `waitUntilReady($templateId, $maxWaitSeconds, $pollIntervalSeconds)` | Composite over undocumented template `get()` | Workspace | Polls the template ID until `ready`, `failed`/`processing_failed`, or timeout. | Unwrapped `Template` when ready. | Local/composite helper. |

The `Template` schema includes `default_document_tags` for a single-template response even though
the corresponding single-template operation is absent from OpenAPI.

## Webhooks (`WebhookResource`)

An account can register 1 endpoint, or up to 3 on paid plans; every active endpoint subscribed to
an event receives it independently. The subscription methods (`register`, `get`, `deactivate`,
`activate`) act on the account's oldest endpoint.

| SDK method | Official operation | Auth | Request | SDK success return | Statuses |
|---|---|---|---|---|---|
| `listEndpoints($url = null)` | [`GET /v1/accounts/{accountId}/webhooks/endpoints`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Faccounts%2F%7BaccountId%7D%2Fwebhooks%2Fendpoints) | Workspace (`account:read`) | Account path and optional exact `url` query. | Unwrapped `WebhookEndpoint[]`, oldest first. | `200; 401, 500` |
| `createEndpoint($url, $email, $events = [], ?$name = null, $isActive = true, $signingEnabled = false)` | [`POST /v1/accounts/{accountId}/webhooks/endpoints`](https://api.assinafy.com.br/v1/docs/markdown?method=post&path=%2Fv1%2Faccounts%2F%7BaccountId%7D%2Fwebhooks%2Fendpoints) | Workspace (`webhooks:write`) | Required JSON `{url, email, events}`, plus `is_active`, `signing_enabled` and, when not null, `name`. New URLs require HTTPS. Empty SDK events selects `DEFAULT_EVENTS`. | Unwrapped `WebhookEndpoint`, plus `secret` when signing is enabled. | `200; 400 duplicate/invalid URL, 401, 403 past the plan's endpoint limit, 500` |
| `getEndpoint($endpointId)` | [`GET /v1/accounts/{accountId}/webhooks/endpoints/{endpointId}`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Faccounts%2F%7BaccountId%7D%2Fwebhooks%2Fendpoints%2F%7BendpointId%7D) | Workspace (`account:read`) | Endpoint path ID. | Unwrapped `WebhookEndpoint`. | `200; 401, 404, 500` |
| `updateEndpoint($endpointId, $changes)` | [`PUT /v1/accounts/{accountId}/webhooks/endpoints/{endpointId}`](https://api.assinafy.com.br/v1/docs/markdown?method=put&path=%2Fv1%2Faccounts%2F%7BaccountId%7D%2Fwebhooks%2Fendpoints%2F%7BendpointId%7D) | Workspace (`webhooks:write`) | Non-empty partial JSON of `url`, `email`, `events` (`[]` accepted), `name`, `is_active`, `signing_enabled`; changed URLs require HTTPS. Event keys are reindexed to send a JSON array. `signing_enabled: true` generates a secret when the endpoint has none and keeps the current one otherwise; `false` discards it. Setting `is_active: true` lifts a delivery hold. | Unwrapped `WebhookEndpoint`, plus `secret` only when this request turned signing on. | `200; 400, 401, 404, 500` |
| `deleteEndpoint($endpointId)` | [`DELETE /v1/accounts/{accountId}/webhooks/endpoints/{endpointId}`](https://api.assinafy.com.br/v1/docs/markdown?method=delete&path=%2Fv1%2Faccounts%2F%7BaccountId%7D%2Fwebhooks%2Fendpoints%2F%7BendpointId%7D) | Workspace (`webhooks:write`) | Endpoint path ID. | `[]`. | `200; 401, 404, 500` |
| `deleteEndpointByUrl($url)` | [`DELETE /v1/accounts/{accountId}/webhooks/endpoints`](https://api.assinafy.com.br/v1/docs/markdown?method=delete&path=%2Fv1%2Faccounts%2F%7BaccountId%7D%2Fwebhooks%2Fendpoints) | Workspace (`webhooks:write`) | Required exact `url` query; no body. | `[]`. | `200; 400 missing URL, 401, 404 no matching endpoint, 500` |
| `endpointSecret($endpointId)` | [`GET /v1/accounts/{accountId}/webhooks/endpoints/{endpointId}/secret`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Faccounts%2F%7BaccountId%7D%2Fwebhooks%2Fendpoints%2F%7BendpointId%7D%2Fsecret) | API key or user token; not OAuth | Endpoint path ID. | The `whsec_` secret string from `data.secret`. | `200; 400 signing disabled, 401, 404, 500` |
| `rotateEndpointSecret($endpointId, $keepPrevious = false)` | [`POST /v1/accounts/{accountId}/webhooks/endpoints/{endpointId}/secret/rotate`](https://api.assinafy.com.br/v1/docs/markdown?method=post&path=%2Fv1%2Faccounts%2F%7BaccountId%7D%2Fwebhooks%2Fendpoints%2F%7BendpointId%7D%2Fsecret%2Frotate) | Workspace (`webhooks:write` for OAuth) | `keep_previous: bool`; false replaces the previous secret immediately, true retains its signature for 24 hours. See [rotation metadata and test deliveries](WORKSPACE.md). | The new `whsec_` secret string. | `200; 400 signing disabled, 401, 404, 500` |
| `register($url, $email, $events, $isActive)` | [`PUT /v1/accounts/{accountId}/webhooks/subscriptions`](https://api.assinafy.com.br/v1/docs/markdown?method=put&path=%2Fv1%2Faccounts%2F%7BaccountId%7D%2Fwebhooks%2Fsubscriptions) | Workspace | Required JSON `{events: string[], is_active: boolean, url: URI, email: email}`. New or changed URLs require HTTPS. Empty SDK events selects `DEFAULT_EVENTS`. | Unwrapped `WebhookSubscription`. | `200; 400, 401, 500` |
| `get()` | [`GET /v1/accounts/{accountId}/webhooks/subscriptions`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Faccounts%2F%7BaccountId%7D%2Fwebhooks%2Fsubscriptions) | Workspace | Account path only. | Unwrapped `WebhookSubscription`, or null when the returned data is empty. | `200; 401, 500` |
| `deactivate()` | [`PUT /v1/accounts/{accountId}/webhooks/inactivate`](https://api.assinafy.com.br/v1/docs/markdown?method=put&path=%2Fv1%2Faccounts%2F%7BaccountId%7D%2Fwebhooks%2Finactivate) | Workspace | No body. | Unwrapped `WebhookSubscription`. | `200; 401, 500` |
| `activate()` | Composite over [`GET`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Faccounts%2F%7BaccountId%7D%2Fwebhooks%2Fsubscriptions) and [`PUT /v1/accounts/{accountId}/webhooks/subscriptions`](https://api.assinafy.com.br/v1/docs/markdown?method=put&path=%2Fv1%2Faccounts%2F%7BaccountId%7D%2Fwebhooks%2Fsubscriptions) | Workspace | Reads the stored subscription and re-sends it with `is_active=true`; throws when no URL is configured. | Unwrapped `WebhookSubscription`. | Combined get/update behavior. |
| `eventTypes()` | [`GET /v1/webhooks/event-types`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Fwebhooks%2Fevent-types) | Workspace | No parameters. | Unwrapped `WebhookEventType[]`. | `200; 401, 500` |
| `dispatches($filters)` | [`GET /v1/accounts/{accountId}/webhooks`](https://api.assinafy.com.br/v1/docs/markdown?method=get&path=%2Fv1%2Faccounts%2F%7BaccountId%7D%2Fwebhooks) | Workspace | Query `endpoint_id`, `event`, `delivered: "true"\|"false"`, Unix `from`, Unix `to`, `sort` (`created_at` or `delivered`, `-` for descending; default `-created_at`), `page`, `per-page`. | Envelope with `data: WebhookDispatch[]` and normalized `pagination`. | `200; 401, 500` |
| `retryDispatch($dispatchId)` | [`POST /v1/accounts/{accountId}/webhooks/{historyId}/retry`](https://api.assinafy.com.br/v1/docs/markdown?method=post&path=%2Fv1%2Faccounts%2F%7BaccountId%7D%2Fwebhooks%2F%7BhistoryId%7D%2Fretry) | Workspace | Dispatch history path ID. | Unwrapped new `WebhookDispatch`. | `200; 400, 401, 404, 500` |

## Schema dictionary

Capitalized names in every **SDK success return** cell resolve here. This dictionary also includes
`DisplaySettings`, the shared request component used by collect-assignment field placements.

Operations above refer to the shared response schemas below. `?` means nullable. Open objects are intentionally shown as `object`: the official schema does not constrain their inner properties.

### Transport and authentication schemas

| Schema | Fields |
|---|---|
| `Envelope` | `status: integer`, `message: string`. Operations add their own `data` property; some success envelopes have no data. |
| `ErrorEnvelope` | `status: integer`, `message: string`, `data: object?`. |
| `OAuthTokenRequest` | Required `grant_type`, `client_id`; authorization-code fields `code`, `redirect_uri`, `code_verifier`; refresh field `refresh_token`; optional `client_secret` for confidential clients and `resource`. Internal-only token exchange additionally uses `subject_token`, `subject_token_type`, `requested_token_type`; ordinary clients cannot use it and the SDK exposes no exchange helper for that grant. |
| `OAuthRevokeRequest` | Required `token`, `client_id`; optional `token_type_hint: access_token\|refresh_token` and confidential-client `client_secret`. |
| `AuthUser` | `id`, `name`, `email`, `telephone?`, `government_id?`, `is_email_verified`, `is_password_set`, `is_mfa_enabled`, `has_accepted_terms`, `language?: "pt-BR"\|"en"`, `created_at`, `to_be_deleted_at?`. Dates are ISO-8601 date-times. |
| `AuthAccount` | `id`, `name`, `roles: string[]`, `is_delete_allowed: boolean`, `created_at`. |
| `NotificationPreferences` | 16 boolean keys: `DocumentCompleted`, `SignerDeclined`, `DocumentCancelled`, `DocumentAboutToExpire`, `DocumentExpired`, `DocumentExpirationReset`, `DocumentProcessingFailed`, `TemplateProcessingFailed`, `SignerWhatsappFailed`, `SignerEmailFailed`, `ContractRenewalNotice`, `ContractExpiring`, `ContractExpired`, `ContractRenewed`, `PlanLimitNear`, `PlanLimitReached`. All are returned and default to true. |

### Account, signer, and tag schemas

| Schema | Fields |
|---|---|
| `Account` | `resource`, `id`, `name`, `primary_color?`, `secondary_color?`, `notification_sender_type: "User"\|"Account"`, `roles: string[]`, `require_mfa: boolean`, `is_delete_allowed`, `limits: {webhook_endpoints: integer}` (only from `get()`, not in lists; more keys may be added), `signing_features` (only with `expand=signing_features`: booleans `DigitalCertificate`, `VerificationIdDocumentFaceMatchBasic`, `WhatsappNotification`, `VerificationBypass`, `Embed`, `Teams`), `created_at`. |
| `AccountTheme` | `account_name`, `primary_color`, `secondary_color`, `logo?`. Colors omit the leading `#` and fall back to the platform defaults; `logo` is an absolute URL, or `null` when the account has no logo. |
| `Signer` | `resource`, `id`, `full_name`, `email?`, `whatsapp_phone_number?`, `government_id?`, `has_accepted_terms`, `language?: "pt-BR"\|"en"` (set by the signer through `setLanguage()`). `government_id` is the normalized CPF (11 digits) or CNPJ (14 characters; may be alphanumeric); create and update payloads accept it with or without formatting, and the server saves the normalized value. |
| `SignerSelf` | Every `Signer` field plus `has_signature`, `has_initial`, `is_signature_reusable`, `verification_method` (this signature request's). |
| `Tag` | `resource?`, `id`, `name`, `color?`, `in_use?`, `documents_count?`, `templates_count?`, `default_for_templates_count?`, `created_at`, `updated_at`. Color is six-character hex without `#`. |
| `Team` | `resource`, `id`, `name` (at most 64 characters), `visibility: "team"\|"sender"`, `member_ids: string[]`, `created_at`, `updated_at`. |
| `AccountIdentity` | `resource`, `id`, `name`, `taxpayer_id` (CPF, or CNPJ that may be alphanumeric), `phone_number`, `email`, `municipal_inscription?`, `state_inscription?`, `company?`, `observation?`, `address: {line1, line2?, house_number, neighborhood, city?, state?, postal_code}`, `created_at?`, `updated_at?`. Every field is `null` before an identity is saved. |

### Document schemas

| Schema | Fields |
|---|---|
| `Document` | `resource` (single responses), `id`, `account_id`, `template_id?`, `team_id?` (`null` when the whole workspace sees it), `name`, `status`, `artifacts: object`, `is_closed`, `awaiting_certification?: bool` (only on expanded search results when requested), `signing_url`, `verification_code?`, `verification_url?` (both `null` until `certificated`), `decline_reason?`, `declined_by: Signer?`, `tags: {id,name,color?}[]`, `assignment: Assignment?`, `pages: DocumentPage[]`, `envelope_id?` and `envelope: {id,name}?` (only with `expand` on `get()`), `has_contract` (only on `get()` by the workspace; a missing key means unknown), `created_at`, `updated_at`. |
| `DocumentPage` | `id`, `number: integer`, `height: integer`, `width: integer`, `download_url`. |
| `SigningDocument` | An open code may include `require_scroll_to_end: boolean` on expansion. Every `Document` field plus `current_signer` (`Signer` plus `verification_method`, `notification_methods?`, `completed`), `is_signer_access_closed: boolean`, `certified_copy: {available, notification_method: Email\|Whatsapp?, resends_left: integer?}`. The assignment carries only this signer's items and leaves out the other signers, `signing_urls`, copy receivers and `summary`. Once the code is closed, only `id`, `name`, `status`, these three, and `envelope` when requested. |
| `DocumentStatus` | `code`, `deletable: boolean`. Catalog codes: `uploading`, `uploaded`, `metadata_processing`, `metadata_ready`, `expired`, `certificating`, `certificated`, `rejected_by_signer`, `pending_signature`, `pending_identity_review`, `rejected_by_user`, `failed`. `ready` is not a document status, so `DocumentResource::STATUS_READY` is deprecated. |
| `DocumentVerification` | `hash`, `id?`, `agreement_code?: string?` (the agreement code printed on the certificate; may be absent or null, so read it with `$result['agreement_code'] ?? null`), `status?`, `page_count: string?`, `signer_count: string?`, `completed_count: integer?` (both counts null for a document sent with `hide_signer_count`), `completed_at?`, `certificated_at?` (when certification was recorded; `null` when unknown), `verified_at`, `is_valid`, `message`, `erased_at: string?` (erasure timestamp or null). Note that the published types of page and signer count are strings. |
| `DocumentActivity` | `id: integer`, `event`, `message`, `payload: object?`, `origin: {ip, user-agent, location?}?` where `location` has any of the strings `city`, `region`, `region_code`, `postal_code`, `country`, `continent`, `latitude`, `longitude`, `timezone` and `metro_code`, `created_at` ISO-8601 date-time. |
| `DocumentStatsRow` | `period`, `documents_uploaded`, `documents_sent`, `signature_requests`, `signature_requests_notification_email`, `signature_requests_notification_whatsapp`, `signature_requests_verification_email`, `signature_requests_verification_whatsapp`, `signature_requests_verification_digital_certificate`, `signature_requests_viewed`, `signature_requests_completed`, `documents_certified`; all metrics except `period` are integers. |

`period` is `YYYY-MM` for monthly series or `YYYY-MM-DD` for daily series, and the series is
zero-filled without gaps. The two `signature_requests_notification_*` counters form a channel
breakdown. A signer notified on more than one channel counts once in each channel, so the counters
sum to at least `signature_requests`. The three `signature_requests_verification_*` counters are
mutually exclusive and always sum to `signature_requests`.

### Contract schemas

| Schema | Fields |
|---|---|
| `DocumentContract` | `resource: document_contract`, `document_id`, `status: draft\|active\|expired\|terminated`, `counterparty_name?`, `counterparty_taxpayer_id?`, `value: number?`, `currency?`, `start_date?`, `end_date?`, `auto_renew`, `renewal_term_months: integer?`, `notice_period_days: integer?`, `term: integer`, `owner_id?`, `metadata: object?`, `external_references: {system,id}[]?`, optional expanded `document: Document`, `amendments: DocumentContractAmendment[]` (only on `get()` and `related()`, never on lists or write responses), `created_at`, `updated_at`. |
| `DocumentContractAmendment` | `resource: document_contract_amendment`, `document_id`, `document_name`, `parent_document_id`, `relation_type: amendment\|renewal\|termination`, `number: integer?`, `status: pending\|applied`, `document_status`, `apply_error?`, `currency?`, `terms: object?`, `changes: object?`, `applied_at?`, `created_at`, `updated_at`. |
| `DocumentContractInput` | Optional `status`, `counterparty_name?`, `counterparty_taxpayer_id?`, `value?`, `currency?`, `start_date?`, `end_date?`, `auto_renew`, `renewal_term_months?`, `notice_period_days?`, `owner_id?`, `metadata?`, `external_references?`, `parent_document_id?`, `relation_type`, `updated_at`. A request must contain at least one field. |

### Assignment schemas

| Schema | Fields |
|---|---|
| `Assignment` | `resource`, `id`, `document_id`, `sender_email`, `method: "virtual"\|"collect"`, `expires_at?`, `message?`, `signers: AssignmentSigner[]`, `copy_receivers: object[]`, `items: AssignmentItem[]`, `summary: AssignmentSummary`, `signing_urls: SigningUrl[]`, `created_at`; `hide_signers: true` and `hide_signer_count: true` only when sent with them. |
| `IdentityVerificationState` | `can_start: boolean`, `status: string?`, `url: string?` (Pending only), `expires_at: date-time?`, `completed_at: date-time?`. |
| `IdentityVerificationSession` | `id: string`, `url: string`, `expires_at: date-time?`. Open the capture URL unchanged, including `#t=`; keep this bearer link out of logs and browser storage. |
| `SignerIdentityReview` | `id`, `status: Pending\|InReview\|Approved\|Declined\|Expired\|Abandoned`, `provider: AssinafyVerify`, `verification_method: IdDocumentFaceMatchBasic`, `reason_codes: {code,description}[]`, `evidence_available: boolean`, `expected: {name?,cpf?}?`, `document: {type?,name?,cpf?}?`, `matches: {cpf: boolean?,name: number?,birth_date: boolean?}?`, `checks: {name,result,score: number?,reasons: string[]}[]`, `images: string[]`, `ruleset_version?`, `evidence_sha256?`, `reviewed_by: {id,name}?`, `reviewed_at: date-time?`, `review_note?`, `completed_at: date-time?`. Images exist only during InReview. Provider-approved evidence without review is in the signer_identity_verified activity. |
| `AssignmentSigner` | Every `Signer` field plus `verification_method?`, `notification_methods: string[]?`, `step: integer?`, `notified: boolean?`, `identity_verification_status: Pending\|InReview\|Approved\|Declined\|Expired\|Abandoned?`, `completed: boolean?`, `notification_history: NotificationHistoryEntry[]?`. |
| `NotificationHistoryEntry` | `event`, `status: "sent"\|"delivered"\|"opened"\|"failed"` (furthest stage reached), `error_code: MailboxFull\|AddressNotFound\|AddressSuppressed\|ContentRejected\|MarkedAsSpam\|NotOnWhatsapp\|RecipientRestricted\|NotSent\|Unknown?` and `error_message?` (only when `failed`), `sent_at: date-time?`, `failed_at: date-time?`. |
| `DisplaySettings` | Required `left: number >= 0`, `top: number >= 0`, `width: number > 0`, `height: number > 0`, `fontSize: number > 0`; optional `fontFamily: string`, `backgroundColor: string`. Geometry is in 150-DPI page-image pixels from the upper-left corner and must remain within the page. |
| `AssignmentItem` | `id`, `page: DocumentPage?`, `signer: object?` (`null` once the contact is deleted), `field: object?`, `field_name: string?` (the label this document gave the field, already in `field.name`), `display_settings: DisplaySettings\|[]\|""\|null`, `value` (`null` until completed), `completed: boolean`. Numbers in `display_settings` come back as text when sent as text; items with no place on a page, as in `virtual`, have it empty. `value` is text for most fields, a boolean for a `checkbox`, a number when sent as one, `SIGNED` for a `virtual` signature, and possibly a list or object for `signature` and `initial`. |
| `AssignmentSummary` | `signer_count: integer`, `completed_count: integer`, `signers: Signer[]`, each with `completed: boolean`. |
| `SigningUrl` | `signer_id`, `url: string?`, `embedded: boolean`. With Email the URL is a page where the signer asks for their invitation again; it is `null` for a signer notified only by WhatsApp and for an embedded signer. It has no access-code field, and the URL must not be parsed as if one were present. |
| `CostEstimate` | `documents: integer`, `credits: number`, `needs_extra_document`, `extra_document_cost: number`, `total_credits: number`, `breakdown: CostEstimateBreakdownItem[]`, `document_balance: number`, `credit_balance: number`, `has_sufficient_resources`, `blocking_reason?`, `message?`. |
| `CostEstimateBreakdownItem` | `code`, `name`, `cost: number`, `quantity: integer`, `unit_cost: number`. |
| `ResendCostEstimate` | `total: number`, `breakdown: {code, name, cost: number}[]`, `credit_balance: number?` (`null` when unlimited), `has_sufficient_credits: boolean`. |

`CostEstimate.blocking_reason` is one of `PendingPayment`, `InsufficientDocuments`, or
`InsufficientCredits`. Use the returned `unit_cost`, `quantity` and `cost` values for current prices.
`credits` sums the breakdown; `total_credits` also includes `extra_document_cost` when
`needs_extra_document` is true. An envelope consumes one document allowance; notification and
biometric verification are priced once per signer, while DigitalCertificate is priced per signed
document. Balances can be null when unlimited. Estimates do not reserve resources.

A resend estimate returns the following SDK value for Email notifications. Use
`has_sufficient_credits` to decide whether to resend:

```php
[
    'total' => 0,
    'breakdown' => [
        ['code' => 'NotificationEmailResend', 'name' => 'Email Notification Resend', 'cost' => 0],
    ],
    'credit_balance' => 0,
    'has_sufficient_credits' => true,
]
```

### Field schemas

| Schema | Fields |
|---|---|
| `Field` | `resource`, `id`, `name`, `type`, `regex?`, `choices?: string[]`, `display?: menu or radio`, `is_pre_defined`, `is_active`, `is_required`, `is_standard`, `is_read_only`, `is_visible`. |
| `FieldType` | `type`, `name`. |
| `FieldValidation` | `type`, `success: boolean`, `error_message`. |
| `FieldValidationResult` | `field_id`, `type`, `success: boolean`, `error_message`. |

### Template schemas

| Schema | Fields |
|---|---|
| `Template` | `resource`, `id`, `team_id?`, `name`, `document_name?`, `message?`, `status`, `pages: TemplatePage[]`, `roles: TemplateRole[]`, `tags: {id,name}[]`, `default_document_tags: {id,name}[]`, `created_at`, `updated_at`. |
| `TemplatePage` | `id`, `number`, `height`, `width`, `download_url`, `fields: TemplateFieldPlacement[]`. |
| `TemplateFieldPlacement` | `id`, `field_id`, `role_id`, `label`, `display_settings: object`, `created_at`, `updated_at`. |
| `TemplateRole` | `id`, `name`, `assignment_type: Editor\|Signer\|CopyReceiver`, `created_at`, `updated_at`. |

Template status is one of `Uploading`, `Uploaded`, `Processing`, `Ready`, or `Failed`; readiness checks accept either casing.

### Webhook schemas

| Schema | Fields |
|---|---|
| `WebhookEndpoint` | Single responses add `resource`; all responses include `id`, `name: string?`, `url`, `email`, `events: string[]`, `is_active`, `is_held`, `held_since?`, `signing_enabled`, `created_at`, `updated_at`. |
| `WebhookEndpointSecret` | `secret: string`, a `whsec_` prefix followed by the base64-encoded HMAC key. Secret reads and rotation return this object inside `data`; SDK methods return the string. |
| `WebhookSubscription` | `events: string[]`, `is_active`, `is_held`, `held_since: integer?` (Unix seconds; `null` while deliveries run), `url?`, `email?`, `updated_at?`. |
| `WebhookDispatch` | `resource`, `id`, `event`, `activity_id: integer`, `endpoint_id?`, `endpoint?`, `payload: object?`, `delivered`, `webhook_id?`, `attempt: integer?`, `kind: scheduled\|probe\|manual`, `will_retry`, `duration_ms: integer?` (`null` when no request was sent), `http_status: integer?`, `response_body?`, `error?`, `created_at`, `updated_at`. `response_body` is cut at 2,000 bytes and then ends in `... (truncated)`; it is `null` unless the requester owns the workspace. |
| `WebhookEvent` | Required `id: integer`, `event: string`, `created_at: integer` Unix seconds, `subject: object`, `object: object`, `account_id: string`; nullable `message`, `payload: object?`, `origin: {ip,user-agent}?`. See the complete incoming body and event catalog below. |
| `WebhookEventType` | `id`, `description`. |
| `WhatsappNotification` | `sent_at: date-time`, `header`, `body`, `buttons: {text}[]`, `phone_number`, `signer_id`. |

### Inline success and restriction shapes

These response data objects are defined directly on operations rather than as reusable components:

- Resend result: `{is_sent: boolean, document_id: string, signer_id: string}`.
- Document tag detach: `{detached: boolean}`.
- Tag deletion: `{deleted: boolean}`.
- Password change/reset responses: `{email: string}`.
- Sign-assignment response: the `Assignment` as the signer reads it, with no `signing_urls`, only their own `items`, and the other parties' contact details and ID number null.
- Successful deletion responses: empty array `[]`.
- Account deletion restriction error: `restrictions[]` containing `code`, `message`, and `account_ids[]`; code is `ActivePaidSubscription` or `PendingDocuments`.

## Incoming webhook delivery contract

Webhook deliveries are outbound requests from Assinafy to every active endpoint subscribed to the event; each endpoint is delivered to independently with its own failure count. They are separate from the webhook-management operations above.

| Property | Published behavior |
|---|---|
| Method and media type | `POST`, `Content-Type: application/json`, `Connection: close`. |
| Success | Any 2xx response. |
| Attempts | Up to six attempts per event, approximately ten minutes apart, for connection failures, timeouts, 408, 429, and 5xx responses. Other HTTP responses are final. |
| Delivery hold | After ten failed deliveries in a row, the endpoint is held. The oldest missed event is probed after about 3, 15, and 60 minutes, then every 6 hours. A successful probe or manual retry lifts the hold of an active endpoint and delivers the backlog oldest first; sending `url` for an active endpoint or setting `is_active: true` also lifts it. An event whose automatic attempts already ended is not sent again: use `retryDispatch()`. |
| Response capture | The first 2,000 bytes of the response body are stored; a longer one ends in `... (truncated)`. Dispatch entries are retained for seven days. |
| `webhook-id` header | Message ID, identical on every attempt of the same event to the same endpoint; the deduplication key. |
| `webhook-timestamp` header | Unix timestamp (seconds) of the attempt. |
| `webhook-signature` header | Present when the endpoint has `signing_enabled`: space-separated `v1,<base64 HMAC-SHA256>` entries following Standard Webhooks. Verify with `WebhookEventParser::verifySignature()`. |

### Incoming body

```text
id          integer activity ID; prefer the webhook-id header for deduplication
event       event code
message     string|null
payload     object|null, event-specific
origin      {ip: string|null, user-agent: string|null, location?: object}|null
created_at  integer Unix timestamp in seconds
subject     polymorphic resource object
object      polymorphic resource object with expanded relationships
account_id  owning account ID
```

`origin.location` holds any known `city`, `region`, `region_code`, `postal_code`, `country`,
`continent`, `latitude`, `longitude`, `timezone` and `metro_code`, all strings. It is personal data
of whoever acted: store only what you need.

`subject` and `object` include a `type` of `User`, `Signer`, `Account`, `Document`, or `Template`,
or `ActivityEventSubscription` (a webhook endpoint) in a `webhook_test` delivery.
Account payloads omit the `integration` relationship. `WebhookEventParser` accepts these
polymorphic objects without imposing a fixed resource shape.

### Event catalog

| Event | Subject → object | Published payload keys |
|---|---|---|
| `document_uploaded` | User → Document | none |
| `document_metadata_ready` | User → Document | none |
| `document_prepared` | User → Document | none |
| `assignment_created` | User → Document | `user_name`, `user_email`, `user_telephone` |
| `document_ready` | Account → Document | none |
| `document_processing_failed` | Account → Document | `error_message` |
| `document_expiring` | Document → Document | none; sent once per deadline, under 24 hours before it |
| `document_expired` | Document → Document | none; the document is now `expired` |
| `document_contract_updated` | User or Account → Document | `user_name` for a user change, `end_date`, `changed` |
| `document_contract_renewal_notice` | Account → Document | `end_date` |
| `document_contract_expiring` | Account → Document | `days_before`, `end_date` |
| `document_contract_expired` | Account → Document | `end_date`, `changed` |
| `document_contract_renewed` | User or Account → Document | optional `user_name`, `end_date`, `changed` |
| `document_contract_terminated` | User → Document | `user_name`, `reason`, `end_date`, `changed` |
| `document_contract_amended` | User or Account → parent Document | related `document_id`, `relation_type`, `number`, `changes`, `end_date`, `changed`, optional `user_name` |
| `document_contract_amendment_updated` | User → related Document | `user_name`, `parent_document_id`, `relation_type`, `terms`, `changed` |
| `signature_requested` | User → Document | `signer_full_name`, `signer_email`, `signer_whatsapp_phone_number`, `notification_method` (`email`, `whatsapp` or `bypass`) |
| `signature_reminder_sent` | Document → Document | `signer_full_name`, `signer_email`, `signer_whatsapp_phone_number`, `notification_method` (`email` or `whatsapp`); one per method sent, for manual resends and automatic `reminder` e-mails |
| `signature_request_delivered` | Signer → Document | `signer_full_name`, `signer_email`, `signer_whatsapp_phone_number`, `notification_method` (`email`); an e-mailed invitation or reminder reached the mailbox; webhooks only |
| `signature_request_opened` | Signer → Document | same keys as `signature_request_delivered`; the e-mail was opened or a link clicked (approximate); webhooks only |
| `signature_request_delivery_failed` | Signer → Document | `signer_full_name`, `signer_email`, `signer_whatsapp_phone_number`, `notification_method` (`whatsapp` or `email`); bounce, rejection or spam report, with the reason as an `error_code` in the signer's `notification_history` |
| `signer_created` | User → Signer | `signer_full_name` |
| `signer_email_verified` | Signer → Document | `signer_full_name`, `signer_email` |
| `signer_whatsapp_verified` | Signer → Document | `signer_full_name`, `signer_whatsapp_phone_number` |
| `signer_data_confirmed` | Signer → Document | `signer_full_name`, `signer_email`, `signer_whatsapp_phone_number`, `verification_method` |
| `signer_viewed_document` | Signer → Document | `signer_full_name` |
| `document_approved` | Signer → Document | `signer_full_name` |
| `approval_rejected` | Signer → Document | `signer_full_name`, `reason` |
| `signer_handoff` | Signer → Document | `signer_full_name`, `replacement_name`, `sender_name`, `sign_as`, `reason` |
| `signer_replaced` | User → Document | `signer_full_name`, `replacement_name`, `sender_name`, `sign_as`, `reason` |
| `signer_identity_verified` | Signer → Document | `signer_full_name`, `evidence` when available |
| `signer_identity_verification_failed` | Signer → Document | `signer_full_name`, `reason` (`provider_declined`, `identity_binding_failed`, `workflow_capability_mismatch`, `reviewer_rejected`) |
| `signer_identity_review_required` | Signer → Document | `signer_full_name`, `reason_codes` |
| `signer_identity_review_approved` | Signer → Document | `signer_full_name`, `reviewer_id`, `reviewer_name`, `reason_codes` |
| `signer_identity_review_rejected` | Signer → Document | `signer_full_name`, `reviewer_id`, `reviewer_name`, `note` (HTML-escaped) |
| `signer_signed_document` | Signer → Document | `signer_full_name`; a digital-certificate signer adds `verification_method` (`DigitalCertificate`), `certificate_holder`, `certificate_type`, `cpf`, `cnpj`, `serial_number`, `issuer`, `signed_at` (Unix time) |
| `signer_rejected_document` | Signer → Document | `signer_full_name` |
| `user_rejected_document` | User → Document | `user_name` |
| `template_created` | User → Template | none |
| `template_processed` | User → Template | none |
| `template_processing_failed` | Account → Template | `error_message` |

`assignment_created` and `document_metadata_ready` have no guaranteed order in the virtual pre-metadata flow. Consumers must tolerate new event fields and unknown event codes. Use `WebhookResource::EVENT_*` constants for known events and `eventTypes()` for the current catalog.

`document_ready` is sent once the document status is `certificated`; `artifacts` holds the signed
files. Consumers should use the actual `Document.status` value delivered and tolerate future status
values.

## Named OpenAPI examples

Assignment creation has eight named examples:

| Example | Purpose |
|---|---|
| `AssignmentCreateVirtual` | Virtual request with signer IDs and sequential steps. |
| `AssignmentCreateVirtualFull` | Same, with explicit Email and Whatsapp verification/notification methods. |
| `AssignmentCreateCollect` | Collect request with page/field placements and display settings. |
| `AssignmentCreateCollectFull` | Same, with explicit verification/notification methods. |
| `AssignmentCreateVirtualTwoCapacities` | Two entries for one contact with distinct capacities. |
| `AssignmentCreateCollectTwoCapacities` | Each placement identifies its capacity. |
| `AssignmentCreatedVirtual` | Full success envelope containing assignment, signers, virtual item, summary, and signing URLs. |
| `AssignmentCreatedCollect` | Full success envelope containing assigned page fields, summary, and signing URLs. |

Representative request shapes, with identifiers replaced by placeholders:

```json
{
  "method": "virtual",
  "signers": [
    {
      "id": "signer-id",
      "verification_method": "Email",
      "notification_methods": ["Email"],
      "step": 1
    },
    {
      "id": "second-signer-id",
      "verification_method": "Whatsapp",
      "notification_methods": ["Whatsapp"],
      "step": 2
    }
  ]
}
```

```json
{
  "method": "collect",
  "signers": [{"id": "signer-id", "step": 1}],
  "entries": [
    {
      "page_id": "page-id",
      "fields": [
        {
          "signer_id": "signer-id",
          "field_id": "field-id",
          "display_settings": {
            "left": 69,
            "top": 282,
            "width": 421,
            "height": 45.86,
            "fontFamily": "Arial",
            "fontSize": 18,
            "backgroundColor": "rgb(185, 218, 255)"
          }
        }
      ]
    }
  ]
}
```

Property-level examples also appear throughout the schemas. They illustrate values but do not
override field types, required lists, enumerations, or the operational requirements stated above.
