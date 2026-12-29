<?php

declare(strict_types=1);

namespace Assinafy\SDK\Resources;

use Assinafy\SDK\Exceptions\ValidationException;
use Assinafy\SDK\Support\Iso8601;

/**
 * Assignments resource — the endpoints under `/documents/{document_id}/assignments`
 * plus the cross-document `GET /assignments` listing.
 *
 * @see https://api.assinafy.com.br/v1/docs
 */
class AssignmentResource extends AbstractResource
{
    public const METHOD_VIRTUAL = 'virtual';
    public const METHOD_COLLECT = 'collect';
    public const ERROR_DIGITAL_CERTIFICATE_REQUIRES_VIRTUAL =
        'digital_certificate_requires_virtual_assignment';

    /** Signer enters a code received by email. Free, and the default for both sides. */
    public const VERIFICATION_EMAIL = 'Email';

    /**
     * Signer enters a code received over WhatsApp. Needs `whatsapp_phone_number` and a paid
     * subscription, and always travels with the WhatsApp notification; estimate its plan-dependent cost.
     */
    public const VERIFICATION_WHATSAPP = 'Whatsapp';

    /**
     * Signer signs with their own ICP-Brasil certificate — **A1** (a software file on the
     * device) or **A3** (a smart card or token) — through the Web PKI browser extension,
     * producing a qualified PAdES signature downloadable as
     * {@see DocumentResource::ARTIFACT_PADES}.
     *
     * A1 and A3 differ only in where the private key lives; both use this one value and the
     * same payload. Needs the account's Digital Certificate feature, a valid CPF or CNPJ in the
     * signer's `government_id`, and the signer alone in its signing step. Estimate the per-signer cost
     * under the `SignatureDigitalCertificate` breakdown code, on top of its notification.
     * Requires a `virtual` assignment and pairs with either notification method. The browser
     * completes the signature, so {@see SignerSessionResource::sign()} cannot finish it.
     */
    public const VERIFICATION_DIGITAL_CERTIFICATE = 'DigitalCertificate';
    /**
     * Government-ID photos, face matching and liveness; needs the account feature and a valid signer CPF.
     * Charged a plan-dependent price per signer, on top of its notification, under the
     * `VerificationIdDocumentFaceMatchBasic` breakdown code.
     */
    public const VERIFICATION_ID_DOCUMENT_FACE_MATCH_BASIC = 'IdDocumentFaceMatchBasic';

    public const IDENTITY_REVIEW_APPROVED = 'Approved';
    public const IDENTITY_REVIEW_REJECTED = 'Rejected';

    /** Capacity stated by the sender on the certificate page; null defaults to Sign. */
    public const SIGNER_CAPACITIES = [
        'Sign', 'Approve', 'Acknowledge', 'Party', 'Witness', 'Intervening', 'Receipt',
        'IssuerEndorserGuarantor', 'IssuerEndorserGuarantorSurety', 'Surety', 'PartySurety',
        'JointDebtor', 'PartyJointDebtor', 'ContractingParty', 'ContractedParty', 'Landlord',
        'Tenant', 'Buyer', 'Seller', 'AttorneyInFact', 'LegalRepresentative', 'Employer', 'Employee',
    ];

    public const VERIFICATION_METHODS = [
        self::VERIFICATION_EMAIL,
        self::VERIFICATION_WHATSAPP,
        self::VERIFICATION_DIGITAL_CERTIFICATE,
        self::VERIFICATION_ID_DOCUMENT_FACE_MATCH_BASIC,
    ];

    /** Emails the signing invitation. 0 credits. */
    public const NOTIFICATION_EMAIL = 'Email';

    /**
     * Sends the signing invitation over WhatsApp. Needs `whatsapp_phone_number` and a paid
     * subscription. The plan-dependent cost is charged again on every resend.
     */
    public const NOTIFICATION_WHATSAPP = 'Whatsapp';

    public const NOTIFICATION_METHODS = [
        self::NOTIFICATION_EMAIL,
        self::NOTIFICATION_WHATSAPP,
    ];

    /**
     * Create an assignment (signature request).
     * `POST /documents/{document_id}/assignments`
     *
     * This is the call that actually notifies signers. A `virtual` assignment may be created
     * while the document is in `uploaded`, `metadata_processing` or `metadata_ready` — it is
     * promoted to `pending_signature` automatically once metadata processing completes. Only
     * `collect` requires `metadata_ready`, because its fields reference specific pages — see
     * {@see DocumentResource::waitUntilReady()}.
     *
     * `virtual` collects a click-to-sign consent from each signer. `collect` additionally
     * places named input fields on the pages, so it requires `entries`.
     *
     * Request body:
     * ```php
     * [
     *     'method' => 'virtual',                        // 'virtual' | 'collect'
     *     'signers' => [
     *         [
     *             'id' => 'signer-id',                  // required
     *             'verification_method' => 'Email',     // See VERIFICATION_METHODS
     *             'notification_methods' => ['Email'],  // exactly one: Email | Whatsapp
     *             'step' => 1,                          // 1-based signing order
     *         ],
     *     ],
     *     'message' => 'Please sign this contract',
     *     'expires_at' => '2026-12-31T23:59:59Z',       // ISO 8601; date-only is also accepted
     *     'copy_receivers' => [],  // signer IDs CC'd on completion
     * ]
     * ```
     *
     * On paid plans, add these options to both the estimate and the request for prior approval
     * and optional transfer. The review step comes first and only reviewers are invited initially.
     * ```php
     * ['approvers' => [['id' => 'reviewer-id', 'verification_method' => 'Email']], 'allow_handoff' => true]
     * ```
     *
     * A collect request uses the same options and adds page fields:
     * ```php
     * [
     *   'method' => 'collect',
     *   'signers' => [
     *     ['id' => 'signer-id', 'verification_method' => 'Email', 'notification_methods' => ['Email']],
     *   ],
     *   'entries' => [
     *     [
     *       'page_id' => 'page-id',
     *       'fields'  => [
     *         [
     *           'signer_id'        => 'signer-id',
     *           'field_id'         => 'field-id',
     *           'display_settings' => [
     *             'left' => 120.0, 'top' => 400.0, 'width' => 180.0, 'height' => 32.0,
     *             'fontSize' => 12.0, 'fontFamily' => 'Helvetica',
     *             'backgroundColor' => '#ffffff',
     *           ],
     *         ],
     *       ],
     *     ],
     *   ],
     * ]
     * ```
     *
     * Example response for the virtual request (SDK return; optional fields depend on state):
     * ```php
     * [
     *     'resource' => 'assignment',
     *     'id' => 'assignment-id',
     *     'document_id' => 'document-id',
     *     'sender_email' => 'person@example.com',
     *     'method' => 'virtual',
     *     'expires_at' => '2026-12-31T23:59:59Z',
     *     'message' => 'Please sign this contract',
     *     'created_at' => '2026-09-01T12:00:00Z',
     *     'signers' => [
     *         [
     *             'id' => 'signer-id',
     *             'full_name' => 'Example Signer',
     *             'email' => 'person@example.com',
     *             'whatsapp_phone_number' => null,
     *             'government_id' => null,
     *             'has_accepted_terms' => false,
     *             'completed' => false,
     *             'notification_history' => [
     *                 [
     *                     'event' => 'signature_request',
     *                     'status' => 'sent',
     *                     'error_code' => null,
     *                     'error_message' => null,
     *                     'sent_at' => '2026-09-01T12:00:00Z',
     *                     'failed_at' => null,
     *                 ],
     *             ],
     *             'verification_method' => 'Email',
     *             'notification_methods' => ['Email'],
     *             'step' => 1,
     *             'notified' => true,
     *         ],
     *     ],
     *     'copy_receivers' => [],
     *     'items' => [
     *         [
     *             'id' => 'assignment-item-id',
     *             'page' => null,
     *             'signer' => [
     *                 'id' => 'signer-id',
     *                 'full_name' => 'Example Signer',
     *                 'email' => 'person@example.com',
     *                 'whatsapp_phone_number' => null,
     *                 'government_id' => null,
     *                 'has_accepted_terms' => false,
     *             ],
     *             'field' => [
     *                 'id' => 'field-id',
     *                 'name' => 'Virtual',
     *                 'type' => 'virtual',
     *                 'regex' => null,
     *                 'is_pre_defined' => true,
     *                 'is_active' => true,
     *                 'is_required' => false,
     *                 'is_standard' => false,
     *                 'is_read_only' => false,
     *                 'is_visible' => true,
     *             ],
     *             'display_settings' => [],
     *             'value' => null,
     *             'completed' => false,
     *         ],
     *     ],
     *     'summary' => [
     *         'signer_count' => 1,
     *         'completed_count' => 0,
     *         'signers' => [
     *             [
     *                 'id' => 'signer-id',
     *                 'full_name' => 'Example Signer',
     *                 'email' => 'person@example.com',
     *                 'whatsapp_phone_number' => null,
     *                 'government_id' => null,
     *                 'has_accepted_terms' => false,
     *                 'completed' => false,
     *             ],
     *         ],
     *     ],
     *     'signing_urls' => [
     *         [
     *             'signer_id' => 'signer-id',
     *             'url' => 'https://app.assinafy.com.br/sign/document-id?email=person%40example.com',
     *             'embedded' => false,
     *         ],
     *     ],
     * ]
     * ```
     *
     * `signing_urls` lists participants whose step has started, including approvers.
     * Approvers are excluded from the signature count. With Email notification,
     * `url` opens a page where the signer asks for the invitation again by email; it does **not**
     * contain the signer access code, which the notification delivers separately. `url` is null
     * for a signer notified only by WhatsApp and for an embedded signer (`embedded: true`), who
     * signs through an embed session instead.
     *
     * @param array<int, string|array<string, mixed>> $signers
     *     Either a list of signer IDs (strings) or a list of `{ id, verification_method?,
     *     notification_methods?, embedded?, sign_as?, step? }` objects. String IDs are normalized to `{ id }`.
     *     A contact may appear twice with distinct capacities and matching methods, step and embedding.
     *     For collect, each field of that contact needs sign_as and both capacities need a field.
     *     Embedded signing supports Email or Whatsapp verification; the API answers 400 for an
     *     embedded DigitalCertificate or IdDocumentFaceMatchBasic signer.
     * @param array<string, mixed> $options
     *     Optional keys: `entries` (required for collect; a placed field may carry `field_name`, its
     *     label on this document, and `field_required`, whether the signer must fill it), `message`, `expires_at` (ISO 8601
     *     date-time or date, Unix seconds, or `null`/`0`/`''` for none), `copy_receiver_ids`
     *     (workspace signer IDs that receive the signed copy), require_scroll_to_end (boolean or null,
     *     also accepted by schedule(), see SignerSessionResource::sign()), `require_signature_image`
     *     (boolean or null, also accepted by schedule(); each signer must store a signature image
     *     before signing, except with a digital certificate), `hide_signers` and `hide_signer_count`
     *     (boolean or null, also accepted by estimateCost() and schedule(); paid plans only, 403
     *     `PlanRestricted`: signers see neither each other nor, with the second, how many they are; not
     *     with a DigitalCertificate signer), `reminder` (`daily` or `weekly`
     *     automatic e-mail reminders, up to 5 per signer; 403 `PlanRestricted` on the free plan),
     *     `max_total_credits` (creation ceiling; 409 CreditCeilingExceeded if exceeded).
     *     Paid plans can add distinct `approvers` (contact id, Email by default or Whatsapp)
     *     before the first signing step. All must approve and none may also sign. At least one
     *     signer is required. `allow_handoff` permits a verified Email or Whatsapp signer to
     *     transfer once. It defaults to false. See SignerSessionResource::workflow().
     *     A `collect` assignment may pass `[]` as `$signers`: the owners of the placed fields sign.
     * @param string|null $idempotencyKey `Idempotency-Key` header (a UUID, say), new for each assignment you mean
     *     to create. Repeating it after a lost response returns the assignment already created and charges nothing;
     *     409 `IdempotencyKeyInUse` while the first request is still running. A key belongs to its document.
     *     An OAuth token also needs `documents:read`, or its key is ignored.
     * @return array<string, mixed> the created assignment
     * @throws ValidationException on an unknown method, an empty signer list for `virtual`, a `collect`
     *     assignment without entries, a malformed `expires_at`, non-contiguous steps, a
     *     digital-certificate signer sharing a step with another signer, a digital-certificate
     *     signer on a non-virtual assignment
     */
    public function create(
        string $documentId,
        #[\SensitiveParameter] array $signers,
        string $method = self::METHOD_VIRTUAL,
        #[\SensitiveParameter] array $options = [],
        ?string $idempotencyKey = null
    ): array {
        // A collect assignment may leave signers out: its signers are the owners of the placed fields.
        $payload = $this->creationPayload($signers, $method, $options, $method !== self::METHOD_COLLECT);

        $documentId = $this->pathSegment($documentId, 'document ID');
        $response = $this->httpClient->post(
            "documents/{$documentId}/assignments",
            $payload,
            $this->idempotencyHeaders($idempotencyKey)
        );

        return $this->data($response);
    }

    /**
     * List the assignments belonging to the configured account.
     * `GET /assignments`
     *
     * Despite living outside `/accounts/{account_id}`, this endpoint still needs an account
     * context: the `accountId` query parameter, required unless the request uses an OAuth token
     * (which names its own workspace). Without either the API answers 400. The SDK always sends
     * it from {@see \Assinafy\SDK\Configuration}. Note the camelCase spelling — `account-id`
     * and `account_id` are not recognized.
     *
     * Results are oldest first. Pass `sort` through `$filters`: `created_at` (default),
     * `expires_at` or `id`, prefixed with `-` for descending (`-created_at` is newest first);
     * unknown values are ignored. Responses: 200; 400, 401, 403, 404, 500.
     *
     * Example query for `list(1, 20, ['sort' => '-created_at'])` (no request body):
     * ```php
     * ['page' => 1, 'per-page' => 20, 'sort' => '-created_at', 'accountId' => 'account-id']
     * ```
     *
     * Example response (SDK return; optional fields depend on state):
     * ```php
     * [
     *     'status' => 200,
     *     'message' => '',
     *     'data' => [
     *         [
     *             'id' => 'assignment-id',
     *             'document_id' => 'document-id',
     *             'sender_email' => 'person@example.com',
     *             'method' => 'virtual',
     *             'expires_at' => null,
     *             'message' => null,
     *             'created_at' => '2026-09-01T12:00:00Z',
     *             'signers' => [
     *                 [
     *                     'id' => 'signer-id',
     *                     'full_name' => 'Example Signer',
     *                     'email' => 'person@example.com',
     *                     'whatsapp_phone_number' => null,
     *                     'government_id' => null,
     *                     'has_accepted_terms' => false,
     *                     'completed' => false,
     *                     'notification_history' => [
     *                         [
     *                             'event' => 'signature_request',
     *                             'status' => 'sent',
     *                             'error_code' => null,
     *                             'error_message' => null,
     *                             'sent_at' => '2026-09-01T12:00:00Z',
     *                             'failed_at' => null,
     *                         ],
     *                     ],
     *                     'verification_method' => 'Email',
     *                     'notification_methods' => ['Email'],
     *                     'step' => 1,
     *                     'notified' => true,
     *                 ],
     *             ],
     *             'copy_receivers' => [],
     *             'items' => [
     *                 [
     *                     'id' => 'assignment-item-id',
     *                     'page' => null,
     *                     'signer' => [
     *                         'id' => 'signer-id',
     *                         'full_name' => 'Example Signer',
     *                         'email' => 'person@example.com',
     *                         'whatsapp_phone_number' => null,
     *                         'government_id' => null,
     *                         'has_accepted_terms' => false,
     *                     ],
     *                     'field' => [
     *                         'id' => 'field-id',
     *                         'name' => 'Virtual',
     *                         'type' => 'virtual',
     *                         'regex' => null,
     *                         'is_pre_defined' => true,
     *                         'is_active' => true,
     *                         'is_required' => false,
     *                         'is_standard' => false,
     *                         'is_read_only' => false,
     *                         'is_visible' => true,
     *                     ],
     *                     'display_settings' => [],
     *                     'value' => null,
     *                     'completed' => false,
     *                 ],
     *             ],
     *             'summary' => [
     *                 'signer_count' => 1,
     *                 'completed_count' => 0,
     *                 'signers' => [
     *                     [
     *                         'id' => 'signer-id',
     *                         'full_name' => 'Example Signer',
     *                         'email' => 'person@example.com',
     *                         'whatsapp_phone_number' => null,
     *                         'government_id' => null,
     *                         'has_accepted_terms' => false,
     *                         'completed' => false,
     *                     ],
     *                 ],
     *             ],
     *             'signing_urls' => [
     *                 [
     *                     'signer_id' => 'signer-id',
     *                     'url' => 'https://app.assinafy.com.br/sign/document-id?email=person%40example.com',
     *                     'embedded' => false,
     *                 ],
     *             ],
     *         ],
     *     ],
     *     'pagination' => [
     *         'current_page' => 1,
     *         'page_count' => 1,
     *         'per_page' => 20,
     *         'total_count' => 1,
     *     ],
     * ]
     * ```
     *
     * @param array<string, scalar> $filters extra query parameters merged over the defaults
     * @return array{status?: int, message?: string, data?: array<int, array<string, mixed>>,
     *     pagination?: array{current_page: int, page_count: int, per_page: int, total_count: int}}
     */
    public function list(int $page = 1, int $perPage = 20, array $filters = []): array
    {
        $params = $this->paginationQuery($page, $perPage, $filters);
        $params = array_merge($params, [
            'accountId' => $this->requireAccountId(),
        ]);

        return $this->withPagination($this->httpClient->get('assignments', $params));
    }

    /**
     * Estimate the credit cost of creating an assignment, without creating it.
     * `POST /documents/{document_id}/assignments/estimate-cost`
     *
     * Signer IDs are NOT required here — cost depends only on the verification and
     * notification methods, so you can price a request before the signers exist:
     *
     * ```php
     * $client->assignments()->estimateCost($documentId, [
     *     ['verification_method' => 'Email', 'notification_methods' => ['Email']],
     * ]);
     * ```
     *
     * Request body for that call:
     * ```php
     * [
     *     'method' => 'virtual',
     *     'signers' => [['verification_method' => 'Email', 'notification_methods' => ['Email']]],
     * ]
     * ```
     * For `collect`, `entries` (see {@see self::create()}) are needed only when a contact signs in two
     * capacities. Steps need not be contiguous here.
     *
     * The document must not have started signing yet; otherwise the API answers
     * `400 "A atribuição não pode ser criada para um documento com status '…'"`.
     *
     * Example response (SDK return; optional fields depend on state):
     * ```php
     * [
     *     'documents' => 1,
     *     'credits' => 0,
     *     'needs_extra_document' => false,
     *     'extra_document_cost' => 0,
     *     'total_credits' => 0,
     *     'breakdown' => [],
     *     'document_balance' => 67,
     *     'credit_balance' => 0,
     *     'has_sufficient_resources' => true,
     *     'blocking_reason' => null,
     *     'message' => null,
     * ]
     * ```
     *
     * @param array<int, string|array<string, mixed>> $signers signer IDs or objects; entries
     *     may omit `id` and carry only `verification_method` / `notification_methods`
     * @param array<string, mixed> $options
     *     Pass the same `approvers` and `allow_handoff` as create() on paid plans, including signer
     *     IDs for requests with approvers. Their invitations affect the price. Collect requires `entries`.
     * @return array<string, mixed>
     * @throws ValidationException when a DigitalCertificate signer is used with a non-virtual method
     * @throws \Assinafy\SDK\Exceptions\ApiException 400 when a DigitalCertificate signer shares its
     *     signing step (signers without `step` share one) or an embedded signer uses
     *     DigitalCertificate or IdDocumentFaceMatchBasic verification
     */
    public function estimateCost(
        string $documentId,
        #[\SensitiveParameter] array $signers,
        string $method = self::METHOD_VIRTUAL,
        #[\SensitiveParameter] array $options = []
    ): array {
        $this->assertMethod($method);
        $options = $this->normalizeListOptions($options);
        // The API prices per signer in both modes and rejects a signer-less estimate with
        // `400 "Pelo menos um signatários precisa ser informado."`, so `collect` needs them too.
        $this->assertSigners($signers);
        $this->assertDigitalCertificateMethod($method, $signers);

        unset($options['method'], $options['signers']);
        $payload = array_merge(
            [
                'method' => $method,
                'signers' => $this->normalizeSigners($signers, false),
            ],
            $options
        );

        $documentId = $this->pathSegment($documentId, 'document ID');
        $response = $this->httpClient->post(
            "documents/{$documentId}/assignments/estimate-cost",
            $payload
        );

        return $this->data($response);
    }

    /**
     * Resend the signing-notification to a single signer.
     * `PUT /documents/{document_id}/assignments/{assignment_id}/signers/{signer_id}/resend`
     *
     * Sends over the signer's configured `notification_methods` channel. A resend may
     * consume credits — price it first with {@see self::estimateResendCost()}.
     *
     * Request: no body; everything is addressed through the path.
     *
     * Example response (SDK return; optional fields depend on state):
     * ```php
     * [
     *     'is_sent' => true,
     *     'document_id' => 'document-id',
     *     'signer_id' => 'signer-id',
     * ]
     * ```
     *
     * @return array<string, mixed>
     * @throws ValidationException when any identifier is empty
     * @throws \Assinafy\SDK\Exceptions\ApiException when the signer has already completed
     */
    public function resend(string $documentId, string $assignmentId, string $signerId): array
    {
        $response = $this->httpClient->put($this->assignmentSignerPath($documentId, $assignmentId, $signerId) . '/resend');

        return $this->data($response);
    }

    /**
     * Estimate the credit cost of resending a notification to one signer.
     * `POST /documents/{document_id}/assignments/{assignment_id}/signers/{signer_id}/estimate-resend-cost`
     *
     * Read-only — nothing is sent to the signer and no credits are spent. Check
     * `has_sufficient_credits` before calling {@see self::resend()}.
     *
     * Request: no body; everything is addressed through the path.
     *
     * Example response (SDK return; optional fields depend on state):
     * ```php
     * [
     *     'total' => 0,
     *     'breakdown' => [
     *         ['code' => 'NotificationEmailResend', 'name' => 'Email Notification Resend', 'cost' => 0],
     *     ],
     *     'credit_balance' => 0,
     *     'has_sufficient_credits' => true,
     * ]
     * ```
     *
     * Returns the `ResendCostEstimate` shape: `total`, `breakdown` items with `code`, `name` and
     * `cost`, `credit_balance` (null when the account's credits are not limited) and
     * `has_sufficient_credits`. Use returned prices for the workspace plan. The estimate does not
     * check whether the resend would be accepted now: resend() still answers 400 past the
     * document's deadline or for a signer reminded too recently or too often.
     *
     * @return array<string, mixed>
     * @throws ValidationException when any identifier is empty
     */
    public function estimateResendCost(string $documentId, string $assignmentId, string $signerId): array
    {
        $response = $this->httpClient->post(
            $this->assignmentSignerPath($documentId, $assignmentId, $signerId) . '/estimate-resend-cost'
        );

        return $this->data($response);
    }

    /**
     * Reset the expiration date of an assignment.
     * `PUT /documents/{document_id}/assignments/{assignment_id}/reset-expiration`
     *
     * Use this to revive an assignment whose deadline has passed, to extend one still
     * running, or — by passing `null` — to remove the expiration entirely (the `expires_at`
     * key itself is always required by the API). A new expiration must be at least one hour
     * in the future, and the route is not allowed once the document is closed. A non-null
     * `$expiresAt` is validated locally before the request is sent, so a malformed value
     * never reaches the API.
     *
     * Request body:
     * ```
     * ['expires_at' => '2026-12-31T23:59:59Z']  // ISO 8601; offset is optional and defaults to UTC
     * ['expires_at' => '2026-12-31']            // expires at 23:59 UTC on this date
     * ['expires_at' => null]                    // removes the expiration
     * ```
     *
     * Example response (SDK return; optional fields depend on state):
     * ```php
     * [
     *     'resource' => 'assignment',
     *     'id' => 'assignment-id',
     *     'document_id' => 'document-id',
     *     'sender_email' => 'person@example.com',
     *     'method' => 'virtual',
     *     'expires_at' => '2026-12-31T23:59:59Z',
     *     'message' => null,
     *     'created_at' => '2026-09-01T12:00:00Z',
     *     'signers' => [
     *         [
     *             'id' => 'signer-id',
     *             'full_name' => 'Example Signer',
     *             'email' => 'person@example.com',
     *             'whatsapp_phone_number' => null,
     *             'government_id' => null,
     *             'has_accepted_terms' => false,
     *             'completed' => false,
     *             'notification_history' => [
     *                 [
     *                     'event' => 'signature_request',
     *                     'status' => 'sent',
     *                     'error_code' => null,
     *                     'error_message' => null,
     *                     'sent_at' => '2026-09-01T12:00:00Z',
     *                     'failed_at' => null,
     *                 ],
     *             ],
     *             'verification_method' => 'Email',
     *             'notification_methods' => ['Email'],
     *             'step' => 1,
     *             'notified' => true,
     *         ],
     *     ],
     *     'copy_receivers' => [],
     *     'items' => [
     *         [
     *             'id' => 'assignment-item-id',
     *             'page' => null,
     *             'signer' => [
     *                 'id' => 'signer-id',
     *                 'full_name' => 'Example Signer',
     *                 'email' => 'person@example.com',
     *                 'whatsapp_phone_number' => null,
     *                 'government_id' => null,
     *                 'has_accepted_terms' => false,
     *             ],
     *             'field' => [
     *                 'id' => 'field-id',
     *                 'name' => 'Virtual',
     *                 'type' => 'virtual',
     *                 'regex' => null,
     *                 'is_pre_defined' => true,
     *                 'is_active' => true,
     *                 'is_required' => false,
     *                 'is_standard' => false,
     *                 'is_read_only' => false,
     *                 'is_visible' => true,
     *             ],
     *             'display_settings' => [],
     *             'value' => null,
     *             'completed' => false,
     *         ],
     *     ],
     *     'summary' => [
     *         'signer_count' => 1,
     *         'completed_count' => 0,
     *         'signers' => [
     *             [
     *                 'id' => 'signer-id',
     *                 'full_name' => 'Example Signer',
     *                 'email' => 'person@example.com',
     *                 'whatsapp_phone_number' => null,
     *                 'government_id' => null,
     *                 'has_accepted_terms' => false,
     *                 'completed' => false,
     *             ],
     *         ],
     *     ],
     *     'signing_urls' => [
     *         [
     *             'signer_id' => 'signer-id',
     *             'url' => 'https://app.assinafy.com.br/sign/document-id?email=person%40example.com',
     *             'embedded' => false,
     *         ],
     *     ],
     * ]
     * ```
     *
     * @param string|int|null $expiresAt ISO 8601 date or date-time, or Unix seconds; a missing offset is UTC,
     *     a date alone expires at 23:59 UTC, and null, 0 or '' removes the expiration
     * @return array<string, mixed>
     * @throws ValidationException when `$expiresAt` is not a valid ISO 8601 date or date-time
     */
    public function resetExpiration(string $documentId, string $assignmentId, string|int|null $expiresAt): array
    {
        if (is_string($expiresAt)) {
            $this->assertDateTime($expiresAt);
        }
        $documentId = $this->pathSegment($documentId, 'document ID');
        $assignmentId = $this->pathSegment($assignmentId, 'assignment ID');
        $response = $this->httpClient->put(
            "documents/{$documentId}/assignments/{$assignmentId}/reset-expiration",
            ['expires_at' => $expiresAt]
        );

        return $this->data($response);
    }

    /**
     * List the WhatsApp notification messages sent for an assignment, with the rendered
     * header/body/buttons exactly as the signer sees them.
     * `GET /documents/{document_id}/assignments/{assignment_id}/whatsapp-notifications`
     *
     * Useful for supporting a signer who says the message never arrived;
     * {@see self::notificationHistory()} shows how far each delivery got. Returns an empty
     * array for assignments notified only by email.
     *
     * Request: no parameters.
     *
     * Example response (SDK return; optional fields depend on state):
     * ```php
     * [
     *     [
     *         'sent_at' => '2026-07-07T12:00:00Z',
     *         'header' => 'Documento para assinatura: Contrato de Servico',
     *         'body' => 'example',
     *         'buttons' => [
     *             [
     *                 'text' => 'Abrir documento',
     *             ],
     *         ],
     *         'phone_number' => '+5511999990001',
     *         'signer_id' => 'signer-id',
     *     ],
     * ]
     * ```
     *
     * @return array<int, array<string, mixed>> empty when nothing was sent over WhatsApp
     * @throws ValidationException when any identifier is empty
     */
    public function whatsappNotifications(string $documentId, string $assignmentId): array
    {
        $documentId = $this->pathSegment($documentId, 'document ID');
        $assignmentId = $this->pathSegment($assignmentId, 'assignment ID');
        $response = $this->httpClient->get(
            "documents/{$documentId}/assignments/{$assignmentId}/whatsapp-notifications"
        );

        return $this->data($response);
    }

    /**
     * Read a signer's identity-document verification as the workspace reviewer.
     * `GET /documents/{documentId}/assignments/{assignmentId}/signers/{signerId}/identity-verification`
     *
     * Authentication: configured API key, workspace Bearer token or OAuth `documents:read`.
     * Request: the three IDs in the path; no query or body. Requires an identity verification for this assignment.
     * An InReview signer may continue signing; certification waits for the account's decision.
     * Provider-approved verifications may have no evidence here; read their activity instead.
     *
     * Example SDK response:
     * ```php
     * [
     *     'id' => 'verification-id', 'status' => 'InReview', 'provider' => 'AssinafyVerify',
     *     'verification_method' => 'IdDocumentFaceMatchBasic',
     *     'reason_codes' => [['code' => 'NAME_MISMATCH', 'description' => 'Name differs']],
     *     'evidence_available' => true,
     *     'expected' => ['name' => 'Example Signer', 'cpf' => '52998224725'],
     *     'document' => ['type' => 'CNH', 'name' => 'EXAMPLE SIGNER', 'cpf' => '52998224725'],
     *     'matches' => ['cpf' => true, 'name' => 0.52, 'birth_date' => null],
     *     'checks' => [['name' => 'name', 'result' => 'review', 'score' => 0.52, 'reasons' => ['NAME_MISMATCH']]],
     *     'images' => ['document_front', 'document_back', 'face'],
     *     'ruleset_version' => '2026-10-12.2', 'evidence_sha256' => '<sha256-digest>',
     *     'reviewed_by' => null, 'reviewed_at' => null, 'review_note' => null, 'completed_at' => null,
     * ]
     * ```
     *
     * @param string $documentId the document ID
     * @param string $assignmentId the document's assignment ID
     * @param string $signerId the assigned signer ID
     * @return array<string, mixed> the unwrapped SignerIdentityReview
     * @throws ValidationException when an ID is empty
     * @throws \Assinafy\SDK\Exceptions\ApiException 404 when the assignment, signer or verification is missing
     */
    public function identityVerification(string $documentId, string $assignmentId, string $signerId): array
    {
        $response = $this->httpClient->get($this->identityVerificationPath($documentId, $assignmentId, $signerId));

        return $this->data($response);
    }

    /**
     * Download one identity-review evidence image or PDF as raw bytes.
     * `GET /documents/{documentId}/assignments/{assignmentId}/signers/{signerId}/identity-verification/images/{name}`
     *
     * Authentication: configured API key or workspace Bearer token; third-party OAuth applications
     * get 403 whatever their scopes. No query or body.
     * Requires an InReview verification and a name from its images list. Evidence is fetched
     * from the provider, never stored by Assinafy, and unavailable after the review is decided.
     * The response is image/jpeg, image/png or application/pdf, with Cache-Control: no-store.
     * ```php
     * $bytes = $client->assignments()->identityVerificationImage('document-id', 'assignment-id', 'signer-id', 'face');
     * // The complete image byte string, without a JSON envelope.
     * ```
     *
     * @param string $documentId the document ID
     * @param string $assignmentId the assignment ID
     * @param string $signerId the assigned signer ID
     * @param string $name document_front, document_back, document_pdf or face, from the review's images
     * @return string the image or PDF bytes
     * @throws ValidationException when an ID is empty or the image name is unknown
     * @throws \Assinafy\SDK\Exceptions\ApiException 403 for a third-party OAuth application;
     *     404 when the image or open review is unavailable
     */
    public function identityVerificationImage(
        string $documentId,
        string $assignmentId,
        string $signerId,
        string $name
    ): string {
        if (!in_array($name, ['document_front', 'document_back', 'document_pdf', 'face'], true)) {
            throw new ValidationException('Unknown identity verification image name');
        }

        $path = $this->identityVerificationPath($documentId, $assignmentId, $signerId);

        return $this->httpClient->get($path . '/images/' . $this->pathSegment($name))->getBody();
    }

    /**
     * Approve or reject an InReview identity verification.
     * `POST /documents/{documentId}/assignments/{assignmentId}/signers/{signerId}/identity-verification/review`
     *
     * Authentication: configured API key or workspace Bearer token; third-party OAuth applications
     * get 403 whatever their scopes. The document must be pending_signature or pending_identity_review.
     * Approval releases certification once all signers have signed and all reviews are approved.
     * Rejection cancels the document and notifies signers and copy receivers; the note is never
     * shown to them. The decision and
     * note are sent to the provider and recorded in activity. Evidence images then become unavailable.
     *
     * Request body: ['decision' => 'Approved', 'note' => 'Checked by reviewer']; note is optional.
     * Example SDK response:
     * ```php
     * [
     *     'id' => 'verification-id', 'status' => 'Approved', 'provider' => 'AssinafyVerify',
     *     'verification_method' => 'IdDocumentFaceMatchBasic', 'reason_codes' => [],
     *     'evidence_available' => false, 'expected' => null, 'document' => null, 'matches' => null,
     *     'checks' => [], 'images' => [], 'ruleset_version' => null, 'evidence_sha256' => null,
     *     'reviewed_by' => ['id' => 'user-id', 'name' => 'Reviewer'],
     *     'reviewed_at' => '2026-10-16T12:00:00Z', 'review_note' => 'Checked by reviewer',
     *     'completed_at' => '2026-10-16T12:00:00Z',
     * ]
     * ```
     *
     * @param string $documentId the document ID
     * @param string $assignmentId the assignment ID
     * @param string $signerId the assigned signer ID
     * @param string $decision Approved or Rejected (case-sensitive)
     * @param string|null $note optional reviewer note, at most 2000 characters
     * @return array<string, mixed> the unwrapped SignerIdentityReview after the decision
     * @throws ValidationException on an empty ID, invalid decision or oversized note
     * @throws \Assinafy\SDK\Exceptions\ApiException 400 when the review/document is not open; 403 for a
     *     third-party OAuth application; 404 when missing
     */
    public function reviewIdentityVerification(
        string $documentId,
        string $assignmentId,
        string $signerId,
        string $decision,
        #[\SensitiveParameter] ?string $note = null
    ): array {
        if (!in_array($decision, [self::IDENTITY_REVIEW_APPROVED, self::IDENTITY_REVIEW_REJECTED], true)) {
            throw new ValidationException('Identity review decision must be Approved or Rejected');
        }
        if ($note !== null && mb_strlen($note) > 2000) {
            throw new ValidationException('Identity review note cannot exceed 2000 characters');
        }

        $payload = ['decision' => $decision];
        if ($note !== null) {
            $payload['note'] = $note;
        }
        $response = $this->httpClient->post(
            $this->identityVerificationPath($documentId, $assignmentId, $signerId) . '/review',
            $payload
        );

        return $this->data($response);
    }

    /**
     * Schedule an assignment without sending or charging now.
     * POST /documents/{documentId}/scheduled-sends. API key or OAuth documents:write.
     * The document must be unassigned and the signers must belong to the workspace.
     * Request: ['method' => 'virtual', 'signers' => [['id' => 'signer-id', 'sign_as' => 'Witness']],
     * 'send_at' => '2027-01-02T12:00:00Z', 'expires_at' => '2027-01-03T12:00:00Z'].
     * Response: ['resource' => 'scheduled_send', 'id' => 'send-id', 'type' => 'assignment',
     * 'document_ids' => ['document-id'], 'status' => 'pending', 'send_at' => '2027-01-02T12:00:00Z',
     * 'next_attempt_at' => null, 'assignment_id' => null, 'envelope_id' => null, 'failure_reason' => null,
     * 'created_at' => '2027-01-01T12:00:00Z', 'processed_at' => null].
     * The server requires send_at 1 hour–90 days ahead and expiration at least 2 hours later.
     * It rechecks permissions, features and balance when sending. See docs/SCHEDULED_SENDS.md.
     *
     * @param string $documentId unassigned document ID
     * @param array<int, array<string, mixed>|string> $signers same signer descriptions as create()
     * @param string|int $sendAt ISO 8601 time (no offset means UTC) or Unix seconds
     * @param string $method virtual or collect
     * @param array<string, mixed> $options create() options; expires_at also accepts Unix seconds
     * @return array<string, mixed> scheduled send; no assignment exists yet
     */
    public function schedule(
        string $documentId,
        #[\SensitiveParameter] array $signers,
        string|int $sendAt,
        string $method = self::METHOD_VIRTUAL,
        #[\SensitiveParameter] array $options = []
    ): array {
        $this->assertScheduledSendAt($sendAt);
        $expiration = $options['expires_at'] ?? null;
        if (is_int($expiration)) {
            unset($options['expires_at']);
        }
        $payload = $this->creationPayload($signers, $method, $options);
        if (is_int($expiration)) {
            $payload['expires_at'] = $expiration;
        }
        $payload['send_at'] = $sendAt;

        return $this->data($this->httpClient->post(
            'documents/' . $this->pathSegment($documentId, 'document ID') . '/scheduled-sends',
            $payload
        ));
    }

    /**
     * GET /documents/{documentId}/signer-capacities. API key or OAuth documents:read; no body/query.
     * Request: signerCapacities('document-id'). Response: [['signer_id' => 'signer-id', 'sign_as' => 'Witness']].
     * Returns [] before assignment. Order matches the assignment's signers; omitted capacity is Sign.
     * @param string $documentId workspace document ID
     * @return array<int, array{signer_id: string, sign_as: string}> signer capacities
     */
    public function signerCapacities(string $documentId): array
    {
        return $this->data($this->httpClient->get(
            'documents/' . $this->pathSegment($documentId, 'document ID') . '/signer-capacities'
        ));
    }

    /**
     * GET /documents/{documentId}/notification-history. API key or OAuth documents:read; no body/query.
     * Request: notificationHistory('document-id'). Response: [['signer_id' => 'signer-id',
     * 'notification_history' => [['event' => 'signature_request', 'status' => 'sent',
     * 'error_code' => null, 'error_message' => null, 'failed_at' => null, 'sent_at' => '2027-01-02T12:00:00Z',
     * 'delivered_at' => '2027-01-02T12:00:05Z', 'opened_at' => null]]]].
     * Entries retain all NotificationHistoryEntry fields; delivery/open times are nullable.
     * Open tracking is a hint, not proof of reading. Returns [] before assignment.
     * @param string $documentId workspace document ID
     * @return array<int, array<string, mixed>> signers and delivery history
     */
    public function notificationHistory(string $documentId): array
    {
        return $this->data($this->httpClient->get(
            'documents/' . $this->pathSegment($documentId, 'document ID') . '/notification-history'
        ));
    }

    /**
     * Preview a pending signer's replacement as the original sender on a paid plan.
     * GET /documents/{documentId}/signers/{signerId}/replacement with workspace credentials.
     * Request: previewReplacement('document-id', 'signer-id') with no query or body.
     * Response: ['documents' => [['id' => 'document-id', 'name' => 'Terms.pdf']],
     * 'channels' => ['Email'], 'credits' => 0]. Keep the order for replaceSigner().
     *
     * @param string $documentId Pending document, possibly an envelope member
     * @param string $signerId Current non-embedded Email or Whatsapp signer
     * @return array<string, mixed> Pending documents, invitation channels and current price
     * @throws \Assinafy\SDK\Exceptions\ApiException 403 if ineligible, 404 if no pending participant
     */
    public function previewReplacement(string $documentId, string $signerId): array
    {
        return $this->data($this->httpClient->get($this->replacementPath($documentId, $signerId)));
    }

    /**
     * Replace a pending signer as the original sender on a paid plan, using workspace credentials.
     * POST /documents/{documentId}/signers/{signerId}/replacement
     * Request: ['document_ids' => ['document-id'], 'reason' => 'New director',
     * 'signer_id' => 'new-signer-id', 'max_total_credits' => 0]. Response: [].
     * Existing signatures and field placements remain. Pending links for the old signer expire.
     *
     * @param string $documentId Document used for previewReplacement()
     * @param string $signerId Current signer from the preview request
     * @param string $replacementSignerId Different workspace contact reachable on the required channels
     * @param array<int, string> $documentIds All pending IDs from the preview, in order
     * @param string $reason Plain text, 1 to 255 characters
     * @param int|float|null $maxTotalCredits Optional invitation cost ceiling, including zero
     * @return array<array-key, mixed> Empty on success
     * @throws ValidationException for missing IDs, an invalid reason or an invalid credit ceiling
     * @throws \Assinafy\SDK\Exceptions\ApiException 409 if the scope, recipient or price changed
     */
    public function replaceSigner(
        string $documentId,
        string $signerId,
        string $replacementSignerId,
        array $documentIds,
        #[\SensitiveParameter] string $reason,
        int|float|null $maxTotalCredits = null
    ): array {
        $path = $this->replacementPath($documentId, $signerId);
        if (trim($replacementSignerId) === '') {
            throw new ValidationException('Replacement signer ID cannot be empty');
        }
        $payload = $this->transferPayload($documentIds, $reason);
        $payload['signer_id'] = $replacementSignerId;
        if ($maxTotalCredits !== null) {
            if (!is_finite($maxTotalCredits) || $maxTotalCredits < 0) {
                throw new ValidationException('Maximum total credits must be finite and non-negative');
            }
            $payload['max_total_credits'] = $maxTotalCredits;
        }

        return $this->data($this->httpClient->post($path, $payload));
    }

    private function replacementPath(string $documentId, string $signerId): string
    {
        $this->requireWorkspaceCredentials();

        return 'documents/' . $this->pathSegment($documentId, 'document ID')
            . '/signers/' . $this->pathSegment($signerId, 'signer ID') . '/replacement';
    }

    private function identityVerificationPath(string $documentId, string $assignmentId, string $signerId): string
    {
        return $this->assignmentSignerPath($documentId, $assignmentId, $signerId) . '/identity-verification';
    }

    /**
     * @param array<int, array<string, mixed>|string> $signers
     * @param array<string, mixed> $options
     * @param bool $requireSigners false lets an empty list leave the `signers` key out
     * @return array<string, mixed>
     */
    private function creationPayload(
        array $signers,
        string $method,
        array $options,
        bool $requireSigners = true
    ): array {
        $this->assertMethod($method);
        if ($requireSigners || $signers !== []) {
            $this->assertSigners($signers);
        }
        $this->assertDigitalCertificateMethod($method, $signers);
        $options = $this->normalizeListOptions($options);

        if ($method === self::METHOD_COLLECT && ($options['entries'] ?? []) === []) {
            throw new ValidationException('Collect assignments require field entries');
        }
        // An integer is Unix time (0 for none), forwarded as documented.
        $expiration = $options['expires_at'] ?? null;
        if ($expiration !== null && !is_int($expiration)) {
            if (!is_string($expiration)) {
                throw new ValidationException('Expiration must be an ISO 8601 date-time');
            }
            $this->assertDateTime($expiration);
        }

        unset($options['method'], $options['signers']);
        $payload = ['method' => $method];
        if ($signers !== []) {
            $payload['signers'] = $this->normalizeSigners($signers);
        }

        return array_merge($payload, $options);
    }

    private function assertMethod(string $method): void
    {
        if (!in_array($method, [self::METHOD_VIRTUAL, self::METHOD_COLLECT], true)) {
            throw new ValidationException(
                "Invalid assignment method '{$method}'",
                ['allowed' => [self::METHOD_VIRTUAL, self::METHOD_COLLECT]]
            );
        }
    }

    /**
     * @param array<int, mixed> $signers
     */
    private function assertSigners(array $signers): void
    {
        if (empty($signers)) {
            throw new ValidationException('At least one signer is required', ['signers' => $signers]);
        }
    }

    /**
     * Accept either string signer IDs or full signer objects and produce the
     * `signers: [{ id, verification_method?, notification_methods?, embedded?, sign_as?, step? }]` shape
     * documented by the API.
     *
     * @param array<int, mixed> $signers
     * @param bool $requireId whether every entry must resolve to a signer ID. True when
     *     creating an assignment (the API needs to know who signs). False for cost
     *     estimation, which is priced purely off the verification/notification methods —
     *     see {@see self::estimateCost()}.
     * @return array<int, array<string, mixed>>
     */
    private function normalizeSigners(
        #[\SensitiveParameter] array $signers,
        bool $requireId = true
    ): array {
        $normalized = [];

        foreach ($signers as $signer) {
            if (is_string($signer)) {
                if (trim($signer) === '') {
                    throw new ValidationException('Signer ID cannot be empty');
                }
                $normalized[] = ['id' => $signer];
                continue;
            }

            if (is_array($signer)) {
                $id = $signer['id'] ?? $signer['signer_id'] ?? null;

                if ($id === null && $requireId) {
                    throw new ValidationException('Signer entry missing id', ['signer' => $signer]);
                }

                if ($id !== null && (!is_string($id) || trim($id) === '')) {
                    throw new ValidationException('Signer ID must be a non-empty string', [
                        'signer' => $signer,
                    ]);
                }

                $entry = $id === null ? [] : ['id' => $id];

                if (isset($signer['verification_method'])) {
                    if (!in_array($signer['verification_method'], self::VERIFICATION_METHODS, true)) {
                        throw new ValidationException('Unknown signer verification method', [
                            'verification_method' => $signer['verification_method'],
                        ]);
                    }
                    $entry['verification_method'] = $signer['verification_method'];
                }

                if (isset($signer['notification_methods'])) {
                    $methods = $signer['notification_methods'];
                    if (!is_array($methods)) {
                        throw new ValidationException('Signer notification methods must be an array');
                    }
                    if (count($methods) > 1) {
                        throw new ValidationException('Only one signer notification method is allowed');
                    }
                    foreach ($methods as $notificationMethod) {
                        if (!in_array($notificationMethod, self::NOTIFICATION_METHODS, true)) {
                            throw new ValidationException('Unknown signer notification method', [
                                'notification_method' => $notificationMethod,
                            ]);
                        }
                    }
                    $verification = $entry['verification_method'] ?? null;
                    $notification = reset($methods);
                    if (
                        is_string($verification)
                        && is_string($notification)
                        && $verification !== self::VERIFICATION_DIGITAL_CERTIFICATE
                        && $verification !== self::VERIFICATION_ID_DOCUMENT_FACE_MATCH_BASIC
                        && $verification !== $notification
                    ) {
                        throw new ValidationException(
                            'Signer verification and notification methods must match'
                        );
                    }
                    $entry['notification_methods'] = array_values($methods);
                }

                if (isset($signer['step'])) {
                    if (!is_int($signer['step']) || $signer['step'] < 1) {
                        throw new ValidationException('Signer step must be a positive integer');
                    }
                    $entry['step'] = $signer['step'];
                }

                if (array_key_exists('sign_as', $signer)) {
                    if ($signer['sign_as'] !== null && !in_array($signer['sign_as'], self::SIGNER_CAPACITIES, true)) {
                        throw new ValidationException('Unknown signer capacity');
                    }
                    $entry['sign_as'] = $signer['sign_as'];
                }

                if (array_key_exists('embedded', $signer)) {
                    if (!in_array($signer['embedded'], [null, true, false, 1, 0], true)) {
                        throw new ValidationException('Embedded must be a boolean, 1, 0 or null');
                    }
                    $entry['embedded'] = $signer['embedded'];
                }

                // Preserve the optional role reference accepted by existing integrations.
                if (isset($signer['role_id'])) {
                    $entry['role_id'] = $signer['role_id'];
                }

                $normalized[] = $entry;
                continue;
            }

            throw new ValidationException('Invalid signer entry', ['signer' => $signer]);
        }

        if ($requireId) {
            $this->assertSequentialSteps($normalized);
            $this->assertDigitalCertificateSteps($normalized);
        }

        return $normalized;
    }

    /**
     * Keep schema-defined list properties encoded as JSON arrays even when callers
     * supply non-contiguous PHP array keys.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function normalizeListOptions(#[\SensitiveParameter] array $options): array
    {
        if (is_array($options['approvers'] ?? null)) {
            $options['approvers'] = array_values($options['approvers']);
        }
        foreach (['copy_receiver_ids', 'copy_receivers'] as $key) {
            if (array_key_exists($key, $options)) {
                $options[$key] = $this->stringList(
                    $options[$key],
                    'Copy receiver IDs must be non-empty strings',
                    null,
                    'Copy receivers must be an array of signer IDs'
                );
            }
        }

        if (array_key_exists('entries', $options)) {
            if (!is_array($options['entries'])) {
                throw new ValidationException('Assignment entries must be an array');
            }

            $entries = [];
            foreach ($options['entries'] as $entry) {
                if (!is_array($entry)) {
                    throw new ValidationException('Each assignment entry must be an object');
                }
                if (array_key_exists('fields', $entry)) {
                    if (!is_array($entry['fields'])) {
                        throw new ValidationException('Assignment entry fields must be an array');
                    }
                    $entry['fields'] = array_values($entry['fields']);
                }
                $entries[] = $entry;
            }
            $options['entries'] = $entries;
        }

        return $options;
    }

    /**
     * @param array<int, array<string, mixed>> $signers
     */
    private function assertSequentialSteps(array $signers): void
    {
        $steps = array_column($signers, 'step');
        if ($steps === []) {
            return;
        }

        if (count($steps) !== count($signers)) {
            throw new ValidationException('Either every signer must define a step or none may');
        }

        $unique = array_values(array_unique($steps));
        sort($unique);
        foreach ($unique as $index => $step) {
            if ($step !== $index + 1) {
                throw new ValidationException('Signer steps must be contiguous and start at 1');
            }
        }
    }

    /**
     * @param array<int, array<string, mixed>> $signers
     */
    private function assertDigitalCertificateSteps(array $signers): void
    {
        $steps = [];
        foreach ($signers as $signer) {
            $steps[$signer['step'] ?? 1][] = $signer;
        }

        foreach ($steps as $group) {
            if (
                count($group) < 2
                || !in_array(self::VERIFICATION_DIGITAL_CERTIFICATE, array_column($group, 'verification_method'), true)
            ) {
                continue;
            }
            // Two capacities of the same certificate holder share one signature.
            [$first, $second] = $group;
            if (
                count($group) !== 2
                || $first['id'] !== $second['id']
                || !isset($first['sign_as'], $second['sign_as'])
                || $first['sign_as'] === $second['sign_as']
                || ($first['verification_method'] ?? null) !== ($second['verification_method'] ?? null)
                || ($first['notification_methods'] ?? [self::NOTIFICATION_EMAIL])
                    !== ($second['notification_methods'] ?? [self::NOTIFICATION_EMAIL])
                || (bool) ($first['embedded'] ?? false) !== (bool) ($second['embedded'] ?? false)
            ) {
                throw new ValidationException(
                    'A digital-certificate signer must be alone in its signing step'
                );
            }
        }
    }

    /**
     * @param array<int, mixed> $signers
     */
    private function assertDigitalCertificateMethod(string $method, array $signers): void
    {
        if ($method === self::METHOD_VIRTUAL) {
            return;
        }

        foreach ($signers as $signer) {
            if (
                is_array($signer)
                && ($signer['verification_method'] ?? null) === self::VERIFICATION_DIGITAL_CERTIFICATE
            ) {
                throw new ValidationException(
                    'DigitalCertificate signers require a virtual assignment',
                    ['code' => self::ERROR_DIGITAL_CERTIFICATE_REQUIRES_VIRTUAL]
                );
            }
        }
    }

    private function assertDateTime(string $value): void
    {
        // Unix seconds as text, and '' or '0' for no expiration, are forwarded as documented.
        if (preg_match('/^\d*$/D', $value) === 1) {
            return;
        }

        $reason = Iso8601::reasonInvalid($value);
        if ($reason !== null) {
            throw new ValidationException('Expiration ' . $reason, ['expires_at' => $value]);
        }
    }
}
