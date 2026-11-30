# Assinafy PHP SDK examples

These examples target the Assinafy v1 sandbox. Keep production and sandbox credentials separate, load secrets from environment variables or a secret manager, and use disposable sandbox entities for operations that create, update, sign, or delete data.

The complete endpoint and response mapping is in [API_REFERENCE.md](API_REFERENCE.md).
Published releases are installable with
`composer require assinafy/php-sdk`. See [INSTALLATION.md](INSTALLATION.md) for version
constraints and development setup.

## Sandbox setup

```php
<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Assinafy\SDK\AssinafyClient;
use Assinafy\SDK\Configuration;

function requiredEnv(string $name): string
{
    $value = getenv($name);
    if (!is_string($value) || $value === '') {
        throw new RuntimeException("Missing required environment variable: {$name}");
    }

    return $value;
}

$client = AssinafyClient::create(
    apiKey: requiredEnv('ASSINAFY_API_KEY'),
    accountId: requiredEnv('ASSINAFY_ACCOUNT_ID'),
    baseUrl: Configuration::SANDBOX_BASE_URL,
);

$signerEmail = requiredEnv('ASSINAFY_TEST_SIGNER_EMAIL');
```

Do not print or log `ASSINAFY_API_KEY`, signer access codes, verification codes, passwords, or Bearer tokens.

WhatsApp signer numbers must include an explicit country code. The same public normalizer used by
signer create/update is available when preparing input elsewhere:

```php
use Assinafy\SDK\Resources\SignerResource;

$whatsappNumber = SignerResource::normalizePhoneNumber('+55 (48) 99999-0000');
// +5548999990000
```

## Upload and request signatures

The convenience workflow validates signer descriptions, uploads the file (PDF, DOC, DOCX or ODT up to 25 MB; the API converts Word and OpenDocument files to PDF), waits for document metadata by default, reuses an exact email match when one exists, creates missing signers, and creates a virtual assignment.

```php
$result = $client->uploadAndRequestSignatures(
    filePath: requiredEnv('ASSINAFY_TEST_PDF'),
    signers: [
        [
            'full_name' => 'Sandbox Signer',
            'email' => $signerEmail,
        ],
    ],
    message: 'Sandbox signature request',
    expiresAt: (new DateTimeImmutable('+7 days'))->format(DateTimeInterface::ATOM),
);

$documentId = $result['document']['id'];
$assignmentId = $result['assignment']['id'];
$signerId = $result['signer_ids'][0];
```

The helper accepts existing signer IDs as strings and accepts `verification_method`,
`notification_methods`, `embedded`, `sign_as`, and `step` in signer arrays. An ordinary assignment allows zero or one
notification method. For Email/WhatsApp verification, a non-empty notification must match; when
only one is supplied, the API infers the other, and omitting both defaults to Email.
DigitalCertificate is exempt from channel equality. The API accepts an explicit empty
notification list, which the SDK forwards unchanged.
An exact email match is reused without applying the supplied name or phone; update and verify the
stored signer first if WhatsApp is required. For DigitalCertificate and IdDocumentFaceMatchBasic,
supply an existing signer ID after setting its `government_id`; the helper deliberately does not
resolve these signers by email. The helper does not accept a `fileName` argument; the uploaded file supplies its name.

## Long-form document workflow

```php
use Assinafy\SDK\Resources\AssignmentResource;

$document = $client->documents()->upload(requiredEnv('ASSINAFY_TEST_PDF'));
$document = $client->documents()->waitUntilReady(
    documentId: $document['id'],
    maxWaitSeconds: 60,
    pollIntervalSeconds: 2,
);

$signer = $client->signers()->findByEmail($signerEmail);
if ($signer === null) {
    $signer = $client->signers()->create('Sandbox Signer', $signerEmail);
}

$assignment = $client->assignments()->create(
    documentId: $document['id'],
    signers: [
        [
            'id' => $signer['id'],
            'verification_method' => AssignmentResource::VERIFICATION_EMAIL,
            'notification_methods' => [AssignmentResource::NOTIFICATION_EMAIL],
        ],
    ],
    method: AssignmentResource::METHOD_VIRTUAL,
    options: ['message' => 'Sandbox signature request'],
);
```

`waitUntilReady()` returns when document status reaches `metadata_ready`, `pending_signature`,
`pending_identity_review`, `certificating`, or `certificated`. It throws for terminal
failure/rejection states or when the timeout expires. `ready` is not a document status:
`DocumentResource::STATUS_READY` is deprecated, and the `document_ready` webhook event is sent
once the document is `certificated`.

## Estimate assignment cost

Signer IDs are optional for cost estimation because cost depends on delivery and verification methods.
Use a prepared document that has no assignment yet. Run this estimate before the assignment-creation
call in the document workflow.

```php
$estimate = $client->assignments()->estimateCost(
    documentId: $document['id'],
    signers: [
        [
            'verification_method' => AssignmentResource::VERIFICATION_EMAIL,
            'notification_methods' => [AssignmentResource::NOTIFICATION_EMAIL],
        ],
    ],
);

if (!($estimate['has_sufficient_resources'] ?? false)) {
    throw new RuntimeException('The sandbox account does not have sufficient resources.');
}
```

### Digital-certificate assignments

`DigitalCertificate` is supported on ordinary `virtual` assignments and templates without placed
signer fields.
Each certificate signer adds the price returned by `estimateCost()` to notification cost, requires the account's
Digital Certificate feature, must have a valid CPF or CNPJ in `government_id`, and must be alone in its
signing step. Pass `government_id` when creating the signer
(`signers()->create($name, $email, null, $governmentId)`), or update an existing signer first.
Formatted CPF or CNPJ input is accepted and normalized by the server; a CNPJ may be alphanumeric.
The update response may omit or mask `government_id`; do not require it to echo the identifier.
The SDK rejects certificate signers on ordinary `collect` calls with `ValidationException` code
`digital_certificate_requires_virtual_assignment`. Template requests are forwarded; the API
returns `400` when placed signer fields make the generated assignment `collect`.
Run the following only when the feature and certificate completion flow are enabled for the
target account and environment:

```php
$certificateSignerId = requiredEnv('ASSINAFY_CERTIFICATE_SIGNER_ID');

$client->signers()->update($certificateSignerId, [
    'government_id' => requiredEnv('ASSINAFY_TEST_GOVERNMENT_ID'),
]);

$certificateEstimate = $client->assignments()->estimateCost(
    documentId: $document['id'],
    signers: [[
        'verification_method' => AssignmentResource::VERIFICATION_DIGITAL_CERTIFICATE,
        'notification_methods' => [AssignmentResource::NOTIFICATION_EMAIL],
    ]],
);

$certificateAssignment = $client->assignments()->create(
    documentId: $document['id'],
    signers: [[
        'id' => $certificateSignerId,
        'verification_method' => AssignmentResource::VERIFICATION_DIGITAL_CERTIFICATE,
        'notification_methods' => [AssignmentResource::NOTIFICATION_EMAIL],
        'step' => 1, // No other signer may share this step.
    ]],
);
```

The ordinary `signerSession()->sign()` path cannot complete an ICP-Brasil certificate signature.
The sign-operation prose names `POST /v1/signers/certificate/start` and
`POST /v1/signers/certificate/complete`, but publishes no path, authentication, request, or
response contract for either route. The SDK does not call them.

Changing a signer's already verified email or WhatsApp number is rejected while that signer has
an in-flight document. Changing an unverified channel succeeds but rotates its access and
verification codes, invalidating earlier links/OTPs; call `assignments()->resend()` afterward.
Certificated documents do not block channel updates.

## Biometric identity verification

Use the production API with the account's **ID Document + Face Match** feature. Register the
signer's valid CPF, choose Email or WhatsApp notification, and estimate before assigning:

```php
use Assinafy\SDK\Resources\AssignmentResource;

$signer = $client->signers()->create('Example Signer', 'signer@example.com', null, '52998224725');
$signers = [[
    'id' => $signer['id'],
    'verification_method' => AssignmentResource::VERIFICATION_ID_DOCUMENT_FACE_MATCH_BASIC,
    'notification_methods' => [AssignmentResource::NOTIFICATION_EMAIL],
]];
$estimate = $client->assignments()->estimateCost($documentId, $signers);
if (!($estimate['has_sufficient_resources'] ?? false)) {
    throw new RuntimeException($estimate['blocking_reason'] ?? 'Insufficient resources');
}
$assignment = $client->assignments()->create($documentId, $signers);
$assignmentId = $assignment['id'];
```

After the assigned signer obtains their own access code and explicitly consents to biometric
processing, open the hosted capture. Workspace credentials are not used for these signer calls:

```php
$session = $client->signerSession()->identityVerification($signerAccessCode);
if ($session['can_start']) {
    $session = $client->signerSession()->startIdentityVerification($signerAccessCode, true);
}
$captureUrl = $session['url'] ?? null;
```

When present, redirect to the exact capture URL, including its `#t=` fragment. It is a bearer
credential: keep it out of logs and browser storage. Only a missing or Expired session can be
started. Pending, InReview, Approved, Declined and Abandoned cannot be restarted; Declined or
Abandoned requires a new document and assignment. Resending the invitation preserves the live
session. The account is billed once per signer at assignment creation, with no restart fee.

Follow the existing signer flow after capture: view the document, confirm data and submit signing
values. InReview allows signing to continue. Once every signer has signed, the document stays
`pending_identity_review` until all required reviews are approved.

A workspace reviewer reads the verification and its available evidence:

```php
$review = $client->assignments()->identityVerification($documentId, $assignmentId, $signer['id']);
if ($review['status'] === 'InReview' && in_array('face', $review['images'], true)) {
    $faceBytes = $client->assignments()->identityVerificationImage(
        $documentId,
        $assignmentId,
        $signer['id'],
        'face',
    );
}
```

Images are `document_front`, `document_back`, `document_pdf` and `face`, as listed in the review.
They are fetched from the provider, returned as JPEG/PNG/PDF bytes with `Cache-Control: no-store`,
and stop being available once the review is decided. `evidence_available: false` can mean the
provider retains no evidence or that it is not available yet. Directly approved evidence is in
the `signer_identity_verified` activity.

Submit only the decision selected by the authorized reviewer after examining the evidence:

```php
$decided = $client->assignments()->reviewIdentityVerification(
    $documentId,
    $assignmentId,
    $signer['id'],
    $reviewerDecision, // AssignmentResource::IDENTITY_REVIEW_APPROVED or IDENTITY_REVIEW_REJECTED
    $reviewerNote,     // optional, at most 2000 characters
);
```

Approval releases certification after all signatures and reviews are complete. Rejection cancels
the document (`rejected_by_user`) and notifies every signer and copy receiver. The note is recorded
in activity and sent to the provider, but never shown to the signer. Then use the ordinary
artifact-download and signature-hash verification flow. The SDK returns provider status and
payload fields unchanged; [the API reference](API_REFERENCE.md#assignment-schemas) describes all
session and review response fields.

## List and search documents

Paginated methods retain the API envelope and add a normalized `pagination` entry from response headers.

```php
$page = $client->documents()->list(
    page: 1,
    perPage: 20,
    filters: ['status' => 'pending_signature'],
);

$matches = $client->documents()->search(
    term: 'sandbox',
    page: 1,
    perPage: 20,
    filters: ['status' => 'pending_signature'],
);

foreach ($matches['data'] ?? [] as $match) {
    echo ($match['name'] ?? 'Unnamed document') . PHP_EOL;
}
```

## Account and authenticated-user statistics

These methods implement the published contract: account statistics cover the configured
workspace, and user statistics aggregate every account available to the authenticated user.
Both statistics routes are available in sandbox and production:

```php
use Assinafy\SDK\Resources\AccountResource;
use Assinafy\SDK\Resources\UserResource;

$accountMonthly = $client->accounts()->stats(AccountResource::GRANULARITY_MONTHLY);
$accountDaily = $client->accounts()->stats(
    AccountResource::GRANULARITY_DAILY,
    (new DateTimeImmutable())->format('Y-m'),
);

$profile = $client->users()->get();
$userMonthly = $client->users()->stats(UserResource::GRANULARITY_MONTHLY);
```

Daily granularity requires a `YYYY-MM` month. `users()->get()` and `users()->stats()` also accept
an optional Bearer token when used during authentication bootstrap. Keep production handling for
API errors and account permissions in the target environment.

## Download document artifacts

Download methods return raw bytes rather than JSON.

```php
use Assinafy\SDK\Resources\DocumentResource;

$originalPdf = $client->documents()->download(
    $documentId,
    DocumentResource::ARTIFACT_ORIGINAL,
);

$signedPdf = $client->documents()->download(
    $documentId,
    DocumentResource::ARTIFACT_CERTIFICATED,
);

file_put_contents('sandbox-original.pdf', $originalPdf);
file_put_contents('sandbox-certificated.pdf', $signedPdf);

$certificateDocumentId = getenv('ASSINAFY_CERTIFICATE_DOCUMENT_ID');
if (is_string($certificateDocumentId) && $certificateDocumentId !== '') {
    $padesPdf = $client->documents()->download(
        $certificateDocumentId,
        DocumentResource::ARTIFACT_PADES,
    );
    file_put_contents('sandbox-pades.pdf', $padesPdf);
}
```

The `pades` artifact contains the signers' ICP-Brasil signatures plus Assinafy's certification box
and exists only when the document had digital-certificate signers. `bundle` returns a ZIP of the
original, certificated, and certificate-page artifacts, plus `pades` when present. Do not request
`pades` unconditionally in a general document workflow.

## Templates

Template upload, detail, update, delete, and page download are runtime-supported compatibility
operations outside the published OpenAPI document.

```php
$template = $client->templates()->create(requiredEnv('ASSINAFY_TEST_PDF'));
$template = $client->templates()->waitUntilReady(
    templateId: $template['id'],
    maxWaitSeconds: 60,
    pollIntervalSeconds: 2,
);

$client->templates()->update($template['id'], [
    'name' => 'Sandbox template',
    'document_name' => 'Sandbox generated document',
    'message' => 'Please review this sandbox document.',
]);

if (isset($template['pages'][0]['id'])) {
    $pageImage = $client->templates()->downloadPage(
        $template['id'],
        $template['pages'][0]['id'],
    );
    file_put_contents('sandbox-template-page.jpg', $pageImage);
}
```

Use `documents()->createFromTemplate()` only after roles and field placements have been configured in Assinafy. Bind each signer to a real `role_id` returned by the selected template rather than hard-coding an ID.
The following example uses a configured template with one signing role and no required editor
fields. Other templates need a signer binding for each required role and all required editor values.

```php
$template = $client->templates()->get(requiredEnv('ASSINAFY_TEST_TEMPLATE_ID'));
$signingRoles = array_values(array_filter(
    $template['roles'],
    static fn (array $role): bool => strcasecmp($role['assignment_type'], 'Signer') === 0,
));
if ($signingRoles === []) {
    throw new RuntimeException('Configure signing roles in the Assinafy web app first');
}
$roleId = $signingRoles[0]['id'];

$created = $client->documents()->createFromTemplate(
    templateId: $template['id'],
    signers: [
        ['role_id' => $roleId, 'id' => $signerId],
    ],
    options: ['name' => 'Sandbox generated document'],
);
```

Do not apply the ordinary assignment's max-one/coupling validation to template payloads. Template
cost estimation and creation accept duplicate entries such as
`notification_methods: ['Email', 'Email']`, which the SDK preserves.

## Contract tracking

Contract tracking is the API's Contract Lifecycle Management (CLM) capability.

Set terms on an existing document, then read or filter them. OAuth clients use `documents:read`
for reads and `documents:write` for mutations. Writes return 403 unless the workspace plan includes
contract tracking.

```php
$contract = $client->contracts()->update($documentId, [
    'status' => 'active',
    'counterparty_name' => 'Example Company',
    'counterparty_taxpayer_id' => '11.222.333/0001-81',
    'value' => 120000.50,
    'currency' => 'BRL',
    'start_date' => '2026-11-01',
    'end_date' => '2027-10-31',
    'auto_renew' => true,
    'renewal_term_months' => 12,
    'notice_period_days' => 30,
    'owner_id' => requiredEnv('ASSINAFY_CONTRACT_OWNER_ID'),
    'metadata' => ['crm_stage' => 'won'],
    'external_references' => [['system' => 'erp', 'id' => 'C-1042']],
]);

$sameContract = $client->contracts()->get($documentId);
$contracts = $client->contracts()->list(1, 25, [
    'status' => 'active,expired',
    'counterparty' => 'Example',
    'end_date_from' => '2026-11-01',
    'end_date_to' => '2027-12-31',
    'ending_within_days' => 90,
    'external_system' => 'erp',
    'external_id' => 'C-1042',
    'sort' => 'end_date',
    'expand' => 'document',
]);
```

`external_references` replaces the entire list. Send `[]` or `null` to clear it. To avoid
overwriting another writer, pass back the exact `updated_at` from `get()` or `update()`:

```php
$contract = $client->contracts()->update($documentId, [
    'notice_period_days' => 60,
    'counterparty_name' => null,
    'updated_at' => $contract['updated_at'],
]);
```

An amendment is its own uploaded document. Link it to the root and include only the terms the
instrument changes. The link applies after the amendment document is certificated.

```php
$amendment = $client->contracts()->update($amendmentDocumentId, [
    'parent_document_id' => $documentId,
    'relation_type' => 'amendment',
    'value' => 130000,
    'end_date' => '2028-06-30',
]);

$family = $client->contracts()->related($amendmentDocumentId);
```

Renew by the current term or an explicit later end date. Using `term` or `updated_at` makes an
ambiguous retry safe: a second renewal is rejected instead of advancing twice.

```php
$renewed = $client->contracts()->renew($documentId, [
    'term' => $contract['term'],
    'value' => 126000,
    'updated_at' => $contract['updated_at'],
]);

$terminated = $client->contracts()->terminate($documentId, [
    'reason' => 'Supplier replaced',
    'updated_at' => $renewed['updated_at'],
]);
```

`get()` returns `document_contract` for a root or `document_contract_amendment` for a linked
document. `related()` always returns the root with its `amendments`. Document responses expose
`has_contract`; contract changes and lifecycle alerts use the `document_contract_*` webhook events.

## Public authentication

Use a public client before an API key exists:

```php
$publicClient = AssinafyClient::forAuth(Configuration::SANDBOX_BASE_URL);
```

For marketplace connections, see [Marketplace OAuth](#marketplace-oauth) below and the full
[OAuth guide](OAUTH.md). The legacy `socialLoginUrl()` and `socialLoginCallbackUrl()` URL builders
are separate from authorization-code/PKCE integration.

For password login, load both values from secret input and never commit them:

```php
$session = $publicClient->auth()->login(
    requiredEnv('ASSINAFY_LOGIN_EMAIL'),
    requiredEnv('ASSINAFY_LOGIN_PASSWORD'),
);

$accessToken = $session['access_token'];
```

Use the explicit token while discovering accounts, then configure it globally for every
workspace resource:

```php
$accounts = $publicClient->accounts()->list($accessToken);

$bearerClient = AssinafyClient::forBearer(
    accessToken: $accessToken,
    accountId: $accounts['data'][0]['id'],
    baseUrl: Configuration::SANDBOX_BASE_URL,
);

$authenticatedUser = $bearerClient->users()->get();
$bearerDocuments = $bearerClient->documents()->list(page: 1, perPage: 20);
```

`users()->get()` normalizes both an `AuthUser` response and the wrapped
`{user: AuthUser, accounts: AuthAccount[]}` form, so `$authenticatedUser` is always the user
object. Continue using `accounts()->list()` for account discovery.

## Marketplace OAuth

Connect a customer's workspace without ever handling their password or API key. OAuth is
available in production and sandbox. Use the API base URL, authorization issuer and registered
application from the same environment throughout the connection.

```php
use Assinafy\SDK\Exceptions\ApiException;
use Assinafy\SDK\Resources\OAuthResource;

$oauthBaseUrl = Configuration::SANDBOX_BASE_URL;
$expectedIssuer = 'https://auth-sandbox.assinafy.com.br';
$oauthClient = AssinafyClient::forAuth($oauthBaseUrl);
$oauth = $oauthClient->oauth(
    requiredEnv('ASSINAFY_OAUTH_CLIENT_ID'),
    getenv('ASSINAFY_OAUTH_CLIENT_SECRET') ?: null,  // null for a public application
);
```

Read the endpoints from discovery instead of hardcoding them, and check the issuer you get back:

```php
$resource = $oauth->protectedResourceMetadata();
if (($resource['authorization_servers'][0] ?? null) !== $expectedIssuer) {
    throw new RuntimeException('Unexpected OAuth authorization server');
}
$server = $oauth->authorizationServerMetadata($expectedIssuer);

if (($server['issuer'] ?? null) !== $expectedIssuer) {
    throw new RuntimeException('Unexpected OAuth issuer');
}
```

Start a connection. Each call mints a fresh verifier and state; persist the whole transaction in
the user's authenticated session and redirect with a full page navigation:

```php
$start = $oauth->startAuthorization('https://app.example.com/integrations/assinafy/callback', [
    OAuthResource::SCOPE_DOCUMENTS_READ,
    OAuthResource::SCOPE_DOCUMENTS_WRITE,
    OAuthResource::SCOPE_ACCOUNT_READ,
    OAuthResource::SCOPE_OPENID,
    OAuthResource::SCOPE_PROFILE,
    OAuthResource::SCOPE_EMAIL,
    OAuthResource::SCOPE_OFFLINE_ACCESS,
], ['issuer' => $server['issuer'], 'authorization_endpoint' => $server['authorization_endpoint']]);

$_SESSION['assinafy_oauth'] = $start + ['created_at' => time()];
header('Location: ' . $start['authorization_url'], true, 302);
exit;
```

On the redirect URI, validate the callback and exchange the code. The code is single-use and
expires 60 seconds after approval:

```php
$transaction = $_SESSION['assinafy_oauth'] ?? null;
unset($_SESSION['assinafy_oauth']);

if (!is_array($transaction) || time() - $transaction['created_at'] > 600) {
    throw new RuntimeException('Invalid or expired OAuth transaction');
}

try {
    $code = $oauth->handleCallback($_GET, $transaction);
    $tokens = $oauth->exchangeCode($code, $transaction);
} catch (ApiException $e) {
    // 'access_denied' when the user declined, 'invalid_grant' for a stale or replayed code.
    throw new RuntimeException('Authorization was not completed: ' . $e->getMessage());
}

$grantedScopes = explode(' ', $tokens['scope']);
$hasRefreshToken = isset($tokens['refresh_token']);
```

The token belongs to the one workspace the user selected. Store its ID with the connection:

```php
$accounts = $oauthClient->accounts()->list($tokens['access_token']);
$authorizedAccountId = $accounts['data'][0]['id'];

$connected = AssinafyClient::forBearer(
    $tokens['access_token'],
    $authorizedAccountId,
    $oauthBaseUrl,
);
$documents = $connected->documents()->list(page: 1, perPage: 20);
```

Renew under a per-connection lock, saving the new refresh token before anything else — a replayed
refresh token ends the whole connection:

```php
$lock->acquire($connectionId);
try {
    $renewed = $oauth->refresh($store->currentRefreshToken($connectionId));
    $store->replaceTokens($connectionId, $renewed);
} catch (ApiException $e) {
    if ($e->getMessage() === 'invalid_grant') {
        $store->markDisconnected($connectionId);  // ask the user to connect again
    }
    throw $e;
} finally {
    $lock->release($connectionId);
}
```

A missing permission arrives as a `403` naming the scope in its challenge. Treat it as a prompt to
reconnect, not to retry:

```php
try {
    $connected->documents()->upload($pdfPath);
} catch (ApiException $e) {
    $challenge = $e->getResponseHeaderLine('WWW-Authenticate');
    if (str_contains($challenge, 'insufficient_scope')) {
        // Bearer error="insufficient_scope", scope="documents:write", resource_metadata="..."
        $store->requestReconnect($connectionId, $challenge);
    }
}
```

Read OIDC claims through userinfo rather than decoding the `id_token`, and revoke on disconnect:

```php
$claims = $oauth->userinfo($tokens['access_token']);
// ['sub' => 'user-id', 'name' => 'Example User', 'email' => 'person@example.com',
//  'email_verified' => true]

$oauth->revoke(
    $store->currentRefreshToken($connectionId),
    OAuthResource::TOKEN_TYPE_HINT_REFRESH,
);
$store->forget($connectionId);
```

Revocation answers `200` for every token outcome, including one that never existed, so a success
is not evidence the token was valid. Validating an `id_token` needs a maintained OIDC library for
the RS256 signature, issuer, audience, expiration and nonce; the SDK ships none.

## Notification preferences

The authenticated user's 13 owner-facing document and contract email preferences default to `true` and are
always returned as a complete map. A non-empty update may contain any subset; omitted values stay
unchanged. Account and security email such as welcome messages, password resets, invitations, and
account deletion cannot be disabled here. Both methods are available in sandbox and production:

```php
$preferences = $bearerClient->users()->notificationPreferences();
// [
//     'DocumentCompleted' => true,
//     'SignerDeclined' => true,
//     'DocumentCancelled' => true,
//     'DocumentAboutToExpire' => true,
//     'DocumentExpired' => true,
//     'DocumentExpirationReset' => true,
//     'DocumentProcessingFailed' => true,
//     'TemplateProcessingFailed' => true,
//     'SignerWhatsappFailed' => true,
//     'ContractRenewalNotice' => true,
//     'ContractExpiring' => true,
//     'ContractExpired' => true,
//     'ContractRenewed' => true,
// ]

$updatedPreferences = $bearerClient->users()->updateNotificationPreferences([
    'DocumentAboutToExpire' => false,
    'SignerWhatsappFailed' => true,
]);
// The response is the same complete 13-key boolean map.
```

API keys are created, read and revoked in the Assinafy app; the SDK only uses them. The password
change accepts a nullable per-call token. Pass `null` to fall back to the API key or global Bearer
token configured on the client; pass `$accessToken` when using `forAuth()`:

```php
// This changes a credential. Run it only for a disposable sandbox user.
$bearerClient->auth()->changePassword(
    null,
    requiredEnv('ASSINAFY_LOGIN_EMAIL'),
    requiredEnv('ASSINAFY_LOGIN_PASSWORD'),
    requiredEnv('ASSINAFY_LOGIN_NEW_PASSWORD'),
);
```

Changing a password requires a disposable user, password control and a recovery plan.

## Public document send-token

This endpoint sends a real sandbox notification. Supply a recipient and channel; the recipient
must already be a signer assigned to the target document. An arbitrary email address is rejected.
The workflow above creates that assignment before this call:

```php
use Assinafy\SDK\Resources\DocumentResource;

$publicClient->documents()->sendToken(
    documentId: $documentId,
    recipient: $signerEmail,
    channel: DocumentResource::SEND_TOKEN_CHANNEL_EMAIL,
);
```

The successful request asks Assinafy to resend the existing signing link and access code; it does not return that
code. Read it from the assigned signer's controlled inbox. The assignment's `signing_urls` expose
only signer IDs and URLs; a URL path segment is not the signer access code.

## Signer-facing flow

Signer-facing methods do not authenticate with the workspace API key. The SDK sends the
inbox-delivered per-signer code in the `signer-access-code` query parameter. Treat that code as a
secret and use a public client when implementing the signer experience. These calls are runnable
only when you control the recipient inbox and supply a real code:

```php
$signerClient = AssinafyClient::forAuth(Configuration::SANDBOX_BASE_URL);
$accessCode = requiredEnv('ASSINAFY_SIGNER_ACCESS_CODE');
$documentId = requiredEnv('ASSINAFY_TEST_DOCUMENT_ID');
$assignmentId = requiredEnv('ASSINAFY_TEST_ASSIGNMENT_ID');

$session = $signerClient->signerSession();

$signerProfile = $session->self($accessCode);
$session->verifyCode(
    $accessCode,
    requiredEnv('ASSINAFY_TEST_VERIFICATION_CODE'),
);
$session->acceptTerms($accessCode);
```

`acceptTerms()` sends `signer-access-code` in the query and deliberately sends no request body.
For a virtual assignment, confirm the signer data, load the current document, and finalize with
an empty field list:

```php
$confirmedSigner = $session->confirmData(
    documentId: $documentId,
    accessCode: $accessCode,
    data: [
        'email' => requiredEnv('ASSINAFY_TEST_SIGNER_EMAIL'),
        'has_accepted_terms' => true,
    ],
);

$currentDocument = $session->currentDocument($accessCode);
$session->sign($documentId, $assignmentId, $accessCode, []);
```

Collect assignments require both saved images before signing, even without an initial field:

```php
$session->uploadSignature($accessCode, 'signature', file_get_contents('signature.png'));
$session->uploadSignature($accessCode, 'initial', file_get_contents('initial.png'));
```

Submit field entries using the API's camelCase field names. Optional/read-only omissions are filled
by the server; signature, initial and signatureDate rendering uses stored images/date. Required
items still need a nonempty submitted value (for example, `signed` for a signature item):

```php
$session->sign($documentId, $assignmentId, $accessCode, [
    [
        'itemId' => requiredEnv('ASSINAFY_TEST_ITEM_ID'),
        'fieldId' => requiredEnv('ASSINAFY_TEST_FIELD_ID'),
        'pageId' => requiredEnv('ASSINAFY_TEST_PAGE_ID'),
        'value' => 'Sandbox value',
    ],
]);
```

For a DigitalCertificate assignment, set `government_id` on the workspace signer before assignment
creation, then send `has_accepted_terms: true` to `confirmData()` before `currentDocument()`. The certificate completion routes have no
published wire contract and are not implemented by this SDK.

Signer document methods use the same query authentication, including search and download:

```php
$signerId = requiredEnv('ASSINAFY_SIGNER_ID');
$signerDocuments = $signerClient->signerDocuments();

$current = $signerDocuments->current($signerId, $accessCode);
$matches = $signerDocuments->search($signerId, $accessCode, 'sandbox');
$list = $signerDocuments->list($signerId, $accessCode, ['page' => 1, 'per-page' => 20]);

$pdf = $signerDocuments->download(
    $signerId,
    $documentId,
    $accessCode,
    DocumentResource::ARTIFACT_ORIGINAL,
);
```

## Fields and tags

```php
$field = $client->fields()->create('text', 'Sandbox field', [
    'is_required' => true,
]);

$validation = $client->fields()->validate($field['id'], 'Sandbox value');
$fieldTypes = $client->fields()->types();

$tag = $client->tags()->create('Sandbox');
$client->documents()->appendTags($documentId, [$tag['name']]);
$documentTags = $client->documents()->listTags($documentId);
```

Document-tag replace/append requests use names and auto-create missing names. List returns tag
objects; detach takes a tag ID. `tags()->list()` requests every page and returns the complete
workspace list. With a signer access code, `fields()->validate()` and `validateMultiple()` send
the code alone, without the workspace credential. Template
create/get/update/delete and page download are separate runtime-supported compatibility methods
outside the published OpenAPI path inventory.

## Webhook endpoints and signed receiver

An account can register 1 endpoint, or up to 3 on paid plans. Each endpoint has its own URL,
events and signing setting.
New or changed endpoint URLs must use HTTPS.

```php
use Assinafy\SDK\Resources\WebhookResource;

$endpoint = $client->webhooks()->createEndpoint(
    url: requiredEnv('ASSINAFY_TEST_WEBHOOK_URL'),
    email: requiredEnv('ASSINAFY_TEST_NOTIFICATION_EMAIL'),
    events: [
        WebhookResource::EVENT_DOCUMENT_READY,
        WebhookResource::EVENT_SIGNER_SIGNED,
        WebhookResource::EVENT_SIGNER_REJECTED,
    ],
    name: 'ERP',
    signingEnabled: true,
);
$secret = $endpoint['secret']; // Store immediately; OAuth cannot read it later.

$client->webhooks()->updateEndpoint($endpoint['id'], ['is_active' => false]);  // pause
$endpoints = $client->webhooks()->listEndpoints();
$eventTypes = $client->webhooks()->eventTypes();
$dispatches = $client->webhooks()->dispatches(['delivered' => 'false']);
```

The receiver verifies the signature over the raw body, deduplicates on `webhook-id`, and re-fetches
state before side effects:

```php
$rawBody = (string) file_get_contents('php://input');
$parser = $client->webhookEvents();

if (!$parser->verifySignature($rawBody, getallheaders(), requiredEnv('ASSINAFY_WEBHOOK_SECRET'))) {
    http_response_code(401);
    exit;
}

$event = $parser->extractEvent($rawBody);
if ($event === null) {
    http_response_code(400);
    exit;
}

$messageId = (string) $_SERVER['HTTP_WEBHOOK_ID'];   // store it; skip a repeated ID
$eventType = $parser->getEventType($event);
$entity = $parser->getEventData($event);

if ($eventType === WebhookResource::EVENT_DOCUMENT_READY && isset($entity['id'])) {
    $authoritativeDocument = $client->documents()->get((string) $entity['id']);
    // Enqueue idempotent processing using the authenticated API result.
}

http_response_code(200);
```

After `rotateEndpointSecret()`, deliveries are signed only with the new secret, so update the
receiver's stored value at once. Pass `keepPrevious: true` to retain the previous signature for
24 hours; `rotateEndpointSecretWithMetadata()` also returns the overlap expiry. OAuth applications may rotate with `webhooks:write`. Each event
can receive up to six attempts about ten minutes apart; after ten failed deliveries the endpoint is
held and probes the oldest missed event on the published backoff. A successful probe or manual
retry lifts the hold and drains the backlog oldest first. Dispatch entries remain available for
seven days. The subscription methods `register()`, `get()`, `deactivate()` and `activate()` act on
the account's oldest endpoint.

## Two-factor login

```php
$public = AssinafyClient::forAuth(Configuration::DEFAULT_BASE_URL);
$session = $public->auth()->login('developer@example.test', requiredEnv('ASSINAFY_PASSWORD'));

if (isset($session['mfa_token'])) {
    $session = $public->auth()->verifyMfa($session['mfa_token'], requiredEnv('ASSINAFY_TOTP_CODE'));
}

$token = $session['access_token'];
$users = $public->users();

$enrollment = $users->startTotpEnrollment('Work phone', $token);   // render provisioning_uri as a QR code
$codes = $users->confirmTotpEnrollment($enrollment['id'], requiredEnv('ASSINAFY_TOTP_CODE'), accessToken: $token);
// Show $codes['recovery_codes'] once; they cannot be read again.

$status = $users->mfaMethods($token);   // ['methods' => [...], 'recovery_codes_remaining' => 10]
```

## Logging and redaction

Pass any PSR-3 logger to the client constructor or install one later. The internal `MutableLogger` proxy propagates `setLogger()` to already-created resources and the default transport.

```php
use Psr\Log\NullLogger;

$logger = new NullLogger();
$client->documents(); // A resource may already exist.
$client->setLogger($logger);
```

The default transport passes diagnostic context through `LogRedactor`. Applications can use the same utility before recording their own SDK-adjacent context:

```php
use Assinafy\SDK\Http\LogRedactor;

$documentId = requiredEnv('ASSINAFY_DOCUMENT_ID');
$accessToken = requiredEnv('ASSINAFY_ACCESS_TOKEN');
$safeContext = LogRedactor::redact([
    'document_id' => $documentId,
    'authorization' => 'Bearer ' . $accessToken,
]);

$logger->debug('Assinafy application context', $safeContext);
```

This does not sanitize logging performed elsewhere by the application; never log raw webhook bodies or secret environment variables.

## Error handling

```php
use Assinafy\SDK\Exceptions\ApiException;
use Assinafy\SDK\Exceptions\NetworkException;
use Assinafy\SDK\Exceptions\ValidationException;

try {
    $client->documents()->get($documentId);
} catch (ValidationException $exception) {
    // Local structured validation failure.
    $errors = $exception->getErrors();
} catch (ApiException $exception) {
    // Non-success response from the API.
    $status = $exception->getStatusCode();
    $response = $exception->getResponseData();
} catch (NetworkException $exception) {
    // DNS, TLS, connection, or timeout failure.
    $message = $exception->getMessage();
}
```
