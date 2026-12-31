<?php

declare(strict_types=1);

namespace Assinafy\SDK\Resources;

use Assinafy\SDK\Exceptions\ValidationException;

/**
 * Documents resource — covers every documented endpoint under `/documents`
 * and `/accounts/{account_id}/documents`.
 *
 * @see https://api.assinafy.com.br/v1/docs
 */
class DocumentResource extends AbstractResource
{
    public const ARTIFACT_ORIGINAL = 'original';
    public const ARTIFACT_CERTIFICATED = 'certificated';
    public const ARTIFACT_CERTIFICATE_PAGE = 'certificate-page';
    public const ARTIFACT_PADES = 'pades';
    public const ARTIFACT_BUNDLE = 'bundle';

    public const SEND_TOKEN_CHANNEL_EMAIL = 'email';

    /** Channels accepted by `PUT /public/documents/{id}/send-token`. */
    private const SEND_TOKEN_CHANNELS = [self::SEND_TOKEN_CHANNEL_EMAIL];

    public const STATUS_UPLOADING = 'uploading';
    public const STATUS_UPLOADED = 'uploaded';
    public const STATUS_METADATA_PROCESSING = 'metadata_processing';
    public const STATUS_METADATA_READY = 'metadata_ready';
    public const STATUS_PENDING_SIGNATURE = 'pending_signature';
    public const STATUS_PENDING_IDENTITY_REVIEW = 'pending_identity_review';
    /**
     * @deprecated `ready` is not a document status; `document_ready` is sent once the
     *     document is `certificated`. Kept so existing references keep compiling.
     */
    public const STATUS_READY = 'ready';
    public const STATUS_EXPIRED = 'expired';
    public const STATUS_CERTIFICATING = 'certificating';
    public const STATUS_CERTIFICATED = 'certificated';
    public const STATUS_REJECTED_BY_SIGNER = 'rejected_by_signer';
    public const STATUS_REJECTED_BY_USER = 'rejected_by_user';
    public const STATUS_FAILED = 'failed';

    /** Statuses that indicate the upload pipeline is finished and the document is usable. */
    public const READY_STATUSES = [
        self::STATUS_METADATA_READY,
        self::STATUS_PENDING_SIGNATURE,
        self::STATUS_PENDING_IDENTITY_REVIEW,
        self::STATUS_READY,
        self::STATUS_CERTIFICATING,
        self::STATUS_CERTIFICATED,
    ];

    /** Terminal statuses that indicate the document will never become ready. */
    public const FAILURE_STATUSES = [
        self::STATUS_FAILED,
        self::STATUS_EXPIRED,
        self::STATUS_REJECTED_BY_SIGNER,
        self::STATUS_REJECTED_BY_USER,
    ];

    /** Statuses that mean every signer has completed the assignment. */
    private const FULLY_SIGNED_STATUSES = [
        self::STATUS_PENDING_IDENTITY_REVIEW,
        self::STATUS_READY,
        self::STATUS_CERTIFICATING,
        self::STATUS_CERTIFICATED,
    ];

    /** Max upload size accepted by the API (25 MB). */
    private const MAX_UPLOAD_BYTES = 25 * 1024 * 1024;

    /** File types the API accepts; Word and OpenDocument text files are converted to PDF. */
    private const UPLOAD_EXTENSIONS = ['pdf', 'doc', 'docx', 'odt'];

    /** Max document name length accepted by `PATCH /documents/{id}`. */
    private const MAX_NAME_LENGTH = 255;

    /**
     * Upload a PDF, DOC, DOCX or ODT file and create a new document.
     * `POST /accounts/{account_id}/documents`
     *
     * The first step of every signature workflow. The file is checked locally (exists,
     * readable, PDF/DOC/DOCX/ODT, ≤ 25 MB) before any bytes go over the wire. Word and
     * OpenDocument text files are converted to PDF by the API.
     *
     * The upload returns immediately with `status: uploaded`; the API then renders pages
     * asynchronously. Wait for {@see self::waitUntilReady()} before creating an assignment.
     *
     * Request: `multipart/form-data` with the file under the field name `file`, plus
     * `team_id` when `$teamId` is given. Without a team the whole workspace sees the document.
     *
     * Example response (SDK return; optional fields depend on state):
     * ```php
     * [
     *     'resource' => 'document',
     *     'id' => 'document-id',
     *     'account_id' => 'account-id',
     *     'template_id' => null,
     *     'team_id' => null,
     *     'name' => 'agreement.pdf',
     *     'status' => 'uploaded',
     *     'artifacts' => [
     *         'original' => 'https://api.assinafy.com.br/v1/documents/document-id/download/original',
     *     ],
     *     'is_closed' => false,
     *     'signing_url' => 'https://app.assinafy.com.br/sign/signing-token',
     *     'verification_code' => null,
     *     'verification_url' => null,
     *     'decline_reason' => null,
     *     'declined_by' => null,
     *     'tags' => [],
     *     'created_at' => '2026-09-01T12:00:00Z',
     *     'updated_at' => '2026-09-01T12:00:00Z',
     *     'pages' => [],
     * ]
     * ```
     *
     * @param string|null $teamId team to file the document under: one the caller belongs to,
     *     or any workspace team for owners; needs the Teams plan feature (403 `PlanRestricted`)
     * @param string|null $idempotencyKey `Idempotency-Key` header (a UUID, say), new for each document you mean to
     *     create. Repeating it after a lost response returns the document already created, whatever the body;
     *     404 if it was deleted since, 409 `IdempotencyKeyInUse` while the first request is still running.
     *     An OAuth token also needs `documents:read`, or its key is ignored.
     * @return array<string, mixed> the created document
     * @throws ValidationException when the file is missing, unreadable, empty, of another type,
     *     or over 25 MB, or when `$teamId` is an empty string
     */
    public function upload(
        #[\SensitiveParameter] string $filePath,
        ?string $teamId = null,
        ?string $idempotencyKey = null
    ): array {
        self::assertUploadable($filePath);
        $fields = $teamId === null ? [] : $this->teamBody($teamId);

        $this->logger->info('Uploading document', [
            'size' => filesize($filePath),
        ]);

        $response = $this->httpClient->uploadFile(
            $this->accountPath('documents'),
            $filePath,
            $fields,
            $this->idempotencyHeaders($idempotencyKey)
        );

        return $this->data($response);
    }

    /**
     * Retrieve a document, including its pages and current assignment.
     * `GET /documents/{document_id}`
     *
     * Richer than the {@see self::list()} entries: only this route returns `pages` (with the
     * page IDs {@see self::downloadPage()} and `collect` assignments need) and the fully
     * expanded `assignment`. `has_contract` appears only on this route (left out when contract
     * tracking is unavailable, so a missing key means unknown).
     *
     * Request: no parameters.
     *
     * Example response (SDK return; optional fields depend on state):
     * ```php
     * [
     *     'resource' => 'document',
     *     'id' => 'document-id',
     *     'account_id' => 'account-id',
     *     'template_id' => null,
     *     'name' => 'agreement.pdf',
     *     'status' => 'metadata_ready',
     *     'artifacts' => [
     *         'original' => 'https://api.assinafy.com.br/v1/documents/document-id/download/original',
     *         'thumbnail' => 'https://api.assinafy.com.br/v1/documents/document-id/thumbnail',
     *     ],
     *     'is_closed' => false,
     *     'has_contract' => false,
     *     'signing_url' => 'https://app.assinafy.com.br/sign/signing-token',
     *     'verification_code' => null,
     *     'verification_url' => null,
     *     'decline_reason' => null,
     *     'declined_by' => null,
     *     'tags' => [],
     *     'created_at' => '2026-09-01T12:00:00Z',
     *     'updated_at' => '2026-09-01T12:00:00Z',
     *     'assignment' => null,
     *     'pages' => [
     *         [
     *             'id' => 'page-id',
     *             'number' => 1,
     *             'height' => 1651,
     *             'width' => 1275,
     *             'download_url' => 'https://api.assinafy.com.br/v1/documents/document-id/pages/page-id/download',
     *         ],
     *     ],
     * ]
     * ```
     *
     * @param string|null $expand optional comma-separated envelope_id,envelope; workspace reads only
     *     Query ['expand' => 'envelope_id,envelope'] adds 'envelope_id' => 'envelope-id' and
     *     'envelope' => ['id' => 'envelope-id', 'name' => 'Agreement']; null outside an envelope.
     * @return array<string, mixed>
     * @throws ValidationException when `$documentId` is empty
     * @throws \Assinafy\SDK\Exceptions\ApiException 404 when the document does not exist
     */
    public function get(string $documentId, ?string $expand = null): array
    {
        $documentId = $this->pathSegment($documentId, 'document ID');
        $response = $this->httpClient->get("documents/{$documentId}", $this->expandQuery($expand));

        return $this->data($response);
    }

    /**
     * List documents in the workspace.
     * `GET /accounts/{account_id}/documents`
     *
     * Example query (no request body):
     * ```php
     * ['page' => 1, 'per-page' => 20]
     * ```
     *
     * Example response (SDK return; optional fields depend on state):
     * ```php
     * [
     *     'status' => 200,
     *     'message' => '',
     *     'data' => [
     *         [
     *             'id' => 'document-id',
     *             'account_id' => 'account-id',
     *             'template_id' => null,
     *             'name' => 'agreement.pdf',
     *             'status' => 'metadata_ready',
     *             'artifacts' => [
     *                 'original' => 'https://api.assinafy.com.br/v1/documents/document-id/download/original',
     *                 'thumbnail' => 'https://api.assinafy.com.br/v1/documents/document-id/thumbnail',
     *             ],
     *             'is_closed' => false,
     *             'signing_url' => 'https://app.assinafy.com.br/sign/signing-token',
     *             'verification_code' => null,
     *             'verification_url' => null,
     *             'decline_reason' => null,
     *             'declined_by' => null,
     *             'tags' => [],
     *             'created_at' => '2026-09-01T12:00:00Z',
     *             'updated_at' => '2026-09-01T12:00:00Z',
     *             'assignment' => null,
     *             'pages' => [
     *                 [
     *                     'id' => 'page-id',
     *                     'number' => 1,
     *                     'height' => 1651,
     *                     'width' => 1275,
     *                     'download_url' => 'https://api.assinafy.com.br/v1/documents/document-id/pages/page-id/download',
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
     * @param array<string, scalar> $filters optional `status`, `envelope_id`, `method`, `search`,
     *     `tags` and `sort`: `search` matches the document name and signer `full_name`/`email`;
     *     `tags` takes comma-separated tag IDs and returns documents having ALL listed tags;
     *     `sort` accepts `name` or `updated_at`, prefixed with `-` for descending (default
     *     `-updated_at`)
     * @return array{status?: int, message?: string, data?: array<int, array<string, mixed>>,
     *     pagination?: array{current_page: int, page_count: int, per_page: int, total_count: int}}
     * @throws ValidationException when `$page` < 1 or `$perPage` is outside 1–100
     * @throws \Assinafy\SDK\Exceptions\ApiException 400 when `envelope_id` is not text; 403 when a
     *     membership, role or OAuth scope refuses it; 404 when the workspace does not exist
     */
    public function list(int $page = 1, int $perPage = 20, array $filters = []): array
    {
        $params = $this->paginationQuery($page, $perPage, $filters);

        return $this->withPagination($this->httpClient->get($this->accountPath('documents'), $params));
    }

    /**
     * Search documents, returning a lighter representation than {@see self::list()}.
     * `GET /accounts/{account_id}/documents/search`
     *
     * Matches `$term` against the document name and the signers' `full_name` and `email`.
     * Entries omit `assignment` and `pages`,
     * which makes this the cheaper choice for type-ahead and pickers; fetch the full record
     * with {@see self::get()} once the user picks one.
     *
     * Request (query string): `search`, `page`, `per-page`, plus optional `status`,
     * `envelope_id` and `sort` (`name` or `updated_at`, `-` prefix for descending; default
     * `-updated_at`). With `expand=awaiting_certification`, true means everyone signed while
     * the status is still pending_signature and certification has yet to start.
     *
     * Example query (no request body):
     * ```php
     * ['search' => 'agreement', 'page' => 1, 'per-page' => 20, 'expand' => 'awaiting_certification']
     * ```
     *
     * Example response (SDK return; optional fields depend on state):
     * ```php
     * [
     *     'status' => 200,
     *     'message' => '',
     *     'data' => [
     *         [
     *             'id' => 'document-id',
     *             'account_id' => 'account-id',
     *             'template_id' => null,
     *             'name' => 'agreement.pdf',
     *             'status' => 'metadata_ready',
     *             'awaiting_certification' => false,
     *             'artifacts' => [
     *                 'original' => 'https://api.assinafy.com.br/v1/documents/document-id/download/original',
     *                 'thumbnail' => 'https://api.assinafy.com.br/v1/documents/document-id/thumbnail',
     *             ],
     *             'is_closed' => false,
     *             'signing_url' => 'https://app.assinafy.com.br/sign/signing-token',
     *             'verification_code' => null,
     *             'verification_url' => null,
     *             'decline_reason' => null,
     *             'declined_by' => null,
     *             'tags' => [],
     *             'created_at' => '2026-09-01T12:00:00Z',
     *             'updated_at' => '2026-09-01T12:00:00Z',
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
     * @param array<string, scalar> $filters optional `status`, `envelope_id`, `sort` and `expand`
     * @return array{status?: int, message?: string, data?: array<int, array<string, mixed>>,
     *     pagination?: array{current_page: int, page_count: int, per_page: int, total_count: int}}
     * @throws ValidationException when `$page` < 1 or `$perPage` is outside 1–100
     * @throws \Assinafy\SDK\Exceptions\ApiException 400 when `envelope_id` is not text; 403 when a
     *     membership, role or OAuth scope refuses it; 404 when the workspace does not exist
     */
    public function search(string $term, int $page = 1, int $perPage = 20, array $filters = []): array
    {
        $params = $this->paginationQuery($page, $perPage, $filters);
        $params['search'] = $term;

        return $this->withPagination($this->httpClient->get($this->accountPath('documents/search'), $params));
    }

    /**
     * Rename a document.
     * `PATCH /documents/{document_id}`
     *
     * Only allowed before the signature process starts — the document must be in `uploaded`
     * or `metadata_ready` status with no signers yet. Once an assignment exists (or the
     * document is certificated) the API rejects the call with
     * `400 "Document cannot be renamed after the signature process has started."`
     *
     * The API normalises the name server-side: diacritics are stripped and unsupported
     * characters become dashes, so `"renamed áç.pdf"` is stored as `"renamed ac.pdf"`.
     * Max 255 characters. The response omits `assignment` and `pages`; read them with
     * {@see self::get()}.
     *
     * Request body:
     * ```
     * ['name' => 'Service agreement.pdf']
     * ```
     *
     * Example response (SDK return; optional fields depend on state):
     * ```php
     * [
     *     'resource' => 'document',
     *     'id' => 'document-id',
     *     'account_id' => 'account-id',
     *     'template_id' => null,
     *     'name' => 'Service agreement.pdf',
     *     'status' => 'metadata_ready',
     *     'artifacts' => [
     *         'original' => 'https://api.assinafy.com.br/v1/documents/document-id/download/original',
     *         'thumbnail' => 'https://api.assinafy.com.br/v1/documents/document-id/thumbnail',
     *     ],
     *     'is_closed' => false,
     *     'signing_url' => 'https://app.assinafy.com.br/sign/signing-token',
     *     'verification_code' => null,
     *     'verification_url' => null,
     *     'decline_reason' => null,
     *     'declined_by' => null,
     *     'tags' => [],
     *     'created_at' => '2026-09-01T12:00:00Z',
     *     'updated_at' => '2026-09-01T12:00:00Z',
     * ]
     * ```
     *
     * @return array<string, mixed> the updated document
     * @throws ValidationException when `$name` is empty or exceeds 255 characters
     * @throws \Assinafy\SDK\Exceptions\ApiException 400 once signing has started
     */
    public function rename(string $documentId, #[\SensitiveParameter] string $name): array
    {
        if (trim($name) === '') {
            throw new ValidationException('Document name cannot be empty');
        }

        if (mb_strlen($name) > self::MAX_NAME_LENGTH) {
            throw new ValidationException(sprintf(
                'Document name cannot exceed %d characters, got %d',
                self::MAX_NAME_LENGTH,
                mb_strlen($name)
            ));
        }

        $this->logger->info('Renaming document', ['document_id' => $documentId]);

        $documentId = $this->pathSegment($documentId, 'document ID');
        $response = $this->httpClient->patch("documents/{$documentId}", ['name' => $name]);

        return $this->data($response);
    }

    /**
     * Delete a document.
     * `DELETE /documents/{document_id}`
     *
     * Only allowed from a status whose `deletable` flag is true — call
     * {@see self::statuses()} for the authoritative list. A document mid-certification
     * cannot be removed. Certified documents are also retained and cannot be deleted.
     *
     * A document in `pending_signature` or `pending_identity_review` is cancelled first, as
     * {@see self::cancel()} does: its signers and owner are notified and the cancellation is
     * recorded. Use {@see self::cancel()} to cancel it and keep it. A document of an
     * envelope, or one taken out of it, cannot be deleted while any of the envelope's
     * documents is open; cancel the envelope with {@see EnvelopeResource::cancel()} first.
     * Authentication: configured API key or workspace Bearer token (`documents:write` for OAuth).
     *
     * Pass `$unassignedOnly = true` to delete only a document that has no assignment: one with
     * an assignment is kept and answers 409 `DocumentAssigned`, so signers are never notified.
     * A scheduled send that has not run yet is not an assignment; it fails when it runs.
     *
     * Request: no body; query `unassigned_only=true` only when `$unassignedOnly` is set.
     *
     * Example response (SDK return; optional fields depend on state):
     * ```php
     * [
     *     'status' => 200,
     *     'message' => '',
     *     'data' => [],
     * ]
     * ```
     *
     * @param bool $unassignedOnly refuse instead of cancelling a document that has an assignment
     * @return array<array-key, mixed> the raw envelope
     * @throws ValidationException when `$documentId` is empty
     * @throws \Assinafy\SDK\Exceptions\ApiException 400 when the document is certificated, or still
     *     being uploaded or processed; 403 when a membership, role or OAuth scope refuses it;
     *     404 when the document does not exist; 409 with `getErrorCode()` `EnvelopeOpen` when its
     *     envelope is still open, or `DocumentAssigned` with `$unassignedOnly`
     */
    public function delete(string $documentId, bool $unassignedOnly = false): array
    {
        $this->logger->info('Deleting document', ['document_id' => $documentId]);

        $documentId = $this->pathSegment($documentId, 'document ID');
        $response = $this->httpClient->delete(
            "documents/{$documentId}",
            [],
            $unassignedOnly ? ['unassigned_only' => 'true'] : []
        );

        return $response->getData() ?? [];
    }

    /**
     * Cancel a document out for signature and keep it.
     * `PUT /documents/{document_id}/cancel`
     *
     * Allowed from `pending_signature` or `pending_identity_review`. The document moves to
     * `rejected_by_user`, its signers and owner are notified, and the document, its files
     * and its activity history are retained. {@see self::delete()} runs the same
     * cancellation before deleting. A document in an open envelope is cancelled through
     * {@see EnvelopeResource::cancel()} or {@see EnvelopeResource::removeDocument()}.
     * Authentication: configured API key or workspace Bearer token (`documents:write` for OAuth).
     *
     * Request: no body.
     *
     * Example response (SDK return; optional fields depend on state):
     * ```php
     * [
     *     'resource' => 'document',
     *     'id' => 'document-id',
     *     'account_id' => 'account-id',
     *     'template_id' => null,
     *     'name' => 'agreement.pdf',
     *     'status' => 'rejected_by_user',
     *     'artifacts' => [
     *         'original' => 'https://api.assinafy.com.br/v1/documents/document-id/download/original',
     *     ],
     *     'is_closed' => true,
     *     'signing_url' => 'https://app.assinafy.com.br/sign/signing-token',
     *     'verification_code' => null,
     *     'verification_url' => null,
     *     'decline_reason' => null,
     *     'declined_by' => null,
     *     'tags' => [],
     *     'created_at' => '2026-09-01T12:00:00Z',
     *     'updated_at' => '2026-09-01T12:30:00Z',
     * ]
     * ```
     *
     * @return array<string, mixed> the cancelled document
     * @throws ValidationException when `$documentId` is empty
     * @throws \Assinafy\SDK\Exceptions\ApiException 400 outside the two cancellable statuses;
     *     409 with `getErrorCode()` `EnvelopeOpen` (the document's envelope is open) or
     *     `DocumentClosed` (every signer has signed)
     */
    public function cancel(string $documentId): array
    {
        $this->logger->info('Cancelling document', ['document_id' => $documentId]);

        $documentId = $this->pathSegment($documentId, 'document ID');

        return $this->data($this->httpClient->put("documents/{$documentId}/cancel"));
    }

    /**
     * Download an artifact for a document.
     * `GET /documents/{document_id}/download/{artifact_name}`
     *
     * Artifacts, via the `ARTIFACT_*` constants:
     *
     * | Constant                     | Value              | What you get                              |
     * |------------------------------|--------------------|-------------------------------------------|
     * | `ARTIFACT_ORIGINAL`          | `original`         | The PDF exactly as uploaded               |
     * | `ARTIFACT_CERTIFICATED`      | `certificated`     | Signed PDF with the certificate page      |
     * | `ARTIFACT_CERTIFICATE_PAGE`  | `certificate-page` | The certificate page on its own     |
     * | `ARTIFACT_PADES`            | `pades`            | PAdES-conformant signed PDF               |
     * | `ARTIFACT_BUNDLE`           | `bundle`           | ZIP of every artifact above               |
     *
     * Everything except `original` exists only once the document reaches `certificated`.
     * Use `pades` to preserve ICP-Brasil A1/A3 cryptographic signatures; `certificated`
     * contains their flattened representation.
     * Authentication: configured API key or workspace Bearer token (`documents:read` for OAuth).
     *
     * Request: no parameters — the artifact is a path segment.
     *
     * Response: the raw bytes (`application/pdf`, or `application/zip` for `bundle`) —
     * **not** the JSON envelope:
     * ```php
     * file_put_contents('signed.pdf', $client->documents()->download($id));
     * ```
     *
     * @return string raw file bytes
     * @throws ValidationException on an unknown artifact name or an empty document ID
     * @throws \Assinafy\SDK\Exceptions\ApiException 404 when the artifact is not ready yet
     */
    public function download(string $documentId, string $artifact = self::ARTIFACT_CERTIFICATED): string
    {
        self::assertArtifact($artifact);
        $documentId = $this->pathSegment($documentId, 'document ID');
        $artifact = $this->pathSegment($artifact, 'artifact');

        $response = $this->httpClient->get("documents/{$documentId}/download/{$artifact}");

        return $response->getBody();
    }

    /**
     * Download the JPEG thumbnail for a document.
     * `GET /documents/{document_id}/thumbnail`
     *
     * A preview of the first page, available once the document reaches `metadata_ready`.
     *
     * Request: no body; optional query ['artifact' => 'certificated'] for the signed render.
     * Only workspace credentials can request signed renders of certificated documents (otherwise 404).
     * Rendering may return 503 with Retry-After; the SDK does not retry automatically.
     * Certificate-only pages have no page IDs; the digital-certificate seal is in the PAdES file.
     * Omit artifact for the original render; the API ignores values other than certificated.
     *
     * Response: raw `image/jpeg` bytes — not the JSON envelope.
     *
     * Authentication: configured API key or workspace Bearer token (`documents:read` for OAuth).
     * ```php
     * $jpeg = $client->documents()->downloadThumbnail('document-id', 'certificated');
     * // $jpeg is the complete signed JPEG byte string; no request body is sent.
     * ```
     *
     * @param string $documentId the prepared document ID
     * @param string|null $artifact certificated for signed renders; null for the original
     * @return string raw JPEG bytes
     * @throws ValidationException when `$documentId` is empty
     * @throws \Assinafy\SDK\Exceptions\ApiException 404 before page rendering finishes
     */
    public function downloadThumbnail(string $documentId, ?string $artifact = null): string
    {
        $documentId = $this->pathSegment($documentId, 'document ID');
        $response = $this->httpClient->get(
            "documents/{$documentId}/thumbnail",
            $artifact === null ? [] : ['artifact' => $artifact]
        );

        return $response->getBody();
    }

    /**
     * Download a rendered page as JPEG.
     * `GET /documents/{document_id}/pages/{page_id}/download`
     *
     * Page IDs come from the `pages` array on {@see self::get()}. Use these renders to
     * position fields when building a `collect` assignment — the `width`/`height` reported
     * alongside each page are the coordinate space `display_settings` is expressed in.
     *
     * Request: no body; optional query ['artifact' => 'certificated'] for the signed render.
     * Only workspace credentials can request signed renders of certificated documents (otherwise 404).
     * Rendering may return 503 with Retry-After; the SDK does not retry automatically.
     * Certificate-only pages have no page IDs; the digital-certificate seal is in the PAdES file.
     * Omit artifact for the original render; the API ignores values other than certificated.
     *
     * Response: raw `image/jpeg` bytes — not the JSON envelope.
     *
     * Authentication: configured API key or workspace Bearer token (`documents:read` for OAuth).
     * ```php
     * $jpeg = $client->documents()->downloadPage('document-id', 'page-id', 'certificated');
     * // $jpeg is the complete signed JPEG byte string; no request body is sent.
     * ```
     *
     * @param string $documentId the prepared document ID
     * @param string $pageId an ID from the document's pages array
     * @param string|null $artifact certificated for signed renders; null for the original
     * @return string raw JPEG bytes
     * @throws ValidationException when either identifier is empty
     */
    public function downloadPage(string $documentId, string $pageId, ?string $artifact = null): string
    {
        $documentId = $this->pathSegment($documentId, 'document ID');
        $pageId = $this->pathSegment($pageId, 'page ID');
        $response = $this->httpClient->get(
            "documents/{$documentId}/pages/{$pageId}/download",
            $artifact === null ? [] : ['artifact' => $artifact]
        );

        return $response->getBody();
    }

    /**
     * List activity events for a document.
     * `GET /documents/{document_id}/activities`
     *
     * The activity history: upload, preparation, each notification, each view, each signature,
     * and certification — **newest first**. This is the record behind the certificate page.
     *
     * `event` uses the same vocabulary as the webhook event types
     * ({@see \Assinafy\SDK\Resources\WebhookResource} `EVENT_*`), so one switch can handle
     * both. `origin` is null for events the platform raised itself rather than a request.
     *
     * Authentication: workspace API key or Bearer token (OAuth documents:read).
     * Request: no body; query ['page' => 1, 'per-page' => 20, 'sort' => '-id'].
     * Returns only this page as a direct array for compatibility. Use {@see self::activitiesPage()}
     * for pagination metadata; keep requesting pages until page_count or an empty data array.
     *
     * Example response (SDK return; optional fields depend on state):
     * ```php
     * [
     *     [
     *         'id' => 31451,
     *         'event' => 'document_metadata_ready',
     *         'message' => 'Documento processado.',
     *         'payload' => [],
     *         'origin' => null,
     *         'created_at' => '2026-09-01T12:00:00Z',
     *     ],
     *     [
     *         'id' => 31450,
     *         'event' => 'document_uploaded',
     *         'message' => 'Documento criado.',
     *         'payload' => [],
     *         'origin' => [
     *             'ip' => '<ip>',
     *             'user-agent' => 'Mozilla/5.0',
     *             'location' => ['city' => 'Florianópolis', 'region_code' => 'SC', 'country' => 'BR'],
     *         ],
     *         'created_at' => '2026-09-01T12:00:00Z',
     *     ],
     * ]
     * ```
     *
     * @param string $documentId existing document ID; no signing-state restriction
     * @param int $page positive page number
     * @param int $perPage positive page size
     * @param string $sort -id (newest first) or id (oldest first)
     * @return array<int, array<string, mixed>> one page of activities
     * @throws ValidationException for empty IDs, invalid pagination or sort
     */
    public function activities(string $documentId, int $page = 1, int $perPage = 20, string $sort = '-id'): array
    {
        return $this->extractData($this->activitiesPage($documentId, $page, $perPage, $sort));
    }

    /**
     * Read one page of document activities with pagination metadata.
     * GET /documents/{documentId}/activities. Authentication: workspace API key or Bearer (documents:read).
     * The document must be accessible to the workspace; no signing-state restriction.
     * Request: no body; query ['page' => 2, 'per-page' => 20, 'sort' => 'id'].
     * Response: ['status' => 200, 'message' => '', 'data' => [
     *     ['id' => 21, 'event' => 'document_uploaded', 'message' => 'Uploaded', 'payload' => [],
     *      'origin' => null, 'created_at' => '2026-11-01T12:00:00Z']],
     *     'pagination' => ['current_page' => 2, 'page_count' => 2, 'per_page' => 20, 'total_count' => 21]].
     * Pagination is omitted if the server omits its headers. A page past the end has empty data.
     * @param string $documentId existing document ID
     * @param int $page positive page number
     * @param int $perPage positive page size
     * @param string $sort -id (newest first) or id (oldest first)
     * @return array<string, mixed> response envelope with pagination when supplied by the API
     * @throws ValidationException for empty IDs, invalid pagination or sort
     */
    public function activitiesPage(string $documentId, int $page = 1, int $perPage = 20, string $sort = '-id'): array
    {
        $documentId = $this->pathSegment($documentId, 'document ID');

        return $this->withPagination($this->httpClient->get(
            "documents/{$documentId}/activities",
            $this->activityQuery($page, $perPage, $sort, 'Document activity sort must be id or -id')
        ));
    }

    /**
     * List all possible document statuses, with their `deletable` flag.
     * `GET /documents/statuses`
     *
     * The authoritative source for which statuses {@see self::delete()} accepts — prefer it
     * over hard-coding, since the platform can add statuses. The `STATUS_*` constants mirror
     * the codes below.
     *
     * Request: no parameters. Not account-scoped.
     *
     * Example response (SDK return; optional fields depend on state):
     * ```php
     * [
     *     [
     *         'code' => 'uploading',
     *         'deletable' => false,
     *     ],
     *     [
     *         'code' => 'uploaded',
     *         'deletable' => false,
     *     ],
     *     [
     *         'code' => 'metadata_processing',
     *         'deletable' => false,
     *     ],
     *     [
     *         'code' => 'metadata_ready',
     *         'deletable' => true,
     *     ],
     *     [
     *         'code' => 'expired',
     *         'deletable' => true,
     *     ],
     *     [
     *         'code' => 'certificating',
     *         'deletable' => false,
     *     ],
     *     [
     *         'code' => 'certificated',
     *         'deletable' => false,
     *     ],
     *     [
     *         'code' => 'rejected_by_signer',
     *         'deletable' => true,
     *     ],
     *     [
     *         'code' => 'pending_signature',
     *         'deletable' => true,
     *     ],
     *     [
     *         'code' => 'pending_identity_review',
     *         'deletable' => true,
     *     ],
     *     [
     *         'code' => 'rejected_by_user',
     *         'deletable' => true,
     *     ],
     *     [
     *         'code' => 'failed',
     *         'deletable' => true,
     *     ],
     * ]
     * ```
     *
     * @return array<int, array{code: string, deletable: bool}>
     */
    public function statuses(): array
    {
        $response = $this->httpClient->get('documents/statuses');

        return $this->data($response);
    }

    /**
     * Verify a certificated document by its signature hash. Public endpoint, no auth.
     * `GET /documents/{signature_hash}/verify`
     *
     * The hash is printed on the certificate page, so any recipient can confirm a PDF is
     * genuine and unaltered without holding credentials. The SDK strips workspace
     * credentials from this request even on an authenticated client.
     *
     * Request: no parameters — the path segment is the signature hash, or the document's
     * `verification_code` printed on the certificate page.
     *
     * Example response (SDK return; optional fields depend on state):
     * ```php
     * [
     *     'hash' => '<document-signature-hash>',
     *     'id' => 'document-verification-id',
     *     'agreement_code' => '<agreement-code>',
     *     'erased_at' => null,
     *     'status' => 'certificated',
     *     'page_count' => '1',
     *     'signer_count' => '1',
     *     'completed_count' => 1,
     *     'completed_at' => '2023-01-27T19:27:44Z',
     *     'certificated_at' => '2023-01-27T19:27:45Z',
     *     'verified_at' => '2023-01-27T19:27:46Z',
     *     'is_valid' => true,
     *     'message' => '',
     * ]
     * ```
     *
     * `agreement_code` is the agreement code printed on the document certificate. It may be null
     * or absent, so read it with `$result['agreement_code'] ?? null`.
     *
     * A document erased by retention still verifies. Its erased_at timestamp records when the
     * files became unavailable. The signing dates and counts remain available.
     * `signer_count` and `completed_count` are null for a document sent with `hide_signer_count`.
     *
     * An unknown or unsigned hash answers **200, not 404** — always branch on `is_valid`:
     * ```
     * [
     *   'hash' => '<document-signature-hash>', 'id' => null, 'agreement_code' => null,
     *   'status' => null, 'erased_at' => null,
     *   'page_count' => null, 'signer_count' => null, 'completed_count' => null,
     *   'completed_at' => null, 'certificated_at' => null, 'verified_at' => '2026-08-27T22:20:03Z',
     *   'is_valid' => false, 'message' => 'Documento não assinado ou não encontrado.',
     * ]
     * ```
     *
     * @return array<string, mixed>
     * @throws ValidationException when `$signatureHash` is empty
     */
    public function verify(string $signatureHash): array
    {
        $signatureHash = $this->pathSegment($signatureHash, 'signature hash');
        $response = $this->httpClient->get("documents/{$signatureHash}/verify");

        return $this->data($response);
    }

    /**
     * Public document info (no auth).
     * `GET /public/documents/{document_id}`
     *
     * The deliberately thin projection behind a public signing link — enough to render
     * "Acme Inc. sent you contract.pdf" before the recipient has proved who they are. No
     * signer list, no artifacts, no content. The SDK strips workspace credentials from this
     * request even on an authenticated client.
     *
     * Request: no parameters.
     *
     * Example response (SDK return; optional fields depend on state):
     * ```php
     * [
     *     'resource' => 'document',
     *     'id' => 'document-id',
     *     'name' => 'agreement.pdf',
     *     'page_count' => '1',
     *     'created_by' => 'Example Signer',
     * ]
     * ```
     *
     * @return array<string, mixed>
     * @throws ValidationException when `$documentId` is empty
     * @throws \Assinafy\SDK\Exceptions\ApiException 404 when the document does not exist
     */
    public function publicInfo(string $documentId): array
    {
        $documentId = $this->pathSegment($documentId, 'document ID');
        $response = $this->httpClient->get("public/documents/{$documentId}");

        return $this->data($response);
    }

    /**
     * Resend the existing signing link and access code to an assigned signer through email.
     * `PUT /public/documents/{document_id}/send-token` (no auth).
     *
     * Only the `email` channel is supported. Pass {@see SEND_TOKEN_CHANNEL_EMAIL} — arbitrary
     * strings are rejected up front so a typo never reaches the API. The recipient is validated
     * as an email address locally for the same reason.
     *
     * The published OpenAPI schema matches the contract below: `channel` (required, enum
     * `["email"]`, "Only email is supported") and `recipient` (required). Live-verified:
     * `whatsapp` draws `400 "Canal inválido"` from the API — the same error a nonsense channel
     * gets — and a lowercase `sms` passes the channel check but always fails with
     * `404 "Solicitação de entrada do signatário não encontrada."`: it needs an SMS signer
     * entry, and none can be created, because `verification_method` accepts only
     * Email/Whatsapp/DigitalCertificate and `notification_methods` only Email/Whatsapp.
     * The single-channel list is deliberate and live-verified; do not widen it.
     *
     * Request body (both keys are mandatory):
     * ```
     * ['recipient' => 'jane@example.com', 'channel' => 'email']
     * ```
     *
     * The request must be unexpired and the signer in the current step. A resend is limited
     * to once per two minutes, shared across an envelope (429 with Retry-After). A 200 means
     * delivery was accepted, not that it reached the inbox. No new access code is minted.
     * The document must be in `pending_signature`; otherwise the API answers
     * `400 "O documento não está com status de assinatura pendente."`
     *
     * Example response (SDK return; optional fields depend on state):
     * ```php
     * [
     *     'document' => [
     *         'resource' => 'document',
     *         'id' => 'document-id',
     *         'name' => 'agreement.pdf',
     *         'page_count' => '1',
     *         'created_by' => 'Example Signer',
     *     ],
     *     'channel' => 'email',
     *     'recipient' => 'jane@example.com',
     * ]
     * ```
     *
     * @param string $recipient email address of the assigned signer
     * @param string $channel   delivery channel; only {@see SEND_TOKEN_CHANNEL_EMAIL}
     * @return array<array-key, mixed>
     * @throws ValidationException on an unsupported channel or a malformed recipient
     */
    public function sendToken(
        string $documentId,
        #[\SensitiveParameter] string $recipient,
        string $channel = self::SEND_TOKEN_CHANNEL_EMAIL
    ): array {
        if (!in_array($channel, self::SEND_TOKEN_CHANNELS, true)) {
            throw new ValidationException(
                "Unsupported send-token channel '{$channel}'",
                ['allowed' => self::SEND_TOKEN_CHANNELS]
            );
        }

        $this->assertEmail($recipient, 'Send-token recipient must be a valid email address');

        $documentId = $this->pathSegment($documentId, 'document ID');

        $response = $this->httpClient->put(
            "public/documents/{$documentId}/send-token",
            ['recipient' => $recipient, 'channel' => $channel]
        );

        return $this->data($response);
    }

    /**
     * List the tags currently attached to a document.
     * `GET /accounts/{account_id}/documents/{document_id}/tags`
     *
     * Optional query: ['expand' => 'in_use,documents_count'].
     *
     * Example response (SDK return; optional fields depend on state):
     * ```php
     * [
     *     [
     *         'id' => 'resource-id',
     *         'name' => 'Example',
     *         'color' => null,
     *         'created_at' => '2026-09-01T12:00:00Z',
     *         'updated_at' => '2026-09-01T12:00:00Z',
     *     ],
     * ]
     * ```
     *
     * @param string|null $expand Comma-separated usage fields, see {@see TagResource::list()}
     * @return array<int, array<string, mixed>>
     * @throws ValidationException when `$documentId` is empty
     */
    public function listTags(string $documentId, ?string $expand = null): array
    {
        $documentId = $this->pathSegment($documentId, 'document ID');
        $response = $this->httpClient->get(
            $this->accountPath("documents/{$documentId}/tags"),
            $this->expandQuery($expand)
        );

        return $this->data($response);
    }

    /**
     * Replace the document's entire tag set with the given names.
     * `PUT /accounts/{account_id}/documents/{document_id}/tags`
     *
     * Names that don't yet exist in the workspace are created automatically
     * (case-insensitive). An empty array detaches all tags — that is the difference from
     * {@see self::appendTags()}, which never removes anything.
     *
     * The request addresses tags by **name**; the response contains the resulting tag objects.
     *
     * Request body:
     * ```
     * ['tags' => ['contracts']]   // [] clears every tag
     * ```
     *
     * Example response (SDK return; optional fields depend on state):
     * ```php
     * [
     *     [
     *         'resource' => 'tag',
     *         'id' => 'tag-id',
     *         'name' => 'contracts',
     *         'color' => null,
     *         'created_at' => '2026-09-01T12:00:00Z',
     *         'updated_at' => '2026-09-01T12:00:00Z',
     *     ],
     * ]
     * ```
     *
     * @param array<int, string> $tagNames tag names; `[]` detaches all
     * @param string|null $expand Comma-separated usage fields, see {@see TagResource::list()}
     * @return array<int, array<string, mixed>> the document's resulting tag set
     * @throws ValidationException when a name is not a non-empty string
     */
    public function replaceTags(string $documentId, array $tagNames, ?string $expand = null): array
    {
        $tagNames = $this->stringList($tagNames, 'Tag names must be non-empty strings');
        $documentId = $this->pathSegment($documentId, 'document ID');
        $response = $this->httpClient->put(
            $this->accountPath("documents/{$documentId}/tags"),
            ['tags' => $tagNames],
            [],
            $this->expandQuery($expand)
        );

        return $this->data($response);
    }

    /**
     * Attach tags to a document without removing existing ones (idempotent).
     * `POST /accounts/{account_id}/documents/{document_id}/tags`
     *
     * Unknown names are auto-created. Re-attaching a tag the document already carries is a
     * no-op rather than an error, which makes this safe to retry.
     *
     * Request body (at least one name required):
     * ```
     * ['tags' => ['urgent']]
     * ```
     *
     * Example response (SDK return; optional fields depend on state):
     * ```php
     * [
     *     [
     *         'resource' => 'tag',
     *         'id' => 'tag-id',
     *         'name' => 'urgent',
     *         'color' => null,
     *         'created_at' => '2026-09-01T12:00:00Z',
     *         'updated_at' => '2026-09-01T12:00:00Z',
     *     ],
     * ]
     * ```
     *
     * @param array<int, string> $tagNames tag names to attach
     * @param string|null $expand Comma-separated usage fields, see {@see TagResource::list()}
     * @return array<int, array<string, mixed>> the document's resulting tag set
     *
     * @throws ValidationException when no tag names are provided, or one is not a
     *     non-empty string
     */
    public function appendTags(string $documentId, array $tagNames, ?string $expand = null): array
    {
        $tagNames = $this->stringList($tagNames, 'Tag names must be non-empty strings', 'At least one tag name is required');
        $documentId = $this->pathSegment($documentId, 'document ID');

        $response = $this->httpClient->post(
            $this->accountPath("documents/{$documentId}/tags"),
            ['tags' => $tagNames],
            [],
            $this->expandQuery($expand)
        );

        return $this->data($response);
    }

    /**
     * Detach a single tag from a document (the tag itself is not deleted).
     * `DELETE /accounts/{account_id}/documents/{document_id}/tags/{tag_id}`
     *
     * Note the asymmetry with {@see self::appendTags()}: attaching takes tag **names**,
     * detaching takes a tag **ID** — read it from {@see self::listTags()}. To remove the
     * tag from the workspace entirely, use {@see TagResource::delete()} instead.
     *
     * Request: no body.
     *
     * Example response (SDK return; optional fields depend on state):
     * ```php
     * [
     *     'detached' => true,
     * ]
     * ```
     *
     * @return array<string, mixed>
     * @throws ValidationException when either identifier is empty
     */
    public function detachTag(string $documentId, string $tagId): array
    {
        $documentId = $this->pathSegment($documentId, 'document ID');
        $tagId = $this->pathSegment($tagId, 'tag ID');
        $response = $this->httpClient->delete(
            $this->accountPath("documents/{$documentId}/tags/{$tagId}")
        );

        return $this->data($response);
    }

    /**
     * Create a document from a template.
     * `POST /accounts/{account_id}/templates/{template_id}/documents`
     *
     * Instantiates a prepared template — its field placements are reused, so no `entries`
     * are needed here. Each signer binds to one of the template's `roles`; read the role IDs
     * from {@see TemplateResource::get()}. Unlike {@see self::upload()} this creates the
     * document *and* requests its assignment in one call. Roles, fields and balance are
     * checked before the response; the assignment is then created in the background, so the
     * response has `status: uploaded` and `assignment: null`. Follow the outcome with
     * {@see self::get()} or webhooks: `pending_signature` with `assignment_created` on success,
     * or `failed` with `document_processing_failed` (nothing charged) on failure.
     *
     * Signer roles and field placements are configured in the Assinafy web app; a template
     * created through the API carries only the default `Editor` role.
     *
     * Request body:
     * ```
     * [
     *   'signers' => [
     *     [
     *       'role_id'              => 'role-id',  // required
     *       'id'                   => 'signer-id',   // send id, or email (and name) instead
     *       'verification_method'  => 'Email',
     *       'notification_methods' => ['Email'],
     *       'step'                 => 1,
     *     ],
     *   ],
     *   'editor_fields' => [
     *     ['field_id' => 'field-id', 'value' => 'Acme Inc.'],
     *   ],
     *   'name'       => 'agreement.pdf',
     *   'message'    => 'Please sign this contract',
     *   'expires_at' => '2026-12-31T23:59:59Z',
     *   'tags'       => [],
     * ]
     * ```
     *
     * Example response shape (SDK return; relationship expansion depends on document state):
     * ```php
     * [
     *     'resource' => 'document',
     *     'id' => 'document-id',
     *     'account_id' => 'account-id',
     *     'template_id' => 'template-id',
     *     'name' => 'agreement.pdf',
     *     'status' => 'uploaded',
     *     'artifacts' => [
     *         'original' => 'https://api.assinafy.com.br/v1/documents/document-id/download/original',
     *     ],
     *     'is_closed' => false,
     *     'signing_url' => 'https://app.assinafy.com.br/sign/signing-token',
     *     'verification_code' => null,
     *     'verification_url' => null,
     *     'decline_reason' => null,
     *     'declined_by' => null,
     *     'tags' => [],
     *     'created_at' => '2026-09-01T12:00:00Z',
     *     'updated_at' => '2026-09-01T12:00:00Z',
     *     'assignment' => null,
     *     'pages' => [
     *         [
     *             'id' => 'page-id',
     *             'number' => 1,
     *             'height' => 1651,
     *             'width' => 1275,
     *             'download_url' => 'https://api.assinafy.com.br/v1/documents/document-id/pages/page-id/download',
     *         ],
     *     ],
     * ]
     * ```
     *
     * @param array<int, array<string, mixed>> $signers each entry: `{ role_id, id? (or email/name),
     *     verification_method?, notification_methods?, embedded?, sign_as?, step? }`
     * @param array<string, mixed>             $options optional `name`, `message`, `editor_fields`,
     *     `expires_at`, `tags`, `team_id` (inherits the template team), `require_signature_image`
     *     (boolean or null; signers must store a signature image first), `hide_signers` and
     *     `hide_signer_count` (boolean or null, paid plans; see {@see AssignmentResource::create()})
     *     and `max_total_credits`
     * @param string|null $idempotencyKey Idempotency-Key header, unique per intended template document;
     *     reuse after ambiguous failure. A deleted result returns 404; an in-flight key returns 409.
     *     Signers may use email/name instead of id; existing id takes precedence. Embedded is forwarded.
     *     Options accept max_total_credits: exceeding the ceiling returns 409 without charging;
     *     a later price increase can produce failed status and document_processing_failed.
     * @return array<string, mixed> the created document
     * @throws ValidationException when `$signers` is empty or an entry is malformed
     * @throws \Assinafy\SDK\Exceptions\ApiException 400 when the roles, signers, methods or editor
     *     fields cannot make a document or the balance is short; 403 `FreePlanSignerLimit`,
     *     `PlanRestricted` or `InsufficientScope`; 404 for an unknown template or a deleted
     *     idempotent result; 409 `CreditCeilingExceeded` or `IdempotencyKeyInUse`
     */
    public function createFromTemplate(
        string $templateId,
        #[\SensitiveParameter] array $signers,
        #[\SensitiveParameter] array $options = [],
        ?string $idempotencyKey = null
    ): array {
        if ($signers === []) {
            throw new ValidationException('At least one template signer is required');
        }

        unset($options['signers']);
        $options = $this->normalizeTemplateOptions($options);
        $payload = array_merge(
            ['signers' => $this->normalizeTemplateSigners($signers, true)],
            $options
        );
        $templateId = $this->pathSegment($templateId, 'template ID');

        $response = $this->httpClient->post(
            $this->accountPath("templates/{$templateId}/documents"),
            $payload,
            $this->idempotencyHeaders($idempotencyKey)
        );

        return $this->data($response);
    }

    /**
     * Estimate cost of creating a document from a template.
     * `POST /accounts/{account_id}/templates/{template_id}/documents/estimate-cost`
     *
     * Read-only: nothing is created and no credits are spent. Signer IDs are not needed —
     * price depends only on `role_id` plus the verification/notification channels, so you
     * can quote a workflow before the signers exist. The entries and options you will pass to
     * {@see self::createFromTemplate()} are accepted as they are.
     *
     * Request body:
     * ```
     * [
     *   'signers' => [
     *     [
     *       'role_id'              => 'role-id',  // required
     *       'verification_method'  => 'Email',
     *       'notification_methods' => ['Email'],
     *     ],
     *   ],
     * ]
     * ```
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
     *     'document_balance' => 66,
     *     'credit_balance' => 0,
     *     'has_sufficient_resources' => true,
     *     'blocking_reason' => null,
     *     'message' => null,
     * ]
     * ```
     *
     * Check `has_sufficient_resources` before creating; `blocking_reason` is a
     * machine-readable code and `message` is localised for display.
     *
     * @param array<int, array<string, mixed>> $signers each entry: `{ role_id,
     *     verification_method?, notification_methods? }`
     * @param array<string, mixed> $options the options of {@see self::createFromTemplate()}
     * @return array<string, mixed>
     * @throws ValidationException when `$signers` is empty or an entry is malformed
     */
    public function estimateCostFromTemplate(
        string $templateId,
        #[\SensitiveParameter] array $signers,
        #[\SensitiveParameter] array $options = []
    ): array {
        if ($signers === []) {
            throw new ValidationException('At least one template signer is required');
        }

        // Other values are left for the API to judge; the estimate checks neither key.
        foreach (['editor_fields', 'tags'] as $listKey) {
            if (is_array($options[$listKey] ?? null)) {
                $options[$listKey] = array_values($options[$listKey]);
            }
        }

        $templateId = $this->pathSegment($templateId, 'template ID');
        $response = $this->httpClient->post(
            $this->accountPath("templates/{$templateId}/documents/estimate-cost"),
            array_merge($options, ['signers' => $this->normalizeTemplateSigners($signers, false)])
        );

        return $this->data($response);
    }

    /**
     * Poll `GET /documents/{id}` until the document reaches a usable status.
     *
     * Client-side helper, not an API endpoint. Page rendering after {@see self::upload()}
     * is asynchronous. Collect assignments need prepared pages; virtual assignments can
     * also be created before metadata processing finishes:
     * ```php
     * $document = $client->documents()->upload('/path/contract.pdf');
     * $ready    = $client->documents()->waitUntilReady($document['id']);
     * ```
     *
     * Returns as soon as `status` is one of {@see self::READY_STATUSES}, throws on any of
     * {@see self::FAILURE_STATUSES}, and otherwise sleeps `$pollIntervalSeconds` and retries.
     * The deadline is checked between calls; an in-flight request is bounded separately by
     * the transport timeout on {@see \Assinafy\SDK\Configuration}, so the worst-case wall
     * time is `$maxWaitSeconds` plus one request timeout.
     *
     * Response: the same payload as {@see self::get()}, once it is ready.
     *
     * Request: path parameters shown above; no request body.
     *
     * Example response (SDK return; optional fields depend on state):
     * ```php
     * [
     *     'resource' => 'document',
     *     'id' => 'document-id',
     *     'account_id' => 'account-id',
     *     'template_id' => null,
     *     'name' => 'agreement.pdf',
     *     'status' => 'metadata_ready',
     *     'artifacts' => [
     *         'original' => 'https://api.assinafy.com.br/v1/documents/document-id/download/original',
     *         'thumbnail' => 'https://api.assinafy.com.br/v1/documents/document-id/thumbnail',
     *     ],
     *     'is_closed' => false,
     *     'has_contract' => false,
     *     'signing_url' => 'https://app.assinafy.com.br/sign/signing-token',
     *     'verification_code' => null,
     *     'verification_url' => null,
     *     'decline_reason' => null,
     *     'declined_by' => null,
     *     'tags' => [],
     *     'created_at' => '2026-09-01T12:00:00Z',
     *     'updated_at' => '2026-09-01T12:00:00Z',
     *     'assignment' => null,
     *     'pages' => [
     *         [
     *             'id' => 'page-id',
     *             'number' => 1,
     *             'height' => 1651,
     *             'width' => 1275,
     *             'download_url' => 'https://api.assinafy.com.br/v1/documents/document-id/pages/page-id/download',
     *         ],
     *     ],
     * ]
     * ```
     *
     * @param int $maxWaitSeconds      total budget before giving up
     * @param int $pollIntervalSeconds delay between polls; the last sleep is trimmed so the
     *     helper never overshoots the deadline
     * @return array<string, mixed> the ready document
     * @throws ValidationException when either interval is not a positive integer
     * @throws \RuntimeException on a terminal failure status or on timeout
     */
    public function waitUntilReady(string $documentId, int $maxWaitSeconds = 60, int $pollIntervalSeconds = 2): array
    {
        return $this->pollUntilReady(
            fn (): array => $this->get($documentId),
            self::READY_STATUSES,
            self::FAILURE_STATUSES,
            'document',
            $maxWaitSeconds,
            $pollIntervalSeconds
        );
    }

    /**
     * `true` once every signer has completed, including while certification is in progress.
     *
     * Client-side helper over {@see self::get()} — costs one API call. True for
     * `pending_identity_review`, `certificating` and `certificated`, so it answers "is everyone done signing?" rather
     * than "is the certified PDF downloadable?". For the latter, compare `status` against
     * {@see self::STATUS_CERTIFICATED} directly.
     *
     * Request/Response: as {@see self::get()}; only `status` is read.
     *
     * Authentication: configured API key or workspace Bearer token (`documents:read` for OAuth).
     * ```php
     * $fullySigned = $client->documents()->isFullySigned('document-id');
     * // true while identity review or certification remains, after everyone has signed.
     * ```
     *
     * @param string $documentId the document ID to read
     * @return bool whether all signers have completed
     * @throws ValidationException when `$documentId` is empty
     * @throws \Assinafy\SDK\Exceptions\ApiException 404 when the document does not exist
     */
    public function isFullySigned(string $documentId): bool
    {
        $status = $this->get($documentId)['status'] ?? '';

        return is_string($status) && in_array(strtolower($status), self::FULLY_SIGNED_STATUSES, true);
    }

    /**
     * Return a signed/total/percentage summary derived from the document's assignment.
     *
     * Client-side helper over {@see self::get()} — costs one API call, and derives the
     * counts from the assignment's `items`/`signers` rather than a dedicated endpoint.
     *
     * Request: as {@see self::get()}; only `status` and `assignment` are read.
     *
     * Response (computed locally, ready for a progress bar):
     * ```php
     * ['signed' => 1, 'total' => 3, 'pending' => 2, 'percentage' => 33.33]
     * ```
     *
     * Once the document reaches a fully-signed status the counts are forced to 100% —
     * the API prunes assignment items after certification, so counting them would
     * otherwise regress to 0%.
     *
     * Before a fully-signed status, a document without an assignment yields `total => 0`
     * and `percentage => 0.0`. Identity review can hold certification after signing reaches 100%.
     *
     * Authentication: configured API key or workspace Bearer token (`documents:read` for OAuth).
     * @param string $documentId the document ID to read
     * @return array{signed:int,total:int,pending:int,percentage:float}
     * @throws ValidationException when `$documentId` is empty
     */
    public function getSigningProgress(string $documentId): array
    {
        $document = $this->get($documentId);
        $assignment = $document['assignment'] ?? null;
        $status = $document['status'] ?? null;
        $signers = is_array($assignment['signers'] ?? null) ? $assignment['signers'] : [];
        $total = count($signers);

        if (is_string($status) && in_array(strtolower($status), self::FULLY_SIGNED_STATUSES, true)) {
            return [
                'signed' => $total,
                'total' => $total,
                'pending' => 0,
                'percentage' => 100.0,
            ];
        }

        $items = is_array($assignment['items'] ?? null) ? $assignment['items'] : [];

        $itemsBySigner = [];
        foreach ($items as $item) {
            $signerId = $item['signer']['id'] ?? null;
            if ($signerId === null) {
                continue;
            }
            $itemsBySigner[$signerId]['total'] = ($itemsBySigner[$signerId]['total'] ?? 0) + 1;
            $itemsBySigner[$signerId]['completed'] = ($itemsBySigner[$signerId]['completed'] ?? 0)
                + ((bool) ($item['completed'] ?? false) ? 1 : 0);
        }

        $signed = 0;
        foreach ($signers as $signer) {
            $id = $signer['id'] ?? null;
            $summary = $id !== null ? ($itemsBySigner[$id] ?? null) : null;
            if (
                ($signer['completed'] ?? false) === true
                || (is_array($summary) && $summary['total'] === $summary['completed'])
            ) {
                $signed++;
            }
        }

        $percentage = $total > 0 ? round(($signed / $total) * 100, 2) : 0.0;

        return [
            'signed' => $signed,
            'total' => $total,
            'pending' => max(0, $total - $signed),
            'percentage' => $percentage,
        ];
    }

    /**
     * Assert a file can be uploaded as a document or template: a readable, non-empty PDF,
     * DOC, DOCX or ODT file of at most 25 MB; a PDF must also carry a header and end marker.
     * The API converts Word and OpenDocument files to PDF and checks their contents. Shared
     * with {@see TemplateResource::create()} so both upload paths enforce identical constraints.
     *
     * Local only: no authentication, request or response body.
     * ```php
     * DocumentResource::assertUploadable('/private/documents/agreement.pdf');
     * // Returns normally for a readable PDF within the limit; otherwise throws.
     * ```
     *
     * @param string $filePath the local regular `.pdf`, `.doc`, `.docx` or `.odt` file
     * @return void
     * @throws ValidationException when the file is missing, unreadable, invalid, or too large
     */
    public static function assertUploadable(#[\SensitiveParameter] string $filePath): void
    {
        if (!is_file($filePath)) {
            throw new ValidationException('File not found', ['file_path' => $filePath]);
        }

        $extension = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
        if (!in_array($extension, self::UPLOAD_EXTENSIONS, true)) {
            throw new ValidationException('Only PDF, DOC, DOCX and ODT files are supported', [
                'file_path' => $filePath,
            ]);
        }

        if (!is_readable($filePath)) {
            throw new ValidationException('File is not readable', ['file_path' => $filePath]);
        }

        $handle = @fopen($filePath, 'rb');
        if ($handle === false) {
            throw new ValidationException('File is not readable', ['file_path' => $filePath]);
        }

        try {
            $metadata = fstat($handle);
            if ($metadata === false || $metadata['size'] <= 0) {
                throw new ValidationException(
                    $extension === 'pdf' ? 'File is not a valid PDF' : 'File is empty',
                    ['file_path' => $filePath]
                );
            }

            $size = $metadata['size'];
            if ($size > self::MAX_UPLOAD_BYTES) {
                throw new ValidationException(sprintf(
                    'File size exceeds the %d MB API limit',
                    intdiv(self::MAX_UPLOAD_BYTES, 1024 * 1024)
                ), [
                    'file_size' => $size,
                    'max_size' => self::MAX_UPLOAD_BYTES,
                ]);
            }

            if ($extension !== 'pdf') {
                return;
            }

            $header = fread($handle, min(1024, $size));
            if ($header === false || preg_match('/%PDF-\d\.\d/', $header) !== 1) {
                throw new ValidationException('File is not a valid PDF', ['file_path' => $filePath]);
            }

            if (fseek($handle, max(0, $size - 1024)) !== 0) {
                throw new ValidationException('File is not readable', ['file_path' => $filePath]);
            }

            $trailer = stream_get_contents($handle);
            if ($trailer === false || !str_contains($trailer, '%%EOF')) {
                throw new ValidationException('File is not a valid PDF', ['file_path' => $filePath]);
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * Assert that `$artifact` is one of the documented artifact names. Shared with
     * {@see EnvelopeResource::download()} so both download paths validate identically.
     *
     * Local only: no authentication, request or response body.
     * ```php
     * DocumentResource::assertArtifact(DocumentResource::ARTIFACT_PADES);
     * // Returns normally for an allowed name; otherwise throws.
     * ```
     *
     * @param string $artifact original, certificated, certificate-page, pades or bundle
     * @return void
     * @throws ValidationException on an unknown artifact name
     */
    public static function assertArtifact(string $artifact): void
    {
        $allowed = [
            self::ARTIFACT_ORIGINAL,
            self::ARTIFACT_CERTIFICATED,
            self::ARTIFACT_CERTIFICATE_PAGE,
            self::ARTIFACT_PADES,
            self::ARTIFACT_BUNDLE,
        ];

        if (!in_array($artifact, $allowed, true)) {
            throw new ValidationException("Unknown artifact '{$artifact}'", ['allowed' => $allowed]);
        }
    }

    /**
     * @param array<int, mixed> $signers
     * @return array<int, array<string, mixed>>
     */
    private function normalizeTemplateSigners(
        #[\SensitiveParameter] array $signers,
        bool $requireSignerId
    ): array {
        $normalized = [];
        foreach ($signers as $signer) {
            if (!is_array($signer)) {
                throw new ValidationException('Each template signer must be an object');
            }

            $roleId = $signer['role_id'] ?? null;
            if (!is_string($roleId) || trim($roleId) === '') {
                throw new ValidationException('Each template signer requires a role_id');
            }

            $signerId = $signer['id'] ?? null;
            if ($requireSignerId && $signerId === null) {
                $email = $signer['email'] ?? null;
                if (!is_string($email) || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                    throw new ValidationException('Each template signer requires an id or valid email');
                }
            }
            if ($signerId !== null && (!is_string($signerId) || trim($signerId) === '')) {
                throw new ValidationException('Template signer id must be a non-empty string');
            }

            if (array_key_exists('notification_methods', $signer)) {
                if (!is_array($signer['notification_methods'])) {
                    throw new ValidationException('Template signer notification methods must be an array');
                }
                $signer['notification_methods'] = array_values($signer['notification_methods']);
            }

            $normalized[] = $signer;
        }

        return $normalized;
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function normalizeTemplateOptions(#[\SensitiveParameter] array $options): array
    {
        foreach (['editor_fields', 'tags'] as $listKey) {
            if (!array_key_exists($listKey, $options)) {
                continue;
            }
            if (!is_array($options[$listKey])) {
                throw new ValidationException("Template document {$listKey} must be an array");
            }
            $options[$listKey] = array_values($options[$listKey]);
        }

        return $options;
    }

    /**
     * File a document under a team, or under none. `PUT /documents/{documentId}/team`.
     *
     * An owner moves any document, and to no team; its sender moves it into a team they
     * belong to. A document of an envelope moves with its envelope: use
     * {@see EnvelopeResource::moveToTeam()}. Filing under a team needs the Teams plan feature.
     *
     * Request body: `['team_id' => 'team-id']`, or `['team_id' => null]` for no team.
     * Response (SDK return): the document as {@see self::get()} returns it, with `team_id` set.
     *
     * @param string|null $teamId destination team ID, or null for no team (owners only)
     * @return array<string, mixed> the updated document
     * @throws ValidationException when the document ID or a given team ID is blank
     * @throws \Assinafy\SDK\Exceptions\ApiException 400 for an unknown team; 403 when the caller
     *     may not move it there or `PlanRestricted`; 404 for an unknown document
     */
    public function moveToTeam(string $documentId, ?string $teamId): array
    {
        return $this->data($this->httpClient->put(
            'documents/' . $this->pathSegment($documentId, 'document ID') . '/team',
            $this->teamBody($teamId)
        ));
    }

    /**
     * GET /documents/{documentId}/watchers. No query/body; API key or user-session Bearer only.
     * Marketplace OAuth cannot manage watchers. Request: watchers('document-id').
     * Response: [['resource' => 'signer', 'id' => 'signer-id', 'full_name' => 'Example Observer',
     * 'email' => 'observer@example.com', 'whatsapp_phone_number' => null, 'government_id' => null,
     * 'has_accepted_terms' => false]]. Deleted contacts are omitted; order follows setWatchers().
     * @param string $documentId workspace document ID
     * @return array<int, array<string, mixed>> complete Signer records, or []
     */
    public function watchers(string $documentId): array
    {
        return $this->data($this->httpClient->get(
            'documents/' . $this->pathSegment($documentId, 'document ID') . '/watchers'
        ));
    }

    /**
     * PUT /documents/{documentId}/watchers. API key or user-session Bearer; no marketplace OAuth.
     * Request: ['watcher_ids' => ['signer-id']]. Response: complete Signer list as in watchers().
     * Replaces up to 10 workspace contacts with email addresses; [] clears them. The document
     * must not have ended. They receive an email when declined, expired or fully signed, with
     * the document and sender names but no link or file. Workspace notification settings do not apply.
     * @param string $documentId unfinished workspace document ID
     * @param array<int, mixed> $watcherIds workspace signer/contact IDs; duplicates count once
     * @return array<int, array<string, mixed>> saved watchers
     */
    public function setWatchers(string $documentId, array $watcherIds): array
    {
        $watcherIds = array_values(array_unique($this->stringList($watcherIds, 'Watcher IDs must be non-empty strings')));
        if (count($watcherIds) > 10) {
            throw new ValidationException('A document takes at most 10 watchers');
        }

        return $this->data($this->httpClient->put(
            'documents/' . $this->pathSegment($documentId, 'document ID') . '/watchers',
            ['watcher_ids' => $watcherIds]
        ));
    }
}
