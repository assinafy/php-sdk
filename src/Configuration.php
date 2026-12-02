<?php

declare(strict_types=1);

namespace Assinafy\SDK;

use Assinafy\SDK\Http\LogRedactor;

class Configuration
{
    public const SDK_VERSION = '3.0.1';
    public const DEFAULT_BASE_URL = 'https://api.assinafy.com.br/v1';
    public const SANDBOX_BASE_URL = 'https://sandbox.assinafy.com.br/v1';

    /**
     * Sentinel placeholder used by {@see self::forPublic()} so the SDK can call the
     * credential-free routes (signer-code, public document, embed exchange and OAuth)
     * without forcing the caller to fabricate an API key / account ID.
     */
    private const PUBLIC_PLACEHOLDER = '__public__';

    private string $baseUrl;
    private string $apiKey;
    private ?string $accessToken;
    private string $accountId;
    private int $timeout;
    private int $connectTimeout;

    /**
     * Validate and store connection settings without making a request.
     *
     * Supply a non-empty API key and account ID, or use forBearer()/forPublic().
     * Remote URLs require HTTPS; timeout values are positive seconds. Configuration
     * owns authentication and User-Agent headers. Example input:
     * `new Configuration($apiKey, $accountId, self::SANDBOX_BASE_URL, 30, 10)`.
     *
     * @throws \InvalidArgumentException on invalid or conflicting configuration
     */
    public function __construct(
        #[\SensitiveParameter] string $apiKey,
        string $accountId,
        string $baseUrl = self::DEFAULT_BASE_URL,
        int $timeout = 30,
        int $connectTimeout = 10,
        #[\SensitiveParameter] ?string $accessToken = null
    ) {
        $this->validateCredentials($apiKey, $accountId, $accessToken);
        $this->validateAccountId($accountId);
        $this->validateBaseUrl($baseUrl);
        $this->validateTimeout('timeout', $timeout);
        $this->validateTimeout('connect timeout', $connectTimeout);

        $this->apiKey = $apiKey;
        $this->accessToken = $accessToken;
        $this->accountId = $accountId;
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->timeout = $timeout;
        $this->connectTimeout = $connectTimeout;
    }

    /**
     * @param array<string, mixed> $config keys: `api_key`/`apiKey`, `account_id`/`accountId`,
     *     `access_token`/`accessToken`, `base_url`/`baseUrl`, `timeout`,
     *     `connect_timeout`/`connectTimeout`.
     *     A `webhook_secret` key is accepted and ignored — see {@see \Assinafy\SDK\Support\WebhookEventParser}.
     */
    public static function fromArray(#[\SensitiveParameter] array $config): self
    {
        $apiKey = $config['api_key'] ?? $config['apiKey'] ?? '';
        $accountId = $config['account_id'] ?? $config['accountId'] ?? '';
        $baseUrl = $config['base_url'] ?? $config['baseUrl'] ?? self::DEFAULT_BASE_URL;
        $timeout = $config['timeout'] ?? 30;
        $connectTimeout = $config['connect_timeout'] ?? $config['connectTimeout'] ?? 10;
        $accessToken = $config['access_token'] ?? $config['accessToken'] ?? null;

        foreach (
            [
                'API key' => $apiKey,
                'Account ID' => $accountId,
                'Base URL' => $baseUrl,
                'Access token' => $accessToken,
            ] as $name => $value
        ) {
            if ($value !== null && !is_string($value)) {
                throw new \InvalidArgumentException("{$name} must be a string");
            }
        }

        foreach (['Timeout' => $timeout, 'Connect timeout' => $connectTimeout] as $name => $value) {
            if (
                (!is_int($value) && !is_string($value))
                || filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false
            ) {
                throw new \InvalidArgumentException("{$name} must be a positive integer");
            }
        }

        return new self(
            $apiKey,
            $accountId,
            $baseUrl,
            (int) $timeout,
            (int) $connectTimeout,
            $accessToken
        );
    }

    /**
     * Configuration for the credential-free surface of the API: signer sessions authenticated
     * by their access code, public document verification, embed exchange and marketplace OAuth.
     *
     * ```php
     * $public = new AssinafyClient(Configuration::forPublic());
     * $verification = $public->documents()->verify($signatureHash);
     * ```
     *
     * The sentinel values are never sent over the network. Account-scoped resources
     * fail with a clear runtime error if called on a public configuration.
     */
    public static function forPublic(string $baseUrl = self::DEFAULT_BASE_URL): self
    {
        return new self(self::PUBLIC_PLACEHOLDER, self::PUBLIC_PLACEHOLDER, $baseUrl);
    }

    /**
     * Configure all workspace resources with OAuth/Bearer authentication instead
     * of an API key.
     */
    public static function forBearer(
        #[\SensitiveParameter] string $accessToken,
        string $accountId,
        string $baseUrl = self::DEFAULT_BASE_URL,
        int $timeout = 30,
        int $connectTimeout = 10
    ): self {
        return new self('', $accountId, $baseUrl, $timeout, $connectTimeout, $accessToken);
    }

    /** True when built by {@see self::forPublic()} — no credential is sent. */
    public function isPublic(): bool
    {
        return $this->apiKey === self::PUBLIC_PLACEHOLDER
            && $this->accountId === self::PUBLIC_PLACEHOLDER
            && $this->accessToken === null;
    }

    /** True when requests carry an `Authorization: Bearer` header instead of `X-Api-Key`. */
    public function isBearerAuthenticated(): bool
    {
        return $this->accessToken !== null;
    }

    /** The API root, without a trailing slash (e.g. `https://api.assinafy.com.br/v1`). */
    public function getBaseUrl(): string
    {
        return $this->baseUrl;
    }

    /** The raw API key. Empty on a Bearer configuration; a sentinel on a public one. */
    public function getApiKey(): string
    {
        return $this->apiKey;
    }

    /** The Bearer access token, or null when authenticating with an API key. */
    public function getAccessToken(): ?string
    {
        return $this->accessToken;
    }

    /** The workspace id account-scoped routes are built from. */
    public function getAccountId(): string
    {
        return $this->accountId;
    }

    /** Total per-request timeout, in seconds. */
    public function getTimeout(): int
    {
        return $this->timeout;
    }

    /** Connection-establishment timeout, in seconds. */
    public function getConnectTimeout(): int
    {
        return $this->connectTimeout;
    }

    /**
     * Default transport headers.
     *
     * @return array<string, string>
     */
    public function getHeaders(): array
    {
        $headers = [
            'Accept' => 'application/json',
            'User-Agent' => 'Assinafy-PHP-SDK/v' . self::SDK_VERSION,
        ];

        if ($this->accessToken !== null) {
            $headers['Authorization'] = 'Bearer ' . $this->accessToken;
        } elseif (!$this->isPublic()) {
            $headers['X-Api-Key'] = $this->apiKey;
        }

        return $headers;
    }

    /**
     * Keep credentials and workspace identifiers out of diagnostic object dumps.
     *
     * @return array{base_url: string, authentication: string, account_id: string,
     *     timeout: int, connect_timeout: int}
     */
    public function __debugInfo(): array
    {
        return [
            'base_url' => $this->baseUrl,
            'authentication' => $this->isPublic()
                ? 'public'
                : ($this->isBearerAuthenticated() ? 'bearer' : 'api_key'),
            'account_id' => $this->isPublic() ? '[public]' : LogRedactor::PLACEHOLDER,
            'timeout' => $this->timeout,
            'connect_timeout' => $this->connectTimeout,
        ];
    }

    private function validateCredentials(
        #[\SensitiveParameter] string $apiKey,
        string $accountId,
        #[\SensitiveParameter] ?string $accessToken
    ): void {
        if ($apiKey === self::PUBLIC_PLACEHOLDER && $accountId === self::PUBLIC_PLACEHOLDER) {
            if ($accessToken !== null) {
                throw new \InvalidArgumentException('Public configuration cannot contain an access token');
            }

            return;
        }

        if ($apiKey === self::PUBLIC_PLACEHOLDER || $accountId === self::PUBLIC_PLACEHOLDER) {
            throw new \InvalidArgumentException("'__public__' is reserved for Configuration::forPublic()");
        }

        $hasApiKey = trim($apiKey) !== '';
        $hasAccessToken = $accessToken !== null && trim($accessToken) !== '';

        if ($apiKey !== '' && !$hasApiKey) {
            throw new \InvalidArgumentException('API key cannot be empty');
        }
        if ($accessToken !== null && !$hasAccessToken) {
            throw new \InvalidArgumentException('Access token cannot be empty');
        }
        if ($hasApiKey === $hasAccessToken) {
            throw new \InvalidArgumentException('Configure exactly one of API key or access token');
        }
    }

    private function validateAccountId(string $accountId): void
    {
        if (trim($accountId) === '') {
            throw new \InvalidArgumentException('Account ID cannot be empty');
        }
    }

    private function validateBaseUrl(string $baseUrl): void
    {
        if ($baseUrl === '' || filter_var($baseUrl, FILTER_VALIDATE_URL) === false) {
            throw new \InvalidArgumentException('Base URL must be a valid absolute URL');
        }

        $scheme = strtolower((string) parse_url($baseUrl, PHP_URL_SCHEME));
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new \InvalidArgumentException('Base URL must use HTTP or HTTPS');
        }

        $host = parse_url($baseUrl, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            throw new \InvalidArgumentException('Base URL must include a host');
        }

        $loopbackHosts = ['localhost', '127.0.0.1', '::1', '[::1]'];
        $isLoopback = in_array(strtolower($host), $loopbackHosts, true)
            || str_ends_with(strtolower($host), '.localhost');
        if ($scheme !== 'https' && !$isLoopback) {
            throw new \InvalidArgumentException(
                'Base URL must use HTTPS except for loopback development hosts'
            );
        }

        foreach ([PHP_URL_USER, PHP_URL_PASS, PHP_URL_QUERY, PHP_URL_FRAGMENT] as $component) {
            if (parse_url($baseUrl, $component) !== null) {
                throw new \InvalidArgumentException(
                    'Base URL cannot contain credentials, a query string, or a fragment'
                );
            }
        }
    }

    private function validateTimeout(string $name, int $seconds): void
    {
        if ($seconds <= 0) {
            throw new \InvalidArgumentException(ucfirst($name) . ' must be greater than zero');
        }
    }
}
