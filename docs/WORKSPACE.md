# Workspace settings, push alerts and webhook delivery

These methods use the configured account ID and credential. All examples show PHP arrays and SDK
returns with the wire `data` envelope removed. Errors use `ApiException`; local malformed inputs
use `ValidationException`. No method retries mutations automatically.

## Workspace features and usage

`accounts()->get(?string $expand = null): array` sends `GET /accounts/{accountId}`. With
`get('signing_features')`, the query is `['expand' => 'signing_features']`; there is no body.
API key/user-session authentication or OAuth `account:read` is required. The expanded response is:

```php
[
    'resource' => 'account', 'id' => 'account-id', 'name' => 'Example workspace',
    'primary_color' => null, 'secondary_color' => null, 'notification_sender_type' => 'User',
    'roles' => ['owner'], 'is_delete_allowed' => true, 'require_mfa' => false,
    'limits' => ['webhook_endpoints' => 3],
    'signing_features' => [
        'DigitalCertificate' => true, 'VerificationIdDocumentFaceMatchBasic' => true,
        'WhatsappNotification' => true, 'VerificationBypass' => false, 'Embed' => true, 'Teams' => true,
    ],
    'created_at' => '2026-11-04T12:05:00Z',
]
```

Without the expansion the response is the same minus `signing_features`. `limits` is returned only
by this call, not by `list()`, `create()` or `update()`; `webhook_endpoints` is `1`, or `3` with the
Multiple Webhooks feature. The flags describe the current subscription, not a guarantee that a
particular assignment can be created: credits, signer identity, assignment rules and later plan
changes still apply.

`accounts()->usage(): array` sends `GET /accounts/{accountId}/usage` without query or body.
It requires an API key or user session. Third-party OAuth applications receive `403` regardless
of scopes; this is billing information. The response preserves unlimited balances as `null`:

```php
[
    'plan' => 'Pro', 'type' => 'plan', 'documents_renewal_date' => '2026-12-01',
    'balances' => [
        'documents' => ['balance' => 100, 'limit' => 100, 'spent' => 0],
        'credits' => ['balance' => 20, 'limit' => null, 'spent' => 0],
    ],
    'features' => [
        ['id' => 'feature-id', 'code' => 'WhatsappNotification', 'name' => 'WhatsApp Notification'],
    ],
]
```

`type` is `plan` or `custom_contract`. `plan` and `documents_renewal_date` can also be `null`;
no prices or payment details are returned. Every member can read it.

## Workspace identity

The person or company behind the workspace (CPF or CNPJ, legal name, address and contact). Both
methods are for the workspace owner only (other members get `403`) and need an API key or a
signed-in user session; OAuth applications get `403` whatever their scopes. The data is personal:
keep it out of logs.

`accounts()->identity(): array` sends `GET /accounts/{accountId}/customer` without query or body:

```php
[
    'resource' => 'customer', 'id' => 'identity-id', 'name' => 'Example Clinic',
    'taxpayer_id' => '12345678000195', 'phone_number' => '48999999999',
    'email' => 'billing@example.com', 'municipal_inscription' => null,
    'state_inscription' => 'ISENTO', 'company' => 'Example Clinic LTDA', 'observation' => null,
    'address' => [
        'line1' => 'Example Street', 'line2' => null, 'house_number' => '150',
        'neighborhood' => 'Centro', 'city' => 'São Paulo', 'state' => 'SP', 'postal_code' => '01310000',
    ],
    'created_at' => '2026-06-03T03:54:16Z', 'updated_at' => '2026-06-03T03:54:16Z',
]
```

Before an identity is saved every field, and every field of `address`, is `null`.

`accounts()->updateIdentity(array $changes): array` sends `PUT` on the same path. The first call
creates the identity and must send `name`, `taxpayer_id` (CPF, or CNPJ that may be alphanumeric),
`phone_number`, `email` and `address` (`line1`, `house_number`, `neighborhood`, `postal_code`);
later calls may send only what changes. `municipal_inscription`, `state_inscription`, `company`
and the address `line2`, `city` and `state` are optional.

```php
$client->accounts()->updateIdentity([
    'name' => 'Example Clinic', 'taxpayer_id' => '12.345.678/0001-95',
    'phone_number' => '48999999999', 'email' => 'billing@example.com',
    'address' => [
        'line1' => 'Example Street', 'house_number' => '123',
        'neighborhood' => 'Centro', 'postal_code' => '88800-000',
    ],
]);
// Returns the saved identity, shaped as identity() returns it.
```

An empty `$changes` raises `ValidationException` without a request; a missing or invalid field
answers `400`.

## Brand colors

`accounts()->create()` and `update()` take `colors` with `primary_color`, `secondary_color` or both: six
hex characters without `#`, or null for the default. An invalid color answers `400` naming the field.

```php
$account = $client->accounts()->update(colors: ['primary_color' => '2072b9', 'secondary_color' => null]);
// PUT /accounts/{accountId} with {"primary_color":"2072b9","secondary_color":null}
// Returns the Account with both colors. Omitted keys stay unchanged.
```

## Workspace login policy

An owner using an API key or user session can pass `requireMfa` to `accounts()->update()`.
The policy covers logins in the dashboard and Assinafy apps. API keys and marketplace tokens
continue to work. Enabling requires MFA on the owner's own account (`409 OwnerMfaRequired`).
Members without MFA must enroll before they can open the workspace. Omit the argument to keep
the current policy. An explicit `false` disables the requirement.

```php
$account = $client->accounts()->update(requireMfa: true);
// PUT /accounts/{accountId} with {"require_mfa":true}
[
    'resource' => 'account', 'id' => 'account-id', 'name' => 'Example workspace',
    'primary_color' => null, 'secondary_color' => null, 'notification_sender_type' => 'User',
    'roles' => ['owner'], 'is_delete_allowed' => true, 'require_mfa' => true,
    'created_at' => '2026-11-04T12:05:00Z',
];
```

## Teams

Teams decide which members see which documents and envelopes. An item filed under a team is seen
by its members (or, for a `sender` team, only by its sender) and by owners and its creator. An item with no team is
seen by the whole workspace. Members get `404` for documents they cannot see, and lists leave them
out. Only owners manage teams. Plans without Teams answer `403 PlanRestricted` to creating or
changing a team, adding members and filing under one; listing, removing members, deleting and
moving out still work. OAuth applications need `teams:read` to list and `teams:write` for the rest.

```php
$teams = $client->teams()->list();
// GET /accounts/{accountId}/teams; returns
// [['id' => 'team-id', 'name' => 'Legal', 'visibility' => 'team', 'member_ids' => ['user-id'],
//   'created_at' => '2026-12-01T12:00:00Z', 'updated_at' => '2026-12-01T12:00:00Z']]

$team = $client->teams()->create('Legal', TeamResource::VISIBILITY_TEAM);
// POST /accounts/{accountId}/teams {"name": "Legal", "visibility": "team"}; returns the team.
// visibility is sent only when given; the server default is "team".

$client->teams()->update('team-id', ['name' => 'Legal & Compliance', 'visibility' => 'sender']);
// PUT /accounts/{accountId}/teams/team-id; returns the updated team.

$client->teams()->addMembers('team-id', ['user-id']);
// POST /accounts/{accountId}/teams/team-id/members {"user_ids": ["user-id"]}; returns
// ['team' => [...], 'credentials' => [['user_id' => 'user-id', 'api_key' => false,
//   'oauth_grants' => [['id' => 'grant-id', 'client' => 'Example App', 'workspace_wide' => false]]]]]
// An OAuth application receives an empty credentials list.

$client->teams()->removeMember('team-id', 'user-id');
// DELETE /accounts/{accountId}/teams/team-id/members/user-id; returns the updated team.

$client->teams()->moveContents('team-id', 'other-team-id'); // or null for no team
// PUT /accounts/{accountId}/teams/team-id/move {"team_id": "other-team-id"};
// returns ['documents' => 12, 'envelopes' => 2, 'templates' => 3]. Scheduled sends still go at their time.

$client->teams()->delete('team-id', 'other-team-id'); // '' moves the contents to no team
// DELETE /accounts/{accountId}/teams/team-id?team_id=other-team-id; returns ['deleted' => true]
```

`delete()` without a destination sends no query, and a team that still holds documents,
envelopes or templates answers `409`. Both deletion and `moveContents()` include
[documents hidden by retention](API_REFERENCE.md#document-retention) until erasure.
Moving into a team requires the Teams feature. Moving out works on any plan.
Blank team or member IDs and an empty update or member list raise `ValidationException` before any request.

## Filing documents and envelopes under a team

```php
$client->documents()->upload('/path/to/contract.pdf', 'team-id');
// Multipart parts: file and team_id. Returns the Document with 'team_id' => 'team-id'.

$client->documents()->moveToTeam('document-id', 'team-id'); // null: no team (owners only)
// PUT /documents/document-id/team {"team_id": "team-id"}; returns the updated Document.

$client->envelopes()->moveToTeam('envelope-id', 'team-id');
// PUT /accounts/{accountId}/envelopes/envelope-id/team {"team_id": "team-id"};
// returns the updated envelope; its documents move with it.
```

An owner moves any item, and to no team. A sender moves their own item into a team they belong to;
for an envelope, every document it has held must be theirs (`403` otherwise). A document of an
envelope moves only with its envelope.

```php
$template = $client->templates()->moveToTeam('template-id', 'team-id');
// PUT /accounts/{accountId}/templates/template-id/team with {"team_id":"team-id"}
[
    'resource' => 'template', 'id' => 'template-id', 'team_id' => 'team-id',
    'name' => 'Agreement', 'document_name' => 'Agreement', 'status' => 'Ready',
    'message' => null, 'roles' => [], 'pages' => [], 'tags' => [], 'default_document_tags' => [],
    'created_at' => '2026-11-04T12:05:00Z', 'updated_at' => '2026-11-04T12:06:00Z',
];
```

Use a workspace credential with `templates:write` for OAuth. A creator may move a template into
a team they belong to. Owners can move any template and pass null to clear the team. Every team
member sees its templates even under `sender` visibility. Existing documents stay in place.
New documents inherit the template's team. Omit `team_id` in `createFromTemplate()` or supply
that same ID. A different team returns 400.

## Allowed embed origins

All four methods require an API key or user session and the workspace's Embed feature.
OAuth applications cannot administer origins. Missing plan support produces `403 PlanRestricted`.

| Method | HTTP request | Request body | SDK return |
| --- | --- | --- | --- |
| `embedOrigins(): array` | `GET /accounts/{accountId}/embed-origins` | None | List of origin objects, oldest first |
| `addEmbedOrigin(string $origin): array` | `POST /accounts/{accountId}/embed-origins` | `['origin' => 'https://app.example.com']` | Created origin object |
| `updateEmbedOrigin(string $originId, string $origin): array` | `PUT /accounts/{accountId}/embed-origins/{originId}` | `['origin' => 'https://new.example.com']` | Updated origin object, same ID |
| `deleteEmbedOrigin(string $originId): array` | `DELETE /accounts/{accountId}/embed-origins/{originId}` | None | `[]` |

A workspace can register up to 10 origins; adding another returns `400`.

Call these on `$client->accounts()`. The complete object returned by creation or update, and
contained in each list entry, is:

```php
[
    'id' => 'origin-id', 'origin' => 'https://app.example.com',
    'created_at' => '2026-11-04T12:05:00Z',
]
```

An origin is `scheme://host[:port]`: HTTPS, or HTTP for `localhost` and `127.0.0.1` only.
Paths, queries, fragments, credentials and wildcards are forbidden. The API lowercases the host,
removes a trailing slash and default port, and rejects duplicates or an eleventh origin with `400`.
An unknown origin ID produces `404`. Removing the last origin makes new embed sessions fail with
`409 embed_origins_missing`.

## Personal push preferences

`users()->pushPreferences(?string $accessToken = null): array` sends
`GET /users/self/push-preferences` without query or body. It returns:

```php
[
    'SignerViewed' => true, 'SignerSigned' => true, 'DocumentCompleted' => true,
    'SignerDeclined' => true, 'DocumentAboutToExpire' => true, 'DocumentExpired' => true,
    'SignerIdentityReviewRequired' => true, 'SignerWhatsappFailed' => true,
]
```

`users()->updatePushPreferences(array $preferences, ?string $accessToken = null): array`
sends `PUT /users/self/push-preferences`. For example, `['SignerViewed' => false]` changes just
that key; the response is the complete map above with `SignerViewed` false. At least one boolean
entry is required. New server keys are forwarded; the server rejects unknown codes with `400`.
`UserResource::PUSH_PREFERENCE_CODES` lists the documented keys for interface rendering.

These are personal settings across all of the user's accounts, independent of email preferences.
API key/user-session authentication is required; an explicit user access token can be passed.
Third-party OAuth applications receive `403`, regardless of scopes. Every key defaults to true.
The email for an identity review is always sent even when its push alert is disabled.

## Webhook secret overlap and test delivery

`webhooks()->rotateEndpointSecret(string $endpointId, bool $keepPrevious = false): string`
preserves the string secret return. `rotateEndpointSecretWithMetadata()` accepts the same
arguments and returns the complete data object. Both send
`POST /accounts/{accountId}/webhooks/endpoints/{endpointId}/secret/rotate`.
They require API key/user-session authentication or OAuth `webhooks:write`, and signing must
already be enabled (`400` otherwise). An unknown endpoint produces `404`.

The default sends no body and immediately invalidates the old secret. Passing `true` sends:

```php
['keep_previous' => true]
```

The metadata method returns:

```php
[
    'secret' => 'whsec_example',
    'previous_secret_expires_at' => '2026-11-12T15:00:00Z',
]
```

The expiry exists only with overlap enabled. Deliveries carry signatures from both keys for
24 hours. Persist the replacement immediately; another rotation replaces the previous retained
key. `WebhookEventParser::verifySignature()` accepts a matching signature from either entry.

`webhooks()->testEndpoint(string $endpointId): array` sends
`POST /accounts/{accountId}/webhooks/endpoints/{endpointId}/test` without query or body.
It requires API key/user-session authentication or OAuth `webhooks:write`. It sends one test to
that endpoint even when inactive or held, without lifting or counting toward a hold. The endpoint
has 10 seconds to answer. At most 10 tests per user per 10 minutes are allowed (`429` thereafter).
It returns a delivery-history entry, for example:

```php
[
    'resource' => 'activity_dispatching_history', 'id' => 'dispatch-id',
    'event' => 'webhook_test', 'activity_id' => 456, 'endpoint_id' => 'endpoint-id',
    'endpoint' => 'https://example.com/webhook', 'payload' => null,
    'delivered' => true, 'webhook_id' => 'message-id', 'attempt' => 1, 'kind' => 'manual',
    'will_retry' => false, 'http_status' => 200, 'response_body' => 'OK', 'error' => null,
    'created_at' => '2026-11-11T15:00:00Z', 'updated_at' => '2026-11-11T15:00:00Z',
]
```

`WebhookResource::EVENT_WEBHOOK_TEST` identifies test deliveries; it is absent from the event
catalog and cannot be subscribed to. The delivered event has null `payload` and `origin`; its
subject and object describe the endpoint without the secret.

## Related contract documents

`contracts()->related(string $documentId, ?string $expand = null): array` accepts
`related('document-id', 'document')` to send `GET
/accounts/{accountId}/documents/{documentId}/contract/related` with query
`['expand' => 'document']` and no body. API key/user-session authentication or OAuth
`documents:read` is required. The document must belong to a contract family (`404` otherwise).
The result is the complete root contract described in [API_REFERENCE.md](API_REFERENCE.md),
including `amendments`, plus the root `document` object from `documents()->get()` when expanded.
Each amendment already includes its `document_name`. The original call without expansion is unchanged.

## Workspace notification policy

`accounts()->notificationPolicy(): array` sends `GET
/accounts/{accountId}/notification-policy` without query or body. Every member can read it.
`accounts()->updateNotificationPolicy(array $changes): array` sends `PUT` on the same path and
requires the owner role (`403` for other members). Both require API-key/user-session credentials;
third-party OAuth applications cannot access these personal/workspace notification settings.

The update merges the supplied fields, for example:

```php
['events' => ['SignerViewed' => false], 'owners_receive_all' => true]
```

Both methods return the complete policy:

```php
[
    'editable' => true, 'owners_receive_all' => true,
    'events' => [
        'DocumentCompleted' => true, 'SignerDeclined' => true, 'DocumentCancelled' => true,
        'DocumentAboutToExpire' => true, 'DocumentExpired' => true, 'DocumentExpirationReset' => true,
        'DocumentProcessingFailed' => true, 'TemplateProcessingFailed' => true,
        'SignerWhatsappFailed' => true, 'SignerEmailFailed' => true,
        'ContractRenewalNotice' => true, 'ContractExpiring' => true, 'ContractExpired' => true,
        'ContractRenewed' => true, 'SignerViewed' => false,
        'SignerSigned' => true, 'SignerIdentityReviewRequired' => true,
    ],
]
```

`editable` describes the requesting user's right to edit, not an editable field. Setting an event
false suppresses it for everyone in the workspace on every channel, regardless of personal
preferences. Identity-review email is always sent so a signer can continue; its flag suppresses
only push. `owners_receive_all` adds push alerts for all members' documents to owners, whose
individual preferences still apply. Unknown fields/codes, non-booleans and empty requests fail
without changes. Future event names are forwarded to the API for validation.
