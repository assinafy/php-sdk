# Signer delivery, capacities and observers

Use the workspace client `$client` for sender actions and a public client for participants.
Create both against the same API origin.

```php
$public = Assinafy\SDK\AssinafyClient::forAuth($client->getConfig()->getBaseUrl());
```

The participant routes use a signer access code
or a download token, never the workspace API key or OAuth Bearer credential. The SDK strips
workspace credentials if an authenticated client is used. Keep access codes, download tokens and
links out of logs. A download token is different from a signer access code.

Signer document reads use the same isolation. `signerDocuments()->get()`,
`downloadOriginal()`, `downloadThumbnail()` and `downloadPage()` accept the document or page IDs
plus the signer access code, return the unwrapped document or raw bytes, and never send workspace
credentials. These methods expose only the original document and renders; signed artifacts remain
workspace-authorized or use the certified-copy delivery flow below.

## Approvals and handoffs

On a paid plan, the sender can require approval before anyone signs. Supply at least one signer.
Each approver must be a different workspace contact and cannot also sign this document. Reviewers
use `Email` by default or `Whatsapp` with a registered phone. Include them in the estimate so it
prices their invitations. A signer with `sign_as: Approve` still signs and counts as a signer.

```php
$signers = [['id' => 'signer-id', 'verification_method' => 'Email']];
$options = [
    'approvers' => [['id' => 'reviewer-id', 'verification_method' => 'Email']],
    'allow_handoff' => true,
];
$assignments = $client->assignments();
$quote = $assignments->estimateCost($documentId, $signers, options: $options);
if (!$quote['has_sufficient_resources']) {
    throw new RuntimeException($quote['blocking_reason'] ?? 'Insufficient resources');
}
$options['max_total_credits'] = $quote['total_credits'];
$assignment = $assignments->create($documentId, $signers, options: $options);
```

Both requests send `method: virtual`, `signers` and the options at the top level. The
[estimate and assignment](API_REFERENCE.md#assignment-schemas) keep their usual shapes.
Only reviewers receive invitations initially. Their approval adds no signature, field or
entry to the signer count. Once all approve, the first group of signers is invited.
A rejection stops the request. Track `document_approved` and `approval_rejected` separately
from `signer_signed_document`.

After `verifyCode()`, read the role with the participant's own code. The three participant
operations below send only `['signer-access-code' => '<signer-access-code>']` in the query.

```php
$session = $public->signerSession();
$workflow = $session->workflow($accessCode); // GET /signers/workflow, no body
// Approver response
['role' => 'approver', 'handoff' => null];
// Signer response when a transfer is available
[
    'role' => 'signer',
    'handoff' => [
        'documents' => [['id' => 'document-id', 'name' => 'Terms.pdf']],
        'channels' => ['Email'],
        'credits' => 0,
    ],
];
```

For an `approver`, show the document and wait for an explicit decision. Approval uses
`POST /signers/approve` and returns `[]`. Calling `approve($accessCode)` sends no body.
When scrolling is required, only pass true after the viewer reaches the end. Approval
sends `['scrolled_to_end' => true]` in the JSON body. Signing uses a query parameter.

```php
if ($workflow['role'] === 'approver' && $decision === 'approve') {
    $session->approve($accessCode, scrolledToEnd: $reachedEnd);
} elseif ($workflow['role'] === 'approver' && $decision === 'reject') {
    $session->decline($documentId, $assignmentId, $accessCode, $reason);
}
```

For a `signer`, hide the transfer action when `handoff` is null. Otherwise show every
listed document and require confirmation. The sender must have enabled `allow_handoff`
(default false). Only verified, active Email or Whatsapp signers outside embedded signing
can transfer. The new recipient must be new to the workspace and must verify independently.

```php
$pending = $workflow['handoff'];
if ($pending !== null && $confirmed && $pending['channels'] === ['Email']) {
    $session->handoff(
        $accessCode,
        array_column($pending['documents'], 'id'),
        'New Recipient',
        'New director',
        email: 'new@example.com',
    );
}
// POST /signers/handoff sends this body and returns []
[
    'document_ids' => ['document-id'], 'full_name' => 'New Recipient',
    'reason' => 'New director', 'email' => 'new@example.com',
];
```

For `Whatsapp`, use `whatsappPhoneNumber` to send `whatsapp_phone_number` in place of
`email`. The original invitation channel and price apply. An envelope requires all remaining
eligible documents in the returned order and incurs one invitation. The old pending links
expire. The new recipient cannot transfer again.

## Sender replacement

The original sender can replace a pending Email or Whatsapp signer with another existing
workspace contact on a paid plan, even if participant handoff is disabled. Use the sender's
workspace credentials. The sender needs access to every affected document. The new signer
must be reachable on the listed channels and outside the document or envelope. An approver
or embedded signer is ineligible.

```php
$assignments = $client->assignments();
$preview = $assignments->previewReplacement($documentId, $signerId);
// GET /documents/{documentId}/signers/{signerId}/replacement has no query or body
[
    'documents' => [
        ['id' => 'terms-id', 'name' => 'Terms.pdf'],
        ['id' => 'annex-id', 'name' => 'Annex.pdf'],
    ],
    'channels' => ['Email'], 'credits' => 0,
];

// Use the preview the sender confirmed, including a zero credit ceiling.
if ($confirmed) {
    $assignments->replaceSigner(
        $documentId,
        $signerId,
        'new-signer-id',
        array_column($preview['documents'], 'id'),
        'New director',
        maxTotalCredits: $preview['credits'],
    );
}
// POST /documents/{documentId}/signers/{signerId}/replacement sends this body and returns []
[
    'document_ids' => ['terms-id', 'annex-id'], 'reason' => 'New director',
    'signer_id' => 'new-signer-id', 'max_total_credits' => 0,
];
```

Omitting the ceiling leaves the price uncapped. The current step determines when the invitation
goes out. Existing signatures, field positions and signing steps remain in place.
Both transfer operations require a plain-text reason of 1–255 characters. On HTTP 409,
read the scope and cost again and ask for a fresh decision. Never replay a transfer automatically.
See the [webhook payloads](API_REFERENCE.md#event-catalog) for `signer_handoff` and `signer_replaced`.

## Scroll confirmation

Set `options: ['require_scroll_to_end' => true]` when calling `assignments()->create()` or
`assignments()->schedule()`. The API accepts a JSON boolean or null. Use the signer code to
read the requirement while the code is open.

```php
$document = $public->signerSession()->currentDocument($accessCode, expand: 'require_scroll_to_end');
// GET /sign adds require_scroll_to_end to the signing document.
$required = $document['require_scroll_to_end'] ?? false;
```

When required, keep the signing action disabled until the signer reaches the end. On their
explicit signing action, pass `scrolledToEnd: true` to `sign()`. For `signMultiple()`, the
declaration applies to every document in the list. Only send it after observing each one.
The SDK adds `scrolled_to_end=true` to the signer query and leaves the body unchanged. Omitting
a required declaration returns `400 ScrollToEndRequired`. The certificate records the declaration.
See the [signing requests and responses](API_REFERENCE.md#signer-session-signersessionresource).

## Signature image

Set `require_signature_image` to `true` to have each signer store a signature image before signing
a virtual document. The image then appears on the certificate page. Pass it in the options of
`assignments()->create()`, `assignments()->schedule()` and `documents()->createFromTemplate()`, or at
the top level of an envelope request. It accepts a JSON boolean or null, changes no price and is set
on creation only. An envelope applies it to every document, including those added later.

```php
$assignment = $client->assignments()->create('document-id', [['id' => 'signer-id']], options: [
    'require_signature_image' => true,
]);

// On the signing page, after the signer verifies and confirms their data:
$session = $public->signerSession();
$session->uploadSignature($accessCode, 'signature', $pngBytes); // Response: []
$session->sign('document-id', 'assignment-id', $accessCode, []);
```

Without an image, `sign()` and `signMultiple()` answer `400 SignatureMissing` and sign nothing. An
image the signer stored for an earlier document counts. A `DigitalCertificate` signer needs none.
`collect` assignments always require both the signature and the initials images.

## Hidden signers

On paid plans, set `hide_signers` to `true` so the signers do not see each other. Add
`hide_signer_count: true` to keep them from learning how many they are. Pass both in the options of
`assignments()->create()`, `estimateCost()` and `schedule()`, of `documents()->createFromTemplate()` and
`estimateCostFromTemplate()`, or at the top level of an envelope request. Both accept a JSON boolean or
null, change no price and are set on creation only. An envelope applies them to every document,
including those added later.

```php
$assignment = $client->assignments()->create(
    'document-id',
    [['id' => 'first-signer-id'], ['id' => 'second-signer-id']],
    options: ['hide_signers' => true, 'hide_signer_count' => true],
);
// POST /documents/document-id/assignments
// {"method":"virtual","signers":[{"id":"first-signer-id"},{"id":"second-signer-id"}],
//  "hide_signers":true,"hide_signer_count":true}

// The sender still reads every signer. Both keys are absent unless they were sent as true.
$assignment['hide_signers'];      // true
$assignment['hide_signer_count']; // true
```

- The sender is still named, even when the sender also signs. People who follow the document are told who
  declined, including a signer who is one of them.
- Where a response has `signers`, `copy_receivers` or `summary.signers`, a signer's code reads only that signer
  there. With `hide_signer_count`, `summary` counts only them and their `step` is 1.
- Each signer's certified copy names no other signer. The sender, approvers and copy receivers get the
  whole document.
- With `hide_signer_count`, `documents()->verify()` returns null for `signer_count` and
  `completed_count`.
- The text of the document is not changed: names written in it stay visible.

The API answers `403 PlanRestricted` on the free plan, and `400` with a `DigitalCertificate` signer or for
`hide_signer_count` without `hide_signers: true`.

## Correcting a signer's contact

Changing a signer's email or WhatsApp number with `signers()->update()` invalidates pending codes and the
links that ask for them. `DigitalCertificate` and `IdDocumentFaceMatchBasic` links open without a code and
keep working unless you also send `cancel_previous_links: true`, which replaces those sent through the
changed channel:

```php
$signer = $client->signers()->update('signer-id', [
    'email' => 'new-address@example.com',
    'cancel_previous_links' => true,
]);
// PUT /accounts/{accountId}/signers/signer-id with this body; returns the updated Signer.

$client->assignments()->resend('document-id', 'assignment-id', 'signer-id');
```

The new address becomes the one invited, but the update sends nothing: resend the invitation. The key
accepts a JSON boolean or null and has no effect when neither contact changes. The API answers `400` when
it is true and the request clears the contact instead of replacing it. A signer who has already signed
keeps their link; in an envelope, once they have signed all of its documents. A contact the signer
already verified on a document in progress cannot be changed (`400`).

## Stop automatic reminders

`signerSession()->stopReminders(string $accessCode): array` sends
`PUT /v1/signers/stop-reminders` with query
`['signer-access-code' => '<access-code>']` and no request body or workspace credential. It may be
called before the signer verifies their email or phone, and repeating it is safe.

```php
$query = ['signer-access-code' => '<access-code>'];
$body = null;

// API response:
$response = ['data' => [], 'status' => 200, 'message' => ''];

$result = $public->signerSession()->stopReminders($accessCode);
// SDK response:
$result = [];
```

For a document in an envelope, the call stops automatic reminders for that signer's whole envelope.
Manual reminders and the notice before the deadline still go out. A sequential step that has not
started returns 400, an unknown code returns 401, and a code closed for more than 30 minutes returns
410.

## Signing-page language

`signerSession()->setLanguage(string $accessCode, string $language): array` sends
`PUT /v1/signers/language` with query `['signer-access-code' => '<access-code>']` and body
`['language' => 'en']`, never with a workspace credential. `pt-BR` and `en` are accepted; regional
variants match their language (`en-US` is saved as `en`). It may be called before verification.
The signing page and the signer's messages use it, and it stays on the signer for their later
signature requests in the same workspace. WhatsApp messages are always in Brazilian Portuguese.

```php
$result = $public->signerSession()->setLanguage($accessCode, 'en');
// SDK response:
$result = ['language' => 'en'];
```

An unsupported language returns 400, an unknown code 401, and a closed code 410. The signer's
choice appears as `language` on signer payloads.

## Branding

`signerSession()->theme(string $accessCode): array` sends `GET /v1/sign/theme` with query
`['signer-access-code' => '<access-code>']`, no body. Available before verification and after document
deletion. A sequential step that has not started returns 400; an unknown code returns 401.
The SDK returns:

```php
[
    'account_name' => 'Example workspace',
    'primary_color' => '123456',
    'secondary_color' => 'ffffff',
    'logo' => 'https://api.assinafy.com.br/v1/sign/logo',
]
```

Colors are six hex digits without `#`: primary is the button background, secondary its text.
`logo` is null when absent. The URL has no credential; use the SDK's `logo()` method to fetch it.

`signerSession()->logo(string $accessCode): string` sends `GET /v1/sign/logo` with the same
query, no body, and returns `image/*` bytes. It has the same authentication and step requirements.
No logo returns 404.

```php
$theme = $public->signerSession()->theme($accessCode);
if ($theme['logo'] !== null) {
    $imageBytes = $public->signerSession()->logo($accessCode);
}
```

## Send the certified copy

`signerSession()->sendCertifiedCopy(string $accessCode, ?string $documentId = null): array`
sends `POST /v1/sign/certified-copy`, query `['signer-access-code' => '<access-code>']`.
By default there is no request body. Optional body `['document_id' => 'document-id']` selects
another document in the code's envelope that this signer signed; outside an envelope it is ignored.
A document outside that envelope or not assigned to this signer returns 404.

The signer must have signed and the document must be certified. A closed signer code still works,
even after workspace deletion. `GET /v1/sign` exposes `certified_copy` availability. The message
uses the original signing contact and channel, not a subsequently edited signer record.

```php
$result = $public->signerSession()->sendCertifiedCopy($accessCode);
// SDK response:
$result = [
    'available' => true,
    'notification_method' => 'Email',
    'resends_left' => null,
    'sent_to' => 's***@example.com',
];
```

Email permits one resend every two minutes and ten per 24 hours. WhatsApp permits one per signature
request, then the signer must contact the sender; its response has `resends_left => 0` and
`available => false`. A replacement link lasts 30 minutes. Unavailable copies return 409;
rate limits return 429. A failed send returns 500 without consuming a resend. The SDK never retries
these mutations automatically.

## Download a delivered link

`signerDocuments()->downloadFromToken(string $token, bool $pades = false): string` sends
`GET /v1/signers/downloads/{token}`, adding `/pades` when requested. No query, body or other
credential is sent. Response: complete `application/pdf` bytes. The completion link lasts seven
days. Resent links last 30 minutes. A [retention notice](API_REFERENCE.md#document-retention)
link lasts until erasure. Once erased, the document returns 410 on download even with an expired
link, and `certified_copy.available` is false. PAdES requires that artifact and otherwise returns 404.

```php
$pdfBytes = $public->signerDocuments()->downloadFromToken($downloadToken, pades: true);
file_put_contents('/private/storage/signed.pdf', $pdfBytes, LOCK_EX);
```

Expired or unknown links answer 302. Redirect following remains disabled: the SDK raises
`ApiException` instead of returning an HTML expired-link page as PDF bytes. Do not log the
redirect Location, which may contain the token.

## Resend from an expired link

`signerDocuments()->resendDownload(string $token): array` sends
`POST /v1/signers/downloads/{token}/resend`, no query/body or other credential.
A known expired token is accepted; the document must be certified and the token must belong to
a signature request with an original delivery contact. Copy-receiver tokens return 409.
Unknown tokens return 404. Channel, contact, limits and 30-minute replacement validity match
`sendCertifiedCopy()` above.

```php
$result = $public->signerDocuments()->resendDownload($expiredDownloadToken);
// SDK response:
$result = [
    'available' => false,
    'notification_method' => 'Whatsapp',
    'resends_left' => 0,
    'sent_to' => '+55******0001',
];
```

## Signer capacity on the certificate

The following workspace methods are part of the production API contract at
[api.assinafy.com.br/v1/docs](https://api.assinafy.com.br/v1/docs). They do not use a signer access code.

Pass `sign_as` in each signer to `assignments()->create()`, `estimateCost()` or `schedule()`, or
in the signer options of `uploadAndRequestSignatures()`. For example:

```php
$signers = [['id' => 'signer-id', 'sign_as' => 'Witness']];
$estimate = $client->assignments()->estimateCost('document-id', $signers);
$assignment = $client->assignments()->create('document-id', $signers);
$capacities = $client->assignments()->signerCapacities('document-id');
// SDK response:
$capacities = [['signer_id' => 'signer-id', 'sign_as' => 'Witness']];
```

`signerCapacities(string $documentId): array` sends
`GET /v1/documents/{documentId}/signer-capacities`, no body/query, with workspace credentials
or OAuth `documents:read`. It returns `[]` before assignment and otherwise follows signer order.
Capacity is fixed at assignment creation, appears on the certificate row, and does not change
verification, signing order or cost. It is absent from the ordinary assignment and webhook bodies.
Omitting it or sending null means `Sign`.

For an ordinary assignment, one existing contact can sign in two capacities. Repeat the exact
ID twice, with distinct explicit capacities and matching verification, delivery, step and
embedding settings. The contact receives one invitation, incurs one charge and signs once.

```php
$signers = [
    ['id' => 'signer-id', 'sign_as' => 'LegalRepresentative'],
    ['id' => 'signer-id', 'sign_as' => 'AttorneyInFact'],
];
$assignment = $client->assignments()->create('document-id', $signers);
$capacities = $client->assignments()->signerCapacities('document-id');
// [['signer_id' => 'signer-id', 'sign_as' => 'LegalRepresentative'],
//  ['signer_id' => 'signer-id', 'sign_as' => 'AttorneyInFact']]
```

The response lists the signer once and the certificate shows both capacities. Virtual signing
creates one item per capacity. For collect, put `sign_as` on every field of that contact and
place at least one field for each capacity. Supply the same entries when estimating. Envelopes
list each contact once with one capacity across their documents.

`AssignmentResource::SIGNER_CAPACITIES` contains the supported case-sensitive values:
`Sign`, `Approve`, `Acknowledge`, `Party`, `Witness`, `Intervening`, `Receipt`,
`IssuerEndorserGuarantor`, `IssuerEndorserGuarantorSurety`, `Surety`, `PartySurety`,
`JointDebtor`, `PartyJointDebtor`, `ContractingParty`, `ContractedParty`, `Landlord`, `Tenant`,
`Buyer`, `Seller`, `AttorneyInFact`, `LegalRepresentative`, `Employer`, `Employee`.

## Notification history

`assignments()->notificationHistory(string $documentId): array` sends
`GET /v1/documents/{documentId}/notification-history`, no body/query. Use workspace credentials
or OAuth `documents:read`. Before assignment it returns `[]`; otherwise:

```php
[
    ['signer_id' => 'signer-id', 'notification_history' => [
        [
            'event' => 'signature_request',
            'status' => 'sent',
            'error_code' => null,
            'error_message' => null,
            'sent_at' => '2027-01-02T12:00:00Z',
            'failed_at' => null,
            'delivered_at' => null,
            'opened_at' => null,
        ],
    ]],
]
```

`status` is the furthest stage: `sent`, `delivered`, `opened` or `failed`. Delivery/open timestamps
are nullable; the SDK retains them when returned. An open can mean an email open/click or a
WhatsApp read and is not proof that a person read the document. A failure can supply localized
`error_message` and `error_code`: `MailboxFull`, `AddressNotFound`, `AddressSuppressed`,
`ContentRejected`, `MarkedAsSpam`, `NotOnWhatsapp`, `RecipientRestricted`, `NotSent` or `Unknown`.
Do not log these records as general diagnostics; they may contain personal data.

## Document observers

`documents()->watchers(string $documentId): array` sends `GET /v1/documents/{documentId}/watchers`,
no body/query. `setWatchers(string $documentId, array $watcherIds): array` sends `PUT` on the same
path with `['watcher_ids' => ['contact-id']]`. These methods require an API key or user-session
Bearer; marketplace OAuth cannot use them.

```php
$watchers = $client->documents()->setWatchers('document-id', ['contact-id']);
// Both methods return complete contact records:
$watchers = [[
    'resource' => 'signer', 'id' => 'contact-id', 'full_name' => 'Example Observer',
    'email' => 'observer@example.com', 'whatsapp_phone_number' => null,
    'government_id' => null, 'has_accepted_terms' => false,
]];
$client->documents()->setWatchers('document-id', []); // Clear all observers.
```

Up to ten distinct existing workspace contacts with email addresses may observe an unfinished
document. The SDK deduplicates/reindexes IDs before sending. Reading follows the saved order and
omits deleted contacts. Observers receive an email when the document expires, is declined or is
signed by everyone; it contains the document/sender names, with no link or attachment. Workspace
notification preferences do not suppress these messages. Updating a closed document is refused.

## Envelope reminder pricing

`envelopes()->estimateResendCost(string $envelopeId, string $signerId): array` sends
`POST /v1/accounts/{accountId}/envelopes/{envelopeId}/signers/{signerId}/estimate-resend-cost`,
no body/query, using workspace credentials or OAuth `documents:write`.

```php
$estimate = $client->envelopes()->estimateResendCost('envelope-id', 'signer-id');
// SDK response:
$estimate = [
    'total' => 0,
    'breakdown' => [['code' => 'NotificationEmailResend', 'name' => 'Email Notification Resend', 'cost' => 0]],
    'credit_balance' => 20,
    'has_sufficient_credits' => true,
];
```

The estimate prices one reminder for the whole envelope and neither sends nor charges. It does
not check cooldown or eligibility; `resend()` can still refuse. Use returned prices for paid
channels; a WhatsApp reminder appears as `NotificationWhatsappResend`. `credit_balance` is null
when the workspace's credits are not limited. Document and envelope reminders share the two-minute
cooldown and ten-per-day limit.
