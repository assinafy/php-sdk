<?php

declare(strict_types=1);

namespace Assinafy\SDK\Resources;

use Assinafy\SDK\Exceptions\ValidationException;

/**
 * Document retention requires a workspace owner's API key or user-session Bearer.
 * Marketplace OAuth has no retention scope. Period and keep operations, including
 * document status, require an eligible Pro or Enterprise plan or Enterprise contract.
 * Owners on any plan can list and restore hidden documents.
 */
class DocumentRetentionResource extends AbstractResource
{
    /**
     * GET /accounts/{accountId}/document-retention. No query or body.
     * Request: getPeriod(). Response: ['period' => null] when disabled (the default).
     *
     * @return array<string, mixed> Workspace retention setting
     */
    public function getPeriod(): array
    {
        return $this->data($this->httpClient->get($this->accountPath('document-retention')));
    }

    /**
     * PUT /accounts/{accountId}/document-retention. Applies to previously finished documents too.
     * Request: ['period' => 'P12M']. Response: ['period' => 'P12M'].
     * Passing null withdraws pending notices. Already hidden documents remain due for erasure.
     *
     * @param string|null $period P3M, P6M, P12M, P24M, P60M or null to disable retention
     * @return array<string, mixed> Saved workspace retention setting
     * @throws ValidationException for an unsupported period
     */
    public function setPeriod(?string $period): array
    {
        if (!in_array($period, ['P3M', 'P6M', 'P12M', 'P24M', 'P60M', null], true)) {
            throw new ValidationException('Retention period must be P3M, P6M, P12M, P24M, P60M or null');
        }

        return $this->data($this->httpClient->put($this->accountPath('document-retention'), ['period' => $period]));
    }

    /**
     * GET /documents/{documentId}/retention. No query or body.
     * Request: get('document-id'). Response: ['deletes_on' => '2027-01-08', 'kept' => false].
     *
     * @param string $documentId Workspace document ID
     * @return array<string, mixed> Announced hiding date (null if none) and exemption flag
     */
    public function get(string $documentId): array
    {
        return $this->data($this->httpClient->get($this->documentPath($documentId)));
    }

    /**
     * PUT /documents/{documentId}/retention/keep. No query or body.
     * Request: keep('document-id'). Response: ['deletes_on' => null, 'kept' => true].
     * Cancels any announced hiding and permanently exempts the document. Safe to repeat.
     *
     * @param string $documentId Workspace document ID
     * @return array<string, mixed> Updated retention state
     */
    public function keep(string $documentId): array
    {
        return $this->data($this->httpClient->put($this->documentPath($documentId) . '/keep'));
    }

    /**
     * GET /accounts/{accountId}/document-retention/hidden. Newest hiding first. No body.
     * Request: ['page' => 1, 'per-page' => 20].
     * Response: ['status' => 200, 'message' => '', 'data' => [['id' => 'document-id',
     * 'name' => 'Agreement.pdf', 'hidden_on' => '2027-01-08', 'erases_on' => '2027-02-07']],
     * 'pagination' => ['current_page' => 1, 'page_count' => 1, 'per_page' => 20, 'total_count' => 1]].
     *
     * @param int $page One-based page number
     * @param int $perPage Page size from 1 to 100
     * @return array<string, mixed> Paginated envelope of restorable documents, possibly unnamed
     */
    public function hidden(int $page = 1, int $perPage = 20): array
    {
        return $this->withPagination($this->httpClient->get(
            $this->accountPath('document-retention/hidden'),
            $this->paginationQuery($page, $perPage)
        ));
    }

    /**
     * PUT /accounts/{accountId}/document-retention/hidden/{documentId}/restore. No query or body.
     * Request: restore('document-id'). Response after restoration: ['deletes_on' => null, 'kept' => true].
     * Restores to the original team and exempts the document. Visible documents stay unchanged.
     *
     * @param string $documentId Document hidden by retention
     * @return array<string, mixed> Current retention state
     * @throws \Assinafy\SDK\Exceptions\ApiException 404 for manual deletion, 410 once erasure starts
     */
    public function restore(string $documentId): array
    {
        $id = $this->pathSegment($documentId, 'document ID');

        return $this->data($this->httpClient->put($this->accountPath("document-retention/hidden/{$id}/restore")));
    }

    private function documentPath(string $documentId): string
    {
        $this->requireWorkspaceCredentials();

        return 'documents/' . $this->pathSegment($documentId, 'document ID') . '/retention';
    }
}
