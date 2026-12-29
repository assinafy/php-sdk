<?php

declare(strict_types=1);

namespace Assinafy\SDK\Resources;

use Assinafy\SDK\Exceptions\ValidationException;

/**
 * Signers resource — every endpoint under `/accounts/{account_id}/signers`.
 *
 * Signer-facing endpoints (the ones consumed by the end-signer in the browser, e.g.
 * `/signers/self`, `/signers/accept-terms`, `/signature`) are intentionally NOT exposed
 * here: they require a `signer-access-code` rather than an account API key.
 */
class SignerResource extends AbstractResource
{
    /**
     * Create a signer.
     * `POST /accounts/{account_id}/signers`
     *
     * Only `full_name` is required by the API. `email` and `whatsapp_phone_number`
     * are optional but at least one is needed for any verification/notification — a signer
     * with neither can never be notified.
     *
     * Signers are workspace-level and reusable across documents. To avoid duplicates, look
     * first with {@see self::findByEmail()}.
     *
     * Numbers with `+` are normalised to E.164 locally. Numbers without it are forwarded
     * for the API to interpret as a Brazilian area code and number first.
     *
     * Request body:
     * ```
     * [
     *   'full_name'             => 'Jane Doe',        // required
     *   'email'                 => 'jane@example.com',
     *   'whatsapp_phone_number' => '+5548999990000',  // E.164
     *   'government_id'         => '52998224725',     // CPF (11 digits) or CNPJ (14 characters)
     * ]
     * ```
     *
     * Example response (SDK return; optional fields depend on state):
     * ```php
     * [
     *     'resource' => 'signer',
     *     'id' => 'signer-id',
     *     'full_name' => 'Jane Doe',
     *     'email' => 'jane@example.com',
     *     'whatsapp_phone_number' => '+5548999990000',
     *     'government_id' => '52998224725',
     *     'has_accepted_terms' => false,
     * ]
     * ```
     *
     * `government_id` is a CPF (11 digits) or a CNPJ (14 characters, possibly alphanumeric);
     * the API normalises it on save. Digital-certificate signing requires it — it may also be
     * added later with {@see self::update()}, but must be present **before** such an
     * assignment is created for the signer.
     *
     * @param string|null $idempotencyKey `Idempotency-Key` header (a UUID, say), new for each signer you mean to
     *     create. Repeating it after a lost response returns the signer already created, whatever the body;
     *     404 if it was deleted since, 409 `IdempotencyKeyInUse` while the first request is still running.
     *     An OAuth token also needs `documents:read`, or its key is ignored.
     * @return array<string, mixed> the created signer
     * @throws ValidationException on an empty name, malformed email or international phone,
     *     or a blank phone or government ID
     */
    public function create(
        #[\SensitiveParameter] string $fullName,
        #[\SensitiveParameter] ?string $email = null,
        #[\SensitiveParameter] ?string $whatsappPhoneNumber = null,
        #[\SensitiveParameter] ?string $governmentId = null,
        ?string $idempotencyKey = null
    ): array {
        if (trim($fullName) === '') {
            throw new ValidationException('full_name is required', ['full_name' => $fullName]);
        }

        if ($email !== null) {
            $this->assertEmail($email, 'Invalid email address', ['email' => $email]);
        }

        if ($governmentId !== null && trim($governmentId) === '') {
            throw new ValidationException('government_id must be a non-empty string');
        }

        $payload = ['full_name' => $fullName];

        if ($email !== null) {
            $payload['email'] = $email;
        }

        if ($whatsappPhoneNumber !== null) {
            $payload['whatsapp_phone_number'] = self::phoneInput($whatsappPhoneNumber);
        }

        if ($governmentId !== null) {
            $payload['government_id'] = $governmentId;
        }

        $response = $this->httpClient->post(
            $this->accountPath('signers'),
            $payload,
            $this->idempotencyHeaders($idempotencyKey)
        );

        return $this->data($response);
    }

    /**
     * Retrieve a signer.
     * `GET /accounts/{account_id}/signers/{signer_id}`
     *
     * Request: no parameters.
     *
     * Example response (SDK return; optional fields depend on state):
     * ```php
     * [
     *     'resource' => 'signer',
     *     'id' => 'signer-id',
     *     'full_name' => 'Example Signer',
     *     'email' => 'person@example.com',
     *     'whatsapp_phone_number' => null,
     *     'government_id' => null,
     *     'has_accepted_terms' => false,
     * ]
     * ```
     *
     * @return array<string, mixed>
     * @throws ValidationException when `$signerId` is empty
     * @throws \Assinafy\SDK\Exceptions\ApiException 404 when the signer does not exist
     */
    public function get(string $signerId): array
    {
        $signerId = $this->pathSegment($signerId, 'signer ID');
        $response = $this->httpClient->get($this->accountPath("signers/{$signerId}"));

        return $this->data($response);
    }

    /**
     * List signers in the workspace.
     * `GET /accounts/{account_id}/signers`
     *
     * `$search` matches name and email substrings. For an exact email lookup use
     * {@see self::findByEmail()}, which pages through and compares case-insensitively.
     *
     * Request (query string): `page`, `per-page`, and `search` and `sort` when supplied.
     *
     * Example query (no request body):
     * ```php
     * ['page' => 1, 'per-page' => 20, 'search' => 'Jane', 'sort' => '-updated_at']
     * ```
     *
     * Example response (SDK return; optional fields depend on state):
     * ```php
     * [
     *     'status' => 200,
     *     'message' => '',
     *     'data' => [
     *         [
     *             'id' => 'signer-id',
     *             'full_name' => 'Example Signer',
     *             'email' => 'person@example.com',
     *             'whatsapp_phone_number' => null,
     *             'government_id' => null,
     *             'has_accepted_terms' => false,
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
     * @param string|null $sort `full_name` (the default order) or `updated_at`; a `-` prefix sorts descending
     * @return array{status?: int, message?: string, data?: array<int, array<string, mixed>>,
     *     pagination?: array{current_page: int, page_count: int, per_page: int, total_count: int}}
     *     full envelope with pagination lifted from response headers
     * @throws ValidationException when `$page` < 1 or `$perPage` is outside 1–100
     */
    public function list(
        int $page = 1,
        int $perPage = 20,
        #[\SensitiveParameter] ?string $search = null,
        ?string $sort = null
    ): array {
        $params = $this->paginationQuery($page, $perPage);

        if ($search !== null && $search !== '') {
            $params['search'] = $search;
        }

        if ($sort !== null) {
            $params['sort'] = $sort;
        }

        return $this->withPagination($this->httpClient->get($this->accountPath('signers'), $params));
    }

    /**
     * Update a signer.
     * `PUT /accounts/{account_id}/signers/{signer_id}`
     *
     * Send only the keys you want to change. `government_id` may be supplied here or at
     * {@see self::create()} time; either way it must be present **before** a
     * digital-certificate assignment can be created for this signer.
     *
     * Send null or `''` to clear email, whatsapp_phone_number or government_id (`''` is sent as
     * null). Omitted fields stay unchanged.
     * Verification integrity: changing `email` or `whatsapp_phone_number` returns `400` while
     * the signer has verified that channel on an in-flight (not yet certificated) document;
     * changing a channel that has only unverified in-flight requests rotates their
     * access/verification codes, invalidating previously sent links and OTPs.
     *
     * `cancel_previous_links: true` also replaces the signing links already sent through the changed
     * channel without a code, for `DigitalCertificate` and `IdDocumentFaceMatchBasic` requests, and makes
     * the new contact the one invited. True with a cleared contact answers 400. Nothing is sent: use
     * {@see AssignmentResource::resend()} to deliver the new link.
     *
     * `whatsapp_phone_number` follows the same international/local handling as
     * {@see self::create()}.
     *
     * Request body (at least one key required):
     * ```
     * [
     *   'full_name'             => 'Jane A. Doe',
     *   'email'                 => 'jane@example.com',
     *   'whatsapp_phone_number' => '+5548999990000',
     *   'government_id'         => '11144477735',
     *   'cancel_previous_links' => true,
     * ]
     * ```
     *
     * Example response (SDK return; optional fields depend on state):
     * ```php
     * [
     *     'resource' => 'signer',
     *     'id' => 'signer-id',
     *     'full_name' => 'Jane A. Doe',
     *     'email' => 'jane@example.com',
     *     'whatsapp_phone_number' => '+5548999990000',
     *     'government_id' => null,
     *     'has_accepted_terms' => false,
     * ]
     * ```
     *
     * `government_id` may be omitted or masked in the response.
     *
     * @param array<string, mixed> $data subset of { full_name, email, whatsapp_phone_number,
     *     government_id, cancel_previous_links }
     * @return array<string, mixed> the updated signer
     * @throws ValidationException when `$data` is empty or any supplied value is malformed
     */
    public function update(string $signerId, #[\SensitiveParameter] array $data): array
    {
        if ($data === []) {
            throw new ValidationException('Provide at least one signer field to update');
        }

        foreach (['email', 'whatsapp_phone_number', 'government_id'] as $clearable) {
            if (($data[$clearable] ?? null) === '') {
                $data[$clearable] = null;
            }
        }

        if (array_key_exists('full_name', $data)) {
            if (!is_string($data['full_name']) || trim($data['full_name']) === '') {
                throw new ValidationException('full_name must be a non-empty string');
            }
        }

        if (isset($data['whatsapp_phone_number'])) {
            if (!is_string($data['whatsapp_phone_number'])) {
                throw new ValidationException('whatsapp_phone_number must be a string');
            }
            $data['whatsapp_phone_number'] = self::phoneInput($data['whatsapp_phone_number']);
        }

        if (isset($data['email'])) {
            if (!is_string($data['email'])) {
                throw new ValidationException('email must be a string');
            }
            $this->assertEmail($data['email'], 'Invalid email address', ['email' => $data['email']]);
        }

        if (
            isset($data['government_id'])
            && (!is_string($data['government_id']) || trim($data['government_id']) === '')
        ) {
            throw new ValidationException('government_id must be a non-empty string');
        }

        $signerId = $this->pathSegment($signerId, 'signer ID');
        $response = $this->httpClient->put($this->accountPath("signers/{$signerId}"), $data);

        return $this->data($response);
    }

    /**
     * Delete a signer.
     * `DELETE /accounts/{account_id}/signers/{signer_id}`
     *
     * Removes the signer from the workspace directory. Documents they have already signed
     * keep their record of the signature — the recorded signature history is preserved.
     *
     * Request: no body.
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
     * @return array<array-key, mixed> the raw envelope
     * @throws ValidationException when `$signerId` is empty
     * @throws \Assinafy\SDK\Exceptions\ApiException 400 when an assignment is still pending
     */
    public function delete(string $signerId): array
    {
        $signerId = $this->pathSegment($signerId, 'signer ID');
        $response = $this->httpClient->delete($this->accountPath("signers/{$signerId}"));

        return $response->getData() ?? [];
    }

    /**
     * Find a signer by email by searching the workspace.
     * Returns the first exact-match (case-insensitive) signer, or null if none found.
     *
     * Client-side helper over `GET /accounts/{account_id}/signers`, not a dedicated
     * endpoint. It pages through the `search` results 100 at a time and compares each
     * `email` exactly, because the API's `search` is a substring match and would otherwise
     * return `other-jane@example.com` for `jane@example.com`.
     *
     * Use it to keep {@see self::create()} idempotent:
     * ```php
     * $signer = $client->signers()->findByEmail('jane@example.com')
     *     ?? $client->signers()->create('Jane Doe', 'jane@example.com');
     * ```
     *
     * Costs one request per 100 matches — usually one.
     *
     * Example query (no request body):
     * ```php
     * ['search' => 'jane@example.com', 'page' => 1, 'per-page' => 100]
     * ```
     *
     * Example response (SDK return; optional fields depend on state):
     * ```php
     * [
     *     'resource' => 'signer',
     *     'id' => 'signer-id',
     *     'full_name' => 'Jane Doe',
     *     'email' => 'jane@example.com',
     *     'whatsapp_phone_number' => null,
     *     'government_id' => null,
     *     'has_accepted_terms' => false,
     * ]
     * ```
     *
     * @return array<string, mixed>|null the matching signer, or null when there is none
     * @throws ValidationException on a malformed email
     */
    public function findByEmail(#[\SensitiveParameter] string $email): ?array
    {
        $this->assertEmail($email, 'Invalid email address', ['email' => $email]);

        $page = 1;
        $pageCount = PHP_INT_MAX;

        do {
            $result = $this->withPagination($this->httpClient->get($this->accountPath('signers'), [
                'search' => $email,
                'page' => $page,
                'per-page' => 100,
            ]));

            foreach ($result['data'] ?? [] as $signer) {
                if (isset($signer['email']) && strcasecmp((string) $signer['email'], $email) === 0) {
                    return $signer;
                }
            }

            // Never above the first page's count, so a growing count cannot keep the loop running.
            $pageCount = min($pageCount, (int) ($result['pagination']['page_count'] ?? $page));
            $page++;
        } while ($page <= $pageCount);

        return null;
    }

    /**
     * Normalize explicitly international phone input into E.164 (e.g. `+5548999990000`).
     * Common visual separators are removed, but a leading `+` and country code are
     * mandatory so a local number is never silently assigned to the wrong country.
     *
     * Local only: no authentication, request or response body.
     * ```php
     * SignerResource::normalizePhoneNumber('+55 (48) 99999-0000');
     * // '+5548999990000'
     * ```
     *
     * @param string $phone international number with an explicit country code
     * @return string the normalized phone number
     * @throws ValidationException on an invalid or ambiguous phone number
     */
    public static function normalizePhoneNumber(#[\SensitiveParameter] string $phone): string
    {
        $phone = trim($phone);
        if (preg_match('/^\+[0-9\s().-]+$/', $phone) !== 1) {
            throw new ValidationException('Invalid phone number', ['phone' => $phone]);
        }

        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        if (preg_match('/^[1-9]\d{7,14}$/', $digits) !== 1) {
            throw new ValidationException('Phone number must contain a country code and 8 to 15 digits', [
                'phone' => $phone,
            ]);
        }

        return '+' . $digits;
    }

    private static function phoneInput(#[\SensitiveParameter] string $phone): string
    {
        $phone = trim($phone);
        if ($phone === '') {
            throw new ValidationException('Invalid phone number', ['phone' => $phone]);
        }

        return str_starts_with($phone, '+') ? self::normalizePhoneNumber($phone) : $phone;
    }
}
