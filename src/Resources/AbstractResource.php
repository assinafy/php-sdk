<?php

declare(strict_types=1);

namespace Assinafy\SDK\Resources;

use Assinafy\SDK\Configuration;
use Assinafy\SDK\Exceptions\NetworkException;
use Assinafy\SDK\Exceptions\ValidationException;
use Assinafy\SDK\Http\HttpClientInterface;
use Assinafy\SDK\Http\Response;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

abstract class AbstractResource
{
    /** Every header the API must send for a `pagination` key to be reported. */
    private const PAGINATION_HEADERS = [
        'x-pagination-current-page',
        'x-pagination-page-count',
        'x-pagination-per-page',
        'x-pagination-total-count',
    ];

    protected HttpClientInterface $httpClient;
    protected Configuration $config;
    protected LoggerInterface $logger;

    /**
     * Inject transport, immutable-by-interface configuration and an optional PSR-3 logger.
     * No request is made. Consumers normally obtain resources from AssinafyClient.
     */
    public function __construct(
        HttpClientInterface $httpClient,
        #[\SensitiveParameter] Configuration $config,
        ?LoggerInterface $logger = null
    ) {
        $this->httpClient = $httpClient;
        $this->config = $config;
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * Unwrap the `data` envelope returned by the Assinafy API.
     *
     * JSON endpoints respond with `{ status, message, data }`; binary downloads return
     * raw bytes. Single-item methods
     * (`get`, `create`, `update`, …) call this helper and return just the inner `data`
     * so callers can work with the resource directly. Unpaginated lists also unwrap.
     * Paginated lists retain their envelope — see {@see self::withPagination()}.
     *
     * Deliberately returns a bare `array`: `data` is a string-keyed object on single-item
     * endpoints and a list on collection ones, so each caller narrows it via its own
     * `@return` docblock.
     *
     * @param array<string, mixed> $response
     * @return array<array-key, mixed>
     */
    protected function extractData(array $response): array
    {
        if (array_key_exists('data', $response)) {
            if ($response['data'] === null) {
                return [];
            }
            if (!is_array($response['data'])) {
                throw new NetworkException('Assinafy API returned an invalid data envelope');
            }

            return $response['data'];
        }

        return $response;
    }

    /**
     * Unwrap a JSON response's `data` envelope; see {@see self::extractData()}.
     *
     * @return array<array-key, mixed>
     */
    protected function data(Response $response): array
    {
        return $this->extractData($response->getData() ?? []);
    }

    /**
     * Build the return value of a `list()` method: the API envelope plus a `pagination` key.
     *
     * The API does not put pagination in the body — there is no `meta` key on any endpoint.
     * It reports pagination exclusively through `X-Pagination-*` response headers, so this
     * helper lifts them into the returned array. Endpoints that don't paginate (e.g.
     * `GET /accounts`) simply send no such headers and `pagination` is omitted.
     *
     * @return array{status?: int, message?: string, data?: array<int, array<string, mixed>>,
     *     pagination?: array{current_page: int, page_count: int, per_page: int, total_count: int}}
     */
    protected function withPagination(Response $response): array
    {
        $envelope = $response->getData() ?? [];
        $pagination = self::readPagination($response->getHeaders());

        if ($pagination !== null) {
            $envelope['pagination'] = $pagination;
        }

        return $envelope;
    }

    /**
     * Read the `X-Pagination-*` headers into a normalised array.
     *
     * Header names are matched case-insensitively: PSR-7 preserves the casing the server
     * sent, and Assinafy sends them lowercased, so an exact lookup would silently miss.
     *
     * @param array<string, array<int, string>|string> $headers
     * @return array{current_page: int, page_count: int, per_page: int, total_count: int}|null
     */
    private static function readPagination(array $headers): ?array
    {
        $normalized = [];
        foreach ($headers as $name => $value) {
            $normalized[strtolower($name)] = is_array($value) ? ($value[0] ?? '') : $value;
        }

        foreach (self::PAGINATION_HEADERS as $header) {
            if (!isset($normalized[$header]) || $normalized[$header] === '') {
                return null;
            }
            if (preg_match('/^(?:0|[1-9]\d*)$/D', (string) $normalized[$header]) !== 1) {
                throw new NetworkException('Assinafy API returned invalid pagination headers');
            }
        }

        return [
            'current_page' => (int) $normalized['x-pagination-current-page'],
            'page_count' => (int) $normalized['x-pagination-page-count'],
            'per_page' => (int) $normalized['x-pagination-per-page'],
            'total_count' => (int) $normalized['x-pagination-total-count'],
        ];
    }

    /** Build the `accounts/{account_id}/{suffix}` path prefix for account-scoped endpoints. */
    protected function accountPath(string $suffix = ''): string
    {
        $path = 'accounts/' . $this->pathSegment($this->requireAccountId(), 'account ID');

        return $suffix === '' ? $path : $path . '/' . ltrim($suffix, '/');
    }

    /**
     * Return the configured account ID, refusing to hand back the `forPublic()` sentinel.
     *
     * Use this for account-scoped endpoints that take the ID somewhere other than the path —
     * e.g. `GET /assignments?accountId=…`. {@see self::accountPath()} builds on it.
     *
     * @throws \RuntimeException when the client was built with {@see Configuration::forPublic()}
     */
    protected function requireAccountId(): string
    {
        if ($this->config->isPublic()) {
            throw new \RuntimeException(
                'Account-scoped endpoints require an API key or Bearer token plus an account ID. '
                . 'This client was built with Configuration::forPublic() — use a full '
                . 'Configuration once you have credentials.'
            );
        }

        return $this->config->getAccountId();
    }

    /**
     * Encode an opaque API identifier for safe use as one URI path segment.
     *
     * @throws ValidationException when the identifier is empty
     */
    protected function pathSegment(#[\SensitiveParameter] string $value, string $name = 'identifier'): string
    {
        if (trim($value) === '') {
            throw new ValidationException(ucfirst($name) . ' cannot be empty', [$name => $value]);
        }

        return rawurlencode($value);
    }

    /**
     * @return array{signer-access-code: string, scrolled_to_end?: string}|array{}
     */
    protected function accessCodeQuery(
        #[\SensitiveParameter] ?string $accessCode,
        bool $scrolledToEnd = false
    ): array {
        if ($accessCode === null) {
            return [];
        }

        if (trim($accessCode) === '') {
            throw new ValidationException('Signer access code cannot be empty');
        }

        $query = ['signer-access-code' => $accessCode];
        if ($scrolledToEnd) {
            $query['scrolled_to_end'] = 'true';
        }

        return $query;
    }

    /** @return array{expand?: string} */
    protected function expandQuery(?string $expand): array
    {
        return $expand === null ? [] : ['expand' => $expand];
    }

    /**
     * @return array{Authorization: string}|array{}
     */
    protected function bearerHeaders(#[\SensitiveParameter] ?string $accessToken): array
    {
        if ($accessToken === null) {
            $this->requireWorkspaceCredentials();

            return [];
        }

        if (trim($accessToken) === '') {
            throw new ValidationException('Access token cannot be empty');
        }

        return ['Authorization' => 'Bearer ' . $accessToken];
    }

    /**
     * Merge list filters while keeping the explicit page arguments authoritative.
     *
     * @param array<string, scalar> $filters
     * @return array<string, scalar>
     */
    protected function paginationQuery(int $page, int $perPage, array $filters = []): array
    {
        if ($page < 1) {
            throw new ValidationException('Page must be at least 1', ['page' => $page]);
        }

        if ($perPage < 1 || $perPage > 100) {
            throw new ValidationException('Per-page must be between 1 and 100', [
                'per-page' => $perPage,
            ]);
        }

        unset($filters['page'], $filters['per-page']);

        return array_merge([
            'page' => $page,
            'per-page' => $perPage,
        ], $filters);
    }

    /**
     * Read integer `page`/`per-page` entries from a filter array into a pagination query.
     *
     * @param array<string, mixed> $filters
     * @return array<string, scalar>
     */
    protected function filterPaginationQuery(array $filters, string $invalidMessage): array
    {
        $page = $filters['page'] ?? 1;
        $perPage = $filters['per-page'] ?? 20;
        if (!is_int($page) || !is_int($perPage)) {
            throw new ValidationException($invalidMessage);
        }

        /** @var array<string, scalar> $filters */
        return $this->paginationQuery($page, $perPage, $filters);
    }

    /**
     * Pagination plus the activity `sort`: `-id` (newest first), `id`, or `event`/`-event` by event name.
     *
     * @return array<string, scalar>
     */
    protected function activityQuery(int $page, int $perPage, string $sort, string $invalidMessage): array
    {
        if (!in_array($sort, ['id', '-id', 'event', '-event'], true)) {
            throw new ValidationException($invalidMessage);
        }

        return $this->paginationQuery($page, $perPage, ['sort' => $sort]);
    }

    /**
     * Check a list of non-empty strings and reindex it so it encodes as a JSON array.
     *
     * @param string $invalidMessage thrown for an entry that is not a non-empty string
     * @param string|null $emptyMessage thrown for an empty list; null allows one
     * @param string|null $notListMessage thrown for a non-array value
     * @param string|null $contextKey names the offending entry in the exception errors
     * @return list<string>
     */
    protected function stringList(
        #[\SensitiveParameter] mixed $values,
        string $invalidMessage,
        ?string $emptyMessage = null,
        ?string $notListMessage = null,
        ?string $contextKey = null
    ): array {
        if (!is_array($values)) {
            throw new ValidationException($notListMessage ?? $emptyMessage ?? $invalidMessage);
        }
        if ($emptyMessage !== null && $values === []) {
            throw new ValidationException($emptyMessage);
        }
        foreach ($values as $value) {
            if (!is_string($value) || trim($value) === '') {
                throw new ValidationException($invalidMessage, $contextKey === null ? [] : [$contextKey => $value]);
            }
        }

        return array_values($values);
    }

    /** @param array<string, mixed> $errors */
    protected function assertEmail(#[\SensitiveParameter] string $email, string $message, array $errors = []): void
    {
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new ValidationException($message, $errors);
        }
    }

    /** A signer's decline reason: required, at most 2,000 characters. */
    protected function assertDeclineReason(#[\SensitiveParameter] string $reason): void
    {
        if (trim($reason) === '') {
            throw new ValidationException('A decline reason is required');
        }
        if (mb_strlen($reason) > 2000) {
            throw new ValidationException('Decline reason cannot exceed 2000 characters');
        }
    }

    /**
     * Both transfers require the exact pending documents in preview order.
     * @param array<int, string> $documentIds
     * @return array{document_ids: list<string>, reason: string}
     */
    protected function transferPayload(array $documentIds, #[\SensitiveParameter] string $reason): array
    {
        if (trim($reason) === '' || mb_strlen($reason) > 255 || strip_tags($reason) !== $reason) {
            throw new ValidationException('Transfer reason must contain 1 to 255 plain text characters');
        }

        return [
            'document_ids' => $this->stringList(
                $documentIds,
                'Document IDs must be non-empty strings',
                'At least one pending document is required'
            ),
            'reason' => $reason,
        ];
    }

    /** `documents/{documentId}/assignments/{assignmentId}/signers/{signerId}` with encoded IDs. */
    protected function assignmentSignerPath(string $documentId, string $assignmentId, string $signerId): string
    {
        return 'documents/' . $this->pathSegment($documentId, 'document ID')
            . '/assignments/' . $this->pathSegment($assignmentId, 'assignment ID')
            . '/signers/' . $this->pathSegment($signerId, 'signer ID');
    }

    /**
     * The `{team_id}` body of the team move routes: a team ID, or null for no team.
     *
     * @return array{team_id: string|null}
     * @throws ValidationException for an empty string, which the API refuses in place of null
     */
    protected function teamBody(?string $teamId): array
    {
        if ($teamId !== null && trim($teamId) === '') {
            throw new ValidationException('Team ID cannot be empty; pass null for no team');
        }

        return ['team_id' => $teamId];
    }

    /** @return array<string, string> the `Idempotency-Key` header, or none */
    protected function idempotencyHeaders(?string $idempotencyKey): array
    {
        return $idempotencyKey === null ? [] : ['Idempotency-Key' => $idempotencyKey];
    }

    /** Refuse a public client for routes that need workspace credentials. */
    protected function requireWorkspaceCredentials(
        string $message = 'This endpoint requires an API key or Bearer access token'
    ): void {
        if ($this->config->isPublic()) {
            throw new ValidationException($message);
        }
    }

    /**
     * Poll until the resource reaches a ready status. The status read by the last poll decides,
     * even when that response arrives after the deadline.
     *
     * @param callable(): array<string, mixed> $fetch
     * @param list<string> $ready lowercase statuses that end the wait
     * @param list<string> $failed lowercase statuses that mean it will never become ready
     * @return array<string, mixed>
     */
    protected function pollUntilReady(
        callable $fetch,
        array $ready,
        array $failed,
        string $noun,
        int $maxWaitSeconds,
        int $pollIntervalSeconds
    ): array {
        if ($maxWaitSeconds < 1 || $pollIntervalSeconds < 1) {
            throw new ValidationException('Wait and poll intervals must be positive integers');
        }

        $deadline = hrtime(true) + ($maxWaitSeconds * 1_000_000_000);
        while (hrtime(true) < $deadline) {
            $resource = $fetch();
            $status = strtolower((string) ($resource['status'] ?? ''));
            if (in_array($status, $ready, true)) {
                return $resource;
            }
            if (in_array($status, $failed, true)) {
                throw new \RuntimeException(ucfirst($noun) . " processing failed with status: {$status}");
            }

            $remainingNanoseconds = $deadline - hrtime(true);
            if ($remainingNanoseconds > 0) {
                usleep(min($pollIntervalSeconds * 1_000_000, (int) ceil($remainingNanoseconds / 1_000)));
            }
        }

        throw new \RuntimeException("Timed out after {$maxWaitSeconds}s waiting for {$noun} to become ready");
    }

    /** Validate syntax locally; the server checks the scheduling window against its clock. */
    protected function assertScheduledSendAt(string|int $sendAt): void
    {
        if (is_string($sendAt) && \Assinafy\SDK\Support\Iso8601::reasonInvalid($sendAt) !== null) {
            throw new ValidationException('Scheduled send time must be ISO 8601 or Unix seconds');
        }
    }

    /**
     * Build the query shared by the account and cross-account KPI endpoints.
     *
     * @return array{granularity: 'monthly'|'daily', month?: string}
     */
    protected function statsQuery(string $granularity, ?string $month): array
    {
        if (!in_array($granularity, ['monthly', 'daily'], true)) {
            throw new ValidationException('Granularity must be monthly or daily', [
                'granularity' => $granularity,
            ]);
        }

        if ($granularity === 'daily' && $month === null) {
            throw new ValidationException('Daily statistics require month in YYYY-MM format', [
                'month' => $month,
            ]);
        }

        if ($month !== null) {
            if (preg_match('/^\d{4}-\d{2}$/', $month) !== 1) {
                throw new ValidationException('Month must be in YYYY-MM format', ['month' => $month]);
            }
            $monthNumber = (int) substr($month, 5, 2);
            if ($monthNumber < 1 || $monthNumber > 12) {
                throw new ValidationException('Month must be in YYYY-MM format', ['month' => $month]);
            }
        }

        $query = ['granularity' => $granularity];
        if ($month !== null) {
            $query['month'] = $month;
        }

        return $query;
    }
}
