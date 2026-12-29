# Document envelopes

`$client->envelopes()` manages several documents sent together. All paths below are relative to
`/v1/accounts/{accountId}`. Use a workspace API key or a Bearer token authorized for that workspace.
OAuth reads require `documents:read`, writes require `documents:write`. Creation, estimation and
adding a document also require the Envelopes plan feature; unavailable features return `403`.

An envelope has no status of its own: `counts` groups its documents by status. Every document keeps
its assignment, certificate and downloads. Upload PDFs and wait for `metadata_ready` before adding
them; they must have no assignment. Maximum: 20 documents at a time (60 over the envelope's life,
removed ones included), 20 signers, 2,000 fields and 100 copy receivers. Free plans allow up to
three distinct signers per envelope (`403 FreePlanSignerLimit`). A signer’s `sign_as` applies to every document they sign, including later additions.
Every signer must appear on at
least one document. Envelope signing is parallel: do not send `step`. A certificate signer must be
alone on each of their documents, which must be `virtual`. Biometric verification is shared across
that signer's documents in the envelope.

## Create and estimate

`create(array $data, ?string $idempotencyKey = null): array` sends `POST /envelopes`.
`estimateCost(array $data): array` sends `POST /envelopes/estimate-cost` with the same body,
creating and charging nothing. The SDK normalizes nested list indexes to preserve JSON arrays.

```php
$request = [
    'name' => 'Service agreement',
    'message' => 'Please review the agreement and attachment.',
    'signers' => [
        ['id' => 'signer-id', 'verification_method' => 'Email',
            'notification_methods' => ['Email'], 'embedded' => false],
    ],
    'documents' => [
        ['id' => 'agreement-id', 'method' => 'virtual', 'signer_ids' => ['signer-id'],
            'expires_at' => '2027-12-31T23:59:59Z', 'copy_receiver_ids' => ['copy-signer-id']],
        ['id' => 'attachment-id', 'method' => 'virtual', 'signer_ids' => ['signer-id']],
    ],
];
$estimate = $client->envelopes()->estimateCost($request);
if (!$estimate['has_sufficient_resources']) {
    throw new RuntimeException($estimate['blocking_reason'] ?? 'Insufficient resources');
}
$request['max_total_credits'] = $estimate['total_credits'];
$envelope = $client->envelopes()->create($request, 'unique-request-id');
```

Example estimate response:

```php
[
    'documents' => 1, 'credits' => 0, 'needs_extra_document' => false,
    'extra_document_cost' => 0, 'total_credits' => 0, 'breakdown' => [],
    'document_balance' => 10, 'credit_balance' => 20,
    'has_sufficient_resources' => true, 'blocking_reason' => null, 'message' => null,
];
```

On paid plans, include `'allow_handoff' => true` at the top level of the estimate and creation
requests to let a verified Email or Whatsapp signer transfer all eligible pending documents once.
The default is false. The replacement receives one invitation at the original channel price.
Use the [ordered list from the participant’s workflow](SIGNER_DELIVERY.md#approvals-and-handoffs).

`reminder` (`daily` or `weekly`) turns on automatic e-mail reminders for the whole envelope: each
signer receives one for all of their documents still to sign, counted from the invitation, and a
document added later inherits it. Omitted or `null` means none; the free plan answers
`403 PlanRestricted`. The estimate validates it and prices nothing for it.

`require_signature_image: true` has each signer store a
[signature image](SIGNER_DELIVERY.md#signature-image) before signing any document of the envelope,
including documents added later.

`hide_signers: true` (paid plans) keeps the signers from seeing each other, and `hide_signer_count: true`
with it from learning how many they are. Send both in the estimate too. Documents added later follow the
envelope. See [hidden signers](SIGNER_DELIVERY.md#hidden-signers). A placed field in `entries` accepts
`field_name` and `field_required` as in an
[assignment](API_REFERENCE.md#assignment-creation-body).

`max_total_credits` caps the spend: a higher current cost returns `409 CreditCeilingExceeded`,
without creating or charging anything. Estimates ignore the ceiling. One envelope consumes one
plan document; notifications and biometric verification are charged once per signer, digital
certificate signatures once per document signed. Use the estimate's current price.

Persist a fresh `Idempotency-Key` for each intended envelope. Reuse it after an ambiguous failure:
the server returns the original envelope without charging again, regardless of the new body.
An in-flight request returns `409 IdempotencyKeyInUse`. Keys belong to the workspace and do not
expire. Deleting the envelope removes the result that key would replay. The SDK does not retry.

Creation returns `200` when the envelope exists; that does not prove every invitation arrived.
Inspect each assignment's `notification_history`. Each signer receives one invitation listing
their documents. `embedded: true` uses an embed session and returns a null signing URL; see
[embedded signing](EMBEDDED_SIGNING.md).

A `collect` document replaces its virtual fields with explicit placements:

```php
$collect = [
    'id' => 'document-id', 'method' => 'collect', 'signer_ids' => ['signer-id'],
    'entries' => [[
        'page_id' => 'page-id',
        'fields' => [[
            'signer_id' => 'signer-id', 'field_id' => 'field-id',
            'display_settings' => ['left' => 120, 'top' => 400, 'width' => 180, 'height' => 32],
        ]],
    ]],
];
```

The fields must belong to this document's signers; every listed signer needs a field. Coordinates
are page-image pixels at 150 DPI. `expires_at` accepts ISO 8601 text, Unix seconds or null;
no offset means UTC and a date alone ends at 23:59 UTC. A nonempty expiration must be at least
one hour ahead. Null, zero, empty text or omission means no expiration.

## Envelope response

`create`, `get`, `update`, `addDocument` and `removeDocument` return this unwrapped shape.
The example shows one document; `documents` includes every current document in position order.

```php
[
    'resource' => 'envelope', 'id' => 'envelope-id', 'name' => 'Service agreement',
    'message' => 'Please review the agreement and attachment.',
    'documents' => [[
        'id' => 'agreement-id', 'position' => 1, 'name' => 'agreement.pdf',
        'status' => 'pending_signature',
        'artifacts' => [
            'original' => 'https://api.assinafy.com.br/v1/documents/agreement-id/download/original',
            'thumbnail' => 'https://api.assinafy.com.br/v1/documents/agreement-id/thumbnail',
        ],
        'signers' => [[
            'id' => 'signer-id', 'full_name' => 'Example Signer', 'email' => 'signer@example.com',
            'whatsapp_phone_number' => null, 'completed' => false, 'signed_at' => null,
        ]],
    ]],
    'counts' => ['pending_signature' => 1],
    'signing_urls' => [[
        'signer_id' => 'signer-id',
        'url' => 'https://app.assinafy.com.br/sign/agreement-id?email=signer%40example.com',
        'embedded' => false,
    ]],
    'created_at' => '2026-11-01T12:00:00Z',
]
```

`counts` is null when no document remains. List results omit the single-resource `resource` and
include only thumbnail artifacts, whose URLs may return 404 until generation finishes.
Certified documents expose their available certified artifacts; PAdES appears only when available.
An Email signer's `url` opens a page where the signer requests their invitation again by e-mail;
`url` is null for an embedded signer and for one notified only by WhatsApp.
Signing links can carry credentials; do not log them.

## Read, update and activity

`get(string $envelopeId): array`: `GET /envelopes/{envelopeId}`, no query/body, returns the
Envelope response above. The workspace must own the envelope; missing resources return 404.

`list(int $page = 1, int $perPage = 20, array $filters = []): array`:
`GET /envelopes`, query `['page' => 1, 'per-page' => 20, 'search' => 'agreement', 'status' => 'open']`.
`status` is `open` or `closed`; omit either filter to include all matches. Newest first.
`$client->documents()->list(1, 20, ['envelope_id' => 'envelope-id'])` lists an envelope's documents
in full; `documents()->search()` accepts the same filter. Response:

```php
[
    'status' => 200, 'message' => '',
    'data' => [$envelope], // The complete envelope response above, without resource; thumbnail artifacts only.
    'pagination' => ['current_page' => 1, 'page_count' => 1, 'per_page' => 20, 'total_count' => 1],
]
```

`update(string $envelopeId, array $data): array`: `PATCH /envelopes/{envelopeId}`.
Request `['name' => 'Updated agreement', 'message' => null, 'document_ids' => ['attachment-id', 'agreement-id']]`.
Send only changed properties. `document_ids` must list every current document exactly once.
Name: 1–255 characters, no `<`. Message may be null. Open and closed envelopes accept updates.
No notice is sent; subsequent notices use the updated values. Returns the Envelope response.

`activities(string $envelopeId, int $page = 1, int $perPage = 20, string $sort = '-id'): array`:
`GET /envelopes/{envelopeId}/activities`; query `['page' => 1, 'per-page' => 20, 'sort' => '-id']`.
Use `id` for oldest first, or `event`/`-event` to order by event name. Includes documents taken
out, but not deleted documents. Response:

```php
[
    'status' => 200, 'message' => '',
    'data' => [[
        'id' => 1, 'document_id' => 'agreement-id', 'document_name' => 'agreement.pdf',
        'event' => 'document_uploaded', 'message' => 'Document uploaded.', 'payload' => [],
        'origin' => null, 'created_at' => '2026-11-01T12:00:00Z',
    ]],
    'pagination' => ['current_page' => 1, 'page_count' => 1, 'per_page' => 20, 'total_count' => 1],
]
```

`moveToTeam(string $envelopeId, ?string $teamId): array` files the envelope and its documents
under a team, or under none; see [filing under a team](WORKSPACE.md#filing-documents-and-envelopes-under-a-team).

## Add, remove, remind and cancel

`addDocument(string $envelopeId, array $document): array`:
`POST /envelopes/{envelopeId}/documents`. Request:
`['id' => 'new-document-id', 'signer_ids' => ['signer-id'], 'method' => 'virtual', 'max_total_credits' => 0]`.
The open envelope gains the ready unassigned document last. Only existing envelope signers may be
selected. `entries`, `expires_at`, `copy_receiver_ids` follow creation. Invitations are sent again
to chosen signers; only digital-certificate signatures add cost. Returns the Envelope response.
An envelope holds up to 20 documents at a time and 60 over its life, removed ones included; past
either limit the API returns 400 and sends nothing.
Closed envelope: `409 EnvelopeClosed`; exceeded ceiling: `409 CreditCeilingExceeded`.

`removeDocument(string $envelopeId, string $documentId): array`:
`DELETE /envelopes/{envelopeId}/documents/{documentId}`, no body/query. Cancels the open document,
notifies its participants and returns the Envelope response without it. A closed or fully signed
document returns `409 DocumentClosed`. Removing again returns 404. Its original invitation may
still open the other documents, so deleting that document outright may return `409 EnvelopeOpen`
until all the envelope's documents close.

`resend(string $envelopeId, string $signerId): array`:
`PUT /envelopes/{envelopeId}/signers/{signerId}/resend`, no body/query. Requires an open envelope
and signer with documents still to sign. Paid notifications are charged once per sent message.
Response: `['is_sent' => true, 'envelope_id' => 'envelope-id', 'signer_id' => 'signer-id']`.
Closed envelope: `409 EnvelopeClosed`; nothing left to sign or insufficient credit: 400.

`cancel(string $envelopeId): array`: `PUT /envelopes/{envelopeId}/cancel`, no body/query.
Cancels cancellable documents and notifies participants. Closed, fully signed and certificating
documents stay unchanged. Repeating is safe. Response:
`[['id' => 'agreement-id', 'status' => 'rejected_by_user', 'cancelled' => true]]`.
`documents()->cancel()` cancels a single document outside an envelope; on a document of an envelope
with any document still open it returns `409 EnvelopeOpen`, so use `envelopes()->cancel()` or
`envelopes()->removeDocument()`.

`delete(string $envelopeId): array`: `DELETE /envelopes/{envelopeId}`, no body/query, response `[]`.
All documents must be closed; otherwise `409 EnvelopeOpen`. Documents, certificates and downloads
remain available. The envelope itself then returns 404 and is absent from lists.

## Download

`download(string $envelopeId, string $artifact = 'certificated'): string` sends
`GET /envelopes/{envelopeId}/download/{artifactName}`, no body/query. Returns `application/zip`
bytes. Allowed artifacts: `original`, `certificated`, `certificate-page`, `pades`, `bundle`.
Non-original downloads include only certified documents; PAdES includes only documents with it.
No matching artifacts: 404. Files are named by position, such as `1 - agreement.pdf`; bundle
places each document's bundle files in its own folder.

```php
$bytes = $client->envelopes()->download('envelope-id', 'bundle');
file_put_contents('/private/storage/agreement.zip', $bytes, LOCK_EX);
```

## Signer navigation

Discover the envelope before certificate or identity confirmation with
`$public->signerDocuments()->current($signerId, $accessCode, 'envelope')`.
After verification and any required data confirmation, open another assigned document with
`$public->signerSession()->currentDocument($accessCode, documentId: $documentId, expand: 'envelope')`.
The API carries email/WhatsApp verification to that document once. Use the selected document's
assignment items when submitting collect fields; keep the signer code private.
`signerDocuments()->search($signerId, $accessCode, $term, $envelopeId)` filters to envelope members;
`searchAsWorkspace($signerId, $term, $envelopeId)` uses workspace credentials instead.
See [request and response examples](API_REFERENCE.md#envelope-document-selection).

## Integration checks

With the sandbox credentials configured as in [README.md](../README.md), run
`ASSINAFY_INTEGRATION=1 composer test:integration -- --filter 'testEnvelopeLifecycle|testEnvelopeVerificationEstimates'`.
These tests create disposable resources and clean them up. Estimate tests send no signing invitations.
Only `403` responses with `code: PlanRestricted` from feature-gated estimate/create calls are
reported as skipped, unless `ASSINAFY_REQUIRE_PLAN_FEATURES=1` requires success. Missing OAuth
scopes, membership failures, read denials and other errors fail the tests; prices come from estimates.

For an existing disposable envelope whose documents are all certificated and have public
verification codes, set
`ASSINAFY_TEST_COMPLETED_ENVELOPE_ID` and run
`ASSINAFY_INTEGRATION=1 composer test:integration -- --filter testCompletedEnvelopeArtifacts`.
This read-only check verifies certification, signed images and each document's PDF hashes.
Artifact ZIPs must contain each expected document position exactly once. Bundles must contain
one folder per document with exactly its original, certificated and certificate-page PDFs, plus
PAdES when available; duplicate, missing or unexpected content fails verification.
It does not sign or delete the supplied envelope; clean up your fixture after verification.

See [Scheduled sends](SCHEDULED_SENDS.md#schedule-an-envelope) for `schedule()` and
[Signer delivery](SIGNER_DELIVERY.md#envelope-reminder-pricing) for `estimateResendCost()`.
