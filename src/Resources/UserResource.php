<?php

declare(strict_types=1);

namespace Assinafy\SDK\Resources;

use Assinafy\SDK\Exceptions\ValidationException;

/**
 * Authenticated user profile, cross-account statistics, notification preferences and
 * two-factor authentication (TOTP authenticator plus recovery codes).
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
        'ContractRenewalNotice',
        'ContractExpiring',
        'ContractExpired',
        'ContractRenewed',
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

        $data = $this->extractData($response->getData() ?? []);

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
     * @throws ValidationException on an unknown granularity, or on `daily` without a
     *     `YYYY-MM` month
     * @throws \Assinafy\SDK\Exceptions\ApiException 400 on an invalid month; 403 for an OAuth
     *     access token
     *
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
        ?string $month = null,
        #[\SensitiveParameter] ?string $accessToken = null
    ): array {
        $response = $this->httpClient->get(
            'users/self/stats',
            $this->statsQuery($granularity, $month),
            $this->bearerHeaders($accessToken)
        );

        return $this->extractData($response->getData() ?? []);
    }

    /**
     * Get all owner-facing document and contract email preferences.
     * `GET /users/self/notification-preferences`
     *
     * These are the emails the document or contract **owner** receives — not the signature
     * invitations sent to signers. Account and security email (welcome,
     * password reset, invitations, account deletion) is not configurable and never appears
     * here.
     *
     * All 13 keys are always returned; everything defaults to `true`. The codes are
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
     *     'ContractRenewalNotice' => true,
     *     'ContractExpiring' => true,
     *     'ContractExpired' => true,
     *     'ContractRenewed' => true,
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
     *     TemplateProcessingFailed?: bool, SignerWhatsappFailed?: bool,
     *     ContractRenewalNotice?: bool, ContractExpiring?: bool, ContractExpired?: bool,
     *     ContractRenewed?: bool}
     */
    public function notificationPreferences(#[\SensitiveParameter] ?string $accessToken = null): array
    {
        $response = $this->httpClient->get(
            'users/self/notification-preferences',
            [],
            $this->bearerHeaders($accessToken)
        );

        return $this->extractData($response->getData() ?? []);
    }

    /**
     * Merge selected owner-facing document and contract email preferences.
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
     *     'ContractRenewalNotice' => true,
     *     'ContractExpiring' => true,
     *     'ContractExpired' => true,
     *     'ContractRenewed' => true,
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
     *     TemplateProcessingFailed?: bool, SignerWhatsappFailed?: bool,
     *     ContractRenewalNotice?: bool, ContractExpiring?: bool, ContractExpired?: bool,
     *     ContractRenewed?: bool}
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

        return $this->extractData($response->getData() ?? []);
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
        return $this->extractData($this->httpClient->get(
            'users/self/push-preferences',
            [],
            $this->bearerHeaders($accessToken)
        )->getData() ?? []);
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
        return $this->extractData($this->httpClient->put(
            'users/self/push-preferences',
            $preferences,
            $this->bearerHeaders($accessToken)
        )->getData() ?? []);
    }

    /**
     * List the user's enrolled two-factor methods and remaining recovery codes.
     * `GET /users/self/mfa`
     *
     * Request: no parameters.
     *
     * Example response (SDK return):
     * ```php
     * [
     *     'methods' => [
     *         [
     *             'id' => 'a1b2c3d4e5f60718293a4b5c6d7e8f90',
     *             'type' => 'Totp',
     *             'label' => 'My phone',
     *             'confirmed_at' => '2026-09-09T14:21:03Z',
     *             'last_used_at' => '2026-09-09T18:02:44Z',
     *         ],
     *     ],
     *     'recovery_codes_remaining' => 8,
     * ]
     * ```
     *
     * @return array{methods?: array<int, array<string, mixed>>, recovery_codes_remaining?: int}
     * @throws ValidationException when called on a public client without an access token
     */
    public function mfaMethods(#[\SensitiveParameter] ?string $accessToken = null): array
    {
        $response = $this->httpClient->get('users/self/mfa', [], $this->bearerHeaders($accessToken));

        return $this->extractData($response->getData() ?? []);
    }

    /**
     * Start enrolling an authenticator app.
     * `POST /users/self/mfa/totp`
     *
     * Creates an unconfirmed method and returns its shared secret — returned only by this call.
     * Render `provisioning_uri` as a QR code, then prove one code with
     * {@see self::confirmTotpEnrollment()}; two-factor login is not active until then.
     *
     * Request body:
     * ```php
     * ['label' => 'My phone']   // omitted when $label is null
     * ```
     *
     * Example response (SDK return):
     * ```php
     * [
     *     'id' => 'a1b2c3d4e5f60718293a4b5c6d7e8f90',
     *     'secret' => 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ',
     *     'provisioning_uri' => 'otpauth://totp/user%40example.com?issuer=Assinafy&secret=GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ',
     * ]
     * ```
     *
     * @return array{id?: string, secret?: string, provisioning_uri?: string}
     * @throws ValidationException when called on a public client without an access token
     */
    public function startTotpEnrollment(
        ?string $label = null,
        #[\SensitiveParameter] ?string $accessToken = null
    ): array {
        $response = $this->httpClient->post(
            'users/self/mfa/totp',
            $label === null ? [] : ['label' => $label],
            $this->bearerHeaders($accessToken)
        );

        return $this->extractData($response->getData() ?? []);
    }

    /**
     * Confirm an authenticator enrollment and receive the recovery codes.
     * `PUT /users/self/mfa/totp/confirm`
     *
     * `$code` is a live code from the device being enrolled. From now on every login needs a
     * second factor ({@see AuthResource::verifyMfa()}). The recovery codes are shown only
     * once. Replacing an already confirmed authenticator also needs re-authentication:
     * `$password`, or `$reauthCode` (a code from the current device or a recovery code). A
     * first enrollment needs neither.
     *
     * Request body:
     * ```php
     * [
     *     'id' => 'a1b2c3d4e5f60718293a4b5c6d7e8f90',
     *     'code' => '123456',
     *     'password' => 'current-password',   // only when replacing; or 'reauth_code'
     * ]
     * ```
     *
     * Example response (SDK return):
     * ```php
     * ['recovery_codes' => ['ABCD-EFGH-JKMN', 'PQRS-TUVW-XYZ2']]
     * ```
     *
     * @return array{recovery_codes?: list<string>}
     * @throws ValidationException on an empty method ID or code
     */
    public function confirmTotpEnrollment(
        string $methodId,
        #[\SensitiveParameter] string $code,
        #[\SensitiveParameter] ?string $password = null,
        #[\SensitiveParameter] ?string $reauthCode = null,
        #[\SensitiveParameter] ?string $accessToken = null
    ): array {
        if (trim($methodId) === '' || trim($code) === '') {
            throw new ValidationException('MFA method ID and code cannot be empty');
        }

        $response = $this->httpClient->put(
            'users/self/mfa/totp/confirm',
            ['id' => $methodId, 'code' => $code] + $this->reauthentication($password, $reauthCode, 'reauth_code'),
            $this->bearerHeaders($accessToken)
        );

        return $this->extractData($response->getData() ?? []);
    }

    /**
     * Issue ten new recovery codes, invalidating the previous set.
     * `POST /users/self/mfa/recovery-codes`
     *
     * Requires `$password` or `$code` — a live authenticator code or an existing recovery code,
     * which is then consumed.
     *
     * Request body:
     * ```php
     * ['password' => 'current-password']   // or ['code' => '123456']
     * ```
     *
     * Example response (SDK return):
     * ```php
     * ['recovery_codes' => ['ABCD-EFGH-JKMN', 'PQRS-TUVW-XYZ2']]
     * ```
     *
     * @return array{recovery_codes?: list<string>}
     * @throws ValidationException when neither `$password` nor `$code` is given
     */
    public function regenerateRecoveryCodes(
        #[\SensitiveParameter] ?string $password = null,
        #[\SensitiveParameter] ?string $code = null,
        #[\SensitiveParameter] ?string $accessToken = null
    ): array {
        $response = $this->httpClient->post(
            'users/self/mfa/recovery-codes',
            $this->requiredReauthentication($password, $code),
            $this->bearerHeaders($accessToken)
        );

        return $this->extractData($response->getData() ?? []);
    }

    /**
     * Remove an enrolled two-factor method.
     * `DELETE /users/self/mfa/{method_id}`
     *
     * Requires `$password` or `$code` (a live authenticator code or a recovery code, then
     * consumed), so a stolen session cannot silently disable two-factor login. Removing the
     * last method also discards the recovery codes.
     *
     * Request body:
     * ```php
     * ['password' => 'current-password']   // or ['code' => '123456']
     * ```
     *
     * Example response (SDK return):
     * ```php
     * ['is_mfa_enabled' => false]
     * ```
     *
     * @return array{is_mfa_enabled?: bool}
     * @throws ValidationException on an empty method ID, or when neither `$password` nor
     *     `$code` is given
     */
    public function removeMfaMethod(
        string $methodId,
        #[\SensitiveParameter] ?string $password = null,
        #[\SensitiveParameter] ?string $code = null,
        #[\SensitiveParameter] ?string $accessToken = null
    ): array {
        $response = $this->httpClient->delete(
            'users/self/mfa/' . $this->pathSegment($methodId, 'MFA method ID'),
            $this->bearerHeaders($accessToken),
            [],
            $this->requiredReauthentication($password, $code)
        );

        return $this->extractData($response->getData() ?? []);
    }

    /**
     * @return array<string, string> the non-empty proofs, keyed by their wire names
     */
    private function reauthentication(
        #[\SensitiveParameter] ?string $password,
        #[\SensitiveParameter] ?string $code,
        string $codeField
    ): array {
        return array_filter(
            ['password' => $password, $codeField => $code],
            static fn (?string $value): bool => $value !== null && trim($value) !== ''
        );
    }

    /**
     * @return array<string, string>
     */
    private function requiredReauthentication(
        #[\SensitiveParameter] ?string $password,
        #[\SensitiveParameter] ?string $code
    ): array {
        $proof = $this->reauthentication($password, $code, 'code');
        if ($proof === []) {
            throw new ValidationException('The current password or a two-factor code is required');
        }

        return $proof;
    }
}
