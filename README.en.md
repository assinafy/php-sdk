# Assinafy PHP SDK

*[Leia em português](README.md) · English*

Framework-independent PHP 8.2–8.6 client for the [Assinafy v1 API](https://api.assinafy.com.br/v1/docs).
The [complete reference](docs/API_REFERENCE.md) documents every method, authentication mode,
precondition and payload; see also [OAuth](docs/OAUTH.md), [examples](docs/EXAMPLES.md) and
[installation](docs/INSTALLATION.md).

## Installation and client

```bash
composer require assinafy/php-sdk
```

PHP has no LTS edition. The SDK supports PHP 8.2–8.6 and recommends PHP 8.6 for new projects.
Use TLS 1.2 or later and load secrets from the environment or a secret manager.

```php
<?php

declare(strict_types=1);

require 'vendor/autoload.php';

use Assinafy\SDK\AssinafyClient;
use Assinafy\SDK\Configuration;
use Assinafy\SDK\Resources\AssignmentResource;
use Assinafy\SDK\Resources\DocumentResource;

$client = AssinafyClient::create(
    apiKey: (string) getenv('ASSINAFY_API_KEY'),
    accountId: (string) getenv('ASSINAFY_ACCOUNT_ID'),
    baseUrl: Configuration::SANDBOX_BASE_URL,
);
```

Production uses `Configuration::DEFAULT_BASE_URL`; sandbox and production credentials are distinct.
Create the API key in the Assinafy app; to act in a customer's workspace, use a marketplace
OAuth2 application (`oauth()`) and `forBearer()` with the issued token.

## Complete document flow

The flow is: upload → preparation → signer → estimate → assignment → signing → certification → download.

```php
// 1. Upload a readable PDF of up to 25 MB and wait for its pages.
$document = $client->documents()->upload('/path/contract.pdf');
$documentId = $document['id'];
$document = $client->documents()->waitUntilReady($documentId);
$client->documents()->rename($documentId, 'Services agreement.pdf');

// 2. Reuse or create the signer.
$email = (string) getenv('ASSINAFY_SIGNER_EMAIL');
$signer = $client->signers()->findByEmail($email)
    ?? $client->signers()->create('Example Signer', $email);
$signerId = $signer['id'];

// 3. Shape and estimate before creating.
$signers = [[
    'id' => $signerId,
    'verification_method' => AssignmentResource::VERIFICATION_EMAIL,
    'notification_methods' => [AssignmentResource::NOTIFICATION_EMAIL],
    'step' => 1,
]];
$estimate = $client->assignments()->estimateCost($documentId, $signers);
if (!($estimate['has_sufficient_resources'] ?? false)) {
    throw new RuntimeException($estimate['blocking_reason'] ?? 'Insufficient resources');
}

// 4. Create the assignment. Times without an offset are UTC; YYYY-MM-DD expires at 23:59 UTC.
$assignment = $client->assignments()->create(
    documentId: $documentId,
    signers: $signers,
    method: AssignmentResource::METHOD_VIRTUAL,
    options: ['message' => 'Please review and sign.', 'expires_at' => '2027-12-31'],
);
$assignmentId = $assignment['id'];

// 5. Your own signing interface uses the code delivered to the signer, never the workspace key.
$public = AssinafyClient::forAuth(Configuration::SANDBOX_BASE_URL);
$session = $public->signerSession();
$accessCode = (string) getenv('ASSINAFY_SIGNER_ACCESS_CODE');
$session->verifyCode($accessCode, (string) getenv('ASSINAFY_VERIFICATION_CODE'));
$session->acceptTerms($accessCode);
$session->confirmData($documentId, $accessCode, [
    'email' => $email, 'has_accepted_terms' => true,
]);
$session->sign($documentId, $assignmentId, $accessCode, []); // virtual assignment

// 6. Track the state; prefer webhooks for asynchronous processes.
$progress = $client->documents()->getSigningProgress($documentId);
$document = $client->documents()->get($documentId);

// 7. Once certificated, store the bytes and verify the hash published on the document.
if ($document['status'] !== 'certificated') {
    throw new RuntimeException('Wait for certification and resume from the document ID.');
}
$pdf = $client->documents()->download($documentId, DocumentResource::ARTIFACT_CERTIFICATED);
file_put_contents('/private/storage/signed-contract.pdf', $pdf, LOCK_EX);
$hash = $document['verification_code'] ?? getenv('ASSINAFY_DOCUMENT_SIGNATURE_HASH');
$verification = $public->documents()->verify((string) $hash);
if (!($verification['is_valid'] ?? false)) {
    throw new RuntimeException('The hash did not verify the document.');
}
```

In a signing interface, call `acceptTerms()` only after the signer explicitly accepts the terms.
Wait for the signer to confirm their details and choose to sign before calling `sign()`.

`waitUntilReady()` waits for preparation, not for signatures. Store every created ID; the
`uploadAndRequestSignatures()` helper composes the first steps but does not undo remote mutations
after a failure. Use `resetExpiration(..., null)` to remove the deadline. Estimate resends with
`estimateResendCost()`. `documents()->cancel()` stops a request out for signature and keeps the
document, its files and history; `delete()` cancels and then deletes. Available artifacts:
`original`, `certificated`, `certificate-page`, `pades` and `bundle`.

## Verification, notification and signing

Each signer accepts at most one notification channel. Omitting one side infers the other; omitting
both selects Email. Steps, when used, must be contiguous starting at 1.

| Verification | Notification | Main requirements |
| --- | --- | --- |
| `Email` | `Email` | Registered email; no notification cost |
| `Whatsapp` | `Whatsapp` | API-accepted phone (E.164 recommended), eligible plan; check the estimate |
| `IdDocumentFaceMatchBasic` | `Email` or `Whatsapp` | Biometric feature, valid CPF and explicit consent |
| `DigitalCertificate` | `Email` or `Whatsapp` | `virtual`, feature enabled, valid CPF or CNPJ and signer alone in its step |

`DigitalCertificate` covers ICP-Brasil A1 and A3 with the same payload. A CPF requires an e-CPF, or
an e-CNPJ naming the person as representative; a CNPJ requires the company's e-CNPJ. The Web PKI
extension completes the signature; the qualified result is `pades` and `signerSession()->sign()`
does not run that protocol. The digital-certificate cost comes from `estimateCost()`, on top of the
notification, and it does not work with `collect`. Biometrics remain CPF-only; preserve and protect
the capture URL with its `#t=` fragment.

To require scrolling, set `['require_scroll_to_end' => true]` in the assignment options. Check
`currentDocument($accessCode, expand: 'require_scroll_to_end')` and pass `scrolledToEnd: true` to
`sign()` only after the signer reaches the end. For `signMultiple()`, this applies to every document.
Set `require_signature_image` to `true` to require a
[signature image](docs/SIGNER_DELIVERY.md#signature-image) before signing.
On paid plans, `hide_signers` keeps the [signers from seeing each
other](docs/SIGNER_DELIVERY.md#hidden-signers).
One contact can [sign in two capacities](docs/SIGNER_DELIVERY.md#signer-capacity-on-the-certificate)
with one signature.

On paid plans, include `approvers` in both the estimate and the assignment. Everyone must approve
before the first signing invitation goes out. After verification, check `signerSession()->workflow()`
and offer `approve()` to an approver. With `allow_handoff`, an eligible signer can transfer the
request once. The sender can also preview the cost and replace a pending signer.
See [approvals and handoffs](docs/SIGNER_DELIVERY.md#approvals-and-handoffs).

For `collect`, fetch fields with `fields()->list(includeStandard: true)` and send `entries` with
`page_id`, `signer_id`, `field_id` and `display_settings`. Final values use `itemId`, `fieldId`,
`pageId` and `value`. Save `signature` and `initial` images before signing, even without an initial
field. Submit a boolean for `checkbox` and the exact option label for `choice`. Coordinates are
page-image pixels at 150 DPI.

Templates created through the API start with an Editor role. Configure roles and fields in the web
app, then use `documents()->estimateCostFromTemplate()` and `createFromTemplate()`.

Envelopes group documents into a single journey per signer: see [envelopes](docs/ENVELOPES.md).
To embed signing, configure origins and use `embeddedSigning()->createSession()`; see
[embedded signing](docs/EMBEDDED_SIGNING.md). [Preferences and policies](docs/WORKSPACE.md) and
[certified-copy delivery](docs/SIGNER_DELIVERY.md) describe the complementary methods.

Schedule requests with `assignments()->schedule()` or `envelopes()->schedule()` and manage them
through `scheduledSends()`: see [scheduled sends](docs/SCHEDULED_SENDS.md). [Delivery](docs/SIGNER_DELIVERY.md)
also covers observers, signer capacity (`sign_as`) and notification history.

## Contracts, webhooks and OAuth

`contracts()` lists terms, relates amendments and renews or terminates. Send the `updated_at` you
read to detect concurrent changes. OAuth reads use `documents:read`; changes use `documents:write`
and depend on the plan.

Owners can read `retention()->getPeriod()`, protect a document with `keep()` and recover a hidden
document with `restore()` before erasure. Changing the period also affects previously finished
documents. See [document retention](docs/API_REFERENCE.md#document-retention).

`teams()` controls who sees each document: `documents()->upload($file, 'team-id')` and
`moveToTeam()` on documents, envelopes and templates file items under a team. Only owners manage teams, and
plans without the feature answer `403 PlanRestricted`. See [docs/WORKSPACE.md](docs/WORKSPACE.md#teams).

Create endpoints with `webhooks()->createEndpoint()` and `signingEnabled: true`. Store the `secret`
from creation; OAuth clients cannot read it later, but `webhooks:write` allows rotation. In the
receiver, verify the raw body before decoding, deduplicate on `webhook-id` and fetch the resource again:

```php
$raw = (string) file_get_contents('php://input');
if (!$client->webhookEvents()->verifySignature($raw, getallheaders(), $secret)) {
    http_response_code(401);
    exit;
}
$event = $client->webhookEvents()->extractEvent($raw);
```

Marketplace applications use `oauth($clientId, $clientSecret)` with PKCE S256, `state` and `iss`.
Store the complete transaction from `startAuthorization()`, validate with `handleCallback()` and
exchange with `exchangeCode()`. A token authorizes a single workspace. Refresh tokens rotate: lock
per connection, persist the new record before continuing and never repeat an ambiguous refresh. The
SDK does not store tokens, does not renew automatically and does not validate OIDC/JWT. The complete
flow is in [docs/OAUTH.md](docs/OAUTH.md).

## Returns, errors and tests

Single resources normally return `data` without the envelope. Paginated lists keep `data` and add
`pagination` from `X-Pagination-*`; binaries return a `string` of bytes.
Handle `ValidationException`, `ApiException` and `NetworkException`. Branch on
`ApiException::getErrorCode()` (`PlanRestricted`, `DocumentClosed`, …), not on the message. On 429,
read `getRetryAfter()` and `getRateLimit()`; the SDK never retries automatically. To repeat a creation
safely after losing its response, resend the
[`idempotencyKey`](docs/API_REFERENCE.md#additional-resource-methods) of that request. Use a new key for
each object you create. OAuth tokens also need the matching read permission.

```bash
composer install
composer check
ASSINAFY_INTEGRATION=1 composer test:integration -- --filter OAuth
```

To upload, read and delete a test PDF, set `ASSINAFY_ACCOUNT_ID` and `ASSINAFY_API_KEY` in the
environment. For OAuth, set `ASSINAFY_AUTH_MODE=oauth` and `ASSINAFY_OAUTH_ACCESS_TOKEN` for that
workspace with `documents:read` and `documents:write` instead of the key.

```bash
ASSINAFY_INTEGRATION=1 composer test:integration -- --filter testDocumentUploadGetActivitiesAndDelete
```

Unit tests use no network. Full integration needs sandbox credentials, a disposable workspace for
destructive operations and controlled inboxes for delivery/OTP; the runner refuses production by
default. See
[ARCHITECTURE.md](ARCHITECTURE.md), [UPGRADING.md](UPGRADING.md) and [CHANGELOG.md](CHANGELOG.md).

License [MIT](LICENSE).
