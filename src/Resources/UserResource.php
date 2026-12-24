<?php

declare(strict_types=1);

namespace Assinafy\SDK\Resources;

use Assinafy\SDK\Exceptions\ValidationException;

/**
 * Authenticated user profile, cross-account statistics, and notification and push preferences.
 *
 * @see https://api.assinafy.com.br/v1/docs
 */
class UserResource extends AbstractResource
{
    public const GRANULARITY_MONTHLY = AccountResource::GRANULARITY_MONTHLY;
    public const GRANULARITY_DAILY = AccountResource::GRANULARITY_DAILY;

    /** @var list<string> */
    public const NOTIFICATION_PREFERENCE_CODES = [
        'DocumentCompleted',
        'SignerDeclined',
        'DocumentCancelled',
        'DocumentAboutToExpire',
        'DocumentExpired',
        'DocumentExpirationReset',
        'DocumentProcessingFailed',
        'TemplateProcessingFailed',
        'SignerWhatsappFailed',
        'SignerEmailFailed',
        'ContractRenewalNotice',
        'ContractExpiring',
        'ContractExpired',
        'ContractRenewed',
        'PlanLimitNear',
        'PlanLimitReached',
    ];

    /**
     * Get the user represented by the configured API key or a Bearer token.
     * `GET /users/self`
     *
     * The "who am I" call — use it to confirm a credential works and to read the user's
     * profile, including whether two-factor login is enabled (`is_mfa_enabled`).
     *
     * Not available to OAuth access tokens (`403`); an OAuth app reads the user's identity
     * from {@see OAuthResource::userinfo()}.
     *
     * Request: no parameters.
     *
     * The API answers with `data: { user, accounts }`:
     * ```
     * [
     *   'status'  => 200,
     *   'message' => '',
     *   'data'    => [
     *     'user' => [
     *       'id' => 'resource-id', 'name' => 'Jane Doe',
     *       'email' => 'user@example.com', 'telephone' => null, 'government_id' => '',
     *       'is_email_verified' => true, 'has_accepted_terms' => true,
     *       'is_password_set' => true, 'is_mfa_enabled' => true,
     *       'created_at' => '2026-05-12T18:05:11Z',
     *       'to_be_deleted_at' => null,
     *     ],
     *     'accounts' => [
     *       ['id' => 'resource-id', 'name' => 'Acme Inc.',
     *        'roles' => ['owner'], 'is_delete_allowed' => true,
     *        'created_at' => '2026-05-12T18:05:11Z'],
     *     ],
     *   ],
     * ]
     * ```
     *
     * This method returns only the **user**: it unwraps the nested `user` key, and also accepts
     * a `data` that is the user object itself. Use {@see AccountResource::list()} for the
     * workspace list.
     *
     * Example response (SDK return; optional fields depend on state):
     * ```php
     * [
     *     'id' => 'auth-user-id',
     *     'name' => 'John Smith',
     *     'email' => 'person@example.com',
     *     'telephone' => null,
     *     'government_id' => null,
     *     'is_email_verified' => false,
     *     'has_accepted_terms' => true,
     *     'is_password_set' => true,
     *     'is_mfa_enabled' => false,
     *     'created_at' => '2023-03-03T11:51:34Z',
     *     'to_be_deleted_at' => null,
     * ]
     * ```
     *
     * @throws ValidationException when called on a public client without an access token
     * @throws \Assinafy\SDK\Exceptions\ApiException 401 on an invalid credential; 403 for an
     *     OAuth access token
     *
     * @return array{id?: string, name?: string, email?: string, telephone?: string|null,
     *     government_id?: string|null, is_email_verified?: bool, has_accepted_terms?: bool,
     *     is_password_set?: bool, is_mfa_enabled?: bool, created_at?: string,
     *     to_be_deleted_at?: string|null}
     */
    public function get(#[\SensitiveParameter] ?string $accessToken = null): array
    {
        $response = $this->httpClient->get(
            'users/self',
            [],
            $this->bearerHeaders($accessToken)
        );

        $data = $this->data($response);

        // data is {user: AuthUser, accounts: AuthAccount[]}; a bare AuthUser is also
        // accepted. Both normalize to this method's documented AuthUser return contract.
        if (isset($data['user']) && is_array($data['user'])) {
            return $data['user'];
        }

        return $data;
    }

    /**
     * Get document-funnel KPIs summed over every account the user belongs to.
     * `GET /users/self/stats`
     *
     * The cross-account counterpart to {@see AccountResource::stats()}: identical series
     * shape, but totalled over every workspace rather than scoped to one. Monthly mode
     * returns the latest 12 months, most recent first; daily mode returns every day of
     * `$month`.
     *
     * Not available to OAuth access tokens (`403`): a token is bound to one workspace, so an
     * OAuth app reads that workspace's figures from {@see AccountResource::stats()}.
     *
     * Request (query string): `granularity=monthly|daily`, plus `month=YYYY-MM`, which is
     * required for `daily` and ignored by the API for `monthly`.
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
     *         'signature_requests_verification_email' => 0,
     *         'signature_requests_verification_whatsapp' => 0,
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
     * @throws ValidationException on an unknown granularity, or on `daily` without a
     *     `YYYY-MM` month
     * @throws \Assinafy\SDK\Exceptions\ApiException 400 on an invalid month; 403 for an OAuth
     *     access token
     *
     * @return array<int, array{period: string, documents_uploaded: int, documents_sent: int,
     *     signature_requests: int, signature_requests_notification_email: int,
     *     signature_requests_notification_whatsapp: int,
     *     signature_requests_verification_email: int,
     *     signature_requests_verification_whatsapp: int,
     *     signature_requests_verification_digital_certificate: int,
     *     signature_requests_viewed: int, signature_requests_completed: int,
     *     documents_certified: int}>
     */
    public function stats(
        string $granularity = self::GRANULARITY_MONTHLY,
        ?string $month = null,
        #[\SensitiveParameter] ?string $accessToken = null
    ): array {
        $response = $this->httpClient->get(
            'users/self/stats',
            $this->statsQuery($granularity, $month),
            $this->bearerHeaders($accessToken)
        );

        return $this->data($response);
    }

    /**
     * Get all owner-facing document, contract and plan email preferences.
     * `GET /users/self/notification-preferences`
     *
     * Owners receive PlanLimitNear and PlanLimitReached when a Free workspace approaches
     * or reaches its monthly document limit. Account and security email (welcome,
     * password reset, invitations, account deletion) is not configurable and never appears
     * here.
     *
     * All 16 keys are always returned; everything defaults to `true`. The codes are
     * available as {@see self::NOTIFICATION_PREFERENCE_CODES}.
     *
     * Not available to third-party OAuth applications (`403`), whatever their scopes: these
     * are the user's personal settings.
     *
     * Request: no parameters.
     *
     * Example response (SDK return; optional fields depend on state):
     * ```php
     * [
     *     'DocumentCompleted' => true,
     *     'SignerDeclined' => true,
     *     'DocumentCancelled' => true,
     *     'DocumentAboutToExpire' => true,
     *     'DocumentExpired' => true,
     *     'DocumentExpirationReset' => true,
     *     'DocumentProcessingFailed' => true,
     *     'TemplateProcessingFailed' => true,
     *     'SignerWhatsappFailed' => true,
     *     'SignerEmailFailed' => true,
     *     'ContractRenewalNotice' => true,
     *     'ContractExpiring' => true,
     *     'ContractExpired' => true,
     *     'ContractRenewed' => true,
     *     'PlanLimitNear' => true,
     *     'PlanLimitReached' => true,
     * ]
     * ```
     *
     * Available in production and sandbox; access depends on the authenticated account.
     *
     * @throws ValidationException when called on a public client without an access token
     * @throws \Assinafy\SDK\Exceptions\ApiException 403 for a third-party OAuth access token
     *
     * @return array{DocumentCompleted?: bool, SignerDeclined?: bool,
     *     DocumentCancelled?: bool, DocumentAboutToExpire?: bool, DocumentExpired?: bool,
     *     DocumentExpirationReset?: bool, DocumentProcessingFailed?: bool,
     *     TemplateProcessingFailed?: bool, SignerWhatsappFailed?: bool, SignerEmailFailed?: bool,
     *     ContractRenewalNotice?: bool, ContractExpiring?: bool, ContractExpired?: bool,
     *     ContractRenewed?: bool, PlanLimitNear?: bool, PlanLimitReached?: bool}
     */
    public function notificationPreferences(#[\SensitiveParameter] ?string $accessToken = null): array
    {
        $response = $this->httpClient->get(
            'users/self/notification-preferences',
            [],
            $this->bearerHeaders($accessToken)
        );

        return $this->data($response);
    }

    /**
     * Merge selected owner-facing document, contract and plan email preferences.
     * `PUT /users/self/notification-preferences`
     *
     * A merge, not a replace: omitted keys keep their current values, so you never have to
     * read-modify-write the whole map. Setting a key to `false` stops that email for this
     * user in **every** account they belong to — the setting is per-user, not per-workspace.
     *
     * Keys and values are validated locally against
     * {@see self::NOTIFICATION_PREFERENCE_CODES} before the request is sent; the API
     * likewise rejects an unknown code, a non-boolean value, or an empty body with 400 and
     * writes nothing.
     *
     * Not available to third-party OAuth applications (`403`), whatever their scopes: these
     * are the user's personal settings.
     *
     * Request body (at least one key required):
     * ```
     * ['DocumentAboutToExpire' => false, 'SignerWhatsappFailed' => false]
     * ```
     *
     * Example response (SDK return; optional fields depend on state):
     * ```php
     * [
     *     'DocumentCompleted' => true,
     *     'SignerDeclined' => true,
     *     'DocumentCancelled' => true,
     *     'DocumentAboutToExpire' => false,
     *     'DocumentExpired' => true,
     *     'DocumentExpirationReset' => true,
     *     'DocumentProcessingFailed' => true,
     *     'TemplateProcessingFailed' => true,
     *     'SignerWhatsappFailed' => false,
     *     'SignerEmailFailed' => true,
     *     'ContractRenewalNotice' => true,
     *     'ContractExpiring' => true,
     *     'ContractExpired' => true,
     *     'ContractRenewed' => true,
     *     'PlanLimitNear' => true,
     *     'PlanLimitReached' => true,
     * ]
     * ```
     *
     * Available in production and sandbox; access depends on the authenticated account.
     *
     * @throws ValidationException when `$preferences` is empty, a code is unknown, or a
     *     value is not a boolean
     * @throws \Assinafy\SDK\Exceptions\ApiException 400 when the API rejects the map; 403 for
     *     a third-party OAuth access token
     * @param array<array-key, mixed> $preferences
     * @return array{DocumentCompleted?: bool, SignerDeclined?: bool,
     *     DocumentCancelled?: bool, DocumentAboutToExpire?: bool, DocumentExpired?: bool,
     *     DocumentExpirationReset?: bool, DocumentProcessingFailed?: bool,
     *     TemplateProcessingFailed?: bool, SignerWhatsappFailed?: bool, SignerEmailFailed?: bool,
     *     ContractRenewalNotice?: bool, ContractExpiring?: bool, ContractExpired?: bool,
     *     ContractRenewed?: bool, PlanLimitNear?: bool, PlanLimitReached?: bool}
     */
    public function updateNotificationPreferences(
        array $preferences,
        #[\SensitiveParameter] ?string $accessToken = null
    ): array {
        if ($preferences === []) {
            throw new ValidationException('At least one notification preference is required');
        }
        foreach ($preferences as $code => $enabled) {
            if (!is_string($code) || !in_array($code, self::NOTIFICATION_PREFERENCE_CODES, true)) {
                throw new ValidationException('Unknown notification preference: ' . (string) $code);
            }
            if (!is_bool($enabled)) {
                throw new ValidationException("Notification preference {$code} must be boolean");
            }
        }

        $response = $this->httpClient->put(
            'users/self/notification-preferences',
            $preferences,
            $this->bearerHeaders($accessToken)
        );

        return $this->data($response);
    }

    /** Codes for personal push alerts, independent of email preferences. */
    public const PUSH_PREFERENCE_CODES = [
        'SignerViewed', 'SignerSigned', 'DocumentCompleted', 'SignerDeclined',
        'DocumentAboutToExpire', 'DocumentExpired', 'SignerIdentityReviewRequired', 'SignerWhatsappFailed',
    ];

    /**
     * Read personal push preferences. GET /users/self/push-preferences; no request body.
     * API key/user session only; third-party OAuth receives 403. All keys default to true.
     * Response: ['SignerViewed' => true, 'SignerSigned' => true, 'DocumentCompleted' => true,
     * 'SignerDeclined' => true, 'DocumentAboutToExpire' => true, 'DocumentExpired' => true,
     * 'SignerIdentityReviewRequired' => true, 'SignerWhatsappFailed' => true].
     * @return array<string, bool>
     */
    public function pushPreferences(#[\SensitiveParameter] ?string $accessToken = null): array
    {
        return $this->data($this->httpClient->get(
            'users/self/push-preferences',
            [],
            $this->bearerHeaders($accessToken)
        ));
    }

    /**
     * Merge personal push preferences. PUT /users/self/push-preferences.
     * API key/user session only; third-party OAuth receives 403. Email preferences are unchanged.
     * Request: ['SignerViewed' => false]. Response: full map from pushPreferences(), with
     * SignerViewed false; omitted keys keep their values. Unknown keys/non-booleans fail with 400.
     * @param array<array-key, mixed> $preferences nonempty boolean map; new server keys are forwarded
     * @return array<string, bool>
     * @throws ValidationException on an empty map, empty/non-string key, or non-boolean value
     */
    public function updatePushPreferences(
        array $preferences,
        #[\SensitiveParameter] ?string $accessToken = null
    ): array {
        if ($preferences === []) {
            throw new ValidationException('At least one push preference is required');
        }
        foreach ($preferences as $code => $enabled) {
            if (!is_string($code) || trim($code) === '' || !is_bool($enabled)) {
                throw new ValidationException('Push preferences require nonempty string keys and boolean values');
            }
        }
        return $this->data($this->httpClient->put(
            'users/self/push-preferences',
            $preferences,
            $this->bearerHeaders($accessToken)
        ));
    }
}
