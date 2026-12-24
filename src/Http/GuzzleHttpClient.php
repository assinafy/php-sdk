<?php

declare(strict_types=1);

namespace Assinafy\SDK\Http;

use Assinafy\SDK\Configuration;
use Assinafy\SDK\Exceptions\ApiException;
use Assinafy\SDK\Exceptions\NetworkException;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Psr7\Uri;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

class GuzzleHttpClient implements HttpClientInterface
{
    private ClientInterface $client;
    private LoggerInterface $logger;
    /** @var array<string, string> */
    private array $defaultHeaders;
    private string $baseUri;

    /**
     * @param ClientInterface|null $client Pre-built Guzzle client. Leave null in production —
     *     the SDK builds one from `$config`. Tests inject a client backed by a `MockHandler`
     *     so the transport can be exercised without network access.
     */
    public function __construct(
        #[\SensitiveParameter] Configuration $config,
        ?LoggerInterface $logger = null,
        #[\SensitiveParameter] ?ClientInterface $client = null
    ) {
        if ($client !== null && !$client instanceof Client) {
            throw new \InvalidArgumentException(
                'Injected Guzzle clients must be concrete Client instances so their configuration can be validated'
            );
        }

        if ($client instanceof Client) {
            if ($client->getConfig('auth') !== null && $client->getConfig('auth') !== false) {
                throw new \InvalidArgumentException(
                    'Injected Guzzle clients cannot define default HTTP authentication'
                );
            }

            $headers = $client->getConfig('headers');
            if (
                is_array($headers)
                && (self::hasHeader($headers, 'Authorization') || self::hasHeader($headers, 'X-Api-Key'))
            ) {
                throw new \InvalidArgumentException(
                    'Injected Guzzle clients cannot define default authentication headers'
                );
            }

            $baseUri = $client->getConfig('base_uri');
            if (
                self::normalizeBaseUri((string) $baseUri)
                !== self::normalizeBaseUri($config->getBaseUrl())
            ) {
                throw new \InvalidArgumentException(
                    'Injected Guzzle client base URI must match the configured API base URL'
                );
            }
        }

        $this->logger = $logger ?? new NullLogger();
        $this->defaultHeaders = $config->getHeaders();
        $this->baseUri = self::normalizeBaseUri($config->getBaseUrl()) . '/';
        $this->client = $client ?? self::buildClient($config);
    }

    private static function normalizeBaseUri(string $uri): string
    {
        return rtrim((string) new Uri($uri), '/');
    }

    /**
     * Keep credentials out of diagnostic object dumps.
     *
     * @return array{client: string, logger: string, default_headers: list<string>}
     */
    public function __debugInfo(): array
    {
        return [
            'client' => $this->client::class,
            'logger' => $this->logger::class,
            'default_headers' => array_keys($this->defaultHeaders),
        ];
    }

    private static function buildClient(#[\SensitiveParameter] Configuration $config): Client
    {
        // Guzzle resolves relative request URIs against `base_uri` per RFC 3986. When the
        // base_uri lacks a trailing slash, its last path segment gets *replaced* rather than
        // appended to — so `https://api.assinafy.com.br/v1` + `documents/statuses` becomes
        // `https://api.assinafy.com.br/documents/statuses` (no `/v1`). Always end with `/`.
        $options = [
            'base_uri' => rtrim($config->getBaseUrl(), '/') . '/',
            'timeout' => $config->getTimeout(),
            'connect_timeout' => $config->getConnectTimeout(),
            // API calls are not browser navigation. Refusing redirects prevents the
            // custom API-key header from being forwarded to another origin.
            'allow_redirects' => false,
            // TLS 1.2 minimum (1.3 allowed); Guzzle 7 sets no floor of its own.
            'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT,
        ];

        // Guzzle 7's stream handler ignores the top-level crypto_method option.
        // Guzzle 8 uses that option and rejects a conflicting stream-context setting.
        /** @var int $guzzleMajorVersion The installed Guzzle major version. */
        $guzzleMajorVersion = ClientInterface::MAJOR_VERSION;
        if ($guzzleMajorVersion < 8) {
            $options['stream_context'] = ['ssl' => [
                'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
            ]];
        }

        return new Client($options);
    }

    /** {@inheritDoc} */
    public function get(
        #[\SensitiveParameter] string $uri,
        #[\SensitiveParameter] array $params = [],
        #[\SensitiveParameter] array $headers = []
    ): Response {
        return $this->request('GET', $uri, $this->withOptionalQuery(['headers' => $headers], $params));
    }

    /** {@inheritDoc} */
    public function post(
        #[\SensitiveParameter] string $uri,
        #[\SensitiveParameter] ?array $data = null,
        #[\SensitiveParameter] array $headers = [],
        #[\SensitiveParameter] array $query = []
    ): Response {
        return $this->request('POST', $uri, $this->jsonOptions($data, $headers, $query));
    }

    /** {@inheritDoc} */
    public function put(
        #[\SensitiveParameter] string $uri,
        #[\SensitiveParameter] ?array $data = null,
        #[\SensitiveParameter] array $headers = [],
        #[\SensitiveParameter] array $query = []
    ): Response {
        return $this->request('PUT', $uri, $this->jsonOptions($data, $headers, $query));
    }

    /** {@inheritDoc} */
    public function patch(
        #[\SensitiveParameter] string $uri,
        #[\SensitiveParameter] ?array $data = null,
        #[\SensitiveParameter] array $headers = [],
        #[\SensitiveParameter] array $query = []
    ): Response {
        return $this->request('PATCH', $uri, $this->jsonOptions($data, $headers, $query));
    }

    /** {@inheritDoc} */
    public function delete(
        #[\SensitiveParameter] string $uri,
        #[\SensitiveParameter] array $headers = [],
        #[\SensitiveParameter] array $query = [],
        #[\SensitiveParameter] array $data = []
    ): Response {
        $options = ['headers' => $data === [] ? $headers : $this->withJsonHeaders($headers)];

        if ($data !== []) {
            $options['json'] = $data;
        }

        return $this->request('DELETE', $uri, $this->withOptionalQuery($options, $query));
    }

    /** {@inheritDoc} */
    public function uploadFile(
        #[\SensitiveParameter] string $uri,
        #[\SensitiveParameter] string $filePath,
        #[\SensitiveParameter] array $data = [],
        #[\SensitiveParameter] array $headers = []
    ): Response {
        if (!is_file($filePath) || !is_readable($filePath)) {
            throw new \InvalidArgumentException("File not found: {$filePath}");
        }

        $handle = fopen($filePath, 'rb');
        if ($handle === false) {
            throw new \InvalidArgumentException("File is not readable: {$filePath}");
        }

        try {
            $multipart = [
                [
                    'name' => 'file',
                    'contents' => $handle,
                    'filename' => basename($filePath),
                ],
            ];

            foreach ($data as $key => $value) {
                $multipart[] = [
                    'name' => $key,
                    'contents' => is_array($value)
                        ? json_encode($value, JSON_THROW_ON_ERROR)
                        : (string) $value,
                ];
            }

            // Guzzle sets the multipart boundary. Overriding Content-Type would strip it.
            return $this->request('POST', $uri, [
                'multipart' => $multipart,
                'headers' => self::withoutHeader($headers, 'Content-Type'),
            ]);
        } catch (\Throwable $e) {
            if (is_resource($handle)) {
                fclose($handle);
            }

            throw $e;
        }
    }

    /** {@inheritDoc} */
    public function postRaw(
        #[\SensitiveParameter] string $uri,
        #[\SensitiveParameter] string $body,
        string $contentType,
        #[\SensitiveParameter] array $query = [],
        #[\SensitiveParameter] array $headers = []
    ): Response {
        return $this->request('POST', $uri, $this->withOptionalQuery([
            'body' => $body,
            'headers' => self::withHeader($headers, 'Content-Type', $contentType),
        ], $query));
    }

    /**
     * @param array<string, string> $headers
     * @return array<string, string>
     */
    private function withJsonHeaders(array $headers): array
    {
        return self::withHeader($headers, 'Content-Type', 'application/json');
    }

    /**
     * @param array<string, mixed>  $options
     * @param array<string, scalar> $query
     * @return array<string, mixed>
     */
    private function withOptionalQuery(array $options, array $query): array
    {
        if ($query !== []) {
            $options['query'] = $query;
        }

        return $options;
    }

    /**
     * @param array<array-key, mixed>|null $data
     * @param array<string, string> $headers
     * @param array<string, scalar> $query
     * @return array<string, mixed>
     */
    private function jsonOptions(?array $data, array $headers, array $query): array
    {
        $options = ['headers' => $data === null ? $headers : $this->withJsonHeaders($headers)];
        if ($data !== null) {
            $options['json'] = $data;
        }

        return $this->withOptionalQuery($options, $query);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function request(
        string $method,
        #[\SensitiveParameter] string $uri,
        #[\SensitiveParameter] array $options
    ): Response {
        $path = parse_url($uri, PHP_URL_PATH);
        if (
            $uri === ''
            || str_starts_with($uri, '/')
            || parse_url($uri, PHP_URL_SCHEME) !== null
            || parse_url($uri, PHP_URL_HOST) !== null
            || !is_string($path)
            || preg_match('~(?:^|/)\.{1,2}(?:/|$)~', rawurldecode($path)) === 1
        ) {
            throw new \InvalidArgumentException('Request URI must be relative to the configured API base URL');
        }

        $options = $this->withDefaultHeaders($method, $uri, $options);
        // Enforce this at request time as well as on our own Client. An injected
        // Guzzle client may have redirect middleware enabled by default, and Guzzle
        // can forward custom authentication headers such as X-Api-Key cross-origin.
        $options['allow_redirects'] = false;
        // An injected client's base URI may lack the trailing slash that keeps `/v1` in the resolved path.
        $options['base_uri'] = $this->baseUri;
        $safePath = explode('?', explode('#', $uri, 2)[0], 2)[0];
        $safeRequest = LogRedactor::redactText("{$method} {$safePath}");
        $this->logger->debug("Assinafy API Request: {$safeRequest}", [
            'request' => LogRedactor::summarizeRequestOptions($options),
        ]);

        try {
            $response = $this->client->request($method, $uri, $options);

            $statusCode = $response->getStatusCode();
            $headers = $response->getHeaders();
            $body = (string)$response->getBody();

            $this->logger->debug("Assinafy API Response: {$statusCode}", [
                'body_bytes' => strlen($body),
            ]);

            $apiResponse = new Response($statusCode, $headers, $body);

            if (
                $apiResponse->isSuccess()
                && $body !== ''
                && $apiResponse->getData() === null
                && !self::hasBinaryContentType($headers)
            ) {
                throw new NetworkException(
                    'Assinafy API returned an invalid JSON response'
                );
            }

            $data = $apiResponse->getData();
            if (
                $apiResponse->isSuccess()
                && is_array($data)
                && array_key_exists('status', $data)
            ) {
                $envelopeStatus = $data['status'];
                if (!is_int($envelopeStatus) || $envelopeStatus < 100 || $envelopeStatus > 599) {
                    throw new NetworkException(
                        'Assinafy API returned an invalid response envelope status'
                    );
                }
                if ($envelopeStatus < 200 || $envelopeStatus >= 300) {
                    throw ApiException::fromResponse($envelopeStatus, $data, null, $headers);
                }
            }

            if (
                $apiResponse->isSuccess()
                && is_array($data)
                && array_key_exists('data', $data)
                && $data['data'] !== null
                && !is_array($data['data'])
            ) {
                throw new NetworkException(
                    'Assinafy API returned an invalid data envelope'
                );
            }

            if (!$apiResponse->isSuccess()) {
                throw ApiException::fromResponse(
                    $statusCode,
                    $apiResponse->getData() ?? [],
                    null,
                    $headers
                );
            }

            return $apiResponse;
        } catch (GuzzleException $e) {
            // BadResponseException is the stable Guzzle 7/8 branch for HTTP
            // 4xx/5xx responses. Other Guzzle 8 response-bearing exceptions
            // represent failed transfers and must remain NetworkException even
            // when response headers (including a 2xx status) were received.
            if ($e instanceof BadResponseException) {
                $response = $e->getResponse();
                $statusCode = $response->getStatusCode();
                $body = (string) $response->getBody();
                $data = json_decode($body, true);

                $this->logger->error("Assinafy API Error: {$safeRequest}", [
                    'status_code' => $statusCode,
                    'body_bytes' => strlen($body),
                    'exception_type' => $e::class,
                ]);

                throw ApiException::fromResponse(
                    $statusCode,
                    is_array($data) ? $data : ['message' => 'HTTP request failed'],
                    self::sanitizedPrevious($e::class, (int) $e->getCode()),
                    $response->getHeaders()
                );
            }

            $this->logger->error("Assinafy Network Error: {$safeRequest}", [
                'exception_type' => $e::class,
            ]);

            throw new NetworkException(
                'Network error while calling the Assinafy API',
                0,
                self::sanitizedPrevious($e::class, (int) $e->getCode())
            );
        }
    }

    /**
     * Preserve a safe diagnostic cause without retaining Guzzle's request object.
     * RequestException stores the complete URI, including signer credentials, so
     * attaching it directly can leak secrets through exception-chain logging.
     */
    private static function sanitizedPrevious(string $exceptionType, int $code): \RuntimeException
    {
        return new \RuntimeException(
            'Underlying HTTP transport error (' . $exceptionType . ')',
            $code
        );
    }

    /**
     * @param array<array-key, array<int, string>|string> $headers
     */
    private static function hasBinaryContentType(array $headers): bool
    {
        foreach ($headers as $name => $values) {
            if (!is_string($name) || strcasecmp($name, 'Content-Type') !== 0) {
                continue;
            }

            $contentType = is_array($values) ? implode(', ', $values) : $values;
            return preg_match(
                '~^(?:image/|application/(?:pdf|octet-stream|zip))(?:[^,]*)(?:,|$)~i',
                trim($contentType)
            ) === 1;
        }

        return false;
    }

    /**
     * Apply configured headers per request so an explicit Bearer token can replace
     * (rather than accompany) the configured API key, and vice versa.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function withDefaultHeaders(
        string $method,
        #[\SensitiveParameter] string $uri,
        #[\SensitiveParameter] array $options
    ): array {
        $headers = isset($options['headers']) && is_array($options['headers'])
            ? $options['headers']
            : [];
        $headers = self::withHeader($headers, 'Accept', $this->defaultHeaders['Accept']);
        $headers = self::withHeader($headers, 'User-Agent', $this->defaultHeaders['User-Agent']);

        $hasAuthorization = self::hasHeader($headers, 'Authorization');
        $hasApiKey = self::hasHeader($headers, 'X-Api-Key');
        if ($hasAuthorization && $hasApiKey) {
            throw new \InvalidArgumentException(
                'A request cannot contain both Authorization and X-Api-Key headers'
            );
        }

        $credentialless = self::isCredentiallessRequest(
            $method,
            $uri,
            (is_array($options['query'] ?? null)
                && array_key_exists('signer-access-code', $options['query']))
                || self::uriHasQueryParameter($uri, 'signer-access-code')
        );
        foreach ($this->defaultHeaders as $name => $value) {
            if (
                $credentialless
                && in_array(strtolower($name), ['authorization', 'x-api-key'], true)
            ) {
                continue;
            }
            if (
                ($name === 'X-Api-Key' && $hasAuthorization)
                || ($name === 'Authorization' && $hasApiKey)
            ) {
                continue;
            }
            if (!self::hasHeader($headers, $name)) {
                $headers[$name] = $value;
            }
        }

        $options['headers'] = $headers;

        return $options;
    }

    /**
     * Public bootstrap, verification, and signer-code requests must not inherit a
     * workspace credential from a client that is also used for private resources.
     * Explicit per-request headers remain untouched. The signer document list and search
     * accept either a signer access code or workspace credentials, so they are
     * credentialless only when the access code is present.
     */
    private static function isCredentiallessRequest(
        string $method,
        #[\SensitiveParameter] string $uri,
        bool $hasSignerAccessCode
    ): bool {
        $path = parse_url($uri, PHP_URL_PATH);
        $path = is_string($path) ? ltrim($path, '/') : '';
        $route = strtoupper($method) . ' ' . $path;

        if (
            in_array($route, [
                'POST oauth/token',
                'POST oauth/revoke',
                'GET sign',
                'GET sign/theme',
                'GET sign/logo',
                'POST sign/certified-copy',
                'POST verify',
                'POST signature',
                'GET signers/self',
                'GET signers/workflow',
                'POST signers/approve',
                'POST signers/handoff',
                'GET signers/identity-verification',
                'POST signers/identity-verification',
                'PUT signers/accept-terms',
                'PUT signers/stop-reminders',
                'PUT signers/language',
                'PUT signers/documents/sign-multiple',
                'PUT signers/documents/decline-multiple',
            ], true)
        ) {
            return true;
        }

        return preg_match('~^POST embed/sessions/[^/]+/exchange$~', $route) === 1
            || preg_match('~^GET signers/downloads/[^/]+(?:/pades)?$~', $route) === 1
            || preg_match('~^POST signers/downloads/[^/]+/resend$~', $route) === 1
            || preg_match('~^GET documents/[^/]+/verify$~', $route) === 1
            || preg_match('~^GET public/documents/[^/]+$~', $route) === 1
            || preg_match('~^PUT public/documents/[^/]+/send-token$~', $route) === 1
            || preg_match('~^GET signature/[^/]+$~', $route) === 1
            || preg_match(
                '~^PUT documents/[^/]+/signers/confirm-data$~',
                $route
            ) === 1
            || preg_match(
                '~^POST documents/[^/]+/assignments/(?!estimate-cost$)[^/]+$~',
                $route
            ) === 1
            || preg_match(
                '~^PUT documents/[^/]+/assignments/[^/]+/reject$~',
                $route
            ) === 1
            || preg_match('~^GET signers/[^/]+/document$~', $route) === 1
            || preg_match('~^GET signers/[^/]+/documents/[^/]+/download/[^/]+$~', $route) === 1
            || (
                $hasSignerAccessCode
                && (
                    preg_match('~^GET signers/[^/]+/documents(?:/search)?$~', $route) === 1
                    || preg_match('~^GET documents/[^/]+$~', $route) === 1
                    || preg_match('~^GET documents/[^/]+/download/[^/]+$~', $route) === 1
                    || preg_match('~^GET documents/[^/]+/thumbnail$~', $route) === 1
                    || preg_match('~^GET documents/[^/]+/pages/[^/]+/download$~', $route) === 1
                    || preg_match('~^POST accounts/[^/]+/fields/[^/]+/validate$~', $route) === 1
                    || preg_match('~^POST accounts/[^/]+/fields/validate-multiple$~', $route) === 1
                )
            );
    }

    /**
     * @param array<array-key, mixed> $headers
     */
    private static function hasHeader(array $headers, string $name): bool
    {
        foreach (array_keys($headers) as $headerName) {
            if (is_string($headerName) && strcasecmp($headerName, $name) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<array-key, mixed> $headers
     * @return array<array-key, mixed>
     */
    private static function withHeader(array $headers, string $name, string $value): array
    {
        $headers = self::withoutHeader($headers, $name);
        $headers[$name] = $value;

        return $headers;
    }

    /**
     * @param array<array-key, mixed> $headers
     * @return array<array-key, mixed>
     */
    private static function withoutHeader(array $headers, string $name): array
    {
        foreach (array_keys($headers) as $headerName) {
            if (is_string($headerName) && strcasecmp($headerName, $name) === 0) {
                unset($headers[$headerName]);
            }
        }

        return $headers;
    }

    private static function uriHasQueryParameter(#[\SensitiveParameter] string $uri, string $name): bool
    {
        $query = parse_url($uri, PHP_URL_QUERY);
        if (!is_string($query)) {
            return false;
        }

        foreach (explode('&', $query) as $part) {
            if (rawurldecode(explode('=', $part, 2)[0]) === $name) {
                return true;
            }
        }

        return false;
    }
}
