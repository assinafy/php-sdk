<?php

declare(strict_types=1);

namespace Assinafy\SDK\Resources;

use Assinafy\SDK\Exceptions\ValidationException;

/**
 * Accounts (workspaces) resource — the workspace endpoints under `/accounts`, excluding
 * the webhook routes under `/accounts/{account_id}/webhooks`, which live in
 * {@see WebhookResource}.
 *
 * An "account" is a workspace: the container every document, signer, tag and field belongs to.
 * Each account-scoped resource in this SDK sends the account ID configured on
 * {@see \Assinafy\SDK\Configuration}; this resource is how you discover and manage those IDs.
 *
 * @see https://api.assinafy.com.br/v1/docs
 */
class AccountResource extends AbstractResource
{
    public const GRANULARITY_MONTHLY = 'monthly';
    public const GRANULARITY_DAILY = 'daily';

    /**
     * Signers see the individual user as the sender of notifications. API default.
     */
    public const NOTIFICATION_SENDER_USER = 'User';

    /**
     * Signers see the account (workspace) name as the sender of notifications.
     */
    public const NOTIFICATION_SENDER_ACCOUNT = 'Account';

    /** Values accepted by `notification_sender_type`. Note the PascalCase — the API is strict. */
    private const NOTIFICATION_SENDER_TYPES = [
        self::NOTIFICATION_SENDER_USER,
        self::NOTIFICATION_SENDER_ACCOUNT,
    ];

    /**
     * List the accounts the authenticated credential belongs to.
     * `GET /accounts`
     *
     * This is the documented way to discover account IDs, so it is deliberately not
     * account-scoped. It accepts the configured API key/global Bearer credential, or an
     * OAuth access token passed explicitly.
     *
     * Request: no parameters.
     *
     * Example response (SDK return; optional fields depend on state):
     * ```php
     * [
     *     'status' => 200,
     *     'message' => '',
     *     'data' => [
     *         [
     *             'resource' => 'account',
     *             'id' => 'account-id',
     *             'name' => 'Acme Inc.',
     *             'primary_color' => 'aabbcc',
     *             'secondary_color' => '112233',
     *             'notification_sender_type' => 'User',
     *             'roles' => ['owner'],
     *             'is_delete_allowed' => true,
     *             'created_at' => '2026-06-03T03:54:16Z',
     *         ],
     *     ],
     * ]
     * ```
     *
     * @return array{status?: int, message?: string, data?: array<int, array<string, mixed>>}
     */
    public function list(#[\SensitiveParameter] ?string $accessToken = null): array
    {
        return $this->withPagination($this->httpClient->get(
            'accounts',
            [],
            $this->bearerHeaders($accessToken)
        ));
    }

    /**
     * Retrieve the account this client is configured against.
     * Optional query: ['expand' => 'signing_features'] adds the available signing features
     * (DigitalCertificate, VerificationIdDocumentFaceMatchBasic, WhatsappNotification,
     * VerificationBypass and Embed booleans). OAuth requires account:read.
     * `GET /accounts/{account_id}`
     *
     * Request: path parameters shown above; no request body.
     *
     * Example response (SDK return; optional fields depend on state):
     * ```php
     * [
     *     'resource' => 'account',
     *     'id' => 'account-id',
     *     'name' => 'Example workspace',
     *     'primary_color' => null,
     *     'secondary_color' => null,
     *     'notification_sender_type' => 'User',
     *     'roles' => ['owner'],
     *     'is_delete_allowed' => true,
     *     'limits' => ['webhook_endpoints' => 1],
     *     'created_at' => '2026-08-28T15:13:43Z',
     * ]
     * ```
     *
     * `limits` is returned only by this call, not by list, create or update:
     * `webhook_endpoints` is `1`, or `3` with the Multiple Webhooks feature.
     * `signing_features` appears only with `get('signing_features')`; the expanded response
     * is shown in docs/WORKSPACE.md.
     *
     * @return array<string, mixed>
     */
    public function get(?string $expand = null): array
    {
        $response = $this->httpClient->get(
            $this->accountPath(),
            $expand === null ? [] : ['expand' => $expand]
        );

        return $this->extractData($response->getData() ?? []);
    }

    /**
     * Read workspace notification rules. GET /accounts/{accountId}/notification-policy; no body.
     * API key/user session required; all members can read, third-party OAuth receives 403.
     * Response: ['editable' => true, 'owners_receive_all' => false, 'events' =>
     * ['DocumentCompleted' => true, 'SignerDeclined' => true, 'DocumentCancelled' => true,
     * 'DocumentAboutToExpire' => true, 'DocumentExpired' => true, 'DocumentExpirationReset' => true,
     * 'DocumentProcessingFailed' => true, 'TemplateProcessingFailed' => true, 'SignerWhatsappFailed' => true,
     * 'ContractRenewalNotice' => true, 'ContractExpiring' => true, 'ContractExpired' => true,
     * 'ContractRenewed' => true, 'SignerViewed' => false, 'SignerSigned' => true,
     * 'SignerIdentityReviewRequired' => true]].
     * The complete event map is documented in docs/WORKSPACE.md.
     * @return array<string, mixed>
     */
    public function notificationPolicy(): array
    {
        return $this->extractData($this->httpClient->get($this->accountPath('notification-policy'))->getData() ?? []);
    }

    /**
     * Merge workspace notification rules. PUT /accounts/{accountId}/notification-policy.
     * API key/user session and owner role required; third-party OAuth receives 403.
     * Request: ['events' => ['SignerViewed' => false], 'owners_receive_all' => true].
     * Response: the full policy from notificationPolicy(), with supplied values changed.
     * Omitted fields remain unchanged. Identity-review email is always sent.
     * @param array<string, mixed> $changes events boolean map and/or owners_receive_all boolean
     * @return array<string, mixed>
     * @throws ValidationException on an empty update, unknown field or invalid value
     */
    public function updateNotificationPolicy(array $changes): array
    {
        if ($changes === []) {
            throw new ValidationException('At least one notification policy field is required');
        }
        foreach ($changes as $field => $value) {
            if ($field === 'events' && is_array($value) && $value !== []) {
                foreach ($value as $code => $enabled) {
                    if (!is_string($code) || trim($code) === '' || !is_bool($enabled)) {
                        throw new ValidationException('Notification policy events require string keys and boolean values');
                    }
                }
            } elseif ($field !== 'owners_receive_all' || !is_bool($value)) {
                throw new ValidationException('Invalid notification policy field or value');
            }
        }
        return $this->extractData($this->httpClient->put(
            $this->accountPath('notification-policy'),
            $changes
        )->getData() ?? []);
    }

    /**
     * Read plan and remaining allowances. GET /accounts/{accountId}/usage.
     * API key/user session only; third-party OAuth receives 403. No request body.
     * Response: ['plan' => 'Pro', 'documents_renewal_date' => '2026-12-01',
     * 'balances' => ['documents' => ['balance' => 100, 'limit' => 100, 'spent' => 0],
     * 'credits' => ['balance' => 20, 'limit' => null, 'spent' => 0]]].
     * @return array<string, mixed>
     */
    public function usage(): array
    {
        return $this->extractData($this->httpClient->get($this->accountPath('usage'))->getData() ?? []);
    }

    /**
     * List allowed signing origins. GET /accounts/{accountId}/embed-origins.
     * API key/user session and Embed feature required; OAuth is unavailable. No body.
     * Response: [['id' => 'origin-id', 'origin' => 'https://app.example.com',
     * 'created_at' => '2026-11-04T12:05:00Z']]. Ordered oldest first, without pagination.
     * @return array<int, array<string, mixed>>
     */
    public function embedOrigins(): array
    {
        return $this->extractData($this->httpClient->get($this->accountPath('embed-origins'))->getData() ?? []);
    }

    /**
     * Allow an origin. POST /accounts/{accountId}/embed-origins.
     * API key/user session and Embed feature required; OAuth is unavailable. At most 10 origins.
     * Request: ['origin' => 'https://app.example.com'].
     * Response: ['id' => 'origin-id', 'origin' => 'https://app.example.com',
     * 'created_at' => '2026-11-04T12:05:00Z']. Duplicate origins return 400.
     * @return array<string, mixed>
     */
    public function addEmbedOrigin(string $origin): array
    {
        $this->assertEmbedOrigin($origin);
        return $this->extractData($this->httpClient->post(
            $this->accountPath('embed-origins'),
            ['origin' => $origin]
        )->getData() ?? []);
    }

    /**
     * Replace an allowed origin, preserving its ID. PUT /accounts/{accountId}/embed-origins/{originId}.
     * API key/user session and Embed feature required; OAuth is unavailable. Origin must exist.
     * Request: ['origin' => 'https://new.example.com'].
     * Response: ['id' => 'origin-id', 'origin' => 'https://new.example.com',
     * 'created_at' => '2026-11-04T12:05:00Z']. Duplicate origins return 400.
     * @return array<string, mixed>
     */
    public function updateEmbedOrigin(string $originId, string $origin): array
    {
        $this->assertEmbedOrigin($origin);
        return $this->extractData($this->httpClient->put(
            $this->accountPath('embed-origins/' . $this->pathSegment($originId, 'origin ID')),
            ['origin' => $origin]
        )->getData() ?? []);
    }

    /**
     * Remove an origin. DELETE /accounts/{accountId}/embed-origins/{originId}.
     * API key/user session and Embed feature required; OAuth is unavailable. No body; response: [].
     * Removing the last origin makes new embed sessions fail with 409 embed_origins_missing.
     * @return array<array-key, mixed>
     */
    public function deleteEmbedOrigin(string $originId): array
    {
        return $this->extractData($this->httpClient->delete(
            $this->accountPath('embed-origins/' . $this->pathSegment($originId, 'origin ID'))
        )->getData() ?? []);
    }

    private function assertEmbedOrigin(string $origin): void
    {
        $parts = parse_url($origin);
        if (
            $parts === false || filter_var($origin, FILTER_VALIDATE_URL) === false
            || !isset($parts['host'], $parts['scheme'])
            || str_contains($parts['host'], '*')
            || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])
            || !in_array($parts['path'] ?? '', ['', '/'], true)
            || !(strtolower($parts['scheme']) === 'https'
                || (strtolower($parts['scheme']) === 'http'
                    && in_array(strtolower($parts['host']), ['localhost', '127.0.0.1'], true)))
        ) {
            throw new ValidationException('Embed origin must be HTTPS, or HTTP on localhost, without a path or credentials');
        }
    }

    /**
     * Create a new account (workspace).
     * `POST /accounts`
     *
     * Not account-scoped — callable before an account ID exists. Additional workspaces
     * require ownership of a workspace with an active paid subscription or an active user
     * contract.
     *
     * Request body:
     * ```
     * [
     *   'name'                     => 'Acme Inc.',  // required
     *   'notification_sender_type' => 'User',       // optional: 'User' | 'Account'
     * ]
     * ```
     *
     * Example response (SDK return; optional fields depend on state):
     * ```php
     * [
     *     'resource' => 'account',
     *     'id' => 'account-id',
     *     'name' => 'Acme Inc.',
     *     'primary_color' => null,
     *     'secondary_color' => null,
     *     'notification_sender_type' => 'User',
     *     'roles' => ['owner'],
     *     'is_delete_allowed' => true,
     *     'created_at' => '2026-08-28T15:13:43Z',
     * ]
     * ```
     *
     * @param string|null $notificationSenderType one of the `NOTIFICATION_SENDER_*` constants
     * @return array<string, mixed> the created account
     * @throws ValidationException on an empty name or unknown sender type
     * @throws \Assinafy\SDK\Exceptions\ApiException 403 with code `FreeWorkspaceLimit` when the
     *     owner has reached the free workspace limit
     */
    public function create(
        string $name,
        ?string $notificationSenderType = null,
        #[\SensitiveParameter] ?string $accessToken = null
    ): array {
        if (trim($name) === '') {
            throw new ValidationException('Account name cannot be empty');
        }

        $payload = ['name' => $name];

        if ($notificationSenderType !== null) {
            self::assertNotificationSenderType($notificationSenderType);
            $payload['notification_sender_type'] = $notificationSenderType;
        }

        $response = $this->httpClient->post(
            'accounts',
            $payload,
            $this->bearerHeaders($accessToken)
        );

        return $this->extractData($response->getData() ?? []);
    }

    /**
     * Update the configured account.
     * `PUT /accounts/{account_id}`
     *
     * Both fields are optional; send only what you want to change. Omitted keys are left
     * untouched, so this is a partial update despite the `PUT` verb.
     *
     * Request body (at least one key required):
     * ```
     * ['name' => 'Acme Holdings', 'notification_sender_type' => 'Account']
     * ```
     *
     * Example response (SDK return; optional fields depend on state):
     * ```php
     * [
     *     'resource' => 'account',
     *     'id' => 'account-id',
     *     'name' => 'Acme Holdings',
     *     'primary_color' => null,
     *     'secondary_color' => null,
     *     'notification_sender_type' => 'Account',
     *     'roles' => ['owner'],
     *     'is_delete_allowed' => true,
     *     'created_at' => '2026-08-28T15:13:43Z',
     * ]
     * ```
     *
     * @param string|null $notificationSenderType one of the `NOTIFICATION_SENDER_*` constants
     * @return array<string, mixed> the updated account
     * @throws ValidationException when nothing was supplied to update
     */
    public function update(?string $name = null, ?string $notificationSenderType = null): array
    {
        $payload = [];

        if ($name !== null) {
            if (trim($name) === '') {
                throw new ValidationException(
                    'Account name cannot be empty'
                );
            }
            $payload['name'] = $name;
        }

        if ($notificationSenderType !== null) {
            self::assertNotificationSenderType($notificationSenderType);
            $payload['notification_sender_type'] = $notificationSenderType;
        }

        if ($payload === []) {
            throw new ValidationException(
                'Nothing to update — pass $name and/or $notificationSenderType'
            );
        }

        $response = $this->httpClient->put($this->accountPath(), $payload);

        return $this->extractData($response->getData() ?? []);
    }

    /**
     * Delete the configured account.
     * `DELETE /accounts/{account_id}`
     *
     * Destructive and irreversible: removes the workspace and every document, signer, tag
     * and field in it.
     *
     * Request body: `['force' => true]` when `$force` is set, otherwise no body.
     * This removes the account configured on the client, including its contents.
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
     * On refusal the API answers `400` and this method raises an
     * {@see \Assinafy\SDK\Exceptions\ApiException} whose `getResponseData()` carries the
     * blocking `restrictions`:
     * ```
     * [
     *   'status'       => 400,
     *   'message'      => 'Cannot delete while restrictions are active.',
     *   'restrictions' => [['code' => 'ActivePaidSubscription'], ['code' => 'PendingDocuments']],
     * ]
     * ```
     *
     * @param bool $force cancel an active paid subscription instead of refusing to delete
     * @return array<string, mixed> the raw envelope
     * @throws \Assinafy\SDK\Exceptions\ApiException 400 with `restrictions` as shown above;
     *     403 for an OAuth application token, a deactivated membership or the caller's role
     */
    public function delete(bool $force = false): array
    {
        $this->logger->info('Deleting account', [
            'account_id' => $this->requireAccountId(),
            'force' => $force,
        ]);

        $body = $force ? ['force' => true] : [];

        $response = $this->httpClient->delete($this->accountPath(), [], [], $body);

        return $response->getData() ?? [];
    }

    /**
     * Retrieve the account's branding theme.
     * `GET /accounts/{account_id}/theme`
     *
     * Request: path parameters shown above; no request body.
     *
     * Example response (SDK return; optional fields depend on state):
     * ```php
     * [
     *     'account_name' => 'Example workspace',
     *     'primary_color' => '2072b9',
     *     'secondary_color' => 'ffffff',
     *     'logo' => null,
     * ]
     * ```
     *
     * The colors are always 6-digit hex strings without `#` (the platform default when the
     * account set none). `logo` is the absolute URL of
     * `/v1/accounts/{account_id}/logo`, or `null` when the account has no logo.
     *
     * @return array<string, mixed>
     */
    public function theme(): array
    {
        $response = $this->httpClient->get($this->accountPath('theme'));

        return $this->extractData($response->getData() ?? []);
    }

    /**
     * Return the configured account's document-funnel KPI series.
     * `GET /accounts/{account_id}/stats`
     *
     * Monthly mode returns the latest 12 months, most recent first. Daily mode requires
     * `$month` in `YYYY-MM` form and returns every day in that month. Both series are
     * zero-filled by the API, so there are no gaps to interpolate. OAuth requires
     * `account:read`.
     *
     * Request (query string): `granularity=monthly|daily`, plus `month=YYYY-MM`, which is
     * required for `daily` and ignored by the API for `monthly`.
     *
     * Signature requests carry two independent breakdowns of the same total: the
     * `*_notification_*` counters split them by the channel the signer was notified
     * through, the `*_verification_*` counters by how the signer proved identity.
     *
     * Example query (no request body):
     * ```php
     * ['granularity' => 'daily', 'month' => '2026-09']
     * ```
     *
     * Example response (SDK return; one row per day, `period` is `YYYY-MM-DD` — `YYYY-MM`
     * in monthly mode):
     * ```php
     * [
     *     [
     *         'period' => '2026-09-01',
     *         'documents_uploaded' => 0,
     *         'documents_sent' => 0,
     *         'signature_requests' => 0,
     *         'signature_requests_notification_email' => 0,
     *         'signature_requests_notification_whatsapp' => 0,
     *         'signature_requests_notification_bypass' => 0,
     *         'signature_requests_verification_email' => 0,
     *         'signature_requests_verification_whatsapp' => 0,
     *         'signature_requests_verification_bypass' => 0,
     *         'signature_requests_verification_digital_certificate' => 0,
     *         'signature_requests_viewed' => 0,
     *         'signature_requests_completed' => 0,
     *         'documents_certified' => 0,
     *     ],
     * ]
     * ```
     *
     * Available in production and sandbox; access depends on the authenticated account.
     *
     * @throws ValidationException on an unknown granularity, or on
     *     `daily` without a `YYYY-MM` month
     * @throws \Assinafy\SDK\Exceptions\ApiException 400 on an invalid month
     * @return array<int, array{period: string, documents_uploaded: int, documents_sent: int,
     *     signature_requests: int, signature_requests_notification_email: int,
     *     signature_requests_notification_whatsapp: int,
     *     signature_requests_notification_bypass: int,
     *     signature_requests_verification_email: int,
     *     signature_requests_verification_whatsapp: int,
     *     signature_requests_verification_bypass: int,
     *     signature_requests_verification_digital_certificate: int,
     *     signature_requests_viewed: int, signature_requests_completed: int,
     *     documents_certified: int}>
     */
    public function stats(
        string $granularity = self::GRANULARITY_MONTHLY,
        ?string $month = null
    ): array {
        $response = $this->httpClient->get(
            $this->accountPath('stats'),
            $this->statsQuery($granularity, $month)
        );

        return $this->extractData($response->getData() ?? []);
    }

    /**
     * Download the account logo.
     * `GET /accounts/{account_id}/logo`
     *
     * Request: no parameters.
     *
     * Response: the raw image bytes — **not** JSON, and not the envelope. The
     * `Content-Type` header carries the format the workspace uploaded (`image/png`,
     * `image/jpeg`). Write the return value straight to disk:
     * ```php
     * file_put_contents('logo.png', $client->accounts()->downloadLogo());
     * ```
     *
     * @return string raw image bytes
     * @throws \Assinafy\SDK\Exceptions\ApiException 404 when no logo has been uploaded
     */
    public function downloadLogo(): string
    {
        $response = $this->httpClient->get($this->accountPath('logo'));

        return $response->getBody();
    }

    /**
     * Upload (or replace) the account logo.
     * `POST /accounts/{account_id}/logo`
     *
     * Request: `multipart/form-data` with the image under the field name `file`.
     * Replaces any logo already stored — there is no separate update route.
     *
     * Example response (SDK return; optional fields depend on state):
     * ```php
     * [
     *     'status' => 200,
     *     'message' => '',
     * ]
     * ```
     *
     * @return array<string, mixed> the raw envelope
     * @throws \InvalidArgumentException when the file does not exist or is unreadable
     */
    public function uploadLogo(#[\SensitiveParameter] string $filePath): array
    {
        $this->logger->info('Uploading account logo');

        $response = $this->httpClient->uploadFile($this->accountPath('logo'), $filePath);

        return $this->extractData($response->getData() ?? []);
    }

    /**
     * Remove the account logo.
     * `DELETE /accounts/{account_id}/logo`
     *
     * Request: no body. Succeeds even when no logo is currently set.
     *
     * Example response (SDK return; optional fields depend on state):
     * ```php
     * [
     *     'status' => 200,
     *     'message' => '',
     * ]
     * ```
     *
     * @return array<string, mixed> the raw envelope
     */
    public function deleteLogo(): array
    {
        $response = $this->httpClient->delete($this->accountPath('logo'));

        return $response->getData() ?? [];
    }

    /**
     * @throws ValidationException
     */
    private static function assertNotificationSenderType(string $type): void
    {
        if (!in_array($type, self::NOTIFICATION_SENDER_TYPES, true)) {
            throw new ValidationException(sprintf(
                'Invalid notification sender type "%s". Expected one of: %s',
                $type,
                implode(', ', self::NOTIFICATION_SENDER_TYPES)
            ));
        }
    }
}
