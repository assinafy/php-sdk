<?php

declare(strict_types=1);

namespace Assinafy\SDK\Resources;

use Assinafy\SDK\Exceptions\ValidationException;

/**
 * Authentication resource — every endpoint under `/login` and `/authentication/*`, including
 * the two-factor login step. API keys are created and revoked in the Assinafy app, not here.
 *
 * These endpoints are mostly used to bootstrap a user session. The Assinafy
 * API supports three concurrent auth schemes:
 *   1. `X-Api-Key` header (the SDK's default — see {@see Configuration})
 *   2. `Authorization: Bearer <token>` header (configured globally or per call here)
 *   3. `?access-token=<token>` query parameter
 *
 * @see https://api.assinafy.com.br/v1/docs
 */
class AuthResource extends AbstractResource
{
    public const PROVIDER_GOOGLE = 'google';

    /**
     * Sign in with email + password.
     * `POST /login`
     *
     * The bootstrap call: exchange credentials for a Bearer token when you don't yet hold an
     * API key. Callable on a {@see \Assinafy\SDK\AssinafyClient::forAuth()} client, which
     * carries no credentials of its own.
     *
     * Request body:
     * ```
     * ['email' => 'user@example.com', 'password' => 's3cret']
     * ```
     *
     * Example response (SDK return; optional fields depend on state):
     * ```php
     * [
     *     'access_token' => '<access-token>',
     *     'user' => [
     *         'id' => 'auth-user-id',
     *         'name' => 'John Smith',
     *         'email' => 'person@example.com',
     *         'telephone' => null,
     *         'government_id' => null,
     *         'is_email_verified' => false,
     *         'has_accepted_terms' => true,
     *         'created_at' => '2023-03-03T11:51:34Z',
     *         'to_be_deleted_at' => null,
     *     ],
     *     'accounts' => [
     *         [
     *             'id' => 'auth-account-id',
     *             'name' => 'JS',
     *             'roles' => ['owner'],
     *             'is_delete_allowed' => true,
     *             'created_at' => '2023-03-03T11:51:34Z',
     *         ],
     *     ],
     * ]
     * ```
     *
     * Feed `access_token` and one of the `accounts[].id` values into
     * {@see \Assinafy\SDK\AssinafyClient::forBearer()} to get a workspace-scoped client.
     *
     * When the user has two-factor authentication enabled, the response is a challenge
     * instead; complete the login with {@see self::verifyMfa()} within five minutes:
     * ```php
     * [
     *     'mfa_required' => true,
     *     'mfa_token' => '<mfa-token>',
     *     'methods' => ['Totp'],
     * ]
     * ```
     *
     * @return array<string, mixed> `{ access_token, user, accounts }`, or the two-factor
     *     challenge `{ mfa_required, mfa_token, methods }`
     * @throws ValidationException on a malformed email or empty password
     * @throws \Assinafy\SDK\Exceptions\ApiException 401 on wrong credentials; 403 with code
     *     `UserInactive` when the password is right but the user has been deactivated
     */
    public function login(
        #[\SensitiveParameter] string $email,
        #[\SensitiveParameter] string $password
    ): array {
        $this->assertEmail($email);
        $this->assertNotEmpty('Password', $password);
        $response = $this->httpClient->post('login', [
            'email' => $email,
            'password' => $password,
        ]);

        return $this->extractData($response->getData() ?? []);
    }

    /**
     * Complete a two-factor login.
     * `POST /authentication/mfa/verify`
     *
     * Exchanges the `mfa_token` from {@see self::login()} plus the user's second factor for an
     * access token. `$code` is the 6-digit authenticator code or one of the recovery codes
     * issued at enrollment (consumed on use). The challenge is single-use and expires five
     * minutes after login. Credentialless: no workspace key or Bearer token is sent.
     *
     * Request body:
     * ```php
     * ['mfa_token' => '<mfa-token>', 'code' => '123456']
     * ```
     *
     * Example response (SDK return):
     * ```php
     * [
     *     'access_token' => '<access-token>',
     *     'user' => [
     *         'id' => 'auth-user-id',
     *         'name' => 'John Smith',
     *         'email' => 'person@example.com',
     *         'telephone' => null,
     *         'government_id' => null,
     *         'is_email_verified' => true,
     *         'has_accepted_terms' => true,
     *         'created_at' => '2023-03-03T11:51:34Z',
     *         'to_be_deleted_at' => null,
     *     ],
     *     'accounts' => [
     *         [
     *             'id' => 'auth-account-id',
     *             'name' => 'JS',
     *             'roles' => ['owner'],
     *             'is_delete_allowed' => true,
     *             'created_at' => '2023-03-03T11:51:34Z',
     *         ],
     *     ],
     * ]
     * ```
     *
     * @return array<string, mixed> `{ access_token, user, accounts }`
     * @throws ValidationException on an empty token or code
     * @throws \Assinafy\SDK\Exceptions\ApiException 400 on a wrong or already-used code;
     *     401 when the challenge expired, was already used, or too many codes were tried
     */
    public function verifyMfa(
        #[\SensitiveParameter] string $mfaToken,
        #[\SensitiveParameter] string $code
    ): array {
        $this->assertNotEmpty('MFA token', $mfaToken);
        $this->assertNotEmpty('MFA code', $code);
        $response = $this->httpClient->post('authentication/mfa/verify', [
            'mfa_token' => $mfaToken,
            'code' => $code,
        ]);

        return $this->extractData($response->getData() ?? []);
    }

    /**
     * Sign in with a social provider.
     * `POST /authentication/social-login`
     *
     * `$token` is the provider's own ID token, obtained in the browser — the SDK does not
     * run the OAuth dance. Only `google` is accepted today ({@see self::PROVIDER_GOOGLE}).
     * Set `$hasAcceptedTerms` on the first sign-in of a brand-new user.
     *
     * Request body:
     * ```
     * ['provider' => 'google', 'token' => '<google id token>', 'has_accepted_terms' => true]
     * ```
     *
     * Example response (SDK return; optional fields depend on state):
     * ```php
     * [
     *     'access_token' => '<access-token>',
     *     'user' => [
     *         'id' => 'auth-user-id',
     *         'name' => 'John Smith',
     *         'email' => 'person@example.com',
     *         'telephone' => null,
     *         'government_id' => null,
     *         'is_email_verified' => false,
     *         'has_accepted_terms' => true,
     *         'created_at' => '2023-03-03T11:51:34Z',
     *         'to_be_deleted_at' => null,
     *     ],
     *     'accounts' => [
     *         [
     *             'id' => 'auth-account-id',
     *             'name' => 'JS',
     *             'roles' => ['owner'],
     *             'is_delete_allowed' => true,
     *             'created_at' => '2023-03-03T11:51:34Z',
     *         ],
     *     ],
     * ]
     * ```
     *
     * When the user has two-factor authentication enabled, the response is the same
     * challenge {@see self::login()} returns; complete it with {@see self::verifyMfa()}:
     * ```php
     * [
     *     'mfa_required' => true,
     *     'mfa_token' => '<mfa-token>',
     *     'methods' => ['Totp'],
     * ]
     * ```
     *
     * @return array<string, mixed> `{ access_token, user, accounts }`, or the two-factor
     *     challenge `{ mfa_required, mfa_token, methods }`
     * @throws ValidationException on an unsupported provider or empty token
     */
    public function socialLogin(
        string $provider,
        #[\SensitiveParameter] string $token,
        bool $hasAcceptedTerms = false
    ): array {
        $this->assertProvider($provider);
        $this->assertNotEmpty('Social provider token', $token);
        $response = $this->httpClient->post('authentication/social-login', [
            'provider' => $provider,
            'token' => $token,
            'has_accepted_terms' => $hasAcceptedTerms,
        ]);

        return $this->extractData($response->getData() ?? []);
    }

    /**
     * Link a social provider account to the authenticated Assinafy user.
     * `POST /auth/link-social-login`
     *
     * Attaches a social identity to an account that already exists, so the user can sign in
     * either way afterwards. Distinct from {@see self::socialLogin()}, which authenticates.
     *
     * Uses the configured API key by default. Pass `$accessToken` when using a
     * public/bootstrap client.
     *
     * Request body:
     * ```
     * ['provider' => 'google', 'token' => '<google id token>']
     * ```
     *
     * Example response (SDK return: the stored link between the user and the provider
     * account; optional fields depend on state):
     * ```php
     * [
     *     'id' => 42,
     *     'type' => 'google',
     *     'user_id' => 1001,
     *     'remote_id' => '<provider-account-id>',
     *     'deleted_at' => null,
     * ]
     * ```
     *
     * @return array<string, mixed> the link record `{ id, type, user_id, remote_id, deleted_at }`
     * @throws ValidationException on an unsupported provider, an empty token, or an empty
     *     access token on a public client
     */
    public function linkSocialLogin(
        string $provider,
        #[\SensitiveParameter] string $token,
        #[\SensitiveParameter] ?string $accessToken = null
    ): array {
        $this->assertProvider($provider);
        $this->assertNotEmpty('Social provider token', $token);
        $response = $this->httpClient->post(
            'auth/link-social-login',
            ['provider' => $provider, 'token' => $token],
            $this->bearerHeaders($accessToken)
        );

        return $this->extractData($response->getData() ?? []);
    }

    /**
     * Build the legacy browser OAuth start URL without requesting it.
     *
     * Pure string construction — makes **no** HTTP request. Redirect a browser here to
     * begin the provider handshake; the result comes back to
     * {@see self::socialLoginCallbackUrl()}.
     *
     * Request/Response: none.
     *
     * Returns, for the default base URL:
     * ```
     * https://api.assinafy.com.br/v1/auth/authenticate?authclient=google
     * ```
     *
     * This legacy social-login route is outside OpenAPI. The production route returns
     * a redirect; this builder does not complete provider authentication. Marketplace
     * OAuth uses the separate authorization server and PKCE flow in docs/OAUTH.md.
     *
     * @return string absolute URL
     * @throws ValidationException on an unsupported provider
     */
    public function socialLoginUrl(string $provider = self::PROVIDER_GOOGLE): string
    {
        $this->assertProvider($provider);

        return $this->config->getBaseUrl()
            . '/auth/authenticate?authclient=' . rawurlencode($provider);
    }

    /**
     * Return the legacy browser callback URL without requesting it.
     *
     * Pure string construction — makes **no** HTTP request. This is where the provider
     * returns the browser after {@see self::socialLoginUrl()}.
     *
     * Request/Response: none.
     *
     * Returns, for the default base URL:
     * ```
     * https://api.assinafy.com.br/v1/login-callback
     * ```
     *
     * `/login-callback` is not part of the current OpenAPI contract and serves HTML rather
     * than JSON, so it is a redirect target rather than an endpoint to call.
     *
     * @return string absolute URL
     */
    public function socialLoginCallbackUrl(): string
    {
        return $this->config->getBaseUrl() . '/login-callback';
    }

    /**
     * Change the password of the authenticated user.
     * `PUT /authentication/change-password` — uses the configured API key/Bearer
     * credential or an explicitly supplied Bearer access token.
     *
     * For a user who knows their current password. When they don't, use
     * {@see self::requestPasswordReset()} followed by {@see self::resetPassword()}.
     *
     * Request body:
     * ```
     * [
     *   'email'        => 'user@example.com',
     *   'password'     => 's3cret',      // current
     *   'new_password' => 'n3wS3cret',
     * ]
     * ```
     *
     * Example response (SDK return; optional fields depend on state):
     * ```php
     * [
     *     'email' => 'person@example.com',
     * ]
     * ```
     *
     * @return array<string, mixed> `{ email }`
     * @throws ValidationException on a malformed email or an empty password
     * @throws \Assinafy\SDK\Exceptions\ApiException 401 when the current password is wrong;
     *     403 when `$email` is not the authenticated user's own address (compared ignoring case)
     */
    public function changePassword(
        #[\SensitiveParameter] ?string $accessToken,
        #[\SensitiveParameter] string $email,
        #[\SensitiveParameter] string $password,
        #[\SensitiveParameter] string $newPassword
    ): array {
        $this->assertEmail($email);
        $this->assertNotEmpty('Current password', $password);
        $this->assertNotEmpty('New password', $newPassword);
        $response = $this->httpClient->put(
            'authentication/change-password',
            ['email' => $email, 'password' => $password, 'new_password' => $newPassword],
            $this->bearerHeaders($accessToken)
        );

        return $this->extractData($response->getData() ?? []);
    }

    /**
     * Trigger a password-reset email.
     * `PUT /authentication/request-password-reset`
     *
     * Unauthenticated — callable on a {@see \Assinafy\SDK\AssinafyClient::forAuth()} client.
     * The SDK strips workspace credentials from this request even on an authenticated one.
     * Step one of two; the emailed token is then spent by {@see self::resetPassword()}.
     *
     * Request body:
     * ```
     * ['email' => 'user@example.com']
     * ```
     *
     * Example response (SDK return; optional fields depend on state):
     * ```php
     * [
     *     'email' => 'person@example.com',
     * ]
     * ```
     *
     * Answers 200 whether or not the address belongs to a user, so it cannot be used to
     * enumerate accounts — a 200 is not proof the mail was sent.
     *
     * @return array<string, mixed> `{ email }`
     * @throws ValidationException on a malformed email
     * @throws \Assinafy\SDK\Exceptions\ApiException 400 when the API rejects the `email` value
     */
    public function requestPasswordReset(#[\SensitiveParameter] string $email): array
    {
        $this->assertEmail($email);
        $response = $this->httpClient->put('authentication/request-password-reset', [
            'email' => $email,
        ]);

        return $this->extractData($response->getData() ?? []);
    }

    /**
     * Complete a password reset using the token emailed to the user.
     * `PUT /authentication/reset-password`
     *
     * Step two of the flow started by {@see self::requestPasswordReset()}. Unauthenticated —
     * callable on a {@see \Assinafy\SDK\AssinafyClient::forAuth()} client, and the SDK strips
     * workspace credentials from this request even on an authenticated one.
     *
     * Request body:
     * ```
     * [
     *   'email'        => 'user@example.com',
     *   'token'        => '<token from the reset email>',
     *   'new_password' => 'n3wS3cret',
     * ]
     * ```
     *
     * Example response (SDK return; optional fields depend on state):
     * ```php
     * [
     *     'email' => 'person@example.com',
     * ]
     * ```
     *
     * @return array<string, mixed> `{ email }`
     * @throws ValidationException on a malformed email, or an empty token or password
     * @throws \Assinafy\SDK\Exceptions\ApiException 400 when the token is expired or already used
     */
    public function resetPassword(
        #[\SensitiveParameter] string $email,
        #[\SensitiveParameter] string $token,
        #[\SensitiveParameter] string $newPassword
    ): array {
        $this->assertEmail($email);
        $this->assertNotEmpty('Password-reset token', $token);
        $this->assertNotEmpty('New password', $newPassword);
        $response = $this->httpClient->put('authentication/reset-password', [
            'email' => $email,
            'token' => $token,
            'new_password' => $newPassword,
        ]);

        return $this->extractData($response->getData() ?? []);
    }

    private function assertProvider(string $provider): void
    {
        if ($provider !== self::PROVIDER_GOOGLE) {
            throw new ValidationException('Social provider must be google', ['provider' => $provider]);
        }
    }

    private function assertEmail(#[\SensitiveParameter] string $email): void
    {
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new ValidationException('Email address is invalid', ['email' => $email]);
        }
    }

    private function assertNotEmpty(string $name, #[\SensitiveParameter] string $value): void
    {
        if (trim($value) === '') {
            throw new ValidationException("{$name} cannot be empty");
        }
    }
}
