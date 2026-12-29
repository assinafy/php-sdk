<?php

declare(strict_types=1);

namespace Assinafy\SDK\Resources;

use Assinafy\SDK\Exceptions\ValidationException;

/**
 * Signer Documents resource — the signer-facing document list/sign/decline/download
 * endpoints under `/signers/{signer_id}/...` and `/signers/documents/...`.
 *
 * Calls are authenticated by a `signer-access-code` (the code embedded in the link a
 * signer receives), not by the workspace API key — so these work on a
 * {@see \Assinafy\SDK\Configuration::forPublic()} client too. To list or search a
 * signer's documents with the workspace credentials (API key or Bearer token) instead, use
 * {@see self::listAsWorkspace()} and {@see self::searchAsWorkspace()}; the signer must then
 * belong to that workspace.
 *
 * @see https://api.assinafy.com.br/v1/docs
 */
class SignerDocumentResource extends AbstractResource
{
    /**
     * Get the document tied to the signer's access code, with the signer's assignment items.
     * `GET /signers/{signer_id}/document?signer-access-code={code}`
     *
     * Returns the document record with `current_signer`, `is_signer_access_closed`,
     * `certified_copy` and the assignment, without the page list. The assignment carries only
     * this signer's `items` and omits the other signers, `signing_urls`, the copy receivers and
     * the signing `summary`. Useful right after the signer opens the link, to show
     * which document is about to be signed before asking them to verify their code. Does
     * not require the signer to have verified or confirmed their data yet — that is what
     * distinguishes it from {@see SignerSessionResource::currentDocument()}, which needs a
     * verified session, marks the document as viewed, and enforces the DigitalCertificate
     * confirm-data gate.
     *
     * Request: no body; query ['signer-access-code' => '<code>', 'expand' => 'envelope'].
     * Expansion is optional and adds ['id' => 'envelope-id', 'name' => 'Agreement'] to the response
     * below, or null for a link outside an envelope. It works before certificate/identity confirmation
     * and after the code closes (when the response contains reduced document metadata).
     * Authentication is solely the signer code; workspace credentials are not sent.
     *
     * Example response (SDK return; optional fields depend on state):
     * ```php
     * [
     *     'id' => 'document-id',
     *     'account_id' => 'account-id',
     *     'template_id' => null,
     *     'name' => 'agreement.pdf',
     *     'status' => 'pending_signature',
     *     'artifacts' => [
     *         'original' => 'https://api.assinafy.com.br/v1/documents/document-id/download/original',
     *         'thumbnail' => 'https://api.assinafy.com.br/v1/documents/document-id/thumbnail',
     *     ],
     *     'is_closed' => false,
     *     'signing_url' => 'https://app.assinafy.com.br/sign/document-id',
     *     'verification_code' => null,
     *     'verification_url' => null,
     *     'decline_reason' => null,
     *     'declined_by' => null,
     *     'tags' => [],
     *     'created_at' => '2026-09-01T12:00:00Z',
     *     'updated_at' => '2026-09-01T12:00:00Z',
     *     'current_signer' => [
     *         'id' => 'signer-id',
     *         'full_name' => 'Example Signer',
     *         'email' => 'person@example.com',
     *         'whatsapp_phone_number' => null,
     *         'government_id' => null,
     *         'has_accepted_terms' => false,
     *         'verification_method' => 'Email',
     *         'notification_methods' => ['Email'],
     *         'completed' => false,
     *     ],
     *     'is_signer_access_closed' => false,
     *     'certified_copy' => [
     *         'available' => false,
     *         'notification_method' => 'Email',
     *         'resends_left' => null,
     *     ],
     *     'assignment' => [
     *         'id' => 'assignment-id',
     *         'document_id' => 'document-id',
     *         'created_at' => '2026-09-01T12:00:00Z',
     *         'sender_email' => 'person@example.com',
     *         'method' => 'collect',
     *         'expires_at' => null,
     *         'message' => null,
     *         'items' => [
     *             [
     *                 'id' => 'assignment-item-id',
     *                 'page' => [
     *                     'id' => 'page-id',
     *                     'number' => 1,
     *                     'height' => 1651,
     *                     'width' => 1275,
     *                     'download_url' => 'https://api.assinafy.com.br/v1/documents/document-id/pages/page-id/download',
     *                 ],
     *                 'signer' => [
     *                     'id' => 'signer-id',
     *                     'full_name' => 'Example Signer',
     *                     'email' => 'person@example.com',
     *                     'whatsapp_phone_number' => null,
     *                     'government_id' => null,
     *                     'has_accepted_terms' => false,
     *                 ],
     *                 'field' => [
     *                     'id' => 'field-id',
     *                     'name' => 'Assinatura',
     *                     'type' => 'signature',
     *                     'regex' => null,
     *                     'is_pre_defined' => true,
     *                     'is_active' => true,
     *                     'is_required' => true,
     *                     'is_standard' => true,
     *                     'is_read_only' => false,
     *                     'is_visible' => true,
     *                 ],
     *                 'display_settings' => [
     *                     'top' => 10,
     *                     'left' => 10,
     *                     'width' => 240,
     *                     'height' => 60,
     *                     'fontSize' => 18,
     *                 ],
     *                 'value' => null,
     *                 'completed' => false,
     *             ],
     *         ],
     *     ],
     * ]
     * ```
     *
     * @param string|null $expand envelope to include envelope identity
     * @return array<string, mixed>
     * @throws ValidationException when the signer ID or access code is blank
     * @throws \Assinafy\SDK\Exceptions\ApiException 401 when the access code is wrong
     */
    public function current(
        string $signerId,
        #[\SensitiveParameter] string $accessCode,
        ?string $expand = null
    ): array {
        $signerId = $this->pathSegment($signerId, 'signer ID');
        $query = $this->accessCodeQuery($accessCode);
        if ($expand !== null) {
            $query['expand'] = $expand;
        }
        $response = $this->httpClient->get(
            "signers/{$signerId}/document",
            $query
        );

        return $this->data($response);
    }

    /**
     * Get a document available to the signer.
     * `GET /documents/{document_id}?signer-access-code={code}`
     *
     * Authentication: signer access code only; workspace credentials are not sent. The signer's
     * signing step must have started. The response is the ordinary document object, limited to
     * the assignment information visible to that signer.
     *
     * Request: no body; query `['signer-access-code' => '<access-code>']`.
     * Example SDK return:
     * ```php
     * [
     *     'id' => 'document-id',
     *     'name' => 'agreement.pdf',
     *     'status' => 'pending_signature',
     *     'pages' => [['id' => 'page-id', 'number' => 1, 'width' => 1275, 'height' => 1651]],
     *     'assignment' => ['id' => 'assignment-id', 'items' => []],
     * ]
     * ```
     *
     * @return array<string, mixed> unwrapped document
     * @throws ValidationException when the document ID or access code is blank
     * @throws \Assinafy\SDK\Exceptions\ApiException 400 before the signer's step starts; 401 for
     *     invalid credentials; 404 for an unavailable document; 410 after signer access closes
     */
    public function get(string $documentId, #[\SensitiveParameter] string $accessCode): array
    {
        $documentId = $this->pathSegment($documentId, 'document ID');

        return $this->data($this->httpClient->get(
            "documents/{$documentId}",
            $this->accessCodeQuery($accessCode)
        ));
    }

    /**
     * Download the original document with signer authentication.
     * `GET /documents/{document_id}/download/original?signer-access-code={code}`
     *
     * Authentication: signer access code only; workspace credentials are not sent. No request
     * body is sent. The response is the complete `application/pdf` body, not a JSON envelope.
     * Other workspace artifacts are not available through this signer method.
     *
     * ```php
     * $pdf = $public->signerDocuments()->downloadOriginal('document-id', $accessCode);
     * ```
     *
     * @return string raw PDF bytes
     * @throws ValidationException when the document ID or access code is blank
     * @throws \Assinafy\SDK\Exceptions\ApiException 400 before the signer's step starts; 401 for
     *     invalid credentials; 404 for an unavailable document; 410 after signer access closes
     */
    public function downloadOriginal(string $documentId, #[\SensitiveParameter] string $accessCode): string
    {
        $documentId = $this->pathSegment($documentId, 'document ID');

        return $this->httpClient->get(
            "documents/{$documentId}/download/original",
            $this->accessCodeQuery($accessCode)
        )->getBody();
    }

    /**
     * Download the original document thumbnail with signer authentication.
     * `GET /documents/{document_id}/thumbnail?signer-access-code={code}`
     *
     * Authentication: signer access code only; workspace credentials are not sent. No request
     * body or artifact selector is sent. Returns the complete image bytes. A render still being
     * prepared may return 503 with `Retry-After`; the SDK does not retry automatically.
     *
     * @return string raw image bytes
     * @throws ValidationException when the document ID or access code is blank
     * @throws \Assinafy\SDK\Exceptions\ApiException on 304, 400, 401, 404, 410 or 503
     */
    public function downloadThumbnail(string $documentId, #[\SensitiveParameter] string $accessCode): string
    {
        $documentId = $this->pathSegment($documentId, 'document ID');

        return $this->httpClient->get(
            "documents/{$documentId}/thumbnail",
            $this->accessCodeQuery($accessCode)
        )->getBody();
    }

    /**
     * Download an original document page render with signer authentication.
     * `GET /documents/{document_id}/pages/{page_id}/download?signer-access-code={code}`
     *
     * Authentication: signer access code only; workspace credentials are not sent. No request
     * body or artifact selector is sent. Returns the complete image bytes. A render still being
     * prepared may return 503 with `Retry-After`; the SDK does not retry automatically.
     *
     * @return string raw image bytes
     * @throws ValidationException when an identifier or the access code is blank
     * @throws \Assinafy\SDK\Exceptions\ApiException on 304, 400, 401, 404, 410 or 503
     */
    public function downloadPage(
        string $documentId,
        string $pageId,
        #[\SensitiveParameter] string $accessCode
    ): string {
        $documentId = $this->pathSegment($documentId, 'document ID');
        $pageId = $this->pathSegment($pageId, 'page ID');

        return $this->httpClient->get(
            "documents/{$documentId}/pages/{$pageId}/download",
            $this->accessCodeQuery($accessCode)
        )->getBody();
    }

    /**
     * List the signer's documents.
     * `GET /signers/{signer_id}/documents?signer-access-code={code}`
     *
     * Authentication: the signer access code. To list with the workspace API key or Bearer
     * token instead, call {@see self::listAsWorkspace()}.
     *
     * Everything this signer has been asked to sign across the workspace — the backing call
     * for a "my documents" inbox. Combine with {@see self::signMultiple()} to let a signer
     * clear several at once.
     *
     * Request (query string): `page`, `per-page`, optional `envelope_id`, and
     * `signer-access-code`. `envelope_id` keeps only the members of that envelope. With the
     * access code, only documents whose signing step has been reached are listed (for an
     * envelope code, only that envelope's documents), and each assignment omits
     * `signing_urls`, keeps only this signer's `items`, and shows the other parties with
     * `email`, `whatsapp_phone_number` and `government_id` null.
     *
     * Example query (no request body):
     * ```php
     * ['page' => 1, 'per-page' => 20, 'envelope_id' => 'envelope-id', 'signer-access-code' => '<access-code>']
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
     *             'signing_url' => 'https://app.assinafy.com.br/sign/document-id',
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
     * @param string                $accessCode signer access code
     * @param array<string, scalar> $filters optional `page`, `per-page` and `envelope_id`
     * @return array{status?: int, message?: string, data?: array<int, array<string, mixed>>,
     *     pagination?: array{current_page: int, page_count: int, per_page: int, total_count: int}}
     * @throws ValidationException when `page`/`per-page` are not integers or the access code
     *     is blank
     * @throws \Assinafy\SDK\Exceptions\ApiException 401 on invalid credentials
     */
    public function list(
        string $signerId,
        #[\SensitiveParameter] string $accessCode,
        array $filters = []
    ): array {
        return $this->listDocuments($signerId, $this->accessCodeQuery($accessCode), $filters);
    }

    /**
     * List a workspace signer's documents with the workspace API key or Bearer token.
     * `GET /signers/{signer_id}/documents`
     *
     * Same request and response as {@see self::list()}, authenticated with the client's
     * workspace credentials instead of a signer access code. The signer must belong to the
     * configured workspace.
     *
     * Request: no body; query `['page' => 1, 'per-page' => 20, 'envelope_id' => 'envelope-id']`;
     * `envelope_id` is optional.
     * ```php
     * $result = $client->signerDocuments()->listAsWorkspace('signer-id', ['per-page' => 20]);
     * // Complete SDK response when this signer has no documents:
     * [
     *     'status' => 200, 'message' => 'Success', 'data' => [],
     *     'pagination' => ['current_page' => 1, 'page_count' => 0, 'per_page' => 20, 'total_count' => 0],
     * ]
     * ```
     * Non-empty `data` contains the document arrays shown in {@see self::list()}, with the
     * workspace's `tags` and the complete assignment.
     * Use an API key or a user-session Bearer: marketplace OAuth tokens always get 403.
     *
     * @param string $signerId the workspace signer ID
     * @param array<string, scalar> $filters optional `page`, `per-page` and `envelope_id`
     * @return array{status?: int, message?: string, data?: array<int, array<string, mixed>>,
     *     pagination?: array{current_page: int, page_count: int, per_page: int, total_count: int}}
     * @throws ValidationException when `page`/`per-page` are not integers, or the client was
     *     built with {@see \Assinafy\SDK\Configuration::forPublic()}
     * @throws \Assinafy\SDK\Exceptions\ApiException 401 on invalid credentials, 404 when the
     *     signer is not in the workspace
     */
    public function listAsWorkspace(string $signerId, array $filters = []): array
    {
        $this->requireWorkspaceCredentials(
            'Workspace credentials are required; this client was built for public signer access'
        );

        return $this->listDocuments($signerId, [], $filters);
    }

    /**
     * Search the signer's documents using the API's compact representation.
     * `GET /signers/{signer_id}/documents/search`
     *
     * Matches `$term` against the document name. Unlike {@see self::list()} this returns
     * one page as a flat array, without the pagination envelope.
     *
     * Authentication: the signer access code. To search with the workspace API key or
     * Bearer token instead, call {@see self::searchAsWorkspace()}.
     *
     * Request (query string): `search` and `signer-access-code`.
     *
     * Example query (no request body):
     * ```php
     * ['search' => 'agreement', 'signer-access-code' => '<access-code>']
     * ```
     *
     * Example response (SDK return; optional fields depend on state):
     * ```php
     * [
     *     [
     *         'id' => 'document-id',
     *         'account_id' => 'account-id',
     *         'template_id' => null,
     *         'name' => 'document.pdf',
     *         'status' => 'pending_signature',
     *         'artifacts' => [
     *             'original' => 'https://api.assinafy.com.br/v1/documents/document-id/download/original',
     *         ],
     *         'is_closed' => false,
     *         'signing_url' => 'https://app.assinafy.com.br/sign/document-id',
     *         'decline_reason' => null,
     *         'declined_by' => null,
     *         'tags' => [],
     *         'created_at' => '2026-06-03T03:54:16Z',
     *         'updated_at' => '2026-06-03T03:54:16Z',
     *     ],
     * ]
     * ```
     *
     * Request: no body; query ['search' => 'agreement', 'signer-access-code' => '<code>',
     * 'envelope_id' => 'envelope-id']. envelope_id is optional; results retain the compact shape above.
     * Signer-code access remains limited to reached signing steps and, for envelope codes, that envelope.
     *
     * @param string $accessCode signer access code
     * @param string $term       substring to match against the document name
     * @param string|null $envelopeId restrict matches to this envelope
     * @param array<string, scalar> $filters optional `status`, `method`, `sort`, `page` and `per-page`
     *     (20 by default, at most 50). Request the next page while a full page comes back.
     * @return array<int, array<string, mixed>>
     * @throws ValidationException when the signer ID or access code is blank
     * @throws \Assinafy\SDK\Exceptions\ApiException 401 on invalid credentials
     */
    public function search(
        string $signerId,
        #[\SensitiveParameter] string $accessCode,
        string $term,
        ?string $envelopeId = null,
        array $filters = []
    ): array {
        return $this->searchDocuments($signerId, $this->accessCodeQuery($accessCode), $term, $envelopeId, $filters);
    }

    /**
     * Search a workspace signer's documents with the workspace API key or Bearer token.
     * `GET /signers/{signer_id}/documents/search`
     *
     * Same request and response as {@see self::search()}, authenticated with the client's
     * workspace credentials instead of a signer access code. The signer must belong to the
     * configured workspace.
     *
     * Request: no body; query ['search' => 'agreement', 'envelope_id' => 'envelope-id'].
     * envelope_id is optional and restricts matches to that envelope.
     * ```php
     * $result = $client->signerDocuments()->searchAsWorkspace('signer-id', 'agreement', 'envelope-id');
     * // Complete SDK response when there are no matches:
     * []
     * ```
     * Matching document arrays have the shape shown in {@see self::search()}, with the
     * workspace's `tags`.
     * Use an API key or a user-session Bearer: marketplace OAuth tokens always get 403.
     *
     * @param string $signerId the workspace signer ID
     * @param string $term substring to match against the document name
     * @param string|null $envelopeId restrict matches to this envelope
     * @param array<string, scalar> $filters as in {@see self::search()}, plus the workspace's `tags`
     * @return array<int, array<string, mixed>>
     * @throws ValidationException when the signer ID is blank, or the client was built with
     *     {@see \Assinafy\SDK\Configuration::forPublic()}
     * @throws \Assinafy\SDK\Exceptions\ApiException 401 on invalid credentials, 404 when the
     *     signer is not in the workspace
     */
    public function searchAsWorkspace(
        string $signerId,
        string $term,
        ?string $envelopeId = null,
        array $filters = []
    ): array {
        $this->requireWorkspaceCredentials(
            'Workspace credentials are required; this client was built for public signer access'
        );

        return $this->searchDocuments($signerId, [], $term, $envelopeId, $filters);
    }

    /**
     * Sign several virtual-method documents in one call.
     * `PUT /signers/documents/sign-multiple?signer-access-code={code}`
     *
     * The bulk "sign all" action for an inbox built on {@see self::list()}. Applies only to
     * `virtual` assignments — `collect` documents carry per-field input and must go through
     * {@see SignerSessionResource::sign()} one at a time.
     *
     * Request:
     * ```
     * PUT /signers/documents/sign-multiple?signer-access-code=<access code>
     * ['document_ids' => ['first-document-id', 'second-document-id']]
     * ```
     *
     * Example response (SDK return; optional fields depend on state):
     * ```php
     * []
     * ```
     *
     * @param bool $scrolledToEnd Send scrolled_to_end=true only after the signer reaches the end of
     *     every listed document. A missing required declaration returns 400 ScrollToEndRequired.
     * @param array<int, string> $documentIds documents to sign; re-indexed so a filtered
     *     PHP array still encodes as a JSON list
     * @return array<array-key, mixed>
     *
     * @throws ValidationException when no document IDs are provided, or the access code is blank
     */
    public function signMultiple(
        #[\SensitiveParameter] string $accessCode,
        array $documentIds,
        bool $scrolledToEnd = false
    ): array {
        $response = $this->httpClient->put(
            'signers/documents/sign-multiple',
            ['document_ids' => $this->stringList($documentIds, 'Document IDs must be non-empty strings', 'At least one document ID is required')],
            [],
            $this->accessCodeQuery($accessCode, $scrolledToEnd)
        );

        return $this->data($response);
    }

    /**
     * Decline several documents in one call.
     * `PUT /signers/documents/decline-multiple?signer-access-code={code}`
     *
     * The bulk counterpart to {@see self::signMultiple()}. One reason covers every document
     * in the batch, and each declined document becomes `rejected_by_signer` — terminal for
     * its remaining signers too.
     *
     * Request:
     * ```
     * PUT /signers/documents/decline-multiple?signer-access-code=<access code>
     * [
     *   'document_ids'   => ['document-id'],
     *   'decline_reason' => 'The payment terms are wrong',
     * ]
     * ```
     *
     * Example response (SDK return; optional fields depend on state):
     * ```php
     * []
     * ```
     *
     * @param array<int, string> $documentIds documents to decline; re-indexed so a filtered
     *     PHP array still encodes as a JSON list
     * @param string             $reason      applied to every document in the batch;
     *     required, non-empty, and at most 2000 characters (the API answers 400 beyond that)
     * @return array<array-key, mixed>
     *
     * @throws ValidationException when no document IDs or no reason is provided, the reason
     *     exceeds 2000 characters, or the access code is blank
     */
    public function declineMultiple(
        #[\SensitiveParameter] string $accessCode,
        array $documentIds,
        #[\SensitiveParameter] string $reason
    ): array {
        $documentIds = $this->stringList($documentIds, 'Document IDs must be non-empty strings', 'At least one document ID is required');
        $this->assertDeclineReason($reason);

        $response = $this->httpClient->put(
            'signers/documents/decline-multiple',
            ['document_ids' => $documentIds, 'decline_reason' => $reason],
            [],
            $this->accessCodeQuery($accessCode)
        );

        return $this->data($response);
    }

    /**
     * Download the original file of one of the signer's documents (raw binary body).
     * `GET /signers/{signer_id}/documents/{document_id}/download/{artifact_name}?signer-access-code={code}`
     *
     * The signer-authenticated counterpart to {@see DocumentResource::download()}, reachable
     * with a `signer-access-code` instead of a workspace credential. The API serves only
     * `original` on this route (403 otherwise); the signed copy reaches the signer by e-mail or WhatsApp — see
     * {@see SignerSessionResource::sendCertifiedCopy()} and {@see self::downloadFromToken()}.
     *
     * Request (query string): `signer-access-code`. The artifact is a path segment.
     *
     * Response: the raw bytes (`application/pdf`) — **not** the JSON envelope:
     * ```php
     * file_put_contents('my-copy.pdf', $client->signerDocuments()->download(
     *     $signerId, $documentId, $accessCode,
     * ));
     * ```
     *
     * @param string $artifact one of the {@see DocumentResource} `ARTIFACT_*` constants; the
     *     API serves only {@see DocumentResource::ARTIFACT_ORIGINAL} here
     * @return string raw file bytes
     * @throws ValidationException on an unknown artifact, a blank identifier, or a blank
     *     access code
     * @throws \Assinafy\SDK\Exceptions\ApiException 400 before the signer's step starts; 403 for an
     *     artifact other than `original`; 404 for an unknown document; 410 once the signer's access closed
     */
    public function download(
        string $signerId,
        string $documentId,
        #[\SensitiveParameter] string $accessCode,
        string $artifact = DocumentResource::ARTIFACT_ORIGINAL
    ): string {
        DocumentResource::assertArtifact($artifact);
        $signerId = $this->pathSegment($signerId, 'signer ID');
        $documentId = $this->pathSegment($documentId, 'document ID');
        $artifact = $this->pathSegment($artifact, 'artifact');

        $response = $this->httpClient->get(
            "signers/{$signerId}/documents/{$documentId}/download/{$artifact}",
            $this->accessCodeQuery($accessCode)
        );

        return $response->getBody();
    }

    /**
     * GET /signers/downloads/{token}[/pades]. Public token authentication; no query or body.
     * Response: application/pdf bytes. Completion links last 7 days; resent links 30 minutes.
     * Retention notice links last until erasure. Erased documents return 410, even for expired links.
     * Expired/unknown links return 302: the SDK raises ApiException and never follows redirects.
     * @param string $token bearer download token from a delivered link
     * @param bool $pades request the qualified certificate artifact; 404 if absent
     * @return string certified PDF bytes
     */
    public function downloadFromToken(#[\SensitiveParameter] string $token, bool $pades = false): string
    {
        return $this->httpClient->get(
            'signers/downloads/' . $this->pathSegment($token, 'download token') . ($pades ? '/pades' : '')
        )->getBody();
    }

    /**
     * POST /signers/downloads/{token}/resend. Public token authentication; no body or query.
     * Works with expired known tokens. Requires a signed, certified document and original contact.
     * Response: ['available' => true, 'notification_method' => 'Email', 'resends_left' => null,
     * 'sent_to' => 's***@example.com']. Replacement links last 30 minutes.
     * Same channel, recipient and rate limits as SignerSessionResource::sendCertifiedCopy().
     * @param string $token bearer download token; copy receiver links return 409
     * @return array<string, mixed> delivery result; unknown token 404, unavailable 409, limited 429
     */
    public function resendDownload(#[\SensitiveParameter] string $token): array
    {
        return $this->data($this->httpClient->post(
            'signers/downloads/' . $this->pathSegment($token, 'download token') . '/resend'
        ));
    }

    /**
     * @param array<string, string>  $authQuery signer access code query, or empty for workspace credentials
     * @param array<string, scalar> $filters
     * @return array{status?: int, message?: string, data?: array<int, array<string, mixed>>,
     *     pagination?: array{current_page: int, page_count: int, per_page: int, total_count: int}}
     */
    private function listDocuments(string $signerId, #[\SensitiveParameter] array $authQuery, array $filters): array
    {
        $signerId = $this->pathSegment($signerId, 'signer ID');
        unset($filters['signer-access-code']);
        $params = array_merge($this->filterPaginationQuery($filters, 'Signer document page and per-page filters must be integers'), $authQuery);

        return $this->withPagination($this->httpClient->get("signers/{$signerId}/documents", $params));
    }

    /**
     * @param array<string, string> $authQuery signer access code query, or empty for workspace credentials
     * @param array<string, scalar> $filters
     * @return array<int, array<string, mixed>>
     */
    private function searchDocuments(
        string $signerId,
        #[\SensitiveParameter] array $authQuery,
        string $term,
        ?string $envelopeId,
        array $filters
    ): array {
        $signerId = $this->pathSegment($signerId, 'signer ID');
        unset($filters['signer-access-code']);
        if ($filters !== []) {
            $filters = $this->filterPaginationQuery($filters, 'Signer document page and per-page filters must be integers');
        }
        $query = array_merge($filters, ['search' => $term]);
        if ($envelopeId !== null) {
            $query['envelope_id'] = $envelopeId;
        }
        $response = $this->httpClient->get(
            "signers/{$signerId}/documents/search",
            array_merge($query, $authQuery)
        );

        return $this->data($response);
    }
}
